/* SORI: shows matches while typing in the global search bar. Enter still opens the full results page. */
/* FILE: public/resources/search_bar.js */

document.querySelectorAll('input[data-suggest]').forEach(function (input) {
    // The page can load this script twice: each field is set up once
    if (input.dataset.ready) {
        return;
    }
    input.dataset.ready = '1';
    var form = input.form;
    var url = input.dataset.suggest;
    form.style.position = 'relative';
    var box = document.createElement('div');
    box.className = 'suggest-box';
    box.hidden = true;
    form.appendChild(box);
    var timer = null;
    var asked = 0;

    // Closing also discards the answer that is still on its way
    function close() {
        asked++;
        box.hidden = true;
        box.textContent = '';
    }

    function show(groups) {
        box.textContent = '';
        var any = false;
        groups.forEach(function (group) {
            if (!group[1].length) {
                return;
            }
            any = true;
            var title = document.createElement('div');
            title.className = 'suggest-title';
            title.textContent = group[0];
            box.appendChild(title);
            group[1].forEach(function (item) {
                var a = document.createElement('a');
                a.href = item[2];
                a.textContent = item[0];
                var detail = document.createElement('span');
                detail.className = 'search-detail';
                detail.textContent = ' ' + item[1];
                a.appendChild(detail);
                box.appendChild(a);
            });
        });
        if (!any) {
            var none = document.createElement('div');
            none.className = 'suggest-title';
            none.textContent = 'Sin coincidencias. Pruebe con otra parte del nombre o del código.';
            box.appendChild(none);
        }
        box.hidden = false;
    }

    input.addEventListener('input', function () {
        var q = input.value.trim();
        clearTimeout(timer);
        var mine = ++asked;
        if (q.length < 2) {
            close();
            return;
        }
        timer = setTimeout(function () {
            if (mine !== asked) {
                return;
            }
            var request = url + (url.indexOf('?') === -1 ? '?' : '&') + 'q=' + encodeURIComponent(q);
            if (url.startsWith('/api/sugerir-lista?')) {
                request += '&filtros=' + encodeURIComponent(new URLSearchParams(new FormData(form)).toString());
            }
            fetch(request, { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : []; })
                .then(function (groups) {
                    if (mine === asked) {
                        show(groups);
                    }
                })
                .catch(function () { if (mine === asked) { close(); } });
        }, 200);
    });

    if (url.startsWith('/api/sugerir-lista?')) {
        ['input', 'change'].forEach(function (event) {
            form.addEventListener(event, function (ev) {
                if (ev.target !== input) {
                    close();
                }
            });
        });
    }

    input.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') {
            close();
        }
    });
    document.addEventListener('click', function (ev) {
        if (!form.contains(ev.target)) {
            close();
        }
    });
});
