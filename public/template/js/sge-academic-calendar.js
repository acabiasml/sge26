(() => {
    const calendar = document.querySelector('[data-calendar-state-url]');
    if (!calendar) return;

    const content = calendar.querySelector('[data-calendar-content]');
    const form = calendar.querySelector('[data-calendar-form]');
    const feedback = calendar.querySelector('[data-calendar-feedback]');
    const readonlyMessage = calendar.querySelector('[data-calendar-readonly]');
    const field = (name) => form.elements.namedItem(name);
    const schoolDayType = 'letivo';
    let revision;
    let refreshRequest;
    let saving = false;
    let sessionExpired = false;
    let manuallySetCount = false;
    let syncError = false;

    const showFeedback = (message, error = false) => {
        feedback.textContent = message;
        feedback.classList.toggle('text-danger', error);
    };

    const stopForExpiredSession = () => {
        sessionExpired = true;
        form.querySelector('[type="submit"]').disabled = true;
        showFeedback(calendar.dataset.calendarSessionError, true);
    };

    const render = (state) => {
        const active = document.activeElement;
        const focusedDay = active?.dataset.calendarDay;
        const focusedGroup = active?.closest('[data-calendar-group]')?.dataset.calendarGroup;
        const openGroup = content.querySelector('[data-calendar-group][open]');
        const listScroll = openGroup?.querySelector('ul')?.scrollTop;
        const gridScroll = [...content.querySelectorAll('.sge-calendar-month')].map((month) => month.scrollLeft);

        content.innerHTML = state.html;
        if (openGroup) {
            const group = content.querySelector(`[data-calendar-group="${openGroup.dataset.calendarGroup}"]`);
            if (group) {
                group.open = true;
                if (group.querySelector('ul')) group.querySelector('ul').scrollTop = listScroll;
            }
        }
        content.querySelectorAll('.sge-calendar-month').forEach((month, index) => {
            month.scrollLeft = gridScroll[index] ?? 0;
        });
        if (focusedDay) content.querySelector(`[data-calendar-day="${focusedDay}"]`)?.focus({preventScroll: true});
        if (focusedGroup) content.querySelector(`[data-calendar-group="${focusedGroup}"] > summary`)?.focus({preventScroll: true});

        form.hidden = !state.can_edit;
        readonlyMessage.hidden = state.can_edit;
        document.querySelectorAll('[data-calendar-day-count]').forEach((element) => {
            element.textContent = state.day_count;
        });
        document.querySelectorAll('[data-calendar-school-day-count]').forEach((element) => {
            element.textContent = state.school_day_count;
        });
    };

    const refresh = async () => {
        if (saving || refreshRequest || sessionExpired || document.hidden || calendar.hidden) return;

        const controller = new AbortController();
        refreshRequest = controller;
        try {
            const headers = {Accept: 'application/json'};
            if (revision) headers['If-None-Match'] = revision;
            const response = await fetch(calendar.dataset.calendarStateUrl, {
                headers,
                cache: 'no-store',
                signal: controller.signal,
            });
            if (controller.signal.aborted) return;
            if (response.status === 401 || response.status === 403 || response.redirected) {
                stopForExpiredSession();
                return;
            }
            if (response.status !== 304) {
                if (!response.ok) throw new Error();
                const state = await response.json();
                if (controller.signal.aborted) return;
                render(state);
                revision = response.headers.get('ETag');
            }
            if (syncError) showFeedback('');
            syncError = false;
        } catch (error) {
            if (error.name !== 'AbortError' && !syncError) {
                syncError = true;
                showFeedback(calendar.dataset.calendarSyncError, true);
            }
        } finally {
            if (refreshRequest === controller) refreshRequest = null;
        }
    };

    const count = field('counts_as_school_day');
    count.addEventListener('change', () => { manuallySetCount = true; });
    field('type').addEventListener('change', () => {
        if (!manuallySetCount) count.checked = field('type').value === schoolDayType;
    });

    content.addEventListener('click', (event) => {
        const day = event.target.closest('[data-calendar-day]');
        if (!day || form.hidden || saving || sessionExpired) return;

        field('date').value = day.dataset.calendarDay;
        field('date_end').value = '';
        field('type').value = day.dataset.calendarType || (day.dataset.calendarWeekend === '1' ? 'fim_de_semana' : schoolDayType);
        count.checked = day.dataset.calendarCountsAsSchoolDay === '1';
        field('title').value = day.dataset.calendarDayTitle;
        manuallySetCount = Boolean(day.dataset.calendarType);
        form.scrollIntoView({block: 'nearest', behavior: 'instant'});
        field('type').focus({preventScroll: true});
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (saving || sessionExpired) return;

        const submit = form.querySelector('[type="submit"]');
        const values = new FormData(form);
        refreshRequest?.abort();
        refreshRequest = null;
        saving = true;
        syncError = false;
        form.setAttribute('aria-busy', 'true');
        submit.disabled = true;
        showFeedback('');
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: values,
                headers: {Accept: 'application/json'},
            });
            if (response.status === 401 || response.status === 419 || response.redirected) {
                stopForExpiredSession();
                return;
            }

            const result = await response.json();
            if (response.ok) {
                showFeedback(result.message);
            } else {
                showFeedback(Object.values(result.errors || {}).flat().join(' ') || calendar.dataset.calendarSaveError, true);
            }
        } catch {
            showFeedback(calendar.dataset.calendarSaveError, true);
        } finally {
            saving = false;
            form.removeAttribute('aria-busy');
            submit.disabled = sessionExpired;
            refresh();
        }
    }, true);

    window.setInterval(refresh, 2500);
    document.addEventListener('visibilitychange', refresh);
    new MutationObserver(refresh).observe(calendar, {attributes: true, attributeFilter: ['hidden']});
    refresh();
})();
