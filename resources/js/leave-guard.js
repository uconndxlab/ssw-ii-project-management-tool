// Asks before a link leaves a page with unsaved changes. `onLeave` runs once the person chose to discard them.
export function guardLinks({ isDirty, record, onLeave }) {
    document.addEventListener('click', async (event) => {
        const link = event.target.closest('a[href]');
        if (!isDirty() || !link || event.defaultPrevented || event.button !== 0
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
            || link.hasAttribute('download') || (link.target && link.target !== '_self')
            || link.matches('[data-bs-toggle], [data-bs-dismiss], [hx-get], [hx-post]')) {
            return;
        }

        const sameDocument = link.origin === location.origin && link.pathname === location.pathname && link.search === location.search;
        if (!['http:', 'https:'].includes(link.protocol) || (sameDocument && link.getAttribute('href').includes('#'))) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        const confirmed = await window.appConfirm({
            title: 'Leave without saving?',
            record: record(),
            message: 'Your changes have not been saved. Leaving will discard them.',
            action: 'Discard changes',
            cancelLabel: 'Keep editing',
            icon: 'bi-box-arrow-right',
            trigger: link,
        });

        if (confirmed && link.isConnected) {
            onLeave();
            link.click();
        }
    }, true);
}
