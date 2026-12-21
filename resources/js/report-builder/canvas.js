import { syncVerticalEdges } from '../table-scroll.js';
import { state } from './state.js';

const geometry = readPageGeometry();
const pageSafetyMm = 2;
let paginationGeneration = 0;
const motion = state.shell && window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
const paperGutter = 24;
// Section labels sit in a left gutter (matches .has-side-labels padding) unless the canvas is phone-narrow.
const labelGutter = 120;
const labelGutterMinWidth = 480;

export function scrollToBlock(id) {
    const block = state.canvasRoot?.querySelector(`[data-canvas-block="${CSS.escape(id)}"]`);
    if (!block) {
        cancelJump();
        return;
    }
    if (window.matchMedia('(min-width: 992px)').matches) {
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
    const zoom = String(Math.min(1, Math.max(0, (state.canvasRoot.clientWidth - leftGutter - paperGutter) / basis)));
    if (state.canvasRoot.style.getPropertyValue('--report-paper-zoom') !== zoom) {
        state.canvasRoot.style.setProperty('--report-paper-zoom', zoom);
    }
    placeSharedLabels();
}

function placeSharedLabels() {
    if (!(state.canvasRoot instanceof HTMLElement)) {
        return;
    }

    state.canvasRoot.querySelectorAll('.report-paper-label--shared').forEach((label) => {
        const region = state.canvasRoot.querySelector(`.report-shared-region[data-canvas-block="${CSS.escape(label.dataset.labelFor || '')}"]`);
        const section = label.parentElement;
        if (!(label instanceof HTMLElement) || !region || !section) {
            return;
        }

        label.style.top = `${region.getBoundingClientRect().top - section.getBoundingClientRect().top}px`;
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
    if (state.glideFrame) {
        cancelAnimationFrame(state.glideFrame);
        state.glideFrame = 0;
    }

    const started = performance.now();
    const duration = motion === 'auto' ? 0 : moveDuration() + 40;
    const tick = (now) => {
        updatePaperZoom();
        if (now - started < duration) {
            state.glideFrame = requestAnimationFrame(tick);
            return;
        }
        state.glideFrame = 0;
        onDone?.();
    };
    state.glideFrame = requestAnimationFrame(tick);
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

// Pages are filled by appending real nodes and reading scrollHeight, so wrapping, repeated headers and margins are measured.
async function paginateCanvas(generation) {
    const root = state.canvasRoot;
    if (!(root instanceof HTMLElement) || generation !== paginationGeneration) {
        return;
    }

    await warmReportFont();
    if (generation !== paginationGeneration || state.canvasRoot !== root) {
        return;
    }

    // Measure at zoom 1: text wraps differently at fractional zoom, and the PDF must get the same breaks at any window size.
    root.style.setProperty('--report-paper-zoom', '1');
    const breaks = {};
    root.querySelectorAll('.report-sheet[data-canvas-block]').forEach((section) => {
        paginateSection(root, section, breaks);
    });
    updatePaperZoom();

    numberPages(root);
    writePageBreaks(breaks);
    placeSharedLabels();
    restoreActiveBlock();
}

function paginateSection(root, section, breaks) {
    const id = section.dataset.canvasBlock || '';
    const origin = section.querySelector(':scope > .report-paper-sheet');
    const flow = origin?.querySelector('[data-page-flow]');
    if (!(origin instanceof HTMLElement) || section.dataset.blockType === 'title_page' || !(flow instanceof HTMLElement)) {
        breaks[id] = { new_page: true, breaks: [] };
        return;
    }

    const previous = section.hasAttribute('data-share-page') ? previousPageSheet(root, origin) : null;
    const outcome = layoutSection(section, origin, flow, previous);
    // The count span is measured as "00 of 00" (equal-width digits), so filling it in never overflows a page.
    fillPageCounts(releaseEmptyOrigin(section, origin, outcome.pages));

    breaks[id] = {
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

        if (canMoveToFreshPage()) {
            const saved = cursor;
            const breakCount = breaks.length;
            beginContinuation(item.units[0].index);
            whole.forEach((node) => cursor.container.append(node));
            if (fits()) {
                cursor.placed = true;
                cursor.isFresh = false;
                return;
            }
            whole.forEach((node) => node.remove());
            cursor.sheet.remove();
            pages.pop();
            breaks.length = breakCount;
            cursor = saved;
        }

        splitSet(item);
    };

    const splitSet = (item) => {
        item.units.forEach((unit) => unit.node.remove());
        let shell = null;
        let originalFree = true;
        let leadsParked = item.leads.length === 0;

        const mount = (withLeads) => {
            if (originalFree) {
                shell = item.element;
                originalFree = false;
            } else {
                shell = item.element.cloneNode(false);
                item.repeats.forEach((repeat) => shell.append(repeat.cloneNode(true)));
            }
            if (withLeads) {
                item.leads.forEach((node) => cursor.container.append(node));
            }
            cursor.container.append(shell);
        };

        item.units.forEach((unit, index) => {
            if (cursor.alone) {
                beginContinuation(unit.index);
                shell = null;
            }
            if (!(shell instanceof Element) || !shell.isConnected) {
                mount(!leadsParked && index === 0);
            }
            shell.append(unit.node);
            if (fits()) {
                cursor.placed = true;
                cursor.isFresh = false;
                leadsParked = true;
                return;
            }

            unit.node.remove();
            const stranded = !item.units.some((candidate) => shell.contains(candidate.node));
            if (stranded) {
                shell.remove();
                if (shell === item.element) {
                    originalFree = true;
                }
                shell = null;
                if (!leadsParked) {
                    item.leads.forEach((node) => node.remove());
                }
                if (!canMoveToFreshPage()) {
                    mount(!leadsParked);
                    shell.append(unit.node);
                    markOversize();
                    leadsParked = true;
                    shell = null;
                    return;
                }
            }

            beginContinuation(unit.index);
            shell = null;
            mount(!leadsParked);
            shell.append(unit.node);
            if (!fits()) {
                markOversize();
                shell = null;
                leadsParked = true;
                return;
            }
            cursor.placed = true;
            cursor.isFresh = false;
            leadsParked = true;
        });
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

export function markInView(id) {
    if (id === state.inViewId) {
        return;
    }

    const item = id
        ? state.outlineRoot?.querySelector(`[data-outline-item="${CSS.escape(id)}"]`)
        : null;
    if (id && !(item instanceof HTMLElement)) {
        return;
    }

    state.inViewId = id;
    state.outlineRoot?.querySelectorAll('.is-in-view').forEach((element) => element.classList.remove('is-in-view'));
    if (item instanceof HTMLElement) {
        item.classList.add('is-in-view');
        item.scrollIntoView({ block: 'nearest' });
    }
}

function pickInView() {
    // shortcut: below 992px the page scrolls, not the canvas, so the spy is off there; add a viewport-based spy if phones need it.
    if (state.scrollTarget || !(state.canvasRoot instanceof HTMLElement) || window.matchMedia('(max-width: 991.98px)').matches) {
        return;
    }

    const root = state.canvasRoot.getBoundingClientRect();
    const regions = [...state.canvasRoot.querySelectorAll('.report-shared-region[data-open-block]')];
    let bestId = null;
    let bestArea = 0;
    state.canvasRoot.querySelectorAll('.report-paper-sheet[data-open-block]').forEach((sheet) => {
        if (!(sheet instanceof HTMLElement)) {
            return;
        }

        let area = visibleArea(sheet, root);
        regions.forEach((region) => {
            if (sheet.contains(region)) {
                area -= visibleArea(region, root);
            }
        });
        if (area > bestArea) {
            bestArea = area;
            bestId = sheet.dataset.openBlock || null;
        }
    });
    regions.forEach((region) => {
        if (!(region instanceof HTMLElement)) {
            return;
        }

        const area = visibleArea(region, root);
        if (area > bestArea) {
            bestArea = area;
            bestId = region.dataset.openBlock || null;
        }
    });
    markInView(bestId);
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

    const watched = [...state.canvasRoot.querySelectorAll('.report-paper-sheet[data-open-block], .report-shared-region[data-open-block]')];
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
    if (state.titleEl && typeof payload.title === 'string') {
        state.titleEl.textContent = payload.title;
        const exportButton = state.shell.querySelector('[data-export-button]');
        if (exportButton instanceof HTMLElement) {
            exportButton.dataset.confirmRecord = payload.title;
        }
    }

    if (state.canvasRoot && typeof payload.canvas_html === 'string') {
        const top = state.canvasRoot.scrollTop;
        const generation = ++paginationGeneration;
        state.canvasRoot.innerHTML = payload.canvas_html;
        state.canvasRoot.querySelectorAll('[data-add-menu]').forEach(bindScrollRegion);
        updatePaperZoom();
        finishPagination(generation, top);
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
    ].filter(Boolean).forEach(bindScrollRegion);
    state.canvasRoot?.addEventListener('scrollend', finishJump);
    // A manual scroll during an outline jump hands the spy back to what is actually visible.
    ['wheel', 'touchstart', 'keydown'].forEach((type) => state.canvasRoot?.addEventListener(type, cancelJump, { passive: true }));
    bindPaperZoom();
    const generation = ++paginationGeneration;
    finishPagination(generation, state.canvasRoot?.scrollTop ?? 0);
}

function finishPagination(generation, scrollTop) {
    paginateCanvas(generation).then(() => {
        if (generation !== paginationGeneration || !(state.canvasRoot instanceof HTMLElement)) {
            return;
        }
        // Restore after pagination: the unsplit canvas is shorter and would clamp the scroll position.
        // A jump requested meanwhile (restoring the open section after a reload) wins over the old position.
        if (state.scrollTarget) {
            scrollToBlock(state.scrollTarget);
        } else {
            state.canvasRoot.scrollTop = scrollTop;
        }
        syncVerticalEdges(state.canvasRoot, state.canvasRoot);
        bindScrollSpy();
    }).catch((error) => {
        console.error(error);
    });
}
