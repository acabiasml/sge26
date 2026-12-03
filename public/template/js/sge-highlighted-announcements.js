(() => {
    const queue = Array.from(document.querySelectorAll('.sge-highlight-modal'));
    function updateUnread(id) {
        document.querySelectorAll('[data-alert-announcement], [data-home-announcement]').forEach(item => {
            if ((item.dataset.alertAnnouncement ?? item.dataset.homeAnnouncement) === id) item.remove();
        });
        const dashboardEmpty = document.querySelector('[data-home-announcements-empty]');
        if (dashboardEmpty) dashboardEmpty.hidden = Boolean(document.querySelector('[data-home-announcement]'));

        const baseCount = document.querySelector('[data-alerts-count]');
        const badge = document.querySelector('[data-alerts-badge]');
        if (!baseCount || !badge) return;
        const unread = Math.max(0, Number(baseCount.dataset.alertsCount) - 1);
        const total = Math.max(0, Number(badge.textContent) - 1);
        baseCount.dataset.alertsCount = unread;
        baseCount.textContent = total;
        badge.textContent = total;
        badge.hidden = total === 0;
        const empty = document.querySelector('[data-alerts-empty]');
        if (empty) empty.hidden = total !== 0;
    }
    function next() {
        const modal = queue.shift();
        if (!modal) return;
        const dialog = window.jQuery(modal);
        dialog.one('hidden.bs.modal', next);
        const button = modal.querySelector('[data-mark-seen]');
        button.addEventListener('click', async () => {
            button.disabled = true;
            modal.querySelector('[data-seen-error]').classList.add('d-none');
            try {
                const response = await fetch(button.dataset.markSeen, {
                    method: 'POST', credentials: 'same-origin',
                    headers: {'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content, 'Accept': 'application/json'}
                });
                if (!response.ok || response.redirected) throw new Error('save failed');
                updateUnread(modal.dataset.announcementId);
                dialog.modal('hide');
            } catch (_) {
                modal.querySelector('[data-seen-error]').classList.remove('d-none');
                button.disabled = false;
            }
        });
        dialog.modal('show');
    }
    window.jQuery(() => {
        const operationDialog = document.querySelector('.sge-operation-dialog[open]');
        if (operationDialog) operationDialog.addEventListener('close', next, {once: true});
        else next();
    });
})();
