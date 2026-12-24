const shell = document.querySelector('[data-report-builder]');
const settingsModal = document.getElementById('report-settings-modal');

export const state = {
    shell,
    token: document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '',
    outlineRoot: shell?.querySelector('[data-report-outline]'),
    menu: shell?.querySelector('.report-builder-rail [data-add-menu]'),
    flyout: shell?.querySelector('[data-add-flyout-menu]'),
    canvasRoot: shell?.querySelector('[data-report-canvas]'),
    titleEl: shell?.querySelector('[data-builder-title]'),
    blockDrawer: document.getElementById('report-block-drawer'),
    settingsModal,
    settingsDialog: shell instanceof HTMLElement ? window.bootstrap.Modal.getOrCreateInstance(settingsModal) : null,
    settingsButton: shell?.querySelector('[data-open-settings]'),
    editorForm: shell?.querySelector('[data-block-editor-form]'),
    subtitleEl: shell?.querySelector('[data-drawer-subtitle]'),
    drawerTitle: document.getElementById('report-block-drawer-title'),
    drawerSelect: shell?.querySelector('[data-drawer-block-select]'),
    prevButton: shell?.querySelector('[data-drawer-prev]'),
    nextButton: shell?.querySelector('[data-drawer-next]'),

    flyoutAnchor: null,
    currentBlockId: null,
    nextBlockId: null,
    prevBlockId: null,
    editorDirty: false,
    conflicted: false,
    removedBlockId: null,
    conflictDialogOpen: false,
    autosaveTimer: null,
    autosaveFlight: null,
    dragIds: [],
    dragPoint: null,
    ignoreRowClick: false,
    openSequence: 0,
    scrollSpy: null,
    inViewId: null,
    inViewIds: [],
    scrollTarget: null,
    scrollTimer: null,
    glideFrame: 0,
    paperSlide: null,
    scrollFrame: 0,
};

export function cancelAutosaveTimer() {
    if (state.autosaveTimer !== null) {
        clearTimeout(state.autosaveTimer);
        state.autosaveTimer = null;
    }
}

export function discardPending() {
    state.editorDirty = false;
    cancelAutosaveTimer();
}
