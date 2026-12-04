/* SORI: helps fill the quote and invoice forms. The server checks and computes everything again. */
/* FILE: public/resources/document.js */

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

    // Fill a suggestion list for a field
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
        articulos.querySelectorAll('.registry').forEach(function (registro) {
            var cantidad = parseFloat(registro.querySelector('.f-qty').value) || 0;
            var valor = parseFloat(registro.querySelector('.f-value').value) || 0;
            var desc = parseFloat(registro.querySelector('.f-disc').value) || 0;
            var tarifa = parseFloat(registro.dataset.iva) || 0;
            var bruto = cantidad * valor;
            var ivaLinea = bruto - bruto / (1 + tarifa / 100);
            if (registro.dataset.remissionBase !== undefined) {
                var baseRemision = cantidad * Number(registro.dataset.remissionBase);
                ivaLinea = Math.round(baseRemision * tarifa) / 100;
                bruto = baseRemision + ivaLinea;
                desc = Math.round(Number(registro.dataset.remissionDiscount) * cantidad * 100) / 100;
                registro.querySelector('.f-disc').value = desc;
            }
            var sub = bruto - desc;
            iva += ivaLinea;
            total += sub;
            registro.querySelector('.f-sub').textContent = formato(sub);
            registro.querySelector('.f-vat').textContent = formato(tarifa);
        });
        document.getElementById('t-iva').textContent = formato(iva);
        document.getElementById('t-total').textContent = formato(Math.round(total));
    }

    // Load the item of a row. If the row comes back from a rejected save, the typed values are kept.
    function llenar(registro, conservar) {
        var codigoArticulo = registro.querySelector('.f-code').value.trim();
        if (codigoArticulo === '') {
            return;
        }
        buscar('articulo', codigoArticulo, registro.querySelector('.f-list').value).then(function (resultados) {
            var c = resultados.filter(function (x) { return x.codigo === codigoArticulo; })[0];
            var valor = registro.querySelector('.f-value');
            var desc = registro.querySelector('.f-disc');
            if (!c) {
                registro.querySelector('.f-name').textContent = '';
                registro.dataset.iva = '0';
                valor.readOnly = true;
                desc.readOnly = true;
                totales();
                return;
            }
            registro.querySelector('.f-name').textContent = c.nombre;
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
        registro.querySelector('.f-code').focus();
    }

    document.getElementById('agregar')?.addEventListener('click', agregar);

    articulos.addEventListener('click', function (ev) {
        if (!ev.target.classList.contains('f-remove')) {
            return;
        }
        if (articulos.querySelectorAll('.registry').length > 1) {
            ev.target.closest('.registry').remove();
            totales();
        }
    });

    articulos.addEventListener('input', function (ev) {
        if (ev.target.classList.contains('f-code')) {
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
        if (ev.target.classList.contains('f-code') || ev.target.classList.contains('f-list')) {
            llenar(ev.target.closest('.registry'), false);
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

    articulos.querySelectorAll('.registry').forEach(function (registro) {
        if (registro.dataset.remissionBase === undefined) {
            registro.dataset.iva = '0';
            llenar(registro, true);
        }
    });
    totales();
})();
