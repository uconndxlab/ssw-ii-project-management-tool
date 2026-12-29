import { draftRevision, draftsJson } from './drafts.js';
import { request } from './request.js';
import { state } from './state.js';

let applyFragments = () => {};
// Only the newest request may redraw the page.
let turn = 0;
// The draft revision the pages on screen were drawn from.
let shown = 0;
let lastChange = Promise.resolve();
let waiting = 0;

export function initPreview(apply) {
    applyFragments = apply;
}

export function previewIsCurrent() {
    return shown === draftRevision();
}

// Shows the unsaved edits without saving them. Returns whether the server answered.
export async function refreshPreview(failure = 'The preview could not be updated.') {
    const mine = ++turn;
    const sent = draftRevision();
    const body = new URLSearchParams({ drafts: draftsJson() });
    const payload = await request(state.shell.dataset.previewUrl, 'POST', body, { failure });
    if (payload && mine === turn) {
        shown = sent;
        applyFragments(payload);
    }

    return payload !== null;
}

// Sends a change that redraws the report. The unsaved edits go along, so the new pages still show them.
// Changes go one at a time, so two quick moves reach the server in the order they were made.
export function sendChange(...change) {
    waiting += 1;
    const sent = lastChange.then(() => send(...change));
    lastChange = sent.catch(() => {});

    return sent;
}

async function send(url, method, body = new URLSearchParams(), { settled = null, ...options } = {}) {
    const sent = draftRevision();
    body.set('drafts', draftsJson());
    turn += 1;
    const [payload] = await Promise.all([request(url, method, body, options), settled]);
    turn += 1;
    waiting -= 1;
    if (typeof payload?.canvas_html === 'string') {
        // With another change waiting, these pages are already out of date.
        shown = waiting > 0 ? -1 : sent;
        if (waiting === 0) {
            applyFragments(payload);
        }
    }
    // Something was typed meanwhile, or this request overtook a preview.
    if (waiting === 0 && !previewIsCurrent()) {
        void refreshPreview();
    }

    return payload;
}
