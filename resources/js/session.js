// Keeps the session alive while someone works, warns five minutes before it ends, and goes to the login page once it
// has. Only the tab being looked at does this: a hidden tab catches up when it is shown, so it can carry on if the
// person signed in again meanwhile. Tabs share the time the session was last used, because they share the session.
const page = document.querySelector('meta[name="app-session"]')?.dataset;
const usedKey = 'app-session-used';
const endedKey = 'app-session-ended';
const minute = 60000;
const warnBefore = 5 * minute;
const renewEvery = 5 * minute;
// A few seconds late, so the server's own clock has run out too.
const lifetime = Number(page?.minutes) * minute + 5000;
const dialog = document.querySelector('[data-confirm-dialog]');

let ownUse = Date.now();
let shared = true;
let lastTry = 0;
let renewing = null;
let warning = false;
let ended = false;

// 0 when another tab showed the login page, or is signed in as someone else.
function lastUsed() {
    if (!shared) {
        return ownUse;
    }
    try {
        const [user, time] = (localStorage.getItem(usedKey) ?? '').split(':');
        return user === page.user ? Number(time) : 0;
    } catch {
        return ownUse;
    }
}

function remember() {
    ownUse = Date.now();
    try {
        localStorage.setItem(usedKey, `${page.user}:${ownUse}`);
        shared = true;
    } catch {
        // Storage is off or full, so this tab only knows its own requests. Reading the old time would renew forever.
        shared = false;
    }
}

// Every answered request extends the session on the server. It may be someone else's by now, so then ask first.
export function sessionUsed() {
    if (lastUsed()) {
        remember();
    } else {
        void renew();
    }
}

function leave(go) {
    if (ended) {
        return;
    }
    ended = true;
    document.dispatchEvent(new Event('app:session-ended'));
    go();
}

export function signedOut() {
    try {
        sessionStorage.setItem(endedKey, '1');
    } catch {
        // The login page then opens without its note.
    }
    // Reloading asks the server for this page again: it remembers it and sends the person to the login page.
    leave(() => window.location.reload());
}

async function askServer() {
    let response;
    try {
        response = await fetch(page.url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
    } catch {
        return;
    }
    if (response.status === 401 || response.redirected) {
        signedOut();
        return;
    }
    if (!response.ok) {
        return;
    }
    const { user, token } = await response.json();
    // Someone else signed in from another tab. This page isn't theirs, so they start on Home.
    if (String(user) !== page.user) {
        leave(() => window.location.assign('/'));
        return;
    }
    // Signing in again changes the token this page's forms send.
    document.querySelector('meta[name="csrf-token"]').content = token;
    document.querySelectorAll('input[name="_token"]').forEach((input) => {
        input.value = token;
    });
    remember();
}

// Asks the server who is signed in, which also extends the session.
export function renew() {
    lastTry = Date.now();
    renewing ??= askServer().finally(() => {
        renewing = null;
    });

    return renewing;
}

async function warn(endsAt) {
    warning = true;
    // Another question is open: its safe answer makes room for this one.
    if (dialog.open) {
        await new Promise((resolve) => {
            dialog.addEventListener('close', resolve, { once: true });
            dialog.close('cancel');
        });
    }
    const unsaved = new CustomEvent('app:session-warning', { detail: { message: '' } });
    document.dispatchEvent(unsaved);
    const time = new Date(endsAt).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    const signOut = await window.appConfirm({
        title: 'Are you still there?',
        message: `You'll be signed out at ${time} because you haven't been active. ${unsaved.detail.message}`.trim(),
        action: 'Sign out',
        cancelLabel: 'Stay signed in',
        preferCancel: true,
        icon: 'bi-clock-history',
        tone: 'warning',
    });
    warning = false;
    if (ended) {
        return;
    }
    if (signOut) {
        document.dispatchEvent(new Event('app:session-ended'));
        document.querySelector('[data-logout-form]').requestSubmit();
        return;
    }
    await renew();
}

// When someone else may be signed in by now, nothing on this page can be used until the server has answered.
async function confirmUser() {
    document.body.inert = lastUsed() === 0;
    await renew();
    document.body.inert = ended;
}

function check() {
    if (document.hidden || ended) {
        return;
    }
    const left = lastUsed() + lifetime - Date.now();
    if (left <= 0) {
        void confirmUser();
    } else if (left > warnBefore) {
        // Renewed from another tab.
        if (warning && dialog.open) {
            dialog.close('cancel');
        }
    } else if (!warning && !('remembered' in page)) {
        void warn(lastUsed() + lifetime);
    }
}

function active() {
    const now = Date.now();
    if (!warning && !ended && now - lastUsed() > renewEvery && now - lastTry > minute / 2) {
        void renew();
    }
}

if (page) {
    // The Back button can show a page from before signing out.
    if (performance.getEntriesByType('navigation')[0]?.type === 'back_forward') {
        void renew();
    } else {
        remember();
    }
    try {
        sessionStorage.removeItem(endedKey);
        // Copies of earlier pages that htmx saved before the layout turned that off.
        localStorage.removeItem('htmx-history-cache');
    } catch {
        // Nothing was stored.
    }
    // Before htmx follows HX-Refresh, so unsaved changes don't hold the page back.
    document.addEventListener('htmx:beforeOnLoad', (event) => {
        if (event.detail.xhr.status === 401) {
            event.preventDefault();
            signedOut();
        }
    });
    document.addEventListener('htmx:afterRequest', (event) => {
        if (event.detail.successful) {
            sessionUsed();
        }
    });
    for (const event of ['pointerdown', 'keydown', 'wheel']) {
        document.addEventListener(event, active, { capture: true, passive: true });
    }
    document.addEventListener('visibilitychange', check);
    window.addEventListener('storage', (event) => {
        if (event.key === usedKey) {
            check();
        }
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            ended = false;
            void confirmUser();
        }
    });
    setInterval(check, minute / 4);
} else {
    // A page for guests means the session is over, so say so and let the other tabs know.
    const note = document.querySelector('[data-signed-out]');
    try {
        if (note && (localStorage.getItem(usedKey) || sessionStorage.getItem(endedKey))) {
            note.hidden = false;
        }
        localStorage.removeItem(usedKey);
        sessionStorage.removeItem(endedKey);
    } catch {
        // Without storage there is nothing to tell.
    }
    // Signed in from another tab: this tab goes back to its own page too, or to Home for someone else.
    const form = document.querySelector('[data-return]');
    window.addEventListener('storage', (event) => {
        if (form && event.key === usedKey && event.newValue) {
            const { lastUser } = form.dataset;
            const samePerson = !lastUser || event.newValue.startsWith(`${lastUser}:`);
            window.location.assign(samePerson ? form.dataset.return : '/');
        }
    });
}
