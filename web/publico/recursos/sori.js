/* SORI: cambia entre las hojas de módulos y pregunta antes de un formulario que no se puede deshacer */
/* FILE: publico/recursos/sori.js */

document.querySelectorAll('form[data-confirmar]').forEach(function (formulario) {
    formulario.addEventListener('submit', function (ev) {
        if (!window.confirm(formulario.dataset.confirmar)) {
            ev.preventDefault();
        }
    });
});

document.querySelectorAll('.btn-pestana').forEach(function (boton) {
    boton.addEventListener('click', function () {
        document.querySelectorAll('.btn-pestana').forEach(function (b) {
            b.classList.toggle('activo', b === boton);
        });
        document.querySelectorAll('.panel-pestana').forEach(function (p) {
            p.hidden = p.id !== boton.dataset.pestana;
        });
    });
});
