import { initializeInlineStringList } from '../inline-string-list.js';
import { syncVerticalEdges } from '../table-scroll.js';
import { disposeTooltips, initTooltips } from '../tooltips.js';
import { bindScrollRegion, cancelJump, finishPagination, markInView, scrollToBlock, slidePaper, updatePaperZoom } from './canvas.js';
import { highlight, outlineIds, outlineItems } from './outline.js';
import { editorUrl, markSaved, request, setStatus, showConflict } from './request.js';
import { cancelAutosaveTimer, discardPending, state } from './state.js';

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
        const group = document.getElementById(toggle.getAttribute('aria-controls'));
        const rows = shown.filter((option) => group.contains(option));
        toggle.querySelector('[data-checklist-tally]').textContent = `${rows.filter((row) => row.checked).length} of ${rows.length}`;
    });
}

// Rows below the chosen level leave the list, the counts and what gets saved. They keep their ticks for switching back.
function showChecklistGroups(list) {
    const level = Number(list.parentElement.querySelector('[data-checklist-detail] input:checked').value);
    list.querySelectorAll('[data-checklist-toggle]').forEach((toggle) => {
        const group = document.getElementById(toggle.getAttribute('aria-controls'));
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

export function initEditor({ applyFragments }) {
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
        const warning = select.parentElement?.querySelector('[data-people-warning-text]');
        if (warning instanceof HTMLElement) {
            const message = select.selectedOptions[0]?.dataset.peopleWarning ?? '';
            warning.hidden = message === '';
            warning.querySelector('span').textContent = message;
        }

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
        state.editorDirty = false;
        state.editorForm.querySelectorAll('[data-people-source]').forEach((select) => {
            if (select instanceof HTMLSelectElement) {
                syncPeoplePicker(select);
            }
        });
        state.editorForm.querySelectorAll('[data-checklist-all]').forEach((all) => {
            const list = all.closest('[data-checklist]');
            initChecklistLevel(list, picks);
            syncChecklist(list);
        });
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
        if (state.editorForm instanceof HTMLFormElement && typeof payload.update_url === 'string') {
            state.editorForm.dataset.updateUrl = payload.update_url;
            if (typeof payload.version === 'number') {
                state.editorForm.dataset.version = String(payload.version);
            }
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

    async function runAutosave() {
        // A 409 for an earlier section can land while this loop is already saving the next one.
        while (state.editorDirty && !state.conflicted) {
            state.editorDirty = false;
            setStatus('Saving…');
            const ok = await saveEditor();
            if (!ok) {
                state.editorDirty = true;
                return false;
            }
        }
        if (state.conflicted) {
            return false;
        }

        setStatus('All changes saved');
        return true;
    }

    function startAutosave() {
        if (state.conflicted) {
            return Promise.resolve(false);
        }

        if (state.autosaveFlight) {
            return state.autosaveFlight;
        }

        if (!state.editorDirty) {
            return Promise.resolve(true);
        }

        const run = runAutosave();
        state.autosaveFlight = run.finally(() => {
            state.autosaveFlight = null;
        });
        void run.then((ok) => {
            if (ok && state.editorDirty) {
                startAutosave();
            }
        });

        return state.autosaveFlight;
    }

    function scheduleAutosave(immediate) {
        state.editorDirty = true;
        cancelAutosaveTimer();

        if (immediate || state.conflicted) {
            return startAutosave();
        }

        state.autosaveTimer = setTimeout(() => {
            state.autosaveTimer = null;
            startAutosave();
        }, 700);

        return Promise.resolve(true);
    }

    async function flushPending() {
        cancelAutosaveTimer();

        let guard = 0;
        while ((state.editorDirty || state.autosaveFlight) && guard < 8) {
            guard += 1;
            const ok = await startAutosave();
            if (!ok) {
                return false;
            }
        }

        return !state.editorDirty;
    }

    async function confirmLeave() {
        if (typeof window.appConfirm !== 'function') {
            return false;
        }

        return window.appConfirm({
            title: 'Leave this section?',
            message: 'The latest changes were not saved.',
            action: 'Leave section',
            tone: 'warning',
        });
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
            // Keep the in-view marker on the chosen section while autosave and the editor request finish.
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

        if (state.blockDrawer?.classList.contains('is-open') && state.currentBlockId && state.currentBlockId !== id) {
            const saved = await flushPending();
            if (openWasReplaced(sequence)) {
                return;
            }
            if (!saved) {
                const leave = await confirmLeave();
                if (openWasReplaced(sequence)) {
                    return;
                }
                if (!leave) {
                    cancelJump();
                    if (state.drawerSelect instanceof HTMLSelectElement && state.currentBlockId) {
                        state.drawerSelect.value = state.currentBlockId;
                    }
                    return;
                }
                discardPending();
            }
        }

        if (openWasReplaced(sequence)) {
            return;
        }

        const payload = await request(editorUrl(id), 'GET');
        if (openWasReplaced(sequence)) {
            return;
        }
        if (!payload || payload.missing) {
            cancelJump();
            if (state.drawerSelect instanceof HTMLSelectElement && state.currentBlockId) {
                state.drawerSelect.value = state.currentBlockId;
            }
            return;
        }

        endRemovedConflict();
        setNav(payload);
        if (typeof payload.editor_html === 'string') {
            mountEditor(payload.editor_html);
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

    // Only a removed section's conflict ends when the user leaves it; a 409 still needs a reload.
    function endRemovedConflict() {
        if (state.removedBlockId !== null) {
            state.removedBlockId = null;
            state.conflicted = false;
        }
    }

    async function closeEditor() {
        const saved = await flushPending();
        if (!saved) {
            const leave = await confirmLeave();
            if (!leave) {
                return;
            }
            discardPending();
        }

        endRemovedConflict();
        // A section still loading must not reopen the editor after it was closed.
        state.openSequence += 1;
        cancelJump();
        state.currentBlockId = null;
        highlight(null);
        slidePaper(() => state.blockDrawer?.classList.remove('is-open'));
    }

    async function saveEditor() {
        if (!(state.editorForm instanceof HTMLFormElement)) {
            return false;
        }

        const savedId = state.currentBlockId;
        const updateUrl = state.editorForm.dataset.updateUrl || '';
        if (!savedId || updateUrl === '') {
            return true;
        }

        const body = new URLSearchParams(new FormData(state.editorForm));
        body.set('version', state.editorForm.dataset.version || '');
        const payload = await request(updateUrl, 'PUT', body, { ignoreMissing: true });
        if (payload?.missing) {
            if (state.currentBlockId !== savedId) {
                // Removed from this tab while the save was in flight.
                return true;
            }
            // Removed elsewhere: stop saving and keep the form as typed; leaving this section ends the conflict.
            state.conflicted = true;
            state.removedBlockId = savedId;
            cancelAutosaveTimer();
            setStatus('Not saved');
            void showConflict('Another user removed this section while you were editing it.', 'Section removed');
            return false;
        }

        if (!payload) {
            return state.currentBlockId !== savedId;
        }

        applyFragments(payload);
        if (state.currentBlockId !== savedId) {
            return true;
        }

        if (Array.isArray(payload.nav_items)) {
            setNav(payload);
        }

        return true;
    }

    async function saveSettings(form) {
        if (state.settingsModal.hasAttribute('aria-busy')) {
            return;
        }
        const sequence = state.openSequence;
        const body = new URLSearchParams(new FormData(form));
        const submittedBlockId = state.currentBlockId;
        if (submittedBlockId) {
            body.set('active_block_id', submittedBlockId);
        }
        setStatus('Saving…');
        const buttons = form.querySelectorAll('[type="submit"], [data-bs-dismiss="modal"]');
        state.settingsModal.setAttribute('aria-busy', 'true');
        buttons.forEach((button) => button.disabled = true);
        // Edits made mid-save would be dropped when the modal closes, so freeze the fields too.
        form.inert = true;
        let payload;
        try {
            payload = await request(state.shell.dataset.settingsUrl, 'PATCH', body);
        } finally {
            state.settingsModal.removeAttribute('aria-busy');
            buttons.forEach((button) => button.disabled = false);
            form.inert = false;
        }
        if (!payload) {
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
        applyFragments(payload);
        // Otherwise the next edit can save the old report dates as section overrides.
        // The returned editor belongs to the section open at submit; never mount it over another one.
        if (payload.editor_html && submittedBlockId === state.currentBlockId && !openWasReplaced(sequence) && !state.editorDirty && !state.autosaveFlight) {
            mountEditor(payload.editor_html, true);
            if (state.editorForm instanceof HTMLFormElement && typeof payload.editor_version === 'number') {
                state.editorForm.dataset.version = String(payload.editor_version);
            }
        }
        markSaved('Report settings saved');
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
        const feedback = root.querySelector('[data-period-feedback]');
        if (!(start instanceof HTMLInputElement) || !(end instanceof HTMLInputElement) || !(feedback instanceof HTMLElement)) {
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
        feedback.hidden = !invalid;
        if (invalid) {
            revealGroup(start);
        }
        [start, end].forEach((input) => input.classList.toggle('is-invalid', invalid));
        const help = start.getAttribute('aria-describedby');
        end.setAttribute('aria-describedby', invalid ? `${help} ${feedback.id}` : help);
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

        const reset = target.closest('[data-reset-default]');
        if (reset) {
            syncDefaults(reset.closest('[data-default-group]'), true);
            return true;
        }

        return false;
    }

    function handleDrawerClick(target) {
        if (target.closest('[data-editor-done], #report-block-drawer [data-form-drawer-close]')) {
            closeEditor();
            return true;
        }

        if (target.closest('[data-block-editor-form]') && handleEditorClick(target)) {
            scheduleAutosave(true);
            return true;
        }

        return false;
    }

    function openSettings() {
        const tooltip = window.bootstrap?.Tooltip?.getInstance(state.settingsButton);
        tooltip?.hide();
        flushPending().then((saved) => {
            if (saved) {
                state.settingsDialog.show();
            }
        });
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

    // x-inline-string-list removes its row itself, so save once its own click handler has run.
    state.editorForm?.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('[data-inline-string-remove]')) {
            setTimeout(() => scheduleAutosave(true));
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
            if (isTypedField(target) && !state.editorDirty && state.autosaveTimer === null) {
                return;
            }
            scheduleAutosave(true);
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
            scheduleAutosave(false);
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
            flushPending();
            return;
        }

        if (form.closest('[data-builder-toolbar]')) {
            const exporting = form.querySelector('[data-export-button]');
            // Export returns a download, so the confirm dialog's disabled state would otherwise stick.
            const releaseExport = () => {
                if (!(exporting instanceof HTMLButtonElement)) {
                    return;
                }
                window.setTimeout(() => {
                    if (!exporting.isConnected) {
                        return;
                    }
                    exporting.disabled = outlineItems().length === 0;
                    exporting.removeAttribute('aria-busy');
                }, 1000);
            };
            // A download leaves the page as is, so fill in today's export date here. A failed export reloads the page with the real one.
            const showExported = () => {
                if (!(exporting instanceof HTMLButtonElement)) {
                    return;
                }
                const activity = state.shell.querySelector('[data-builder-activity]');
                // UTC, like the dates the server prints.
                const today = new Date().toLocaleDateString('en-US', { timeZone: 'UTC', month: 'short', day: 'numeric' });
                activity.textContent = `${activity.textContent.split(' · ')[0]} · Exported ${today}`;
            };
            if (state.editorDirty || state.autosaveTimer !== null || state.autosaveFlight) {
                event.preventDefault();
                flushPending().then((saved) => {
                    if (saved) {
                        finishPagination();
                        form.submit();
                        showExported();
                    }
                    releaseExport();
                });
                return;
            }
            finishPagination();
            showExported();
            releaseExport();
        }
    });

    document.addEventListener('keydown', (event) => {
        // Cmd/Ctrl+S saves now; the browser's "Save page" dialog is never wanted here.
        if ((event.metaKey || event.ctrlKey) && !event.altKey && event.key.toLowerCase() === 's') {
            event.preventDefault();
            void flushPending();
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
        if (!state.editorDirty && state.autosaveTimer === null && state.autosaveFlight === null) {
            return;
        }

        event.preventDefault();
        event.returnValue = '';
    });

    // Bootstrap sets aria-hidden before focus leaves; blur first so focus is never inside a hidden dialog.
    state.settingsModal.addEventListener('hide.bs.modal', (event) => {
        if (state.settingsModal.hasAttribute('aria-busy')) {
            event.preventDefault();
            return;
        }
        if (state.settingsModal.contains(document.activeElement)) {
            document.activeElement.blur();
        }
    });
    state.settingsModal.addEventListener('hidden.bs.modal', () => {
        state.settingsModal.querySelector('form').reset();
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
            sessionStorage.setItem(restoreKey, JSON.stringify({ open, view: state.inViewId }));
        });
        const restore = JSON.parse(sessionStorage.getItem(restoreKey) ?? 'null');
        sessionStorage.removeItem(restoreKey);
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

    return { openBlock, flushPending, handleDrawerClick, openSettings, handleNavigationClick, syncNavFromOutline, restoreSection };
}
