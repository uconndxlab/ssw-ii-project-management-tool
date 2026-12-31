import { state } from './state.js';

export function announce(message) {
    const live = document.getElementById('app-live');
    if (!live) {
        return;
    }

    live.textContent = '';
    live.textContent = message;
}

export function toast(message, tone) {
    if (typeof window.appToast === 'function') {
        return window.appToast(message, { tone });
    }
}

let signedOutToast;

// Once signed out, every save, preview and check fails for this one reason, so it is said once and stays up.
export function toastSignedOut() {
    if (!signedOutToast?.isConnected) {
        signedOutToast = toast('You were signed out. Sign in again to continue.', 'warning');
    }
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

export function blockUrl(id) {
    return (state.shell.dataset.blockUrlTemplate || '').replace('__BLOCK__', encodeURIComponent(id));
}

export function editorUrl(id) {
    return (state.shell.dataset.editorUrlTemplate || '').replace('__BLOCK__', encodeURIComponent(id));
}

// Failures are announced here and return null. With `reportStale`, a section someone else changed or removed
// comes back as { stale: 'changed' | 'removed' } for the caller to handle. With `reportInvalid`, input the server
// refused comes back as { invalid: message, errors: messages by field }.
export async function request(url, method, body, { silent = false, reportStale = false, reportInvalid = false, failure = 'The report could not be saved.' } = {}) {
    if (!body.has('setup')) {
        body.set('setup', state.live.setup);
    }
    body.set('log', state.live.log);
    const fail = (message) => {
        if (silent) {
            return null;
        }
        toast(message, 'danger');
        return null;
    };
    let response;
    try {
        response = await fetch(url, {
            method,
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': state.token,
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: body ?? undefined,
        });
    } catch {
        return fail(`${failure} Check your connection and try again.`);
    }

    // Every endpoint answers with JSON, so a redirect can only be the login page. An expired session answers 419.
    if (response.redirected || response.status === 419) {
        if (silent) {
            return { failed: 401 };
        }
        toastSignedOut();
        return null;
    }
    // An unreadable body (e.g. a dropped connection) is a failure.
    const payload = await response.json().catch(() => null);
    if (response.ok && payload !== null) {
        return payload;
    }
    if (silent) {
        return { failed: response.status };
    }
    if (response.status === 409 && payload?.list) {
        toast(payload.message, 'info');
        return { stale: 'list' };
    }
    if (reportStale && (response.status === 404 || response.status === 409)) {
        return { stale: response.status === 404 ? 'removed' : 'changed' };
    }
    if (reportInvalid && response.status === 422) {
        return { invalid: firstError(payload) || 'Try again.', errors: payload?.errors };
    }

    return fail(firstError(payload) || `${failure} Try again.`);
}
