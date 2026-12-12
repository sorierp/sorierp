// SORI: light/dark switch. The browser remembers the choice; light is the default.
// FILE: public/resources/theme.js
(function () {
    var root = document.documentElement;
    function apply(theme) {
        if (theme === 'dark') { root.setAttribute('data-theme', 'dark'); } else { root.removeAttribute('data-theme'); }
        var button = document.getElementById('tema');
        if (button) { button.textContent = theme === 'dark' ? 'Fondo claro' : 'Fondo oscuro'; }
    }
    var saved = null;
    try { saved = localStorage.getItem('sori-tema'); } catch (e) { saved = null; }
    apply(saved === 'dark' ? 'dark' : 'light');
    document.addEventListener('DOMContentLoaded', function () {
        apply(root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light');
        var button = document.getElementById('tema');
        if (!button) { return; }
        button.addEventListener('click', function () {
            var next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
            try { localStorage.setItem('sori-tema', next); } catch (e) { /* the choice lasts only for this page */ }
            apply(next);
        });
    });
})();
