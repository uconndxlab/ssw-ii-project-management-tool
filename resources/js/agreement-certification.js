function initializeCertificationAssignments() {
    const form = document.querySelector('[data-candidate-row]')?.closest('form')
        || document.querySelector('[data-repeater-name="certification_candidates"]')?.closest('form');
    if (!form || form.dataset.certificationAssignmentsInitialized) return;
    form.dataset.certificationAssignmentsInitialized = 'true';
    const config = JSON.parse(form.querySelector('[data-agreement-certification-config]').textContent);
    const allPrograms = config.allPrograms;
    const people = config.people;
    const ids = (value) => JSON.parse(value || '[]').map(String);
    const intersects = (a, b) => a.some(id => b.includes(String(id)));
    const membership = form.querySelector('[data-agreement-membership-section]');
    const staffPickers = () => ({
        teams: membership && form.querySelector('#' + membership.dataset.teamPickerId),
        users: membership && form.querySelector('#' + membership.dataset.userPickerId),
    });
    const pickerIds = picker => Array.from(picker?.querySelectorAll('[data-token-inputs] input') || []).map(input => input.value);
    const staffIds = () => {
        const {teams, users} = staffPickers();
        const members = JSON.parse(membership?.dataset.teamMembers || '{}');
        return new Set([...pickerIds(users), ...pickerIds(teams).flatMap(id => members[id] || [])].map(String));
    };
    const snapshotStaff = () => ({teams: pickerIds(staffPickers().teams), users: pickerIds(staffPickers().users), ids: staffIds()});
    const staffName = id => JSON.parse(membership?.dataset.userNames || '{}')[id] || 'The previous coach';
    let staffSnapshot = null;
    let restoringStaff = false;

    async function confirmStaffRemoval(trigger) {
        const before = staffSnapshot;
        staffSnapshot = snapshotStaff();
        if (restoringStaff || !before) return;
        const affected = Array.from(form.querySelectorAll('[data-coach-select]:not([data-locked]):not(:disabled)'))
            .filter(coach => coach.value && before.ids.has(coach.value) && !staffSnapshot.ids.has(coach.value));
        if (!affected.length) return;
        const names = [...new Set(affected.map(coach => staffName(coach.value)))].join(', ');
        const count = `${affected.length} certificate assignment${affected.length === 1 ? '' : 's'}`;
        if (await window.appConfirm({title: 'Remove supervising coach?', message: `Removing ${names} from staff also removes them as supervising coach on ${count}.`, action: 'Remove from staff', trigger})) {
            affected.forEach(coach => { coach.value = ''; });
            return;
        }
        restoringStaff = true;
        const {teams, users} = staffPickers();
        teams?.dispatchEvent(new CustomEvent('token-picker:set', {detail: before.teams, bubbles: true}));
        users?.dispatchEvent(new CustomEvent('token-picker:set', {detail: before.users, bubbles: true}));
        restoringStaff = false;
        staffSnapshot = snapshotStaff();
    }

    function appliesToPrograms(assignment, mode, programs) {
        return mode !== 'none' && (mode === 'all' || programs.length > 0) && (mode === 'all' || assignment.certificate_scope === 'all'
            || intersects(assignment.certificate_program_ids.map(String), programs));
    }

    function addSavedAssignment(row, assignment) {
        const repeater = row.querySelector('[data-repeater-name$="[assignments]"]');
        const index = Number(repeater.dataset.nextIndex || 0);
        const template = document.createElement('template');
        template.innerHTML = repeater.querySelector(':scope > [data-repeater-template]').innerHTML.replaceAll('__ASSIGN_INDEX__', String(index));
        const item = template.content.firstElementChild;
        item.dataset.existing = '1';
        item.dataset.certificateName = assignment.certificate_name;
        item.dataset.certificateScope = assignment.certificate_scope;
        item.dataset.certificatePrograms = JSON.stringify(assignment.certificate_program_ids);
        item.querySelector('[data-certificate-title]').textContent = assignment.certificate_name;
        const certificateField = item.querySelector('[data-certificate-select]');
        const certificateName = certificateField.name;
        item.querySelector('[data-certificate-field]').remove();
        for (const [field, value] of [['certificate_id', assignment.certificate_id], ['enrollment_id', assignment.enrollment_id]]) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = certificateName.replace('[certificate_id]', `[${field}]`);
            input.value = value;
            item.appendChild(input);
        }
        const dateField = item.querySelector('[data-enrollment-date]');
        dateField.hidden = false;
        const dateOverride = dateField.querySelector('[data-date-override]');
        dateOverride.dataset.calculated = assignment.enrolled_at || '';
        dateOverride.querySelector('[data-date-display]').textContent = assignment.enrolled_at ? new Date(assignment.enrolled_at + 'T12:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : 'No date';
        const dateInput = dateOverride.querySelector('[data-date-input]');
        dateInput.value = assignment.enrolled_at || '';
        dateInput.disabled = !assignment.can_manage;
        dateField.querySelectorAll('button').forEach(button => button.hidden = !assignment.can_manage || button.hasAttribute('data-date-revert'));
        const coach = item.querySelector('[data-coach-select]');
        const coachId = String(assignment.coach_user_id || '');
        if (coachId && !Array.from(coach.options).some(option => option.value === coachId)) {
            coach.add(new Option(`${assignment.coach_name || 'Current coach'} (currently unavailable)`, coachId));
        }
        coach.value = coach.dataset.originalCoach = coachId;
        const coachHelp = item.querySelector('[data-coach-field] [data-field-help]');
        if (coachHelp) coachHelp.textContent = 'Changing the coach updates this person’s shared assignment.';
        if (!assignment.can_manage) {
            Array.from(coach.options).filter(option => option.value && option.value !== coachId).forEach(option => option.remove());
            coach.disabled = true;
            coach.dataset.locked = '';
            if (coachHelp) coachHelp.textContent = `Locked. ${assignment.locked_reason || 'You can’t manage this shared assignment.'}`;
        }
        if (!assignment.can_remove) {
            item.querySelector('[data-repeater-remove]').remove();
        } else {
            item.querySelector('[data-repeater-remove]').setAttribute('aria-label', `Remove assignment ${assignment.certificate_name}`);
        }
        const list = repeater.querySelector(':scope > [data-repeater-rows]');
        list.appendChild(item);
        list.classList.remove('is-empty');
        repeater.dataset.nextIndex = String(index + 1);
    }

    function refresh() {
        const mode = form.querySelector('[name="program_scope_mode"]:checked')?.value || 'specific';
        const programs = mode === 'all' ? allPrograms.map(String)
            : Array.from(form.querySelectorAll('input[name="program_ids[]"]:not(:disabled)')).map(input => input.value);
        const staff = staffIds();
        const joinable = new Set(JSON.parse(membership?.dataset.programAllowedUserIds || '[]').map(String));
        const rosterIds = Array.from(form.querySelectorAll('[data-candidate-row]'))
            .filter(row => row.querySelector('[data-repeater-delete]').value !== '1')
            .map(row => row.querySelector('[data-candidate-select]').value).filter(Boolean);
        form.querySelectorAll('[data-candidate-row]').forEach(row => {
            const removed = row.querySelector('[data-repeater-delete]')?.value === '1';
            const person = row.querySelector('[data-candidate-select]');
            const record = people.find(p => p.id === person.value);
            if (record && !removed) {
                for (const assignment of record.assignments) {
                    const present = Array.from(row.querySelectorAll('[name$="[enrollment_id]"]')).some(input => input.value === String(assignment.enrollment_id));
                    if (!present && appliesToPrograms(assignment, mode, programs)) addSavedAssignment(row, assignment);
                }
            }
            const assignments = Array.from(row.querySelectorAll('[data-assignment-row]'));
            assignments.forEach(assignment => {
                const outOfScope = assignment.dataset.existing === '1' && !appliesToPrograms({
                    certificate_scope: assignment.dataset.certificateScope,
                    certificate_program_ids: ids(assignment.dataset.certificatePrograms),
                }, mode, programs);
                assignment.dataset.scopeHidden = String(outOfScope);
                assignment.hidden = outOfScope;
            });
            const selected = assignments.filter(a => a.querySelector('[data-repeater-delete]').value !== '1'
                && a.dataset.scopeHidden !== 'true' && a.querySelector('[name$="[certificate_id]"]')?.value);
            const assignedIds = assignments.filter(a => a.dataset.existing === '1' || a.querySelector('[data-repeater-delete]').value !== '1')
                .map(a => a.querySelector('[name$="[certificate_id]"]')?.value).filter(Boolean);
            row.querySelector('[data-candidate-assignment-count]').textContent = `${selected.length} certificate${selected.length === 1 ? '' : 's'}`;
            const certificateSummary = row.querySelector('[data-candidate-certificate-summary]');
            certificateSummary.textContent = selected.map(a =>
                a.querySelector('[data-certificate-select]')?.selectedOptions[0]?.textContent.trim() || a.dataset.certificateName
            ).join(' · ');
            certificateSummary.title = certificateSummary.textContent;
            certificateSummary.hidden = selected.length === 0;
            const name = row.querySelector('[data-candidate-name]');
            const email = row.querySelector('[data-candidate-email]');
            const startDate = row.querySelector('[data-candidate-start-date]');
            row.querySelector('[data-candidate-picker] [data-token-picker]')?.dispatchEvent(new CustomEvent('token-picker:restrict', {
                detail: people.filter(p => p.active && (p.id === person.value || !rosterIds.includes(p.id))).map(p => p.id),
            }));
            const identityEditing = record?.can_edit_identity && row.dataset.identityEditing === '1';
            const creatingPerson = !record && row.dataset.personMode === 'new';
            row.querySelector('[data-person-details]').hidden = !creatingPerson && !identityEditing;
            row.querySelector('[data-candidate-details]').hidden = !record && !creatingPerson;
            if (row.dataset.existing !== '1') {
                row.querySelector('[data-candidate-picker]').hidden = creatingPerson;
                row.querySelector('[data-new-candidate]').hidden = Boolean(record) || creatingPerson;
                row.querySelector('[data-back-to-search]').hidden = !creatingPerson;
            }
            name.readOnly = email.readOnly = startDate.readOnly = Boolean(record && !identityEditing);
            const identityButton = row.querySelector('[data-edit-identity]');
            identityButton.hidden = !record || !record.can_edit_identity || removed;
            identityButton.textContent = identityEditing ? 'Finish person edit' : 'Edit shared person details';
            const guidance = row.querySelector('[data-person-guidance]');
            guidance.hidden = Boolean(record && !identityEditing);
            guidance.parentElement.classList.toggle('mb-2', !guidance.hidden || !identityButton.hidden);
            guidance.textContent = record
                ? (identityEditing ? 'Changes affect this person on every agreement. A valid email is required.' : '')
                : 'Enter a name and email for a new candidate.';
            const match = !record && email.value.trim() ? people.find(p => p.active && p.email && p.email.toLowerCase() === email.value.trim().toLowerCase()) : null;
            const matchPanel = row.querySelector('[data-email-match]');
            matchPanel.hidden = !match;
            if (match) {
                row.querySelector('[data-email-match-message]').textContent = `This email belongs to ${match.name}. Reuse their existing person record.`;
                row.querySelector('[data-use-email-match]').dataset.candidateId = match.id;
                row.querySelector('[data-use-email-match]').textContent = rosterIds.includes(match.id) ? 'Edit existing candidate' : 'Use existing candidate';
            }
            const creating = creatingPerson;
            const changing = Boolean(record)
                && (name.value !== row.dataset.originalName || email.value !== row.dataset.originalEmail);
            name.required = email.required = Boolean(!removed && (creating || changing));
            row.querySelectorAll('input:not([type="hidden"]),select,textarea').forEach(input => { input.disabled = removed || input.hasAttribute('data-locked'); });

            assignments.forEach(assignment => {
                const certificate = assignment.querySelector('[data-certificate-select]');
                if (certificate) {
                    Array.from(certificate.options).forEach(option => {
                        const allowed = !option.value || (mode !== 'none' && (mode === 'all' || programs.length > 0) &&
                            (mode === 'all' || option.dataset.programScope === 'all' || intersects(ids(option.dataset.programIds), programs))
                            && (option.value === certificate.value || !assignedIds.includes(option.value)));
                        option.hidden = !allowed && option.value !== certificate.value;
                        option.disabled = !allowed && option.value !== certificate.value;
                        option.dataset.allowed = String(allowed);
                    });
                    certificate.setCustomValidity(certificate.value && certificate.selectedOptions[0]?.dataset.allowed === 'false'
                        ? 'Choose a certificate in the agreement’s selected programs.' : '');
                }
                const option = certificate?.selectedOptions[0];
                const certificateScope = option?.dataset.programScope || assignment.dataset.certificateScope;
                const relevant = certificateScope === 'all' ? programs : ids(option?.dataset.programIds || assignment.dataset.certificatePrograms).filter(id => programs.includes(id));
                const coach = assignment.querySelector('[data-coach-select]');
                if (coach && !coach.hasAttribute('data-locked')) {
                    Array.from(coach.options).forEach(option => {
                        const allowed = !option.value || (intersects(ids(option.dataset.dutyPrograms), relevant)
                            && (staff.has(option.value) || joinable.has(option.value)));
                        option.hidden = !allowed && option.value !== coach.value;
                        option.disabled = !allowed && option.value !== coach.value;
                        option.dataset.allowed = String(allowed);
                        if (option.dataset.name) {
                            option.textContent = `${option.dataset.name} · ${staff.has(option.value) ? 'On staff' : (allowed ? 'Will be added to staff' : 'Not on staff')}`;
                        }
                    });
                    coach.setCustomValidity(coach.value && coach.value !== coach.dataset.originalCoach
                        && coach.selectedOptions[0]?.dataset.allowed === 'false' ? 'Choose a coach with a duty in this certificate’s programs who can join this agreement’s staff.' : '');
                    const coachHelp = assignment.querySelector('[data-coach-field] [data-field-help]');
                    if (coachHelp) {
                        coachHelp.dataset.defaultHelp ??= coachHelp.textContent;
                        const previous = coach.dataset.previousCoach ?? coach.dataset.originalCoach ?? '';
                        const noCoaches = (!certificate || certificate.value)
                            && !Array.from(coach.options).some(option => option.value && option.dataset.allowed === 'true');
                        let help = noCoaches
                            ? `No ${coach.value ? 'other ' : ''}coaches available for this certificate. A coach needs a coach duty in its programs and must belong to one of this agreement’s programs so they can join its staff.`
                            : coachHelp.dataset.defaultHelp;
                        if (coach.value && coach.dataset.addedToStaff === coach.value) help = `${staffName(coach.value)} was added to this agreement’s staff.`;
                        if (previous && coach.value !== previous && staff.has(previous)) help += ` ${staffName(previous)} stays on this agreement’s staff.`;
                        coachHelp.textContent = help;
                    }
                }
                if (assignment.querySelector('[data-repeater-delete]').value === '1' || assignment.dataset.scopeHidden === 'true' || removed) {
                    assignment.querySelectorAll('select').forEach(select => { select.disabled = true; select.setCustomValidity(''); });
                }
            });
            const assignmentRepeater = row.querySelector('[data-repeater-name$="[assignments]"]');
            const possible = Array.from(assignmentRepeater.querySelector(':scope > [data-repeater-template]').content.querySelector('[data-certificate-select]').options)
                .filter(option => option.value && appliesToPrograms({certificate_scope: option.dataset.programScope, certificate_program_ids: ids(option.dataset.programIds)}, mode, programs));
            const addAssignment = assignmentRepeater.querySelector(':scope > [data-repeater-add]');
            addAssignment.disabled = record?.active === false || !possible.some(option => !assignedIds.includes(option.value));
            addAssignment.querySelector('span').textContent = mode !== 'all' && programs.length === 0
                ? 'Select agreement programs first'
                : (addAssignment.disabled ? 'No other certificates available' : 'Add certificate');
        });
        form.querySelectorAll('[data-certification-edit]').forEach(button => {
            const row = button.closest('[data-repeater-row]');
            const expanded = row.dataset.repeaterMode === 'edit';
            const title = row.querySelector('.repeater-row-title')?.textContent.trim() || 'item';
            button.textContent = expanded ? 'Done' : 'Edit';
            button.setAttribute('aria-expanded', String(expanded));
            button.setAttribute('aria-label', `${expanded ? 'Collapse' : 'Edit'} ${title}`);
        });
    }

    form.addEventListener('change', event => {
        const coach = event.target.closest?.('[data-coach-select]');
        if (!coach) return;
        coach.dataset.previousCoach = coach.dataset.currentCoach ?? coach.dataset.originalCoach ?? '';
        coach.dataset.currentCoach = coach.value;
        const {users} = staffPickers();
        if (!coach.value || !users || staffIds().has(coach.value)) return;
        coach.dataset.addedToStaff = coach.value;
        users.dispatchEvent(new CustomEvent('token-picker:set', {detail: [...pickerIds(users), coach.value], bubbles: true}));
    });
    form.addEventListener('change', refresh);
    form.addEventListener('token-picker:change', async event => {
        const picker = event.target.closest('[data-candidate-picker] [data-token-picker]');
        if (!picker) {
            const {teams, users} = staffPickers();
            if (event.target === teams || event.target === users) await confirmStaffRemoval(event.target);
            refresh();
            return;
        }
        const row = picker.closest('[data-candidate-row]');
        const identity = row.querySelector('[data-candidate-select]');
        const selectedId = picker.querySelector('[data-token-inputs] input')?.value || '';
        if (identity.value === selectedId) return;
        const hasAssignments = Array.from(row.querySelectorAll('[data-assignment-row]')).some(a =>
            a.querySelector('[data-repeater-delete]').value !== '1' && a.querySelector('[name$="[certificate_id]"]')?.value);
        if (hasAssignments && !await window.appConfirm({ title: 'Change candidate?', message: 'The unsaved certificate rows in this editor will be cleared.', action: 'Change candidate', trigger: picker })) {
            picker.dispatchEvent(new CustomEvent('token-picker:set', {detail: identity.value ? [identity.value] : []}));
            return;
        }
        const record = people.find(p => p.id === selectedId);
        identity.value = selectedId;
        row.dataset.originalName = record?.name || '';
        row.dataset.originalEmail = record?.email || '';
        row.dataset.identityEditing = '0';
        row.dataset.personMode = record ? 'existing' : 'search';
        row.querySelector('[data-candidate-name]').value = record?.name || '';
        row.querySelector('[data-candidate-email]').value = record?.email || '';
        row.querySelector('[data-candidate-start-date]').value = record?.start_date || '';
        row.querySelector('[name$="[notes]"]').value = '';
        row.querySelectorAll('[data-assignment-row]').forEach(assignment => assignment.remove());
        row.querySelector('[data-candidate-name]').dispatchEvent(new Event('input', {bubbles:true}));
        row.querySelector('[data-candidate-email]').dispatchEvent(new Event('input', {bubbles:true}));
        refresh();
    });
    form.addEventListener('click', async event => {
        const row = event.target.closest('[data-candidate-row]');
        if (!row) return;
        if (event.target.closest('[data-edit-identity]')) {
            if (row.dataset.identityEditing === '1') {
                const name = row.querySelector('[data-candidate-name]');
                const email = row.querySelector('[data-candidate-email]');
                if (!name.reportValidity() || !email.reportValidity()) return;
            }
            row.dataset.identityEditing = row.dataset.identityEditing === '1' ? '0' : '1';
            refresh();
            if (row.dataset.identityEditing === '1') row.querySelector('[data-candidate-name]').focus();
        }
        const matchButton = event.target.closest('[data-use-email-match]');
        if (matchButton) {
            const existingRow = Array.from(form.querySelectorAll('[data-candidate-row]')).find(other =>
                other !== row && other.querySelector('[data-repeater-delete]').value !== '1'
                && other.querySelector('[data-candidate-select]').value === matchButton.dataset.candidateId);
            if (existingRow) {
                const hasAssignments = Array.from(row.querySelectorAll('[data-assignment-row]')).some(a => a.querySelector('[name$="[certificate_id]"]')?.value);
                if (hasAssignments && !await window.appConfirm({ title: 'Discard certificate rows?', message: 'The unsaved certificate rows here will be discarded so you can edit the existing roster candidate.', action: 'Discard rows', trigger: matchButton })) return;
                row.querySelector('[data-repeater-remove]').click();
                setTimeout(() => {
                    form.querySelectorAll('[data-candidate-row]').forEach(other => { other.dataset.repeaterMode = other === existingRow ? 'edit' : 'display'; });
                    refresh();
                    existingRow.querySelector('[data-repeater-add]')?.focus();
                }, 0);
            } else {
                row.querySelector('[data-candidate-picker] [data-token-picker]').dispatchEvent(new CustomEvent('token-picker:set', {detail:[matchButton.dataset.candidateId]}));
            }
        }
        if (event.target.closest('[data-new-candidate]')) {
            const picker = row.querySelector('[data-candidate-picker] [data-token-picker]');
            const term = picker.querySelector('[data-token-search]').value.trim();
            picker.dispatchEvent(new CustomEvent('token-picker:set', {detail:[]}));
            if (row.querySelector('[data-candidate-select]').value === '') {
                row.dataset.personMode = 'new';
                refresh();
                const field = row.querySelector(term.includes('@') ? '[data-candidate-email]' : '[data-candidate-name]');
                if (!field.value) field.value = term;
                field.dispatchEvent(new Event('input', {bubbles:true}));
                field.focus();
            }
        }
        if (event.target.closest('[data-back-to-search]')) {
            const hasContent = row.querySelector('[data-candidate-name]').value || row.querySelector('[data-candidate-email]').value
                || row.querySelector('[data-assignment-row]');
            if (hasContent && !await window.appConfirm({ title: 'Discard new candidate?', message: 'This new candidate’s unsaved details will be discarded and you will return to search.', action: 'Discard details', trigger: event.target.closest('[data-back-to-search]') })) return;
            row.dataset.personMode = 'search';
            row.querySelector('[data-candidate-name]').value = '';
            row.querySelector('[data-candidate-email]').value = '';
            row.querySelector('[data-candidate-start-date]').value = '';
            row.querySelector('[name$="[notes]"]').value = '';
            row.querySelectorAll('[data-assignment-row]').forEach(assignment => assignment.remove());
            refresh();
            row.querySelector('[data-token-search]').focus();
        }
    });
    form.addEventListener('input', refresh);
    form.addEventListener('project-program-scope:change', refresh);
    form.addEventListener('invalid', event => {
        const candidate = event.target.closest('[data-candidate-row]');
        if (event.target.matches('[data-candidate-name],[data-candidate-email],[data-candidate-start-date]') && candidate.querySelector('[data-candidate-select]').value) {
            candidate.dataset.identityEditing = '1';
        }
        event.target.closest('details')?.setAttribute('open', '');
        let row = event.target.closest('[data-repeater-row]');
        while (row) {
            row.dataset.repeaterMode = 'edit';
            row = row.parentElement.closest('[data-repeater-row]');
        }
        refresh();
    }, true);
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-repeater-add],[data-repeater-remove],[data-row-edit],[data-row-display-click]');
        if (!button || !form.contains(button) || !button.closest('[data-repeater-name="certification_candidates"]')) return;
        const removing = button.hasAttribute('data-repeater-remove');
        const row = button.closest('[data-repeater-row]');
        if (removing && row.dataset.existing === '1' && button.dataset.confirmRemove && button.dataset.removeApproved !== '1') {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.appConfirm({ title: button.dataset.confirmRemoveTitle, message: button.dataset.confirmRemove, action: 'Remove', trigger: button }).then(confirmed => {
                if (!confirmed || !button.isConnected) return;
                // Replay the click so the repeater handles the approved removal.
                button.dataset.removeApproved = '1';
                button.click();
                delete button.dataset.removeApproved;
            });
            return;
        }
        const addButton = button.closest('[data-repeater]')?.querySelector(':scope > [data-repeater-add]');
        setTimeout(() => {
            const focusedRow = button.hasAttribute('data-repeater-add')
                ? button.closest('[data-repeater]').querySelector(':scope > [data-repeater-rows]')?.lastElementChild
                : row;
            if (!removing && focusedRow?.dataset.repeaterMode === 'edit') {
                Array.from(focusedRow.parentElement.children).forEach(sibling => {
                    if (sibling !== focusedRow && sibling.hasAttribute('data-repeater-row')) sibling.dataset.repeaterMode = 'display';
                });
            }
            refresh();
            if (removing || button.hasAttribute('data-repeater-add')) form.dispatchEvent(new Event('input', {bubbles:true}));
            if (removing) {
                addButton?.focus();
                const live = document.getElementById('app-live');
                if (live) live.textContent = 'Removed from this form. Save changes to apply.';
            }
        }, 0);
    }, true);
    const linkedRow = document.getElementById(location.hash.slice(1));
    if (linkedRow?.matches('[data-candidate-row]')) {
        form.querySelectorAll('[data-candidate-row]').forEach(row => { row.dataset.repeaterMode = row === linkedRow ? 'edit' : 'display'; });
        setTimeout(() => linkedRow.scrollIntoView({block:'center'}), 0);
    }
    staffSnapshot = snapshotStaff();
    refresh();
}
document.addEventListener('DOMContentLoaded', initializeCertificationAssignments);
