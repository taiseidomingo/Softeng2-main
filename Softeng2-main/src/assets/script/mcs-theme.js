/* McSchedulEase shared theme behaviour
   - adds the phone menu button and backdrop for the sidebar drawer
   - wraps wide tables so they scroll sideways instead of stretching the page
   Pages work the same without this file; it only adds the phone menu. */
(function () {
    'use strict';

    function init() {
        var body = document.body;
        if (!body || !body.classList.contains('mcs-app')) return;

        var sidebar = document.querySelector('.sidebar');
        var topbar = document.querySelector('.topbar');

        if (sidebar && topbar && !topbar.querySelector('.mcs-menu-btn')) {
            if (!sidebar.id) sidebar.id = 'mcs-sidebar';

            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'mcs-menu-btn';
            btn.setAttribute('aria-label', 'Open menu');
            btn.setAttribute('aria-controls', sidebar.id);
            btn.setAttribute('aria-expanded', 'false');
            btn.innerHTML =
                '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" ' +
                'stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>';

            var title = topbar.querySelector('.topbar-title');
            if (title) {
                title.insertBefore(btn, title.firstChild);
            } else {
                topbar.insertBefore(btn, topbar.firstChild);
            }

            var backdrop = document.createElement('div');
            backdrop.className = 'mcs-backdrop';
            body.appendChild(backdrop);

            var setOpen = function (open) {
                body.classList.toggle('mcs-nav-open', open);
                btn.setAttribute('aria-expanded', open ? 'true' : 'false');
                btn.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
                if (open) {
                    var first = sidebar.querySelector('a, button');
                    if (first) first.focus({ preventScroll: true });
                }
            };

            btn.addEventListener('click', function () {
                setOpen(!body.classList.contains('mcs-nav-open'));
            });
            backdrop.addEventListener('click', function () { setOpen(false); });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && body.classList.contains('mcs-nav-open')) {
                    setOpen(false);
                    btn.focus();
                }
            });
            window.addEventListener('resize', function () {
                if (window.innerWidth >= 768) setOpen(false);
            });
        }

        // Let wide tables scroll inside their card on small screens.
        var tables = document.querySelectorAll('.content table, .main table');
        Array.prototype.forEach.call(tables, function (table) {
            var p = table.parentElement;
            while (p && p !== body) {
                var ox = window.getComputedStyle(p).overflowX;
                if (ox === 'auto' || ox === 'scroll') return;
                if (p.classList.contains('main')) break;
                p = p.parentElement;
            }
            var wrap = document.createElement('div');
            wrap.className = 'mcs-table-scroll';
            table.parentNode.insertBefore(wrap, table);
            wrap.appendChild(table);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
