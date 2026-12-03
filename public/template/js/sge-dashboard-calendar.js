document.querySelectorAll('.sge-home .sge-home-month-switch a').forEach((link) => {
    function syncTeacherFilters() {
        const current = new URLSearchParams(window.location.search);
        const target = new URL(link.href);

        for (const filter of ['docente', 'unidade', 'acesso', 'teacher_access_page']) {
            if (current.has(filter)) {
                target.searchParams.set(filter, current.get(filter));
            } else {
                target.searchParams.delete(filter);
            }
        }

        link.href = target.href;
    }

    link.addEventListener('click', syncTeacherFilters);
    link.addEventListener('pointerdown', syncTeacherFilters);
});
