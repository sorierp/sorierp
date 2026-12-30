/* SORI: opens the invoice print dialog */
/* FILE: public/resources/print.js */

// The POS receipt prints on a page 80 mm wide (58 mm when the till says so), 5 mm taller than the receipt so no blank sheet follows, with no margin
function pageForReceipt() {
    var invoice = document.querySelector('.invoice');
    if (!document.body.classList.contains('format-post') || !invoice) {
        return;
    }
    var sheet = Array.prototype.find.call(document.styleSheets, function (s) {
        return s.href && s.href.indexOf('print.css') !== -1;
    });
    if (sheet) {
        var width = document.body.classList.contains('paper-58') ? '58mm' : '80mm';
        sheet.insertRule('@page { size: ' + width + ' ' + (invoice.offsetHeight + 21) + 'px; margin: 0; }', sheet.cssRules.length);
    }
}
document.getElementById('imprimir').addEventListener('click', function () {
    window.print();
});
window.addEventListener('load', function () {
    pageForReceipt();
    // The receipt opened with correo=1 only shows the result of the email
    if (!/[?&]correo=1(&|$)/.test(window.location.search)) { window.print(); }
});
