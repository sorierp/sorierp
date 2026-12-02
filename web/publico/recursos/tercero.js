// Formulario de tercero de SORI: muestra los nombres de una persona natural o la razón social, y solo las ciudades del departamento elegido
// FILE: publico/recursos/tercero.js
(function () {
    var tipoPersona = document.getElementById('tipo_persona');
    var departamento = document.getElementById('departamento');
    var ciudad = document.getElementById('ciudad');
    if (!tipoPersona || !departamento || !ciudad) {
        return;
    }

    function personas() {
        var natural = tipoPersona.value === '0';
        document.querySelectorAll('#tercero .natural').forEach(function (el) { el.hidden = !natural; });
        document.querySelectorAll('#tercero .juridica').forEach(function (el) { el.hidden = natural; });
    }

    function ciudades() {
        var elegida = ciudad.options[ciudad.selectedIndex];
        Array.prototype.forEach.call(ciudad.options, function (op) {
            op.hidden = op.getAttribute('data-departamento') !== departamento.value;
        });
        if (!elegida || elegida.hidden) {
            for (var i = 0; i < ciudad.options.length; i++) {
                if (!ciudad.options[i].hidden) {
                    ciudad.selectedIndex = i;
                    break;
                }
            }
        }
    }

    tipoPersona.addEventListener('change', personas);
    departamento.addEventListener('change', ciudades);
    personas();
    ciudades();
})();
