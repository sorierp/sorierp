/* SORI: POS screen. Scan a barcode to add a line, set the payment sources and submit the sale. */
/* FILE: public/resources/pos.js */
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
    function total() {
        return lines.reduce(function (s, l) { return s + l.cantidad * l.precio; }, 0);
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
        lines.forEach(function (l, i) {
            var tr = document.createElement('tr');
            stockNote(cell(tr, l.nombre), l.existencia);
            var qty = cell(tr, '', 'num');
            [['−', -1], [String(l.cantidad), 0], ['+', 1]].forEach(function (b) {
                if (b[1] === 0) { qty.appendChild(document.createTextNode(' ' + b[0] + ' ')); return; }
                var step = document.createElement('button');
                step.type = 'button';
                step.textContent = b[0];
                step.addEventListener('click', function () {
                    l.cantidad = Math.max(1, l.cantidad + b[1]);
                    render();
                });
                qty.appendChild(step);
            });
            cell(tr, money(l.precio), 'num');
            cell(tr, money(l.cantidad * l.precio), 'num');
            var td = document.createElement('td');
            var quit = document.createElement('button');
            quit.type = 'button';
            quit.textContent = '✕';
            quit.addEventListener('click', function () { lines.splice(i, 1); render(); });
            td.appendChild(quit);
            tr.appendChild(td);
            [['articulo[]', l.codigo], ['cantidad[]', String(l.cantidad)], ['valor[]', String(l.precio)]].forEach(function (p) {
                var h = document.createElement('input');
                h.type = 'hidden'; h.name = p[0]; h.value = p[1];
                td.appendChild(h);
            });
            body.appendChild(tr);
        });
        document.getElementById('total').textContent = money(total());
        var first = document.querySelector('#pagos .pago-valor');
        if (first && document.querySelectorAll('#pagos .pago').length === 1) {
            first.value = String(Math.round(total() * 100) / 100);
        }
        change();
    }
    function addLine(item) {
        var found = lines.filter(function (l) { return l.codigo === item.codigo; })[0];
        if (found) { found.cantidad += 1; } else { lines.push({ codigo: item.codigo, nombre: item.nombre, precio: item.precio, existencia: item.existencia, cantidad: 1 }); }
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
    function cashValue() {
        var s = 0;
        document.querySelectorAll('#pagos .pago').forEach(function (d) {
            if (d.querySelector('select').value === 'contado') { s += parseFloat(d.querySelector('.pago-valor').value) || 0; }
        });
        return s;
    }
    function change() {
        var received = parseFloat(document.getElementById('recibido').value);
        var cash = cashValue();
        document.getElementById('cambio').textContent = money(isNaN(received) ? 0 : Math.max(0, received - cash));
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
    var term = document.getElementById('plazo');
    // A credit sale takes no money now
    term.addEventListener('change', function () { document.getElementById('de-contado').hidden = term.value !== ''; });
    // A sale with an unknown customer is rejected and the cart is lost, so it is checked before sending
    var customer = document.getElementById('cliente');
    var verified = '';
    customer.addEventListener('input', function () {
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
                if (d.nombre !== null) { verified = q; shown.textContent = d.nombre; message.textContent = ''; return; }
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
    document.getElementById('teclado').addEventListener('click', function (e) {
        var key = e.target.getAttribute('data-key');
        if (key === null) { return; }
        if (key === 'CE') { target.value = ''; } else if (key !== '.' || target.value.indexOf('.') === -1) { target.value += key; }
        target.dispatchEvent(new Event('input'));
    });
    addPayment('contado');
    render();

    // A sale the server rejects comes back with the same cart; an accepted sale does not
    var seller = form.querySelector('[name="vendedor"]');
    var received = document.getElementById('recibido');
    var saved = JSON.parse(sessionStorage.getItem('pos-venta') || 'null');
    sessionStorage.removeItem('pos-venta');
    if (saved && form.hasAttribute('data-restore')) {
        lines = saved.lines;
        render();
        document.getElementById('pagos').textContent = '';
        saved.payments.forEach(function (p) { addPayment(p[0]).value = p[1]; });
        received.value = saved.received;
        seller.value = saved.seller;
        term.value = saved.term;
        term.dispatchEvent(new Event('change'));
        customer.value = saved.customer;
        customer.dispatchEvent(new Event('input'));
        change();
    }
    // Registered after the checks above, so only a sale that is really sent is kept
    form.addEventListener('submit', function (e) {
        if (e.defaultPrevented) { return; }
        sessionStorage.setItem('pos-venta', JSON.stringify({
            lines: lines, customer: customer.value, seller: seller.value, term: term.value, received: received.value,
            payments: Array.prototype.map.call(document.querySelectorAll('#pagos .pago'), function (d) {
                return [d.querySelector('select').value, d.querySelector('.pago-valor').value];
            })
        }));
    });
})();
