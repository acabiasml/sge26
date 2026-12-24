(() => {
    const root = document.querySelector('[data-technical-class]');
    if (!root) return;
    const get = selector => root.querySelector(selector);
    const all = selector => [...root.querySelectorAll(selector)];
    const progress = get('[data-progress]');
    const items = all('[data-item]');
    const search = get('[data-search]');
    const filter = get('[data-filter]');
    const register = get('[data-register]');
    const shared = get('[data-shared]');
    const selectAll = get('[data-all]');
    const normalize = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const perPage = 5;
    let page = 0;
    function display() {
        const visible = items.filter(item => normalize(item.dataset.name).includes(normalize(search.value.trim()))
            && (!filter?.value || item.dataset.flags.split(' ').includes(filter.value)));
        const pages = Math.max(1, Math.ceil(visible.length / perPage));
        page = Math.min(page, pages - 1);
        const slice = visible.slice(page * perPage, (page + 1) * perPage);
        items.forEach(item => item.hidden = !slice.includes(item));
        get('[data-page]').textContent = visible.length ? `${page + 1} de ${pages} · ${visible.length} estudantes` : 'Nenhum resultado';
        get('[data-prev]').disabled = !page;
        get('[data-next]').disabled = page >= pages - 1;
    }
    if (search) {
        const saved = get('[data-updated-offer]');
        if (saved) page = Math.floor(items.indexOf(saved) / perPage);
        search.addEventListener('input', () => { page = 0; display(); });
        filter?.addEventListener('change', () => { page = 0; display(); });
        get('[data-prev]').onclick = () => { page--; display(); };
        get('[data-next]').onclick = () => { page++; display(); };
        display();
        if (saved) saved.scrollIntoView({block: 'center'});
    }
    if (register) {
        const available = () => all('[data-select]:not(:disabled)');
        const chosen = () => available().filter(box => box.checked);
        const label = register.textContent;
        const blocked = register.disabled;
        let busy = false;
        function update() {
            const count = chosen().length;
            selectAll.checked = count > 0 && count === available().length;
            selectAll.indeterminate = count > 0 && !selectAll.checked;
            register.textContent = label + ' (' + count + ')';
            register.disabled = busy || blocked || !count;
        }
        search.title = 'A busca mantém a seleção das outras páginas.';
        selectAll.onchange = () => { available().forEach(box => box.checked = selectAll.checked); update(); };
        available().forEach(box => box.onchange = update);
        update();
        register.onclick = () => {
            if (busy || !shared.reportValidity()) return;
            const boxes = chosen();
            for (const box of boxes) {
                if (box.form.querySelector(':invalid')) {
                    search.value = '';
                    page = Math.floor(items.indexOf(box.closest('[data-item]')) / perPage);
                    display();
                    box.form.querySelector('details').open = true;
                    box.form.reportValidity();
                    return;
                }
            }
            window.sgeConfirmAction(
                `Registrar ${boxes.length} documento(s) oficiais no livro, incluindo as demais páginas selecionadas? Cada registro concluído será mantido mesmo se outro falhar.`,
                () => sendBatch(boxes), register
            );
        };
        async function sendBatch(boxes) {
            if (busy) return;
            const requests = boxes.map(box => {
                const data = new FormData(shared);
                new FormData(box.form).forEach((value, key) => data.set(key, value));
                return { box, data };
            });
            busy = true;
            update();
            const inputs = all('form input,form select,[data-all]').filter(field => !field.disabled);
            inputs.forEach(field => field.disabled = true);
            let done = 0;
            const errors = [];
            for (const {box, data} of requests) {
                const result = box.form.querySelector('[data-result]');
                progress.textContent = 'Registrando ' + box.closest('[data-item]').dataset.name + '…';
                try {
                    const response = await fetch(box.form.action, {method: 'POST', body: data, headers: {'Accept':'application/json'}, redirect: 'error'});
                    const body = await response.json();
                    if (!response.ok || !body.entry) {
                        const message = Object.values(body.errors || {}).flat().join(' ');
                        throw new Error(message || 'Confira a sessão e atualize a turma.');
                    }
                    const link = document.createElement('a');
                    link.href = body.entry;
                    link.textContent = 'Registrado · abrir no livro';
                    result.replaceChildren(link);
                    box.checked = false;
                    box.form.dataset.done = 'true';
                    done++;
                } catch (error) {
                    result.textContent = error.message;
                    errors.push(box.closest('[data-item]').dataset.name);
                }
            }
            inputs.forEach(field => field.disabled = !!field.form?.dataset.done);
            progress.textContent = `${done} de ${boxes.length} registro(s) confirmados. ` +
                (errors.length ? 'Confira o resultado na ficha de ' + errors.join(', ') + '.' : 'Consulte os originais na etapa de impressão.');
            busy = false;
            update();
        }
        window.addEventListener('beforeunload', event => {
            if (busy) { event.preventDefault(); event.returnValue = ''; }
        });
    }
    let objectUrl;
    all('[data-print]').forEach(button => button.onclick = async () => {
        const links = all('[data-original="' + button.dataset.print + '"]');
        const open = get('[data-pdf]');
        open.hidden = true;
        all('[data-print]').forEach(b => b.disabled = true);
        try {
            const pdf = await PDFLib.PDFDocument.create();
            for (const [index, link] of links.entries()) {
                progress.textContent = `Preparando documento ${index + 1} de ${links.length}…`;
                const response = await fetch(link.href, {cache: 'no-store', redirect: 'error'});
                if (!response.ok || !response.headers.get('Content-Type')?.startsWith('application/pdf')) throw new Error();
                const original = await PDFLib.PDFDocument.load(await response.arrayBuffer());
                const pages = await pdf.copyPages(original, original.getPageIndices());
                pages.forEach(p => pdf.addPage(p));
                if (button.dataset.print === 'diploma' && pages.length % 2) pdf.addPage([pages[0].getWidth(), pages[0].getHeight()]);
            }
            if (objectUrl) URL.revokeObjectURL(objectUrl);
            objectUrl = URL.createObjectURL(new Blob([await pdf.save()], {type: 'application/pdf'}));
            open.href = objectUrl;
            open.hidden = false;
            progress.textContent = `${links.length} documentos · ${pdf.getPageCount()} páginas. ` +
                (button.dataset.print === 'diploma' ? 'Imprima frente e verso, virando na borda curta.' : 'Imprima em frente simples.');
            open.focus();
        } catch {
            progress.textContent = 'Não foi possível reunir todos os originais. Atualize a turma e confira os registros antes de imprimir.';
        } finally {
            all('[data-print]').forEach(b => b.disabled = !get('[data-original="' + b.dataset.print + '"]'));
        }
    });
})();
