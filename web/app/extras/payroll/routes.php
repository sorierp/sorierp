<?php
// Payroll routes: periods, concepts, periodic settlement, accounting setup and posting, pay slip. Who can see views; who can save changes.
// FILE: app/extras/payroll/routes.php
declare(strict_types=1);

perm('nomina', 'consultar') || fail(403, 'Prohibido');
$bd = db_client();
$module = current(array_filter($modules, static fn($x) => $x['id'] === 'nomina'));
$post = $method === 'POST';
$writes = perm('nomina', 'grabar');
$notice = static function (string $text): void {
    $_SESSION['aviso'] = $text;
};
if ($post) {
    $writes || fail(403, 'Prohibido');
    csrf_valid() || fail(403, 'Sesión caducada. Recargue la página.');
}
$screen = substr($route, 8);
$data = ['module' => $module, 'writes' => $writes, 'error' => null];

switch ($screen) {
    case 'periodos':
        if ($post) {
            $r = payroll_genperiods($bd, $u['usuario'], field($_POST['anio'] ?? ''), field($_POST['tipo'] ?? ''));
            form_keep($route, $r);
            $notice($r['ok'] ?? $r['error']);
            redirect('/nomina/periodos');
        }
        $data += ['periods' => payroll_periods($bd)];
        break;

    case 'periodo':
        $writes || fail(403, 'Prohibido');
        $code = field($_GET['c'] ?? $_POST['codigo'] ?? '');
        $prior = [];
        if ($code !== '') {
            $p = payroll_readperiod($bd, $code);
            $p !== null || fail(404, 'No encontrado');
            $prior = ['codigo' => $code, 'nombre' => trim($p['T138Nombre']), 'fecha_ini' => trim($p['T138FechaIni']), 'fecha_fin' => trim($p['T138FechaFin']),
                'periodico' => trim($p['T138LiquidaPeriodico']), 'navidad' => trim($p['T138LiquidaNavidad']), 'servicios' => trim($p['T138LiquidaServicios']),
                'vacaciones' => trim($p['T138LiquidaVacaciones']), 'definitiva' => trim($p['T138LiquidaDefinitiva']), 'bloqueado' => trim($p['T138Bloqueado'])];
        }
        if ($post) {
            $r = payroll_saveperiod($bd, $u['usuario'], $_POST);
            if (isset($r['codigo'])) {
                $notice($r['ok']);
                redirect('/nomina/periodos');
            }
            $data['error'] = $r['error'];
            // An unchecked box is not sent: it is redrawn unchecked, not with its default
            $prior = $_POST + ['periodico' => 'N'];
        }
        $data += ['prior' => $prior, 'code' => $code];
        break;

    case 'conceptos':
        $data += ['concepts' => payroll_items($bd)];
        break;

    case 'concepto':
        $writes || fail(403, 'Prohibido');
        $code = field($_GET['c'] ?? $_POST['codigo'] ?? '');
        $prior = ['periodica' => 'S', 'imprimir' => 'S', 'tipo' => '0', 'naturaleza' => 'O', 'unica_fecha' => PAYROLL_NODATE];
        if ($code !== '') {
            $c = payroll_items($bd)[payroll_code($code)] ?? null;
            $c !== null || fail(404, 'No encontrado');
            $day = trim($c['T137DiaLiquidacion']);
            $prior = ['codigo' => $code, 'nombre' => trim($c['T137Nombre']), 'tipo' => trim($c['T137Tipo']), 'valor' => trim($c['T137Valor']),
                'formula' => trim($c['T137Formula']), 'naturaleza' => payroll_nature($c), 'beneficiario' => trim($c['T137NitBeneficiario']),
                'periodica' => trim($c['T137LiquidaPeriodico']), 'imprimir' => trim($c['T137Imprimir']), 'dia' => $day === '0' ? '' : $day,
                'unica_fecha' => trim($c['T137UnicaFecha']), 'reporte' => trim($c['T137Reporte']) === '-1' ? '' : trim($c['T137Reporte']), 'ugpp' => trim($c['T137Ugpp']) === '-1' ? '' : trim($c['T137Ugpp']),
                'planilla' => trim($c['T137Planilla']) === '-1' ? '' : trim($c['T137Planilla']), 'navidad' => trim($c['T137LiquidaNavidad']), 'vacaciones' => trim($c['T137LiquidaVacaciones']),
                'definitiva' => trim($c['T137LiquidaDefinitiva']), 'servicios' => trim($c['T137LiquidaServicios'])];
        }
        if ($post) {
            $r = payroll_saveitem($bd, $u['usuario'], $_POST);
            if (isset($r['codigo'])) {
                $notice($r['ok']);
                redirect('/nomina/conceptos');
            }
            $data['error'] = $r['error'];
            $prior = $_POST;
        }
        $data += ['prior' => $prior, 'code' => $code];
        break;

    case 'liquidar':
        $code = field($_GET['p'] ?? $_POST['p'] ?? '');
        if ($post) {
            $action = field($_POST['accion'] ?? '');
            $r = match ($action) {
                'liquidar' => payroll_settle($bd, $u['usuario'], $code, field($_POST['nit'] ?? '')),
                'contabilizar' => payroll_post($bd, $u['usuario'], $code),
                default => ['error' => 'Acción no válida.'],
            };
            form_keep($route, $r);
            $notice($r['ok'] ?? $r['error']);
            redirect('/nomina/liquidar?p=' . urlencode($code));
        }
        $p = $code === '' ? null : payroll_readperiod($bd, $code);
        $code === '' || $p !== null || fail(404, 'No encontrado');
        $data += ['periods' => payroll_periods($bd), 'period' => $p, 'summary' => $p ? payroll_summary($bd, $p['T138Codigo']) : [],
            'posted' => $p ? payroll_posted($bd, $p) : false, 'can_print' => perm('nomina', 'imprimir')];
        break;

    case 'contable':
        $year = field($_GET['a'] ?? $_POST['anio'] ?? date('Y'));
        $code = field($_GET['c'] ?? $_POST['codigo'] ?? '');
        $concepts = payroll_items($bd);
        if ($post) {
            $r = payroll_saveaccounts($bd, $u['usuario'], $year, $code, $_POST);
            if (isset($r['ok'])) {
                $notice($r['ok']);
                redirect('/nomina/contable?' . http_build_query(['a' => $year, 'c' => $code]));
            }
            $data['error'] = $r['error'];
            foreach (array_filter((array) ($_POST['partidas'] ?? []), 'is_array') as $line) {
                $data['typed_rows'][] = ['id' => field($line['id'] ?? ''), 'side' => field($line['side'] ?? ''), 'account' => field($line['account'] ?? ''),
                    'tax_id' => field($line['tax_id'] ?? ''), 'points' => round((float) str_replace(',', '.', field($line['percent'] ?? '')) * 100)];
            }
        }
        $c = $code === '' ? null : ($concepts[payroll_code($code)] ?? null);
        $code === '' || $c !== null || fail(404, 'No encontrado');
        $data += ['concepts' => $concepts, 'concept' => $c, 'year' => $year, 'accounts' => $c ? payroll_readaccounts($bd, $year, $c['T137Codigo']) : null];
        break;

    case 'funcionarios':
        $data += ['staff' => payroll_allstaff($bd)];
        break;

    case 'funcionario':
        $writes || fail(403, 'Prohibido');
        $tax_id = field($_GET['n'] ?? $_POST['nit'] ?? '');
        $fresh_item = $post ? ($_POST['nuevo'] ?? '') === '1' : $tax_id === '';
        $prior = ['activo' => 'S'];
        if (!$fresh_item) {
            $h = payroll_readstaff($bd, $tax_id);
            $h !== null || fail(404, 'No encontrado');
            $retirement = trim($h['T136FechaRetiro']);
            $prior = ['nit' => $tax_id, 'asigna' => trim($h['T136AsignaBasica']), 'activo' => trim($h['T136Activo']), 'ingreso' => trim($h['T136FechaIngreso']),
                'retiro' => $retirement === '01/01/1900' ? '' : $retirement, 'cargo' => trim($h['T136CodCargo']), 'area' => trim($h['T136CodArea']), 'eps' => trim($h['T136NitEPS']),
                'ars' => trim($h['T136NitARS']), 'pension' => trim($h['T136NitPENSION']), 'caja' => trim($h['T136NitCaja']), 'ces' => trim($h['T136NitMINEDUC'])];
        }
        if ($post) {
            $r = payroll_savestaff($bd, $u['usuario'], $_POST, $fresh_item);
            if (isset($r['nit'])) {
                $notice($r['ok']);
                redirect('/nomina/funcionarios');
            }
            $data['error'] = $r['error'];
            $prior = $_POST;
        }
        $data += ['prior' => $prior, 'fresh_item' => $fresh_item, 'options' => payroll_staffoptions($bd)];
        break;

    case 'fijos':
        $tax_id = field($_GET['n'] ?? $_POST['nit'] ?? '');
        $h = payroll_readstaff($bd, $tax_id);
        $h !== null || fail(404, 'No encontrado');
        if ($post) {
            $remove = ($_POST['accion'] ?? '') === 'quitar';
            $r = payroll_savefixed($bd, $u['usuario'], $tax_id, field($_POST['concepto'] ?? ''), $remove ? null : field($_POST['valor'] ?? ''));
            form_keep($route, $r);
            $notice($r['ok'] ?? $r['error']);
            redirect('/nomina/fijos?n=' . urlencode($tax_id));
        }
        $data += ['tax_id' => $tax_id, 'fixed' => payroll_fixed($bd, $tax_id), 'values' => payroll_valueitems($bd)];
        break;

    case 'novedades':
        $code = field($_GET['p'] ?? $_POST['p'] ?? '');
        if ($post) {
            $remove = ($_POST['accion'] ?? '') === 'quitar';
            $r = payroll_savenovelty($bd, $u['usuario'], $code, field($_POST['nit'] ?? ''), field($_POST['concepto'] ?? ''),
                $remove ? null : field($_POST['valor'] ?? ''), field($_POST['obs'] ?? ''));
            form_keep($route, $r);
            $notice($r['ok'] ?? $r['error']);
            redirect('/nomina/novedades?p=' . urlencode($code));
        }
        $p = $code === '' ? null : payroll_readperiod($bd, $code);
        $code === '' || $p !== null || fail(404, 'No encontrado');
        $data += ['periods' => payroll_periods($bd), 'period' => $p, 'novelties' => $p ? payroll_novelties($bd, $p['T138Codigo']) : [],
            'values' => payroll_valueitems($bd), 'staff' => payroll_allstaff($bd)];
        break;

    case 'vales':
        if ($post) {
            $action = $_POST['accion'] ?? '';
            if ($action === 'anular') {
                perm('nomina', 'anular') || fail(403, 'Prohibido');
                $r = payroll_advance_annul($bd, $u['usuario'], field($_POST['numero'] ?? ''));
            } elseif ($action === 'config') {
                $r = payroll_advance_config_save($bd, $u['usuario'], field($_POST['tipo'] ?? ''), field($_POST['cuenta'] ?? ''), field($_POST['concepto'] ?? ''));
            } elseif (!charge_request_valid(field($_POST['solicitud'] ?? ''))) {
                $r = ['error' => 'La solicitud de cobro no es válida. Revise el formulario e intente de nuevo.'];
            } else {
                $r = payroll_advance_create($bd, $u['usuario'], $_POST);
            }
            form_keep($route, $r);
            $notice($r['ok'] ?? $r['error']);
            redirect('/nomina/vales');
        }
        $data += ['vouchers' => payroll_advance_list($bd), 'config' => payroll_advance_config($bd), 'options' => $writes ? payroll_advance_options($bd) : null,
            'periods' => payroll_periods($bd), 'staff' => payroll_allstaff($bd)];
        break;

    case 'vale':
        perm('nomina', 'imprimir') || fail(403, 'Prohibido');
        $voucher = payroll_advance_list($bd, field($_GET['n'] ?? '0'))[0] ?? fail(404, 'No encontrado');
        require __DIR__ . '/voucher_print.php';
        exit;

    case 'desprendible':
        perm('nomina', 'imprimir') || fail(403, 'Prohibido');
        $d = payroll_receipt($bd, field($_GET['p'] ?? ''), field($_GET['n'] ?? ''));
        $d !== null || fail(404, 'No encontrado');
        require __DIR__ . '/receipt.php';
        exit;

    default:
        fail(404, 'No encontrado');
}
view('extras/payroll/page', $data + ['screen' => $screen, 'u' => $u]);
