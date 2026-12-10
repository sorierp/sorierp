/* SORI: after the POS receipt is printed, go back to the POS screen */
/* FILE: public/resources/pos_receipt.js */
window.addEventListener('afterprint', function () {
    window.location.href = '/modulo/pos';
});
