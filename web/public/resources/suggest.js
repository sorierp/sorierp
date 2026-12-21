/* SORI: suggestions by name for third party and item fields. The server checks everything again. */
/* FILE: public/resources/suggest.js */

(function () {
    function search(type, q) {
        return fetch('/api/buscar?tipo=' + type + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : []; })
            .catch(function () { return []; });
    }

    var requests = new WeakMap();
    function suggest(input, listId, type, value, label) {
        input.addEventListener('focus', function () {
            var list = document.getElementById(listId);
            requests.delete(list);
            list.innerHTML = '';
        });
        input.addEventListener('input', function () {
            var q = input.value.trim();
            var list = document.getElementById(listId);
            list.innerHTML = '';
            var request = {};
            requests.set(list, request);
            if (q.length < 2) {
                return;
            }
            search(type, q).then(function (rows) {
                if (requests.get(list) !== request || input.value.trim() !== q) {
                    return;
                }
                rows.forEach(function (row) {
                    var o = document.createElement('option');
                    o.value = row[value];
                    o.label = row[label];
                    o.textContent = row[label];
                    list.appendChild(o);
                });
            });
        });
    }

    document.querySelectorAll('input[list="lista-tercero"]').forEach(function (input) {
        suggest(input, 'lista-tercero', 'tercero', 'nit', 'nombre');
    });
    document.querySelectorAll('input.f-code').forEach(function (input) {
        suggest(input, 'lista-articulo', 'articulo', 'codigo', 'nombre');
    });
})();
