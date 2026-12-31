import { placeSharedLabels } from './canvas.js';
import { dropDraft, getDraft, syncUnsaved } from './drafts.js';
import { syncExportCheck } from './export-check.js';
import { outlineIds, sectionName } from './outline.js';
import { checkPreview } from './preview.js';
import { announce, toast, toastSignedOut } from './request.js';
import { state } from './state.js';
import { activityTitle, listSummary, markViewed, removed, syncMarks, waitingForReport } from './viewed.js';

let activityToast;
let editToast;
let editor;

function names(ids) {
    const first = ids.slice(0, 3).map(sectionName);
    if (ids.length > 3) {
        first.push(`${ids.length - 3} more`);
    }

    return new Intl.ListFormat('en').format(first);
}

function dismiss(element) {
    if (element?.isConnected) {
        element.querySelector('.app-toast-close').click();
    }
}

export function showChanges(activity, previous, changes) {
    const { sections, list, settings } = state.live.waiting;
    if (activity.length) {
        dismiss(activityToast);
        activityToast = window.appToast(`${names(activity)} now ${activity.length === 1 ? 'shows' : 'show'} it.`, {
            title: activityTitle(changes), tone: 'info',
        });
    }
    if (JSON.stringify(previous.sections) !== JSON.stringify(sections) || (previous.list && !list)) {
        const fresh = sections.some((id) => !previous.sections.includes(id));
        const visible = editToast?.isConnected && !editToast.classList.contains('is-leaving');
        dismiss(editToast);
        if (sections.length && (fresh || visible)) {
            const one = sections.length === 1;
            const id = sections[0];
            const title = one ? `Section ${outlineIds().indexOf(id) + 1} was edited` : `${sections.length} sections were edited`;
            const body = document.createElement('div');
            body.textContent = `${names(sections)}. Your pages still show the earlier version.`;
            const button = document.createElement('button');
            button.className = 'btn btn-outline-primary btn-sm d-block mt-2';
            button.type = 'button';
            button.textContent = one ? 'Refresh section' : 'Review changes';
            button.addEventListener('click', () => one ? refreshSection(id) : state.shell.querySelector('[data-builder-checks]').click());
            body.append(button);
            editToast = window.appToast(body, { title, tone: 'info' });
        }
    }
    if ((list && !previous.list) || (settings && !previous.settings)) {
        announce(state.shell.querySelector('[data-list-notice]').title);
    }
}

export function syncSettings() {
    const settings = state.live.settings;
    // A function, so a "$" in the title isn't read as a replacement pattern.
    document.title = document.title.replace(state.titleEl.textContent, () => settings.title);
    state.titleEl.textContent = settings.title;
    const form = state.settingsModal.querySelector('form');
    if (state.settingsModal.classList.contains('show') && [...form.elements].some((field) => field.type === 'checkbox'
        ? field.checked !== field.defaultChecked : field.value !== (field.defaultValue ?? field.value))) {
        return;
    }
    for (const field of form.querySelectorAll('input')) {
        if (field.type === 'checkbox') {
            field.checked = field.defaultChecked = settings[field.name.slice(9, -1)];
        } else if (Object.hasOwn(settings, field.name)) {
            field.value = field.defaultValue = settings[field.name];
        }
    }
}

async function refreshList() {
    const { list, settings } = state.live.waiting;
    const parts = [];
    if (list) {
        parts.push('list');
        const details = [
            ...list.added.map((name) => `Added: ${name}`),
            ...list.removed.map(({ name }) => `Removed: ${name}`),
        ];
        if (details.length) {
            const lost = list.removed.filter(({ id }) => getDraft(id));
            const confirmed = await window.appConfirm({
                title: 'Refresh the section list?',
                message: lost.length ? `Your unsaved edits to ${names(lost.map(({ id }) => id))} will be lost.` : 'Your pages will show these changes.',
                details, action: 'Refresh', icon: 'bi-arrow-clockwise', tone: 'primary',
            });
            if (!confirmed) {
                return;
            }
        }
    }
    if (settings) {
        parts.push('settings');
    }
    if (parts.length && await editor.refresh(parts, null, list?.removed.map(({ id }) => id))) {
        list?.removed.forEach(({ id }) => dropDraft(id));
        syncExportCheck();
    }
}

function refreshSection(id) {
    if (removed(id)) {
        return refreshList();
    }
    if (getDraft(id)) {
        state.shell.querySelector('[data-export-dialog]').close();
    }
    return editor.refresh([id], id);
}

function watch() {
    let lastInput = Date.now();
    let checking = false;
    let stopped = false;
    const idle = () => Date.now() - lastInput >= 600000;
    const ready = () => !document.hidden && !idle() && !state.dragPoint && !state.refreshing && Date.now() >= state.typingUntil;

    async function check() {
        if (stopped || checking || !ready()) {
            return;
        }
        checking = true;
        try {
            const failed = await checkPreview(ready);
            if ([401, 403, 404].includes(failed)) {
                stopped = true;
                clearInterval(timer);
                if (failed === 401) {
                    toastSignedOut();
                } else {
                    toast('This report was deleted or you no longer have access.', 'warning');
                }
            }
        } finally {
            checking = false;
        }
    }

    const timer = setInterval(check, 30000);
    document.addEventListener('visibilitychange', check);
    function resume() {
        const paused = idle();
        lastInput = Date.now();
        if (paused) {
            void check();
        }
    }
    for (const event of ['pointermove', 'pointerdown', 'keydown', 'touchstart', 'wheel']) {
        document.addEventListener(event, resume, { passive: true });
    }
}

export function syncListNotice() {
    const { list, settings } = state.live.waiting;
    const bar = state.shell.querySelector('[data-list-notice]');
    bar.hidden = !waitingForReport();
    const title = [list && 'Section list changed', settings && 'Report settings changed'].filter(Boolean).join('. ');
    bar.title = title;
    bar.querySelector('span').textContent = title;
    bar.querySelector('small').textContent = list ? listSummary(list) : '';
}

export function initLive(controller) {
    editor = controller;
    state.shell.addEventListener('click', ({ target }) => {
        const button = target.closest('button');
        if (!button) {
            return;
        }
        const action = button.dataset;
        if ('refreshList' in action) {
            void refreshList();
        } else if ('refreshSection' in action) {
            void refreshSection(action.refreshSection);
        } else if ('markViewed' in action || 'markAll' in action || 'closeMerge' in action) {
            const panel = state.blockDrawer.querySelector('.form-drawer-panel');
            if (panel.contains(button)) {
                panel.focus({ preventScroll: true });
            } else if (state.canvasRoot.contains(button)) {
                button.closest('[data-paper-label]').querySelector('[data-edit-block]').focus({ preventScroll: true });
            }
            if ('closeMerge' in action) {
                state.merged.delete(state.currentBlockId);
            } else {
                markViewed('markAll' in action ? state.updates.keys() : [action.markViewed]);
                announce('Marked as viewed');
            }
            syncMarks();
            syncUnsaved();
            placeSharedLabels();
            syncExportCheck();
        }
    });
    watch();
}
