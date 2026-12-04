// Add a line with the same controls as the rows the server generates.
// FILE: public/resources/accounting.js
const lineasDiario = document.getElementById('diario-lineas');
const agregarDiario = document.getElementById('diario-agregar');
agregarDiario.hidden = false;
agregarDiario.disabled = lineasDiario.children.length >= 100;
agregarDiario.addEventListener('click', () => {
    const fila = document.getElementById('diario-linea').content.cloneNode(true);
    const indice = lineasDiario.children.length;
    fila.querySelectorAll('input').forEach(campo => {
        campo.name = campo.name.replace('INDEX', String(indice));
    });
    lineasDiario.append(fila);
    lineasDiario.lastElementChild.querySelector('input').focus();
    agregarDiario.disabled = lineasDiario.children.length >= 100;
});
