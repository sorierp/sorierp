/* SORI: asks before a form that cannot be undone */
/* FILE: public/resources/sori.js */

document.querySelectorAll('form[data-confirmar]').forEach(function (formulario) {
    formulario.addEventListener('submit', function (ev) {
        if (!window.confirm(formulario.dataset.confirmar)) {
            ev.preventDefault();
        }
    });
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
