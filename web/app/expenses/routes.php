<?php
// Expense routes: causes, payments and concepts. Who can see views; who can save changes.
// FILE: app/expenses/routes.php
declare(strict_types=1);

perm('gastos', 'consultar') || fail(403, 'Prohibido');
$bd = db_client();
$module = current(array_filter($modules, static fn($x) => $x['id'] === 'gastos'));
$post = $method === 'POST';
$writes = perm('gastos', 'grabar');
$notice = static function (string $text): void {
    $_SESSION['aviso'] = $text;
};
if ($post) {
    $writes || fail(403, 'Prohibido');
    csrf_valid() || fail(403, 'Sesión caducada. Recargue la página.');
}
$screen = $route === '/modulo/gastos' || $route === '/gastos' ? '' : substr($route, 8);
$year = preg_match('/^20\d\d$/D', field($_GET['a'] ?? $_POST['anio'] ?? '')) ? field($_GET['a'] ?? $_POST['anio']) : date('Y');
$data = ['module' => $module, 'writes' => $writes, 'error' => null, 'year' => $year, 'prior' => null];

switch ($screen) {
    case '':
        $data += ['causes' => expense_list($bd, $year, field($_GET['f'] ?? '')), 'filter' => field($_GET['f'] ?? '')];
        break;

    case 'pagos':
        $data += ['payments' => expense_payments($bd, $year)];
        break;

    case 'causar':
        $writes || fail(403, 'Prohibido');
        if ($post) {
            $r = charge_request_valid(field($_POST['solicitud'] ?? ''))
                ? expense_cause($bd, $u['usuario'], $_POST)
                : ['error' => 'La solicitud de causación no es válida. Revise el formulario e intente de nuevo.'];
            if (isset($r['ok'])) {
                $notice($r['ok']);
                redirect('/gastos/ver?' . http_build_query(['a' => $r['year'], 'n' => $r['number']]));
            }
            $data['error'] = $r['error'];
            $data['prior'] = $_POST;
        }
        $cause_year = (expense_date(field($_POST['fecha'] ?? '')) ?? new DateTimeImmutable('today'))->format('Y');
        $data['year'] = $cause_year;
        $data += ['concepts' => array_values(array_filter(expense_concepts($bd, $cause_year), static fn($c) => $c['causa'] === 'S' && ($c['cuentas']['cause'] ?? false))), 'taxes' => expense_taxes($bd, $cause_year)];
        break;

    case 'ver':
        try {
            $cause = expense_read($bd, $year, field($_GET['n'] ?? ''));
        } catch (DocError $error) {
            fail(409, $error->getMessage());
        }
        $cause !== null || fail(404, 'No encontrado');
        $data += ['cause' => $cause];
        break;

    case 'pagar':
        $writes || fail(403, 'Prohibido');
        $n = field($_GET['n'] ?? $_POST['numero'] ?? '');
        try {
            $cause = $n === '' ? null : expense_read($bd, $year, $n);
        } catch (DocError $error) {
            fail(409, $error->getMessage());
        }
        $n === '' || $cause !== null || fail(404, 'No encontrado');
        if ($post) {
            $r = charge_request_valid(field($_POST['solicitud'] ?? ''))
                ? expense_pay($bd, $u['usuario'], $_POST)
                : ['error' => 'La solicitud de pago no es válida. Revise el formulario e intente de nuevo.'];
            if (isset($r['ok'])) {
                $notice($r['ok']);
                redirect('/gastos/pagos?a=' . urlencode($r['year']));
            }
            $data['error'] = $r['error'];
            $data['prior'] = $_POST;
        }
        $pay_year = (expense_date(field($_POST['fecha'] ?? '')) ?? new DateTimeImmutable('today'))->format('Y');
        if ($cause === null) {
            $data['year'] = $pay_year;
        }
        $data += ['cause' => $cause, 'banks' => expense_banks($bd, $pay_year),
            'concepts' => array_values(array_filter(expense_concepts($bd, $pay_year), static fn($c) => $c['cuentas'] !== null && !$c['cuentas']['cause']))];
        break;

    case 'anular':
        $writes && perm('gastos', 'anular') || fail(403, 'Prohibido');
        $post || fail(404, 'No encontrado');
        $r = expense_cancel_cause($bd, $u['usuario'], $year, field($_POST['numero'] ?? ''));
        $notice($r['ok'] ?? $r['error']);
        redirect('/gastos?a=' . urlencode($year));

    case 'anular-pago':
        $writes && perm('gastos', 'anular') || fail(403, 'Prohibido');
        $post || fail(404, 'No encontrado');
        $r = expense_cancel_payment($bd, $u['usuario'], $year, field($_POST['numero'] ?? ''));
        $notice($r['ok'] ?? $r['error']);
        redirect('/gastos/pagos?a=' . urlencode($year));

    case 'conceptos':
        if ($post) {
            $is_tax = isset($_POST['cuenta']);
            $r = $is_tax ? expense_savetax($bd, $u['usuario'], $year, $_POST) : expense_saveconcept($bd, $u['usuario'], $year, $_POST);
            if (isset($r['ok'])) {
                $notice($r['ok']);
                redirect('/gastos/conceptos?a=' . urlencode($year));
            }
            $data['error'] = $r['error'];
            $data[$is_tax ? 'tax_prior' : 'prior'] = $_POST;
        }
        $data += ['concepts' => expense_concepts($bd, $year), 'taxes' => expense_taxes($bd, $year)];
        break;

    default:
        fail(404, 'No encontrado');
}
view('expenses/page', $data + ['screen' => $screen, 'u' => $u]);
