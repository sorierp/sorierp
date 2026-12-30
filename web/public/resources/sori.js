/* SORI: asks before a form that cannot be undone */
/* FILE: public/resources/sori.js */

document.addEventListener('submit', function (ev) {
    const message = ev.submitter?.dataset.confirmar || ev.target.dataset.confirmar;
    if (message && !window.confirm(message)) {
        ev.preventDefault();
    }
});

/* A second click while a form is being saved does not save it twice. It runs on window, after every other check */
window.addEventListener('submit', function (ev) {
    const form = ev.target;
    if (ev.defaultPrevented || form.method !== 'post' || form.hasAttribute('target') || ev.submitter?.hasAttribute('data-repetir')) {
        return;
    }
    if (form.dataset.enviado) {
        ev.preventDefault();
        return;
    }
    form.dataset.enviado = '1';
    setTimeout(function () { delete form.dataset.enviado; }, 30000);
});
window.addEventListener('pageshow', function () {
    document.querySelectorAll('form[data-enviado]').forEach(function (form) { delete form.dataset.enviado; });
});

/* Each form carries a mark, so the server can tell a repeated send from a new one */
document.querySelectorAll('form[method="post" i]').forEach(function (form) {
    const mark = document.createElement('input');
    mark.type = 'hidden';
    mark.name = 'envio';
    mark.value = Array.from(crypto.getRandomValues(new Uint32Array(4))).join('-');
    form.appendChild(mark);
});

/* A form the server rejected comes back with what was typed. Its hidden fields tell it from the others of the page */
const rejectedForm = document.getElementById('formulario-rechazado');
if (rejectedForm) {
    const {ruta, campos} = JSON.parse(rejectedForm.dataset.formulario);
    const typed = name => name.match(/[^[\]]+/g).reduce((value, key) => value?.[key], campos);
    const form = Array.from(document.forms).find(candidate => candidate.method === 'post'
        && candidate.getAttribute('action').split('?')[0] === ruta
        && Array.from(candidate.elements).every(field => field.type !== 'hidden' || ['csrf', 'solicitud', 'envio'].includes(field.name)
            || field.value === typed(field.name)));
    Array.from(form?.elements ?? []).forEach(function (field) {
        const value = field.name && field.type !== 'hidden' ? typed(field.name) : undefined;
        if (field.type === 'checkbox') {
            field.checked = Array.isArray(value) ? value.includes(field.value) : value === field.value;
        } else if (typeof value === 'string' && field.type !== 'submit') {
            field.value = value;
        }
    });
}

/* A number typed with a thousands point (950.000) is stopped before it is sent */
document.addEventListener('click', function (ev) {
    const button = ev.target.closest('button, input[type="submit"]');
    if (!button || button.type !== 'submit' || !button.form) {
        return;
    }
    Array.from(button.form.elements).forEach(function (field) {
        if (field.type === 'number') {
            field.setCustomValidity(/^[1-9]\d{0,2}\.\d\d0$/.test(field.value) ? 'Escriba el número sin puntos de miles, por ejemplo 200000.' : '');
        }
    });
}, true);

document.querySelectorAll('[data-open-dialog]').forEach(function (button) {
    const dialog = document.getElementById(button.dataset.openDialog);
    button.addEventListener('click', () => dialog.showModal());
    dialog.querySelector('[data-close-dialog]').addEventListener('click', () => dialog.close());
});

document.querySelectorAll('select[data-auto-submit]').forEach(function (select) {
    select.addEventListener('change', function () {
        select.form.submit();
    });
});

const reconcileForm = document.querySelector('form[data-reconcile]');
if (reconcileForm) {
    reconcileForm.addEventListener('formdata', ({formData}) => {
        formData.set('marcas_json', JSON.stringify(formData.getAll('marcar[]')));
        formData.delete('marcar[]');
    });
}

const invoiceShortcut = document.querySelector('a[aria-keyshortcuts="F8"], a[aria-keyshortcuts="F12"]');

if (invoiceShortcut) {
    document.addEventListener('keydown', function (event) {
        if (event.key !== invoiceShortcut.getAttribute('aria-keyshortcuts')
            || event.defaultPrevented || event.repeat || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }
        event.preventDefault();
        invoiceShortcut.click();
    });
}

const payrollAccountForm = document.querySelector('form[data-payroll-accounts]');

if (payrollAccountForm) {
    const rows = payrollAccountForm.querySelector('tbody');
    const template = payrollAccountForm.querySelector('template');
    const add = payrollAccountForm.querySelector('[data-add-payroll-account]');
    let nextIndex = rows.children.length;

    function updateAddButton() {
        add.disabled = rows.children.length >= 100;
    }

    add.addEventListener('click', () => {
        const row = template.content.cloneNode(true);
        row.querySelectorAll('[data-field]').forEach(field => {
            field.name = 'partidas[' + nextIndex + '][' + field.dataset.field + ']';
        });
        nextIndex++;
        rows.append(row);
        rows.lastElementChild.querySelector('[data-field="account"]').focus();
        updateAddButton();
    });

    rows.addEventListener('click', event => {
        const button = event.target.closest('[data-remove-payroll-account]');
        if (button) {
            button.closest('tr').remove();
            updateAddButton();
            add.focus();
        }
    });

    updateAddButton();
}

document.querySelectorAll('input[data-filter-links]').forEach(function (input) {
    const plain = text => text.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();
    const catalog = document.getElementById(input.dataset.filterLinks);
    const groups = catalog.querySelectorAll('.report-group');
    const empty = catalog.querySelector('[data-filter-empty]');
    input.addEventListener('input', () => {
        const query = plain(input.value.trim());
        let found = false;
        groups.forEach(group => {
            const matchesTitle = plain(group.querySelector('h3').textContent).includes(query);
            let matchesGroup = false;
            group.querySelectorAll('li').forEach(item => {
                const matches = matchesTitle || plain(item.textContent).includes(query);
                item.hidden = !matches;
                matchesGroup ||= matches;
            });
            group.hidden = !matchesGroup;
            found ||= matchesGroup;
        });
        empty.hidden = found;
    });
});

// "/" jumps to the global search unless the user is already typing somewhere
document.addEventListener('keydown', function (event) {
    const search = document.querySelector('input[data-suggest="/api/sugerir"]');
    if (event.key !== '/' || !search || event.ctrlKey || event.metaKey || event.altKey
        || event.target.closest('input, textarea, select, [contenteditable]')) {
        return;
    }
    event.preventDefault();
    search.focus();
});

const directCollection = document.querySelector('form[data-recaudo-direct]');
if (directCollection) {
    const rows = directCollection.querySelector('tbody');
    const add = directCollection.querySelector('[data-add-recaudo-item]');
    add.disabled = rows.children.length >= 50;
    add.addEventListener('click', () => {
        const index = rows.children.length;
        if (index >= 50) return;
        const row = rows.lastElementChild.cloneNode(true);
        const fields = row.querySelectorAll('input');
        fields.forEach(field => {
            field.name = field.name.replace(/\[\d+\]/, '[' + index + ']');
            field.setAttribute('aria-label', field.getAttribute('aria-label').replace(/\d+$/, index + 1));
            field.value = '';
        });
        rows.append(row);
        fields[0].focus();
        add.disabled = rows.children.length >= 50;
    });
}
