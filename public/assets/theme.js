/* Theme switcher: system (default) -> light -> dark. The choice is kept in localStorage;
   "system" means no data-theme attribute, so the CSS follows prefers-color-scheme. */
(function () {
    'use strict';
    var KEY = 'mathub-theme';
    var ORDER = ['system', 'light', 'dark'];
    var root = document.documentElement;

    function read() {
        try { var v = localStorage.getItem(KEY); return v === 'light' || v === 'dark' ? v : 'system'; } catch (e) { return 'system'; }
    }
    function apply(pref) {
        if (pref === 'system') { root.removeAttribute('data-theme'); } else { root.setAttribute('data-theme', pref); }
        root.setAttribute('data-theme-pref', pref);
        var buttons = document.querySelectorAll('[data-theme-toggle]');
        for (var i = 0; i < buttons.length; i++) {
            var b = buttons[i];
            var label = b.getAttribute('data-label-' + pref) || pref;
            b.setAttribute('aria-label', label);
            b.setAttribute('title', label);
            var text = b.querySelector('[data-theme-label]');
            if (text) { text.textContent = label; }
        }
    }

    apply(read());
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-theme-toggle]') : null;
        if (!btn) { return; }
        var next = ORDER[(ORDER.indexOf(read()) + 1) % ORDER.length];
        try { if (next === 'system') { localStorage.removeItem(KEY); } else { localStorage.setItem(KEY, next); } } catch (err) { /* private mode */ }
        apply(next);
    });
    window.addEventListener('storage', function (e) { if (e.key === KEY) { apply(read()); } });
})();
