(() => {
    'use strict';

    const dialog = document.getElementById('operation-alert-dialog');
    const title = dialog.querySelector('#operation-alert-title');
    const description = dialog.querySelector('#operation-alert-description');
    let source = null;

    const show = (alert) => {
        if (!alert.isConnected || dialog.open || alert.hidden) return;
        const content = alert.querySelector('[data-operation-alert-content]');
        // Links para campos são mais úteis no próprio formulário.
        if (typeof dialog.showModal !== 'function' || !content || content.querySelector('a[data-validation-field]')) {
            alert.focus();
            return;
        }
        const openModal = document.querySelector('.modal.show');
        if (openModal && window.jQuery) {
            window.jQuery(openModal).one('hidden.bs.modal', () => show(alert));
            return;
        }

        const copy = content.cloneNode(true);
        copy.removeAttribute('id');
        copy.querySelectorAll('[id]').forEach(element => element.removeAttribute('id'));
        description.replaceChildren(copy);
        title.textContent = alert.dataset.operationAlert;
        source = alert;
        dialog.showModal();
    };

    // Escape e o botão Fechar usam o comportamento do próprio diálogo.
    dialog.addEventListener('close', () => {
        source?.focus();
        source = null;
    });
    dialog.addEventListener('keydown', event => {
        if (event.key !== 'Tab') return;
        const controls = [...dialog.querySelectorAll('a[href], button:not([disabled])')]
            .filter(control => control.getClientRects().length);
        const boundary = event.shiftKey ? controls[0] : controls.at(-1);
        if (document.activeElement !== boundary) return;

        event.preventDefault();
        (event.shiftKey ? controls.at(-1) : controls[0]).focus();
    });
    document.addEventListener('beaba:show-operation-alert', event => {
        if (event.target.matches?.('[data-operation-alert]')) show(event.target);
    });

    const initialAlert = document.querySelector('[data-operation-alert]:not([hidden])');
    if (initialAlert) show(initialAlert);
})();
