export function initTooltips(scope) {
    if (!window.bootstrap?.Tooltip) {
        return;
    }

    const root = scope || document;
    root.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (element) {
        window.bootstrap.Tooltip.getOrCreateInstance(element);
    });
}

export function disposeTooltips(scope) {
    if (!window.bootstrap?.Tooltip) {
        return;
    }

    const root = scope || document;
    root.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (element) {
        // dispose() removes a visible tip itself; an animated hide() first would run its callback on the disposed instance.
        window.bootstrap.Tooltip.getInstance(element)?.dispose();
    });
}
