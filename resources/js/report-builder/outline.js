import { syncVerticalEdges } from '../table-scroll.js';
import { markInView } from './canvas.js';
import { dropDraft, setSaving } from './drafts.js';
import { refreshPreview, sendChange } from './preview.js';
import { announce, blockUrl, toast } from './request.js';
import { state } from './state.js';

// --app-ease, for the rows the script animates itself.
const moveEase = 'cubic-bezier(0.16, 1, 0.3, 1)';

function reducedMotion() {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

export function outlineItems() {
    return state.outlineRoot ? [...state.outlineRoot.querySelectorAll('[data-outline-item]')] : [];
}

export function outlineIds() {
    return outlineItems().map((item) => item.dataset.outlineItem).filter((id) => typeof id === 'string');
}

export function sectionName(id) {
    const items = outlineItems();
    const index = items.findIndex((item) => item.dataset.outlineItem === id);

    return index < 0
        ? 'A section that is no longer on the report'
        : `${index + 1}. ${items[index].dataset.blockSubtitle || items[index].dataset.blockLabel}`;
}

export function syncExport() {
    const button = state.shell.querySelector('[data-export-button]');
    if (button instanceof HTMLButtonElement) {
        // An export in progress keeps it locked for a moment.
        button.disabled = outlineItems().length === 0 || button.getAttribute('aria-busy') === 'true';
    }
}

export function syncAddMenu() {
    const available = state.menu?.querySelector('[data-add-available]');
    const alreadyWrap = state.menu?.querySelector('[data-add-already]');
    const alreadyList = state.menu?.querySelector('[data-add-already-list]');
    if (!state.menu || !available || !alreadyWrap || !alreadyList) {
        return;
    }

    const counts = {};
    outlineItems().forEach((item) => {
        const type = item.dataset.blockType || '';
        counts[type] = (counts[type] || 0) + 1;
    });
    const present = new Set(Object.keys(counts));
    const countEl = state.shell.querySelector('[data-outline-count]');
    if (countEl) {
        countEl.textContent = String(outlineItems().length);
        countEl.hidden = outlineItems().length === 0;
    }
    state.menu.querySelectorAll('[data-add-block-type]').forEach((button) => {
        if (!(button instanceof HTMLButtonElement)) {
            return;
        }

        const type = button.dataset.addBlockType || '';
        const count = button.hasAttribute('data-add-flyout')
            ? (counts.deliverable || 0) + (counts.custom_deliverable || 0)
            : counts[type] || 0;
        syncAddCount(button, count);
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
    syncVerticalEdges(state.menu.parentElement, state.menu);
}

// Deliverable Progress opens a flyout beside whichever Add section menu holds it.
function openFlyout(anchor, focusFirst) {
    if (!state.flyout) {
        return;
    }

    state.flyoutAnchor?.setAttribute('aria-expanded', 'false');
    state.flyoutAnchor = anchor;
    anchor.setAttribute('aria-expanded', 'true');
    state.flyout.hidden = false;
    const menuRect = anchor.closest('.report-add-menu').getBoundingClientRect();
    const width = state.flyout.offsetWidth;
    const left = menuRect.right + width > window.innerWidth ? menuRect.left - width : menuRect.right;
    state.flyout.style.left = `${Math.max(0, left)}px`;
    const top = Math.min(anchor.getBoundingClientRect().top, window.innerHeight - state.flyout.offsetHeight);
    state.flyout.style.top = `${Math.max(0, top)}px`;
    if (focusFirst) {
        state.flyout.querySelector('button')?.focus();
    }
}

function closeFlyout(returnFocus) {
    if (!state.flyout || state.flyout.hidden) {
        return;
    }

    state.flyout.hidden = true;
    state.flyoutAnchor?.setAttribute('aria-expanded', 'false');
    if (returnFocus) {
        state.flyoutAnchor?.focus();
    }
    state.flyoutAnchor = null;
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

export function highlight(id) {
    state.outlineRoot?.querySelectorAll('.is-active').forEach((element) => element.classList.remove('is-active'));
    state.canvasRoot?.querySelectorAll('.is-active').forEach((element) => element.classList.remove('is-active'));
    state.outlineRoot?.querySelectorAll('[aria-current="true"]').forEach((element) => element.removeAttribute('aria-current'));
    if (!id) {
        return;
    }

    const item = state.outlineRoot?.querySelector(`[data-outline-item="${CSS.escape(id)}"]`);
    item?.classList.add('is-active');
    state.canvasRoot?.querySelectorAll(`[data-canvas-block="${CSS.escape(id)}"]`).forEach((element) => {
        element.classList.add('is-active');
    });
    item?.querySelector('[data-outline-jump]')?.setAttribute('aria-current', 'true');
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

export function initOutline({ editor }) {
    const menu = state.menu.parentElement;
    const menuHome = menu.parentElement;

    function releaseMenu() {
        const dropdown = window.bootstrap.Dropdown.getInstance(menu.previousElementSibling);
        dropdown?.hide();
        dropdown?.dispose();
    }

    // Bootstrap finds the menu next to the toggle during document capture.
    function anchorMenu(event) {
        if (event.type === 'keydown' && !['ArrowDown', 'ArrowUp', 'Escape'].includes(event.key)) {
            return;
        }

        const toggle = event.target instanceof Element ? event.target.closest('[data-add-toggle]') : null;
        if (toggle && menu.previousElementSibling !== toggle) {
            releaseMenu();
            toggle.after(menu);
        }
    }

    window.addEventListener('click', anchorMenu, true);
    window.addEventListener('keydown', anchorMenu, true);

    function listChanged() {
        if (!state.live.waiting.list) {
            return false;
        }
        toast('The section list changed. Refresh it first.', 'info');
        state.shell.querySelector('[data-refresh-list]').focus({ preventScroll: true });
        return true;
    }

    function bindSortable() {
        const list = state.outlineRoot?.querySelector('[data-outline-list]');
        if (!(list instanceof HTMLElement) || !window.Sortable) {
            return;
        }

        list.sortableInstance = window.Sortable.create(list, {
            animation: 150,
            delay: 150,
            delayOnTouchOnly: true,
            filter: '.report-outline-more,.report-outline-insert,.report-add-menu',
            preventOnFilter: false,
            onStart(event) {
                state.dragIds = outlineIds();
                state.dragPoint = pointerPoint(event.originalEvent);
            },
            onEnd(event) {
                const end = pointerPoint(event.originalEvent);
                const moved = state.dragPoint && end
                    ? Math.hypot(end.x - state.dragPoint.x, end.y - state.dragPoint.y) > 4
                    : false;
                state.dragPoint = null;
                if (moved || event.oldIndex !== event.newIndex) {
                    state.ignoreRowClick = true;
                    window.setTimeout(() => {
                        state.ignoreRowClick = false;
                    }, 50);
                }
                if (state.live.waiting.list) {
                    state.dragIds.forEach((id) => list.append(outlineItem(id)));
                    listChanged();
                    return;
                }
                const ids = outlineIds();
                if (ids.join('\n') === state.dragIds.join('\n')) {
                    return;
                }
                persistOrder(ids);
            },
        });
    }

    function updateOutline(payload) {
        const marked = state.inViewId;
        const markedIds = state.inViewIds;
        if (state.outlineRoot && typeof payload.outline_html === 'string') {
            const top = state.outlineRoot.scrollTop;
            // A save can land while the add menu is open from a row: remember its trigger so focus returns to the redrawn one.
            const toggle = menu.previousElementSibling;
            const reopen = toggle?.getAttribute('aria-expanded') === 'true' && state.outlineRoot.contains(toggle)
                ? toggle.closest('[data-outline-item]')?.dataset.outlineItem
                : null;
            // After a keyboard move, focus stays on the moved row.
            const focus = document.activeElement;
            const refocus = state.outlineRoot.contains(focus) ? focus.closest('[data-outline-item]')?.dataset.outlineItem : null;
            releaseMenu();
            menuHome.append(menu);
            state.outlineRoot.querySelectorAll('.report-outline-more [data-bs-toggle="dropdown"]').forEach((rowToggle) => {
                window.bootstrap.Dropdown.getInstance(rowToggle)?.dispose();
            });
            // Sortable keeps a registry of lists; destroy the old one before it leaves the DOM.
            state.outlineRoot.querySelector('[data-outline-list]')?.sortableInstance?.destroy();
            state.outlineRoot.innerHTML = payload.outline_html;
            if (reopen) {
                state.outlineRoot.querySelector(`[data-outline-item="${CSS.escape(reopen)}"] .report-outline-insert`)?.focus({ preventScroll: true });
            }
            if (refocus) {
                const selector = focus.closest('.report-outline-more') ? '.app-row-actions-toggle' : '[data-outline-jump]';
                (outlineItem(refocus)?.querySelector(selector) ?? state.shell.querySelector('[data-outline-pin]')).focus({ preventScroll: true });
            }
            state.outlineRoot.scrollTop = top;
            bindSortable();
            syncAddMenu();
            state.inViewId = null;
            state.inViewIds = [];
            if (marked) {
                markInView(marked, markedIds);
            }
        }
    }

    async function persistOrder(ids, animate = null) {
        // The redraw replaces the rows, so it waits for the swap animation to finish.
        const settled = animate?.();
        const body = new URLSearchParams();
        ids.forEach((id) => body.append('block_ids[]', id));
        setSaving(true);
        const payload = await sendChange(state.shell.dataset.reorderUrl, 'POST', body, { settled });
        setSaving(false);
        if (!payload) {
            await refreshPreview();
            return;
        }
        announce('Section order saved');
    }

    function move(id, direction) {
        if (listChanged()) {
            return;
        }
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
        persistOrder(next, () => swapRows(outlineItems()[index], outlineItems()[swap]));
    }

    // Swaps two rows in place and slides them from their old spots, so the move reads before the server redraw lands.
    function swapRows(item, other) {
        if (!item || !other) {
            return null;
        }

        const tops = new Map([item, other].map((element) => [element, element.getBoundingClientRect().top]));
        const indexes = [item, other].map((element) => element.querySelector('.report-outline-index'));
        [indexes[0].textContent, indexes[1].textContent] = [indexes[1].textContent, indexes[0].textContent];
        // Moving a node blurs whatever it holds; put focus back so the redraw can find the moved row's button.
        const focused = document.activeElement;
        if (tops.get(other) < tops.get(item)) {
            other.before(item);
        } else {
            other.after(item);
        }
        if (focused instanceof HTMLElement && focused !== document.activeElement) {
            focused.focus({ preventScroll: true });
        }
        if (reducedMotion()) {
            return null;
        }

        const animations = [...tops].map(([element, top]) => element.animate(
            { transform: [`translateY(${top - element.getBoundingClientRect().top}px)`, 'none'] },
            { duration: 200, easing: moveEase },
        ));
        return Promise.all(animations.map((animation) => animation.finished)).catch(() => {});
    }

    // Grows a row open or folds it shut, taking its gap with it, so rows below glide instead of jumping.
    function resizeRow(item, entering) {
        if (!item || reducedMotion()) {
            return null;
        }

        const frames = {
            height: ['0px', `${item.getBoundingClientRect().height}px`],
            marginBottom: [`-${getComputedStyle(item.parentElement).rowGap}`, '0px'],
            opacity: [0, 1],
        };
        if (!entering) {
            Object.values(frames).forEach((values) => values.reverse());
        }
        item.style.overflow = 'clip';
        // A leaving row holds its folded frame until the redraw removes it; a failed delete cancels back open.
        const animation = item.animate(frames, { duration: 200, easing: moveEase, fill: entering ? 'none' : 'forwards' });
        animation.finished.then(() => entering && item.style.removeProperty('overflow'), () => item.style.removeProperty('overflow'));
        return animation;
    }

    function outlineItem(id) {
        return state.outlineRoot?.querySelector(`[data-outline-item="${CSS.escape(id)}"]`);
    }

    async function createBlock(url, body, message, keyboard) {
        setSaving(true);
        const payload = await sendChange(url, 'POST', body ?? undefined);
        setSaving(false);
        if (!payload) {
            return;
        }
        announce(message);
        if (typeof payload.block_id === 'string') {
            resizeRow(outlineItem(payload.block_id), true);
            await editor.openBlock(payload.block_id, keyboard);
        }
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

        if (state.currentBlockId === id) {
            editor.closeEditor();
        }

        setSaving(true);
        const leaving = resizeRow(outlineItem(id), false);
        const payload = await sendChange(blockUrl(id), 'DELETE', undefined, { settled: leaving?.finished.catch(() => {}) });
        setSaving(false);
        if (!payload) {
            leaving?.cancel();
            return;
        }
        dropDraft(id);
        announce('Section removed');
    }

    state.shell.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        const fromKeyboard = event.detail === 0;

        if (target.closest('[data-outline-item]') && state.ignoreRowClick) {
            state.ignoreRowClick = false;
            return;
        }

        if (target.closest('[data-add-toggle], [data-add-block-type], [data-duplicate-block], [data-remove-block]') && listChanged()) {
            const toggle = target.closest('[data-add-toggle]');
            if (toggle) {
                window.bootstrap.Dropdown.getInstance(toggle)?.hide();
            }
            return;
        }

        if (editor.handleDrawerClick(target)) {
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
            const body = new URLSearchParams({ type: add.dataset.addBlockType });
            const afterId = (state.flyoutAnchor ?? add).closest('[data-outline-item]')?.dataset.outlineItem;
            if (afterId) {
                body.set('after_block_id', afterId);
            }
            closeFlyout(false);
            createBlock(state.shell.dataset.blocksUrl, body, 'Section added', fromKeyboard);
            return;
        }

        if (target.closest('[data-open-settings]')) {
            editor.openSettings();
            return;
        }

        const jump = target.closest('[data-outline-jump]');
        if (jump instanceof HTMLElement && jump.dataset.outlineJump) {
            editor.openBlock(jump.dataset.outlineJump, fromKeyboard);
            return;
        }

        const outlineItem = target.closest('[data-outline-item]');
        if (outlineItem instanceof HTMLElement && outlineItem.dataset.outlineItem && !target.closest('button, a, input, select, textarea, .dropdown-menu, .report-outline-insert')) {
            editor.openBlock(outlineItem.dataset.outlineItem, fromKeyboard);
            return;
        }

        const duplicate = target.closest('[data-duplicate-block]');
        if (duplicate) {
            createBlock(`${blockUrl(duplicate.dataset.duplicateBlock)}/duplicate`, null, 'Section duplicated', fromKeyboard);
            return;
        }

        const edit = target.closest('[data-edit-block]');
        if (edit instanceof HTMLElement && edit.dataset.editBlock) {
            if (edit.dataset.editField !== undefined) {
                void editor.showField(edit.dataset.editBlock, edit.dataset.editField);
                return;
            }
            editor.openBlock(edit.dataset.editBlock, fromKeyboard);
            return;
        }

        const remove = target.closest('[data-remove-block]');
        if (remove instanceof HTMLElement && remove.dataset.removeBlock) {
            const item = remove.closest('[data-block-label]');
            const label = [item?.dataset.blockLabel, item?.dataset.blockSubtitle].filter(Boolean).join(': ') || 'this section';
            removeBlock(remove.dataset.removeBlock, label);
            return;
        }

        editor.handleNavigationClick(target);
    });

    // Keyboard reorder; pointer users drag.
    state.shell.addEventListener('keydown', (event) => {
        const jump = event.target instanceof Element ? event.target.closest('[data-outline-jump]') : null;
        const direction = { ArrowUp: -1, ArrowDown: 1 }[event.key];
        if (jump && direction && event.altKey) {
            event.preventDefault();
            move(jump.dataset.outlineJump, direction);
        }
    });

    state.shell.addEventListener('pointerover', (event) => {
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
    state.shell.addEventListener('pointerout', (event) => {
        const next = event.relatedTarget instanceof Element ? event.relatedTarget : null;
        if (state.flyoutAnchor && !next?.closest('[data-add-flyout-menu]') && next?.closest('.report-add-menu') !== state.flyoutAnchor.closest('.report-add-menu')) {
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
        if (!state.flyout || state.flyout.hidden || !target || !state.flyout.contains(target)) {
            return;
        }

        const items = [...state.flyout.querySelectorAll('button')];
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

    state.shell.addEventListener('hidden.bs.dropdown', () => closeFlyout(false));
    document.addEventListener('scroll', (event) => {
        if (state.flyoutAnchor && event.target instanceof Node && event.target.contains(state.flyoutAnchor)) {
            closeFlyout(false);
        }
    }, true);

    state.shell.addEventListener('shown.bs.dropdown', (event) => {
        const scroll = event.target.parentElement?.querySelector('.report-add-menu .report-add-scroll');
        if (scroll instanceof HTMLElement && event.target instanceof HTMLElement) {
            const rect = event.target.getBoundingClientRect();
            const room = Math.max(rect.top, window.innerHeight - rect.bottom);
            scroll.style.setProperty('--report-add-room', `${Math.max(160, room - 24)}px`);
        }
    });

    bindSortable();

    return updateOutline;
}
