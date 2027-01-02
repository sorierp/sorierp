// SORI work order form: adds concept rows and suggests concepts and customers while typing
// FILE: public/resources/order.js
(function () {
    var agregar = document.getElementById('agregar');
    var cuerpo = document.querySelector('#lineas tbody');
    var cliente = document.getElementById('tercero');
    var conceptos = document.getElementById('lista-concepto');
    var terceros = document.getElementById('lista-tercero');
    if (!agregar || !cuerpo) {
        return;
    }

    function buscar(tipo, q) {
        return fetch('/api/buscar?tipo=' + tipo + '&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : []; })
            .catch(function () { return []; });
    }

    function sugerir(lista, filas, valor) {
        lista.innerHTML = '';
        filas.forEach(function (fila) {
            var opcion = document.createElement('option');
            opcion.value = fila[valor];
            opcion.textContent = fila.nombre;
            lista.appendChild(opcion);
        });
    }

    agregar.addEventListener('click', function () {
        var fila = cuerpo.lastElementChild.cloneNode(true);
        fila.querySelectorAll('input').forEach(function (campo) {
            campo.value = campo.name === 'descuento[]' ? '0' : '';
        });
        cuerpo.appendChild(fila);
    });

    cuerpo.addEventListener('input', function (ev) {
        var q = ev.target.value.trim();
        if (ev.target.name === 'concepto[]' && q.length >= 2) {
            buscar('articulo', q).then(function (r) {
                if (ev.target.value.trim() !== q || document.activeElement !== ev.target) { return; }
                sugerir(conceptos, r, 'codigo');
            });
        }
    });

    // Another concept brings its own list price; one typed while it loads stays if the item allows it
    cuerpo.addEventListener('change', function (ev) {
        if (ev.target.name !== 'concepto[]') {
            return;
        }
        var fila = ev.target.closest('tr');
        var valor = fila.querySelector('[name="valor[]"]');
        var cantidad = fila.querySelector('[name="cantidad[]"]');
        var codigo = ev.target.value.trim();
        valor.value = '';
        fila.querySelector('[name="descuento[]"]').value = '0';
        if (codigo !== '') {
            buscar('articulo', codigo).then(function (resultados) {
                if (ev.target.value.trim() !== codigo) { return; }
                var articulo = resultados.find(function (x) { return x.codigo === codigo; });
                if (articulo && (!articulo.precio_libre || valor.value === '')) {
                    valor.value = articulo.precio;
                }
            });
        }
        if (cantidad.value === '') {
            cantidad.value = '1';
        }
    });

    // A technician brings the usual percentage, which can be changed for this order
    document.getElementById('tecnico').addEventListener('change', function () {
        var elegido = this.options[this.selectedIndex];
        document.getElementById('porcentaje-tecnico').value = elegido.getAttribute('data-percent') || '';
    });

    cliente.addEventListener('input', function () {
        var q = cliente.value.trim();
        if (q.length >= 2) {
            buscar('tercero', q).then(function (r) { if (cliente.value.trim() === q) { sugerir(terceros, r, 'nit'); } });
        }
    });
})();
