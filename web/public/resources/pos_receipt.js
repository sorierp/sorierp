/* SORI: after the POS receipt is printed, go back to the POS screen */
/* FILE: public/resources/pos_receipt.js */
// Runs before the load event that sizes the page and prints
if (localStorage.getItem('pos-ancho') === '58') {
    document.body.classList.add('paper-58');
}
window.addEventListener('afterprint', function () {
    window.location.href = '/modulo/pos';
});
