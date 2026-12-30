/* SORI: after the POS receipt is printed, go back to the POS screen; with the email form, the screen stays to use it */
/* FILE: public/resources/pos_receipt.js */
// Runs before the load event that sizes the page and prints
if (localStorage.getItem('pos-ancho') === '58') {
    document.body.classList.add('paper-58');
}
window.addEventListener('afterprint', function () {
    if (!document.querySelector('.mail-form')) { window.location.href = '/modulo/pos'; }
});
