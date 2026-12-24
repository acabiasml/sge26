(() => {
    const root = document.documentElement;
    root.setAttribute('data-sidebar-collapsed', '');

    document.addEventListener('DOMContentLoaded', () => {
        const toggle = document.getElementById('sidebarToggleControl');
        const brand = document.getElementById('sidebarBrandLink');
        const close = document.getElementById('sidebarCloseControl');
        const sidebar = document.getElementById('accordionSidebar');
        const menuItems = sidebar?.querySelector('.sge-sidebar-items');
        const content = document.getElementById('content-wrapper');
        const backdrop = document.querySelector('.sge-sidebar-backdrop');
        if (!toggle || !brand || !menuItems) return;

        const desktop = window.matchMedia('(min-width: 992px)');
        let mobileOpen = false;
        let pointerInside = false;
        let keyboardInside = false;
        let touchOpen = false;
        let hoverTimer;
        const cancelHover = () => {
            window.clearTimeout(hoverTimer);
            hoverTimer = undefined;
        };
        const submenus = Array.from(sidebar.querySelectorAll('[data-toggle="collapse"][data-target]'))
            .map((control) => ({ control, panel: document.querySelector(control.dataset.target) }))
            .filter(({ panel }) => panel);
        submenus.forEach(({ control, panel }) => {
            control.addEventListener('keydown', (event) => {
                if (event.key !== ' ') return;
                event.preventDefault();
                control.click();
            });
            window.jQuery?.(panel).on('shown.bs.collapse', () => {
                const overflow = panel.getBoundingClientRect().bottom - menuItems.getBoundingClientRect().bottom;
                const above = control.getBoundingClientRect().top - menuItems.getBoundingClientRect().top;
                if (overflow > 0 && above > 0) menuItems.scrollTop += Math.min(overflow + 8, above);
            });
        });
        sidebar.querySelectorAll('a[href]').forEach((link) => {
            if (!link.hasAttribute('aria-label')) {
                link.setAttribute('aria-label', link.textContent.replace(/\s+/g, ' ').trim());
            }
        });
        const search = sidebar.querySelector('#sidebarSearch');
        const results = sidebar.querySelector('#sidebarResults');
        const empty = sidebar.querySelector('.sge-search-empty');
        const links = sidebar.querySelector('.sge-sidebar-links');
        const normalize = (value) => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
        const destinations = new Map();
        links?.querySelectorAll('[data-menu-terms]').forEach((link) => {
            destinations.set(link.href, {
                link,
                terms: normalize(link.textContent + ' ' + link.dataset.menuTerms),
            });
        });
        const filterMenu = () => {
            const query = normalize(search.value.trim());
            links.hidden = !!query;
            results.replaceChildren();
            if (query) {
                const words = query.split(/\s+/);
                destinations.forEach(({ link, terms }) => {
                    if (!words.every((word) => terms.includes(word))) return;
                    const row = document.createElement('div');
                    row.className = 'nav-item';
                    const match = link.cloneNode(true);
                    match.className = 'nav-link';
                    row.append(match);
                    results.append(row);
                });
            }
            results.hidden = !results.childElementCount;
            empty.hidden = !query || !results.hidden;
            menuItems.scrollTop = 0;
        };
        if (search) {
            search.parentElement.hidden = false;
            search.addEventListener('input', filterMenu);
            search.addEventListener('keydown', (event) => {
                if (event.key === 'ArrowDown' || (event.key === 'Enter' && results.childElementCount === 1)) {
                    event.preventDefault();
                    const first = results.querySelector('a');
                    if (event.key === 'Enter') first?.click();
                    else first?.focus();
                }
            });
        }
        const render = ({ focusMenu = false, restoreFocus = false } = {}) => {
            const open = desktop.matches ? pointerInside || keyboardInside || touchOpen : mobileOpen;
            const hadMenuFocus = sidebar.contains(document.activeElement);
            content?.removeAttribute('inert');
            if (restoreFocus || (!desktop.matches && !open && hadMenuFocus)) {
                const focusTarget = desktop.matches ? brand : toggle;
                focusTarget.focus({ preventScroll: true });
            }
            if (!open && search?.value) {
                search.value = '';
                filterMenu();
            }
            root.toggleAttribute('data-sidebar-expanded', desktop.matches && open);
            document.body.classList.toggle('sge-mobile-menu-open', !desktop.matches && open);
            sidebar.toggleAttribute('inert', !desktop.matches && !open);
            sidebar.setAttribute('aria-hidden', String(!desktop.matches && !open));
            submenus.forEach(({ control, panel }) => {
                const compact = desktop.matches && !open;
                panel.toggleAttribute('inert', compact);
                if (compact) panel.setAttribute('aria-hidden', 'true');
                else panel.removeAttribute('aria-hidden');
                const expanded = panel.classList.contains('show')
                    || (panel.classList.contains('collapsing') && control.getAttribute('aria-expanded') === 'true');
                control.setAttribute('aria-expanded', String(!compact && expanded));
            });
            toggle.setAttribute('aria-expanded', String(!desktop.matches && open));
            if (backdrop) backdrop.hidden = desktop.matches || !open;
            if (!desktop.matches && open) {
                if (focusMenu) brand.focus();
                content?.setAttribute('inert', '');
            }
        };
        const closeMenu = ({ restoreFocus = true } = {}) => {
            cancelHover();
            if (desktop.matches) {
                pointerInside = false;
                keyboardInside = false;
                touchOpen = false;
            } else {
                mobileOpen = false;
            }
            render({ restoreFocus });
        };
        toggle.addEventListener('click', () => {
            if (desktop.matches) return;
            mobileOpen = true;
            render({ focusMenu: true });
        });
        close?.addEventListener('click', closeMenu);
        backdrop?.addEventListener('click', closeMenu);
        document.addEventListener('pointerdown', (event) => {
            if (touchOpen && !sidebar.contains(event.target)) {
                closeMenu({ restoreFocus: false });
            } else if (desktop.matches && event.pointerType === 'touch' && menuItems.contains(event.target)) {
                touchOpen = true;
                render();
            }
        });
        sidebar.addEventListener('pointerenter', (event) => {
            if (desktop.matches && pointerInside && event.pointerType !== 'touch') cancelHover();
        });
        menuItems.addEventListener('pointerenter', (event) => {
            if (!desktop.matches || event.pointerType === 'touch') return;
            cancelHover();
            const reveal = () => {
                pointerInside = true;
                render();
            };
            if (root.hasAttribute('data-sidebar-expanded')) reveal();
            else hoverTimer = window.setTimeout(reveal, 180);
        });
        sidebar.addEventListener('pointerleave', (event) => {
            if (!desktop.matches || event.pointerType === 'touch') return;
            cancelHover();
            hoverTimer = window.setTimeout(() => {
                pointerInside = false;
                render();
            }, 120);
        });
        sidebar.addEventListener('focusin', (event) => {
            if (!desktop.matches || event.target === brand) return;
            keyboardInside = event.target.matches(':focus-visible');
            render();
        });
        sidebar.addEventListener('focusout', (event) => {
            if (sidebar.contains(event.relatedTarget)) return;
            keyboardInside = false;
            render();
        });
        sidebar.addEventListener('click', (event) => {
            const link = event.target.closest('a[href]');
            if (!desktop.matches && link && !link.getAttribute('href').startsWith('#')) closeMenu();
        });
        const viewportChanged = () => {
            cancelHover();
            mobileOpen = false;
            pointerInside = false;
            keyboardInside = desktop.matches && menuItems.contains(document.activeElement) && document.activeElement.matches(':focus-visible');
            touchOpen = false;
            sidebar.classList.remove('toggled');
            document.body.classList.remove('sidebar-toggled');
            render();
        };
        if (desktop.addEventListener) desktop.addEventListener('change', viewportChanged);
        else desktop.addListener(viewportChanged);

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && search?.value && sidebar.contains(event.target)) {
                event.preventDefault();
                search.value = '';
                filterMenu();
                search.focus();
                return;
            }
            if (event.key === 'Escape') cancelHover();
            if (event.key === 'Escape' && (desktop.matches
                ? root.hasAttribute('data-sidebar-expanded')
                : mobileOpen)) {
                event.preventDefault();
                closeMenu({ restoreFocus: !desktop.matches || sidebar.contains(document.activeElement) });
            } else if (!desktop.matches && mobileOpen && event.key === 'Tab') {
                const items = Array.from(sidebar.querySelectorAll('a[href], input, button:not([disabled]), [tabindex="0"]'))
                    .filter((item) => item.getClientRects().length > 0);
                const first = items[0];
                const last = items[items.length - 1];
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last?.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first?.focus();
                }
            }
        });
        render();
    });
})();
