/* SORI: helps fill the quote and invoice forms. The server checks and computes everything again. */
/* FILE: public/resources/document.js */

(function () {
    var formulario = document.getElementById('documento');
    if (!formulario) {
        return;
    }
    var enviado = false;
    formulario.addEventListener('submit', function (ev) {
        if (enviado) {
            ev.preventDefault();
            return;
        }
        enviado = true;
    });
    window.addEventListener('pageshow', function () {
        enviado = false;
    });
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
            o.label = typeof etiqueta === 'function' ? etiqueta(f) : f[etiqueta];
            o.textContent = o.label;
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
        document.getElementById('t-total').textContent = formato(Math.round(total * 100) / 100);
    }

    var consultas = new WeakMap();

    function limpiarArticulo(registro) {
        registro.querySelector('.f-name').textContent = '';
        registro.dataset.iva = '0';
        var valor = registro.querySelector('.f-value');
        var desc = registro.querySelector('.f-disc');
        valor.value = '';
        desc.value = '0';
        valor.readOnly = true;
        desc.readOnly = true;
    }

    // Keep typed values when the form comes back from a rejected save.
    function llenar(registro, conservar) {
        if (registro.dataset.remissionBase !== undefined) {
            return;
        }
        var codigo = registro.querySelector('.f-code');
        var lista = registro.querySelector('.f-list');
        var codigoArticulo = codigo.value.trim();
        var codigoLista = lista.value;
        if (codigoArticulo === '') {
            consultas.delete(registro);
            limpiarArticulo(registro);
            totales();
            return;
        }
        var consulta = {};
        consultas.set(registro, consulta);
        buscar('articulo', codigoArticulo, codigoLista).then(function (resultados) {
            if (consultas.get(registro) !== consulta || codigo.value.trim() !== codigoArticulo || lista.value !== codigoLista) {
                return;
            }
            var c = resultados.find(function (x) { return x.codigo === codigoArticulo; });
            if (!c) {
                limpiarArticulo(registro);
                totales();
                return;
            }
            var valor = registro.querySelector('.f-value');
            var desc = registro.querySelector('.f-disc');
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
        var registro = ev.target.closest('.registry');
        if (articulos.querySelectorAll('.registry').length > 1) {
            registro.remove();
            totales();
        } else if (plantilla) {
            registro.replaceWith(plantilla.content.firstElementChild.cloneNode(true));
            totales();
            articulos.querySelector('.f-code').focus();
        }
    });

    articulos.addEventListener('input', function (ev) {
        if (ev.target.classList.contains('f-code')) {
            var input = ev.target;
            var q = input.value.trim();
            var registro = input.closest('.registry');
            if (registro.dataset.remissionBase !== undefined) {
                return;
            }
            consultas.delete(registro);
            limpiarArticulo(registro);
            var priceList = registro.querySelector('.f-list');
            var listCode = priceList.value;
            var options = document.getElementById('lista-articulo');
            options.innerHTML = '';
            if (q.length >= 2) {
                buscar('articulo', q, listCode).then(function (rows) {
                    if (document.activeElement !== input || input.value.trim() !== q || priceList.value !== listCode) {
                        return;
                    }
                    sugerir(options, rows, 'codigo', function (item) {
                        return item.precio > 0 ? item.nombre + ' · $' + formato(item.precio) : item.nombre;
                    });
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

    var consumidor = document.getElementById('consumidor-final');
    if (consumidor) {
        var terceroCampo = document.getElementById('tercero');
        var aviso = document.getElementById('tercero-aviso');
        var usarConsumidor = function () {
            terceroCampo.value = consumidor.dataset.nit;
            aviso.hidden = true;
        };
        consumidor.addEventListener('click', usarConsumidor);
        document.getElementById('usar-consumidor').addEventListener('click', usarConsumidor);
        terceroCampo.addEventListener('change', function () {
            var q = terceroCampo.value.trim();
            aviso.hidden = true;
            if (q === '') {
                return;
            }
            buscar('tercero', q).then(function (r) {
                var existe = r.some(function (t) { return String(t.nit).trim() === q; });
                aviso.hidden = existe;
            });
        });
    }

    articulos.querySelectorAll('.registry').forEach(function (registro) {
        if (registro.dataset.remissionBase === undefined) {
            registro.dataset.iva = '0';
            llenar(registro, true);
        }
    });
    totales();
})();
