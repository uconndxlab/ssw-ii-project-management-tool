import { syncVerticalEdges } from '../table-scroll.js';
import { syncUnsaved } from './drafts.js';
import { state } from './state.js';
import { syncMarks } from './viewed.js';

const geometry = readPageGeometry();
const pageSafetyMm = 2;
let paginationGeneration = 0;
const paginationSliceMs = 40;
// One per section, in report order. `fresh` is the section as the server sent it and `element` is what the canvas shows
// (detached when the section sits wholly on the page before it). `before` is the section it followed at its last layout.
let records = [];
const motion = state.shell && window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
const paperGutter = 24;
// Section labels sit in a left gutter (matches .has-side-labels padding) unless the canvas is phone-narrow.
const labelGutter = 144;
const labelGutterMinWidth = 480;
const desktop = window.matchMedia('(min-width: 992px)');
const narrowDesktop = window.matchMedia('(min-width: 992px) and (width < 1400px)');
const workspace = state.shell?.querySelector('.report-builder-workspace');
const rail = workspace?.querySelector('.report-builder-rail');
const pin = workspace?.querySelector('[data-outline-pin]');
let outlinePinned = !workspace?.classList.contains('is-outline-collapsed');
let showWhileEditing = false;
// Same peek rules as the app sidebar (app-shell.js): hover, keyboard focus or an open menu slides the list out.
const peek = { hover: false, dismissed: false, held: false };
const zoomOptions = [...(state.shell?.querySelectorAll('[data-zoom-level]') ?? [])];
const zoomPresets = zoomOptions.map((option) => Number(option.dataset.zoomLevel)).filter(Number.isFinite);
const zoomLimits = { min: 25, max: 200 };
const zoomLabel = state.shell?.querySelector('[data-zoom-label]');
const zoomOut = state.shell?.querySelector('[data-zoom-out]');
const zoomIn = state.shell?.querySelector('[data-zoom-in]');
const pageInput = state.shell?.querySelector('[data-page-input]');
const pageTotal = state.shell?.querySelector('[data-page-total]');
// 'fit' or a percent.
let zoomMode = 'fit';
let zoomPercent = 100;
let pageFrame = 0;
let announceTimer;

export function scrollToBlock(id) {
    const block = state.canvasRoot?.querySelector(`[data-canvas-block="${CSS.escape(id)}"]`);
    if (!block) {
        cancelJump();
        return;
    }
    if (desktop.matches) {
        if (state.scrollTarget !== id) {
            return;
        }
        // A jump to the current position fires no scroll or scrollend event.
        clearTimeout(state.scrollTimer);
        state.scrollTimer = setTimeout(finishJump, 350);
    }
    const label = [
        block.querySelector('[data-paper-label]'),
        state.canvasRoot.querySelector(`.report-paper-label--shared[data-label-for="${CSS.escape(id)}"]`),
    ].find((element) => element instanceof HTMLElement && element.offsetParent !== null);
    (label ?? block).scrollIntoView({ behavior: motion, block: 'start' });
}

function finishJump() {
    if (!state.scrollTarget || state.scrollTimer === null) {
        return;
    }
    clearTimeout(state.scrollTimer);
    if (state.glideFrame) {
        state.scrollTimer = setTimeout(finishJump, 150);
        return;
    }
    state.scrollTarget = null;
}

export function cancelJump() {
    if (!state.scrollTarget) {
        return;
    }
    clearTimeout(state.scrollTimer);
    state.scrollTarget = null;
    pickInView();
}

function readPageGeometry() {
    try {
        const data = JSON.parse(state.shell?.dataset.pageGeometry);
        const { portrait, landscape, topMm, marginsMm } = data;
        const dimensions = [portrait.widthMm, portrait.printableMm, landscape.widthMm, landscape.printableMm];
        if (dimensions.every((mm) => Number.isFinite(mm) && mm > 0)
            && Number.isFinite(topMm) && Number.isFinite(marginsMm)) {
            return data;
        }
    } catch {
        // Older or incomplete pages can lack the server geometry.
    }

    // Letter paper and the PDF margins (14mm top, 18mm bottom), as in ReportPagePacker.
    return {
        portrait: { widthMm: 215.9, printableMm: 247.4 },
        landscape: { widthMm: 279.4, printableMm: 183.9 },
        topMm: 14,
        marginsMm: 32,
    };
}

export function updatePaperZoom() {
    if (!(state.canvasRoot instanceof HTMLElement)) {
        return;
    }

    const size = state.canvasRoot.querySelector('.report-sheet--landscape') ? geometry.landscape : geometry.portrait;
    const basis = size.widthMm / 25.4 * 96;
    const sideLabels = state.canvasRoot.clientWidth >= labelGutterMinWidth;
    state.canvasRoot.classList.toggle('has-side-labels', sideLabels);
    const leftGutter = sideLabels ? labelGutter : paperGutter;
    const fit = Math.min(1, Math.max(0, (state.canvasRoot.clientWidth - leftGutter - paperGutter) / basis));
    zoomPercent = zoomMode === 'fit' ? fit * 100 : zoomMode;
    const zoom = String(zoomPercent / 100);
    if (state.canvasRoot.style.getPropertyValue('--report-paper-zoom') !== zoom) {
        state.canvasRoot.style.setProperty('--report-paper-zoom', zoom);
    }
    zoomLabel.textContent = `${Math.round(zoomPercent)}%`;
    // Center the sheet on the window. Only when the Sections list or the editor leaves too little room beside
    // the label gutter does it move off center (positive moves it right, negative left); glides animate the shift.
    const free = Math.max(0, state.canvasRoot.clientWidth - leftGutter - paperGutter - basis * zoomPercent / 100);
    // Layout position, not getBoundingClientRect: slidePaper's transform would feed back into the shift mid-slide.
    const canvasLeft = (state.canvasRoot.offsetParent?.getBoundingClientRect().left ?? 0) + state.canvasRoot.offsetLeft;
    const sheetCenter = canvasLeft + (leftGutter + state.canvasRoot.clientWidth - paperGutter) / 2;
    const wanted = desktop.matches ? 2 * (window.innerWidth / 2 - sheetCenter) : 0;
    state.canvasRoot.style.setProperty('--report-center-shift', `${Math.round(Math.max(-free, Math.min(free, wanted)))}px`);
    for (const button of [zoomOut, zoomIn]) {
        const disabled = !zoomStep(button === zoomIn);
        if (disabled && !button.disabled) {
            window.bootstrap.Tooltip.getInstance(button)?.hide();
            if (document.activeElement === button) {
                zoomLabel.focus({ preventScroll: true });
            }
        }
        button.disabled = disabled;
    }
    placeSharedLabels();
    queuePageSync();
}

function zoomStep(increase) {
    // Half a percent of slack, so 99.7% after a pinch still steps to 125 rather than 100.
    return increase
        ? zoomPresets.find((level) => level > zoomPercent + 0.5)
        : zoomPresets.findLast((level) => level < zoomPercent - 0.5);
}

// Below 992px the window scrolls, so the visible area starts under the sticky header when it shows.
function visibleBand() {
    if (desktop.matches) {
        const rect = state.canvasRoot.getBoundingClientRect();
        return [rect.top, rect.bottom];
    }
    const header = document.querySelector('.app-header-sticky.is-visible')?.getBoundingClientRect().bottom ?? 0;
    return [Math.max(header, state.canvasRoot.getBoundingClientRect().top), window.innerHeight];
}

// Page gaps and labels don't scale, so keep the point under the pointer (or the top center) on the same spot of its sheet.
function captureZoomAnchor(point) {
    const root = state.canvasRoot;
    const x = point?.x ?? root.getBoundingClientRect().left + root.clientWidth / 2;
    const y = point?.y ?? visibleBand()[0];
    const sheet = [...root.querySelectorAll('.report-paper-sheet')].find((page) => page.getBoundingClientRect().bottom > y);
    const before = sheet?.getBoundingClientRect();
    if (!before?.width || !before.height) {
        return;
    }

    const offset = Math.max(0, y - before.top) / before.height;
    const horizontal = (x - before.left) / before.width;
    return () => {
        if (!sheet.isConnected) {
            return;
        }
        const after = sheet.getBoundingClientRect();
        const delta = after.top + offset * after.height - (before.top + offset * before.height);
        root.scrollLeft += after.left + horizontal * after.width - x;
        if (desktop.matches) {
            root.scrollTop += delta;
        } else {
            window.scrollBy({ top: delta, behavior: 'instant' });
        }
    };
}

function changeZoom(mode, point) {
    if (mode === undefined) {
        return;
    }
    const next = mode === 'fit' ? 'fit' : Math.min(zoomLimits.max, Math.max(zoomLimits.min, mode));
    if (next === zoomMode) {
        return;
    }
    const restore = captureZoomAnchor(point);
    zoomMode = next;
    updatePaperZoom();
    restore?.();
    const text = zoomMode === 'fit' ? `Fit width, ${Math.round(zoomPercent)}%` : `${Math.round(zoomMode)}%`;
    zoomOptions.forEach((item) => {
        const current = item.dataset.zoomLevel === String(zoomMode);
        item.classList.toggle('active', current);
        item.setAttribute('aria-checked', String(current));
    });
    // A pinch changes zoom every frame; announce only where it settles.
    clearTimeout(announceTimer);
    announceTimer = setTimeout(() => {
        document.getElementById('app-live').textContent = `Zoom ${text}`;
    }, 400);
    syncVerticalEdges(state.canvasRoot, state.canvasRoot);
}

function bindZoomControls() {
    const root = state.canvasRoot;
    zoomOut.addEventListener('click', () => changeZoom(zoomStep(false)));
    zoomIn.addEventListener('click', () => changeZoom(zoomStep(true)));
    // A click leaves the button focused, which would keep its tooltip open. A quick tap clicks before Bootstrap shows it, so wait a tick.
    [zoomOut, zoomIn].forEach((button) => button.addEventListener('click', () => {
        setTimeout(() => window.bootstrap.Tooltip.getInstance(button)?.hide());
    }));
    zoomOptions.forEach((option) => option.addEventListener('click', () => {
        changeZoom(option.dataset.zoomLevel === 'fit' ? 'fit' : Number(option.dataset.zoomLevel));
        zoomLabel.focus({ preventScroll: true });
    }));

    // Ctrl/Cmd + +, − and 0 zoom the report anywhere in the builder, the way PDF viewers and Docs take them over.
    document.addEventListener('keydown', (event) => {
        if (!(event.metaKey || event.ctrlKey) || event.altKey) {
            return;
        }
        const increase = { '=': true, '+': true, '-': false, _: false }[event.key];
        if (event.key === '0') {
            event.preventDefault();
            changeZoom('fit');
        } else if (increase !== undefined) {
            event.preventDefault();
            changeZoom(zoomStep(increase));
        }
    });

    // Ctrl/Cmd + wheel, and trackpad pinch (which browsers send as Ctrl + wheel), zoom around the pointer.
    let factor = 1;
    let point = null;
    let frame = 0;
    root.addEventListener('wheel', (event) => {
        if (!(event.ctrlKey || event.metaKey)) {
            return;
        }
        event.preventDefault();
        const pixels = event.deltaY * (event.deltaMode === 1 ? 16 : 1);
        factor *= 2 ** (-Math.max(-150, Math.min(150, pixels)) / 300);
        point = { x: event.clientX, y: event.clientY };
        frame ||= requestAnimationFrame(() => {
            frame = 0;
            changeZoom(zoomPercent * factor, point);
            factor = 1;
        });
    }, { passive: false });

    // Safari sends trackpad pinch as gesture events instead.
    let gestureStart = 100;
    root.addEventListener('gesturestart', (event) => {
        event.preventDefault();
        gestureStart = zoomPercent;
    });
    root.addEventListener('gesturechange', (event) => {
        event.preventDefault();
        changeZoom(gestureStart * event.scale, { x: event.clientX, y: event.clientY });
    });
}

function queuePageSync() {
    pageFrame ||= requestAnimationFrame(() => {
        pageFrame = 0;
        syncPage();
    });
}

// The current page is the one crossing a line 40% down the visible canvas.
function syncPage() {
    if (!pageInput || !(state.canvasRoot instanceof HTMLElement)) {
        return;
    }
    const sheets = [...state.canvasRoot.querySelectorAll('.report-paper-sheet')];
    pageTotal.textContent = String(Math.max(1, sheets.length));
    // As wide as the largest page number, so the field never clips or floats in empty space.
    pageInput.style.width = `${pageTotal.textContent.length + 0.5}ch`;
    if (document.activeElement === pageInput) {
        return;
    }
    const [top, bottom] = visibleBand();
    const line = top + (bottom - top) * 0.4;
    const index = sheets.findIndex((sheet) => sheet.getBoundingClientRect().bottom > line);
    pageInput.value = String(Math.max(1, (index < 0 ? sheets.length - 1 : index) + 1));
}

function goToPage() {
    const sheets = [...state.canvasRoot.querySelectorAll('.report-paper-sheet')];
    const number = Number.parseInt(pageInput.value, 10);
    if (!Number.isFinite(number) || sheets.length === 0) {
        pageInput.value = '';
        pageInput.blur();
        return;
    }
    const page = Math.min(sheets.length, Math.max(1, number));
    pageInput.value = String(page);
    cancelJump();
    glideScroll(sheets[page - 1].getBoundingClientRect().top - visibleBand()[0] - 12);
    pageInput.select();
}

// A fixed 280ms ease-out whatever the distance: the browser's smooth scroll takes over a second across a long report.
function glideScroll(offset) {
    const scroller = desktop.matches ? state.canvasRoot : document.scrollingElement;
    if (motion === 'auto' || Math.abs(offset) < 1) {
        scroller.scrollTop += offset;
        return;
    }
    const from = scroller.scrollTop;
    const started = performance.now();
    const step = (now) => {
        const progress = Math.min(1, (now - started) / 280);
        scroller.scrollTop = from + offset * (1 - (1 - progress) ** 3);
        if (progress < 1) {
            requestAnimationFrame(step);
        }
    };
    requestAnimationFrame(step);
}

function bindPageControls() {
    if (!pageInput) {
        return;
    }
    pageInput.addEventListener('focus', () => pageInput.select());
    pageInput.addEventListener('blur', syncPage);
    pageInput.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            goToPage();
        } else if (event.key === 'Escape') {
            pageInput.blur();
        }
    });
    state.canvasRoot.addEventListener('scroll', queuePageSync, { passive: true });
    window.addEventListener('scroll', queuePageSync, { passive: true });
}

function syncOutline() {
    const drawerOpen = state.blockDrawer.classList.contains('is-open');
    const editing = narrowDesktop.matches && drawerOpen;
    if (!editing) {
        showWhileEditing = false;
    }
    const collapsed = desktop.matches && (!outlinePinned || (editing && !showWhileEditing));
    workspace.classList.toggle('is-outline-collapsed', collapsed);
    const keyboard = !peek.dismissed && rail.querySelector(':focus-visible') !== null;
    rail.classList.toggle('is-peek', collapsed && (peek.held || (!peek.dismissed && (peek.hover || keyboard))));
    rail.inert = !desktop.matches && drawerOpen;
    pin.setAttribute('aria-pressed', String(!collapsed));
}

function bindOutlinePin() {
    let enterTimer;
    let leaveTimer;

    pin.addEventListener('click', (event) => {
        const unpinning = pin.getAttribute('aria-pressed') === 'true';
        outlinePinned = !unpinning;
        // Pinning also overrides the fold-away while the editor needs the width, for this edit.
        showWhileEditing = !unpinning;
        try {
            if (outlinePinned) {
                localStorage.removeItem(workspace.dataset.outlineKey);
            } else {
                localStorage.setItem(workspace.dataset.outlineKey, '1');
            }
        } catch {
            // Storage can be unavailable (private mode); the choice then lasts for this page only.
        }
        // A mouse unpin leaves the list out over the canvas; it slides away once the pointer leaves it.
        if (unpinning && event.detail > 0) {
            clearTimeout(leaveTimer);
            peek.hover = true;
            pin.blur();
        }
        glidePaper();
    });

    rail.addEventListener('pointerenter', (event) => {
        if (event.pointerType === 'touch') {
            return;
        }
        clearTimeout(leaveTimer);
        peek.dismissed = false;
        enterTimer = setTimeout(() => {
            peek.hover = true;
            syncOutline();
        }, 120);
    });
    rail.addEventListener('pointerleave', (event) => {
        if (event.pointerType === 'touch') {
            return;
        }
        clearTimeout(enterTimer);
        leaveTimer = setTimeout(() => {
            peek.hover = false;
            syncOutline();
        }, 250);
    });
    rail.addEventListener('focusin', () => {
        peek.dismissed = false;
        syncOutline();
    });
    rail.addEventListener('focusout', () => setTimeout(syncOutline, 0));
    rail.addEventListener('keydown', (event) => {
        // An open menu takes Escape first.
        if (event.key === 'Escape' && rail.classList.contains('is-peek') && !peek.held) {
            peek.hover = false;
            peek.dismissed = true;
            syncOutline();
        }
    });
    // An open Add section or actions menu keeps the list out, even when the pointer moves onto the flyout.
    rail.addEventListener('shown.bs.dropdown', () => {
        peek.held = true;
        syncOutline();
    });
    rail.addEventListener('hidden.bs.dropdown', () => {
        peek.held = false;
        syncOutline();
    });

    // Shadows under the header and over the footer show there's more of the list to scroll, as on the app's tables.
    const scroller = rail.querySelector('.report-outline-scroll');
    const syncEdges = () => syncVerticalEdges(rail, scroller);
    scroller.addEventListener('scroll', syncEdges, { passive: true });
    new ResizeObserver(syncEdges).observe(scroller);
    new MutationObserver(syncEdges).observe(scroller, { childList: true });

    desktop.addEventListener('change', () => glidePaper());
    narrowDesktop.addEventListener('change', () => glidePaper());
    syncOutline();
}

export function placeSharedLabels() {
    if (!(state.canvasRoot instanceof HTMLElement)) {
        return;
    }
    const above = new Map();

    state.canvasRoot.querySelectorAll('.report-paper-label--shared').forEach((label) => {
        const region = state.canvasRoot.querySelector(`.report-shared-region[data-canvas-block="${CSS.escape(label.dataset.labelFor || '')}"]`);
        const section = label.parentElement;
        if (!(label instanceof HTMLElement) || !region || !section) {
            return;
        }

        // Notes can make a label taller than its section, so the next label starts below it.
        const previous = above.get(section) ?? section.querySelector(':scope > [data-paper-label]');
        const top = region.getBoundingClientRect().top - section.getBoundingClientRect().top;
        label.style.top = `${Math.max(top, previous.offsetTop + previous.offsetHeight + 12)}px`;
        above.set(section, label);
    });
}

function bindPaperZoom() {
    if (!(state.canvasRoot instanceof HTMLElement) || !('ResizeObserver' in window)) {
        updatePaperZoom();
        return;
    }

    let frame = 0;
    const observer = new ResizeObserver(() => {
        if (frame) {
            return;
        }
        frame = requestAnimationFrame(() => {
            frame = 0;
            updatePaperZoom();
            syncVerticalEdges(state.canvasRoot, state.canvasRoot);
        });
    });
    observer.observe(state.canvasRoot);
    updatePaperZoom();
}

function moveDuration() {
    const raw = getComputedStyle(document.documentElement).getPropertyValue('--app-duration-move').trim();
    if (raw.endsWith('ms')) {
        return Number.parseFloat(raw) || 200;
    }
    if (raw.endsWith('s')) {
        return (Number.parseFloat(raw) || 0.2) * 1000;
    }

    return 200;
}

// onDone runs only if this glide finishes; a newer glide cancels it.
export function glidePaper(onDone) {
    const jump = state.scrollTarget;
    // Replacing a glide that was lining up a jump (the drawer opening) finishes that jump instead of dropping it.
    onDone ??= jump ? () => state.scrollTarget === jump && scrollToBlock(jump) : null;
    const scrolled = state.canvasRoot.scrollTop > 0 || state.canvasRoot.scrollLeft > 0;
    const restore = desktop.matches && !jump && scrolled ? captureZoomAnchor() : null;
    state.paperSlide?.finish();
    syncOutline();
    if (state.glideFrame) {
        cancelAnimationFrame(state.glideFrame);
        state.glideFrame = 0;
    }

    const started = performance.now();
    const duration = motion === 'auto' ? 0 : moveDuration() + 40;
    const tick = (now) => {
        updatePaperZoom();
        restore?.();
        if (now - started < duration) {
            state.glideFrame = requestAnimationFrame(tick);
            return;
        }
        state.glideFrame = 0;
        onDone?.();
    };
    state.glideFrame = requestAnimationFrame(tick);
}

// Opening or closing the editor: lay out the end state once, then slide the canvas from where it was with a
// transform. Animating the grid column instead re-lays out every page each frame, which stutters on long reports.
export function slidePaper(change) {
    const root = state.canvasRoot;
    const workspace = root.closest('.report-builder-workspace');
    state.paperSlide?.cancel();
    if (state.glideFrame) {
        cancelAnimationFrame(state.glideFrame);
        state.glideFrame = 0;
    }
    const sheet = [...root.querySelectorAll('.report-paper-sheet')].find((page) => page.getBoundingClientRect().bottom > visibleBand()[0]);
    const before = sheet?.getBoundingClientRect();
    const restore = desktop.matches && !state.scrollTarget ? captureZoomAnchor() : null;
    workspace.classList.add('is-sliding');
    change();
    syncOutline();
    updatePaperZoom();
    restore?.();
    workspace.offsetWidth;
    workspace.classList.remove('is-sliding');
    const after = sheet?.getBoundingClientRect();
    if (motion === 'auto' || !desktop.matches || !before?.width || !after?.width) {
        return;
    }

    const origin = root.getBoundingClientRect();
    const scale = before.width / after.width;
    const x = before.left - origin.left - scale * (after.left - origin.left);
    const y = before.top - origin.top - scale * (after.top - origin.top);
    if (Math.abs(x) < 1 && Math.abs(y) < 1 && Math.abs(scale - 1) < 0.001) {
        return;
    }
    state.paperSlide = root.animate(
        { transformOrigin: ['0 0', '0 0'], transform: [`translate(${x}px, ${y}px) scale(${scale})`, 'none'] },
        { duration: moveDuration(), easing: 'cubic-bezier(0.16, 1, 0.3, 1)' },
    );
}

function sheetSize(sheet) {
    return sheet.closest('.report-sheet--landscape') ? geometry.landscape : geometry.portrait;
}

// Content is measured in the same pixel space as offsetWidth / scrollHeight, which both follow the sheet's CSS zoom.
function measureSheet(sheet) {
    const scope = sheet.querySelector(':scope > .report-paper-scope');
    const { widthMm, printableMm } = sheetSize(sheet);
    const pxPerMm = sheet.offsetWidth > 0 ? sheet.offsetWidth / widthMm : 0;

    return {
        sheet,
        scope,
        padTop: geometry.topMm * pxPerMm,
        padBottom: (geometry.marginsMm - geometry.topMm) * pxPerMm,
        limit: (printableMm - pageSafetyMm) * pxPerMm,
    };
}

function contentHeight(page) {
    if (!(page.scope instanceof HTMLElement)) {
        return 0;
    }

    return page.scope.scrollHeight - page.padTop - page.padBottom;
}

function pageFits(page) {
    if (page.limit <= 0) {
        return true;
    }

    return contentHeight(page) <= page.limit + 0.5;
}

async function warmReportFont() {
    const pending = [
        document.fonts.load("10pt 'DejaVu Sans Condensed'"),
        document.fonts.load("bold 10pt 'DejaVu Sans Condensed'"),
        document.fonts.ready,
    ];
    await Promise.all(pending.map((job) => Promise.resolve(job).catch(() => {})));
}

function readRecords(container) {
    return [...container.children].filter((child) => child.matches('.report-sheet[data-canvas-block]')).map((section, index, sections) => {
        const number = section.querySelector(':scope > [data-paper-label] > span');
        const label = number?.textContent ?? '';
        // The label carries the section's number, which can change without changing its pages.
        number?.replaceChildren();
        const key = section.outerHTML;
        number?.append(label);

        return {
            id: section.dataset.canvasBlock,
            key,
            label,
            share: section.hasAttribute('data-share-page'),
            before: sections[index - 1]?.dataset.canvasBlock ?? null,
            element: section,
            fresh: section,
            result: null,
            dirty: true,
        };
    });
}

function sharedRegion(id) {
    return state.canvasRoot.querySelector(`.report-shared-region[data-canvas-block="${CSS.escape(id)}"]`);
}

function sharedLabel(id) {
    return state.canvasRoot.querySelector(`.report-paper-label--shared[data-label-for="${CSS.escape(id)}"]`);
}

function dropShared(id) {
    sharedRegion(id)?.remove();
    sharedLabel(id)?.remove();
}

// Matches the new HTML to the sections on screen; an outdated one stays visible until its new pages are ready.
function reconcileCanvas(html) {
    const root = state.canvasRoot;
    const template = document.createElement('template');
    template.innerHTML = html;
    const next = readRecords(template.content);
    if (next.length === 0 || records.length === 0) {
        root.replaceChildren(template.content);
        root.querySelectorAll('[data-add-menu]').forEach(bindScrollRegion);
        records = next;
        return;
    }

    const known = new Map(records.map((record) => [record.id, record]));
    records = next.map((record) => {
        const old = known.get(record.id);
        if (!old) {
            return record;
        }
        known.delete(record.id);
        const same = old.key === record.key;

        return {
            ...record,
            element: old.element,
            result: same ? old.result : null,
            dirty: !same || old.dirty || (record.share && record.before !== old.before),
        };
    });
    known.forEach((record) => {
        dropShared(record.id);
        record.element.remove();
    });

    let cursor = root.firstElementChild;
    records.forEach((record) => {
        if (!root.contains(record.element)) {
            if (sharedRegion(record.id)) {
                return;
            }
            // New, or the page it was sharing is gone: show the plain section until it is laid out.
            Object.assign(record, { element: record.fresh, result: null, dirty: true });
        }
        if (cursor === record.element) {
            cursor = cursor.nextElementSibling;
        } else {
            root.insertBefore(record.element, cursor);
        }
    });
    records.forEach((record) => {
        [record.element.querySelector(':scope > [data-paper-label]'), sharedLabel(record.id)].forEach((label) => {
            label?.querySelector('span')?.replaceChildren(record.label);
        });
    });
}

function layoutRecord(index) {
    const root = state.canvasRoot;
    const record = records[index];
    const { element: old, fresh } = record;
    dropShared(record.id);
    if (fresh !== old) {
        const previous = records.slice(0, index).findLast((item) => root.contains(item.element));
        if (previous) {
            previous.element.after(fresh);
        } else {
            root.prepend(fresh);
        }
    }

    const host = record.share ? previousPageSheet(root, fresh.querySelector(':scope > .report-paper-sheet')) : null;
    // Later sections still on the host page from the last layout would make it look fuller than it is.
    host?.querySelectorAll('.report-shared-region').forEach((region) => {
        const later = records.findIndex((item) => item.id === region.dataset.canvasBlock);
        if (later > index) {
            dropShared(records[later].id);
            records[later].dirty = true;
        }
    });

    // Measure at zoom 1: text wraps differently at fractional zoom, and the PDF must get the same breaks at any window size.
    const measured = [fresh, host?.closest('.report-sheet')].filter(Boolean);
    measured.forEach((section) => section.style.setProperty('--report-paper-zoom', '1'));
    const result = paginateSection(root, fresh);
    measured.forEach((section) => section.style.removeProperty('--report-paper-zoom'));

    record.dirty = false;
    // Same content, still starting its own page: nothing after it can have moved, so keep the pages already there.
    if (fresh !== old && result.new_page && JSON.stringify(result) === JSON.stringify(record.result)) {
        fresh.remove();
        return;
    }
    if (fresh !== old) {
        old.remove();
    }
    record.element = fresh;
    record.result = result;
    if (records[index + 1]?.share) {
        records[index + 1].dirty = true;
    }
}

// The next section to lay out: on screen first, but never ahead of an earlier one it may share a page with.
function nextDirty() {
    const [top, bottom] = visibleBand();
    let first = -1;
    let start = -1;
    for (const [index, record] of records.entries()) {
        if (!record.share) {
            start = -1;
        }
        if (!record.dirty) {
            continue;
        }
        start = start < 0 ? index : start;
        first = first < 0 ? index : first;
        const box = (sharedRegion(record.id) ?? record.element).getBoundingClientRect();
        if (box.height > 0 && box.bottom > top && box.top < bottom) {
            return start;
        }
    }

    return first;
}

// Lays out changed sections for about `budget` ms; returns whether any are left.
function layoutDirty(budget) {
    const started = performance.now();
    while (performance.now() - started < budget) {
        const index = nextDirty();
        if (index < 0) {
            return false;
        }
        layoutRecord(index);
    }

    return records.some((record) => record.dirty);
}

// Keeps the open section, or else the one at the top of the view, where it is while the sections around it change height.
function holdScroll(change) {
    const root = state.canvasRoot;
    const [top, bottom] = visibleBand();
    const visible = [...root.querySelectorAll('[data-canvas-block]')].filter((block) => {
        const box = block.getBoundingClientRect();
        return box.bottom > top && box.top < bottom;
    });
    const anchor = visible.find((block) => block.dataset.canvasBlock === state.currentBlockId) ?? visible[0];
    const before = anchor?.getBoundingClientRect().top;
    const focused = document.activeElement;
    const label = focused?.closest('[data-paper-label]');
    const id = label?.dataset.labelFor ?? label?.closest('[data-canvas-block]')?.dataset.canvasBlock;
    change();
    if (id && !focused.isConnected) {
        const next = sharedLabel(id) ?? root.querySelector(`[data-canvas-block="${CSS.escape(id)}"] [data-paper-label]`);
        const index = [...label.querySelectorAll('button')].indexOf(focused);
        const button = next?.querySelectorAll('button')[index];
        (button?.getClientRects().length ? button : next?.querySelector('button') ?? root).focus({ preventScroll: true });
    }
    const after = anchor && root.querySelector(`[data-canvas-block="${CSS.escape(anchor.dataset.canvasBlock)}"]`);
    const shift = after ? after.getBoundingClientRect().top - before : 0;
    // Even an unchanged scrollTop cancels a smooth scroll in progress.
    if (Math.abs(shift) >= 1) {
        (desktop.matches ? root : document.scrollingElement).scrollTop += shift;
    }
}

function finishCanvas() {
    updatePaperZoom();
    numberPages(state.canvasRoot);
    writePageBreaks(Object.fromEntries(records.map((record) => [record.id, record.result])));
    // Before the labels are placed: an "Unsaved" mark changes a label's height.
    syncUnsaved();
    syncMarks();
    placeSharedLabels();
    restoreActiveBlock();
}

// Pages are filled by appending real nodes and reading scrollHeight, so wrapping, repeated headers and margins are measured.
function paginateSection(root, section) {
    const origin = section.querySelector(':scope > .report-paper-sheet');
    const flow = origin?.querySelector('[data-page-flow]');
    if (!(origin instanceof HTMLElement) || section.dataset.blockType === 'title_page' || !(flow instanceof HTMLElement)) {
        return { new_page: true, breaks: [] };
    }

    const previous = section.hasAttribute('data-share-page') ? previousPageSheet(root, origin) : null;
    const outcome = layoutSection(section, origin, flow, previous);
    // The count span is measured as "00 of 00" (equal-width digits), so filling it in never overflows a page.
    fillPageCounts(releaseEmptyOrigin(section, origin, outcome.pages));

    return {
        new_page: outcome.newPage,
        breaks: [...new Set(outcome.breaks)].sort((left, right) => left - right),
    };
}

function layoutSection(section, origin, flow, previous) {
    const own = measureSheet(origin);
    const fitsOnOwnPage = pageFits(own);
    const originScope = own.scope;
    if (previous instanceof HTMLElement && originScope instanceof HTMLElement) {
        const shared = attachSharedRegion(previous, section, flow);
        const host = measureSheet(previous);
        if (pageFits(host)) {
            return { newPage: false, breaks: [], pages: [pageRecord(host, flow)] };
        }
        if (fitsOnOwnPage) {
            detachSharedRegion(shared, originScope, flow);
            return { newPage: true, breaks: [], pages: [pageRecord(own, flow)] };
        }

        return startedInShare(section, flow, splitFlow({
            section,
            origin,
            flow,
            host: previous,
            container: flow,
            newPage: false,
            priorOccupant: true,
        }));
    }

    if (fitsOnOwnPage) {
        return { newPage: true, breaks: [], pages: [pageRecord(own, flow)] };
    }

    const banner = originScope instanceof HTMLElement && [...originScope.children].some((child) => {
        return child !== flow && !child.matches('template');
    });

    return splitFlow({
        section,
        origin,
        flow,
        host: origin,
        container: flow,
        newPage: true,
        priorOccupant: banner,
    });
}

function pageRecord(metrics, container) {
    return {
        ...metrics,
        container,
        placed: false,
        isFresh: true,
        alone: false,
    };
}

function splitFlow({ section, origin, flow, host, container, newPage, priorOccupant }) {
    const template = flow.querySelector(':scope > template[data-page-continued]');
    template?.remove();
    const items = collectItems(flow);
    items.forEach((item) => {
        item.leads.forEach((node) => node.remove());
        if (item.type === 'unit') {
            item.node?.remove();
        } else {
            item.element.remove();
        }
    });

    const breaks = [];
    const pages = [];
    let cursor = pageRecord(measureSheet(host), container);
    cursor.isFresh = !priorOccupant;
    pages.push(cursor);

    const noteBreak = (unitIndex) => {
        // Break 0: the block's first unit moved off the page it started on (e.g. below the banner).
        if (!Number.isInteger(unitIndex) || unitIndex < 0 || breaks.at(-1) === unitIndex) {
            return;
        }
        breaks.push(unitIndex);
    };

    const fits = () => {
        keepOneHeading(cursor.container);
        return pageFits(cursor);
    };

    const canMoveToFreshPage = () => cursor.placed || !cursor.isFresh;

    // Moving a table off a page that holds only the banner would leave it nearly blank, so the table starts there and splits.
    const onlyBanner = () => !cursor.placed && !cursor.isFresh && host === origin;

    const markOversize = () => {
        keepOneHeading(cursor.container);
        cursor.sheet.dataset.pageOversize = '';
        if (!cursor.sheet.querySelector(':scope > .report-page-oversize-notice')) {
            const note = document.createElement('p');
            note.className = 'report-page-oversize-notice';
            note.textContent = 'Too tall for one page; the PDF continues it on the next page.';
            cursor.sheet.append(note);
        }
        cursor.alone = true;
        cursor.placed = true;
        cursor.isFresh = false;
    };

    const beginContinuation = (unitIndex) => {
        const sheet = origin.cloneNode(false);
        sheet.removeAttribute('data-page-oversize');
        const scope = document.createElement('div');
        scope.className = 'report-paper-scope';
        sheet.append(scope);
        if (template instanceof HTMLTemplateElement) {
            scope.append(template.content.cloneNode(true));
        }
        if (cursor.sheet.closest('.report-sheet') === section) {
            cursor.sheet.after(sheet);
        } else {
            const original = section.querySelector(':scope > .report-paper-sheet');
            if (original) {
                original.before(sheet);
            } else {
                section.append(sheet);
            }
        }
        noteBreak(unitIndex);
        cursor = pageRecord(measureSheet(sheet), scope);
        pages.push(cursor);
    };

    // Starts a page and returns a way back, for content that may not fit there either.
    const tryContinuation = (unitIndex) => {
        const saved = cursor;
        const breakCount = breaks.length;
        beginContinuation(unitIndex);

        return () => {
            cursor.sheet.remove();
            pages.pop();
            breaks.length = breakCount;
            cursor = saved;
        };
    };

    const placeNodes = (nodes, unitIndex) => {
        const list = nodes.filter((node) => node instanceof Element);
        if (list.length === 0) {
            return;
        }
        list.forEach((node) => cursor.container.append(node));
        if (fits()) {
            cursor.placed = true;
            cursor.isFresh = false;
            return;
        }
        list.forEach((node) => node.remove());
        if (!canMoveToFreshPage()) {
            list.forEach((node) => cursor.container.append(node));
            markOversize();
            return;
        }
        beginContinuation(unitIndex);
        list.forEach((node) => cursor.container.append(node));
        if (!fits()) {
            markOversize();
            return;
        }
        cursor.placed = true;
        cursor.isFresh = false;
    };

    const placeSet = (item) => {
        if (item.units.length === 0) {
            placeNodes([...item.leads, item.element], null);
            return;
        }

        const whole = [...item.leads, item.element];
        whole.forEach((node) => cursor.container.append(node));
        if (fits()) {
            cursor.placed = true;
            cursor.isFresh = false;
            return;
        }
        whole.forEach((node) => node.remove());

        if (canMoveToFreshPage() && !onlyBanner()) {
            const undoPage = tryContinuation(item.units[0].index);
            whole.forEach((node) => cursor.container.append(node));
            if (fits()) {
                cursor.placed = true;
                cursor.isFresh = false;
                return;
            }
            whole.forEach((node) => node.remove());
            undoPage();
        }

        splitSet(item);
    };

    const splitSet = (item) => {
        item.units.forEach((unit) => unit.node.remove());
        let shell = null;
        let originalFree = true;
        let leadsParked = item.leads.length === 0;

        const mount = (withLeads, unit) => {
            if (originalFree) {
                shell = item.element;
                originalFree = false;
            } else {
                shell = item.element.cloneNode(false);
                item.repeats.forEach((repeat) => shell.append(repeat.cloneNode(true)));
            }
            if (unit.node.dataset.continues) {
                shell.append(continuedRows(unit.node));
            }
            if (withLeads) {
                item.leads.forEach((node) => cursor.container.append(node));
            }
            cursor.container.append(shell);
        };

        const unmount = () => {
            shell.remove();
            if (shell === item.element) {
                originalFree = true;
            }
            shell = null;
            if (!leadsParked) {
                item.leads.forEach((node) => node.remove());
            }
        };

        // Units marked keep-with-previous move together; a group taller than a page is placed unit by unit instead.
        const queue = [];
        item.units.forEach((unit) => {
            if (queue.length > 0 && unit.node.hasAttribute('data-keep-with-previous')) {
                queue.at(-1).push(unit);
            } else {
                queue.push([unit]);
            }
        });

        while (queue.length > 0) {
            const group = queue.shift();
            const [unit] = group;
            const nodes = group.map((member) => member.node);
            // The first three (family, type, first sub-activity) stay together, so no heading row ends a page alone.
            const splitGroup = () => {
                const lead = group.length > 3 ? [group.splice(0, 3)] : [];
                queue.unshift(...lead, ...group.map((member) => [member]));
            };
            if (cursor.alone) {
                beginContinuation(unit.index);
                shell = null;
            }
            if (!(shell instanceof Element) || !shell.isConnected) {
                mount(!leadsParked, unit);
            }
            shell.append(...nodes);
            if (fits()) {
                cursor.placed = true;
                cursor.isFresh = false;
                leadsParked = true;
                continue;
            }

            nodes.forEach((node) => node.remove());
            const stranded = !item.units.some((candidate) => shell.contains(candidate.node));
            if (stranded) {
                unmount();
                if (group.length > 1 && (!canMoveToFreshPage() || (onlyBanner() && group.length > 3))) {
                    splitGroup();
                    continue;
                }
                if (!canMoveToFreshPage()) {
                    mount(!leadsParked, unit);
                    shell.append(unit.node);
                    markOversize();
                    leadsParked = true;
                    shell = null;
                    continue;
                }
            }

            const previousShell = shell;
            const undoPage = tryContinuation(unit.index);
            mount(!leadsParked, unit);
            shell.append(...nodes);
            if (fits()) {
                cursor.placed = true;
                cursor.isFresh = false;
            } else if (group.length > 1) {
                nodes.forEach((node) => node.remove());
                unmount();
                undoPage();
                shell = previousShell;
                splitGroup();
                continue;
            } else {
                markOversize();
                shell = null;
            }
            leadsParked = true;
        }
    };

    items.forEach((item) => {
        if (cursor.alone) {
            const index = item.type === 'set' ? item.units[0]?.index ?? null : item.index;
            beginContinuation(index);
        }
        if (item.type === 'set') {
            placeSet(item);
            return;
        }
        placeNodes([...item.leads, item.node], item.index);
    });

    return { newPage, breaks, pages };
}

// A shared region that received nothing is not a start: the block's first page is its own sheet.
function startedInShare(section, flow, outcome) {
    const region = flow.parentElement;
    if (!(region instanceof HTMLElement) || !region.matches('.report-shared-region')) {
        return outcome;
    }
    const occupied = [...flow.children].some((child) => !child.matches('template')) || flow.textContent.trim() !== '';
    if (occupied) {
        return outcome;
    }

    const id = section.dataset.canvasBlock || '';
    region.closest('.report-sheet')?.querySelector(`:scope > .report-paper-label--shared[data-label-for="${CSS.escape(id)}"]`)?.remove();
    region.remove();

    return {
        newPage: true,
        // Nothing landed in the shared region, so the block simply starts on its own page.
        breaks: outcome.breaks.filter((index) => index !== 0),
        pages: outcome.pages.filter((page) => page.container !== flow && page.container?.isConnected),
    };
}

// Names the family, and the type when it was split, again on a page that opens partway through. Keep in step with ReportPageSplitter::continuedRows().
function continuedRows(unit) {
    const body = document.createElement('tbody');
    const names = [['matrix-family', unit.dataset.continues], ['matrix-type matrix-open', unit.dataset.continuesType]];
    names.filter(([, name]) => name).forEach(([className, name]) => {
        const cell = body.insertRow().insertCell();
        cell.parentElement.className = className;
        cell.className = 'matrix-label';
        cell.colSpan = unit.rows[0].cells.length;
        const note = document.createElement('span');
        note.className = 'matrix-continued';
        note.textContent = '(continued)';
        cell.append(`${name} `, note);
    });

    return body;
}

// The original heading travels with the first unit, so a continuation page must not also repeat it.
function keepOneHeading(container) {
    if (!(container instanceof Element)) {
        return;
    }
    const headings = [...container.querySelectorAll(':scope > .module-intro')].filter((node) => node.querySelector('[data-page-count]'));
    if (headings.length > 1) {
        headings[0].remove();
    }
}

function collectItems(flow) {
    const items = [];
    let index = 0;
    let leads = [];
    [...flow.children].forEach((child) => {
        if (child.matches('template')) {
            return;
        }
        if (child.hasAttribute('data-keep-with-next')) {
            leads.push(child);
            return;
        }
        if (child.hasAttribute('data-page-set')) {
            const repeats = [];
            const units = [];
            [...child.children].forEach((part) => {
                if (part.hasAttribute('data-page-repeat')) {
                    repeats.push(part);
                    return;
                }
                units.push({ index, node: part });
                index += 1;
            });
            items.push({ type: 'set', leads, element: child, repeats, units });
            leads = [];
            return;
        }
        items.push({ type: 'unit', index, leads, node: child });
        index += 1;
        leads = [];
    });
    if (leads.length > 0) {
        items.push({ type: 'unit', index: null, leads, node: null });
    }

    return items;
}

function previousPageSheet(root, sheet) {
    const sheets = [...root.querySelectorAll('.report-paper-sheet:not(.report-paper-sheet--empty)')];
    const index = sheets.indexOf(sheet);

    return index > 0 ? sheets[index - 1] : null;
}

function attachSharedRegion(hostSheet, section, flow) {
    const scope = hostSheet.querySelector(':scope > .report-paper-scope');
    const id = section.dataset.canvasBlock || '';
    const region = document.createElement('div');
    region.className = 'report-shared-region';
    region.dataset.openBlock = id;
    region.dataset.canvasBlock = id;
    scope?.append(region);
    region.append(flow);
    const label = section.querySelector(':scope > [data-paper-label]');
    const target = hostSheet.closest('.report-sheet');
    let sharedLabel = null;
    if (label instanceof HTMLElement && target instanceof HTMLElement) {
        sharedLabel = label.cloneNode(true);
        sharedLabel.classList.add('report-paper-label--shared');
        sharedLabel.dataset.labelFor = id;
        target.append(sharedLabel);
    }

    return { region, sharedLabel };
}

function detachSharedRegion(shared, originScope, flow) {
    shared.sharedLabel?.remove();
    shared.region.remove();
    originScope.append(flow);
}

function sheetIsEmpty(sheet) {
    const scope = sheet.querySelector(':scope > .report-paper-scope');
    if (!(scope instanceof HTMLElement)) {
        return true;
    }

    return [...scope.children].every((child) => {
        if (child.matches('template')) {
            return true;
        }
        if (!child.matches('.report-flow')) {
            return false;
        }

        return [...child.children].every((node) => node.matches('template')) && child.textContent.trim() === '';
    });
}

function releaseEmptyOrigin(section, origin, pages) {
    if (!origin.isConnected || !sheetIsEmpty(origin)) {
        return pages;
    }

    const remaining = pages.filter((page) => page.sheet !== origin);
    origin.remove();
    if (section.isConnected && !section.querySelector(':scope > .report-paper-sheet')) {
        section.remove();
    }

    return remaining;
}

function fillPageCounts(pages) {
    const live = pages.filter((page) => page.sheet.isConnected && page.container?.isConnected);
    const total = live.length;
    live.forEach((page, index) => {
        page.container.querySelectorAll('[data-page-count]').forEach((span) => {
            span.textContent = `${index + 1} of ${total}`;
            span.classList.toggle('is-pending', total <= 1);
        });
    });
}

function numberPages(root) {
    const sheets = [...root.querySelectorAll('.report-paper-sheet:not(.report-paper-sheet--empty)')];
    // An oversize sheet holds what the PDF prints over several pages, so it counts as that many.
    const spans = sheets.map((sheet) => {
        if (!sheet.hasAttribute('data-page-oversize')) {
            return 1;
        }
        const page = measureSheet(sheet);
        return page.limit > 0 ? Math.max(1, Math.ceil(contentHeight(page) / page.limit)) : 1;
    });
    const total = spans.reduce((sum, span) => sum + span, 0);
    const title = state.titleEl?.textContent?.trim() || 'Agreement report';
    let first = 1;
    sheets.forEach((sheet, index) => {
        sheet.querySelectorAll(':scope > [data-page-footer]').forEach((node) => node.remove());
        // The title page counts as page 1 but prints no footer, as in the PDF.
        if (!sheet.closest('[data-block-type="title_page"]')) {
            sheet.append(pageFooter(first, first + spans[index] - 1, total, title));
        }
        first += spans[index];
    });
}

function pageFooter(page, lastPage, total, title) {
    const footer = document.createElement('div');
    footer.className = 'report-page-footer';
    footer.dataset.pageFooter = '';
    const name = document.createElement('span');
    name.textContent = title;
    const pages = document.createElement('span');
    pages.textContent = lastPage > page ? `Pages ${page}–${lastPage} of ${total}` : `Page ${page} of ${total}`;
    footer.append(name, pages);

    return footer;
}

function writePageBreaks(breaks) {
    const input = state.shell?.querySelector('[data-page-breaks]');
    if (input instanceof HTMLInputElement) {
        input.value = JSON.stringify(breaks);
    }
}

function restoreActiveBlock() {
    const id = state.currentBlockId;
    if (!id || !(state.canvasRoot instanceof HTMLElement)) {
        return;
    }

    state.canvasRoot.querySelectorAll('.is-active').forEach((element) => element.classList.remove('is-active'));
    state.canvasRoot.querySelectorAll(`[data-canvas-block="${CSS.escape(id)}"]`).forEach((element) => {
        element.classList.add('is-active');
    });
}

// `ids` lists every section on the page in view (several when they share it); `id` leads them.
export function markInView(id, ids = id ? [id] : []) {
    if (id === state.inViewId && ids.join() === state.inViewIds.join()) {
        return;
    }

    const items = ids
        .map((sectionId) => state.outlineRoot?.querySelector(`[data-outline-item="${CSS.escape(sectionId)}"]`))
        .filter((item) => item instanceof HTMLElement);
    if (id && items.length === 0) {
        return;
    }

    state.inViewId = id;
    state.inViewIds = ids;
    state.outlineRoot?.querySelectorAll('.is-in-view').forEach((element) => element.classList.remove('is-in-view'));
    items.forEach((item) => item.classList.add('is-in-view'));
    items[0]?.scrollIntoView({ block: 'nearest' });
}

function pickInView() {
    // shortcut: below 992px the page scrolls, not the canvas, so the spy is off there; add a viewport-based spy if phones need it.
    if (state.scrollTarget || !(state.canvasRoot instanceof HTMLElement) || !desktop.matches) {
        return;
    }

    // The page with the most on screen wins, with every section on it: its own and any sharing it.
    const root = state.canvasRoot.getBoundingClientRect();
    let bestSheet = null;
    let bestArea = 0;
    state.canvasRoot.querySelectorAll('.report-sheet > [data-open-block]').forEach((sheet) => {
        const area = visibleArea(sheet, root);
        if (area > bestArea) {
            bestArea = area;
            bestSheet = sheet;
        }
    });
    const ids = bestSheet
        ? [bestSheet.dataset.openBlock, ...[...bestSheet.querySelectorAll('.report-shared-region[data-open-block]')].map((region) => region.dataset.openBlock)].filter(Boolean)
        : [];
    markInView(ids[0] ?? null, ids);
}

function visibleArea(element, root) {
    const box = element.getBoundingClientRect();
    const top = Math.max(root.top, box.top);
    const bottom = Math.min(root.bottom, box.bottom);
    const left = Math.max(root.left, box.left);
    const right = Math.min(root.right, box.right);

    return bottom > top && right > left ? (bottom - top) * (right - left) : 0;
}

function onCanvasScroll() {
    syncVerticalEdges(state.canvasRoot, state.canvasRoot);
    if (state.scrollTarget) {
        if (state.scrollTimer !== null) {
            clearTimeout(state.scrollTimer);
            state.scrollTimer = setTimeout(finishJump, 150);
        }
        return;
    }
    if (state.scrollFrame) {
        return;
    }
    state.scrollFrame = requestAnimationFrame(() => {
        state.scrollFrame = 0;
        pickInView();
    });
}

function bindScrollSpy() {
    state.scrollSpy?.disconnect();
    state.canvasRoot?.removeEventListener('scroll', onCanvasScroll);
    if (!(state.canvasRoot instanceof HTMLElement)) {
        return;
    }

    const watched = [...state.canvasRoot.querySelectorAll('[data-open-block]')];
    state.scrollSpy = new IntersectionObserver(() => {
        pickInView();
    }, {
        root: state.canvasRoot,
        threshold: [0, 0.25, 0.5, 0.75, 1],
    });
    watched.forEach((element) => state.scrollSpy.observe(element));
    state.canvasRoot.addEventListener('scroll', onCanvasScroll, { passive: true });
    pickInView();
}

export function bindScrollRegion(region) {
    if (region.matches('.report-scroll')) {
        const sync = () => syncVerticalEdges(region.parentElement, region);
        region.addEventListener('scroll', sync, { passive: true });
        new ResizeObserver(sync).observe(region);
    }
    let timer;
    region.addEventListener('scroll', () => {
        region.classList.add('is-scrolling');
        clearTimeout(timer);
        timer = setTimeout(() => region.classList.remove('is-scrolling'), 500);
    }, { passive: true });
}

export function updateCanvas(payload) {
    if (typeof payload.activity_label === 'string') {
        state.shell.querySelector('[data-builder-activity]').textContent = payload.activity_label;
    }

    if (state.titleEl && typeof payload.title === 'string') {
        state.titleEl.textContent = payload.title;
    }

    if (state.canvasRoot && typeof payload.canvas_html === 'string') {
        holdScroll(() => reconcileCanvas(payload.canvas_html));
        paginatePending();
    } else if (state.titleEl && typeof payload.title === 'string') {
        const title = state.titleEl.textContent.trim() || 'Agreement report';
        state.canvasRoot?.querySelectorAll('[data-page-footer] > span:first-child').forEach((node) => {
            node.textContent = title;
        });
    }
}

export function initCanvas() {
    [
        state.canvasRoot,
        state.outlineRoot,
        ...state.shell.querySelectorAll('[data-add-menu]'),
        state.blockDrawer?.querySelector('.form-drawer-body'),
        state.blockDrawer?.querySelector('[data-merge-theirs] .report-scroll'),
    ].filter(Boolean).forEach(bindScrollRegion);
    state.canvasRoot?.addEventListener('scrollend', finishJump);
    // A manual scroll during an outline jump hands the spy back to what is actually visible.
    ['wheel', 'touchstart', 'keydown'].forEach((type) => state.canvasRoot?.addEventListener(type, cancelJump, { passive: true }));
    bindOutlinePin();
    bindZoomControls();
    bindPageControls();
    bindPaperZoom();
    if (state.canvasRoot instanceof HTMLElement) {
        records = readRecords(state.canvasRoot);
        paginatePending();
    }
}

async function paginatePending() {
    const generation = ++paginationGeneration;
    await warmReportFont();
    let pending = true;
    while (pending && generation === paginationGeneration) {
        holdScroll(() => {
            pending = layoutDirty(paginationSliceMs);
            if (!pending) {
                finishCanvas();
            }
        });
        if (pending) {
            await new Promise((resolve) => setTimeout(resolve));
        }
    }
    if (generation !== paginationGeneration) {
        return;
    }

    // A jump requested meanwhile (restoring the open section after a reload) wins over the old position.
    if (state.scrollTarget) {
        scrollToBlock(state.scrollTarget);
    }
    syncVerticalEdges(state.canvasRoot, state.canvasRoot);
    bindScrollSpy();
    queuePageSync();
}

// An export sends every section's page breaks, so it can't leave while some are still waiting.
export function finishPagination() {
    if (records.some((record) => record.dirty)) {
        layoutDirty(Infinity);
        finishCanvas();
    }
}
