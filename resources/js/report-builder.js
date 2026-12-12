const shell = document.querySelector('[data-report-builder]');

if (shell instanceof HTMLElement) {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const outlineRoot = shell.querySelector('[data-report-outline]');
    const canvasRoot = shell.querySelector('[data-report-canvas]');
    const titleEl = shell.querySelector('[data-builder-title]');
    const periodEl = shell.querySelector('[data-builder-period]');
    const statusEl = shell.querySelector('[data-builder-status]');
    const blockDrawer = document.getElementById('report-block-drawer');
    const settingsDrawer = document.getElementById('report-settings-drawer');
    const editorForm = shell.querySelector('[data-block-editor-form]');
    const subtitleEl = shell.querySelector('[data-drawer-subtitle]');
    const drawerTitle = document.getElementById('report-block-drawer-title');
    const drawerSelect = shell.querySelector('[data-drawer-block-select]');
    const prevButton = shell.querySelector('[data-drawer-prev]');
    const nextButton = shell.querySelector('[data-drawer-next]');
    const saveNextButton = shell.querySelector('[data-save-next]');

    let currentBlockId = null;
    let nextBlockId = null;
    let prevBlockId = null;
    let editorDirty = false;
    let dragIds = [];

    const motion = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';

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

    function blockUrl(id) {
        return (shell.dataset.blockUrlTemplate || '').replace('__BLOCK__', encodeURIComponent(id));
    }

    function editorUrl(id) {
        return (shell.dataset.editorUrlTemplate || '').replace('__BLOCK__', encodeURIComponent(id));
    }

    function outlineItems() {
        return outlineRoot ? [...outlineRoot.querySelectorAll('[data-outline-item]')] : [];
    }

    function outlineIds() {
        return outlineItems().map((item) => item.dataset.outlineItem).filter((id) => typeof id === 'string');
    }

    async function request(url, method, body) {
        let response;
        try {
            response = await fetch(url, {
                method,
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': token,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: body ?? undefined,
            });
        } catch {
            const message = 'The report could not be saved. Check your connection and try again.';
            if (statusEl) {
                statusEl.textContent = 'Not saved';
            }
            toast(message, 'danger');
            announce(message);
            return null;
        }

        const payload = await response.json().catch(() => ({}));
        if (!response.ok) {
            const message = firstError(payload) || 'The report could not be saved. Try again.';
            if (statusEl) {
                statusEl.textContent = 'Not saved';
            }
            toast(message, 'danger');
            announce(message);
            return null;
        }

        return payload;
    }

    function markSaved(message) {
        if (statusEl) {
            statusEl.textContent = 'Saved';
        }
        announce(message);
    }

    function applyFragments(payload) {
        if (outlineRoot && typeof payload.outline_html === 'string') {
            outlineRoot.innerHTML = payload.outline_html;
            bindSortable();
            syncAddMenu();
        }

        if (canvasRoot && typeof payload.canvas_html === 'string') {
            canvasRoot.innerHTML = payload.canvas_html;
        }

        if (titleEl && typeof payload.title === 'string') {
            titleEl.textContent = payload.title;
        }

        if (periodEl && typeof payload.period_label === 'string') {
            periodEl.textContent = payload.period_label;
        }

        syncExport();
        if (currentBlockId) {
            highlight(currentBlockId);
        }
    }

    function syncExport() {
        const button = shell.querySelector('[data-export-button]');
        if (button instanceof HTMLButtonElement) {
            button.disabled = outlineItems().length === 0;
        }
    }

    function syncAddMenu() {
        const present = new Set(outlineItems().map((item) => item.dataset.blockType));
        shell.querySelectorAll('[data-add-block-type]').forEach((button) => {
            if (!(button instanceof HTMLButtonElement)) {
                return;
            }

            const added = button.dataset.allowsMultiple !== '1' && present.has(button.dataset.addBlockType);
            button.disabled = added;
            const badge = button.querySelector('[data-added-badge]');
            if (badge instanceof HTMLElement) {
                badge.hidden = !added;
            }
        });
    }

    function highlight(id) {
        outlineRoot?.querySelectorAll('.is-active').forEach((element) => element.classList.remove('is-active'));
        canvasRoot?.querySelectorAll('.is-active').forEach((element) => element.classList.remove('is-active'));
        outlineRoot?.querySelectorAll('[aria-current="true"]').forEach((element) => element.removeAttribute('aria-current'));

        const item = outlineRoot?.querySelector(`[data-outline-item="${CSS.escape(id)}"]`);
        const sheet = canvasRoot?.querySelector(`[data-canvas-block="${CSS.escape(id)}"]`);
        item?.classList.add('is-active');
        sheet?.classList.add('is-active');
        item?.querySelector('[data-outline-jump]')?.setAttribute('aria-current', 'true');
    }

    function bindSortable() {
        const list = outlineRoot?.querySelector('[data-outline-list]');
        if (!(list instanceof HTMLElement) || !window.Sortable) {
            return;
        }

        if (list.sortableInstance) {
            list.sortableInstance.destroy();
        }

        list.sortableInstance = window.Sortable.create(list, {
            animation: 150,
            handle: '[data-drag-handle]',
            onStart() {
                dragIds = outlineIds();
            },
            onEnd() {
                const ids = outlineIds();
                if (ids.join('\n') === dragIds.join('\n')) {
                    return;
                }
                persistOrder(ids);
            },
        });
    }

    async function persistOrder(ids) {
        const body = new URLSearchParams();
        ids.forEach((id) => body.append('block_ids[]', id));
        if (statusEl) {
            statusEl.textContent = 'Saving…';
        }
        const payload = await request(shell.dataset.reorderUrl, 'POST', body);
        if (!payload) {
            window.location.reload();
            return;
        }
        applyFragments(payload);
        markSaved('Section order saved');
    }

    function mountEditor(html) {
        if (!(editorForm instanceof HTMLFormElement)) {
            return;
        }

        editorForm.innerHTML = html;
        editorForm.querySelectorAll('script').forEach((script) => script.remove());
        editorDirty = false;
    }

    function setNav(payload) {
        currentBlockId = payload.block_id ?? null;
        nextBlockId = payload.next_block_id ?? null;
        prevBlockId = payload.prev_block_id ?? null;
        if (drawerTitle) {
            drawerTitle.textContent = payload.label || 'Section';
        }
        if (subtitleEl) {
            const position = payload.index && payload.total ? `Section ${payload.index} of ${payload.total}` : '';
            subtitleEl.textContent = [position, payload.subtitle].filter(Boolean).join(' · ');
        }
        if (prevButton instanceof HTMLButtonElement) {
            prevButton.disabled = !prevBlockId;
        }
        if (nextButton instanceof HTMLButtonElement) {
            nextButton.disabled = !nextBlockId;
        }
        if (saveNextButton instanceof HTMLButtonElement) {
            saveNextButton.disabled = !nextBlockId;
        }
        if (drawerSelect instanceof HTMLSelectElement) {
            drawerSelect.replaceChildren();
            (payload.nav_items || []).forEach((item) => {
                const option = document.createElement('option');
                option.value = item.id;
                option.textContent = `${item.index}. ${item.label}${item.subtitle ? ` — ${item.subtitle}` : ''}`;
                option.selected = item.id === payload.block_id;
                drawerSelect.append(option);
            });
        }
        if (editorForm instanceof HTMLFormElement && typeof payload.update_url === 'string') {
            editorForm.dataset.updateUrl = payload.update_url;
        }
    }

    async function openBlock(id, saveFirst = true) {
        if (!id) {
            return;
        }

        if (saveFirst && editorDirty && currentBlockId && currentBlockId !== id && blockDrawer?.classList.contains('is-open')) {
            const saved = await saveEditor();
            if (!saved) {
                const leave = typeof window.appConfirm === 'function'
                    ? await window.appConfirm({
                        title: 'Leave this section?',
                        message: 'The latest changes were not saved.',
                        action: 'Leave section',
                        tone: 'warning',
                    })
                    : false;
                if (!leave) {
                    if (drawerSelect instanceof HTMLSelectElement && currentBlockId) {
                        drawerSelect.value = currentBlockId;
                    }
                    return;
                }
                editorDirty = false;
            }
        }

        const payload = await request(editorUrl(id), 'GET');
        if (!payload) {
            if (drawerSelect instanceof HTMLSelectElement && currentBlockId) {
                drawerSelect.value = currentBlockId;
            }
            return;
        }

        setNav(payload);
        if (typeof payload.editor_html === 'string') {
            mountEditor(payload.editor_html);
        }
        settingsDrawer?.classList.remove('is-open');
        blockDrawer?.classList.add('is-open');
        highlight(id);
    }

    async function saveEditor() {
        if (!(editorForm instanceof HTMLFormElement) || !editorForm.dataset.updateUrl) {
            return false;
        }

        const body = new URLSearchParams();
        for (const [key, value] of new FormData(editorForm).entries()) {
            if (typeof value === 'string') {
                body.append(key, value);
            }
        }
        if (statusEl) {
            statusEl.textContent = 'Saving…';
        }
        const payload = await request(editorForm.dataset.updateUrl, 'PUT', body);
        if (!payload) {
            return false;
        }

        applyFragments(payload);
        if (Array.isArray(payload.nav_items)) {
            setNav(payload);
        }
        if (typeof payload.editor_html === 'string') {
            mountEditor(payload.editor_html);
        }
        editorDirty = false;
        markSaved('Section saved');
        return true;
    }

    async function saveSettings(form) {
        const body = new URLSearchParams();
        for (const [key, value] of new FormData(form).entries()) {
            if (typeof value === 'string') {
                body.append(key, value);
            }
        }
        if (statusEl) {
            statusEl.textContent = 'Saving…';
        }
        const payload = await request(shell.dataset.settingsUrl, 'PATCH', body);
        if (!payload) {
            return;
        }
        applyFragments(payload);
        markSaved('Report settings saved');
    }

    async function addBlock(type) {
        const body = new URLSearchParams();
        body.set('type', type);
        if (statusEl) {
            statusEl.textContent = 'Saving…';
        }
        const payload = await request(shell.dataset.blocksUrl, 'POST', body);
        if (!payload) {
            return;
        }
        applyFragments(payload);
        if (typeof payload.block_id === 'string') {
            highlight(payload.block_id);
            canvasRoot?.querySelector(`[data-canvas-block="${CSS.escape(payload.block_id)}"]`)?.scrollIntoView({ behavior: motion, block: 'start' });
        }
        markSaved('Section added');
    }

    async function applyStarter() {
        if (statusEl) {
            statusEl.textContent = 'Saving…';
        }
        const payload = await request(shell.dataset.starterUrl, 'POST');
        if (!payload) {
            return;
        }
        applyFragments(payload);
        markSaved('Standard sections added');
    }

    async function removeBlock(id, label) {
        const confirmed = typeof window.appConfirm === 'function'
            ? await window.appConfirm({
                title: 'Remove section?',
                record: label,
                message: 'This section will be removed from the draft.',
                action: 'Remove section',
            })
            : false;
        if (!confirmed) {
            return;
        }

        if (statusEl) {
            statusEl.textContent = 'Saving…';
        }
        const payload = await request(blockUrl(id), 'DELETE');
        if (!payload) {
            return;
        }
        if (currentBlockId === id) {
            blockDrawer?.classList.remove('is-open');
            currentBlockId = null;
            editorDirty = false;
        }
        applyFragments(payload);
        markSaved('Section removed');
    }

    function focusAddMenu() {
        const toggle = shell.querySelector('[data-add-section-toggle]');
        if (!(toggle instanceof HTMLElement)) {
            return;
        }

        toggle.focus();
        window.bootstrap?.Dropdown?.getOrCreateInstance(toggle).show();
    }

    function escapeAttr(value) {
        return String(value).replace(/[&<>"']/g, (character) => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;',
        }[character]));
    }

    function groupMarkup(index, key, label, programId) {
        return ''
            + '<div class="d-flex justify-content-between align-items-start gap-2 mb-2">'
            + '<h3 class="h6 mb-0"></h3>'
            + '<button type="button" class="btn btn-sm btn-outline-danger" data-remove-group>Remove group</button>'
            + '</div>'
            + `<input type="hidden" name="config[groups][${index}][key]" value="${escapeAttr(key)}">`
            + `<input type="hidden" name="config[groups][${index}][program_id]" value="${escapeAttr(programId)}">`
            + '<div class="mb-3">'
            + '<label class="form-label">Group name</label>'
            + `<input class="form-control" type="text" name="config[groups][${index}][label]" value="${escapeAttr(label)}">`
            + '</div>'
            + `<div class="mb-3" data-bullet-list data-bullet-name="config[groups][${index}][strengths][]" data-bullet-label="Strength">`
            + '<div class="form-label">Strengths</div>'
            + '<button type="button" class="btn btn-sm btn-outline-primary" data-add-bullet>Add strength</button>'
            + '</div>'
            + `<div data-bullet-list data-bullet-name="config[groups][${index}][action_items][]" data-bullet-label="Action item">`
            + '<div class="form-label">Action items</div>'
            + '<button type="button" class="btn btn-sm btn-outline-primary" data-add-bullet>Add action item</button>'
            + '</div>';
    }

    function handleEditorClick(target) {
        const addBullet = target.closest('[data-add-bullet]');
        if (addBullet) {
            const list = addBullet.closest('[data-bullet-list]');
            if (!list) {
                return false;
            }
            const row = document.createElement('div');
            row.className = 'd-flex gap-2 mb-2';
            row.setAttribute('data-bullet-row', '');
            const input = document.createElement('input');
            input.className = 'form-control';
            input.type = 'text';
            input.name = list.getAttribute('data-bullet-name') || '';
            input.setAttribute('aria-label', list.getAttribute('data-bullet-label') || 'Item');
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-sm btn-outline-danger';
            remove.setAttribute('data-remove-bullet', '');
            remove.textContent = 'Remove';
            row.append(input, remove);
            addBullet.before(row);
            input.focus();
            editorDirty = true;
            return true;
        }

        const removeBullet = target.closest('[data-remove-bullet]');
        if (removeBullet) {
            removeBullet.closest('[data-bullet-row]')?.remove();
            editorDirty = true;
            return true;
        }

        const addGroup = target.closest('[data-add-group]');
        if (addGroup) {
            const editor = addGroup.closest('[data-strengths-editor]');
            const groups = editor?.querySelector('[data-groups]');
            if (!groups) {
                return false;
            }
            const index = Number(groups.getAttribute('data-next-index') || '0');
            groups.setAttribute('data-next-index', String(index + 1));
            const key = addGroup.getAttribute('data-group-key') || 'system';
            const label = addGroup.getAttribute('data-group-label') || 'Group';
            const programId = addGroup.getAttribute('data-program-id') || '';
            const fieldset = document.createElement('fieldset');
            fieldset.className = 'border rounded p-3 mb-3';
            fieldset.setAttribute('data-group', '');
            fieldset.setAttribute('data-group-key', key);
            fieldset.innerHTML = groupMarkup(index, key, label, programId);
            const heading = fieldset.querySelector('h3');
            if (heading) {
                heading.textContent = label;
            }
            groups.append(fieldset);
            addGroup.hidden = true;
            fieldset.querySelector('input[type="text"]')?.focus();
            editorDirty = true;
            return true;
        }

        const removeGroup = target.closest('[data-remove-group]');
        if (removeGroup) {
            const group = removeGroup.closest('[data-group]');
            const owner = removeGroup.closest('[data-strengths-editor]');
            if (!group || !owner) {
                return false;
            }
            const groupKey = group.getAttribute('data-group-key') || '';
            group.remove();
            const button = owner.querySelector(`[data-add-group][data-group-key="${CSS.escape(groupKey)}"]`);
            if (button instanceof HTMLElement) {
                button.hidden = false;
            }
            editorDirty = true;
            return true;
        }

        return false;
    }

    shell.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) {
            return;
        }

        if (target.closest('[data-block-editor-form]') && handleEditorClick(target)) {
            return;
        }

        const add = target.closest('[data-add-block-type]');
        if (add instanceof HTMLButtonElement && !add.disabled) {
            addBlock(add.dataset.addBlockType || '');
            return;
        }

        if (target.closest('[data-apply-starter]')) {
            applyStarter();
            return;
        }

        if (target.closest('[data-focus-add-section]')) {
            focusAddMenu();
            return;
        }

        if (target.closest('[data-open-settings]')) {
            blockDrawer?.classList.remove('is-open');
            settingsDrawer?.classList.add('is-open');
            return;
        }

        const jump = target.closest('[data-outline-jump]');
        if (jump instanceof HTMLElement && jump.dataset.outlineJump) {
            highlight(jump.dataset.outlineJump);
            canvasRoot?.querySelector(`[data-canvas-block="${CSS.escape(jump.dataset.outlineJump)}"]`)?.scrollIntoView({ behavior: motion, block: 'start' });
            return;
        }

        const moveUp = target.closest('[data-move-up]');
        if (moveUp instanceof HTMLButtonElement && !moveUp.disabled) {
            move(moveUp.dataset.moveUp, -1);
            return;
        }

        const moveDown = target.closest('[data-move-down]');
        if (moveDown instanceof HTMLButtonElement && !moveDown.disabled) {
            move(moveDown.dataset.moveDown, 1);
            return;
        }

        const edit = target.closest('[data-edit-block]');
        if (edit instanceof HTMLElement && edit.dataset.editBlock) {
            openBlock(edit.dataset.editBlock);
            return;
        }

        const remove = target.closest('[data-remove-block]');
        if (remove instanceof HTMLElement && remove.dataset.removeBlock) {
            const label = remove.closest('[data-block-label]')?.dataset.blockLabel || 'this section';
            removeBlock(remove.dataset.removeBlock, label);
            return;
        }

        if (target.closest('[data-drawer-prev]') && prevBlockId) {
            openBlock(prevBlockId);
            return;
        }

        if (target.closest('[data-drawer-next]') && nextBlockId) {
            openBlock(nextBlockId);
            return;
        }

        if (target.closest('[data-save-next]')) {
            saveEditor().then((saved) => {
                if (saved && nextBlockId) {
                    openBlock(nextBlockId, false);
                }
            });
            return;
        }

        const paper = target.closest('[data-open-block]');
        if (paper instanceof HTMLElement && paper.dataset.openBlock && !target.closest('a, button, input, select, textarea, label')) {
            openBlock(paper.dataset.openBlock);
        }
    });

    shell.addEventListener('change', (event) => {
        const target = event.target;
        if (target instanceof HTMLSelectElement && target.matches('[data-drawer-block-select]') && target.value) {
            openBlock(target.value);
            return;
        }
        if (target instanceof Element && target.closest('[data-block-editor-form]')) {
            editorDirty = true;
        }
    });

    shell.addEventListener('input', (event) => {
        const target = event.target;
        if (target instanceof Element && target.closest('[data-block-editor-form]')) {
            editorDirty = true;
        }
    });

    shell.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        if (form.matches('[data-settings-form]')) {
            event.preventDefault();
            saveSettings(form);
            return;
        }

        if (form.matches('[data-block-editor-form]')) {
            event.preventDefault();
            saveEditor();
        }
    });

    function move(id, direction) {
        const ids = outlineIds();
        const index = ids.indexOf(id || '');
        const swap = index + direction;
        if (index < 0 || swap < 0 || swap >= ids.length) {
            return;
        }

        const next = [...ids];
        const current = next[index];
        next[index] = next[swap];
        next[swap] = current;
        persistOrder(next);
    }

    bindSortable();
    syncAddMenu();
    syncExport();
}
