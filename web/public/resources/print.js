/* SORI: opens the invoice print dialog */
/* FILE: public/resources/print.js */

// The POS receipt prints on a page 80 mm wide, 5 mm taller than the receipt so no blank sheet follows, with no margin
function pageForReceipt() {
    var invoice = document.querySelector('.invoice');
    if (!document.body.classList.contains('format-post') || !invoice) {
        return;
    }
    var sheet = Array.prototype.find.call(document.styleSheets, function (s) {
        return s.href && s.href.indexOf('print.css') !== -1;
    });
    if (sheet) {
        sheet.insertRule('@page { size: 80mm ' + (invoice.offsetHeight + 21) + 'px; margin: 0; }', sheet.cssRules.length);
    }
}
document.getElementById('imprimir').addEventListener('click', function () {
    window.print();
});
window.addEventListener('load', function () {
    pageForReceipt();
    window.print();
});
