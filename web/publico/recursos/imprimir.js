/* SORI: abre el cuadro de impresión de la factura */
/* FILE: publico/recursos/imprimir.js */
document.getElementById('imprimir').addEventListener('click', function () {
    window.print();
});
window.addEventListener('load', function () {
    window.print();
});
