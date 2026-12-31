import { initCanvas, placeSharedLabels, updateCanvas } from './report-builder/canvas.js';
import { checkRestoredDrafts, draftIds, syncUnsaved } from './report-builder/drafts.js';
import { initEditor } from './report-builder/editor.js';
import { initExportCheck, syncExportCheck } from './report-builder/export-check.js';
import { syncIssues } from './report-builder/issues.js';
import { initLive, showChanges, syncListNotice, syncSettings } from './report-builder/live.js';
import { comparePrints, syncMarks } from './report-builder/viewed.js';
import { highlight, initOutline, syncAddMenu, syncExport } from './report-builder/outline.js';
import { initPreview, refreshPreview } from './report-builder/preview.js';
import { toast } from './report-builder/request.js';
import { state } from './report-builder/state.js';

if (state.shell instanceof HTMLElement) {
    if (checkRestoredDrafts()) {
        toast('A section you were editing was removed. Your unsaved edits to it are gone.', 'warning');
    }
    const editor = initEditor();
    const updateOutline = initOutline({ editor });
    initPreview(applyFragments);
    comparePrints(state.live);
    initExportCheck(editor);
    initLive(editor);

    function applyFragments(payload, options) {
        const previous = state.live.waiting;
        const activity = comparePrints(payload, options);
        const { setup, settings, fingerprints, log, waiting, stamp } = payload;
        state.live = { setup, settings, fingerprints, log, waiting, stamp };
        syncSettings();
        syncListNotice();
        updateOutline(payload);
        updateCanvas(payload);
        syncExport();
        syncUnsaved();
        syncMarks();
        showChanges(activity, previous, payload.changes);
        // The unsaved marks just changed how tall the labels are.
        placeSharedLabels();
        syncIssues();
        syncExportCheck(payload);
        if (state.currentBlockId) {
            highlight(state.currentBlockId);
            editor.syncNavFromOutline();
        }
    }

    initCanvas();
    syncMarks();
    syncAddMenu();
    syncExport();
    if (draftIds().length > 0) {
        syncUnsaved();
        void refreshPreview();
    }
    editor.restoreSection();
}
