import { outlineItems } from './outline.js';
import { state } from './state.js';

function icon(stops) {
    const element = document.createElement('i');
    element.className = `bi ${stops ? 'bi-exclamation-octagon-fill' : 'bi-exclamation-triangle-fill'}`;
    element.setAttribute('aria-hidden', 'true');

    return element;
}

function noteFor(issue, index) {
    const note = document.createElement('div');
    note.id = `report-issue-${index}`;
    note.className = `report-issue report-issue-note${issue.stops ? ' is-stop' : ''}`;
    note.dataset.issueNote = '';
    const text = document.createElement('span');
    text.textContent = [`${issue.title}.`, issue.detail].filter(Boolean).join(' ');
    note.append(icon(issue.stops), text);

    return note;
}

function describe(controls, note, stops) {
    controls.forEach((control) => {
        control.dataset.describedBefore = control.getAttribute('aria-describedby') ?? '';
        control.setAttribute('aria-describedby', `${control.dataset.describedBefore} ${note.id}`.trim());
        control.classList.toggle('is-invalid', stops);
    });
}

function clearNotes(form) {
    form.querySelectorAll('[data-issue-note]').forEach((note) => note.remove());
    form.querySelectorAll('[data-described-before]').forEach((control) => {
        if (control.dataset.describedBefore) {
            control.setAttribute('aria-describedby', control.dataset.describedBefore);
        } else {
            control.removeAttribute('aria-describedby');
        }
        delete control.dataset.describedBefore;
        control.classList.remove('is-invalid');
    });
}

// Shows the open section's issues in its form. The sections list carries them, so they always match the preview.
export function syncIssues() {
    const form = state.editorForm;
    clearNotes(form);
    const item = outlineItems().find((row) => row.dataset.outlineItem === state.openSection?.id);
    const byGroup = new Map();
    JSON.parse(item?.dataset.issues ?? '[]').forEach((issue, index) => {
        const field = issue.field ? form.querySelector(`[data-field-name="config.${CSS.escape(issue.field)}"]`) : null;
        const group = field?.closest('[data-editor-group]') ?? form.querySelector('[data-editor-group]');
        byGroup.set(group, [...(byGroup.get(group) ?? []), issue]);
        // A missing item already has its own note beside the field.
        if (issue.noted) {
            return;
        }
        const note = noteFor(issue, index);
        if (field) {
            field.append(note);
            describe(field.matches('fieldset') ? [field] : field.querySelectorAll('input[type="date"], input[type="number"], select'), note, issue.stops);
        } else {
            group.querySelector('.report-editor-group-body').prepend(note);
        }
    });
    form.querySelectorAll('[data-editor-group]').forEach((group) => {
        const mark = group.querySelector('[data-group-issues]');
        const issues = byGroup.get(group) ?? [];
        const stops = issues.some((issue) => issue.stops);
        const text = document.createElement('span');
        text.className = 'visually-hidden';
        text.textContent = `${stops ? 'Stops the export: ' : 'Warning: '}${issues.map((issue) => issue.title).join('. ')}.`;
        mark.hidden = issues.length === 0;
        mark.title = issues.map((issue) => issue.title).join('\n');
        mark.classList.toggle('is-stop', stops);
        mark.replaceChildren(icon(stops), text);
    });
}
