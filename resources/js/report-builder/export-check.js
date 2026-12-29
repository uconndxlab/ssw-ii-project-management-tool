import { finishPagination } from './canvas.js';
import { draftIds, syncChecks } from './drafts.js';
import { sectionName, syncExport } from './outline.js';
import { previewIsCurrent, refreshPreview, sendChange } from './preview.js';
import { announce } from './request.js';
import { state } from './state.js';

const dialog = state.shell?.querySelector('[data-export-dialog]');
const content = dialog?.querySelector('[data-export-check]');
let html = null;
let checking = false;

// Fills in what only the browser knows: the unsaved sections, and whether the pages on screen are up to date.
export function syncExportCheck(payload = {}) {
    if (typeof payload.export_html === 'string' && payload.export_html !== html) {
        const showIgnored = content.querySelector('[data-check-ignored]')?.open;
        html = payload.export_html;
        content.innerHTML = html;
        content.querySelector('[data-check-ignored]')?.toggleAttribute('open', showIgnored === true);
    }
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
    content.querySelector('[data-check-ready]').hidden = waiting || fixes > 0 || content.querySelector('[data-check-warnings]') !== null;
    content.querySelectorAll('[data-check-time]').forEach((time) => {
        const date = new Date(time.dateTime);
        const year = date.getFullYear() === new Date().getFullYear() ? undefined : 'numeric';
        time.textContent = date.toLocaleString('en-US', { month: 'short', day: 'numeric', year, hour: 'numeric', minute: '2-digit' });
    });

    const status = waiting && fixes === 0 ? 'Checking…' : '';
    const statusEl = dialog.querySelector('[data-check-status]');
    if (statusEl.textContent !== status) {
        statusEl.textContent = status;
    }
    dialog.querySelector('[data-export-submit]').disabled = fixes > 0 || waiting;
    // The button that was just used may be gone.
    if (dialog.open && !dialog.contains(document.activeElement)) {
        (content.querySelector('[data-ignore-warning][data-ignored="1"]') ?? dialog.querySelector('.app-confirm-actions [data-export-cancel]')).focus();
    }
}

// Asks the server again each time, since the agreement may have changed since the page was drawn.
async function openCheck() {
    checking = true;
    syncExportCheck();
    dialog.showModal();
    const checked = await refreshPreview('The report could not be checked.');
    checking = false;
    syncExportCheck();
    // The message says what went wrong; pressing Export PDF again is the retry.
    if (!checked) {
        dialog.close();
    }
}

export function initExportCheck({ saveAll, showField, openSettings }) {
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

    dialog.querySelector('[data-export-form]').addEventListener('submit', () => {
        finishPagination();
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
