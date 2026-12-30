document.addEventListener('DOMContentLoaded', () => {
    const shell = document.querySelector('#dashboard-shell');
    const sidebar = document.querySelector('#dashboard-sidebar');
    const toggle = document.querySelector('.dashboard-menu-toggle');
    const collapseToggle = document.querySelector('.dashboard-sidebar-collapse');

    if (!(shell instanceof HTMLElement) || !(sidebar instanceof HTMLElement) || !(toggle instanceof HTMLButtonElement)) {
        return;
    }

    if (collapseToggle instanceof HTMLButtonElement) {
        collapseToggle.addEventListener('click', () => {
            const isCollapsed = shell.classList.toggle('sidebar-collapsed');
            collapseToggle.setAttribute('aria-expanded', String(!isCollapsed));
            collapseToggle.setAttribute('aria-label', isCollapsed ? 'Perluas navigasi' : 'Ciutkan navigasi');
        });
    }

    const closeSidebar = () => {
        shell.classList.remove('sidebar-open');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-label', 'Buka navigasi');
    };

    toggle.addEventListener('click', () => {
        const isOpen = shell.classList.toggle('sidebar-open');
        toggle.setAttribute('aria-expanded', String(isOpen));
        toggle.setAttribute('aria-label', isOpen ? 'Tutup navigasi' : 'Buka navigasi');
    });

    const navigationLinks = sidebar.querySelectorAll('.dashboard-nav-link');
    navigationLinks.forEach((link) => {
        link.addEventListener('click', () => {
            navigationLinks.forEach((navigationLink) => navigationLink.classList.remove('active'));
            link.classList.add('active');
            closeSidebar();
        });
    });

    shell.addEventListener('click', (event) => {
        if (event.target === shell) {
            closeSidebar();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeSidebar();
        }
    });
});
