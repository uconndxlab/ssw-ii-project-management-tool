import { initCanvas, updateCanvas } from './report-builder/canvas.js';
import { initEditor } from './report-builder/editor.js';
import { highlight, initOutline, syncAddMenu, syncExport } from './report-builder/outline.js';
import { state } from './report-builder/state.js';

if (state.shell instanceof HTMLElement) {
    const editor = initEditor({ applyFragments });
    const updateOutline = initOutline({ applyFragments, editor });

    function applyFragments(payload) {
        updateOutline(payload);
        updateCanvas(payload);
        syncExport();
        if (state.currentBlockId) {
            highlight(state.currentBlockId);
            editor.syncNavFromOutline();
        }
    }

    initCanvas();
    syncAddMenu();
    syncExport();
    editor.restoreSection();
}
