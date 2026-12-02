/* SORI: ayuda a llenar los formularios de cotización y factura. El servidor verifica y calcula todo de nuevo. */
/* FILE: publico/recursos/documento.js */

(function () {
    var formulario = document.getElementById('documento');
    if (!formulario) {
        return;
    }
    var articulos = document.getElementById('articulos');
    var plantilla = document.getElementById('registro');
    var idioma = 'es-CO';

    function formato(n) {
        return n.toLocaleString(idioma, { maximumFractionDigits: 2 });
    }

    function buscar(tipo, q, lista) {
        return fetch('/api/buscar?tipo=' + tipo + '&q=' + encodeURIComponent(q) + '&lista=' + encodeURIComponent(lista || '1'), { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : []; })
            .catch(function () { return []; });
    }

    // Llena una lista de sugerencias para un campo
    function sugerir(lista, filas, valor, etiqueta) {
        lista.innerHTML = '';
        filas.forEach(function (f) {
            var o = document.createElement('option');
            o.value = f[valor];
            o.label = f[etiqueta];
            lista.appendChild(o);
        });
    }

    function totales() {
        var total = 0;
        var iva = 0;
        articulos.querySelectorAll('.registro').forEach(function (registro) {
            var cantidad = parseFloat(registro.querySelector('.f-cantidad').value) || 0;
            var valor = parseFloat(registro.querySelector('.f-valor').value) || 0;
            var desc = parseFloat(registro.querySelector('.f-desc').value) || 0;
            var tarifa = parseFloat(registro.dataset.iva) || 0;
            var bruto = cantidad * valor;
            var sub = bruto - desc;
            iva += bruto - bruto / (1 + tarifa / 100);
            total += sub;
            registro.querySelector('.f-sub').textContent = formato(sub);
            registro.querySelector('.f-iva').textContent = formato(tarifa);
        });
        document.getElementById('t-iva').textContent = formato(iva);
        document.getElementById('t-total').textContent = formato(Math.round(total));
    }

    // Carga el artículo de una fila. Si la fila vuelve de un guardado rechazado, se conservan los valores digitados.
    function llenar(registro, conservar) {
        var codigoArticulo = registro.querySelector('.f-codigo').value.trim();
        if (codigoArticulo === '') {
            return;
        }
        buscar('articulo', codigoArticulo, registro.querySelector('.f-lista').value).then(function (resultados) {
            var c = resultados.filter(function (x) { return x.codigo === codigoArticulo; })[0];
            var valor = registro.querySelector('.f-valor');
            var desc = registro.querySelector('.f-desc');
            if (!c) {
                registro.querySelector('.f-nombre').textContent = '';
                registro.dataset.iva = '0';
                valor.readOnly = true;
                desc.readOnly = true;
                totales();
                return;
            }
            registro.querySelector('.f-nombre').textContent = c.nombre;
            registro.dataset.iva = c.iva;
            valor.readOnly = !c.precio_libre;
            desc.readOnly = !c.descuento_libre;
            if (!conservar || !c.precio_libre || valor.value === '') {
                valor.value = c.precio;
            }
            if (!c.descuento_libre) {
                desc.value = '0';
            }
            totales();
        });
    }

    function agregar() {
        var registro = plantilla.content.firstElementChild.cloneNode(true);
        articulos.appendChild(registro);
        registro.querySelector('.f-codigo').focus();
    }

    document.getElementById('agregar').addEventListener('click', agregar);

    articulos.addEventListener('click', function (ev) {
        if (!ev.target.classList.contains('f-quitar')) {
            return;
        }
        if (articulos.querySelectorAll('.registro').length > 1) {
            ev.target.closest('.registro').remove();
            totales();
        }
    });

    articulos.addEventListener('input', function (ev) {
        if (ev.target.classList.contains('f-codigo')) {
            var q = ev.target.value.trim();
            if (q.length >= 2) {
                buscar('articulo', q).then(function (r) {
                    sugerir(document.getElementById('lista-articulo'), r, 'codigo', 'nombre');
                });
            }
        }
        totales();
    });

    articulos.addEventListener('change', function (ev) {
        if (ev.target.classList.contains('f-codigo') || ev.target.classList.contains('f-lista')) {
            llenar(ev.target.closest('.registro'), false);
        }
    });

    document.getElementById('tercero').addEventListener('input', function (ev) {
        var q = ev.target.value.trim();
        if (q.length >= 2) {
            buscar('tercero', q).then(function (r) {
                sugerir(document.getElementById('lista-tercero'), r, 'nit', 'nombre');
            });
        }
    });

    articulos.querySelectorAll('.registro').forEach(function (registro) {
        registro.dataset.iva = '0';
        llenar(registro, true);
    });
    totales();
})();
