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

// Day and concepts of a new cause or direct payment: today, or the last day of the earlier year chosen when only that year has concepts
$form_start = static function (bool $cause) use ($bd, $year): array {
    $usable = static fn(string $y): array => array_values(array_filter(expense_concepts($bd, $y),
        static fn($c) => $c['cuentas'] !== null && $c['cuentas']['cause'] === $cause && (!$cause || $c['causa'] === 'S')));
    $typed = expense_date(field($_POST['fecha'] ?? ''));
    $day = $typed ?? new DateTimeImmutable('today');
    $concepts = $usable($day->format('Y'));
    if ($typed === null && !$concepts && $year < $day->format('Y') && ($earlier = $usable($year))) {
        return [new DateTimeImmutable($year . '-12-31'), $earlier];
    }
    return [$day, $concepts];
};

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
        [$day, $concepts] = $form_start(true);
        $data['year'] = $day->format('Y');
        $data += ['day' => $day->format('d/m/Y'), 'concepts' => $concepts, 'taxes' => expense_taxes($bd, $data['year'])];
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
        [$day, $concepts] = $cause === null ? $form_start(false) : [expense_date(field($_POST['fecha'] ?? '')) ?? new DateTimeImmutable('today'), []];
        if ($cause === null) {
            $data['year'] = $day->format('Y');
        }
        $data += ['cause' => $cause, 'day' => $day->format('d/m/Y'), 'banks' => expense_banks($bd, $day->format('Y')), 'concepts' => $concepts];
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
