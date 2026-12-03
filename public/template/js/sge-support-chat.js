(() => {
    const root = document.querySelector('[data-support-chat]');
    if (!root) return;

    const find = (selector) => root.querySelector(selector);
    const labels = JSON.parse(root.dataset.labels);
    const admin = root.dataset.supportChat === 'admin';
    const widget = root.dataset.supportChat === 'widget';
    const panel = find('.support-chat-panel');
    const launcher = find('.support-chat-launcher');
    const presence = find('[data-presence]');
    const thread = find('[data-thread]');
    const subject = find('[data-subject]');
    const scroll = find('[data-scroll]');
    const timeline = find('[data-timeline]');
    const list = find('[data-conversations]');
    const composer = find('[data-composer]');
    const subjectField = composer.elements.subject;
    const body = composer.elements.body;
    const fileInput = find('[data-file-input]');
    const fileList = find('[data-files]');
    const attach = find('[data-action="attach"]');
    const extensions = fileInput.accept.split(',');
    const send = composer.querySelector('button[type="submit"]');
    const status = find('[data-action="status"]');
    const older = find('[data-action="older"]');
    const search = find('[data-search]');
    const filter = find('[data-filter]');
    const alerts = document.querySelector('[data-support-alerts]');
    const presenceUrl = document.querySelector('[data-support-presence-url]')?.dataset.supportPresenceUrl;
    const dateTime = new Intl.DateTimeFormat(document.documentElement.lang, { dateStyle: 'short', timeStyle: 'short' });
    const drafts = new Map();

    let page = 1;
    let conversation = null;
    let selected = null;
    let messages = new Map();
    let before = null;
    let rendered = '';
    let renderedList = '';
    let poll = null;
    let sending = false;
    let halted = false;
    let presencePending = false;
    let presenceStopped = false;
    let lastActivity = Date.now();
    let searchDelay;
    let scrollToEnd = false;
    let attachments = [];
    let alertsOpen = false;
    let notificationRequest;
    const idleLimit = 5 * 60 * 1000;

    function element(tag, className, content) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (content !== undefined) node.textContent = content;
        return node;
    }

    function feedback(selector, message = '') {
        const target = find(selector);
        if (target.textContent !== message) target.textContent = message;
        target.hidden = !message;
    }

    async function request(path, { params, method = 'GET', data, signal } = {}) {
        const url = new URL(path, root.dataset.base + '/');
        for (const [name, value] of Object.entries(params ?? {})) {
            if (value) url.searchParams.set(name, value);
        }

        const form = data instanceof FormData;
        const response = await fetch(url, {
            method,
            signal,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                ...(data ? {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                } : {}),
                ...(data && !form ? { 'Content-Type': 'application/json' } : {}),
            },
            body: form ? data : data ? JSON.stringify(data) : undefined,
        });

        if (!response.ok) {
            const result = await response.json().catch(() => ({}));
            const message = response.status === 422 ? Object.values(result.errors ?? {})[0]?.[0] : '';
            const error = new Error(message);
            error.status = response.status;
            throw error;
        }

        return response.status === 204 ? null : response.json();
    }

    function errorMessage(error, fallback) {
        if (error.status === 401 || error.status === 419) {
            halted = true;
            return labels.session_expired;
        }
        if (error.status === 403) {
            halted = true;
            return labels.access_denied;
        }
        if (error.status === 413) return labels.files_too_large;
        return error.message && error.status === 422 ? error.message : fallback;
    }

    async function refreshPresence() {
        if (!presenceUrl || presencePending || presenceStopped) return;

        presencePending = true;
        try {
            await request(presenceUrl, { method: 'POST', data: {}, signal: AbortSignal.timeout(10000) });
            if (presence && !presence.classList.contains('is-online')) sync({ restart: true });
        } catch (error) {
            presenceStopped = [401, 403, 419].includes(error.status);
        } finally {
            presencePending = false;
        }
    }

    async function refreshNotifications(restart = false) {
        if (!alerts || document.hidden || halted || Date.now() - lastActivity >= idleLimit) return;
        if (notificationRequest && !restart) return;
        notificationRequest?.abort();
        const current = new AbortController();
        notificationRequest = current;

        try {
            const { count, shortcuts } = await request(alerts.dataset.supportAlerts, {
                params: { resumo: alertsOpen ? null : '1' },
                signal: current.signal,
            });
            if (current.signal.aborted) return;

            const countLabel = document.querySelector('[data-alerts-count]');
            const badge = document.querySelector('[data-alerts-badge]');
            const total = Number(countLabel.dataset.alertsCount) + count;
            badge.textContent = total;
            badge.hidden = total === 0;
            countLabel.textContent = total;
            document.querySelector('[data-alerts-empty]').hidden = total !== 0 || alertsOpen && shortcuts.length > 0;

            if (alertsOpen) {
                const list = alerts.querySelector('[data-support-shortcuts]');
                const fingerprint = JSON.stringify(shortcuts);
                if (list.dataset.content !== fingerprint) {
                    const focusedUrl = list.contains(document.activeElement) ? document.activeElement.href : null;
                    const rows = shortcuts.map(({ title, label, url }) => {
                        const row = element('li');
                        const link = element('a', 'support-alert-link');
                        link.href = url;
                        const icon = element('i', 'fas fa-comments sge-alert-preview-icon');
                        icon.setAttribute('aria-hidden', 'true');
                        const copy = element('span', 'sge-alert-preview-copy');
                        copy.append(element('span', 'sge-alert-preview-context', label), element('strong', '', title));
                        link.append(icon, copy);
                        row.append(link);
                        return row;
                    });
                    list.replaceChildren(...rows);
                    if (focusedUrl) [...list.querySelectorAll('a')].find((link) => link.href === focusedUrl)?.focus();
                    list.dataset.content = fingerprint;
                }
                alerts.hidden = shortcuts.length === 0;
            }
        } catch (_) {
            // Other notifications remain available when chat updates are temporarily unavailable.
        } finally {
            if (notificationRequest === current) notificationRequest = null;
        }
    }

    function renderFiles() {
        body.required = attachments.length === 0;
        fileList.hidden = attachments.length === 0;
        fileList.replaceChildren(...attachments.map((file, index) => {
            const item = element('li', 'support-chat-file-chip');
            const remove = element('button', 'support-chat-file-remove');
            remove.type = 'button';
            remove.dataset.removeFile = index;
            remove.setAttribute('aria-label', labels.remove_file + ' · ' + file.name);
            const icon = element('i', 'fas fa-times');
            icon.setAttribute('aria-hidden', 'true');
            remove.append(icon);
            item.append(element('span', '', file.name), remove);
            return item;
        }));
    }

    function messageAttachments(files) {
        const list = element('ul', 'support-chat-attachments');
        for (const file of files) {
            const row = element('li');
            const link = element('a', 'support-chat-attachment');
            link.href = root.dataset.base + '/anexos/' + file.id;
            link.download = file.name;
            if (file.image) {
                const preview = element('img', 'support-chat-image');
                preview.src = link.href + '?inline=1';
                preview.loading = 'lazy';
                preview.alt = '';
                link.append(preview);
            }
            const text = element('span', 'support-chat-attachment-name');
            const icon = element('i', 'fas fa-download');
            icon.setAttribute('aria-hidden', 'true');
            text.append(icon, element('span', '', file.name));
            link.append(text);
            row.append(link);
            list.append(row);
        }
        return list;
    }

    function renderInbox(data) {
        const fingerprint = JSON.stringify([data.conversations, conversation]);
        if (fingerprint !== renderedList) {
            const focused = list.contains(document.activeElement) ? document.activeElement.dataset.conversation : null;
            list.replaceChildren(...data.conversations.map((item) => {
                const row = element('li');
                const button = element('button', 'support-chat-card');
                button.type = 'button';
                button.dataset.conversation = item.id;
                if (item.id === conversation) button.setAttribute('aria-current', 'true');

                const top = element('span', 'support-chat-card-top');
                top.append(element('strong', '', item.subject));
                if (item.unread) {
                    const unread = element('span', 'support-chat-unread', item.unread);
                    unread.setAttribute('aria-label', labels.unread + ' · ' + item.unread);
                    top.append(unread);
                }

                const context = element('span', 'support-chat-card-context');
                if (admin && item.requester) context.append(element('span', '', item.requester));
                const time = element('time', '', dateTime.format(new Date(item.last_message_at)));
                time.dateTime = item.last_message_at;
                context.append(time);
                button.append(top, context, element('span', 'support-chat-preview', item.preview));
                if (item.closed) button.append(element('span', 'support-chat-card-status', labels.closed));
                row.append(button);
                return row;
            }));
            if (focused) list.querySelector('[data-conversation="' + focused + '"]')?.focus({ preventScroll: true });
            renderedList = fingerprint;
        }

        feedback('[data-inbox-note]', data.conversations.length ? '' : admin ? labels.no_matches : labels.no_previous);
        find('[data-pagination]').hidden = page === 1 && !data.has_next;
        find('[data-page]').textContent = page;
        find('[data-action="previous-page"]').disabled = page === 1;
        find('[data-action="next-page"]').disabled = !data.has_next;
    }

    function atEnd() {
        return scroll.scrollHeight - scroll.scrollTop - scroll.clientHeight < 60;
    }

    function conversationVisible() {
        const region = scroll.getBoundingClientRect();
        return !alertsOpen && !document.querySelector('.modal.show, dialog[open]')
            && region.bottom > 0 && region.top < window.innerHeight;
    }

    function renderTimeline({ prepend = false, follow = false } = {}) {
        const height = scroll.scrollHeight;
        const top = scroll.scrollTop;
        const ordered = [...messages.values()].sort((a, b) => a.id - b.id);
        const deliveredThrough = ordered.findLast((message) => message.outgoing && message.delivered_at)?.id ?? 0;
        const readThrough = ordered.findLast((message) => message.outgoing && message.read_at)?.id ?? 0;
        const fingerprint = JSON.stringify(ordered);
        if (rendered !== fingerprint) {
            const oldLast = timeline.lastElementChild?.dataset.message;
            const existing = new Map([...timeline.children].map((node) => [Number(node.dataset.message), node]));
            let next = timeline.firstElementChild;
            for (const message of ordered) {
                let bubble = existing.get(message.id);
                if (!bubble) {
                    bubble = element('li', 'support-chat-message');
                    bubble.classList.toggle('is-outgoing', message.outgoing);
                    bubble.dataset.message = message.id;
                    if (message.automatic) bubble.append(element('p', 'support-chat-automatic', labels.automatic));
                    if (message.body) bubble.append(element('p', 'support-chat-message-body', message.body));
                    if (message.attachments?.length) bubble.append(messageAttachments(message.attachments));
                    const meta = element('div', 'support-chat-message-meta');
                    const time = element('time', '', dateTime.format(new Date(message.created_at)));
                    time.dateTime = message.created_at;
                    meta.append(time);
                    if (message.outgoing) meta.append(element('span', 'support-chat-receipt'));
                    bubble.append(meta);
                }

                if (message.outgoing) {
                    const receipt = message.id <= readThrough ? 'read' : message.id <= deliveredThrough ? 'delivered' : 'sent';
                    const mark = bubble.querySelector('.support-chat-receipt');
                    if (mark.dataset.receipt !== receipt) {
                        mark.dataset.receipt = receipt;
                        mark.classList.toggle('support-chat-receipt--read', receipt === 'read');
                        const icon = element('i', 'fas ' + (receipt === 'sent' ? 'fa-check' : 'fa-check-double'));
                        icon.setAttribute('aria-hidden', 'true');
                        mark.replaceChildren(icon, document.createTextNode(labels[receipt]));
                    }
                }
                if (bubble !== next) timeline.insertBefore(bubble, next);
                next = bubble.nextElementSibling;
            }
            while (next) {
                const stale = next;
                next = next.nextElementSibling;
                stale.remove();
            }
            const newest = ordered.at(-1);
            if (!prepend && oldLast && newest && newest.id > Number(oldLast) && !newest.outgoing) {
                find('[data-announcement]').textContent = labels.new_message;
            }
            rendered = fingerprint;
        }
        older.hidden = before === null;

        if (prepend) scroll.scrollTop = top + scroll.scrollHeight - height;
        else if (follow) scroll.scrollTop = scroll.scrollHeight;
    }

    function renderSelected(data) {
        const firstLoad = selected === null;
        const follow = firstLoad || scrollToEnd || atEnd();
        const latest = data.messages;
        const overlaps = latest.some((message) => messages.has(message.id));
        if (firstLoad || !overlaps) {
            messages = new Map();
            before = data.before;
        }
        for (const message of latest) messages.set(message.id, message);

        selected = data;
        subject.textContent = data.subject;
        const context = [data.requester, admin ? labels[data.closed ? 'closed' : 'open'] : null].filter(Boolean);
        feedback('[data-context]', context.join(' · '));
        if (status) {
            status.textContent = labels[data.closed ? 'reopen' : 'close'];
            status.hidden = false;
        }
        find('[data-closed-note]').hidden = !data.closed;
        composer.hidden = false;
        scroll.hidden = false;
        renderTimeline({ follow });
        scrollToEnd = false;
    }

    function canSync() {
        return !panel.hidden && !document.hidden && !halted;
    }

    async function sync({ restart = false } = {}) {
        if (!canSync()) return;
        if (Date.now() - lastActivity >= idleLimit) {
            feedback('[data-sync-error]', labels.paused);
            return;
        }
        if (poll && !restart) return;
        if (poll && restart) poll.abort();

        const current = new AbortController();
        poll = current;
        const { signal } = current;

        try {
            const data = await request('dados', {
                params: { page, conversation, q: search?.value.trim(), status: filter?.value },
                signal,
            });
            if (signal.aborted || !canSync()) return;

            if (presence) {
                const availability = data.online ? labels.online : labels.offline;
                if (presence.textContent !== availability) presence.textContent = availability;
                presence.classList.toggle('is-online', data.online);
            }
            renderInbox(data);
            if (data.selected) renderSelected(data.selected);
            feedback('[data-sync-error]');

            const delivered = data.conversations
                .filter((item) => item.delivery_through)
                .map((item) => ({ conversation: item.id, through: item.delivery_through }));
            const incoming = data.selected?.messages.findLast((message) => !message.outgoing && !message.read_at);
            const read = incoming && atEnd() && conversationVisible() ? { conversation, through: incoming.id } : null;
            if (delivered.length || read) {
                await request('confirmacoes', { method: 'POST', data: { delivered, read }, signal });
                if (read) refreshNotifications(true);
            }
        } catch (error) {
            if (!signal.aborted) feedback('[data-sync-error]', errorMessage(error, labels.sync_error));
        } finally {
            if (poll === current) poll = null;
        }
    }

    function setView(view, id = null) {
        const previous = root.dataset.view === 'new' ? 'new' : conversation;
        if (previous) {
            const draft = drafts.get(previous) ?? {};
            drafts.set(previous, { ...draft, body: body.value, subject: subjectField?.value, attachments });
        }

        root.dataset.view = view;
        conversation = id;
        selected = null;
        messages = new Map();
        before = null;
        rendered = '';
        timeline.replaceChildren();
        feedback('[data-action-error]');
        feedback('[data-context]');
        find('[data-closed-note]').hidden = true;
        const newThread = view === 'new';
        thread.hidden = !newThread && view !== 'thread';
        find('[data-welcome]').hidden = !thread.hidden;
        composer.hidden = !newThread;
        scroll.hidden = true;
        if (status) status.hidden = true;

        const draft = drafts.get(newThread ? 'new' : id);
        if (subjectField) {
            subjectField.closest('label').hidden = !newThread;
            subjectField.required = newThread;
            subjectField.value = newThread ? draft?.subject ?? '' : '';
        }
        body.value = draft?.body ?? '';
        attachments = draft?.attachments ?? [];
        renderFiles();
        subject.textContent = newThread ? labels.new : labels.loading;
        if (newThread) subjectField.focus();
        else if (view === 'thread') subject.focus();
        else find('.support-chat-inbox h2').focus();

        sync({ restart: true });
    }

    function toggleWidget() {
        panel.hidden = !panel.hidden;
        launcher.setAttribute('aria-expanded', String(!panel.hidden));
        if (panel.hidden) {
            poll?.abort();
            launcher.focus();
        } else {
            const target = root.dataset.view === 'choose' ? find('[data-welcome] h2')
                : root.dataset.view === 'list' ? find('.support-chat-inbox h2') : subject;
            target.focus();
            sync({ restart: true });
        }
    }

    async function loadOlder() {
        if (before === null || older.disabled) return;
        const id = conversation;
        older.disabled = true;
        try {
            const result = await request('conversas/' + id + '/historico', { params: { before } });
            if (id !== conversation) return;
            for (const message of result.messages) messages.set(message.id, message);
            before = result.before;
            renderTimeline({ prepend: true });
            if (older.hidden) scroll.focus({ preventScroll: true });
        } catch (error) {
            feedback('[data-action-error]', errorMessage(error, labels.action_error));
        } finally {
            older.disabled = false;
        }
    }

    async function changeStatus() {
        if (!selected || status.disabled) return;
        status.disabled = true;
        try {
            await request('conversas/' + selected.id + '/situacao', { method: 'PATCH', data: { closed: !selected.closed } });
            sync({ restart: true });
        } catch (error) {
            feedback('[data-action-error]', errorMessage(error, labels.action_error));
        } finally {
            status.disabled = false;
        }
    }

    composer.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (sending || halted) return;

        const creating = root.dataset.view === 'new';
        const key = creating ? 'new' : conversation;
        const data = { body: body.value.trim(), ...(creating ? { subject: subjectField.value.trim() } : {}) };
        if ((!data.body && !attachments.length) || (creating && !data.subject)) {
            (creating && !data.subject ? subjectField : body).value = '';
            composer.reportValidity();
            return;
        }

        const fingerprint = JSON.stringify([data, attachments.map(({ name, size, lastModified }) => [name, size, lastModified])]);
        const draft = drafts.get(key);
        data.request_id = draft?.fingerprint === fingerprint ? draft.requestId : crypto.randomUUID();
        drafts.set(key, { ...draft, fingerprint, requestId: data.request_id });

        sending = true;
        send.disabled = true;
        attach.disabled = true;
        body.readOnly = true;
        if (subjectField) subjectField.readOnly = true;
        feedback('[data-action-error]');
        try {
            const path = creating ? 'conversas' : 'conversas/' + key + '/mensagens';
            const payload = new FormData();
            for (const [name, value] of Object.entries(data)) payload.append(name, value);
            for (const file of attachments) payload.append('attachments[]', file);
            const result = await request(path, { method: 'POST', data: payload });
            body.value = '';
            if (subjectField) subjectField.value = '';
            attachments = [];
            renderFiles();
            drafts.delete(key);
            scrollToEnd = true;
            if (creating) {
                page = 1;
                setView('thread', result.id);
            } else {
                sync({ restart: true });
            }
            body.focus();
        } catch (error) {
            feedback('[data-action-error]', errorMessage(error, labels.action_error));
        } finally {
            sending = false;
            send.disabled = false;
            attach.disabled = false;
            body.readOnly = false;
            if (subjectField) subjectField.readOnly = false;
        }
    });

    fileInput.addEventListener('change', () => {
        const chosen = [...fileInput.files];
        fileInput.value = '';
        const combined = [...attachments, ...chosen];
        if (combined.length > Number(root.dataset.maxFiles)) {
            feedback('[data-action-error]', labels.files_limit);
        } else if (combined.reduce((total, file) => total + file.size, 0) > Number(root.dataset.maxBytes)) {
            feedback('[data-action-error]', labels.files_too_large);
        } else if (chosen.some((file) => !extensions.some((extension) => file.name.toLowerCase().endsWith(extension)))) {
            feedback('[data-action-error]', labels.file_type);
        } else {
            attachments = combined;
            renderFiles();
            feedback('[data-action-error]');
        }
        attach.focus();
    });

    root.addEventListener('click', (event) => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button.dataset.action === 'toggle') {
            toggleWidget();
            return;
        }
        if (sending) return;
        if (button.dataset.removeFile !== undefined) {
            attachments = attachments.filter((_, index) => index !== Number(button.dataset.removeFile));
            renderFiles();
            feedback('[data-action-error]');
            attach.focus();
            return;
        }
        if (button.dataset.conversation) {
            setView('thread', Number(button.dataset.conversation));
            return;
        }
        switch (button.dataset.action) {
            case 'attach': fileInput.click(); break;
            case 'list': setView('list'); break;
            case 'new': setView('new'); break;
            case 'older': loadOlder(); break;
            case 'status': changeStatus(); break;
            case 'previous-page': page--; sync({ restart: true }); break;
            case 'next-page': page++; sync({ restart: true }); break;
        }
    });

    search?.addEventListener('input', () => {
        clearTimeout(searchDelay);
        page = 1;
        searchDelay = setTimeout(() => sync({ restart: true }), 300);
    });
    filter?.addEventListener('change', () => {
        page = 1;
        sync({ restart: true });
    });

    root.addEventListener('keydown', (event) => {
        if (widget && !panel.hidden && event.key === 'Escape') {
            event.stopPropagation();
            toggleWidget();
        }
    });

    function activity() {
        const paused = Date.now() - lastActivity >= idleLimit;
        lastActivity = Date.now();
        if (paused) {
            sync();
            refreshNotifications();
        }
    }

    for (const event of ['pointerdown', 'keydown', 'input']) document.addEventListener(event, activity, { passive: true });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            poll?.abort();
            notificationRequest?.abort();
        }
        else {
            activity();
            refreshPresence();
            sync({ restart: true });
            refreshNotifications(true);
        }
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) refreshPresence();
        sync({ restart: true });
    });
    window.setInterval(sync, 5000);
    if (presenceUrl) window.setInterval(refreshPresence, 20000);
    window.jQuery?.('#alertsCenter').on('show.bs.modal', () => {
        alertsOpen = true;
        refreshNotifications(true);
    }).on('hidden.bs.modal', () => {
        alertsOpen = false;
    });
    window.setInterval(refreshNotifications, 20000);
    refreshNotifications();

    refreshPresence();
    if (root.dataset.initialConversation) setView('thread', Number(root.dataset.initialConversation));
    else sync();
})();
