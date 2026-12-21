/* SORI: cash register screen, computes the change when the amount received is typed */
/* FILE: public/resources/cashier.js */
(function () {
    var formulario = document.getElementById('caja');
    var recibido = document.getElementById('recibido');
    var cambio = document.getElementById('cambio');
    if (!formulario || !recibido || !cambio) {
        return;
    }
    var total = parseFloat(formulario.dataset.total) || 0;
    recibido.addEventListener('input', function () {
        var amount = parseFloat(recibido.value);
        var valor = Math.round((amount + amount * Number.EPSILON) * 100) / 100;
        if (isNaN(valor)) {
            cambio.textContent = '—';
        } else if (valor + 0.00001 < total) {
            cambio.textContent = 'Falta ' + (total - valor).toLocaleString('es-CO', { maximumFractionDigits: 2 });
        } else {
            cambio.textContent = (valor - total).toLocaleString('es-CO', { maximumFractionDigits: 2 });
        }
    });
})();
