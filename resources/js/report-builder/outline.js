import { syncVerticalEdges } from '../table-scroll.js';
import { cancelJump, glidePaper, markInView } from './canvas.js';
import { blockUrl, markSaved, request, setStatus } from './request.js';
import { discardPending, state } from './state.js';

export function outlineItems() {
    return state.outlineRoot ? [...state.outlineRoot.querySelectorAll('[data-outline-item]')] : [];
}

export function outlineIds() {
    return outlineItems().map((item) => item.dataset.outlineItem).filter((id) => typeof id === 'string');
}

export function syncExport() {
    const button = state.shell.querySelector('[data-export-button]');
    if (button instanceof HTMLButtonElement) {
        // An export in progress keeps it locked until releaseExport runs.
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
    state.flyout.style.top = `${anchor.getBoundingClientRect().top}px`;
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

export function initOutline({ applyFragments, editor }) {
    function bindSortable() {
        const list = state.outlineRoot?.querySelector('[data-outline-list]');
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
        if (state.outlineRoot && typeof payload.outline_html === 'string') {
            const top = state.outlineRoot.scrollTop;
            state.outlineRoot.innerHTML = payload.outline_html;
            state.outlineRoot.scrollTop = top;
            bindSortable();
            syncAddMenu();
            state.inViewId = null;
            if (marked) {
                markInView(marked);
            }
        }
    }

    async function persistOrder(ids) {
        // Edits and reorders write separate rows, but both responses redraw the preview, so the edit lands first.
        if (!state.conflicted && !(await editor.flushPending())) {
            return;
        }

        const body = new URLSearchParams();
        ids.forEach((id) => body.append('block_ids[]', id));
        setStatus('Saving…');
        const payload = await request(state.shell.dataset.reorderUrl, 'POST', body);
        if (!payload) {
            window.location.reload();
            return;
        }
        applyFragments(payload);
        markSaved('Section order saved');
    }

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

    async function addBlock(type, keyboard) {
        if (!state.conflicted && state.blockDrawer?.classList.contains('is-open')) {
            const saved = await editor.flushPending();
            if (!saved) {
                return;
            }
        }

        const body = new URLSearchParams();
        body.set('type', type);
        setStatus('Saving…');
        const payload = await request(state.shell.dataset.blocksUrl, 'POST', body);
        if (!payload) {
            return;
        }
        applyFragments(payload);
        markSaved('Section added');
        if (!state.conflicted && typeof payload.block_id === 'string') {
            await editor.openBlock(payload.block_id, keyboard);
        }
    }

    async function applyStarter() {
        setStatus('Saving…');
        const payload = await request(state.shell.dataset.starterUrl, 'POST');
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

        if (state.currentBlockId === id) {
            discardPending();
            state.openSequence += 1;
            cancelJump();
            const flight = state.autosaveFlight;
            state.currentBlockId = null;
            state.blockDrawer?.classList.remove('is-open');
            glidePaper();
            if (flight) {
                await flight;
            }
            discardPending();
        } else if (!state.conflicted && (state.editorDirty || state.autosaveTimer !== null || state.autosaveFlight)) {
            const saved = await editor.flushPending();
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
            closeFlyout(false);
            addBlock(add.dataset.addBlockType || '', fromKeyboard);
            return;
        }

        if (target.closest('[data-apply-starter]')) {
            applyStarter();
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
        if (outlineItem instanceof HTMLElement && outlineItem.dataset.outlineItem && !target.closest('button, a, input, select, textarea')) {
            editor.openBlock(outlineItem.dataset.outlineItem, fromKeyboard);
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
            editor.openBlock(edit.dataset.editBlock, fromKeyboard);
            return;
        }

        const remove = target.closest('[data-remove-block]');
        if (remove instanceof HTMLElement && remove.dataset.removeBlock) {
            const label = remove.closest('[data-block-label]')?.dataset.blockLabel || 'this section';
            removeBlock(remove.dataset.removeBlock, label);
            return;
        }

        editor.handleNavigationClick(target);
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

    // Show the whole Add section list; only the room left below the menu caps it.
    state.shell.addEventListener('shown.bs.dropdown', (event) => {
        const scroll = event.target.parentElement?.querySelector('.report-add-menu .report-add-scroll');
        if (scroll instanceof HTMLElement && event.target instanceof HTMLElement) {
            // Measure from the toggle: the menu itself may not be positioned yet when this fires.
            scroll.style.setProperty('--report-add-room', `${Math.max(160, window.innerHeight - event.target.getBoundingClientRect().bottom - 24)}px`);
        }
    });

    bindSortable();

    return updateOutline;
}
