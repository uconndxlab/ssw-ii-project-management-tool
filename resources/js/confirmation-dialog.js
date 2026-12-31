import { signedOut } from './session.js';

const dialog = document.querySelector('[data-confirm-dialog]');
const acceptButton = dialog.querySelector('[data-confirm-accept]');
const approvedButtons = new WeakSet();
const typeField = dialog.querySelector('[data-confirm-type]');
const typeInput = typeField.querySelector('input');
let openCount = 0;

// tone: danger (default), warning or primary. details: optional bullet lines shown under the message.
// detailsUrl (opt-in): fetch the bullet lines as JSON `{ details: [...] }` when the dialog opens.
// preferCancel (opt-in): the cancel button is the main one, for a question where most people want to stay.
// typeToConfirm (opt-in): the confirm button stays disabled until this exact text is typed.
window.appConfirm = ({ title, record = '', message = '', details = [], detailsUrl = null, typeToConfirm = '', action = 'Continue', cancelLabel = 'Cancel', preferCancel = false, icon = null, tone = 'danger', trigger = document.activeElement }) => {
    if (dialog.open) {
        return Promise.resolve(false);
    }

    const returnFocus = trigger?.closest('.dropdown')?.querySelector('[data-bs-toggle="dropdown"]') ?? trigger;
    const destructive = tone === 'danger';
    const detailList = dialog.querySelector('#app-confirm-details');
    const showDetails = (lines) => {
        detailList.replaceChildren(...lines.map((line) => Object.assign(document.createElement('li'), { textContent: line })));
        detailList.hidden = lines.length === 0;
    };
    const thisOpen = ++openCount;
    let detailsReady = !detailsUrl;
    const syncAccept = () => {
        acceptButton.disabled = !detailsReady || (typeToConfirm !== '' && typeInput.value.trim() !== typeToConfirm.trim());
    };
    dialog.querySelector('#app-confirm-title').textContent = title;
    dialog.querySelector('#app-confirm-record').textContent = record;
    dialog.querySelector('#app-confirm-record').hidden = !record;
    dialog.querySelector('#app-confirm-message').textContent = message;
    dialog.querySelector('#app-confirm-message').hidden = !message;
    showDetails(detailsUrl ? ['Checking what is linked…'] : details);
    typeField.hidden = typeToConfirm === '';
    typeField.querySelector('[data-confirm-type-name]').textContent = typeToConfirm;
    typeInput.value = '';
    typeInput.oninput = syncAccept;
    syncAccept();
    if (detailsUrl) {
        fetch(detailsUrl, { headers: { Accept: 'application/json' } })
            .then((response) => {
                if (response.status === 401) {
                    signedOut();
                }

                return response.ok ? response.json() : Promise.reject(response);
            })
            .then((data) => {
                if (thisOpen === openCount) {
                    showDetails(data.details ?? []);
                    detailsReady = true;
                    syncAccept();
                }
            })
            .catch(() => {
                if (thisOpen === openCount) {
                    showDetails(['Couldn’t check what is linked. Close this and try again.']);
                }
            });
    }
    dialog.querySelector('[data-confirm-icon]').className = `bi ${icon ?? { danger: 'bi-trash3', warning: 'bi-exclamation-triangle' }[tone] ?? 'bi-files'}`;
    dialog.classList.toggle('app-confirm-dialog--primary', tone === 'primary');
    dialog.classList.toggle('app-confirm-dialog--warning', tone === 'warning');
    const cancelButton = dialog.querySelector('[value="cancel"]');
    cancelButton.className = preferCancel ? 'btn btn-primary' : 'btn btn-outline-secondary';
    acceptButton.className = preferCancel ? 'btn btn-outline-secondary' : destructive ? 'btn btn-danger' : 'btn btn-primary';
    acceptButton.textContent = action;
    cancelButton.textContent = cancelLabel;
    // The main button is always on the right.
    acceptButton.parentElement.append(preferCancel ? cancelButton : acceptButton);
    dialog.returnValue = 'cancel';

    return new Promise((resolve) => {
        dialog.addEventListener('close', () => {
            document.body.classList.remove('app-confirm-open');
            if (returnFocus?.isConnected) {
                returnFocus.focus({ preventScroll: true });
            }
            resolve(dialog.returnValue === 'confirm');
        }, { once: true });

        document.body.classList.add('app-confirm-open');
        dialog.showModal();
        (typeToConfirm ? typeInput : dialog.querySelector('[value="cancel"]')).focus();
    });
};

dialog.querySelector('[data-confirm-close]').addEventListener('click', () => dialog.close('cancel'));
dialog.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        event.stopPropagation();
    }
});

document.addEventListener('submit', async (event) => {
    const button = event.submitter;
    if (!button?.matches('[data-confirm]')) {
        return;
    }

    if (approvedButtons.has(button)) {
        approvedButtons.delete(button);
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    const form = event.target;
    const confirmed = await window.appConfirm({
        title: button.dataset.confirmTitle,
        record: button.dataset.confirmRecord,
        message: button.dataset.confirmMessage,
        detailsUrl: button.dataset.confirmDetailsUrl,
        typeToConfirm: button.dataset.confirmType,
        action: button.dataset.confirmAction,
        icon: button.dataset.confirmIcon,
        tone: button.dataset.confirmTone,
        trigger: button,
    });

    if (confirmed && button.isConnected && form.isConnected) {
        if (button.dataset.confirmType) {
            // The server checks the typed name too.
            form.querySelector('input[name="confirmation"]')?.remove();
            form.append(Object.assign(document.createElement('input'), { type: 'hidden', name: 'confirmation', value: typeInput.value.trim() }));
        }
        approvedButtons.add(button);
        form.requestSubmit(button);
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
    }
}, true);

// htmx actions marked with data-confirm-title ask through the same dialog before the request goes out.
document.addEventListener('htmx:confirm', async (event) => {
    const element = event.detail.elt;
    if (!element.matches('[data-confirm-title]')) {
        return;
    }

    event.preventDefault();
    const confirmed = await window.appConfirm({
        title: element.dataset.confirmTitle,
        message: element.dataset.confirmMessage,
        action: element.dataset.confirmAction,
        icon: element.dataset.confirmIcon,
        tone: element.dataset.confirmTone,
        trigger: element,
    });

    if (confirmed) {
        event.detail.issueRequest(true);
    }
});
