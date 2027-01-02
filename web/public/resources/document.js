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

    var cotizacion = formulario.querySelector('[name="cotizacion"]');
    var orden = formulario.querySelector('[name="orden_trabajo"]');

    function buscar(tipo, q, lista, bodega) {
        return fetch('/api/buscar?tipo=' + tipo + '&q=' + encodeURIComponent(q) + '&lista=' + encodeURIComponent(lista || '1') + '&bodega=' + encodeURIComponent(bodega || '')
            + '&cotizacion=' + encodeURIComponent(cotizacion ? cotizacion.value : '')
            + '&orden_trabajo=' + encodeURIComponent(orden ? orden.value : ''), { credentials: 'same-origin' })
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

    function decimal(input) {
        var value = parseFloat(input.value) || 0;
        return Math.round((value + Number.EPSILON * value) * 100) / 100;
    }

    function totales() {
        var total = 0;
        var iva = 0;
        articulos.querySelectorAll('.registry').forEach(function (registro) {
            var cantidad = decimal(registro.querySelector('.f-qty'));
            var valor = parseFloat(registro.querySelector('.f-value').value) || 0;
            if (!registro.querySelector('.f-value').readOnly && valor !== Number(registro.dataset.precioCotizado)) {
                valor = decimal(registro.querySelector('.f-value'));
            }
            var desc = decimal(registro.querySelector('.f-disc'));
            var tarifa = parseFloat(registro.dataset.iva) || 0;
            var bruto = cantidad * valor;
            var base = Math.round(valor / (1 + tarifa / 100) * 10000) / 10000;
            var ivaLinea = tarifa > 0 ? Math.round((bruto - cantidad * base) * 1e6) / 1e6 : 0;
            var sub = bruto - desc;
            // The discount is typed with VAT: its part of the tax is taken off
            var descuentoBase = Math.min(cantidad * base, Math.max(desc - ivaLinea, Math.round(desc / (1 + tarifa / 100) * 10000) / 10000));
            ivaLinea = Math.max(0, ivaLinea - (desc - descuentoBase));
            if (registro.dataset.remissionBase !== undefined) {
                var baseRemision = cantidad * Number(registro.dataset.remissionBase);
                ivaLinea = Math.round(Number(registro.dataset.remissionVat) * cantidad * 1e6) / 1e6;
                desc = Math.round(Number(registro.dataset.remissionDiscount) * cantidad * 10000) / 10000;
                sub = baseRemision + ivaLinea - desc;
                registro.querySelector('.f-disc').value = desc > 0 ? Math.max(0, Math.round((bruto - sub) * 100) / 100) : 0;
            }
            iva += ivaLinea;
            total += sub;
            registro.querySelector('.f-sub').textContent = formato(sub);
            registro.querySelector('.f-vat').textContent = formato(tarifa);
        });
        document.getElementById('t-iva').textContent = formato(iva);
        document.getElementById('t-total').textContent = formato(Math.round((total + 1e-7) * 100) / 100);
    }

    var consultas = new WeakMap();

    function limpiarArticulo(registro) {
        delete registro.dataset.precioCotizado;
        registro.querySelector('.f-name').textContent = '';
        registro.querySelector('.f-stock').textContent = '';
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
        var bodega = registro.querySelector('.f-warehouse');
        var codigoBodega = bodega.value;
        if (codigoArticulo === '') {
            consultas.delete(registro);
            limpiarArticulo(registro);
            totales();
            return;
        }
        var consulta = {};
        consultas.set(registro, consulta);
        buscar('articulo', codigoArticulo, codigoLista, codigoBodega).then(function (resultados) {
            if (consultas.get(registro) !== consulta || codigo.value.trim() !== codigoArticulo || lista.value !== codigoLista || bodega.value !== codigoBodega) {
                return;
            }
            var c = resultados.find(function (x) { return x.codigo === codigoArticulo; });
            if (!c) {
                limpiarArticulo(registro);
                totales();
                return;
            }
            if (lista.disabled && c.lista !== undefined && c.lista !== lista.value) {
                lista.value = c.lista;
                if (lista.value === c.lista) {
                    llenar(registro, conservar);
                    return;
                }
            }
            var valor = registro.querySelector('.f-value');
            var desc = registro.querySelector('.f-disc');
            registro.querySelector('.f-name').textContent = c.nombre;
            registro.querySelector('.f-stock').textContent = c.existencia !== null && c.existencia <= 0
                ? 'Sin existencias en esta bodega.' : '';
            registro.dataset.iva = c.iva;
            if (c.precio_cotizado === undefined) {
                delete registro.dataset.precioCotizado;
            } else {
                registro.dataset.precioCotizado = c.precio_cotizado;
            }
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

    articulos.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Enter' || ev.target.tagName !== 'INPUT') {
            return;
        }
        ev.preventDefault();
        var registro = ev.target.closest('.registry');
        var input = registro.querySelector('.f-code');
        var q = input.value.trim();
        if (!document.getElementById('agregar') || q === '' || ev.repeat) {
            return;
        }
        if (ev.target !== input) {
            agregar();
            return;
        }
        var lista = registro.querySelector('.f-list').value;
        var bodega = registro.querySelector('.f-warehouse').value;
        buscar('articulo', q, lista, bodega).then(function (rows) {
            if (document.activeElement !== input || input.value.trim() !== q
                || registro.querySelector('.f-list').value !== lista || registro.querySelector('.f-warehouse').value !== bodega) {
                return;
            }
            var barcodes = rows.filter(function (item) { return item.coincide_barra; });
            var item = rows.find(function (candidate) { return candidate.codigo === q; });
            if (!item && barcodes.length === 1) {
                item = barcodes[0];
            }
            if (item) {
                if (input.value !== item.codigo) {
                    input.value = item.codigo;
                    llenar(registro, false);
                }
                registro.querySelector('.f-suggestions').hidden = true;
                agregar();
            } else {
                var matches = mostrarArticulos(registro, rows);
                if (rows.length) {
                    matches.focus();
                } else {
                    registro.querySelector('.f-stock').textContent = 'Código de artículo sin coincidencias.';
                }
            }
        });
    });

    articulos.addEventListener('click', function (ev) {
        if (ev.target.classList.contains('f-pick')) {
            var row = ev.target.closest('.registry');
            var select = row.querySelector('.f-matches');
            if (select.value !== '') {
                var code = row.querySelector('.f-code');
                code.value = select.value;
                row.querySelector('.f-suggestions').hidden = true;
                code.focus();
                llenar(row, false);
            } else {
                select.focus();
            }
            return;
        }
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

    function mostrarArticulos(registro, rows) {
        var select = registro.querySelector('.f-matches');
        sugerir(select, rows, 'codigo', function (item) {
            return item.codigo + ' · ' + item.nombre + ' · $' + formato(item.precio)
                + (item.existencia === null ? '' : ' · Existencia: ' + formato(item.existencia));
        });
        select.prepend(new Option('Seleccione un artículo', ''));
        select.value = '';
        registro.querySelector('.f-suggestions').hidden = rows.length === 0;
        return select;
    }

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
            var warehouse = registro.querySelector('.f-warehouse');
            var warehouseCode = warehouse.value;
            registro.querySelector('.f-suggestions').hidden = true;
            if (q.length >= 2) {
                buscar('articulo', q, listCode, warehouseCode).then(function (rows) {
                    if (registro.isConnected && input.value.trim() === q && priceList.value === listCode && warehouse.value === warehouseCode) {
                        mostrarArticulos(registro, rows);
                    }
                });
            }
        }
        totales();
    });

    articulos.addEventListener('change', function (ev) {
        var registro = ev.target.closest('.registry');
        if (ev.target.matches('.f-code, .f-list, .f-warehouse')) {
            if (!ev.target.classList.contains('f-code') && registro.querySelector('.f-matches')) {
                registro.querySelector('.f-suggestions').hidden = true;
            }
            llenar(registro, ev.target.classList.contains('f-warehouse'));
        }
    });

    document.getElementById('tercero').addEventListener('input', function (ev) {
        var q = ev.target.value.trim();
        if (q.length >= 2) {
            buscar('tercero', q).then(function (r) {
                if (ev.target.value.trim() !== q) { return; }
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
                if (terceroCampo.value.trim() !== q) { return; }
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
