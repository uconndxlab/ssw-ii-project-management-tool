import { finishPagination } from './canvas.js';
import { draftIds, syncChecks } from './drafts.js';
import { outlineIds, sectionName, syncExport } from './outline.js';
import { loadPreview, previewIsCurrent, sendChange } from './preview.js';
import { announce, toast } from './request.js';
import { state } from './state.js';
import { listSummary, outdatedIds, waitingForReport } from './viewed.js';

const dialog = state.shell?.querySelector('[data-export-dialog]');
const content = dialog?.querySelector('[data-export-check]');
let html = null;
let checking = false;
let submitting = false;
// Why the last press of Export PDF didn't export.
let refused = '';

function fillGroup(selector, rows) {
    const group = content.querySelector(selector);
    group.hidden = rows.length === 0;
    group.querySelector('h3 span').textContent = rows.length;
    group.querySelectorAll('.report-check-row').forEach((row) => row.remove());
    for (const [name, detail, action, key, id] of rows) {
        const row = document.createElement('div');
        row.className = 'report-check-row';
        row.innerHTML = '<div class="report-check-text"><strong></strong><span></span></div><button type="button" class="btn btn-outline-secondary btn-sm"></button>';
        row.querySelector('strong').textContent = name;
        row.querySelector('span').textContent = detail;
        const button = row.querySelector('button');
        button.textContent = action;
        button.dataset[key] = id;
        button.setAttribute('aria-label', `${action}, ${name}`);
        group.append(row);
    }
}

function syncChanges() {
    const { list, settings } = state.live.waiting;
    const rows = outdatedIds().map((id) => [sectionName(id), 'Someone saved a newer version. It will print.', 'Refresh section', 'refreshSection', id]);
    if (waitingForReport()) {
        const label = list && settings ? 'Section list and report settings' : list ? 'Section list' : 'Report settings';
        rows.push([label, list ? `${listSummary(list)}.` : 'New settings will be used.', list && settings ? 'Refresh' : list ? 'Refresh list' : 'Refresh settings', 'refreshList', '']);
    }
    fillGroup('[data-check-waiting]', rows);
    fillGroup('[data-check-updates]', outlineIds().filter((id) => state.updates.has(id)).map((id) => [
        sectionName(id), `${state.updates.get(id).detail}.`, 'Go to section', 'checkSection', id,
    ]));

    return rows.length > 0 || state.updates.size > 0;
}

// Fills in what only the browser knows: the unsaved sections, and whether the pages on screen are up to date.
export function syncExportCheck(payload = {}) {
    const focused = content.contains(document.activeElement) ? document.activeElement : null;
    if (typeof payload.export_html === 'string' && payload.export_html !== html) {
        const showIgnored = content.querySelector('[data-check-ignored]')?.open;
        html = payload.export_html;
        content.innerHTML = html;
        content.querySelector('[data-check-ignored]')?.toggleAttribute('open', showIgnored === true);
    }
    const changes = syncChanges();
    syncChecks();

    const ids = draftIds();
    const unsaved = content.querySelector('[data-check-unsaved]');
    unsaved.hidden = ids.length === 0;
    unsaved.querySelector('strong').textContent = ids.length === 1 ? '1 section has unsaved changes' : `${ids.length} sections have unsaved changes`;
    unsaved.querySelector('span').textContent = ids.map(sectionName).join(', ');

    const fixes = content.querySelectorAll('[data-check-fix]').length + (ids.length > 0 ? 1 : 0);
    content.querySelector('[data-check-fixes]').hidden = fixes === 0;
    content.querySelector('[data-check-fix-count]').textContent = String(fixes);
    const waiting = checking || !previewIsCurrent();
    content.querySelector('[data-check-ready]').hidden = changes || waiting || fixes > 0 || content.querySelector('[data-check-warnings]') !== null;
    content.querySelectorAll('[data-check-time]').forEach((time) => {
        const date = new Date(time.dateTime);
        const year = date.getFullYear() === new Date().getFullYear() ? undefined : 'numeric';
        time.textContent = date.toLocaleString('en-US', { month: 'short', day: 'numeric', year, hour: 'numeric', minute: '2-digit' });
    });

    const status = fixes > 0 ? `${fixes} to fix before exporting` : waiting ? 'Checking…' : refused;
    const statusEl = dialog.querySelector('[data-check-status]');
    if (statusEl.textContent !== status) {
        statusEl.textContent = status;
    }
    const submit = dialog.querySelector('[data-export-submit]');
    submit.disabled = fixes > 0 || waiting || submitting || !outlineIds().length;
    submit.textContent = submitting ? 'Checking…' : 'Export PDF';
    if (dialog.open && focused && !focused.isConnected) {
        [...content.querySelectorAll('button')].find((button) => button.isEqualNode(focused))?.focus({ preventScroll: true });
    }
    // The button that was just used may be gone.
    if (dialog.open && !dialog.contains(document.activeElement)) {
        (content.querySelector('[data-ignore-warning][data-ignored="1"]') ?? dialog.querySelector('.app-confirm-actions [data-export-cancel]')).focus();
    }
}

// Asks the server again each time, since the agreement may have changed since the page was drawn.
async function openCheck() {
    checking = true;
    refused = '';
    syncExportCheck();
    dialog.showModal();
    const checked = await loadPreview();
    checking = false;
    syncExportCheck();
    // The message says what went wrong; pressing Export PDF again is the retry.
    if (!checked) {
        dialog.close();
    }
}

export function initExportCheck({ saveAll, showField, openSettings, refresh }) {
    const button = state.shell.querySelector('[data-export-button]');

    button.addEventListener('click', () => void openCheck());
    state.shell.querySelector('[data-builder-checks]').addEventListener('click', () => void openCheck());
    dialog.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.stopPropagation();
        }
    });
    dialog.addEventListener('click', async ({ target }) => {
        const section = target.closest('[data-check-section]');
        const ignore = target.closest('[data-ignore-warning]');
        if (target.closest('[data-export-cancel]')) {
            dialog.close();
        } else if (target.closest('[data-check-save]')) {
            void saveAll();
        } else if (target.closest('[data-check-settings]')) {
            dialog.close();
            openSettings();
        } else if (section) {
            dialog.close();
            void showField(section.dataset.checkSection, section.dataset.checkField);
        } else if (ignore) {
            const ignored = ignore.dataset.ignored;
            const payload = await sendChange(state.shell.dataset.warningsUrl, 'POST', new URLSearchParams({ key: ignore.dataset.ignoreWarning, ignored }), { failure: 'The warning could not be changed.' });
            if (payload) {
                announce(ignored === '1' ? 'Warning ignored' : 'Warning restored');
            }
        }
    });

    dialog.querySelector('[data-export-form]').addEventListener('submit', async (event) => {
        event.preventDefault();
        if (checking || submitting || draftIds().length || state.refreshing) {
            return;
        }
        const form = event.currentTarget;
        const revision = form.elements.revision.value;
        const stamp = state.live.stamp;
        const pending = waitingForReport() || state.live.waiting.sections.length > 0;
        submitting = true;
        refused = 'The report could not be checked. Try again.';
        syncExportCheck();
        try {
            if (!await loadPreview()) {
                return;
            }
            if (!dialog.open || stamp !== state.live.stamp) {
                refused = 'The report just changed. Check it, then export again.';
                return;
            }
            if (pending && !await refresh(['all'])) {
                return;
            }
            finishPagination();
            if (!dialog.open || !outlineIds().length || revision !== form.elements.revision.value || waitingForReport() || state.live.waiting.sections.length
                || draftIds().length || content.querySelector('[data-check-fix]') || !previewIsCurrent()) {
                refused = 'The report just changed. Check it, then export again.';
                return;
            }
        } finally {
            submitting = false;
            syncExportCheck();
        }
        form.submit();
        if (pending) {
            toast('Your pages were refreshed for the PDF. Check the updated sections.', 'info');
        }
        // A download leaves the page as is, so count this export here. A failed export reloads the page with the real count.
        const activity = state.shell.querySelector('[data-builder-activity]');
        const count = Number.parseInt(activity.textContent, 10) + 1;
        // UTC, like the dates the server prints.
        const today = new Date().toLocaleDateString('en-US', { timeZone: 'UTC', month: 'short', day: 'numeric' });
        activity.textContent = `${count} ${count === 1 ? 'export' : 'exports'}, last ${today} · ${activity.textContent.split(' · ')[1]}`;
        dialog.close();
        // Export returns a download, so nothing says when it's done. A short lock stops a second click from exporting twice.
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        window.setTimeout(() => {
            button.removeAttribute('aria-busy');
            syncExport();
        }, 1000);
    });

    syncExportCheck();
}
