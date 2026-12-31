import { initializeInlineStringList } from '../inline-string-list.js';
import { guardLinks } from '../leave-guard.js';
import { syncVerticalEdges } from '../table-scroll.js';
import { disposeTooltips, initTooltips } from '../tooltips.js';
import { bindScrollRegion, cancelJump, markInView, scrollToBlock, slidePaper, updatePaperZoom } from './canvas.js';
import { highlight, outlineIds, outlineItems, sectionName } from './outline.js';
import { applyMerge, captureDraft, draftIds, draftNotSaved, draftSaved, draftSent, draftsJson, dropDraft, getDraft, mergeDraft, setSaving, trackSection } from './drafts.js';
import { syncExportCheck } from './export-check.js';
import { syncIssues } from './issues.js';
import { loadEditor, loadPreview, refreshPreview, sendChange } from './preview.js';
import { announce, blockUrl, editorUrl, request, toast } from './request.js';
import { state } from './state.js';
import { outdated, removed } from './viewed.js';

function syncChecklist(list, changed) {
    const all = list.querySelector('[data-checklist-all]');
    const options = [...list.querySelectorAll('.report-checklist-options input[type="checkbox"]')];
    if (all && changed === all) {
        options.forEach((option) => option.checked = all.checked);
    } else if (changed) {
        const children = changed.closest('.report-checklist-options fieldset > *, .report-checklist-options > *').nextElementSibling;
        if (children?.matches('fieldset')) {
            children.querySelectorAll('input').forEach((option) => option.checked = changed.checked);
        }
        let group = changed.checked ? changed.closest('.report-checklist-options fieldset') : null;
        while (group) {
            group.previousElementSibling.querySelector('input').checked = true;
            group = group.parentElement.closest('.report-checklist-options fieldset');
        }
    }
    const shown = options.filter((option) => !option.matches(':disabled'));
    const count = shown.filter((option) => option.checked).length;
    if (all) {
        all.checked = count === shown.length;
        all.indeterminate = count > 0 && count < shown.length;
    }
    list.querySelector('[data-checklist-count]').textContent = `${count} of ${shown.length}`;
    list.querySelectorAll('[data-checklist-toggle]').forEach((toggle) => {
        const group = list.querySelector(`#${CSS.escape(toggle.getAttribute('aria-controls'))}`);
        const rows = shown.filter((option) => group.contains(option));
        toggle.querySelector('[data-checklist-tally]').textContent = `${rows.filter((row) => row.checked).length} of ${rows.length}`;
    });
}

// Rows below the chosen level leave the list, the counts and what gets saved. They keep their ticks for switching back.
function showChecklistGroups(list) {
    const level = Number(list.parentElement.querySelector('[data-checklist-detail] input:checked').value);
    list.querySelectorAll('[data-checklist-toggle]').forEach((toggle) => {
        const group = list.querySelector(`#${CSS.escape(toggle.getAttribute('aria-controls'))}`);
        group.disabled = Number(group.dataset.level) > level;
        group.hidden = group.disabled || toggle.getAttribute('aria-expanded') === 'false';
        toggle.hidden = group.disabled;
    });
    const region = list.querySelector('.report-scroll');
    syncVerticalEdges(region.parentElement, region);
}

// The level isn't saved. A table opens at the deepest level it prints, and rows below that start out matching their parent.
// Picks from the same section's previous form win, so hidden rows keep their ticks.
function initChecklistLevel(list, picks) {
    const levels = [...list.parentElement.querySelectorAll('[data-checklist-detail] input')];
    if (levels.length === 0) {
        return;
    }
    const options = [...list.querySelectorAll('[data-depth]')];
    const ticked = options.filter((option) => option.checked).map((option) => Number(option.dataset.depth));
    const deepest = ticked.length > 0 ? Math.max(...ticked) : levels.length - 1;
    levels[deepest].checked = true;
    options.filter((option) => Number(option.dataset.depth) > deepest).forEach((option) => {
        option.checked = option.closest('fieldset').previousElementSibling.querySelector('input').checked;
    });
    options.forEach((option) => option.checked = picks.get(option.name + option.value) ?? option.checked);
    levels.filter((level) => picks.get(level.name + level.value)).forEach((level) => level.checked = true);
    showChecklistGroups(list);
}

function initNewReportModal() {
    const modal = document.getElementById('report-new-modal');
    if (!modal) {
        return;
    }
    const list = modal.querySelector('[data-checklist]');
    syncChecklist(list);
    list.addEventListener('change', (event) => syncChecklist(list, event.target));
    list.querySelectorAll('.report-scroll').forEach(bindScrollRegion);
    modal.addEventListener('hide.bs.modal', () => {
        if (modal.contains(document.activeElement)) {
            document.activeElement.blur();
        }
    });
    if (modal.hasAttribute('data-open-on-load')) {
        document.querySelector('[data-bs-target="#report-new-modal"]').click();
    }
}

initNewReportModal();

function settingsEdited() {
    return [...state.settingsModal.querySelector('form').elements].some((field) => {
        return field.type === 'checkbox' ? field.checked !== field.defaultChecked : field.value !== (field.defaultValue ?? field.value);
    });
}

export function initEditor() {
    const collapsedGroupsKey = 'report-builder:collapsed-groups';
    const collapsedGroups = new Set();
    try {
        const saved = JSON.parse(localStorage.getItem(collapsedGroupsKey));
        if (Array.isArray(saved)) {
            saved.forEach((key) => collapsedGroups.add(key));
        }
    } catch {
        // Storage may be blocked or contain invalid JSON.
    }
    let previewTimer = null;
    let savingSections = false;
    // Groups opened by code (to show an error), so their toggle event isn't saved as the user's choice.
    const revealedGroups = new WeakSet();

    function revealGroup(field) {
        const group = field.closest('details[data-editor-group]');
        if (group && !group.open) {
            revealedGroups.add(group);
            group.open = true;
        }
    }

    function syncPeoplePicker(select) {
        const picker = select.closest('.report-module-editor')?.querySelector('[data-people-picker]');
        if (!(picker instanceof HTMLElement)) {
            return;
        }

        const custom = select.value === 'custom';
        picker.hidden = !custom;
        picker.querySelectorAll('input, select, textarea').forEach((field) => {
            if (field instanceof HTMLInputElement || field instanceof HTMLSelectElement || field instanceof HTMLTextAreaElement) {
                field.disabled = !custom;
            }
        });
    }

    function prepareFields(form, picks) {
        form.querySelectorAll('[data-people-source]').forEach(syncPeoplePicker);
        form.querySelectorAll('[data-checklist-all]').forEach((all) => {
            const list = all.closest('[data-checklist]');
            initChecklistLevel(list, picks);
            syncChecklist(list);
        });
    }

    function mountEditor(html, keepPicks = false) {
        if (!(state.editorForm instanceof HTMLFormElement)) {
            return;
        }

        const picks = new Map(keepPicks
            ? [...state.editorForm.querySelectorAll('[data-checklist-detail] input, [data-depth]')].map((input) => [input.name + input.value, input.checked])
            : []);
        disposeTooltips(state.editorForm);
        state.editorForm.innerHTML = html;
        state.editorForm.querySelectorAll('script').forEach((script) => script.remove());
        state.editorForm.querySelectorAll('details[data-editor-group]').forEach((group) => {
            if (collapsedGroups.has(group.dataset.editorGroup) && !group.querySelector('.is-invalid, [data-field-error]')) {
                group.open = false;
            }
        });
        prepareFields(state.editorForm, picks);
        state.editorForm.querySelectorAll('.report-scroll').forEach(bindScrollRegion);
        state.editorForm.querySelectorAll('[data-default-group]').forEach((group) => syncDefaults(group));
        syncPeriodDisplay();
        state.editorForm.querySelectorAll('[data-provider-option]').forEach((option) => {
            if (option instanceof HTMLElement) {
                syncProviderFollow(option);
            }
        });
        state.editorForm.querySelectorAll('[data-inline-string-list]').forEach((list) => initializeInlineStringList(list));
        initTooltips(state.editorForm);
    }

    function focusFirstField() {
        if (!(state.editorForm instanceof HTMLFormElement)) {
            return;
        }

        const field = state.editorForm.querySelector(
            'details[data-editor-group]:not([open]) > summary, input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea:not(:disabled)',
        );
        if (field instanceof HTMLElement) {
            field.focus();
        }
    }

    function setNav(payload) {
        state.currentBlockId = payload.block_id ?? null;
        state.nextBlockId = payload.next_block_id ?? null;
        state.prevBlockId = payload.prev_block_id ?? null;
        if (state.drawerTitle) {
            state.drawerTitle.textContent = payload.label || 'Section';
        }
        if (state.subtitleEl) {
            const position = payload.index && payload.total ? `Section ${payload.index} of ${payload.total}` : '';
            state.subtitleEl.textContent = [position, payload.subtitle].filter(Boolean).join(' · ');
        }
        if (state.prevButton instanceof HTMLButtonElement) {
            state.prevButton.disabled = !state.prevBlockId;
        }
        if (state.nextButton instanceof HTMLButtonElement) {
            state.nextButton.disabled = !state.nextBlockId;
        }
        if (state.drawerSelect instanceof HTMLSelectElement && document.activeElement !== state.drawerSelect) {
            state.drawerSelect.replaceChildren();
            (payload.nav_items || []).forEach((item) => {
                const option = document.createElement('option');
                option.value = item.id;
                option.textContent = `${item.index}. ${item.label}${item.subtitle ? ` — ${item.subtitle}` : ''}`;
                option.selected = item.id === payload.block_id;
                state.drawerSelect.append(option);
            });
        } else if (state.drawerSelect instanceof HTMLSelectElement) {
            state.drawerSelect.value = payload.block_id || state.drawerSelect.value;
        }
    }

    function syncNavFromOutline() {
        if (!state.currentBlockId || !state.blockDrawer?.classList.contains('is-open')) {
            return;
        }

        const items = outlineItems();
        const index = items.findIndex((item) => item.dataset.outlineItem === state.currentBlockId);
        if (index < 0) {
            return;
        }

        const navItems = items.map((item, position) => ({
            id: item.dataset.outlineItem,
            index: position + 1,
            label: item.dataset.blockLabel || 'Section',
            subtitle: item.dataset.blockSubtitle || '',
        }));
        const current = navItems[index];
        setNav({
            block_id: current.id,
            label: current.label,
            subtitle: current.subtitle,
            index: current.index,
            total: navItems.length,
            prev_block_id: navItems[index - 1]?.id ?? null,
            next_block_id: navItems[index + 1]?.id ?? null,
            nav_items: navItems,
        });
    }

    function isTypedField(target) {
        if (target instanceof HTMLTextAreaElement) {
            return true;
        }

        return target instanceof HTMLInputElement
            && ['text', 'search', 'email', 'url', 'tel', 'number', 'password'].includes(target.type);
    }

    // Typing waits for a pause before the pages redraw; a click redraws them at once.
    function noteEdit(wait) {
        if (wait) {
            state.typingUntil = Date.now() + 400;
        }
        if (!captureDraft()) {
            return;
        }
        clearTimeout(previewTimer);
        previewTimer = setTimeout(refreshPreview, wait ? 400 : 0);
    }

    // Saves these sections one by one. One that someone else changed or removed is skipped and named at the end.
    async function saveSections(ids) {
        if (savingSections || state.refreshing || ids.length === 0) {
            return;
        }

        savingSections = true;
        // Save turns off once everything is saved; without this the keyboard focus would be lost with it.
        if (document.activeElement?.matches('[data-save-section], [data-save-all]')) {
            (state.currentBlockId ? state.blockDrawer.querySelector('.form-drawer-panel') : state.canvasRoot).focus({ preventScroll: true });
        }
        setSaving(true);
        const refuse = (id, reason, errors = {}) => {
            const message = document.createElement('div');
            message.textContent = `${sectionName(id)} wasn't saved. ${reason}`;
            if (id !== state.openSection?.id) {
                const button = document.createElement('button');
                button.className = 'btn btn-outline-primary btn-sm d-block mt-2';
                button.type = 'button';
                button.textContent = 'Go to section';
                button.addEventListener('click', () => {
                    button.closest('.app-toast').querySelector('.app-toast-close').click();
                    // Errors are keyed like "config.period".
                    void showField(id, Object.keys(errors)[0]?.split('.')[1]);
                });
                message.append(button);
            }
            toast(message, 'danger');
        };
        const stale = [];
        let conflict = false;
        let saved = 0;
        for (const id of ids) {
            const draft = getDraft(id);
            // Undone or removed while an earlier section was saving.
            if (!draft) {
                continue;
            }
            if (outdated(id)) {
                stale.push({ id, removed: removed(id) });
                continue;
            }
            // A value the field can't hold, like the year 2026.5: the browser points at it.
            if (id === state.openSection?.id && !state.editorForm.reportValidity()) {
                refuse(id, 'Check the highlighted field.');
                continue;
            }
            const { fields, version } = draft;
            const body = new URLSearchParams(fields);
            body.set('version', version);
            draftSent(id);
            const payload = await sendChange(blockUrl(id), 'PUT', body, { reportStale: true, reportInvalid: true, failure: 'The section could not be saved.' });
            if (payload?.canvas_html) {
                draftSaved(id, fields, payload.version);
                saved += 1;
                continue;
            }
            draftNotSaved(id);
            if (!payload) {
                break;
            }
            if (payload.stale) {
                conflict = true;
                if (payload.stale === 'removed') {
                    stale.push({ id, removed: true });
                } else {
                    state.olderDrafts.add(id);
                }
            } else {
                refuse(id, payload.invalid, payload.errors);
            }
        }
        savingSections = false;
        setSaving(false);
        syncExportCheck();
        if (saved > 0) {
            announce(saved === 1 ? 'Section saved' : `${saved} sections saved`);
        }
        if (conflict) {
            await loadPreview();
        }
        if (stale.length) {
            const reasons = stale.map(({ id, removed }) => removed
                ? `${sectionName(id)} was removed. Refresh the section list.`
                : `${sectionName(id)} is outdated. Refresh before saving.`);
            toast(reasons.join(' '), 'info');
        }
    }

    // Swaps the open form for the saved section. The edits are only let go once that has loaded, and nothing can be
    // typed or saved meanwhile.
    async function restoreSaved(id) {
        savingSections = true;
        state.shell.inert = true;
        const payload = await loadEditor(editorUrl(id), 'The saved section could not be loaded.');
        state.shell.inert = false;
        savingSections = false;
        // Escape may have closed the editor.
        const open = id === state.currentBlockId;
        if (payload) {
            dropDraft(id);
            if (open) {
                showSection(id, payload);
            }
            void refreshPreview();
        }
        if (open) {
            state.blockDrawer.querySelector('.form-drawer-panel').focus({ preventScroll: true });
        }
    }

    async function discardSection() {
        const id = state.currentBlockId;
        const confirmed = await window.appConfirm({
            title: 'Discard changes?',
            record: sectionName(id),
            message: 'Your unsaved changes to this section will be lost.',
            action: 'Discard changes',
            cancelLabel: 'Keep editing',
            icon: 'bi-arrow-counterclockwise',
        });
        if (!confirmed || id !== state.currentBlockId) {
            return;
        }
        await restoreSaved(id);
    }

    // Fills the editor from the saved section, or from its unsaved edits when it has some.
    async function loadSection(id, sequence) {
        const failure = 'That section could not be loaded.';
        const payload = getDraft(id)
            ? (await loadPreview(new URLSearchParams({ active_block_id: id }), { failure }))?.editor
            : await loadEditor(editorUrl(id), failure);
        if (openWasReplaced(sequence) || !payload) {
            return false;
        }

        showSection(id, payload);

        return true;
    }

    function showSection(id, payload) {
        state.openSection = null;
        setNav(payload);
        mountEditor(payload.editor_html);
        trackSection(id, payload.version);
        syncIssues();
        // The list already shows the names of sections with unsaved edits; this response may not.
        syncNavFromOutline();
    }

    // Stage the new baseline off screen. A failed second preview must leave both the old form and its draft intact.
    function mergeSection(id) {
        return {
            id,
            async redraw(payload) {
                // Removed before this refresh: nothing newer to load. Keep the edits on screen and show that it's gone.
                if (payload.waiting.list?.removed.some((section) => section.id === id)) {
                    void loadPreview();
                    return null;
                }
                const form = document.createElement('form');
                form.innerHTML = payload.editor.editor_html;
                prepareFields(form, new Map());
                const merged = mergeDraft(id, form, payload.editor.version);
                const body = new URLSearchParams({
                    setup: payload.setup,
                    active_block_id: id,
                    drafts: draftsJson(id, merged.draft),
                });
                const result = merged.draft
                    ? await request(state.shell.dataset.previewUrl, 'POST', body, { failure: 'The section could not be refreshed.' })
                    : payload;
                if (!result?.editor) {
                    return null;
                }
                applyMerge(id, merged);

                return result;
            },
        };
    }

    async function refresh(parts, id = null, confirmed = []) {
        if (state.refreshing || savingSections) {
            return false;
        }
        const merge = id && getDraft(id) ? mergeSection(id) : null;
        const active = merge ? id : state.currentBlockId;
        const body = new URLSearchParams();
        parts.forEach((part) => body.append('refresh[]', part));
        if (active) {
            body.set('active_block_id', active);
        }

        const focused = document.activeElement;
        state.refreshing = true;
        state.openSequence += 1;
        clearTimeout(previewTimer);
        state.shell.inert = true;
        try {
            const payload = await loadPreview(body, {
                merge, confirmed, refreshed: id ?? (parts.includes('settings') ? 'settings' : 'list'), exporting: parts.includes('all'),
            });
            if (!payload) {
                return false;
            }
            if (active && !outlineIds().includes(active)) {
                closeEditor();
            } else if (payload.editor && (merge || active === id || parts.includes('settings') || parts.includes('all'))) {
                showSection(active, payload.editor);
                if (merge) {
                    if (!state.blockDrawer.classList.contains('is-open')) {
                        slidePaper(() => state.blockDrawer.classList.add('is-open'));
                    }
                    highlight(active);
                    state.editorForm.parentElement.scrollTop = 0;
                }
            }
            if (!parts.includes('all')) {
                announce(merge && state.merged.has(id) ? `Refreshed, with your edits on top. ${state.blockDrawer.querySelector('[data-merge-notice] small').textContent}`.trim()
                    : id ? 'Section refreshed' : 'Report refreshed');
            }
            return true;
        } finally {
            state.shell.inert = false;
            state.refreshing = false;
            const panel = state.blockDrawer.querySelector('.form-drawer-panel');
            const fallback = state.currentBlockId ? panel : state.canvasRoot;
            (focused?.isConnected && focused.getClientRects().length ? focused : fallback).focus({ preventScroll: true });
        }
    }

    function openWasReplaced(sequence) {
        return sequence !== state.openSequence;
    }

    async function openBlock(id, keyboard = false) {
        if (!id) {
            return;
        }

        const sequence = ++state.openSequence;
        if (window.matchMedia('(min-width: 992px)').matches) {
            // Keep the in-view marker on the chosen section while the editor request finishes.
            clearTimeout(state.scrollTimer);
            state.scrollTimer = null;
            state.scrollTarget = id;
            markInView(id);
        }

        if (id === state.currentBlockId && state.blockDrawer?.classList.contains('is-open')) {
            highlight(id);
            updatePaperZoom();
            scrollToBlock(id);
            if (keyboard) {
                focusFirstField();
            }
            return;
        }

        const loaded = await loadSection(id, sequence);
        if (openWasReplaced(sequence)) {
            return;
        }
        if (!loaded) {
            cancelJump();
            if (state.drawerSelect instanceof HTMLSelectElement && state.currentBlockId) {
                state.drawerSelect.value = state.currentBlockId;
            }
            return;
        }

        if (!state.blockDrawer?.classList.contains('is-open')) {
            // The sheets take their final size at once, so the jump below already lines the section up.
            slidePaper(() => state.blockDrawer?.classList.add('is-open'));
        }
        highlight(id);
        scrollToBlock(id);
        if (keyboard) {
            requestAnimationFrame(() => focusFirstField());
        }
    }

    // Opens a section at one field, or at the top when the issue is about the whole section.
    async function showField(id, name) {
        await openBlock(id);
        const field = name ? state.editorForm.querySelector(`[data-field-name="config.${CSS.escape(name)}"]`) : null;
        if (id !== state.currentBlockId || !field) {
            focusFirstField();
            return;
        }
        revealGroup(field);
        field.scrollIntoView({ block: 'center' });
        // Not an icon button: focusing one opens its tooltip.
        field.querySelector('button:not([data-bs-toggle="tooltip"]), input:not([type="hidden"]), select, textarea')?.focus({ preventScroll: true });
    }

    // Unsaved edits stay with the section, so closing never asks.
    function closeEditor() {
        // A section still loading must not reopen the editor after it was closed.
        state.openSequence += 1;
        cancelJump();
        state.currentBlockId = null;
        state.openSection = null;
        highlight(null);
        slidePaper(() => state.blockDrawer?.classList.remove('is-open'));
    }

    // The same notes x-form-field shows after a page load. Returns the first field that has one.
    function showSettingsErrors(form, errors = {}) {
        form.querySelectorAll('[data-field-error]').forEach((note) => note.remove());
        form.querySelectorAll('.is-invalid').forEach((control) => {
            control.classList.remove('is-invalid');
            control.removeAttribute('aria-invalid');
            control.removeAttribute('aria-describedby');
        });
        const controls = Object.entries(errors).map(([name, [message]]) => {
            const field = form.querySelector(`[data-field-name="${CSS.escape(name)}"]`);
            if (!field) {
                return null;
            }
            const control = document.getElementById(field.dataset.controlId);
            const note = document.createElement('div');
            note.className = 'text-danger small mt-1';
            note.id = `${control.id}-error`;
            note.dataset.fieldError = '';
            note.textContent = message;
            field.append(note);
            control.classList.add('is-invalid');
            control.setAttribute('aria-invalid', 'true');
            control.setAttribute('aria-describedby', note.id);

            return control;
        });

        return controls.find(Boolean);
    }

    async function saveSettings(form) {
        if (state.settingsModal.hasAttribute('aria-busy')) {
            return;
        }
        showSettingsErrors(form);
        const sequence = state.openSequence;
        const body = new URLSearchParams(new FormData(form));
        const submittedBlockId = state.currentBlockId;
        if (submittedBlockId) {
            body.set('active_block_id', submittedBlockId);
        }
        const buttons = form.querySelectorAll('[type="submit"], [data-bs-dismiss="modal"]');
        state.settingsModal.setAttribute('aria-busy', 'true');
        buttons.forEach((button) => button.disabled = true);
        // Edits made mid-save would be dropped when the modal closes, so freeze the fields too.
        form.inert = true;
        let payload;
        try {
            payload = await sendChange(state.shell.dataset.settingsUrl, 'PATCH', body, { reportStale: true, reportInvalid: true, failure: 'The settings could not be saved.' });
        } finally {
            state.settingsModal.removeAttribute('aria-busy');
            buttons.forEach((button) => button.disabled = false);
            form.inert = false;
        }
        if (!payload) {
            return;
        }
        if (payload.invalid) {
            const control = showSettingsErrors(form, payload.errors);
            if (control) {
                control.focus();
            } else {
                toast(payload.invalid, 'danger');
            }
            return;
        }
        if (payload.stale) {
            const reload = await window.appConfirm({
                title: 'The report settings were changed elsewhere',
                message: 'Another tab or person saved them first. Reloading shows the latest settings and discards the changes you just made to them.',
                action: 'Reload',
                cancelLabel: 'Keep editing',
                icon: 'bi-arrow-clockwise',
                tone: 'warning',
            });
            if (reload) {
                state.reloading = true;
                window.location.reload();
            }
            return;
        }
        const version = form.querySelector('[data-report-version]');
        version.value = version.defaultValue = String(payload.version);
        for (const field of form.querySelectorAll('input:not([type="hidden"])')) {
            if (field.type === 'checkbox') {
                field.defaultChecked = body.has(field.name, field.value);
            } else {
                field.defaultValue = body.get(field.name);
            }
        }
        state.settingsDialog.hide();
        // The open form shows the report's dates as its defaults, so it needs the new ones.
        // The returned editor belongs to the section open at submit; never mount it over another one.
        if (payload.editor_html && submittedBlockId === state.currentBlockId && !openWasReplaced(sequence)) {
            state.openSection = null;
            mountEditor(payload.editor_html, true);
            trackSection(submittedBlockId, payload.editor_version);
            syncIssues();
        }
        announce('Report settings saved');
    }

    function syncDefaults(group, reset = false) {
        const fields = [...group.querySelectorAll('[data-default-value], :scope > [data-text-default]')];
        if (reset) {
            fields.forEach((field) => {
                field.value = field.dataset.defaultValue ?? '';
            });
            fields[0]?.focus();
        }
        group.querySelector('[data-reset-note]').hidden = fields.every((field) => {
            const value = field.value.trim();
            return field.hasAttribute('data-text-default')
                ? value === '' || value === field.placeholder
                : value === field.dataset.defaultValue;
        });
        if (group.matches('[data-period-editor]')) {
            syncPeriodFeedback(group);
        }
    }

    function updateTextDefault(name, nextDefault) {
        const field = state.editorForm.elements.namedItem(`config[${name}]`);
        if (field.value.trim() === field.placeholder || field.value.trim() === nextDefault) {
            field.value = '';
        }
        field.placeholder = nextDefault;
        const group = field.closest('[data-default-group]');
        group.querySelector('[data-default-label]').textContent = nextDefault;
        syncDefaults(group);
    }

    function syncProviderFollow(option) {
        const box = option.querySelector('input[type="checkbox"]');
        const follow = option.querySelector('[data-provider-follow]');
        if (follow instanceof HTMLElement && box instanceof HTMLInputElement) {
            follow.hidden = !box.checked;
        }
    }

    function syncPeriodDisplay() {
        const display = state.editorForm.querySelector('[data-period-display]');
        const custom = state.editorForm.querySelector('[data-period-custom]');
        if (custom instanceof HTMLElement) {
            custom.hidden = !(display instanceof HTMLSelectElement && display.value === 'custom');
        }
    }

    function syncPeriodFeedback(root) {
        const start = root.querySelector('[data-period-start]');
        const end = root.querySelector('[data-period-end]');
        if (!(start instanceof HTMLInputElement) || !(end instanceof HTMLInputElement)) {
            return;
        }

        // The pickers start on the report dates; a blank picker also falls back to them.
        const reportStart = start.dataset.defaultValue;
        const reportEnd = end.dataset.defaultValue;
        const startValue = start.value || reportStart;
        const endValue = end.value || reportEnd;
        const overridden = startValue !== reportStart || endValue !== reportEnd;
        const invalid = overridden && startValue !== '' && endValue !== '' && endValue < startValue;
        const dates = invalid ? [reportStart, reportEnd] : [startValue, endValue];
        const format = new Intl.DateTimeFormat('en-US', { dateStyle: 'long', timeZone: 'UTC' });
        const range = dates.filter(Boolean).map((date) => format.format(new Date(date))).join(' – ');
        updateTextDefault('period_label_override', range || 'Reporting period not set');
    }

    function handleEditorClick(target) {
        const addGroup = target.closest('[data-add-group]');
        if (addGroup instanceof HTMLElement) {
            const editor = addGroup.closest('[data-grouped-bullets-editor]');
            const groups = editor?.querySelector('[data-groups]');
            const template = editor?.querySelector(`template[data-group-template="${CSS.escape(addGroup.dataset.addGroup || '')}"]`);
            if (!groups || !(template instanceof HTMLTemplateElement)) {
                return false;
            }
            const index = Number(groups.getAttribute('data-next-index') || '0');
            groups.setAttribute('data-next-index', String(index + 1));
            // The server renders each addable group once with an __INDEX__ placeholder.
            const holder = document.createElement('div');
            holder.innerHTML = template.innerHTML.replaceAll('__INDEX__', String(index));
            const group = holder.firstElementChild;
            if (!(group instanceof HTMLElement)) {
                return false;
            }
            groups.append(group);
            group.querySelectorAll('[data-inline-string-list]').forEach((list) => initializeInlineStringList(list));
            initTooltips(group);
            addGroup.hidden = true;
            const menu = editor.querySelector('[data-add-group-menu]');
            if (menu) {
                menu.hidden = !menu.querySelector('[data-add-group]:not([hidden])');
            }
            group.querySelector('[data-inline-string-add]')?.focus();
            return true;
        }

        const removeGroup = target.closest('[data-remove-group]');
        if (removeGroup) {
            const group = removeGroup.closest('[data-group]');
            const owner = removeGroup.closest('[data-grouped-bullets-editor]');
            if (!(group instanceof HTMLElement) || !owner) {
                return false;
            }
            const groupKey = group.dataset.group || '';
            disposeTooltips(group);
            group.remove();
            const button = owner.querySelector(`[data-add-group="${CSS.escape(groupKey)}"]`);
            const menu = owner.querySelector('[data-add-group-menu]');
            if (button instanceof HTMLElement && menu instanceof HTMLElement) {
                button.hidden = false;
                menu.hidden = false;
                menu.querySelector('[data-bs-toggle="dropdown"]')?.focus();
            }
            return true;
        }

        const removeMissing = target.closest('[data-remove-missing]');
        if (removeMissing) {
            const note = removeMissing.closest('[data-missing-picks]');
            const all = removeMissing.dataset.removeMissing === 'all';
            (all ? note.querySelectorAll('[data-missing-pick]') : [removeMissing.closest('[data-missing-pick]')]).forEach((row) => row.remove());
            const left = note.querySelectorAll('[data-missing-pick]').length;
            note.hidden = left === 0;
            note.querySelector('[data-remove-missing="all"]')?.toggleAttribute('hidden', left < 2);
            (note.querySelector('[data-missing-pick] button') ?? note.closest('[data-form-field]').querySelector('input:not([type="hidden"])'))?.focus();
            return true;
        }

        const reset = target.closest('[data-reset-default]');
        if (reset) {
            syncDefaults(reset.closest('[data-default-group]'), true);
            return true;
        }

        return false;
    }

    function handleDrawerClick(target) {
        if (target.closest('#report-block-drawer [data-form-drawer-close]')) {
            closeEditor();
            return true;
        }

        if (target.closest('[data-save-section]')) {
            void saveSections([state.currentBlockId]);
            return true;
        }

        if (target.closest('[data-discard-section]')) {
            void discardSection();
            return true;
        }

        if (target.closest('[data-save-all]')) {
            void saveSections(draftIds());
            return true;
        }

        if (target.closest('[data-block-editor-form]') && handleEditorClick(target)) {
            noteEdit(false);
            return true;
        }

        return false;
    }

    function openSettings() {
        const tooltip = window.bootstrap?.Tooltip?.getInstance(state.settingsButton);
        tooltip?.hide();
        state.settingsDialog.show();
    }

    function handleNavigationClick(target) {
        if (target.closest('[data-drawer-prev]') && state.prevBlockId) {
            openBlock(state.prevBlockId);
            return;
        }

        if (target.closest('[data-drawer-next]') && state.nextBlockId) {
            openBlock(state.nextBlockId);
            return;
        }

        const paper = target.closest('[data-open-block]');
        if (paper instanceof HTMLElement && paper.dataset.openBlock && !target.closest('a, button, input, select, textarea, label')) {
            openBlock(paper.dataset.openBlock);
        }
    }

    state.editorForm?.addEventListener('toggle', ({ target }) => {
        if (!(target instanceof HTMLDetailsElement) || !target.hasAttribute('data-editor-group')) {
            return;
        }

        const key = target.dataset.editorGroup;
        const collapsed = !target.open;
        // Restoring the form or revealing an error should leave the saved preference alone; a manual toggle still counts.
        if (revealedGroups.delete(target) || collapsedGroups.has(key) === collapsed) {
            return;
        }
        if (collapsed) {
            collapsedGroups.add(key);
        } else {
            collapsedGroups.delete(key);
        }
        try {
            localStorage.setItem(collapsedGroupsKey, JSON.stringify([...collapsedGroups]));
        } catch {
            // Keep the preference in memory when storage is unavailable.
        }
    }, true);

    state.editorForm?.addEventListener('invalid', ({ target }) => revealGroup(target), true);

    // x-inline-string-list removes its row itself, so look at the form once its own click handler has run.
    state.editorForm?.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('[data-inline-string-remove]')) {
            setTimeout(() => noteEdit(false));
        }
    }, true);

    state.editorForm?.addEventListener('click', (event) => {
        const toggle = event.target.closest('[data-checklist-toggle]');
        if (toggle) {
            toggle.setAttribute('aria-expanded', String(toggle.getAttribute('aria-expanded') === 'false'));
            showChecklistGroups(toggle.closest('[data-checklist]'));
        }
        // A label click focuses its checkbox, and the browser scrolls the list to centre it when it's cut off.
        const label = event.target.closest('.report-checklist-options label');
        if (label && event.target !== label.control) {
            event.preventDefault();
            label.control.focus({ preventScroll: true });
            label.control.click();
        }
    });

    state.shell.addEventListener('change', (event) => {
        const target = event.target;
        if (target instanceof HTMLSelectElement && target.matches('[data-drawer-block-select]') && target.value) {
            openBlock(target.value);
            return;
        }
        if (target instanceof HTMLInputElement && target.matches('[data-text-default]') && target.value.trim() === target.placeholder) {
            target.value = '';
        }
        if (target instanceof HTMLSelectElement && target.matches('[data-people-source]')) {
            updateTextDefault('people_heading', target.selectedOptions[0].dataset.defaultHeading);
            syncPeoplePicker(target);
        }
        if (target instanceof HTMLSelectElement && target.matches('[data-deliverable-source]')) {
            updateTextDefault('heading_override', target.selectedOptions[0].dataset.defaultHeading);
            const missing = target.parentElement.querySelector('[data-missing-choice]');
            if (missing) {
                missing.hidden = target.value !== missing.dataset.missingChoice;
            }
        }
        if (target instanceof HTMLInputElement && target.type === 'checkbox') {
            const list = target.closest('[data-checklist]');
            if (list) {
                syncChecklist(list, target);
            }
            const option = target.closest('[data-provider-option]');
            if (option instanceof HTMLElement) {
                syncProviderFollow(option);
            }
        }
        if (target instanceof HTMLInputElement && target.matches('[data-checklist-detail] input')) {
            const list = target.closest('[data-checklist-detail]').parentElement.querySelector('[data-checklist]');
            showChecklistGroups(list);
            syncChecklist(list);
        }
        if (target instanceof HTMLSelectElement && target.matches('[data-period-display]')) {
            syncPeriodDisplay();
        }
        if (target instanceof Element && target.closest('[data-block-editor-form]')) {
            noteEdit(false);
        }
    });

    state.shell.addEventListener('input', (event) => {
        const target = event.target;
        if (!(target instanceof Element) || !target.closest('[data-block-editor-form]')) {
            return;
        }

        if (target.matches('[data-default-value], [data-text-default]')) {
            syncDefaults(target.closest('[data-default-group]'));
        }
        if (isTypedField(target)) {
            noteEdit(true);
        }
    });

    state.shell.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        if (form.matches('[data-settings-form]')) {
            event.preventDefault();
            saveSettings(form);
            return;
        }

        if (form.matches('[data-block-editor-form]')) {
            event.preventDefault();
            void saveSections(getDraft(state.currentBlockId) ? [state.currentBlockId] : []);
        }
    });

    document.addEventListener('keydown', (event) => {
        // Cmd/Ctrl+S saves everything; the browser's "Save page" dialog is never wanted here.
        if ((event.metaKey || event.ctrlKey) && !event.altKey && event.key.toLowerCase() === 's') {
            event.preventDefault();
            void saveSections(draftIds());
            return;
        }

        if (event.key !== 'Escape' || event.defaultPrevented || !state.blockDrawer?.classList.contains('is-open')) {
            return;
        }

        if (state.settingsModal.classList.contains('show') || state.settingsModal.contains(event.target) || document.querySelector('.dropdown-menu.show:not([hidden])')) {
            return;
        }

        event.preventDefault();
        closeEditor();
    });

    window.addEventListener('beforeunload', (event) => {
        if (draftIds().length === 0 || state.reloading) {
            return;
        }

        event.preventDefault();
        event.returnValue = '';
    });
    guardLinks({
        isDirty: () => draftIds().length > 0 && !state.reloading,
        record: () => state.titleEl.textContent,
        onLeave: () => {
            draftIds().forEach(dropDraft);
            state.reloading = true;
        },
    });
    document.addEventListener('app:session-warning', ({ detail }) => {
        detail.message = [
            draftIds().length > 0 && 'Keep this tab open and your unsaved edits will be here when you sign back in.',
            settingsEdited() && 'Your unsaved changes to the report settings will be lost.',
        ].filter(Boolean).join(' ');
    });
    document.addEventListener('app:session-ended', () => {
        state.reloading = true;
    });
    // The Back button can show this page as it was left, with edits that were discarded.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && state.reloading) {
            window.location.reload();
        }
    });

    // Bootstrap sets aria-hidden before focus leaves; blur first so focus is never inside a hidden dialog.
    state.settingsModal.addEventListener('hide.bs.modal', (event) => {
        if (state.settingsModal.hasAttribute('aria-busy')) {
            event.preventDefault();
            return;
        }
        const form = state.settingsModal.querySelector('form');
        if (settingsEdited()) {
            event.preventDefault();
            // Opened during the Escape press that got here, the dialog would be closed by that same press.
            setTimeout(async () => {
                const confirmed = await window.appConfirm({
                    title: 'Discard changes?',
                    record: 'Report settings',
                    message: 'Your unsaved changes to the report settings will be lost.',
                    action: 'Discard changes',
                    cancelLabel: 'Keep editing',
                    icon: 'bi-arrow-counterclockwise',
                });
                if (confirmed) {
                    form.reset();
                    state.settingsDialog.hide();
                }
            });
            return;
        }
        if (state.settingsModal.contains(document.activeElement)) {
            document.activeElement.blur();
        }
    });
    state.settingsModal.addEventListener('hidden.bs.modal', () => {
        const form = state.settingsModal.querySelector('form');
        form.reset();
        showSettingsErrors(form);
        state.settingsButton.focus();
        setTimeout(() => window.bootstrap.Tooltip.getInstance(state.settingsButton)?.hide());
    });
    if (state.settingsModal.hasAttribute('data-open-on-load')) {
        state.settingsDialog.show();
    }

    function restoreSection() {
        // A reload (browser refresh, or Reload after "Changed elsewhere") returns to the section that was open or in view.
        const restoreKey = `report-builder:${window.location.pathname}`;
        window.addEventListener('pagehide', () => {
            const open = state.blockDrawer?.classList.contains('is-open') ? state.currentBlockId : null;
            try {
                sessionStorage.setItem(restoreKey, JSON.stringify({ open, view: state.inViewId }));
            } catch {
                // Restoring the scroll position is optional.
            }
        });
        let restore;
        try {
            restore = JSON.parse(sessionStorage.getItem(restoreKey));
            sessionStorage.removeItem(restoreKey);
        } catch {
            return;
        }
        if (restore && !state.settingsModal.hasAttribute('data-open-on-load')) {
            if (outlineIds().includes(restore.open)) {
                openBlock(restore.open);
            } else if (outlineIds().includes(restore.view)) {
                state.scrollTarget = restore.view;
                markInView(restore.view);
                scrollToBlock(restore.view);
            }
        }
    }

    return { refresh, openBlock, showField, saveAll: () => saveSections(draftIds()), closeEditor, handleDrawerClick, openSettings, handleNavigationClick, syncNavFromOutline, restoreSection };
}
