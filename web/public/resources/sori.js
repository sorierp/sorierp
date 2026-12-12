/* SORI: asks before a form that cannot be undone */
/* FILE: public/resources/sori.js */

document.addEventListener('submit', function (ev) {
    const message = ev.submitter?.dataset.confirmar || ev.target.dataset.confirmar;
    if (message && !window.confirm(message)) {
        ev.preventDefault();
    }
});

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
