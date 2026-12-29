import { state } from './state.js';

const key = `report-builder:viewed:${state.live?.user}:${location.pathname}`;
let viewed;
let shownConflicts;

function remember() {
    try {
        localStorage.setItem(key, JSON.stringify({ viewed, updates: [...state.updates] }));
    } catch {
        // Blocked or full storage only loses the marks on reload.
    }
}

export function syncMarks() {
    state.outlineRoot.querySelectorAll('[data-live-mark]').forEach((mark) => {
        const id = mark.closest('[data-outline-item]').dataset.outlineItem;
        const update = state.updates.get(id);
        mark.hidden = !outdated(id) && !update;
        if (!mark.hidden) {
            mark.title = [outdated(id) && (removed(id) ? 'Removed' : 'Outdated'), update && `Updated. ${update.detail}`].filter(Boolean).join('. ');
            mark.querySelector('i').className = outdated(id) ? 'bi bi-arrow-clockwise' : 'bi bi-bell-fill';
            mark.querySelector('span').textContent = mark.title;
        }
    });
    state.canvasRoot.querySelectorAll('[data-outdated-tab]').forEach((tab) => {
        const id = tab.dataset.outdatedTab;
        tab.hidden = !outdated(id);
        if (!tab.hidden) {
            tab.title = removed(id) ? 'Section removed. Refresh the section list.' : 'A newer version was saved. Refresh section.';
            tab.querySelector('span > span').textContent = removed(id) ? 'Removed' : 'Outdated';
            tab.querySelector('button').setAttribute('aria-label', tab.title);
        }
    });
    state.canvasRoot.querySelectorAll('[data-updated-tab]').forEach((tab) => {
        const update = state.updates.get(tab.dataset.updatedTab);
        tab.hidden = !update;
        if (update) {
            tab.title = update.detail;
            tab.querySelector(':scope > span > span').textContent = update.added ? 'Added' : 'Updated';
            tab.querySelector('button').setAttribute('aria-label', `Mark as viewed. ${update.detail}`);
        }
    });
}

export function syncNotices() {
    const id = state.openSection?.id;
    const changed = state.blockDrawer.querySelector('[data-outdated-notice]');
    const updated = state.blockDrawer.querySelector('[data-updated-notice]');
    const merged = state.blockDrawer.querySelector('[data-merge-notice]');
    changed.hidden = !outdated(id);
    updated.hidden = !state.updates.has(id);
    merged.hidden = !state.merged.has(id);
    if (!changed.hidden) {
        const gone = removed(id);
        changed.querySelector('span').textContent = gone ? 'This section was removed' : 'A newer version was saved';
        changed.querySelector('small').textContent = gone ? 'Copy any edits you need before refreshing.' : 'Refresh before saving. Your edits are kept.';
        changed.querySelector('button').dataset.refreshSection = id;
        changed.querySelector('button').textContent = gone ? 'Refresh list' : 'Refresh section';
    }
    if (!updated.hidden) {
        updated.querySelector('button').dataset.markViewed = id;
        updated.title = state.updates.get(id).detail;
    }
    const conflicts = state.merged.get(id);
    // This runs on every edit. Leave an unchanged list alone, so it keeps its scroll position and selected text.
    if (conflicts && conflicts !== shownConflicts) {
        const labels = [...new Set(conflicts.map((conflict) => conflict.label))];
        merged.querySelector('small').textContent = labels.length ? `You both changed ${new Intl.ListFormat('en').format(labels)}. Yours is shown.` : '';
        const theirs = merged.querySelector('[data-merge-theirs]');
        theirs.hidden = labels.length === 0;
        theirs.querySelector('dl').replaceChildren(...conflicts.flatMap((conflict) => conflict.theirs).flatMap(([name, values]) => [
            textElement('dt', name), ...values.map((value) => textElement('dd', value)),
        ]));
        theirs.querySelector('.report-scroll').scrollTop = 0;
    }
    shownConflicts = conflicts;
}

function textElement(tag, text) {
    const element = document.createElement(tag);
    element.textContent = text;

    return element;
}

export function markViewed(ids) {
    for (const id of ids) {
        viewed[id] = state.live.fingerprints[id];
        state.updates.delete(id);
    }
    remember();
}

export function activityTitle(changes = []) {
    if (changes.length > 1) {
        return `${changes.length} activities were updated`;
    }

    return changes[0] || 'Activity data changed';
}

// A local save or an explicit section refresh acknowledges that edit only. An earlier unread change stays unread.
export function comparePrints(payload, { own, refreshed, exporting } = {}) {
    const prints = payload.fingerprints;
    const first = !viewed;
    if (first) {
        try {
            const saved = JSON.parse(localStorage.getItem(key));
            state.updates = new Map(saved.updates);
            viewed = saved.viewed;
        } catch {
            // First visit, or storage is unavailable.
        }
        if (!viewed || typeof viewed !== 'object') {
            viewed = { ...prints };
        }
    }

    const activity = [];
    const previous = first ? viewed : state.live.fingerprints;
    let changed = first;
    for (const id of [...Object.keys(viewed), ...state.updates.keys()]) {
        if (!(id in prints)) {
            changed = true;
            delete viewed[id];
            state.updates.delete(id);
        }
    }
    for (const [id, print] of Object.entries(prints)) {
        const added = !(id in previous);
        const edit = exporting && state.live.waiting.sections.includes(id);
        if (previous[id] === print && !edit) {
            continue;
        }
        changed = true;
        if (own === 'settings' || own === id || refreshed === id) {
            if (!state.updates.has(id)) {
                viewed[id] = print;
            }
            continue;
        }
        const settings = refreshed === 'settings' || (exporting && state.live.waiting.settings);
        const detail = added ? 'Section added' : edit ? 'A newer version was saved' : settings ? 'Report settings changed'
            : first ? 'Updated since you last viewed it' : activityTitle(payload.changes);
        if (!first && !added && !edit && !settings) {
            activity.push(id);
        }
        state.updates.set(id, {
            added: added || state.updates.get(id)?.added,
            detail: first && state.updates.has(id) ? state.updates.get(id).detail : detail,
        });
    }
    if (changed) {
        remember();
    }

    return activity;
}

export function removed(id) {
    return state.live.waiting.list?.removed.some((section) => section.id === id);
}

// A restored tab can have a draft older than the setup delivered on reload.
export function outdatedIds() {
    return [...new Set([...state.live.waiting.sections, ...state.olderDrafts])];
}

export function outdated(id) {
    return state.live.waiting.sections.includes(id) || state.olderDrafts.has(id) || removed(id);
}

export function waitingForReport() {
    const { list, settings } = state.live.waiting;

    return Boolean(list || settings);
}

export function listSummary(list) {
    return [
        list.added.length && `${list.added.length} added`,
        list.removed.length && `${list.removed.length} removed`,
        list.reordered && 'reordered',
    ].filter(Boolean).join(', ');
}
