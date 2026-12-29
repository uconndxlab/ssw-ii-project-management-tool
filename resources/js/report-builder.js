import { initCanvas, placeSharedLabels, updateCanvas } from './report-builder/canvas.js';
import { draftIds, syncUnsaved } from './report-builder/drafts.js';
import { initEditor } from './report-builder/editor.js';
import { initExportCheck, syncExportCheck } from './report-builder/export-check.js';
import { syncIssues } from './report-builder/issues.js';
import { highlight, initOutline, syncAddMenu, syncExport } from './report-builder/outline.js';
import { initPreview, refreshPreview } from './report-builder/preview.js';
import { state } from './report-builder/state.js';

if (state.shell instanceof HTMLElement) {
    const editor = initEditor();
    const updateOutline = initOutline({ editor });
    initPreview(applyFragments);
    initExportCheck(editor);

    function applyFragments(payload) {
        updateOutline(payload);
        updateCanvas(payload);
        syncExport();
        syncUnsaved();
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
    syncAddMenu();
    syncExport();
    if (draftIds().length > 0) {
        syncUnsaved();
        void refreshPreview();
    }
    editor.restoreSection();
}
