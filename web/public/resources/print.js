/* SORI: opens the invoice print dialog */
/* FILE: public/resources/print.js */
document.getElementById('imprimir').addEventListener('click', function () {
    window.print();
});
window.addEventListener('load', function () {
    window.print();
});
