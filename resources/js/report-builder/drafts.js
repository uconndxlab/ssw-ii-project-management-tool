import { state } from './state.js';

// Unsaved edits by section: { fields, baseline, version }. `fields` is the form now and `baseline` the form as saved,
// both as query strings; `version` is the saved version the edits were made on.
// They're kept for this tab, so a reload doesn't lose them. If someone saved the section meanwhile, `version` is
// out of date and saving asks first, like any other conflict.
const storageKey = `report-builder:drafts:${window.location.pathname}`;
const drafts = restoreDrafts();
let revision = drafts.size > 0 ? 1 : 0;
let saving = false;
// The section whose save is on its way.
let sentId = null;

function restoreDrafts() {
    try {
        return new Map(JSON.parse(sessionStorage.getItem(storageKey)));
    } catch {
        // Storage may be blocked or contain invalid JSON.
        return new Map();
    }
}

function storeDrafts() {
    try {
        if (drafts.size === 0) {
            sessionStorage.removeItem(storageKey);
        } else {
            sessionStorage.setItem(storageKey, JSON.stringify([...drafts]));
        }
    } catch {
        // Keep them in memory when storage is unavailable or full.
    }
}

// The form as the server reads it. A date left on its default is sent blank, so it keeps following the report's dates.
function formFields() {
    const fields = new URLSearchParams();
    const defaults = new Map([...state.editorForm.querySelectorAll('[data-default-value]')].map((field) => [field.name, field.dataset.defaultValue]));
    new FormData(state.editorForm).forEach((value, name) => {
        if (name.startsWith('config[')) {
            fields.append(name, defaults.get(name) === value ? '' : value);
        }
    });

    return fields.toString();
}

// Values by field name. List rows collapse into their list, so adding a row and taking it out again is no change.
function valuesByName(fields) {
    const values = new Map();
    new URLSearchParams(fields).forEach((value, name) => {
        const row = name.match(/^(.+)\[row-[^\]]+\]\[(\w+)\]$/);
        if (row && (row[2] === '_delete' || value.trim() === '')) {
            return;
        }
        const key = row ? row[1] : name;
        values.set(key, [...(values.get(key) ?? []), value.trim()]);
    });

    return values;
}

function changedNames(before, after) {
    const old = valuesByName(before);
    const now = valuesByName(after);

    return [...new Set([...old.keys(), ...now.keys()])].filter((name) => {
        return JSON.stringify(old.get(name)) !== JSON.stringify(now.get(name));
    });
}

export function draftRevision() {
    return revision;
}

export function draftsJson() {
    return JSON.stringify(Object.fromEntries([...drafts].map(([id, draft]) => [id, draft.fields])));
}

export function draftIds() {
    return [...drafts.keys()];
}

export function getDraft(id) {
    return drafts.get(id);
}

// Call once the section's form is on screen: what it holds now is the saved state, unless it opened on a draft.
export function trackSection(id, version) {
    const draft = drafts.get(id);
    state.openSection = { id, version: draft?.version ?? version, baseline: draft?.baseline ?? formFields() };
    syncUnsaved();
}

// Returns whether the open form changed since the last call.
export function captureDraft() {
    const open = state.openSection;
    if (!open) {
        return false;
    }
    const fields = formFields();
    if (fields === (drafts.get(open.id)?.fields ?? open.baseline)) {
        return false;
    }
    // An undo while the section is saving has to be kept: once that save lands, the undo is the unsaved change.
    if (open.id !== sentId && changedNames(open.baseline, fields).length === 0) {
        drafts.delete(open.id);
    } else {
        drafts.set(open.id, { fields, baseline: open.baseline, version: open.version });
    }
    revision += 1;
    syncUnsaved();

    return true;
}

export function dropDraft(id) {
    if (drafts.delete(id)) {
        revision += 1;
    }
    syncUnsaved();
}

export function draftSent(id) {
    sentId = id;
}

export function draftNotSaved(id) {
    sentId = null;
    const draft = drafts.get(id);
    if (draft && changedNames(draft.baseline, draft.fields).length === 0) {
        dropDraft(id);
    }
}

// `fields` is what was sent. Anything typed while it was saving stays unsaved, now measured against the new version.
export function draftSaved(id, fields, version) {
    sentId = null;
    const draft = drafts.get(id);
    drafts.delete(id);
    if (draft && changedNames(fields, draft.fields).length > 0) {
        drafts.set(id, { fields: draft.fields, baseline: fields, version });
    }
    if (state.openSection?.id === id) {
        state.openSection = { id, version, baseline: fields };
        captureDraft();
    }
    syncUnsaved();
}

export function setSaving(value) {
    saving = value;
    syncUnsaved();
}

function setStatus(element, text, unsaved) {
    if (element.textContent !== text) {
        element.textContent = text;
    }
    element.classList.toggle('is-unsaved', unsaved);
}

// The toolbar's counts. The export check lists the same errors and warnings, so they're counted from there.
export function syncChecks() {
    const button = state.shell.querySelector('[data-builder-checks]');
    const check = state.shell.querySelector('[data-export-check]');
    const counts = {
        unsaved: [drafts.size, 'unsaved section', 'unsaved sections'],
        errors: [check.querySelectorAll('[data-check-fix]').length, 'error', 'errors'],
        warnings: [check.querySelectorAll('[data-check-warnings] .report-check-row').length, 'warning', 'warnings'],
    };
    const words = [];
    Object.entries(counts).forEach(([name, [count, one, many]]) => {
        const mark = button.querySelector(`[data-checks="${name}"]`);
        mark.hidden = count === 0;
        mark.querySelector('span').textContent = String(count);
        if (count > 0) {
            words.push(`${count} ${count === 1 ? one : many}`);
        }
    });
    button.querySelector('[data-checks-ready]').hidden = words.length > 0;
    button.title = words.join(', ') || 'Ready to export';
    button.setAttribute('aria-label', button.title);
    button.hidden = state.shell.querySelector('[data-outline-item]') === null;
}

// Redraws replace the list and the pages, so this runs after each one as well as after each edit.
export function syncUnsaved() {
    storeDrafts();
    const count = drafts.size;
    const openUnsaved = drafts.has(state.openSection?.id);
    setStatus(state.shell.querySelector('[data-builder-status]'), saving ? 'Saving…' : '', false);
    syncChecks();
    state.shell.querySelectorAll('[data-section-status]').forEach((element) => {
        setStatus(element, saving ? 'Saving…' : openUnsaved ? 'Unsaved changes' : 'All changes saved', !saving && openUnsaved);
    });
    state.shell.querySelectorAll('[data-save-section], [data-discard-section]').forEach((button) => {
        button.disabled = saving || !openUnsaved;
    });
    const saveAll = state.shell.querySelector('[data-save-all]');
    saveAll.hidden = count === 0;
    saveAll.disabled = saving;
    state.shell.querySelectorAll('[data-unsaved-mark]').forEach((mark) => {
        mark.hidden = !drafts.has(mark.dataset.unsavedMark);
    });
    markEditedFields();
}

function editedUnit(name) {
    const form = state.editorForm;
    // The last one: a switch sends a hidden "off" value first, outside its own row.
    const control = [...form.elements].findLast((element) => element.name === name)
        ?? form.querySelector(`[data-inline-string-list][data-name="${CSS.escape(name)}"], [data-missing-picks][data-names~="${CSS.escape(name)}"]`);

    return control?.closest('[data-group]')
        ?? control?.closest('[data-form-field], .form-switch, [data-inline-string-list]')
        // A removed group has no field left to mark.
        ?? form.querySelector('[data-groups-field]');
}

function markEditedFields() {
    const form = state.editorForm;
    form.querySelectorAll('[data-edited]').forEach((mark) => mark.remove());
    const draft = drafts.get(state.openSection?.id);
    const units = new Set(draft ? changedNames(draft.baseline, draft.fields).map(editedUnit) : []);
    units.delete(null);
    units.forEach((unit) => {
        const mark = document.createElement('span');
        mark.className = 'report-unsaved';
        mark.dataset.edited = '';
        mark.title = 'Edited';
        mark.innerHTML = '<span class="visually-hidden">Edited</span>';
        unit.querySelector('.report-bullet-group-name, .form-label, .form-check-label')?.append(mark);
    });
    form.querySelectorAll('[data-editor-group]').forEach((group) => {
        group.querySelector('[data-group-edited]').hidden = ![...units].some((unit) => group.contains(unit));
    });
}
