import { draftRevision, draftsJson } from './drafts.js';
import { request, toast } from './request.js';
import { state } from './state.js';

let applyFragments = () => {};
// Only the newest request may redraw the page.
let turn = 0;
// The draft revision the pages on screen were drawn from.
let shown = 0;
let lastChange = Promise.resolve();
let waiting = 0;
let previewing = false;

export function initPreview(apply) {
    applyFragments = apply;
}

export function previewIsCurrent() {
    return waiting === 0 && shown === draftRevision();
}

// A poll never overtakes a change, a keystroke or another preview.
export async function checkPreview(canApply) {
    if (waiting || previewing) {
        return;
    }
    const mine = ++turn;
    const sent = draftRevision();
    const body = new URLSearchParams({ drafts: draftsJson(), known: state.live.stamp });
    const payload = await request(state.shell.dataset.previewUrl, 'POST', body, { silent: true });
    if (!payload || mine !== turn || sent !== draftRevision() || !canApply()) {
        return;
    }
    if (payload.unchanged) {
        shown = sent;
        state.live.log = payload.log;
    } else if (payload.canvas_html !== undefined) {
        shown = sent;
        applyFragments(payload);
    }

    return payload.failed;
}

// Shows the unsaved edits without saving them. Typing can supersede a slow preview.
export async function refreshPreview(failure = 'The preview could not be updated.') {
    if (waiting) {
        return lastChange;
    }
    const mine = ++turn;
    const sent = draftRevision();
    const body = new URLSearchParams({ drafts: draftsJson() });
    previewing = true;
    const payload = await request(state.shell.dataset.previewUrl, 'POST', body, { failure });
    previewing = false;
    if (payload && mine === turn && sent === draftRevision()) {
        shown = sent;
        applyFragments(payload);
    }

    return payload;
}

export async function loadEditor(url, failure) {
    await lastChange;

    return request(url, 'POST', new URLSearchParams(), { failure });
}

// A refresh, like a write, changes the setup the next request must send.
export function sendChange(...change) {
    waiting += 1;
    turn += 1;
    const sent = lastChange.then(() => send(...change));
    lastChange = sent.catch(() => {});

    return sent;
}

export function loadPreview(body = new URLSearchParams(), options = {}) {
    return sendChange(state.shell.dataset.previewUrl, 'POST', body, { failure: 'The report could not be checked.', ...options });
}

async function send(url, method, body = new URLSearchParams(), { settled, merge, ...options } = {}) {
    let sent = draftRevision();
    body.set('drafts', draftsJson(merge?.id));
    let payload;
    try {
        [payload] = await Promise.all([request(url, method, body, options), settled]);
        if (merge && payload?.editor) {
            payload = await merge.redraw(payload);
            sent = draftRevision();
        }
    } finally {
        waiting -= 1;
        turn += 1;
    }
    if (typeof payload?.canvas_html === 'string') {
        // Another removal may have landed while the confirmation was open. Keep the old setup until it too is confirmed.
        if (body.getAll('refresh[]').includes('list') && Object.keys(state.live.fingerprints).some((id) =>
            !(id in payload.fingerprints) && !options.confirmed?.includes(id))) {
            toast('The section list changed again. Review the removals before refreshing.', 'info');
            void loadPreview();
            return null;
        }
        shown = sent;
        const own = method === 'PATCH' ? 'settings' : payload.block_id;
        applyFragments(payload, { own, ...options });
    }
    if (payload?.stale === 'list') {
        void loadPreview();
        return null;
    }
    // A keystroke or undo may have landed while this request was on its way.
    if (waiting === 0 && !previewIsCurrent()) {
        void refreshPreview();
    }

    return payload;
}
