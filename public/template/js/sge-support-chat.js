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
    const send = composer.querySelector('button[type="submit"]');
    const status = find('[data-action="status"]');
    const older = find('[data-action="older"]');
    const search = find('[data-search]');
    const filter = find('[data-filter]');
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
    let lastPresence = 0;
    let lastActivity = Date.now();
    let searchDelay;
    let scrollToEnd = false;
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
        const url = new URL(root.dataset.base + '/' + path);
        for (const [name, value] of Object.entries(params ?? {})) {
            if (value) url.searchParams.set(name, value);
        }

        const response = await fetch(url, {
            method,
            signal,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                ...(data ? {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                } : {}),
            },
            body: data ? JSON.stringify(data) : undefined,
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
        return error.message && error.status === 422 ? error.message : fallback;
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

    function renderTimeline({ prepend = false, follow = false } = {}) {
        const height = scroll.scrollHeight;
        const top = scroll.scrollTop;
        const ordered = [...messages.values()].sort((a, b) => a.id - b.id);
        const deliveredThrough = ordered.findLast((message) => message.outgoing && message.delivered_at)?.id ?? 0;
        const readThrough = ordered.findLast((message) => message.outgoing && message.read_at)?.id ?? 0;
        const fingerprint = JSON.stringify(ordered);
        if (rendered !== fingerprint) {
            const oldLast = timeline.lastElementChild?.dataset.message;
            timeline.replaceChildren(...ordered.map((message) => {
                const bubble = element('li', 'support-chat-message');
                bubble.classList.toggle('is-outgoing', message.outgoing);
                bubble.dataset.message = message.id;
                const meta = element('div', 'support-chat-message-meta');
                const time = element('time', '', dateTime.format(new Date(message.created_at)));
                time.dateTime = message.created_at;
                meta.append(time);

                if (message.outgoing) {
                    const receipt = message.id <= readThrough ? 'read' : message.id <= deliveredThrough ? 'delivered' : 'sent';
                    const mark = element('span', 'support-chat-receipt support-chat-receipt--' + receipt);
                    const icon = element('i', 'fas ' + (receipt === 'sent' ? 'fa-check' : 'fa-check-double'));
                    icon.setAttribute('aria-hidden', 'true');
                    mark.append(icon, document.createTextNode(labels[receipt]));
                    meta.append(mark);
                }
                bubble.append(element('p', 'support-chat-message-body', message.body), meta);
                return bubble;
            }));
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
            const read = incoming && atEnd() ? { conversation, through: incoming.id } : null;
            const reportPresence = admin && Date.now() - lastPresence >= 19000;
            if (delivered.length || read || reportPresence) {
                await request('confirmacoes', { method: 'POST', data: { delivered, read, presence: reportPresence }, signal });
                if (reportPresence) lastPresence = Date.now();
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
            drafts.set(previous, { ...draft, body: body.value, subject: subjectField?.value });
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
        if (!data.body || (creating && !data.subject)) {
            (data.body ? subjectField : body).value = '';
            composer.reportValidity();
            return;
        }

        const fingerprint = JSON.stringify(data);
        const draft = drafts.get(key);
        data.request_id = draft?.fingerprint === fingerprint ? draft.requestId : crypto.randomUUID();
        drafts.set(key, { ...draft, fingerprint, requestId: data.request_id });

        sending = true;
        send.disabled = true;
        body.readOnly = true;
        if (subjectField) subjectField.readOnly = true;
        feedback('[data-action-error]');
        try {
            const path = creating ? 'conversas' : 'conversas/' + key + '/mensagens';
            const result = await request(path, { method: 'POST', data });
            body.value = '';
            if (subjectField) subjectField.value = '';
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
            body.readOnly = false;
            if (subjectField) subjectField.readOnly = false;
        }
    });

    root.addEventListener('click', (event) => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button.dataset.action === 'toggle') {
            toggleWidget();
            return;
        }
        if (sending) return;
        if (button.dataset.conversation) {
            setView('thread', Number(button.dataset.conversation));
            return;
        }
        switch (button.dataset.action) {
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
        if (paused) sync();
    }

    for (const event of ['pointerdown', 'keydown', 'input']) document.addEventListener(event, activity, { passive: true });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) poll?.abort();
        else {
            activity();
            sync({ restart: true });
        }
    });
    window.addEventListener('pageshow', () => sync({ restart: true }));
    window.setInterval(sync, 5000);
    sync();
})();
