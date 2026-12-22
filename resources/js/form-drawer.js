// Behavior for every .form-drawer. A page script opens or closes a drawer by toggling `.is-open`; this file does the rest:
// aria-hidden, the page scroll lock, moving focus in, making the page inert, returning focus, the close buttons, and Escape.
// A drawer marked data-drawer-managed closes itself (so it can save first). form-drawer--dock is a non-modal column on desktop.
let lastFocus = null;

document.addEventListener('focusin', (event) => {
    if (!event.target.closest('.form-drawer.is-open')) {
        lastFocus = event.target;
    }
});

function setBackgroundInert(drawer, inert) {
    for (let node = drawer; node && node !== document.body; node = node.parentElement) {
        for (const sibling of node.parentElement.children) {
            if (sibling === node || sibling.matches('.modal, [data-confirm-dialog], [data-app-toasts]')) {
                continue;
            }

            if (inert && !sibling.hasAttribute('inert')) {
                sibling.setAttribute('inert', '');
                sibling.dataset.drawerInert = '1';
            } else if (!inert && sibling.dataset.drawerInert) {
                sibling.removeAttribute('inert');
                delete sibling.dataset.drawerInert;
            }
        }
    }
}

function isDocked(drawer) {
    return drawer.classList.contains('form-drawer--dock') && window.matchMedia('(min-width: 992px)').matches;
}

function syncMode(drawer) {
    const panel = drawer.querySelector('.form-drawer-panel');
    if (!panel) {
        return;
    }

    if (isDocked(drawer)) {
        panel.setAttribute('role', 'region');
        panel.removeAttribute('aria-modal');
        return;
    }

    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-modal', 'true');
}

function anyModalOpen() {
    return [...document.querySelectorAll('.form-drawer.is-open')].some((drawer) => !isDocked(drawer));
}

function applyDrawer(drawer) {
    const open = drawer.classList.contains('is-open');
    // Move focus out before hiding: focus must never sit inside an aria-hidden drawer.
    if (!open && drawer.contains(document.activeElement)) {
        if (lastFocus?.isConnected) {
            lastFocus.focus();
        } else {
            document.activeElement.blur();
        }
    }
    drawer.setAttribute('aria-hidden', open ? 'false' : 'true');
    syncMode(drawer);
    document.body.classList.toggle('form-drawer-open', anyModalOpen());
    setBackgroundInert(drawer, open && !isDocked(drawer));

    const docked = isDocked(drawer);
    if (open && !(drawer.hasAttribute('data-drawer-managed') && docked)) {
        drawer.querySelector('.form-drawer-panel')?.focus();
    } else if (!open && lastFocus?.isConnected) {
        lastFocus.focus();
    }
}

const observer = new MutationObserver((records) => {
    records.forEach(({ target: drawer }) => {
        const open = drawer.classList.contains('is-open');

        if (open === (drawer.dataset.drawerWasOpen === '1')) {
            return;
        }

        drawer.dataset.drawerWasOpen = open ? '1' : '';
        applyDrawer(drawer);
    });
});

document.querySelectorAll('.form-drawer').forEach((drawer) => {
    syncMode(drawer);
    observer.observe(drawer, { attributes: true, attributeFilter: ['class'] });
});

window.matchMedia('(min-width: 992px)').addEventListener('change', () => {
    document.querySelectorAll('.form-drawer--dock.is-open').forEach((drawer) => applyDrawer(drawer));
});

document.addEventListener('click', (event) => {
    const drawer = event.target.closest('[data-form-drawer-close]')?.closest('.form-drawer');
    if (!drawer || drawer.hasAttribute('data-drawer-managed')) {
        return;
    }

    drawer.classList.remove('is-open');
});

// Escape closes the topmost open drawer. A managed drawer and an open token picker handle Escape themselves.
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || event.defaultPrevented) {
        return;
    }

    const open = [...document.querySelectorAll('.form-drawer.is-open')].filter(
        (drawer) => !drawer.hasAttribute('data-drawer-managed'),
    );
    open.pop()?.classList.remove('is-open');
});
