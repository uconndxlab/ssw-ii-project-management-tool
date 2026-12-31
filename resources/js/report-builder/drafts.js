import { state } from './state.js';
import { outdated, outdatedIds, syncMarks, syncNotices, waitingForReport } from './viewed.js';

// Unsaved edits by section: { fields, baseline, version }. `fields` is the form now and `baseline` the form as saved,
// both as query strings; `version` is the saved version the edits were made on.
// They're kept for this person in this tab, so a reload or signing in again doesn't lose them. If someone saved the
// section meanwhile, `version` is out of date and a refresh lays these edits on the newest saved fields.
const storageKey = `report-builder:drafts:${state.live?.user}:${window.location.pathname}`;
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

// The report may have changed since these edits were stored. Returns whether any belonged to a section that is gone.
export function checkRestoredDrafts() {
    const count = drafts.size;
    for (const [id, draft] of drafts) {
        if (!(id in state.live.versions)) {
            drafts.delete(id);
        } else if (draft.version !== state.live.versions[id]) {
            state.olderDrafts.add(id);
        }
    }
    storeDrafts();

    return drafts.size < count;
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
function formFields(form = state.editorForm) {
    const fields = new URLSearchParams();
    const defaults = new Map([...form.querySelectorAll('[data-default-value]')].map((field) => [field.name, field.dataset.defaultValue]));
    new FormData(form).forEach((value, name) => {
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

export function draftsJson(except = null, replacement = null) {
    const fields = Object.fromEntries([...drafts].map(([id, draft]) => [id, draft.fields]));
    if (except) {
        delete fields[except];
        if (replacement) {
            fields[except] = replacement.fields;
        }
    }

    return JSON.stringify(fields);
}

// What a field, checklist or list holds, in the words the form shows.
function shownValues(unit) {
    const values = [...unit.querySelectorAll('input, select, textarea')].flatMap((control) => {
        if (!control.name || control.matches(':disabled')) {
            return [];
        }
        if (control.type === 'hidden') {
            return control.closest('[data-missing-pick]')?.querySelector('span').textContent ?? [];
        }
        if (control.role === 'switch') {
            return control.checked ? 'On' : 'Off';
        }
        if (['checkbox', 'radio'].includes(control.type)) {
            return control.checked ? (control.closest('label') ?? unit.querySelector(`label[for="${CSS.escape(control.id)}"]`)).textContent : [];
        }
        if (control instanceof HTMLSelectElement) {
            return control.selectedOptions[0]?.textContent ?? [];
        }
        if (control.type === 'date' && control.value) {
            return new Date(`${control.value}T00:00`).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
        }

        // An empty text field prints its default, which is its placeholder. An empty list row prints nothing.
        return control.value || (control.matches('[data-text-default]') ? control.placeholder : []);
    }).map((value) => value.trim()).filter(Boolean);

    return values.length ? values : ['None'];
}

// Row and group indexes belong to one version of the form. Never splice them into someone else's list.
export function mergeDraft(id, form, version) {
    const draft = drafts.get(id);
    const baseline = formFields(form);
    const names = new Map();
    form.querySelectorAll('[data-checklist]').forEach((list) => {
        const controls = [...list.querySelectorAll('[name]')];
        controls.forEach((control) => names.set(control.name, controls[0].name));
    });
    const unit = (name) => {
        if (name.startsWith('config[groups]')) {
            return 'config[groups]';
        }
        return names.get(name) ?? name.replace(/\[row-[^\]]+\]\[\w+\]$/, '');
    };
    const mine = new Set(changedNames(draft.baseline, draft.fields).map(unit));
    const theirs = new Set(changedNames(draft.baseline, baseline).map(unit));
    const merged = new URLSearchParams();
    for (const [source, edited] of [[baseline, false], [draft.fields, true]]) {
        new URLSearchParams(source).forEach((value, name) => {
            if (mine.has(unit(name)) === edited) {
                merged.append(name, value);
            }
        });
    }

    const fields = merged.toString();
    const remaining = new Set(changedNames(baseline, fields).map(unit));
    // Each clash: the field's label, and the other version as [name, values] pairs.
    const conflicts = [...remaining].filter((name) => theirs.has(name)).map((name) => {
        const field = [...form.elements].findLast((control) => control.name === name);
        const unit = name === 'config[groups]'
            ? form.querySelector('[data-groups-field]')
            : field?.closest('[data-form-field], .form-switch') ?? form.querySelector(`[data-inline-string-list][data-name="${CSS.escape(name)}"]`);
        const label = unit?.querySelector('.form-label, .form-check-label')?.firstChild.textContent.trim()
            || name.split('[')[1].split(']')[0].replaceAll('_', ' ').replace(/^./, (letter) => letter.toUpperCase());
        const parts = unit ? [...unit.querySelectorAll('[data-group], .report-org-end')] : [];

        return {
            label,
            theirs: parts.length
                ? parts.map((part) => [part.querySelector('.report-bullet-group-name, .form-label').textContent.trim(), shownValues(part)])
                : [[label, unit ? shownValues(unit) : ['None']]],
        };
    });

    return { draft: remaining.size ? { fields, baseline, version } : null, conflicts };
}

export function applyMerge(id, { draft, conflicts }) {
    state.olderDrafts.delete(id);
    if (draft) {
        drafts.set(id, draft);
        state.merged.set(id, conflicts);
    } else {
        drafts.delete(id);
        state.merged.delete(id);
    }
    revision += 1;
    storeDrafts();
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
    if (draft && draft.version !== version) {
        state.olderDrafts.add(id);
        syncMarks();
    }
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
    state.merged.delete(id);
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
    const { list, settings } = state.live.waiting;
    const sections = outdatedIds();
    const updates = new Set([...state.updates.keys(), ...sections]).size + Number(waitingForReport());
    const reasons = [
        state.updates.size && `${state.updates.size} updated`, sections.length && `${sections.length} outdated`,
        list && 'section list changed', settings && 'report settings changed',
    ].filter(Boolean).join(', ');
    const counts = {
        updates: [updates, 'change', 'changes'],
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
            words.push(name === 'updates' ? reasons : `${count} ${count === 1 ? one : many}`);
        }
    });
    button.querySelector('[data-checks-ready]').hidden = words.length > 0;
    button.title = words.join(', ') || 'Ready to export';
    button.setAttribute('aria-label', button.title);
    button.hidden = !updates && state.shell.querySelector('[data-outline-item]') === null;
}

// Redraws replace the list and the pages, so this runs after each one as well as after each edit.
export function syncUnsaved() {
    storeDrafts();
    for (const id of [...state.olderDrafts, ...state.merged.keys()]) {
        if (!drafts.has(id)) {
            state.olderDrafts.delete(id);
            state.merged.delete(id);
        }
    }
    const count = drafts.size;
    const openUnsaved = drafts.has(state.openSection?.id);
    setStatus(state.shell.querySelector('[data-builder-status]'), saving ? 'Saving…' : '', false);
    syncChecks();
    state.shell.querySelectorAll('[data-section-status]').forEach((element) => {
        setStatus(element, saving ? 'Saving…' : openUnsaved ? 'Unsaved changes' : 'All changes saved', !saving && openUnsaved);
    });
    state.shell.querySelectorAll('[data-save-section], [data-discard-section]').forEach((button) => {
        button.disabled = saving || !openUnsaved || (button.hasAttribute('data-save-section') && outdated(state.openSection?.id));
    });
    const saveAll = state.shell.querySelector('[data-save-all]');
    saveAll.hidden = count === 0;
    saveAll.disabled = saving;
    state.shell.querySelectorAll('[data-unsaved-mark]').forEach((mark) => {
        mark.hidden = !drafts.has(mark.dataset.unsavedMark);
    });
    syncNotices();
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
