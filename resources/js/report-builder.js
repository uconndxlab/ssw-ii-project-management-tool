import { initializeInlineStringList } from './inline-string-list.js';
import { syncVerticalEdges } from './table-scroll.js';
import { disposeTooltips, initTooltips } from './tooltips.js';

const shell = document.querySelector('[data-report-builder]');

if (shell instanceof HTMLElement) {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const outlineRoot = shell.querySelector('[data-report-outline]');
    const menu = shell.querySelector('.report-builder-rail [data-add-menu]');
    const flyout = shell.querySelector('[data-add-flyout-menu]');
    let flyoutAnchor = null;
    const canvasRoot = shell.querySelector('[data-report-canvas]');
    const titleEl = shell.querySelector('[data-builder-title]');
    // Letter paper and the PDF margins (14mm top, 18mm bottom), as in ReportPagePacker.
    const SHEET_MARGINS_MM = 32;
    const SHEET_TOP_MM = 14;
    const blockDrawer = document.getElementById('report-block-drawer');
    const settingsModal = document.getElementById('report-settings-modal');
    const settingsDialog = window.bootstrap.Modal.getOrCreateInstance(settingsModal);
    const settingsButton = shell.querySelector('[data-open-settings]');
    const editorForm = shell.querySelector('[data-block-editor-form]');
    const subtitleEl = shell.querySelector('[data-drawer-subtitle]');
    const drawerTitle = document.getElementById('report-block-drawer-title');
    const drawerSelect = shell.querySelector('[data-drawer-block-select]');
    const prevButton = shell.querySelector('[data-drawer-prev]');
    const nextButton = shell.querySelector('[data-drawer-next]');

    let currentBlockId = null;
    let nextBlockId = null;
    let prevBlockId = null;
    let editorDirty = false;
    let conflicted = false;
    let conflictDialogOpen = false;
    let autosaveTimer = null;
    let autosaveFlight = null;
    let dragIds = [];
    let dragPoint = null;
    let ignoreRowClick = false;
    let openSequence = 0;
    let scrollSpy = null;
    let inViewId = null;
    let scrollTarget = null;
    let scrollTimer = null;
    let glideFrame = 0;

    const motion = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
    const paperGutter = 24;
    // Section labels sit in a left gutter (matches .has-side-labels padding) unless the canvas is phone-narrow.
    const labelGutter = 120;
    const labelGutterMinWidth = 480;

    function announce(message) {
        const live = document.getElementById('app-live');
        if (!live) {
            return;
        }

        live.textContent = '';
        live.textContent = message;
    }

    function toast(message, tone) {
        if (typeof window.appToast === 'function') {
            window.appToast(message, { tone });
        }
    }

    function setStatus(text) {
        shell.querySelectorAll('[data-builder-status]').forEach((element) => {
            element.textContent = conflicted ? 'Not saved' : text;
        });
    }

    function firstError(payload) {
        const errors = payload && payload.errors;
        if (errors && typeof errors === 'object') {
            const first = Object.values(errors)[0];
            if (Array.isArray(first) && typeof first[0] === 'string') {
                return first[0];
            }
        }

        return payload && typeof payload.message === 'string' ? payload.message : '';
    }

    function blockUrl(id) {
        return (shell.dataset.blockUrlTemplate || '').replace('__BLOCK__', encodeURIComponent(id));
    }

    function editorUrl(id) {
        return (shell.dataset.editorUrlTemplate || '').replace('__BLOCK__', encodeURIComponent(id));
    }

    function outlineItems() {
        return outlineRoot ? [...outlineRoot.querySelectorAll('[data-outline-item]')] : [];
    }

    function outlineIds() {
        return outlineItems().map((item) => item.dataset.outlineItem).filter((id) => typeof id === 'string');
    }

    async function showConflict(message) {
        if (conflictDialogOpen) {
            return;
        }

        announce(message);
        if (typeof window.appConfirm !== 'function') {
            toast(message, 'danger');
            return;
        }

        conflictDialogOpen = true;
        // appConfirm refuses while another confirm (e.g. Remove section) is open, so wait for it to close.
        const openDialog = document.querySelector('[data-confirm-dialog]');
        if (openDialog instanceof HTMLDialogElement && openDialog.open) {
            await new Promise((resolve) => openDialog.addEventListener('close', resolve, { once: true }));
        }
        const reload = await window.appConfirm({
            title: 'Changed elsewhere',
            message: message + ' Reload to see the latest. Your unsaved changes here will be lost.',
            action: 'Reload',
            tone: 'warning',
        });
        conflictDialogOpen = false;
        if (reload) {
            discardPending();
            window.location.reload();
        }
    }

    async function request(url, method, body, options = {}) {
        const loading = method === 'GET';
        let response;
        try {
            response = await fetch(url, {
                method,
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: body ?? undefined,
            });
        } catch {
            const message = loading
                ? 'That section could not be loaded. Try again.'
                : 'The report could not be saved. Check your connection and try again.';
            if (!loading) {
                setStatus('Not saved');
            }
            toast(message, 'danger');
            announce(message);
            return null;
        }

        // Every endpoint answers with JSON, so an unreadable body (e.g. a dropped connection) is a failure.
        const parsed = await response.json().catch(() => null);
        const payload = parsed ?? {};
        if (!response.ok || parsed === null) {
            if (response.status === 404 && options.ignoreMissing) {
                return { missing: true };
            }

            const message = loading
                ? 'That section could not be loaded. Try again.'
                : (firstError(payload) || 'The report could not be saved. Try again.');
            if (response.status === 409) {
                conflicted = true;
                setStatus('Not saved');
                cancelAutosaveTimer();
                void showConflict(message);
                return null;
            }
            if (!loading) {
                setStatus('Not saved');
            }
            toast(message, 'danger');
            announce(message);
            return null;
        }

        return payload;
    }

    function markSaved(message) {
        setStatus('All changes saved');
        announce(message);
    }

    function applyFragments(payload) {
        const marked = inViewId;
        if (outlineRoot && typeof payload.outline_html === 'string') {
            const top = outlineRoot.scrollTop;
            outlineRoot.innerHTML = payload.outline_html;
            outlineRoot.scrollTop = top;
            bindSortable();
            syncAddMenu();
            inViewId = null;
            if (marked) {
                markInView(marked);
            }
        }

        if (titleEl && typeof payload.title === 'string') {
            titleEl.textContent = payload.title;
            const exportButton = shell.querySelector('[data-export-button]');
            if (exportButton instanceof HTMLElement) {
                exportButton.dataset.confirmRecord = payload.title;
            }
        }

        if (canvasRoot && typeof payload.canvas_html === 'string') {
            const top = canvasRoot.scrollTop;
            canvasRoot.innerHTML = payload.canvas_html;
            canvasRoot.querySelectorAll('[data-add-menu]').forEach(bindScrollRegion);
            updatePaperZoom();
            paginateCanvas();
            // Restore after pagination: the unsplit canvas is shorter and would clamp the scroll position.
            canvasRoot.scrollTop = top;
            syncVerticalEdges(canvasRoot, canvasRoot);
            bindScrollSpy();
        } else if (titleEl && typeof payload.title === 'string') {
            paginateCanvas();
        }

        syncExport();
        if (currentBlockId) {
            highlight(currentBlockId);
            syncNavFromOutline();
        }
    }

    function syncExport() {
        const button = shell.querySelector('[data-export-button]');
        if (button instanceof HTMLButtonElement) {
            // An export in progress keeps it locked until releaseExport runs.
            button.disabled = outlineItems().length === 0 || button.getAttribute('aria-busy') === 'true';
        }
    }

    function syncAddMenu() {
        const available = menu?.querySelector('[data-add-available]');
        const alreadyWrap = menu?.querySelector('[data-add-already]');
        const alreadyList = menu?.querySelector('[data-add-already-list]');
        if (!menu || !available || !alreadyWrap || !alreadyList) {
            return;
        }

        const counts = {};
        outlineItems().forEach((item) => {
            const type = item.dataset.blockType || '';
            counts[type] = (counts[type] || 0) + 1;
        });
        const present = new Set(Object.keys(counts));
        const countEl = shell.querySelector('[data-outline-count]');
        if (countEl) {
            countEl.textContent = String(outlineItems().length);
        }
        menu.querySelectorAll('[data-add-block-type]').forEach((button) => {
            if (!(button instanceof HTMLButtonElement)) {
                return;
            }

            const type = button.dataset.addBlockType || '';
            syncAddCount(button, counts[type] || 0);
            const added = button.dataset.allowsMultiple !== '1' && present.has(type);
            button.disabled = added;
            (added ? alreadyList : available).append(button);
        });

        const sortGroup = (parent) => {
            [...parent.querySelectorAll('[data-add-block-type]')]
                .sort((left, right) => Number(left.dataset.addOrder) - Number(right.dataset.addOrder))
                .forEach((button) => parent.append(button));
        };
        sortGroup(available);
        sortGroup(alreadyList);
        alreadyWrap.hidden = alreadyList.querySelector('[data-add-block-type]') === null;
        syncVerticalEdges(menu.parentElement, menu);
    }

    // Deliverable Progress opens a flyout beside whichever Add section menu holds it.
    function openFlyout(anchor, focusFirst) {
        if (!flyout) {
            return;
        }

        flyoutAnchor?.setAttribute('aria-expanded', 'false');
        flyoutAnchor = anchor;
        anchor.setAttribute('aria-expanded', 'true');
        flyout.hidden = false;
        const menuRect = anchor.closest('.report-add-menu').getBoundingClientRect();
        const width = flyout.offsetWidth;
        const left = menuRect.right + width > window.innerWidth ? menuRect.left - width : menuRect.right;
        flyout.style.left = `${Math.max(0, left)}px`;
        flyout.style.top = `${anchor.getBoundingClientRect().top}px`;
        if (focusFirst) {
            flyout.querySelector('button')?.focus();
        }
    }

    function closeFlyout(returnFocus) {
        if (!flyout || flyout.hidden) {
            return;
        }

        flyout.hidden = true;
        flyoutAnchor?.setAttribute('aria-expanded', 'false');
        if (returnFocus) {
            flyoutAnchor?.focus();
        }
        flyoutAnchor = null;
    }

    function syncAddCount(button, count) {
        if (button.dataset.allowsMultiple !== '1') {
            return;
        }

        const label = button.querySelector('.report-add-option-label');
        if (!label) {
            return;
        }

        let countEl = label.querySelector('[data-add-count]');
        if (count < 1) {
            countEl?.remove();
            return;
        }

        if (!countEl) {
            countEl = document.createElement('span');
            countEl.className = 'report-add-option-count';
            countEl.dataset.addCount = '';
            label.append(countEl);
        }

        countEl.textContent = ` · ${count} in report`;
    }

    function highlight(id) {
        outlineRoot?.querySelectorAll('.is-active').forEach((element) => element.classList.remove('is-active'));
        canvasRoot?.querySelectorAll('.is-active').forEach((element) => element.classList.remove('is-active'));
        outlineRoot?.querySelectorAll('[aria-current="true"]').forEach((element) => element.removeAttribute('aria-current'));
        if (!id) {
            return;
        }

        const item = outlineRoot?.querySelector(`[data-outline-item="${CSS.escape(id)}"]`);
        item?.classList.add('is-active');
        canvasRoot?.querySelectorAll(`[data-canvas-block="${CSS.escape(id)}"]`).forEach((element) => {
            element.classList.add('is-active');
        });
        item?.querySelector('[data-outline-jump]')?.setAttribute('aria-current', 'true');
    }

    function scrollToBlock(id) {
        const block = canvasRoot?.querySelector(`[data-canvas-block="${CSS.escape(id)}"]`);
        if (!block) {
            cancelJump();
            return;
        }
        if (window.matchMedia('(min-width: 992px)').matches) {
            if (scrollTarget !== id) {
                return;
            }
            // A jump to the current position fires no scroll or scrollend event.
            clearTimeout(scrollTimer);
            scrollTimer = setTimeout(finishJump, 350);
        }
        const label = [
            block.querySelector('[data-paper-label]'),
            canvasRoot.querySelector(`.report-paper-label--shared[data-label-for="${CSS.escape(id)}"]`),
        ].find((element) => element instanceof HTMLElement && element.offsetParent !== null);
        (label ?? block).scrollIntoView({ behavior: motion, block: 'start' });
    }

    function finishJump() {
        if (!scrollTarget || scrollTimer === null) {
            return;
        }
        clearTimeout(scrollTimer);
        if (glideFrame) {
            scrollTimer = setTimeout(finishJump, 150);
            return;
        }
        scrollTarget = null;
    }

    function cancelJump() {
        if (!scrollTarget) {
            return;
        }
        clearTimeout(scrollTimer);
        scrollTarget = null;
        pickInView();
    }

    function updatePaperZoom() {
        if (!(canvasRoot instanceof HTMLElement)) {
            return;
        }

        const basis = canvasRoot.querySelector('.report-sheet--landscape') ? 1056 : 816;
        const sideLabels = canvasRoot.clientWidth >= labelGutterMinWidth;
        canvasRoot.classList.toggle('has-side-labels', sideLabels);
        const leftGutter = sideLabels ? labelGutter : paperGutter;
        const zoom = String(Math.min(1, Math.max(0, (canvasRoot.clientWidth - leftGutter - paperGutter) / basis)));
        if (canvasRoot.style.getPropertyValue('--report-paper-zoom') !== zoom) {
            canvasRoot.style.setProperty('--report-paper-zoom', zoom);
        }
        placeSharedLabels();
    }

    function placeSharedLabels() {
        if (!(canvasRoot instanceof HTMLElement)) {
            return;
        }

        canvasRoot.querySelectorAll('.report-paper-label--shared').forEach((label) => {
            const region = canvasRoot.querySelector(`.report-shared-region[data-canvas-block="${CSS.escape(label.dataset.labelFor || '')}"]`);
            const section = label.parentElement;
            if (!(label instanceof HTMLElement) || !region || !section) {
                return;
            }

            label.style.top = `${region.getBoundingClientRect().top - section.getBoundingClientRect().top}px`;
        });
    }

    function bindPaperZoom() {
        if (!(canvasRoot instanceof HTMLElement) || !('ResizeObserver' in window)) {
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
                syncVerticalEdges(canvasRoot, canvasRoot);
            });
        });
        observer.observe(canvasRoot);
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
    function glidePaper(onDone) {
        if (glideFrame) {
            cancelAnimationFrame(glideFrame);
            glideFrame = 0;
        }

        const started = performance.now();
        const duration = motion === 'auto' ? 0 : moveDuration() + 40;
        const tick = (now) => {
            updatePaperZoom();
            if (now - started < duration) {
                glideFrame = requestAnimationFrame(tick);
                return;
            }
            glideFrame = 0;
            onDone?.();
        };
        glideFrame = requestAnimationFrame(tick);
    }

    function bindSortable() {
        const list = outlineRoot?.querySelector('[data-outline-list]');
        if (!(list instanceof HTMLElement) || !window.Sortable) {
            return;
        }

        if (list.sortableInstance) {
            list.sortableInstance.destroy();
        }

        list.sortableInstance = window.Sortable.create(list, {
            animation: 150,
            delay: 150,
            delayOnTouchOnly: true,
            filter: 'button[data-move-up],button[data-move-down],button[data-remove-block]',
            preventOnFilter: false,
            onStart(event) {
                dragIds = outlineIds();
                dragPoint = pointerPoint(event.originalEvent);
            },
            onEnd(event) {
                const end = pointerPoint(event.originalEvent);
                const moved = dragPoint && end
                    ? Math.hypot(end.x - dragPoint.x, end.y - dragPoint.y) > 4
                    : false;
                dragPoint = null;
                if (moved || event.oldIndex !== event.newIndex) {
                    ignoreRowClick = true;
                    window.setTimeout(() => {
                        ignoreRowClick = false;
                    }, 50);
                }
                const ids = outlineIds();
                if (ids.join('\n') === dragIds.join('\n')) {
                    return;
                }
                persistOrder(ids);
            },
        });
    }

    function pointerPoint(event) {
        if (!event) {
            return null;
        }

        const touch = event.touches?.[0] || event.changedTouches?.[0];
        const point = touch || event;
        if (typeof point.clientX !== 'number') {
            return null;
        }

        return { x: point.clientX, y: point.clientY };
    }

    function isPageBreak(node) {
        return node instanceof Element && node.matches('.cert-band-break, [data-page-break]');
    }

    function splitSheet(sheet) {
        const scope = sheet.querySelector(':scope > .report-paper-scope');
        if (!(scope instanceof HTMLElement)) {
            return;
        }

        const breaks = [...scope.querySelectorAll('.cert-band-break, [data-page-break]')].filter((element) => {
            return element.parentElement === scope;
        });
        let anchor = sheet;
        breaks.forEach((breakEl) => {
            if (!scope.contains(breakEl)) {
                return;
            }

            const nextSheet = sheet.cloneNode(false);
            const nextScope = document.createElement('div');
            nextScope.className = 'report-paper-scope';
            nextSheet.append(nextScope);
            const nodes = [breakEl];
            let sibling = breakEl.nextSibling;
            while (sibling && !isPageBreak(sibling)) {
                nodes.push(sibling);
                sibling = sibling.nextSibling;
            }
            nodes.forEach((node) => nextScope.append(node));
            anchor.after(nextSheet);
            anchor = nextSheet;
        });

        if (scope.childElementCount === 0 && scope.textContent.trim() === '') {
            sheet.remove();
        }
    }

    // Modules split long content into page chunks on the server, so most sheets are one page, numbered like the PDF.
    function paginateCanvas() {
        if (!(canvasRoot instanceof HTMLElement)) {
            return;
        }

        canvasRoot.querySelectorAll('.report-sheet').forEach((section) => {
            [...section.querySelectorAll(':scope > .report-paper-sheet')].forEach(splitSheet);
        });
        packSharedSections();
        placeSharedLabels();

        const sheets = [...canvasRoot.querySelectorAll('.report-paper-sheet')];
        sheets.forEach((sheet) => sheet.querySelectorAll('[data-page-footer]').forEach((node) => node.remove()));
        const spans = sheets.map(sheetPageSpan);
        const total = spans.reduce((sum, span) => sum + span, 0);
        const title = titleEl?.textContent?.trim() || 'Agreement report';
        let first = 1;
        sheets.forEach((sheet, index) => {
            // The title page counts as page 1 but prints no footer, as in the PDF.
            if (!sheet.closest('[data-block-type="title_page"]')) {
                sheet.append(pageFooter(first, first + spans[index] - 1, total, title));
            }
            first += spans[index];
        });
    }

    function sheetSize(sheet) {
        if (sheet.closest('.report-sheet--landscape')) {
            return { widthMm: 279.4, printableMm: 183.9 };
        }

        return { widthMm: 215.9, printableMm: 247.4 };
    }

    // A section the server does not paginate can run past one page; the PDF flows it onto more pages.
    function sheetPageSpan(sheet) {
        const { widthMm, printableMm } = sheetSize(sheet);
        const heightMm = (sheet.offsetWidth > 0 ? sheet.offsetHeight / sheet.offsetWidth : 0) * widthMm;
        const contentMm = heightMm - SHEET_MARGINS_MM;

        return Math.max(1, Math.ceil(contentMm / printableMm - 0.01));
    }

    function pxToMm(sheet, px) {
        const width = sheet.getBoundingClientRect().width;
        if (width <= 0) {
            return null;
        }

        return (px / width) * sheetSize(sheet).widthMm;
    }

    // Content height, in mm, sitting on the sheet's last page (top margin excluded).
    function usedOnLastPage(sheet) {
        const scope = sheet.querySelector(':scope > .report-paper-scope');
        const last = scope?.lastElementChild;
        if (!(scope instanceof HTMLElement) || !(last instanceof Element)) {
            return null;
        }

        const used = pxToMm(sheet, last.getBoundingClientRect().bottom - scope.getBoundingClientRect().top);
        if (used === null) {
            return null;
        }

        return used - SHEET_TOP_MM - (sheetPageSpan(sheet) - 1) * sheetSize(sheet).printableMm;
    }

    function incomingHeight(sheet) {
        const scope = sheet.querySelector(':scope > .report-paper-scope');
        const first = scope?.firstElementChild;
        const last = scope?.lastElementChild;
        if (!(first instanceof Element) || !(last instanceof Element)) {
            return null;
        }

        return pxToMm(sheet, last.getBoundingClientRect().bottom - first.getBoundingClientRect().top);
    }

    // Share-page sections join the previous sheet when they fit. Each refresh starts from fresh HTML.
    function packSharedSections() {
        if (!(canvasRoot instanceof HTMLElement)) {
            return;
        }

        canvasRoot.querySelectorAll('.report-sheet[data-share-page]').forEach((section) => {
            if (!(section instanceof HTMLElement)) {
                return;
            }

            const incoming = section.querySelector(':scope > .report-paper-sheet');
            if (!(incoming instanceof HTMLElement)) {
                return;
            }

            const sheets = [...canvasRoot.querySelectorAll('.report-paper-sheet')];
            const target = sheets[sheets.indexOf(incoming) - 1];
            if (!(target instanceof HTMLElement)) {
                return;
            }

            const id = section.dataset.canvasBlock || '';
            if (id !== '' && target.querySelector(`.report-shared-region[data-canvas-block="${CSS.escape(id)}"]`)) {
                return;
            }

            const used = usedOnLastPage(target);
            const needed = incomingHeight(incoming);
            const { printableMm } = sheetSize(target);
            if (used === null || needed === null || (used + 10 + needed > printableMm && needed <= printableMm)) {
                return;
            }

            const scope = incoming.querySelector(':scope > .report-paper-scope');
            const targetScope = target.querySelector(':scope > .report-paper-scope');
            if (!(scope instanceof HTMLElement) || !(targetScope instanceof HTMLElement)) {
                return;
            }

            const region = document.createElement('div');
            region.className = 'report-shared-region';
            region.dataset.openBlock = id;
            region.dataset.canvasBlock = id;
            // The label sits outside the paper, which clips overflow; placeSharedLabels() lines it up with the region.
            const label = section.querySelector(':scope > [data-paper-label]');
            const targetSection = target.closest('.report-sheet');
            if (label && targetSection) {
                const sharedLabel = label.cloneNode(true);
                sharedLabel.classList.add('report-paper-label--shared');
                sharedLabel.dataset.labelFor = id;
                targetSection.append(sharedLabel);
            }
            while (scope.firstChild) {
                region.append(scope.firstChild);
            }
            targetScope.append(region);
            incoming.remove();
            if (!section.querySelector(':scope > .report-paper-sheet')) {
                section.remove();
            }
        });
    }

    function pageFooter(first, last, total, title) {
        const footer = document.createElement('div');
        footer.className = 'report-page-footer';
        footer.dataset.pageFooter = '';
        const name = document.createElement('span');
        name.textContent = title;
        const pages = document.createElement('span');
        pages.textContent = first === last ? `Page ${first} of ${total}` : `Pages ${first}–${last} of ${total}`;
        footer.append(name, pages);

        return footer;
    }


    function markInView(id) {
        if (id === inViewId) {
            return;
        }

        const item = id
            ? outlineRoot?.querySelector(`[data-outline-item="${CSS.escape(id)}"]`)
            : null;
        if (id && !(item instanceof HTMLElement)) {
            return;
        }

        inViewId = id;
        outlineRoot?.querySelectorAll('.is-in-view').forEach((element) => element.classList.remove('is-in-view'));
        if (item instanceof HTMLElement) {
            item.classList.add('is-in-view');
            item.scrollIntoView({ block: 'nearest' });
        }
    }

    function pickInView() {
        // shortcut: below 992px the page scrolls, not the canvas, so the spy is off there; add a viewport-based spy if phones need it.
        if (scrollTarget || !(canvasRoot instanceof HTMLElement) || window.matchMedia('(max-width: 991.98px)').matches) {
            return;
        }

        const root = canvasRoot.getBoundingClientRect();
        const regions = [...canvasRoot.querySelectorAll('.report-shared-region[data-open-block]')];
        let bestId = null;
        let bestArea = 0;
        canvasRoot.querySelectorAll('.report-paper-sheet[data-open-block]').forEach((sheet) => {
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

    let scrollFrame = 0;
    function onCanvasScroll() {
        syncVerticalEdges(canvasRoot, canvasRoot);
        if (scrollTarget) {
            if (scrollTimer !== null) {
                clearTimeout(scrollTimer);
                scrollTimer = setTimeout(finishJump, 150);
            }
            return;
        }
        if (scrollFrame) {
            return;
        }
        scrollFrame = requestAnimationFrame(() => {
            scrollFrame = 0;
            pickInView();
        });
    }

    function bindScrollSpy() {
        scrollSpy?.disconnect();
        canvasRoot?.removeEventListener('scroll', onCanvasScroll);
        if (!(canvasRoot instanceof HTMLElement)) {
            return;
        }

        const watched = [...canvasRoot.querySelectorAll('.report-paper-sheet[data-open-block], .report-shared-region[data-open-block]')];
        scrollSpy = new IntersectionObserver(() => {
            pickInView();
        }, {
            root: canvasRoot,
            threshold: [0, 0.25, 0.5, 0.75, 1],
        });
        watched.forEach((element) => scrollSpy.observe(element));
        canvasRoot.addEventListener('scroll', onCanvasScroll, { passive: true });
        pickInView();
    }

    async function persistOrder(ids) {
        // Edits and reorders write separate rows, but both responses redraw the preview, so the edit lands first.
        if (!conflicted && !(await flushPending())) {
            return;
        }

        const body = new URLSearchParams();
        ids.forEach((id) => body.append('block_ids[]', id));
        setStatus('Saving…');
        const payload = await request(shell.dataset.reorderUrl, 'POST', body);
        if (!payload) {
            window.location.reload();
            return;
        }
        applyFragments(payload);
        markSaved('Section order saved');
    }

    function syncPeoplePicker(select) {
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

    function syncChecklist(list, changed) {
        const all = list.querySelector('[data-checklist-all]');
        const options = [...list.querySelectorAll('.report-checklist-options input:not([data-checklist-group])')];
        const members = (group) => options.filter((option) => option.closest('label')?.dataset.optionGroup === group.dataset.checklistGroup);
        if (changed === all) {
            options.forEach((option) => option.checked = all.checked);
        }
        if (changed instanceof HTMLInputElement && changed.matches('[data-checklist-group]')) {
            members(changed).forEach((option) => option.checked = changed.checked);
        }
        list.querySelectorAll('[data-checklist-group]').forEach((group) => {
            const ticked = members(group).filter((option) => option.checked).length;
            group.checked = ticked === members(group).length;
            group.indeterminate = ticked > 0 && !group.checked;
        });
        const count = options.filter((option) => option.checked).length;
        all.checked = count === options.length;
        all.indeterminate = count > 0 && count < options.length;
        list.querySelector('[data-checklist-count]').textContent = `${count} of ${options.length}`;
    }

    function mountEditor(html) {
        if (!(editorForm instanceof HTMLFormElement)) {
            return;
        }

        disposeTooltips(editorForm);
        editorForm.innerHTML = html;
        editorForm.querySelectorAll('script').forEach((script) => script.remove());
        editorDirty = false;
        editorForm.querySelectorAll('[data-people-source]').forEach((select) => {
            if (select instanceof HTMLSelectElement) {
                syncPeoplePicker(select);
            }
        });
        editorForm.querySelectorAll('[data-checklist-all]').forEach((all) => syncChecklist(all.closest('[data-checklist]')));
        editorForm.querySelectorAll('.report-scroll').forEach(bindScrollRegion);
        editorForm.querySelectorAll('[data-default-group]').forEach((group) => syncDefaults(group));
        syncPeriodDisplay();
        editorForm.querySelectorAll('[data-provider-option]').forEach((option) => {
            if (option instanceof HTMLElement) {
                syncProviderFollow(option);
            }
        });
        editorForm.querySelectorAll('[data-inline-string-list]').forEach((list) => initializeInlineStringList(list));
        initTooltips(editorForm);
    }

    function focusFirstField() {
        if (!(editorForm instanceof HTMLFormElement)) {
            return;
        }

        const field = editorForm.querySelector('input:not([type="hidden"]):not(:disabled), select:not(:disabled), textarea:not(:disabled)');
        if (field instanceof HTMLElement) {
            field.focus();
        }
    }

    function setNav(payload) {
        currentBlockId = payload.block_id ?? null;
        nextBlockId = payload.next_block_id ?? null;
        prevBlockId = payload.prev_block_id ?? null;
        if (drawerTitle) {
            drawerTitle.textContent = payload.label || 'Section';
        }
        if (subtitleEl) {
            const position = payload.index && payload.total ? `Section ${payload.index} of ${payload.total}` : '';
            subtitleEl.textContent = [position, payload.subtitle].filter(Boolean).join(' · ');
        }
        if (prevButton instanceof HTMLButtonElement) {
            prevButton.disabled = !prevBlockId;
        }
        if (nextButton instanceof HTMLButtonElement) {
            nextButton.disabled = !nextBlockId;
        }
        if (drawerSelect instanceof HTMLSelectElement && document.activeElement !== drawerSelect) {
            drawerSelect.replaceChildren();
            (payload.nav_items || []).forEach((item) => {
                const option = document.createElement('option');
                option.value = item.id;
                option.textContent = `${item.index}. ${item.label}${item.subtitle ? ` — ${item.subtitle}` : ''}`;
                option.selected = item.id === payload.block_id;
                drawerSelect.append(option);
            });
        } else if (drawerSelect instanceof HTMLSelectElement) {
            drawerSelect.value = payload.block_id || drawerSelect.value;
        }
        if (editorForm instanceof HTMLFormElement && typeof payload.update_url === 'string') {
            editorForm.dataset.updateUrl = payload.update_url;
            if (typeof payload.version === 'number') {
                editorForm.dataset.version = String(payload.version);
            }
        }
    }

    function syncNavFromOutline() {
        if (!currentBlockId || !blockDrawer?.classList.contains('is-open')) {
            return;
        }

        const items = outlineItems();
        const index = items.findIndex((item) => item.dataset.outlineItem === currentBlockId);
        if (index < 0) {
            return;
        }

        const navItems = items.map((item, position) => ({
            id: item.dataset.outlineItem,
            index: position + 1,
            label: item.dataset.blockLabel || 'Section',
            subtitle: item.querySelector('.report-outline-subtitle')?.textContent?.trim() || '',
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
        while (editorDirty && !conflicted) {
            editorDirty = false;
            setStatus('Saving…');
            const ok = await saveEditor();
            if (!ok) {
                editorDirty = true;
                return false;
            }
        }
        if (conflicted) {
            return false;
        }

        setStatus('All changes saved');
        return true;
    }

    function startAutosave() {
        if (conflicted) {
            return Promise.resolve(false);
        }

        if (autosaveFlight) {
            return autosaveFlight;
        }

        if (!editorDirty) {
            return Promise.resolve(true);
        }

        const run = runAutosave();
        autosaveFlight = run.finally(() => {
            autosaveFlight = null;
        });
        void run.then((ok) => {
            if (ok && editorDirty) {
                startAutosave();
            }
        });

        return autosaveFlight;
    }

    function cancelAutosaveTimer() {
        if (autosaveTimer !== null) {
            clearTimeout(autosaveTimer);
            autosaveTimer = null;
        }
    }

    function scheduleAutosave(immediate) {
        editorDirty = true;
        cancelAutosaveTimer();

        if (immediate || conflicted) {
            return startAutosave();
        }

        autosaveTimer = setTimeout(() => {
            autosaveTimer = null;
            startAutosave();
        }, 700);

        return Promise.resolve(true);
    }

    async function flushPending() {
        cancelAutosaveTimer();

        let guard = 0;
        while ((editorDirty || autosaveFlight) && guard < 8) {
            guard += 1;
            const ok = await startAutosave();
            if (!ok) {
                return false;
            }
        }

        return !editorDirty;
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

    function discardPending() {
        editorDirty = false;
        cancelAutosaveTimer();
    }

    function openWasReplaced(sequence) {
        return sequence !== openSequence;
    }

    async function openBlock(id, keyboard = false) {
        if (!id) {
            return;
        }

        const sequence = ++openSequence;
        if (window.matchMedia('(min-width: 992px)').matches) {
            // Keep the dot on the chosen section while autosave and the editor request finish.
            clearTimeout(scrollTimer);
            scrollTimer = null;
            scrollTarget = id;
            markInView(id);
        }

        if (id === currentBlockId && blockDrawer?.classList.contains('is-open')) {
            highlight(id);
            updatePaperZoom();
            scrollToBlock(id);
            if (keyboard) {
                focusFirstField();
            }
            return;
        }

        if (blockDrawer?.classList.contains('is-open') && currentBlockId && currentBlockId !== id) {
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
                    if (drawerSelect instanceof HTMLSelectElement && currentBlockId) {
                        drawerSelect.value = currentBlockId;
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
            if (drawerSelect instanceof HTMLSelectElement && currentBlockId) {
                drawerSelect.value = currentBlockId;
            }
            return;
        }

        setNav(payload);
        if (typeof payload.editor_html === 'string') {
            mountEditor(payload.editor_html);
        }
        if (glideFrame || !blockDrawer?.classList.contains('is-open')) {
            blockDrawer?.classList.add('is-open');
            // Sheets shrink while the drawer opens, so line the section up again once they settle.
            glidePaper(() => {
                if (!openWasReplaced(sequence)) {
                    scrollToBlock(id);
                }
            });
        }
        highlight(id);
        scrollToBlock(id);
        if (keyboard) {
            requestAnimationFrame(() => focusFirstField());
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

        // A section still loading must not reopen the editor after it was closed.
        openSequence += 1;
        cancelJump();
        currentBlockId = null;
        highlight(null);
        blockDrawer?.classList.remove('is-open');
        glidePaper();
    }

    async function saveEditor() {
        if (!(editorForm instanceof HTMLFormElement)) {
            return false;
        }

        const savedId = currentBlockId;
        const updateUrl = editorForm.dataset.updateUrl || '';
        if (!savedId || updateUrl === '') {
            return true;
        }

        const body = new URLSearchParams(new FormData(editorForm));
        body.set('version', editorForm.dataset.version || '');
        const payload = await request(updateUrl, 'PUT', body, { ignoreMissing: true });
        if (payload?.missing) {
            if (currentBlockId === savedId) {
                discardPending();
            }
            return true;
        }

        if (!payload) {
            return currentBlockId !== savedId;
        }

        applyFragments(payload);
        if (currentBlockId !== savedId) {
            return true;
        }

        const notice = editorForm.querySelector('[data-editor-notice]');
        if (notice && typeof payload.editor_notice_html === 'string') {
            notice.innerHTML = payload.editor_notice_html;
        }

        if (Array.isArray(payload.nav_items)) {
            setNav(payload);
        }

        return true;
    }

    async function saveSettings(form) {
        if (settingsModal.hasAttribute('aria-busy')) {
            return;
        }
        const sequence = openSequence;
        const body = new URLSearchParams(new FormData(form));
        const submittedBlockId = currentBlockId;
        if (submittedBlockId) {
            body.set('active_block_id', submittedBlockId);
        }
        setStatus('Saving…');
        const buttons = form.querySelectorAll('[type="submit"], [data-bs-dismiss="modal"]');
        settingsModal.setAttribute('aria-busy', 'true');
        buttons.forEach((button) => button.disabled = true);
        // Edits made mid-save would be dropped when the modal closes, so freeze the fields too.
        form.inert = true;
        let payload;
        try {
            payload = await request(shell.dataset.settingsUrl, 'PATCH', body);
        } finally {
            settingsModal.removeAttribute('aria-busy');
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
        settingsDialog.hide();
        applyFragments(payload);
        // Otherwise the next edit can save the old report dates as section overrides.
        // The returned editor belongs to the section open at submit; never mount it over another one.
        if (payload.editor_html && submittedBlockId === currentBlockId && !openWasReplaced(sequence) && !editorDirty && !autosaveFlight) {
            mountEditor(payload.editor_html);
            if (editorForm instanceof HTMLFormElement && typeof payload.editor_version === 'number') {
                editorForm.dataset.version = String(payload.editor_version);
            }
        }
        markSaved('Report settings saved');
    }

    async function addBlock(type, keyboard) {
        if (!conflicted && blockDrawer?.classList.contains('is-open')) {
            const saved = await flushPending();
            if (!saved) {
                return;
            }
        }

        const body = new URLSearchParams();
        body.set('type', type);
        setStatus('Saving…');
        const payload = await request(shell.dataset.blocksUrl, 'POST', body);
        if (!payload) {
            return;
        }
        applyFragments(payload);
        markSaved('Section added');
        if (!conflicted && typeof payload.block_id === 'string') {
            await openBlock(payload.block_id, keyboard);
        }
    }

    async function applyStarter() {
        setStatus('Saving…');
        const payload = await request(shell.dataset.starterUrl, 'POST');
        if (!payload) {
            return;
        }
        applyFragments(payload);
        markSaved('Standard sections added');
    }

    async function removeBlock(id, label) {
        const confirmed = typeof window.appConfirm === 'function'
            ? await window.appConfirm({
                title: 'Remove section?',
                record: label,
                message: 'This section will be removed from the draft.',
                action: 'Remove section',
            })
            : false;
        if (!confirmed) {
            return;
        }

        if (currentBlockId === id) {
            discardPending();
            openSequence += 1;
            cancelJump();
            const flight = autosaveFlight;
            currentBlockId = null;
            blockDrawer?.classList.remove('is-open');
            glidePaper();
            if (flight) {
                await flight;
            }
            discardPending();
        } else if (!conflicted && (editorDirty || autosaveTimer !== null || autosaveFlight)) {
            const saved = await flushPending();
            if (!saved) {
                return;
            }
        }

        setStatus('Saving…');
        const payload = await request(blockUrl(id), 'DELETE');
        if (!payload) {
            return;
        }
        applyFragments(payload);
        markSaved('Section removed');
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
        const field = editorForm.elements.namedItem(`config[${name}]`);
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
        const display = editorForm.querySelector('[data-period-display]');
        const custom = editorForm.querySelector('[data-period-custom]');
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
            if (button instanceof HTMLElement) {
                button.hidden = false;
                button.focus();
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

    // x-inline-string-list removes its row itself, so save once its own click handler has run.
    editorForm?.addEventListener('click', (event) => {
        if (event.target instanceof Element && event.target.closest('[data-inline-string-remove]')) {
            setTimeout(() => scheduleAutosave(true));
        }
    }, true);

    shell.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const fromKeyboard = event.detail === 0;

        if (target.closest('[data-outline-item]') && ignoreRowClick) {
            ignoreRowClick = false;
            return;
        }

        if (target.closest('[data-editor-done], #report-block-drawer [data-form-drawer-close]')) {
            closeEditor();
            return;
        }

        if (target.closest('[data-block-editor-form]') && handleEditorClick(target)) {
            scheduleAutosave(true);
            return;
        }

        // Keeps Bootstrap from closing the menu: this entry opens its flyout instead of adding a section.
        const flyoutAnchorTarget = target.closest('[data-add-flyout]');
        if (flyoutAnchorTarget) {
            event.stopPropagation();
            openFlyout(flyoutAnchorTarget, fromKeyboard);
            return;
        }

        const add = target.closest('[data-add-block-type]');
        if (add instanceof HTMLButtonElement && !add.disabled) {
            closeFlyout(false);
            addBlock(add.dataset.addBlockType || '', fromKeyboard);
            return;
        }

        if (target.closest('[data-apply-starter]')) {
            applyStarter();
            return;
        }

        if (target.closest('[data-open-settings]')) {
            const tooltip = window.bootstrap?.Tooltip?.getInstance(settingsButton);
            tooltip?.hide();
            flushPending().then((saved) => {
                if (saved) {
                    settingsDialog.show();
                }
            });
            return;
        }

        const jump = target.closest('[data-outline-jump]');
        if (jump instanceof HTMLElement && jump.dataset.outlineJump) {
            openBlock(jump.dataset.outlineJump, fromKeyboard);
            return;
        }

        const outlineItem = target.closest('[data-outline-item]');
        if (outlineItem instanceof HTMLElement && outlineItem.dataset.outlineItem && !target.closest('button, a, input, select, textarea')) {
            openBlock(outlineItem.dataset.outlineItem, fromKeyboard);
            return;
        }

        const moveUp = target.closest('[data-move-up]');
        if (moveUp instanceof HTMLButtonElement && !moveUp.disabled) {
            move(moveUp.dataset.moveUp, -1);
            return;
        }

        const moveDown = target.closest('[data-move-down]');
        if (moveDown instanceof HTMLButtonElement && !moveDown.disabled) {
            move(moveDown.dataset.moveDown, 1);
            return;
        }

        const edit = target.closest('[data-edit-block]');
        if (edit instanceof HTMLElement && edit.dataset.editBlock) {
            openBlock(edit.dataset.editBlock, fromKeyboard);
            return;
        }

        const remove = target.closest('[data-remove-block]');
        if (remove instanceof HTMLElement && remove.dataset.removeBlock) {
            const label = remove.closest('[data-block-label]')?.dataset.blockLabel || 'this section';
            removeBlock(remove.dataset.removeBlock, label);
            return;
        }

        if (target.closest('[data-drawer-prev]') && prevBlockId) {
            openBlock(prevBlockId);
            return;
        }

        if (target.closest('[data-drawer-next]') && nextBlockId) {
            openBlock(nextBlockId);
            return;
        }

        const paper = target.closest('[data-open-block]');
        if (paper instanceof HTMLElement && paper.dataset.openBlock && !target.closest('a, button, input, select, textarea, label')) {
            openBlock(paper.dataset.openBlock);
        }
    });

    shell.addEventListener('change', (event) => {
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
            const note = target.closest('[data-form-field]')?.querySelector('[data-field-help]');
            if (note instanceof HTMLElement) {
                note.hidden = true;
            }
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
        if (target instanceof HTMLSelectElement && target.matches('[data-period-display]')) {
            syncPeriodDisplay();
        }
        if (target instanceof Element && target.closest('[data-block-editor-form]')) {
            if (isTypedField(target) && !editorDirty && autosaveTimer === null) {
                return;
            }
            scheduleAutosave(true);
        }
    });

    shell.addEventListener('input', (event) => {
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

    shell.addEventListener('submit', (event) => {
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
            if (editorDirty || autosaveTimer !== null || autosaveFlight) {
                event.preventDefault();
                flushPending().then((saved) => {
                    if (saved) {
                        form.submit();
                    }
                    releaseExport();
                });
                return;
            }
            releaseExport();
        }
    });

    shell.addEventListener('pointerover', (event) => {
        const option = event.target instanceof Element ? event.target.closest('.report-add-menu .report-add-option') : null;
        if (!option) {
            return;
        }
        if (option.hasAttribute('data-add-flyout')) {
            openFlyout(option, false);
        } else {
            closeFlyout(false);
        }
    });

    // Leaving both the menu and the flyout closes it; the menu's own padding doesn't count as leaving.
    shell.addEventListener('pointerout', (event) => {
        const next = event.relatedTarget instanceof Element ? event.relatedTarget : null;
        if (flyoutAnchor && !next?.closest('[data-add-flyout-menu]') && next?.closest('.report-add-menu') !== flyoutAnchor.closest('.report-add-menu')) {
            closeFlyout(false);
        }
    });

    // Window capture: Bootstrap reads dropdown keys before shell listeners would, and would pull focus back into the menu.
    window.addEventListener('keydown', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest('[data-add-flyout]') && event.key === 'ArrowRight') {
            event.preventDefault();
            openFlyout(target.closest('[data-add-flyout]'), true);
            return;
        }
        if (!flyout || flyout.hidden || !target || !flyout.contains(target)) {
            return;
        }

        const items = [...flyout.querySelectorAll('button')];
        const step = { ArrowDown: 1, ArrowUp: -1 }[event.key];
        if (step) {
            event.preventDefault();
            event.stopPropagation();
            items[(items.indexOf(target) + step + items.length) % items.length].focus();
        } else if (event.key === 'Escape' || event.key === 'ArrowLeft') {
            event.preventDefault();
            event.stopPropagation();
            closeFlyout(true);
        }
    }, true);

    shell.addEventListener('hidden.bs.dropdown', () => closeFlyout(false));
    document.addEventListener('scroll', (event) => {
        if (flyoutAnchor && event.target instanceof Node && event.target.contains(flyoutAnchor)) {
            closeFlyout(false);
        }
    }, true);

    // Show the whole Add section list; only the room left below the menu caps it.
    shell.addEventListener('shown.bs.dropdown', (event) => {
        const scroll = event.target.parentElement?.querySelector('.report-add-menu .report-add-scroll');
        if (scroll instanceof HTMLElement && event.target instanceof HTMLElement) {
            // Measure from the toggle: the menu itself may not be positioned yet when this fires.
            scroll.style.setProperty('--report-add-room', `${Math.max(160, window.innerHeight - event.target.getBoundingClientRect().bottom - 24)}px`);
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || event.defaultPrevented || !blockDrawer?.classList.contains('is-open')) {
            return;
        }

        if (settingsModal.classList.contains('show') || settingsModal.contains(event.target) || document.querySelector('.dropdown-menu.show')) {
            return;
        }

        event.preventDefault();
        closeEditor();
    });

    window.addEventListener('beforeunload', (event) => {
        if (!editorDirty && autosaveTimer === null && autosaveFlight === null) {
            return;
        }

        event.preventDefault();
        event.returnValue = '';
    });

    function move(id, direction) {
        const ids = outlineIds();
        const index = ids.indexOf(id || '');
        const swap = index + direction;
        if (index < 0 || swap < 0 || swap >= ids.length) {
            return;
        }

        const next = [...ids];
        const current = next[index];
        next[index] = next[swap];
        next[swap] = current;
        persistOrder(next);
    }

    // Bootstrap sets aria-hidden before focus leaves; blur first so focus is never inside a hidden dialog.
    settingsModal.addEventListener('hide.bs.modal', (event) => {
        if (settingsModal.hasAttribute('aria-busy')) {
            event.preventDefault();
            return;
        }
        if (settingsModal.contains(document.activeElement)) {
            document.activeElement.blur();
        }
    });
    settingsModal.addEventListener('hidden.bs.modal', () => {
        settingsModal.querySelector('form').reset();
        const note = settingsModal.querySelector('[data-setup-note]');
        if (note) {
            const url = new URL(window.location.href);
            url.searchParams.delete('setup');
            history.replaceState(history.state, '', url);
            note.remove();
            settingsModal.querySelector('[data-checklist]')?.remove();
            settingsModal.querySelector('.modal-title').textContent = 'Report settings';
            settingsModal.querySelector('[type="submit"]').textContent = 'Save settings';
        }
        settingsButton.focus();
        setTimeout(() => window.bootstrap.Tooltip.getInstance(settingsButton)?.hide());
    });
    if (settingsModal.hasAttribute('data-open-on-load')) {
        settingsModal.querySelectorAll('.report-scroll').forEach(bindScrollRegion);
        settingsDialog.show();
    }

    function bindScrollRegion(region) {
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

    [canvasRoot, outlineRoot, ...shell.querySelectorAll('[data-add-menu]'), blockDrawer?.querySelector('.form-drawer-body')].filter(Boolean).forEach(bindScrollRegion);
    canvasRoot?.addEventListener('scrollend', finishJump);
    // A manual scroll during an outline jump hands the spy back to what is actually visible.
    ['wheel', 'touchstart', 'keydown'].forEach((type) => canvasRoot?.addEventListener(type, cancelJump, { passive: true }));
    bindSortable();
    bindPaperZoom();
    paginateCanvas();
    bindScrollSpy();
    syncAddMenu();
    syncExport();

    // A reload (browser refresh, or Reload after "Changed elsewhere") returns to the section that was open or in view.
    const restoreKey = `report-builder:${window.location.pathname}`;
    window.addEventListener('pagehide', () => {
        const open = blockDrawer?.classList.contains('is-open') ? currentBlockId : null;
        sessionStorage.setItem(restoreKey, JSON.stringify({ open, view: inViewId }));
    });
    const restore = JSON.parse(sessionStorage.getItem(restoreKey) ?? 'null');
    sessionStorage.removeItem(restoreKey);
    if (restore && !settingsModal.hasAttribute('data-open-on-load')) {
        if (outlineIds().includes(restore.open)) {
            openBlock(restore.open);
        } else if (outlineIds().includes(restore.view)) {
            scrollTarget = restore.view;
            markInView(restore.view);
            scrollToBlock(restore.view);
        }
    }
}
