/* SORI: POS screen. Scan a barcode to add a line, set the payment sources and submit the sale. */
/* FILE: public/resources/pos.js */
// An open menu closes with a choice, with Escape, or when the user goes elsewhere
(function () {
    function shut(keep) {
        document.querySelectorAll('.pos-menu details[open]').forEach(function (menu) { if (menu !== keep) { menu.open = false; } });
    }
    document.addEventListener('click', function (e) { shut(e.target.closest('a') ? null : e.target.closest('.pos-menu details')); });
    document.addEventListener('focusin', function (e) { shut(e.target.closest('.pos-menu details')); });
    document.addEventListener('keydown', function (e) {
        var menu = document.querySelector('.pos-menu details[open]');
        if (e.key === 'Escape' && menu) { shut(null); menu.querySelector('summary').focus(); }
    });
}());
(function () {
    var form = document.getElementById('pos');
    if (!form) {
        return;
    }
    var sources = JSON.parse(form.getAttribute('data-sources'));
    var bar = document.getElementById('barra');
    var message = document.getElementById('mensaje');
    var body = document.getElementById('lineas');
    var lines = [];

    function money(v) {
        return v.toLocaleString('es-CO', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
    // Stock of the till's warehouse; a service or an item without stock records shows nothing
    function stockNote(box, stock) {
        if (stock === null || stock === undefined) { return; }
        var note = document.createElement('small');
        note.className = stock > 0 ? 'pos-stock' : 'pos-stock none';
        note.textContent = 'cant. ' + stock.toLocaleString('es-CO', { maximumFractionDigits: 2 });
        box.appendChild(note);
    }
    var lists = JSON.parse(form.getAttribute('data-lists'));
    var updates = [];

    function amount(l) {
        return l.cantidad * l.precio - l.descuento;
    }
    // Rounded as the server does: half a cent goes up
    function total() {
        return Math.round((lines.reduce(function (s, l) { return s + amount(l); }, 0) + 1e-7) * 100) / 100;
    }
    function totals() {
        updates.forEach(function (update) { update(); });
        document.getElementById('total').textContent = money(total());
        var first = document.querySelector('#pagos .pago-valor');
        if (first && document.querySelectorAll('#pagos .pago').length === 1) {
            var voucher = document.getElementById('valor-bono');
            first.value = String(Math.max(0, Math.round(total() * 100) - (voucher ? cents(voucher) : 0)) / 100);
        }
        change();
    }
    // A text box, so the on-screen keypad can type a decimal point; an unfinished value blocks the sale
    function typed(value, label, accepts, apply) {
        var input = document.createElement('input');
        input.type = 'text';
        input.inputMode = 'decimal';
        input.className = 'pos-typed pad-target';
        input.value = String(value());
        input.setAttribute('aria-label', label);
        var before = value();
        input.addEventListener('focus', function () { before = value(); });
        input.addEventListener('input', function () {
            var text = input.value.trim().replace(',', '.');
            var v = /^\d+(\.\d{0,2})?$/.test(text) ? parseFloat(text) : NaN;
            var good = !isNaN(v) && accepts(v);
            input.setAttribute('aria-invalid', good ? 'false' : 'true');
            if (good) { message.textContent = ''; apply(v); totals(); }
        });
        input.addEventListener('change', function () {
            if (input.getAttribute('aria-invalid') === 'true') {
                apply(before);
                totals();
                message.textContent = 'No se cambió el valor: escriba el número sin puntos de miles, por ejemplo 200000.';
            }
            input.value = String(value());
            input.setAttribute('aria-invalid', 'false');
        });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); bar.focus(); }
        });
        return input;
    }
    function changeList(l, select) {
        var list = select.value;
        message.textContent = '';
        lookup(l.codigo, list).then(function (item) {
            if (!item || (item.precio <= 0 && !item.precio_libre)) {
                message.textContent = l.nombre + ' no tiene precio en la lista ' + list + '.';
                select.value = l.lista;
                return;
            }
            l.lista = list;
            l.precio = item.precio;
            render();
        }).catch(function () {
            message.textContent = 'No se pudo consultar el precio.';
            select.value = l.lista;
        });
    }
    // The item with this exact code, priced with a list; null when it is no longer sold
    function lookup(code, list, table) {
        return fetch('/pos/buscar?q=' + encodeURIComponent(code) + '&lista=' + encodeURIComponent(list) + '&mesa=' + encodeURIComponent(table || ''), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) { return d.item && d.item.codigo === code ? d.item : null; });
    }
    function cell(row, text, cls) {
        var td = document.createElement('td');
        td.textContent = text;
        if (cls) { td.className = cls; }
        row.appendChild(td);
        return td;
    }
    function render() {
        body.textContent = '';
        updates = [];
        lines.forEach(function (l, i) {
            var tr = document.createElement('tr');
            var name = cell(tr, l.nombre);
            stockNote(name, l.existencia);
            var extras = document.createElement('div');
            extras.className = 'pos-extras';
            if (lists.length) {
                var select = document.createElement('select');
                select.setAttribute('aria-label', 'Lista de precios de ' + l.nombre);
                lists.forEach(function (code) {
                    var o = document.createElement('option');
                    o.value = code; o.textContent = 'Lista ' + code;
                    o.selected = code === l.lista;
                    select.appendChild(o);
                });
                select.addEventListener('change', function () { changeList(l, select); });
                extras.appendChild(select);
            }
            if (l.descuento_libre) {
                var label = document.createElement('label');
                label.textContent = 'Desc. $ ';
                label.appendChild(typed(function () { return l.descuento; }, 'Descuento de ' + l.nombre,
                    function (v) { return v <= l.cantidad * l.precio; }, function (v) { l.descuento = v; }));
                extras.appendChild(label);
            } else if (l.descuento) {
                var granted = document.createElement('span');
                granted.textContent = 'Desc. $ ' + l.descuento.toLocaleString('es-CO');
                extras.appendChild(granted);
            }
            if (extras.firstChild) { name.appendChild(extras); }
            var qty = cell(tr, '', 'num');
            var quantity = typed(function () { return l.cantidad; }, 'Cantidad de ' + l.nombre,
                function (v) { return v > 0; }, function (v) { l.cantidad = v; });
            [['−', -1], ['', 0], ['+', 1]].forEach(function (b) {
                if (b[1] === 0) { qty.appendChild(quantity); return; }
                var step = document.createElement('button');
                step.type = 'button';
                step.textContent = b[0];
                step.addEventListener('click', function () {
                    var next = Math.round((l.cantidad + b[1]) * 100) / 100;
                    if (next > 0) { l.cantidad = next; render(); }
                });
                qty.appendChild(step);
            });
            var price = cell(tr, l.precio_libre ? '' : money(l.precio), 'num');
            if (l.precio_libre) {
                price.appendChild(typed(function () { return l.precio; }, 'Precio de ' + l.nombre,
                    function () { return true; }, function (v) { l.precio = v; }));
            }
            var subtotal = cell(tr, '', 'num');
            var td = document.createElement('td');
            var quit = document.createElement('button');
            quit.type = 'button';
            quit.textContent = '✕';
            quit.addEventListener('click', function () { lines.splice(i, 1); render(); });
            td.appendChild(quit);
            tr.appendChild(td);
            var hidden = ['articulo', 'cantidad', 'valor', 'descuento', 'lista'].map(function (n) {
                var h = document.createElement('input');
                h.type = 'hidden'; h.name = n + '[]';
                td.appendChild(h);
                return h;
            });
            updates.push(function () {
                [l.codigo, l.cantidad, l.precio, l.descuento, l.lista].forEach(function (v, n) { hidden[n].value = String(v); });
                subtotal.textContent = money(amount(l));
            });
            body.appendChild(tr);
        });
        totals();
    }
    function addLine(item) {
        var found = lines.filter(function (l) { return l.codigo === item.codigo; })[0];
        if (found) {
            found.cantidad = Math.round((found.cantidad + 1) * 100) / 100;
        } else {
            lines.push({ codigo: item.codigo, nombre: item.nombre, precio: item.precio, existencia: item.existencia, cantidad: 1, descuento: 0,
                lista: form.getAttribute('data-list'), precio_libre: item.precio_libre, descuento_libre: item.descuento_libre });
        }
        render();
    }
    function addPayment(source) {
        var box = document.getElementById('pagos');
        var div = document.createElement('div');
        div.className = 'pago';
        var select = document.createElement('select');
        select.name = 'fuente[]';
        Object.keys(sources).forEach(function (k) {
            var o = document.createElement('option');
            o.value = k; o.textContent = sources[k];
            if (k === source) { o.selected = true; }
            select.appendChild(o);
        });
        var value = document.createElement('input');
        value.type = 'number'; value.name = 'valor_pago[]'; value.className = 'pago-valor pad-target'; value.min = '0'; value.step = 'any';
        value.addEventListener('input', change);
        select.addEventListener('change', change);
        div.appendChild(select);
        div.appendChild(value);
        box.appendChild(div);
        return value;
    }
    function cents(input) {
        var value = parseFloat(input.value) || 0;
        return Math.round((value + value * Number.EPSILON) * 100);
    }
    function cashValue() {
        var s = 0;
        document.querySelectorAll('#pagos .pago').forEach(function (d) {
            if (d.querySelector('select').value === 'contado') { s += cents(d.querySelector('.pago-valor')); }
        });
        return s;
    }
    function change() {
        var received = cents(document.getElementById('recibido'));
        var cash = cashValue();
        var tip = document.getElementById('propina');
        if (tip && document.getElementById('propina-fuente').value === 'contado') { cash += cents(tip); }
        document.getElementById('cambio').textContent = money(cash > 0 ? Math.max(0, received - cash) / 100 : 0);
    }
    function showSuggestions(list, items) {
        list.textContent = '';
        items.forEach(function (s) {
            var li = document.createElement('li');
            var b = document.createElement('button');
            b.type = 'button';
            b.textContent = s.nombre + ' — ' + money(s.precio);
            stockNote(b, s.existencia);
            if (s.proveedor) {
                var supplier = document.createElement('small');
                supplier.className = 'pos-stock';
                supplier.textContent = 'prov. ' + s.proveedor;
                b.appendChild(supplier);
            }
            b.addEventListener('click', function () { addLine(s); list.textContent = ''; bar.value = ''; bar.focus(); });
            li.appendChild(b);
            list.appendChild(li);
        });
    }
    // Enter adds an exact code or barcode match; typing only shows suggestions
    function search(adding) {
        var q = bar.value.trim();
        var list = document.getElementById('sugeridos');
        if (q === '') { list.textContent = ''; return; }
        message.textContent = '';
        var asked = category;
        fetch('/pos/buscar?q=' + encodeURIComponent(q) + '&cat=' + encodeURIComponent(category), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (bar.value.trim() !== q || category !== asked) { return; }
                if (d.item && adding) { addLine(d.item); bar.value = ''; list.textContent = ''; return; }
                var items = d.item ? [d.item] : d.sugeridos;
                if (!items.length) { list.textContent = ''; if (adding) { message.textContent = 'Código no encontrado.'; bar.select(); } return; }
                showSuggestions(list, items);
            })
            .catch(function () {
                if (bar.value.trim() !== q || category !== asked) { return; }
                message.textContent = 'No se pudo consultar el artículo.';
            });
    }
    var category = '';
    document.getElementById('categorias').addEventListener('click', function (e) {
        var code = e.target.getAttribute('data-cat');
        if (code === null) { return; }
        category = code;
        document.querySelectorAll('#categorias button').forEach(function (b) { b.classList.toggle('on', b === e.target); });
        document.getElementById('sugeridos').textContent = '';
        bar.focus();
        search(false);
    });
    var typing = null;
    bar.addEventListener('input', function () {
        clearTimeout(typing);
        typing = setTimeout(function () { search(false); }, 250);
    });
    bar.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); clearTimeout(typing); search(true); }
    });
    // Reloading gives an empty sale
    function clearSale() {
        if (!lines.length || window.confirm('¿Borrar la venta en pantalla?')) { window.location.href = '/modulo/pos'; }
    }
    document.getElementById('borrar-venta').addEventListener('click', clearSale);
    // The paper width belongs to this till's printer, so the browser keeps it
    var paper = document.getElementById('ancho');
    paper.value = localStorage.getItem('pos-ancho') === '58' ? '58' : '80';
    paper.addEventListener('change', function () { localStorage.setItem('pos-ancho', paper.value); });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'F2') { e.preventDefault(); bar.focus(); }
        if (e.key === 'F7') { e.preventDefault(); clearSale(); }
        if (e.key === 'F9') { e.preventDefault(); form.requestSubmit(); }
    });
    document.getElementById('otro-pago').addEventListener('click', function () { addPayment('nequi'); });
    document.getElementById('recibido').addEventListener('input', change);
    // The tip is apart from the sale: the payment sources keep adding up to the sale total
    var tipBox = document.getElementById('propina');
    if (tipBox) {
        tipBox.addEventListener('input', change);
        document.getElementById('propina-fuente').addEventListener('change', change);
        document.getElementById('propina-diez').addEventListener('click', function () {
            tipBox.value = String(Math.round(total() * 0.1));
            change();
        });
    }
    var term = document.getElementById('plazo');
    // A credit sale takes no money now
    var voucherNumber = document.getElementById('bono');
    var voucherValue = document.getElementById('valor-bono');
    if (voucherValue) { voucherValue.addEventListener('input', totals); }
    term.addEventListener('change', function () {
        var panel = document.getElementById('de-contado');
        panel.hidden = term.value !== '';
        panel.querySelectorAll('input, select').forEach(function (field) {
            field.disabled = panel.hidden;
        });
        if (term.value !== '' && voucherValue) { voucherNumber.value = ''; voucherValue.value = ''; totals(); }
    });
    // A sale with an unknown customer is rejected and the cart is lost, so it is checked before sending
    var customer = document.getElementById('cliente');
    var verified = '';
    customer.addEventListener('input', function (e) {
        var q = customer.value.trim();
        var shown = document.getElementById('cliente-nombre');
        verified = '';
        shown.textContent = '';
        if (q.length < 2) { return; }
        fetch('/pos/cliente?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (customer.value.trim() !== q) { return; }
                var list = document.getElementById('lista-cliente');
                list.textContent = '';
                if (d.nombre !== null) { verified = q; shown.textContent = d.nombre; if (e.isTrusted) { message.textContent = ''; } return; }
                d.sugeridos.forEach(function (s) {
                    var o = document.createElement('option');
                    o.value = s.nit; o.label = s.nombre; o.textContent = s.nombre;
                    list.appendChild(o);
                });
            })
            .catch(function () { shown.textContent = 'No se pudo consultar el cliente.'; });
    });
    // Enter in this field must not charge the sale
    customer.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); bar.focus(); }
    });
    form.addEventListener('submit', function (e) {
        if (!lines.length) { e.preventDefault(); message.textContent = 'Agregue al menos un artículo.'; return; }
        if (body.querySelector('[aria-invalid="true"]')) {
            e.preventDefault();
            message.textContent = 'Corrija la cantidad, el precio o el descuento marcado.';
            return;
        }
        if (term.value !== '' && customer.value.trim() === '') {
            e.preventDefault();
            message.textContent = 'Para vender a crédito elija un cliente.';
            customer.focus();
            return;
        }
        if (customer.value.trim() !== '' && customer.value.trim() !== verified) {
            e.preventDefault();
            message.textContent = 'Elija un cliente de la lista o deje el campo vacío.';
            customer.focus();
        }
    });
    var target = document.getElementById('recibido');
    document.addEventListener('focusin', function (e) {
        if (e.target.classList && (e.target.classList.contains('pad-target') || e.target.classList.contains('pago-valor'))) { target = e.target; }
    });
    // A number box cannot hold a trailing point, so the point waits for the next digit
    var point = null;
    document.getElementById('teclado').addEventListener('click', function (e) {
        var key = e.target.getAttribute('data-key');
        if (key === null) { return; }
        if (!target.isConnected) { target = document.getElementById('recibido'); }
        if (key === '.' && target.type === 'number') {
            if (target.value.indexOf('.') === -1) { point = { box: target, value: target.value }; }
            return;
        }
        if (key === 'CE') {
            target.value = '';
        } else if (point && point.box === target && point.value === target.value) {
            target.value = (target.value || '0') + '.' + key;
        } else if (key !== '.' || target.value.indexOf('.') === -1) {
            target.value += key;
        }
        point = null;
        target.dispatchEvent(new Event('input'));
    });
    addPayment('contado');
    render();

    // Sales on hold stay in this browser: nothing is saved in the books until they are charged
    var holdKey = 'pos-espera-' + form.getAttribute('data-till');
    function held() {
        try {
            var list = JSON.parse(localStorage.getItem(holdKey) || '[]');
            return Array.isArray(list) ? list : [];
        } catch (e) {
            return [];
        }
    }
    function keep(list) {
        try {
            localStorage.setItem(holdKey, JSON.stringify(list));
            return true;
        } catch (e) {
            message.textContent = 'Este navegador no permite guardar ventas en espera.';
            return false;
        }
    }
    function showHeld() {
        var box = document.getElementById('esperas');
        var list = box.querySelector('ul');
        var sales = held();
        box.hidden = !sales.length;
        list.textContent = '';
        sales.forEach(function (sale) {
            var li = document.createElement('li');
            var value = sale.lines.reduce(function (s, l) { return s + amount(l); }, 0);
            li.appendChild(document.createTextNode(sale.hora + ' · ' + sale.lines.length + ' art. · ' + money(value) + (sale.customer ? ' · ' + sale.customer : '') + ' '));
            [['Recuperar', function () { recover(sale.id); }], ['Borrar', function () {
                if (!window.confirm('¿Borrar la venta en espera de ' + sale.hora + '?')) { return; }
                keep(held().filter(function (x) { return x.id !== sale.id; }));
                showHeld();
            }]].forEach(function (action) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'btn-small';
                b.textContent = action[0];
                b.addEventListener('click', action[1]);
                li.appendChild(b);
            });
            list.appendChild(li);
        });
    }
    // Prices and stock are read again: they may have changed while the sale waited
    function recover(id) {
        var sale = held().filter(function (x) { return x.id === id; })[0];
        var busy = 'Cobre o ponga en espera la venta actual antes de recuperar otra.';
        if (!sale) { showHeld(); return; }
        if (lines.length) { message.textContent = busy; return; }
        Promise.all(sale.lines.map(function (l) { return lookup(l.codigo, l.lista); })).then(function (items) {
            if (lines.length) { message.textContent = busy; return; }
            if (!held().some(function (x) { return x.id === id; })) { showHeld(); return; }
            var notes = [];
            lines = [];
            sale.lines.forEach(function (l, i) {
                var item = items[i];
                if (!item) { notes.push(l.nombre + ' ya no se vende y se quitó.'); return; }
                if (!item.precio_libre && item.precio !== l.precio) { notes.push('Cambió el precio de ' + l.nombre + '.'); l.precio = item.precio; }
                l.existencia = item.existencia;
                l.precio_libre = item.precio_libre;
                l.descuento_libre = item.descuento_libre;
                if (!item.descuento_libre) { l.descuento = 0; }
                if (!lists.length) { l.lista = form.getAttribute('data-list'); }
                lines.push(l);
            });
            keep(held().filter(function (x) { return x.id !== id; }));
            showHeld();
            render();
            form.querySelector('[name="vendedor"]').value = sale.seller;
            document.getElementById('plazo').value = sale.term;
            term.dispatchEvent(new Event('change'));
            customer.value = sale.customer;
            customer.dispatchEvent(new Event('input'));
            message.textContent = notes.join(' ');
        }).catch(function () { message.textContent = 'No se pudo recuperar la venta. Sigue en espera.'; });
    }
    document.getElementById('en-espera').addEventListener('click', function () {
        if (!lines.length) { message.textContent = 'No hay artículos para poner en espera.'; return; }
        var sales = held();
        sales.push({ id: Date.now(), hora: new Date().toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit' }), lines: lines,
            customer: customer.value.trim(), seller: form.querySelector('[name="vendedor"]').value, term: term.value });
        if (keep(sales)) { window.location.href = '/modulo/pos'; }
    });
    showHeld();

    // Restaurant tables: the order is kept on the server, so any device of the company sees it
    var tablePick = document.getElementById('mesa-elegida');
    var tableKey = document.getElementById('mesa');
    var tableVersion = document.getElementById('mesa-version');
    // With a table open the cart belongs to it: it is not put on hold or laid away
    function tableOpen(key, version) {
        tablePick.value = key;
        tableKey.value = key;
        tableVersion.value = version;
        document.getElementById('mesa-guardar').disabled = !key;
        document.getElementById('mesa-cocina').disabled = !key;
        document.getElementById('mesa-cuenta').disabled = !key;
        document.getElementById('en-espera').hidden = !!key;
        document.getElementById('apartar').hidden = !!key;
    }
    function tableSave(action) {
        var f = document.getElementById('mesa-form');
        f.elements.mesa.value = tableKey.value;
        f.elements.version.value = tableVersion.value;
        f.elements.lineas.value = JSON.stringify(lines);
        f.elements.tercero.value = customer.value.trim();
        f.elements.vendedor.value = form.querySelector('[name="vendedor"]').value;
        f.elements.accion.value = action;
        keepSent();
        f.submit();
    }
    // The order as the server has it, to know whether leaving the table loses something
    var stored = '';
    if (tablePick) {
        tablePick.addEventListener('change', function () {
            var key = tablePick.value;
            // A new order typed before picking a free table stays on screen
            var typed = !tableKey.value && lines.length;
            if (tableKey.value) {
                if (JSON.stringify(lines) === stored || window.confirm('¿Salir de la mesa sin guardar los cambios del pedido?')) {
                    window.location.href = '/modulo/pos';
                } else {
                    tablePick.value = tableKey.value;
                }
                return;
            }
            if (!key) { return; }
            tablePick.disabled = true;
            fetch('/pos/mesa?m=' + encodeURIComponent(key), { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (order) {
                if (typed && order.ocupada) {
                    tablePick.value = '';
                    message.textContent = 'Esa mesa ya tiene pedido. Borre la venta en pantalla antes de abrirla.';
                    return;
                }
                return Promise.all(order.lineas.map(function (l) { return lookup(l.codigo, l.lista, key); })).then(function (items) {
                    var notes = [];
                    var loaded = [];
                    order.lineas.forEach(function (l, i) {
                        var item = items[i];
                        if (!item) { notes.push(l.nombre + ' ya no se vende y se quitó.'); return; }
                        // A price or discount saved by an authorized user stays, even if this user cannot type it
                        if (!item.producto_precio_libre && item.precio !== l.precio) { notes.push('Cambió el precio de ' + l.nombre + '.'); l.precio = item.precio; }
                        l.existencia = item.existencia;
                        l.precio_libre = item.precio_libre;
                        l.descuento_libre = item.descuento_libre;
                        if (!item.producto_descuento_libre) { l.descuento = 0; }
                        loaded.push(l);
                    });
                    stored = JSON.stringify(loaded);
                    lines = lines.concat(loaded);
                    tableOpen(key, order.version);
                    render();
                    if (order.vendedor) { form.querySelector('[name="vendedor"]').value = order.vendedor; }
                    if (order.cliente) {
                        customer.value = order.cliente;
                        customer.dispatchEvent(new Event('input'));
                    }
                    message.textContent = notes.join(' ');
                });
            }).catch(function () {
                tablePick.value = '';
                message.textContent = 'No se pudo abrir la mesa.';
            }).then(function () { tablePick.disabled = false; });
        });
        document.getElementById('mesa-guardar').addEventListener('click', function () { tableSave('guardar'); });
        document.getElementById('mesa-cocina').addEventListener('click', function () { tableSave('cocina'); });
        document.getElementById('mesa-cuenta').addEventListener('click', function () { tableSave('cuenta'); });
    }

    // A sale the server rejects comes back with the same cart; an accepted sale does not
    var seller = form.querySelector('[name="vendedor"]');
    var received = document.getElementById('recibido');
    var saved = JSON.parse(sessionStorage.getItem('pos-venta') || 'null');
    sessionStorage.removeItem('pos-venta');
    if (saved && form.hasAttribute('data-restore')) {
        lines = saved.lines;
        if (saved.solicitud) { form.elements.solicitud.value = saved.solicitud; }
        if (tablePick && saved.table) { tableOpen(saved.table, saved.tableVersion); }
        render();
        document.getElementById('pagos').textContent = '';
        saved.payments.forEach(function (p) { addPayment(p[0]).value = p[1]; });
        received.value = saved.received;
        if (document.getElementById('propina')) {
            document.getElementById('propina').value = saved.tip || '';
            document.getElementById('propina-fuente').value = saved.tipSource || 'contado';
        }
        if (saved.advance) {
            document.getElementById('apartar').open = true;
            document.getElementById('abono').value = saved.advance;
            document.getElementById('abono-fuente').value = saved.advanceSource;
        }
        if (voucherValue && (saved.voucher || saved.voucherValue)) {
            document.getElementById('con-bono').open = true;
            voucherNumber.value = saved.voucher;
            voucherValue.value = saved.voucherValue;
        }
        seller.value = saved.seller;
        term.value = saved.term;
        term.dispatchEvent(new Event('change'));
        customer.value = saved.customer;
        customer.dispatchEvent(new Event('input'));
        change();
    }
    function keepSent() {
        sessionStorage.setItem('pos-venta', JSON.stringify({
            solicitud: form.elements.solicitud.value,
            tip: document.getElementById('propina') ? document.getElementById('propina').value : '', tipSource: document.getElementById('propina-fuente') ? document.getElementById('propina-fuente').value : '',
            table: tableKey ? tableKey.value : '', tableVersion: tableVersion ? tableVersion.value : '',
            lines: lines, customer: customer.value, seller: seller.value, term: term.value, received: received.value,
            voucher: voucherNumber ? voucherNumber.value : '', voucherValue: voucherValue ? voucherValue.value : '',
            advance: document.getElementById('abono').value, advanceSource: document.getElementById('abono-fuente').value,
            payments: Array.prototype.map.call(document.querySelectorAll('#pagos .pago'), function (d) {
                return [d.querySelector('select').value, d.querySelector('.pago-valor').value];
            })
        }));
    }
    // Registered after the checks above, so only a sale that is really sent is kept
    form.addEventListener('submit', function (e) { if (!e.defaultPrevented) { keepSent(); } });
})();
