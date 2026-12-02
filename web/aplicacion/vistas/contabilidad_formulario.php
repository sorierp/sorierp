<?php
// Formularios de comprobante contable manual y de mes contable.
// FILE: aplicacion/vistas/contabilidad_formulario.php
$anterior = $anterior ?? [];
?>
<div class="area-contenido">
    <a class="btn-pequeno" href="/modulo/contabilidad"><?= e('← Volver') ?></a>
    <h2><?= e($periodos ? 'Períodos contables' : 'Nuevo comprobante manual') ?></h2>
    <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
    <?php if ($periodos): ?>
        <form class="busqueda" method="post" action="/modulo/contabilidad/periodos">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <label><?= e('Mes') ?> <input type="month" name="mes" value="<?= e($mes) ?>" required></label>
            <button class="btn-pequeno" name="accion" value="cerrar"><?= e('Cerrar mes') ?></button>
            <button class="btn-pequeno" name="accion" value="abrir"><?= e('Reabrir mes') ?></button>
        </form>
        <h3><?= e('Meses cerrados') ?></h3>
        <?php if ($meses): ?>
            <ul><?php foreach ($meses as $bloqueo): ?><li><?= e(sprintf('%s-%02d', $bloqueo['anio'], $bloqueo['mes'])) ?></li><?php endforeach; ?></ul>
        <?php else: ?><p><?= e('Sin resultados.') ?></p><?php endif; ?>
        <form class="busqueda" method="post" action="/modulo/contabilidad/periodos">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="alcance" value="dia">
            <label><?= e('Fecha') ?> <input type="date" name="dia" value="<?= e(campo($anterior['dia'] ?? date('Y-m-d'))) ?>" required></label>
            <button class="btn-pequeno" name="accion" value="cerrar"><?= e('Bloquear día') ?></button>
            <button class="btn-pequeno" name="accion" value="abrir"><?= e('Desbloquear día') ?></button>
        </form>
        <h3><?= e('Días bloqueados') ?></h3>
        <?php if ($dias): ?>
            <ul><?php foreach ($dias as $bloqueo): ?><li><?= e($bloqueo) ?></li><?php endforeach; ?></ul>
        <?php else: ?><p><?= e('Sin resultados.') ?></p><?php endif; ?>
    <?php else: ?>
        <form class="busqueda" method="get" action="/modulo/contabilidad/nuevo">
            <label><?= e('Fecha') ?> <input type="date" name="fecha" value="<?= e($fecha) ?>" required></label>
            <button class="btn-pequeno"><?= e('Cambiar fecha') ?></button>
        </form>
        <form method="post" action="/modulo/contabilidad/nuevo">
            <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
            <input type="hidden" name="fecha" value="<?= e($fecha) ?>">
            <div class="cuadricula-formulario">
                <label><?= e('Tipo de documento') ?>
                    <select name="tipo" required>
                        <?php foreach ($tipos as $tipo): ?>
                            <option value="<?= e($tipo['codigo']) ?>"<?= $tipo['codigo'] === ($anterior['tipo'] ?? '') ? ' selected' : '' ?>><?= e($tipo['nombre']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label><?= e('Concepto') ?>
                    <input name="descripcion" maxlength="255" value="<?= e(campo($anterior['descripcion'] ?? '')) ?>" required>
                </label>
            </div>
            <div class="envoltura-tabla">
                <table class="tabla-contenido">
                    <thead><tr>
                        <?php foreach (['Cuenta', 'Tercero', 'Centro', 'Detalle', 'Débito', 'Crédito'] as $etiqueta): ?>
                            <th scope="col"><?= e($etiqueta) ?></th>
                        <?php endforeach; ?>
                    </tr></thead>
                    <tbody id="diario-lineas">
                        <?php
                        $campos = ['cuenta' => ['Cuenta', 20], 'tercero' => ['Tercero', 15], 'centro' => ['Centro', 6],
                            'detalle' => ['Detalle', 100], 'debito' => ['Débito', 12], 'credito' => ['Crédito', 12]];
                        $render = static function (int|string $i, array $valores) use ($campos): void {
                            echo '<tr>';
                            foreach ($campos as $clave => [$etiqueta, $max]) {
                                $numero = in_array($clave, ['debito', 'credito'], true);
                                $tipo = $numero ? 'type="number" min="0" step="0.01"' : 'type="text" maxlength="' . $max . '"';
                                echo '<td><input ' . $tipo . ' aria-label="' . e($etiqueta) . '" name="lines[' . e((string) $i) . ']['
                                    . e($clave) . ']" value="' . e(campo($valores[$clave] ?? '')) . '"></td>';
                            }
                            echo '</tr>';
                        };
                        $guardado = is_array($anterior['lineas'] ?? null) ? array_values($anterior['lineas']) : [];
                        for ($i = 0; $i < max(4, min(100, count($guardado))); $i++) {
                            $render($i, (array) ($guardado[$i] ?? []));
                        }
                        ?>
                    </tbody>
                </table>
            </div>
            <template id="diario-linea"><?php $render('INDEX', []); ?></template>
            <button id="diario-agregar" type="button" class="btn-pequeno" hidden><?= e('Agregar línea') ?></button>
            <button class="btn-principal" type="submit"><?= e('Guardar comprobante') ?></button>
        </form>
        <script src="/recursos/accounting.js"></script>
    <?php endif; ?>
</div>
