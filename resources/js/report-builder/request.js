import { cancelAutosaveTimer, discardPending, state } from './state.js';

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

export function setStatus(text) {
    state.shell.querySelectorAll('[data-builder-status]').forEach((element) => {
        element.textContent = state.conflicted ? 'Not saved' : text;
        element.classList.toggle('is-unsaved', element.textContent === 'Not saved');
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

export function blockUrl(id) {
    return (state.shell.dataset.blockUrlTemplate || '').replace('__BLOCK__', encodeURIComponent(id));
}

export function editorUrl(id) {
    return (state.shell.dataset.editorUrlTemplate || '').replace('__BLOCK__', encodeURIComponent(id));
}

export async function showConflict(message, title = 'Changed elsewhere') {
    if (state.conflictDialogOpen) {
        return;
    }

    announce(message);
    if (typeof window.appConfirm !== 'function') {
        toast(message, 'danger');
        return;
    }

    state.conflictDialogOpen = true;
    // appConfirm refuses while another confirm (e.g. Remove section) is open, so wait for it to close.
    const openDialog = document.querySelector('[data-confirm-dialog]');
    if (openDialog instanceof HTMLDialogElement && openDialog.open) {
        await new Promise((resolve) => openDialog.addEventListener('close', resolve, { once: true }));
    }
    const reload = await window.appConfirm({
        title,
        message: message + ' Reload to see the latest. Your unsaved changes here will be lost.',
        action: 'Reload',
        tone: 'warning',
    });
    state.conflictDialogOpen = false;
    if (reload) {
        discardPending();
        window.location.reload();
    }
}

export async function request(url, method, body, options = {}) {
    const loading = method === 'GET';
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
            state.conflicted = true;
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

export function markSaved(message) {
    setStatus('All changes saved');
    announce(message);
}
