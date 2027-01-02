<?php
// Payroll: periods, concepts, periodic settlement with CPTO_n formulas, accounting setup and posting, pay slip data.
// Tables of the previous program: T138 period, T137 concept, T139 novelty, T143 fixed setting per employee, T140 settlement,
// T136 employee file, T122 accounting setup of a concept, T104 and T106 accounting document.
// Accounting document type of the payroll is 16 and its number is the period code (video "Parametrizacion Contable Nomina").
// FILE: app/extras/payroll/logic.php
declare(strict_types=1);

const PAYROLL_DOCTYPE = '16';
const PAYROLL_NODATE = '01/01/1900';
// Beneficiary variables of the previous program (T137NitBeneficiario): the entity assigned to each employee (T136 column)
const PAYROLL_PAYEES = [
    'NIT_SALUD' => ['Salud', 'T136NitEPS'],
    'NIT_ARP' => ['Riesgos laborales', 'T136NitARS'],
    'NIT_PENSION' => ['Pensión', 'T136NitPENSION'],
    'NIT_CESANTIAS' => ['Cesantías', 'T136NitMINEDUC'],
    'NIT_CAJACOMPESA' => ['Caja de compensación', 'T136NitCaja'],
];
// Concept flag (T137) that matches each period flag (T138): which kinds of settlement a period runs
const PAYROLL_KINDS = [
    'T138LiquidaPeriodico' => 'T137LiquidaPeriodico', 'T138LiquidaNavidad' => 'T137LiquidaNavidad', 'T138LiquidaServicios' => 'T137LiquidaServicios',
    'T138LiquidaVacaciones' => 'T137LiquidaVacaciones', 'T138LiquidaDefinitiva' => 'T137LiquidaDefinitiva',
];
const PAYROLL_MONTHS = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];

final class PayrollError extends RuntimeException
{
}

// dd/mm/yyyy as an object, or null
function payroll_date(string $s): ?DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat('!d/m/Y', $s);
    return $d !== false && $d->format('d/m/Y') === $s ? $d : null;
}

// Text number of the previous program as float
function payroll_num(?string $s): float
{
    return (float) trim((string) $s);
}

// Typed amount with two decimals at most, or null: 200.000 is refused instead of read as 200
function payroll_amount(string $s): ?float
{
    $s = str_replace(',', '.', $s);
    return preg_match('/^\d+(\.\d{1,2})?$/D', $s) ? decimal_pos($s, true) : null;
}

function payroll_one(PDO $bd, string $sql, array $p = []): mixed
{
    $st = $bd->prepare($sql);
    $st->execute($p);
    $v = $st->fetchColumn();
    return $v === false ? null : $v;
}

function payroll_lock(PDO $bd): bool
{
    return (int) $bd->query("SELECT GET_LOCK('sori_nomina', 5)")->fetchColumn() === 1;
}

function payroll_unlock(PDO $bd): void
{
    $bd->query("SELECT RELEASE_LOCK('sori_nomina')")->fetchColumn();
}

// Next numeric code of a column inside the company
function payroll_next(PDO $bd, string $table, string $col_empresa, string $col, string $company): string
{
    return (string) payroll_one($bd, "SELECT COALESCE(MAX(CAST($col AS UNSIGNED)), 0) + 1 FROM $table WHERE $col_empresa = ?", [$company]);
}

// ---------------------------------------------------------------- periods

function payroll_periods(PDO $bd): array
{
    $st = $bd->prepare('SELECT * FROM T138PERIODO WHERE T138CodEmpresa = ? ORDER BY CAST(T138Codigo AS UNSIGNED) DESC');
    $st->execute([company_code($bd)]);
    return $st->fetchAll();
}

function payroll_readperiod(PDO $bd, string $code): ?array
{
    $st = $bd->prepare('SELECT * FROM T138PERIODO WHERE T138CodEmpresa = ? AND T138Codigo = ?');
    $st->execute([company_code($bd), $code]);
    return $st->fetch() ?: null;
}

// Creates a period (empty code: the system assigns the next one) or edits one that is not blocked
function payroll_saveperiod(PDO $bd, string $user, array $e): array
{
    $company = company_code($bd);
    $code = field($e['codigo'] ?? '');
    $full_name = field($e['nombre'] ?? '');
    $start = field($e['fecha_ini'] ?? '');
    $finish = field($e['fecha_fin'] ?? '');
    $periodic = ($e['periodico'] ?? '') === 'S' ? 'S' : 'N';
    $kinds = array_map(static fn(string $k): string => ($e[$k] ?? '') === 'S' ? 'S' : 'N', ['navidad' => 'navidad', 'servicios' => 'servicios', 'vacaciones' => 'vacaciones', 'definitiva' => 'definitiva']);
    $locked = ($e['bloqueado'] ?? '') === 'S' ? 'S' : 'N';
    if ($full_name === '' || text_len($full_name) > 50) {
        return ['error' => 'Escriba el nombre del período (máximo 50 caracteres).'];
    }
    $d_start = payroll_date($start);
    $d_end = payroll_date($finish);
    if ($d_start === null || $d_end === null || $d_start > $d_end) {
        return ['error' => 'Las fechas deben ser dd/mm/aaaa y la inicial no puede ser mayor que la final.'];
    }
    if (!payroll_lock($bd)) {
        return ['error' => 'El sistema está ocupado. Intente de nuevo.'];
    }
    try {
        if ($code === '') {
            $code = payroll_next($bd, 'T138PERIODO', 'T138CodEmpresa', 'T138Codigo', $company);
            if (strlen($code) > 5) {
                return ['error' => 'Se agotó el consecutivo de períodos.'];
            }
            $bd->prepare("INSERT INTO T138PERIODO (T138CodEmpresa, T138Codigo, T138Nombre, T138FechaIni, T138FechaFin, T138LiquidaPeriodico,
                T138LiquidaNavidad, T138LiquidaServicios, T138LiquidaVacaciones, T138LiquidaDefinitiva, T138Bloqueado)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$company, $code, $full_name, $start, $finish, $periodic, $kinds['navidad'], $kinds['servicios'], $kinds['vacaciones'], $kinds['definitiva'], $locked]);
            audit($bd, $user, 'NOMINA PERIODO ' . $code, '1');
            return ['ok' => 'El período ' . $code . ' quedó creado.', 'codigo' => $code];
        }
        $current = payroll_readperiod($bd, $code);
        if ($current === null) {
            return ['error' => 'El período no existe.'];
        }
        if (trim((string) $current['T138Bloqueado']) === 'S' && $locked === 'S') {
            return ['error' => 'El período está bloqueado. Desbloquéelo para editarlo.'];
        }
        if (($start !== trim((string) $current['T138FechaIni']) || $finish !== trim((string) $current['T138FechaFin'])) && payroll_posted($bd, $current)) {
            return ['error' => 'El período está contabilizado; no se pueden cambiar sus fechas.'];
        }
        $bd->prepare('UPDATE T138PERIODO SET T138Nombre = ?, T138FechaIni = ?, T138FechaFin = ?, T138LiquidaPeriodico = ?, T138LiquidaNavidad = ?,
                      T138LiquidaServicios = ?, T138LiquidaVacaciones = ?, T138LiquidaDefinitiva = ?, T138Bloqueado = ? WHERE T138CodEmpresa = ? AND T138Codigo = ?')
            ->execute([$full_name, $start, $finish, $periodic, $kinds['navidad'], $kinds['servicios'], $kinds['vacaciones'], $kinds['definitiva'], $locked, $company, $code]);
        audit($bd, $user, 'NOMINA PERIODO ' . $code);
        return ['ok' => 'El período ' . $code . ' quedó guardado.', 'codigo' => $code];
    } finally {
        payroll_unlock($bd);
    }
}

// Creates the 12 monthly or 24 fortnightly periods of a year with consecutive codes
function payroll_genperiods(PDO $bd, string $user, string $year, string $type): array
{
    $company = company_code($bd);
    if (!preg_match('/^20\d\d$/D', $year) || !in_array($type, ['M', 'Q'], true)) {
        return ['error' => 'Indique un año entre 2000 y 2099 y si la nómina es mensual o quincenal.'];
    }
    if (!payroll_lock($bd)) {
        return ['error' => 'El sistema está ocupado. Intente de nuevo.'];
    }
    try {
        $st = $bd->prepare("SELECT COUNT(*) FROM T138PERIODO WHERE T138CodEmpresa = ? AND T138FechaIni LIKE ?");
        $st->execute([$company, '%/' . $year]);
        if ((int) $st->fetchColumn() > 0) {
            return ['error' => 'Ya existen períodos que empiezan en ' . $year . '.'];
        }
        $next = (int) payroll_next($bd, 'T138PERIODO', 'T138CodEmpresa', 'T138Codigo', $company);
        $rows = [];
        foreach (PAYROLL_MONTHS as $i => $month) {
            $first = new DateTimeImmutable("$year-" . sprintf('%02d', $i + 1) . '-01');
            $last = $first->modify('last day of this month');
            if ($type === 'M') {
                $rows[] = [$month . ' ' . $year, $first, $last];
            } else {
                $rows[] = [$month . ' ' . $year . ' - 1ª quincena', $first, $first->modify('+14 days')];
                $rows[] = [$month . ' ' . $year . ' - 2ª quincena', $first->modify('+15 days'), $last];
            }
        }
        if (strlen((string) ($next + count($rows) - 1)) > 5) {
            return ['error' => 'Se agotó el consecutivo de períodos.'];
        }
        $bd->beginTransaction();
        $ins = $bd->prepare("INSERT INTO T138PERIODO (T138CodEmpresa, T138Codigo, T138Nombre, T138FechaIni, T138FechaFin, T138LiquidaPeriodico,
            T138LiquidaNavidad, T138LiquidaServicios, T138LiquidaVacaciones, T138LiquidaDefinitiva, T138Bloqueado)
            VALUES (?, ?, ?, ?, ?, 'S', 'N', 'N', 'N', 'N', 'N')");
        foreach ($rows as $i => [$full_name, $d1, $d2]) {
            $ins->execute([$company, (string) ($next + $i), $full_name, $d1->format('d/m/Y'), $d2->format('d/m/Y')]);
        }
        audit($bd, $user, 'NOMINA PERIODOS ' . $year, '1');
        $bd->commit();
        return ['ok' => 'Se crearon ' . count($rows) . ' períodos de ' . $year . ' (códigos ' . $next . ' a ' . ($next + count($rows) - 1) . ').'];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] payroll periods not created');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudieron crear los períodos.'];
    } finally {
        payroll_unlock($bd);
    }
}

// ---------------------------------------------------------------- formulas

// Parses a formula in the syntax of the previous program: CPTO_n, numbers, + - * /, parentheses,
// REDONDEAR[x:decimals], SI[a>b:then:else] (also < = >= <= <>) and SUMACPTO[concept:days]. Returns the tree or a text error.
function payroll_parseformula(string $f): array|string
{
    if (preg_match_all('/\s*(CPTO_+\d{1,5}|REDONDEAR|SUMACPTO|SI|\d+(?:\.\d+)?|>=|<=|<>|[-+*\/()\[\]:<>=])/Ai', $f, $m, PREG_SET_ORDER) === false
        || preg_replace('/\s+/', '', implode('', array_column($m, 0))) !== preg_replace('/\s+/', '', $f)) {
        return 'La fórmula tiene caracteres que no se entienden.';
    }
    $t = array_map(static fn(array $x): string => strtoupper($x[1]), $m);
    $i = 0;
    $expr = null;
    $factor = null;
    $term = static function () use (&$t, &$i, &$factor): array|string {
        $a = $factor();
        while (is_array($a) && in_array($t[$i] ?? '', ['*', '/'], true)) {
            $op = $t[$i++];
            $b = $factor();
            if (!is_array($b)) {
                return $b;
            }
            $a = ['bin', $op, $a, $b];
        }
        return $a;
    };
    $expr = static function () use (&$t, &$i, &$term): array|string {
        $a = $term();
        while (is_array($a) && in_array($t[$i] ?? '', ['+', '-'], true)) {
            $op = $t[$i++];
            $b = $term();
            if (!is_array($b)) {
                return $b;
            }
            $a = ['bin', $op, $a, $b];
        }
        return $a;
    };
    $close = static function () use (&$t, &$i): bool {
        return ($t[$i++] ?? '') === ']';
    };
    $factor = static function () use (&$t, &$i, &$expr, &$factor, &$close): array|string {
        $x = $t[$i++] ?? '';
        if ($x === '') {
            return 'La fórmula está incompleta.';
        }
        if ($x === '-') {
            $a = $factor();
            return is_array($a) ? ['neg', $a] : $a;
        }
        if ($x === '(') {
            $a = $expr();
            if (!is_array($a)) {
                return $a;
            }
            return ($t[$i++] ?? '') === ')' ? $a : 'Falta cerrar un paréntesis.';
        }
        if (in_array($x, ['REDONDEAR', 'SI', 'SUMACPTO'], true)) {
            if (($t[$i++] ?? '') !== '[') {
                return 'Después de ' . $x . ' va un corchete.';
            }
        }
        if ($x === 'REDONDEAR') {
            $a = $expr();
            if (!is_array($a)) {
                return $a;
            }
            if (($t[$i++] ?? '') !== ':') {
                return 'REDONDEAR[valor:decimales] necesita los decimales.';
            }
            $sign = ($t[$i] ?? '') === '-' ? -1 : 1;
            $i += $sign === -1 ? 1 : 0;
            $n = $t[$i++] ?? '';
            if (!preg_match('/^\d$/D', $n)) {
                return 'Los decimales de REDONDEAR deben ser un dígito.';
            }
            return $close() ? ['round', $a, $sign * (int) $n] : 'Falta cerrar el corchete de REDONDEAR.';
        }
        if ($x === 'SI') {
            $l = $expr();
            if (!is_array($l)) {
                return $l;
            }
            $op = $t[$i++] ?? '';
            if (!in_array($op, ['>', '<', '=', '>=', '<=', '<>'], true)) {
                return 'La condición de SI necesita > < = >= <= o <>.';
            }
            $r = $expr();
            if (!is_array($r)) {
                return $r;
            }
            if (($t[$i++] ?? '') !== ':') {
                return 'SI[condición:si:no] necesita dos dos puntos.';
            }
            $si = $expr();
            if (!is_array($si)) {
                return $si;
            }
            if (($t[$i++] ?? '') !== ':') {
                return 'SI[condición:si:no] necesita dos dos puntos.';
            }
            $no = $expr();
            if (!is_array($no)) {
                return $no;
            }
            return $close() ? ['if', $op, $l, $r, $si, $no] : 'Falta cerrar el corchete de SI.';
        }
        if ($x === 'SUMACPTO') {
            $c = $t[$i++] ?? '';
            if (!preg_match('/^\d{1,5}$/D', $c) || ($t[$i++] ?? '') !== ':') {
                return 'SUMACPTO[concepto:días] necesita el concepto y los días.';
            }
            $d = $t[$i++] ?? '';
            if (!preg_match('/^\d{1,4}$/D', $d)) {
                return 'Los días de SUMACPTO deben ser un número.';
            }
            return $close() ? ['sum', (string) (int) $c, (int) $d] : 'Falta cerrar el corchete de SUMACPTO.';
        }
        if (str_starts_with($x, 'CPTO_')) {
            return ['c', (string) (int) ltrim(substr($x, 4), '_')];
        }
        if (preg_match('/^\d/', $x)) {
            return ['n', (float) $x];
        }
        return 'La fórmula no se entiende cerca de «' . $x . '».';
    };
    $tree = $expr();
    if (is_array($tree) && $i < count($t)) {
        return 'La fórmula tiene algo de más cerca de «' . $t[$i] . '».';
    }
    return $tree;
}

// Concepts a formula tree uses. SUMACPTO reads past periods, so it counts only when $withsum is true (existence checks).
function payroll_formulaitems(array $a, bool $withsum = false): array
{
    return match ($a[0]) {
        'c' => [$a[1]],
        'sum' => $withsum ? [$a[1]] : [],
        'neg', 'round' => payroll_formulaitems($a[1], $withsum),
        'bin' => array_merge(payroll_formulaitems($a[2], $withsum), payroll_formulaitems($a[3], $withsum)),
        'if' => array_merge(...array_map(static fn(array $x): array => payroll_formulaitems($x, $withsum), [$a[2], $a[3], $a[4], $a[5]])),
        default => [],
    };
}

// Evaluates a tree. $valor(code) gives the value of another concept; $suma(code, days) the sum of a concept over past days.
function payroll_evalformula(array $a, callable $value, ?callable $sum = null): float
{
    $ev = static fn(array $x): float => payroll_evalformula($x, $value, $sum);
    switch ($a[0]) {
        case 'n':
            return $a[1];
        case 'c':
            return $value($a[1]);
        case 'sum':
            return $sum === null ? 0.0 : $sum($a[1], $a[2]);
        case 'neg':
            return -$ev($a[1]);
        case 'round':
            return round($ev($a[1]), $a[2]);
        case 'if':
            $x = $ev($a[2]);
            $y = $ev($a[3]);
            $comparison = abs($x - $y) < 0.000001 ? 0 : ($x <=> $y);
            $ok = match ($a[1]) {
                '>' => $comparison > 0, '<' => $comparison < 0, '=' => $comparison === 0,
                '>=' => $comparison >= 0, '<=' => $comparison <= 0, default => $comparison !== 0,
            };
            return $ev($ok ? $a[4] : $a[5]);
        default:
            $x = $ev($a[2]);
            $y = $ev($a[3]);
            return match ($a[1]) {
                '+' => $x + $y,
                '-' => $x - $y,
                '*' => $x * $y,
                default => $y == 0.0 ? throw new PayrollError('La fórmula divide por cero.') : $x / $y,
            };
    }
}

// ---------------------------------------------------------------- concepts

// Concepts keyed by normalised code
function payroll_items(PDO $bd): array
{
    $st = $bd->prepare('SELECT * FROM T137CONCEPTONOMINA WHERE T137CodEmpresa = ? ORDER BY CAST(T137Codigo AS UNSIGNED), T137Codigo');
    $st->execute([company_code($bd)]);
    $map = [];
    foreach ($st->fetchAll() as $c) {
        $map[payroll_code($c['T137Codigo'])] = $c;
    }
    return $map;
}

function payroll_code(?string $c): string
{
    $c = trim((string) $c);
    return ctype_digit($c) ? (string) (int) $c : $c;
}

// Nature of a concept: 'D' earned, 'X' deducted, 'O' other
function payroll_nature(array $c): string
{
    return trim((string) $c['T137Devengado']) === 'S' ? 'D' : (trim((string) $c['T137Deducido']) === 'S' ? 'X' : 'O');
}

function payroll_saveitem(PDO $bd, string $user, array $e): array
{
    $company = company_code($bd);
    $code = field($e['codigo'] ?? '');
    $full_name = field($e['nombre'] ?? '');
    $type = ($e['tipo'] ?? '') === '1' ? '1' : '0';
    $nat = in_array($e['naturaleza'] ?? '', ['D', 'X', 'O'], true) ? $e['naturaleza'] : 'O';
    $value = field($e['valor'] ?? '');
    $formula = field($e['formula'] ?? '');
    $payee = field($e['beneficiario'] ?? '');
    $day = field($e['dia'] ?? '');
    $unique = field($e['unica_fecha'] ?? '');
    $payroll_sheet = field($e['reporte'] ?? '');
    $ugpp = field($e['ugpp'] ?? '');
    $seg = field($e['planilla'] ?? '');
    $flag = static fn(string $k): string => ($e[$k] ?? '') === 'S' ? 'S' : 'N';
    if ($full_name === '' || text_len($full_name) > 50) {
        return ['error' => 'Escriba el nombre del concepto (máximo 50 caracteres).'];
    }
    if ($type === '0') {
        if ($value === '') {
            $value = '0';
        }
        if (payroll_amount($value) === null || strlen($value) > 15) {
            return ['error' => 'Escriba el valor sin puntos de miles, por ejemplo 200000.'];
        }
        $value = num_legacy(payroll_amount($value), 2);
        $formula = '';
    } else {
        $value = '0';
        if ($formula === '' || strlen($formula) > 200) {
            return ['error' => 'Escriba la fórmula (máximo 200 caracteres).'];
        }
        $tree = payroll_parseformula($formula);
        if (is_string($tree)) {
            return ['error' => $tree];
        }
    }
    if ($day !== '' && (!ctype_digit($day) || (int) $day > 31)) {
        return ['error' => 'El día de liquidación va de 1 a 31, o vacío para todos.'];
    }
    if ($unique === '') {
        $unique = PAYROLL_NODATE;
    }
    if (payroll_date($unique) === null) {
        return ['error' => 'La fecha única de liquidación debe ser dd/mm/aaaa (01/01/1900 si no tiene).'];
    }
    foreach ([$payroll_sheet, $ugpp, $seg] as $col) {
        if ($col !== '' && !preg_match('/^\d{1,2}$/D', $col)) {
            return ['error' => 'Las columnas de planilla son números de 1 o 2 dígitos.'];
        }
    }
    if ($payee !== '' && !isset(PAYROLL_PAYEES[$payee])
        && (!preg_match('/^\d{1,15}$/D', $payee) || payroll_one($bd, 'SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?', [$company, $payee]) === null)) {
        return ['error' => 'El beneficiario debe ser una variable de la lista o el documento de un tercero que exista.'];
    }
    if (!payroll_lock($bd)) {
        return ['error' => 'El sistema está ocupado. Intente de nuevo.'];
    }
    try {
        $map = payroll_items($bd);
        $fresh_item = $code === '';
        if ($fresh_item) {
            $code = payroll_next($bd, 'T137CONCEPTONOMINA', 'T137CodEmpresa', 'T137Codigo', $company);
            if (strlen($code) > 5) {
                return ['error' => 'Se agotó el consecutivo de conceptos.'];
            }
        } elseif (!isset($map[payroll_code($code)])) {
            return ['error' => 'El concepto no existe.'];
        }
        if ($type === '1') {
            if (in_array(payroll_code($code), payroll_formulaitems($tree), true)) {
                return ['error' => 'La fórmula no puede usar el propio concepto.'];
            }
            foreach (payroll_formulaitems($tree, true) as $r) {
                // Older formulas name deleted concepts, which count as zero: one already saved keeps them
                if (!isset($map[$r]) && ($fresh_item || $formula !== trim((string) $map[payroll_code($code)]['T137Formula']))) {
                    return ['error' => 'La fórmula usa el concepto ' . $r . ', que no existe.'];
                }
            }
        }
        $fields = [$full_name, $type, $value, $formula === '' ? ' ' : $formula, $nat === 'D' ? 'S' : 'N', $nat === 'X' ? 'S' : 'N',
            $payee === '' ? ' ' : $payee, $flag('periodica'), $nat === 'O' ? 'S' : 'N', $flag('imprimir'),
            $day === '' ? '0' : $day, $unique, $payroll_sheet === '' ? '-1' : $payroll_sheet, $ugpp === '' ? '-1' : $ugpp, $seg === '' ? '-1' : $seg,
            $flag('navidad'), $flag('vacaciones'), $flag('definitiva'), $flag('servicios')];
        if ($fresh_item) {
            $bd->prepare("INSERT INTO T137CONCEPTONOMINA (T137Nombre, T137Tipo, T137Valor, T137Formula, T137Devengado, T137Deducido, T137NitBeneficiario,
                T137LiquidaPeriodico, T137Otro, T137Imprimir, T137DiaLiquidacion, T137UnicaFecha, T137Reporte, T137Ugpp, T137Planilla,
                T137LiquidaNavidad, T137LiquidaVacaciones, T137LiquidaDefinitiva, T137LiquidaServicios, T137CertIngresos, T137NominaElec, T137CodEmpresa, T137Codigo)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '-1', '-1', ?, ?)")
                ->execute([...$fields, $company, $code]);
            audit($bd, $user, 'NOMINA CONCEPTO ' . $code, '1');
        } else {
            $bd->prepare('UPDATE T137CONCEPTONOMINA SET T137Nombre = ?, T137Tipo = ?, T137Valor = ?, T137Formula = ?, T137Devengado = ?, T137Deducido = ?,
                T137NitBeneficiario = ?, T137LiquidaPeriodico = ?, T137Otro = ?, T137Imprimir = ?, T137DiaLiquidacion = ?, T137UnicaFecha = ?,
                T137Reporte = ?, T137Ugpp = ?, T137Planilla = ?, T137LiquidaNavidad = ?, T137LiquidaVacaciones = ?, T137LiquidaDefinitiva = ?, T137LiquidaServicios = ?
                WHERE T137CodEmpresa = ? AND T137Codigo = ?')
                ->execute([...$fields, $company, $map[payroll_code($code)]['T137Codigo']]);
            audit($bd, $user, 'NOMINA CONCEPTO ' . $code);
        }
        return ['ok' => 'El concepto ' . $code . ' quedó guardado.', 'codigo' => $code];
    } finally {
        payroll_unlock($bd);
    }
}

// ---------------------------------------------------------------- settlement

// Active employees (T136) with their name; optionally only one
function payroll_staff(PDO $bd, string $tax_id = ''): array
{
    $sql = "SELECT h.*, " . contact_name('t') . " AS nombre FROM T136HOJAVIDA h
            LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T136CodEmpresa AND t.T12Nit = h.T136Nit
            WHERE h.T136CodEmpresa = ? AND TRIM(h.T136Activo) = 'S'" . ($tax_id === '' ? '' : ' AND h.T136Nit = ?') . ' ORDER BY nombre, h.T136Nit';
    $st = $bd->prepare($sql);
    $st->execute($tax_id === '' ? [company_code($bd)] : [company_code($bd), $tax_id]);
    return $st->fetchAll();
}

// Is the employee settled in the period? Not if hired after it ends or retired before it starts (retiring inside it still settles).
// A retirement date of 01/01/1900 means "none".
function payroll_inperiod(array $f, DateTimeImmutable $start, DateTimeImmutable $finish): bool
{
    $since = payroll_date(trim((string) $f['T136FechaIngreso']));
    $left = payroll_date(trim((string) $f['T136FechaRetiro']));
    $retired = $left !== null && $left->format('d/m/Y') !== PAYROLL_NODATE && $left < $start;
    return !$retired && ($since === null || $since <= $finish);
}

// Does a concept apply to the period? It must be marked for a kind of settlement the period runs (periodic, Christmas bonus,
// services bonus, vacations, final), and honors the settlement day and the single date.
function payroll_itemapplies(array $c, array $period, DateTimeImmutable $start, DateTimeImmutable $finish): bool
{
    $kind = false;
    foreach (PAYROLL_KINDS as $pcol => $ccol) {
        $kind = $kind || (trim((string) $period[$pcol]) === 'S' && trim((string) $c[$ccol]) === 'S');
    }
    if (!$kind) {
        return false;
    }
    $unique = payroll_date(trim((string) $c['T137UnicaFecha']));
    if ($unique !== null && $unique->format('d/m/Y') !== PAYROLL_NODATE) {
        return $unique >= $start && $unique <= $finish;
    }
    $day = (int) trim((string) $c['T137DiaLiquidacion']);
    if ($day < 1) {
        return true;
    }
    for ($m = $start->modify('first day of this month'); $m <= $finish; $m = $m->modify('first day of next month')) {
        // A month without that day uses its last day
        $d = $m->setDate((int) $m->format('Y'), (int) $m->format('n'), min($day, (int) $m->format('t')));
        if ($d >= $start && $d <= $finish) {
            return true;
        }
    }
    return false;
}

// Is the payroll of the period already posted in accounting?
function payroll_posted(PDO $bd, array $period_row): bool
{
    $finish = payroll_date(trim((string) $period_row['T138FechaFin']));
    return $finish !== null && payroll_one($bd, "SELECT 1 FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ? AND TRIM(T104Anulado) <> 'S'",
        [$period_row['T138CodEmpresa'], $finish->format('Y'), PAYROLL_DOCTYPE, payroll_code($period_row['T138Codigo'])]) !== null;
}

// Value of every concept for one employee, plus the beneficiary NIT of each. Throws PayrollError.
function payroll_staffvalues(array $map, array $f, array $codes, array $novelties, array $fixed, ?callable $sum = null): array
{
    $tax_id = $f['T136Nit'];
    $memo = [];
    $stack = [];
    $allowed = array_flip(array_map('strval', $codes));
    $value = static function (string $code) use (&$value, &$memo, &$stack, $allowed, $map, $f, $tax_id, $novelties, $fixed, $sum): float {
        if (isset($memo[$code])) {
            return $memo[$code];
        }
        if (!isset($allowed[$code]) || !isset($map[$code])) {
            return 0.0; // a concept that is not settled for the employee, or was deleted, counts as zero in formulas
        }
        if (isset($stack[$code])) {
            throw new PayrollError('Las fórmulas se llaman en círculo en el concepto ' . $code . '.');
        }
        $stack[$code] = true;
        $c = $map[$code];
        // A novelty of the period, then the fixed setting of the employee, replace the value or the formula of any concept
        // (the previous program uses a novelty of 0 on the pension concepts to exempt a pensioner)
        if (isset($novelties[$tax_id][$code])) {
            $v = $novelties[$tax_id][$code];
        } elseif (isset($fixed[$tax_id][$code])) {
            $v = $fixed[$tax_id][$code];
        } elseif (trim((string) $c['T137Tipo']) === '1') {
            $tree = payroll_parseformula(trim((string) $c['T137Formula']));
            if (is_string($tree)) {
                throw new PayrollError('Concepto ' . $code . ': ' . $tree);
            }
            $v = payroll_evalformula($tree, $value, $sum === null ? null : static fn(string $code_str, int $days): float => $sum($tax_id, $code_str, $days));
        } elseif ($code === '1') {
            $v = payroll_num($f['T136AsignaBasica']);
        } else {
            $v = payroll_num($c['T137Valor']);
        }
        unset($stack[$code]);
        return $memo[$code] = $v;
    };
    foreach ($codes as $code) {
        $value((string) $code);
    }
    return $memo;
}

// NIT that receives the value of a concept for an employee. Null: the concept is not settled for this employee.
// Without a pension fund (a pensioner) the pension concepts are not settled; without a cesantias fund the concept is settled with a blank
// beneficiary. Both rules come from the settlements of the previous program. Any other missing entity is an error.
function payroll_payee(array $c, array $f): ?string
{
    $b = trim((string) $c['T137NitBeneficiario']);
    if ($b === '') {
        return $f['T136Nit'];
    }
    if (isset(PAYROLL_PAYEES[$b])) {
        $tax_id = trim((string) $f[PAYROLL_PAYEES[$b][1]]);
        if ($tax_id === '') {
            if ($b === 'NIT_PENSION') {
                return null;
            }
            if ($b === 'NIT_CESANTIAS') {
                return ' ';
            }
            throw new PayrollError('Al funcionario ' . $f['T136Nit'] . ' le falta asignar ' . strtolower(PAYROLL_PAYEES[$b][0]) . '.');
        }
        return $tax_id;
    }
    return $b;
}

// Name of a third party, kept in the observation of the settlement line as the previous program does (empty if unknown)
function payroll_name(PDO $bd, string $company, string $tax_id): string
{
    static $cache = [];
    if (!isset($cache[$tax_id])) {
        $st = $bd->prepare('SELECT ' . contact_name('t') . ' FROM T12TERCERO t WHERE t.T12CodEmpresa = ? AND t.T12Nit = ?');
        $st->execute([$company, $tax_id]);
        $name = trim((string) $st->fetchColumn());
        $cache[$tax_id] = $name === '' ? ' ' : text_cut($name, 255);
    }
    return $cache[$tax_id];
}

// Periodic settlement of a period for all active employees, or only one. Replaces what was settled before.
function payroll_settle(PDO $bd, string $user, string $code, string $tax_id): array
{
    $company = company_code($bd);
    if (!payroll_lock($bd)) {
        return ['error' => 'El sistema está ocupado. Intente de nuevo.'];
    }
    try {
        $p = payroll_readperiod($bd, $code);
        if ($p === null) {
            return ['error' => 'El período no existe.'];
        }
        if (trim((string) $p['T138Bloqueado']) === 'S') {
            return ['error' => 'El período está bloqueado.'];
        }
        $runs = array_filter(array_keys(PAYROLL_KINDS), static fn(string $col): bool => trim((string) $p[$col]) === 'S');
        if (!$runs) {
            return ['error' => 'El período no tiene marcada ninguna liquidación.'];
        }
        $start = payroll_date(trim((string) $p['T138FechaIni']));
        $finish = payroll_date(trim((string) $p['T138FechaFin']));
        if ($start === null || $finish === null) {
            return ['error' => 'Las fechas del período no son válidas.'];
        }
        if (payroll_posted($bd, $p)) {
            return ['error' => 'El período ya está contabilizado; no se puede liquidar de nuevo.'];
        }
        $staff = payroll_staff($bd, $tax_id);
        if (!$staff) {
            return ['error' => $tax_id === '' ? 'No hay funcionarios activos.' : 'El funcionario no existe o no está activo.'];
        }
        // Someone hired after the period ends, or retired before it starts, is not paid for it; what was settled for them before is removed.
        // A retirement on 01/01/1900 means "none". Retiring inside the period still settles.
        $hired = array_filter($staff, static fn(array $f): bool => payroll_inperiod($f, $start, $finish));
        $later = count($staff) - count($hired);
        $map = payroll_items($bd);
        $periodics = array_filter($map, static fn(array $c): bool => payroll_itemapplies($c, $p, $start, $finish));
        $novelty_list = [];
        $st = $bd->prepare('SELECT T139Nit, T139CodConcepto, T139Valor FROM T139NOVEDAD WHERE T139CodEmpresa = ? AND T139CodPeriodo = ?');
        $st->execute([$company, $p['T138Codigo']]);
        foreach ($st->fetchAll() as $n) {
            $novelty_list[$n['T139Nit']][payroll_code($n['T139CodConcepto'])] = payroll_num($n['T139Valor']);
        }
        $fixed_values = [];
        $st = $bd->prepare('SELECT T143Nit, T143CodConcepto, T143Valor FROM T143CONFIGURAFUNCIONARIO WHERE T143CodEmpresa = ?');
        $st->execute([$company]);
        foreach ($st->fetchAll() as $n) {
            $fixed_values[$n['T143Nit']][payroll_code($n['T143CodConcepto'])] = payroll_num($n['T143Valor']);
        }
        // Sum of a concept over the periods that ended in the last $days days before this one (SUMACPTO)
        $sum = function (string $nit_sum, string $code_str, int $days) use ($bd, $company, $p, $finish): float {
            $st = $bd->prepare('SELECT COALESCE(SUM(' . num_sql('l.T140ValorDevengado') . ' + ' . num_sql('l.T140ValorDeducido') . ' + ' . num_sql('l.T140ValorOtro') . '), 0)
                FROM T140LIQUIDACION l JOIN T138PERIODO q ON q.T138CodEmpresa = l.T140CodEmpresa AND q.T138Codigo = l.T140CodPeriodo
                WHERE l.T140CodEmpresa = ? AND l.T140Nit = ? AND CAST(l.T140CodConcepto AS UNSIGNED) = ? AND l.T140CodPeriodo <> ?
                  AND ' . date_sql('q.T138FechaFin') . ' > ? AND ' . date_sql('q.T138FechaFin') . ' <= ?');
            $st->execute([$company, $nit_sum, (int) $code_str, $p['T138Codigo'], $finish->modify('-' . $days . ' days')->format('Y-m-d'), $finish->format('Y-m-d')]);
            return (float) $st->fetchColumn();
        };
        $rows = [];
        $errors = [];
        foreach ($hired as $f) {
            try {
                $included = array_keys($periodics);
                $payees = [];
                foreach ($included as $k => $code_text) {
                    $payee = payroll_payee($map[$code_text], $f);
                    if ($payee === null) {
                        unset($included[$k]);
                        continue;
                    }
                    $payees[$code_text] = $payee;
                }
                $values = payroll_staffvalues($map, $f, $included, $novelty_list, $fixed_values, $sum);
                foreach ($included as $code_text) {
                    $c = $map[$code_text];
                    $v = $values[(string) $code_text];
                    if ($v == 0.0) {
                        continue;
                    }
                    if ($v < 0) {
                        throw new PayrollError('El concepto ' . $code_text . ' da un valor negativo.');
                    }
                    $nat = payroll_nature($c);
                    $s = num_legacy($v, 2);
                    $payee = $payees[$code_text];
                    $rows[] = [$company, $f['T136Nit'], $p['T138Codigo'], $c['T137Codigo'], $nat === 'D' ? $s : '0', $nat === 'X' ? $s : '0',
                        $payee, $nat === 'O' ? $s : '0', trim($payee) !== '' && $payee !== $f['T136Nit'] ? payroll_name($bd, $company, $payee) : ' '];
                }
            } catch (PayrollError $ex) {
                $errors[] = trim((string) $f['nombre']) . ' (' . $f['T136Nit'] . '): ' . $ex->getMessage();
            }
        }
        if ($errors) {
            return ['error' => 'No se liquidó. ' . implode(' ', array_slice($errors, 0, 5)) . (count($errors) > 5 ? ' Y ' . (count($errors) - 5) . ' más.' : '')];
        }
        $bd->beginTransaction();
        $del = $bd->prepare('DELETE FROM T140LIQUIDACION WHERE T140CodEmpresa = ? AND T140CodPeriodo = ? AND T140Nit = ?');
        $removed = 0;
        foreach ($staff as $f) {
            $del->execute([$company, $p['T138Codigo'], $f['T136Nit']]);
            $removed += $del->rowCount();
        }
        if (!$rows && $later === 0 && $removed === 0) {
            $bd->rollBack();
            return ['error' => 'No hay conceptos que liquidar en este período.'];
        }
        $ins = $bd->prepare("INSERT INTO T140LIQUIDACION (T140CodEmpresa, T140Nit, T140CodPeriodo, T140CodConcepto, T140ValorDevengado, T140ValorDeducido,
            T140NitBeneficiario, T140ValorOtro, T140Observacion, T140Consecutivo, T140CUFE, T140CufePdf, T140FechaEmite, T140ConsecAnterior, T140DetalleEnvio)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ' ', ' ', ' ', ' ', ' ', ' ')");
        foreach ($rows as $row) {
            $ins->execute($row);
        }
        audit($bd, $user, 'NOMINA LIQUIDACION ' . $p['T138Codigo']);
        $bd->commit();
        return ['ok' => 'Se liquidó el período ' . $p['T138Codigo'] . ': ' . count($hired) . ' funcionario(s), ' . count($rows) . ' línea(s).'
            . ($later ? ' Fuera por ingresar después o retirarse antes del período: ' . $later . '.' : '')];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] payroll not settled');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo liquidar.'];
    } finally {
        payroll_unlock($bd);
    }
}

// Settlement totals per employee for a period
function payroll_summary(PDO $bd, string $period_row): array
{
    $st = $bd->prepare('SELECT l.T140Nit AS nit, ' . contact_name('t') . ' AS nombre,
            SUM(' . num_sql('l.T140ValorDevengado') . ') AS devengado, SUM(' . num_sql('l.T140ValorDeducido') . ') AS deducido
        FROM T140LIQUIDACION l LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = l.T140CodEmpresa AND t.T12Nit = l.T140Nit
        WHERE l.T140CodEmpresa = ? AND l.T140CodPeriodo = ? GROUP BY l.T140Nit, nombre ORDER BY nombre, l.T140Nit');
    $st->execute([company_code($bd), $period_row]);
    return $st->fetchAll();
}

// ---------------------------------------------------------------- accounting

// Reads the document-16 setup without collapsing rows that share a side.
function payroll_readaccounts(PDO $bd, string $year, string $concept, bool $lock = false): array
{
    $sql = 'SELECT * FROM T122CPTOCONTAB WHERE T122CodEmpresa = ? AND T122Agno = ? AND T122CodTipoDoc = ? AND T122CodConcepto = ? ORDER BY CAST(T122Consecutivo AS UNSIGNED)';
    $st = $bd->prepare($sql . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([company_code($bd), $year, PAYROLL_DOCTYPE, $concept]);
    $rows = [];
    foreach ($st->fetchAll() as $f) {
        $debit = trim((string) $f['T122ValorDebito']);
        $credit = trim((string) $f['T122ValorCredito']);
        $side = in_array($credit, ['', '0'], true) ? 'debito' : 'credito';
        $other = $side === 'debito' ? $credit : $debit;
        $expression = $side === 'debito' ? $debit : $credit;
        $tax_id = trim((string) $f['T122Nit']);
        $points = $expression === 'VALOR_TOTAL' ? 10000 : 0;
        if (preg_match('/^VALOR_TOTAL\s*\*\s*0\.([0-9]{1,4})$/D', $expression, $match)) {
            $points = (int) str_pad($match[1], 4, '0');
        }
        if ($points === 0 || !in_array($other, ['', '0'], true)
            || trim((string) $f['T122CodCentro']) !== ''
            || !in_array(trim((string) $f['T122CuentaCruce']), ['', 'N'], true)
            || !payroll_account_tax_id_valid($tax_id)) {
            return ['rows' => [], 'protected' => true];
        }
        $rows[] = ['id' => (string) $f['T122Consecutivo'], 'side' => $side,
            'account' => trim((string) $f['T122CodCta']), 'tax_id' => $tax_id, 'points' => $points,
            'detail' => (string) $f['T122Detalle']];
    }
    return ['rows' => $rows, 'protected' => false];
}

function payroll_account_tax_id_valid(string $tax_id): bool
{
    return in_array($tax_id, ['', 'NIT_TERCERO', 'NIT_BENEFICIARIO'], true) || isset(PAYROLL_PAYEES[$tax_id]);
}

function payroll_account_split_balanced(array $rows): bool
{
    $totals = ['debito' => 0, 'credito' => 0];
    foreach ($rows as $row) {
        $totals[$row['side']] += $row['points'];
    }
    return $totals['debito'] === 10000 && $totals['credito'] === 10000;
}

// Saves a percentage split per side. The automatic option only selects third-party variables.
function payroll_saveaccounts(PDO $bd, string $user, string $year, string $concept, array $e): array
{
    $company = company_code($bd);
    $c = payroll_items($bd)[payroll_code($concept)] ?? null;
    if ($c === null) {
        return ['error' => 'El concepto no existe.'];
    }
    if (!preg_match('/^20\d\d$/D', $year)) {
        return ['error' => 'Año no válido.'];
    }
    $submitted = $e['partidas'] ?? [
        ['side' => 'debito', 'account' => $e['debito'] ?? '', 'tax_id' => $e['nit_debito'] ?? '', 'percent' => '100', 'id' => '1'],
        ['side' => 'credito', 'account' => $e['credito'] ?? '', 'tax_id' => $e['nit_credito'] ?? '', 'percent' => '100', 'id' => '2'],
    ];
    if (!is_array($submitted) || count($submitted) > 100) {
        return ['error' => 'Indique hasta 100 partidas por concepto.'];
    }
    $auto = ($e['accion'] ?? '') === 'auto';
    $payee = trim((string) $c['T137NitBeneficiario']);
    $rows = [];
    foreach ($submitted as $line) {
        if (!is_array($line)) {
            return ['error' => 'Partida no válida.'];
        }
        $side = field($line['side'] ?? '');
        $account = field($line['account'] ?? '');
        $tax_id = field($line['tax_id'] ?? '');
        $percent = str_replace(',', '.', field($line['percent'] ?? ''));
        if ($account === '' && $percent === '') {
            continue;
        }
        if (!in_array($side, ['debito', 'credito'], true)
            || !preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/D', $percent, $match)) {
            return ['error' => 'Indique el lado y un porcentaje válido para cada partida.'];
        }
        $points = (int) $match[1] * 100 + (int) str_pad($match[2] ?? '', 2, '0');
        if ($points < 1 || $points > 10000) {
            return ['error' => 'Cada porcentaje debe estar entre 0,01 y 100.'];
        }
        if ($auto) {
            $tax_id = $side === 'debito' || $payee === '' ? 'NIT_TERCERO'
                : (isset(PAYROLL_PAYEES[$payee]) ? $payee : 'NIT_BENEFICIARIO');
        }
        if (!payroll_account_tax_id_valid($tax_id)) {
            return ['error' => 'El tercero de la cuenta no es válido.'];
        }
        if ($account === '' || !payroll_one($bd, "SELECT 1 FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ? AND T100Movimiento = 'S'", [$company, $year, $account])) {
            return ['error' => 'La cuenta «' . $account . '» no existe en ' . $year . ' o no recibe movimiento.'];
        }
        $rows[] = ['id' => field($line['id'] ?? ''), 'side' => $side, 'account' => $account, 'tax_id' => $tax_id, 'points' => $points];
    }
    if (!payroll_account_split_balanced($rows)) {
        return ['error' => 'Los porcentajes deben sumar 100 % en el débito y 100 % en el crédito.'];
    }
    $bd->beginTransaction();
    try {
        periods_lock($bd, $company);
        $current = payroll_readaccounts($bd, $year, $c['T137Codigo'], true);
        if ($current['protected']) {
            $bd->rollBack();
            return ['error' => 'La parametrización importada contiene expresiones o campos que SORI aún no admite.'];
        }
        $details = array_column($current['rows'], 'detail', 'id');
        $bd->prepare('DELETE FROM T122CPTOCONTAB WHERE T122CodEmpresa = ? AND T122Agno = ? AND T122CodTipoDoc = ? AND T122CodConcepto = ?')
            ->execute([$company, $year, PAYROLL_DOCTYPE, $c['T137Codigo']]);
        $ins = $bd->prepare("INSERT INTO T122CPTOCONTAB (T122CodEmpresa, T122Agno, T122CodTipoDoc, T122CodConcepto, T122Consecutivo, T122CuentaCruce,
            T122CodCta, T122CodCentro, T122Nit, T122Detalle, T122ValorDebito, T122ValorCredito) VALUES (?, ?, ?, ?, ?, 'N', ?, ' ', ?, ?, ?, ?)");
        foreach ($rows as $i => $row) {
            $expression = $row['points'] === 10000 ? 'VALOR_TOTAL'
                : 'VALOR_TOTAL*0.' . str_pad((string) $row['points'], 4, '0', STR_PAD_LEFT);
            $ins->execute([$company, $year, PAYROLL_DOCTYPE, $c['T137Codigo'], (string) ($i + 1),
                $row['account'], $row['tax_id'] ?: ' ', $details[$row['id']] ?? trim((string) $c['T137Nombre']),
                $row['side'] === 'debito' ? $expression : '0', $row['side'] === 'credito' ? $expression : '0']);
        }
        audit($bd, $user, 'NOMINA CONTABLE ' . $year . '-' . $c['T137Codigo']);
        $bd->commit();
    } catch (Throwable $ex) {
        $bd->rollBack();
        error_log('ERROR: [1/2] payroll accounts not saved');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo guardar la parametrización.'];
    }
    return ['ok' => 'La parametrización contable del concepto ' . $c['T137Codigo'] . ' quedó guardada.'];
}

// Posts the settlement of a period as document 16 with the period code as number. Concepts without accounts are listed, not posted.
function payroll_post(PDO $bd, string $user, string $code): array
{
    $company = company_code($bd);
    $p = payroll_readperiod($bd, $code);
    if ($p === null) {
        return ['error' => 'El período no existe.'];
    }
    $finish = payroll_date(trim((string) $p['T138FechaFin']));
    if ($finish === null) {
        return ['error' => 'Las fechas del período no son válidas.'];
    }
    $year = $finish->format('Y');
    $number = payroll_code($p['T138Codigo']);
    if (!payroll_lock($bd)) {
        return ['error' => 'El sistema está ocupado. Intente de nuevo.'];
    }
    try {
        $bd->beginTransaction();
        $locked = period_locked($bd, $company, $finish);
        if ($locked !== null) {
            throw new PayrollError($locked);
        }
        if (payroll_one($bd, 'SELECT 1 FROM T26TIPODOCUMENTOCIA WHERE T26CodEmpresa = ? AND T26Codigo = ?', [$company, PAYROLL_DOCTYPE]) === null) {
            throw new PayrollError('Falta crear el tipo de documento contable 16 (nómina).');
        }
        if (payroll_one($bd, 'SELECT 1 FROM T104DOCUMENTO WHERE T104CodEmpresa = ? AND T104Agno = ? AND T104CodTipoDoc = ? AND T104NumeroDoc = ? FOR UPDATE',
            [$company, $year, PAYROLL_DOCTYPE, $number]) !== null) {
            throw new PayrollError('El período ya está contabilizado (documento 16-' . $number . ' de ' . $year . ').');
        }
        $map = payroll_items($bd);
        $st = $bd->prepare('SELECT * FROM T140LIQUIDACION WHERE T140CodEmpresa = ? AND T140CodPeriodo = ? ORDER BY T140Nit, CAST(T140CodConcepto AS UNSIGNED)');
        $st->execute([$company, $p['T138Codigo']]);
        $settle = $st->fetchAll();
        if (!$settle) {
            throw new PayrollError('El período no tiene liquidación.');
        }
        if (payroll_advance_pending($bd, $p['T138Codigo'])) {
            throw new PayrollError('Hay vales de anticipo sin liquidar. Liquide de nuevo antes de contabilizar.');
        }
        $account = $bd->prepare("SELECT T100Tercero FROM T100CUENTA WHERE T100CodEmpresa = ? AND T100Agno = ? AND T100CodCta = ? AND T100Movimiento = 'S'");
        $exists = $bd->prepare('SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?');
        $lines = [];
        $without = [];
        $total = 0;
        $params = [];
        $staff = [];
        foreach ($settle as $l) {
            $code_text = payroll_code($l['T140CodConcepto']);
            $params[$code_text] ??= payroll_readaccounts($bd, $year, (string) ($map[$code_text]['T137Codigo'] ?? $code_text));
            $setup = $params[$code_text];
            if ($setup['protected']) {
                throw new PayrollError('El concepto ' . $code_text . ' contiene una parametrización importada que SORI aún no admite.');
            }
            if (!$setup['rows']) {
                $without[$code_text] = trim((string) ($map[$code_text]['T137Nombre'] ?? $code_text));
                continue;
            }
            if (!payroll_account_split_balanced($setup['rows'])) {
                throw new PayrollError('Los porcentajes del concepto ' . $code_text . ' deben sumar 100 % por cada lado.');
            }
            $v = payroll_num($l['T140ValorDevengado']) + payroll_num($l['T140ValorDeducido']) + payroll_num($l['T140ValorOtro']);
            $cents = (int) round($v * 100);
            if ($cents <= 0) {
                continue;
            }
            $cumulative = ['debito' => 0, 'credito' => 0];
            $allocated = ['debito' => 0, 'credito' => 0];
            foreach ($setup['rows'] as $row) {
                ['side' => $side, 'account' => $acct_code, 'tax_id' => $var] = $row;
                $cumulative[$side] += $row['points'];
                // Round the cumulative share so the last row closes each side to the cent.
                $target = intdiv($cents, 10000) * $cumulative[$side]
                    + intdiv(($cents % 10000) * $cumulative[$side] + 5000, 10000);
                $amount = $target - $allocated[$side];
                $allocated[$side] = $target;
                if ($amount === 0) {
                    continue;
                }
                $tax_id = match (true) {
                    $var === 'NIT_TERCERO' => $l['T140Nit'],
                    $var === '' => '',
                    default => trim((string) $l['T140NitBeneficiario']),
                };
                if (isset(PAYROLL_PAYEES[$var]) && $var !== trim((string) ($map[$code_text]['T137NitBeneficiario'] ?? ''))) {
                    $staff[$l['T140Nit']] ??= payroll_readstaff($bd, $l['T140Nit']) ?? [];
                    $tax_id = trim((string) ($staff[$l['T140Nit']][PAYROLL_PAYEES[$var][1]] ?? ''));
                    if ($tax_id === '') {
                        throw new PayrollError('Al funcionario ' . $l['T140Nit'] . ' le falta asignar ' . strtolower(PAYROLL_PAYEES[$var][0]) . '.');
                    }
                }
                $account->execute([$company, $year, $acct_code]);
                $flag = $account->fetchColumn();
                if ($flag === false) {
                    throw new PayrollError('La cuenta ' . $acct_code . ' ya no existe en ' . $year . ' o no recibe movimiento.');
                }
                if (trim((string) $flag) === 'S' && $tax_id === '') {
                    throw new PayrollError('La cuenta ' . $acct_code . ' exige tercero y el concepto ' . $code_text . ' no lo trae.');
                }
                if ($tax_id !== '') {
                    $exists->execute([$company, $tax_id]);
                    if (!$exists->fetchColumn()) {
                        throw new PayrollError('El tercero ' . $tax_id . ' no existe.');
                    }
                }
                $detail = trim($row['detail']) ?: trim((string) ($map[$code_text]['T137Nombre'] ?? $code_text));
                $lines[] = [$acct_code, $tax_id, $detail, $side === 'debito' ? $amount : 0, $side === 'credito' ? $amount : 0];
            }
            $total += $cents;
        }
        if (!$lines) {
            throw new PayrollError('Ningún concepto liquidado tiene parametrización contable.');
        }
        $date = $finish->format('d/m/Y');
        $rows = [];
        foreach ($lines as [$acct_code, $tax_id, $detail, $d, $c]) {
            $rows[] = ['cta' => $acct_code, 'debit' => num_legacy($d / 100, 2), 'credit' => num_legacy($c / 100, 2), 'nit' => $tax_id === '' ? ' ' : $tax_id,
                'center' => ' ', 'detail' => text_cut($detail, 100)];
        }
        post_document($bd, $company, $year, PAYROLL_DOCTYPE, $number, $date, 'NOMINA', text_cut('Causación nómina ' . trim((string) $p['T138Nombre']), 255), num_legacy($total / 100, 2), $rows, 1);
        audit($bd, $user, 'NOMINA CONTABILIZA ' . $year . '-' . PAYROLL_DOCTYPE . '-' . $number);
        $bd->commit();
        return ['ok' => 'Contabilizado el documento ' . PAYROLL_DOCTYPE . '-' . $number . ' de ' . $year . ' por ' . number_format($total / 100, 2, ',', '.') . '.'
            . ($without ? ' Sin parametrización contable (no se contabilizaron): ' . implode(', ', $without) . '.' : '')];
    } catch (PayrollError $ex) {
        $bd->rollBack();
        return ['error' => $ex->getMessage()];
    } catch (Throwable $ex) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        error_log('ERROR: [1/2] payroll not posted');
        error_log('ERROR: [2/2] ' . $ex->getMessage() . ' -abort');
        return ['error' => 'No se pudo contabilizar.'];
    } finally {
        payroll_unlock($bd);
    }
}

// ---------------------------------------------------------------- pay slip

// Everything the pay slip needs, or null when the employee has no settlement in the period
function payroll_receipt(PDO $bd, string $period_row, string $tax_id): ?array
{
    $company = company_code($bd);
    $p = payroll_readperiod($bd, $period_row);
    if ($p === null) {
        return null;
    }
    $st = $bd->prepare("SELECT l.*, c.T137Nombre AS nombre, TRIM(c.T137Imprimir) AS imprimir FROM T140LIQUIDACION l
        JOIN T137CONCEPTONOMINA c ON c.T137CodEmpresa = l.T140CodEmpresa AND c.T137Codigo = l.T140CodConcepto
        WHERE l.T140CodEmpresa = ? AND l.T140CodPeriodo = ? AND l.T140Nit = ?
        ORDER BY CAST(l.T140CodConcepto AS UNSIGNED)");
    $st->execute([$company, $p['T138Codigo'], $tax_id]);
    $liquidated = $st->fetchAll();
    if (!$liquidated) {
        return null;
    }
    // A settlement with no concept to print still has its receipt, with zero totals
    $lines = array_values(array_filter($liquidated, static fn(array $l): bool => $l['imprimir'] === 'S'));
    $st = $bd->prepare('SELECT ' . contact_name('t') . ' AS nombre FROM T12TERCERO t WHERE t.T12CodEmpresa = ? AND t.T12Nit = ?');
    $st->execute([$company, $tax_id]);
    $st2 = $bd->prepare('SELECT T10Nombre, T10Nit FROM T10EMPRESA WHERE T10CodEmpresa = ?');
    $st2->execute([$company]);
    $ret = $ded = 0.0;
    foreach ($lines as $l) {
        $ret += payroll_num($l['T140ValorDevengado']);
        $ded += payroll_num($l['T140ValorDeducido']);
    }
    return ['periodo' => $p, 'lineas' => $lines, 'empleado' => (string) $st->fetchColumn(), 'nit' => $tax_id,
        'empresa' => $st2->fetch() ?: ['T10Nombre' => '', 'T10Nit' => ''], 'devengado' => $ret, 'deducido' => $ded];
}

// ---------------------------------------------------------------- employees, novelties and fixed settings

// All employees with their name, active or not
function payroll_allstaff(PDO $bd): array
{
    $st = $bd->prepare('SELECT h.T136Nit, h.T136AsignaBasica, h.T136Activo, h.T136FechaIngreso, ' . contact_name('t') . ' AS nombre
        FROM T136HOJAVIDA h LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = h.T136CodEmpresa AND t.T12Nit = h.T136Nit
        WHERE h.T136CodEmpresa = ? ORDER BY nombre, h.T136Nit');
    $st->execute([company_code($bd)]);
    return $st->fetchAll();
}

function payroll_readstaff(PDO $bd, string $tax_id): ?array
{
    $st = $bd->prepare('SELECT * FROM T136HOJAVIDA WHERE T136CodEmpresa = ? AND T136Nit = ?');
    $st->execute([company_code($bd), $tax_id]);
    return $st->fetch() ?: null;
}

// Cargo and area catalogs for the employee form
function payroll_staffoptions(PDO $bd): array
{
    return ['cargos' => $bd->query('SELECT T134Codigo AS codigo, T134Nombre AS nombre FROM T134CARGO ORDER BY T134Nombre')->fetchAll(),
        'areas' => $bd->query('SELECT T135Codigo AS codigo, T135Nombre AS nombre FROM T135AREA ORDER BY T135Nombre')->fetchAll()];
}

// Creates or updates the payroll file of a person who already exists in Terceros.
// An active employee needs health, occupational risk and compensation fund; pension and cesantias funds are optional.
function payroll_savestaff(PDO $bd, string $user, array $e, bool $fresh_item): array
{
    $company = company_code($bd);
    $tax_id = field($e['nit'] ?? '');
    $assigns = field($e['asigna'] ?? '');
    $activo = ($e['activo'] ?? '') === 'S' ? 'S' : 'N';
    $ingreso = field($e['ingreso'] ?? '');
    $retirement = field($e['retiro'] ?? '');
    $charge = field($e['cargo'] ?? '');
    $area = field($e['area'] ?? '');
    $entities = ['T136NitEPS' => field($e['eps'] ?? ''), 'T136NitARS' => field($e['ars'] ?? ''),
        'T136NitPENSION' => field($e['pension'] ?? ''), 'T136NitCaja' => field($e['caja'] ?? ''), 'T136NitMINEDUC' => field($e['ces'] ?? '')];
    if (!preg_match('/^\d{1,15}$/D', $tax_id)) {
        return ['error' => 'El documento del funcionario debe tener de 1 a 15 números.'];
    }
    if (payroll_one($bd, 'SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?', [$company, $tax_id]) === null) {
        return ['error' => 'El funcionario debe existir antes en Terceros.'];
    }
    if ($assigns === '') {
        $assigns = '0';
    }
    if (payroll_amount($assigns) === null || strlen($assigns) > 15) {
        return ['error' => 'Escriba la asignación básica sin puntos de miles, por ejemplo 1500000.'];
    }
    $assigns = num_legacy(payroll_amount($assigns), 2);
    if (payroll_date($ingreso) === null || ($retirement !== '' && payroll_date($retirement) === null)) {
        return ['error' => 'Las fechas de ingreso y retiro son dd/mm/aaaa; el retiro puede ir vacío.'];
    }
    foreach ($entities as $col => $value) {
        // The pension fund (a pensioner has none) and the cesantias fund may be empty: those concepts are then settled without them
        if ($value === '' && $activo === 'S' && !in_array($col, ['T136NitPENSION', 'T136NitMINEDUC'], true)) {
            return ['error' => 'Un funcionario activo necesita salud, riesgos y caja de compensación asignados.'];
        }
        if ($value !== '' && payroll_one($bd, 'SELECT 1 FROM T12TERCERO WHERE T12CodEmpresa = ? AND T12Nit = ?', [$company, $value]) === null) {
            return ['error' => 'La entidad ' . $value . ' debe existir en Terceros.'];
        }
    }
    foreach ([['T134CARGO', 'T134Codigo', $charge, 'cargo'], ['T135AREA', 'T135Codigo', $area, 'área']] as [$table, $col, $value, $full_name]) {
        if ($value !== '' && payroll_one($bd, "SELECT 1 FROM $table WHERE $col = ?", [$value]) === null) {
            return ['error' => 'El ' . $full_name . ' no existe.'];
        }
    }
    $exists = payroll_readstaff($bd, $tax_id) !== null;
    if ($fresh_item === $exists) {
        return ['error' => $fresh_item ? 'Ese funcionario ya tiene hoja de vida.' : 'El funcionario no existe.'];
    }
    $fields = ['T136AsignaBasica' => $assigns, 'T136Activo' => $activo, 'T136FechaIngreso' => $ingreso,
        'T136FechaRetiro' => $retirement === '' ? '01/01/1900' : $retirement, 'T136CodCargo' => $charge === '' ? ' ' : $charge,
        'T136CodArea' => $area === '' ? ' ' : $area] + array_map(static fn(string $v): string => $v === '' ? ' ' : $v, $entities);
    if ($fresh_item) {
        // Every other column of the previous program's table is written as a blank, like the rest of the application
        $cols = $bd->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'T136HOJAVIDA'")->fetchAll(PDO::FETCH_COLUMN);
        $row = ['T136CodEmpresa' => $company, 'T136Nit' => $tax_id] + $fields;
        foreach ($cols as $c) {
            $row[$c] ??= ' ';
        }
        $bd->prepare('INSERT INTO T136HOJAVIDA (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
            ->execute(array_values($row));
        audit($bd, $user, 'NOMINA FUNCIONARIO ' . $tax_id, '1');
    } else {
        $bd->prepare('UPDATE T136HOJAVIDA SET ' . implode(' = ?, ', array_keys($fields)) . ' = ? WHERE T136CodEmpresa = ? AND T136Nit = ?')
            ->execute([...array_values($fields), $company, $tax_id]);
        audit($bd, $user, 'NOMINA FUNCIONARIO ' . $tax_id);
    }
    return ['ok' => 'El funcionario ' . $tax_id . ' quedó guardado.', 'nit' => $tax_id];
}

// Fixed settings of one employee (T143): the value is settled in every periodic payroll
function payroll_fixed(PDO $bd, string $tax_id): array
{
    $st = $bd->prepare('SELECT f.T143CodConcepto AS codigo, f.T143Valor AS valor, c.T137Nombre AS nombre FROM T143CONFIGURAFUNCIONARIO f
        LEFT JOIN T137CONCEPTONOMINA c ON c.T137CodEmpresa = f.T143CodEmpresa AND c.T137Codigo = f.T143CodConcepto
        WHERE f.T143CodEmpresa = ? AND f.T143Nit = ? ORDER BY CAST(f.T143CodConcepto AS UNSIGNED)');
    $st->execute([company_code($bd), $tax_id]);
    return $st->fetchAll();
}

// Concepts that take a novelty or a fixed setting (all of them: the value replaces a formula too)
function payroll_valueitems(PDO $bd): array
{
    return payroll_items($bd);
}

// Saves ($valor given) or removes ($valor null) the fixed setting of a concept for an employee
function payroll_savefixed(PDO $bd, string $user, string $tax_id, string $concept, ?string $value): array
{
    $company = company_code($bd);
    if (payroll_readstaff($bd, $tax_id) === null) {
        return ['error' => 'El funcionario no existe.'];
    }
    $c = payroll_items($bd)[payroll_code($concept)] ?? null;
    if ($c === null) {
        return ['error' => 'Elija un concepto que exista.'];
    }
    if ($value !== null && (payroll_amount($value) === null || strlen($value) > 15)) {
        return ['error' => 'Escriba el valor sin puntos de miles, por ejemplo 200000.'];
    }
    $value = $value === null ? null : num_legacy(payroll_amount($value), 2);
    // Delete and insert go together: if the insert fails the old setting stays
    return in_transaction($bd, function () use ($bd, $user, $company, $tax_id, $c, $value) {
        $bd->prepare('DELETE FROM T143CONFIGURAFUNCIONARIO WHERE T143CodEmpresa = ? AND T143Nit = ? AND T143CodConcepto = ?')->execute([$company, $tax_id, $c['T137Codigo']]);
        if ($value === null) {
            audit($bd, $user, 'NOMINA CONFIGURACION ' . $tax_id . '-' . $c['T137Codigo'], '3');
            return ['ok' => 'La configuración fija quedó quitada.'];
        }
        $bd->prepare("INSERT INTO T143CONFIGURAFUNCIONARIO (T143CodEmpresa, T143Nit, T143CodConcepto, T143Valor, T143Cuotas) VALUES (?, ?, ?, ?, '0')")
            ->execute([$company, $tax_id, $c['T137Codigo'], $value]);
        audit($bd, $user, 'NOMINA CONFIGURACION ' . $tax_id . '-' . $c['T137Codigo']);
        return ['ok' => 'La configuración fija quedó guardada.'];
    }, 'No se pudo guardar la configuración.');
}

// Novelties of a period (T139), with employee and concept names
function payroll_novelties(PDO $bd, string $period_row): array
{
    $st = $bd->prepare('SELECT n.T139Nit AS nit, n.T139CodConcepto AS codigo, n.T139Valor AS valor, n.T139Observacion AS obs, ' . contact_name('t') . ' AS nombre, c.T137Nombre AS concepto
        FROM T139NOVEDAD n LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = n.T139CodEmpresa AND t.T12Nit = n.T139Nit
        LEFT JOIN T137CONCEPTONOMINA c ON c.T137CodEmpresa = n.T139CodEmpresa AND c.T137Codigo = n.T139CodConcepto
        WHERE n.T139CodEmpresa = ? AND n.T139CodPeriodo = ? ORDER BY nombre, CAST(n.T139CodConcepto AS UNSIGNED)');
    $st->execute([company_code($bd), $period_row]);
    return $st->fetchAll();
}

// Saves ($valor given) or removes ($valor null) a novelty. A blocked or posted period is read only.
function payroll_savenovelty(PDO $bd, string $user, string $period_row, string $tax_id, string $concept, ?string $value, string $obs): array
{
    $company = company_code($bd);
    if (payroll_readstaff($bd, $tax_id) === null) {
        return ['error' => 'El funcionario no tiene hoja de vida.'];
    }
    $c = payroll_items($bd)[payroll_code($concept)] ?? null;
    if ($c === null) {
        return ['error' => 'Elija un concepto que exista.'];
    }
    $obs = $obs === '' ? ' ' : $obs;
    if (text_len($obs) > 255) {
        return ['error' => 'La observación admite hasta 255 caracteres.'];
    }
    if ($value !== null && (payroll_amount($value) === null || strlen($value) > 15)) {
        return ['error' => 'Escriba el valor sin puntos de miles, por ejemplo 200000.'];
    }
    $value = $value === null ? null : num_legacy(payroll_amount($value), 2);
    if (!payroll_lock($bd)) {
        return ['error' => 'El sistema está ocupado. Intente de nuevo.'];
    }
    try {
        return in_transaction($bd, function () use ($bd, $company, $tax_id, $period_row, $c, $value, $obs, $user) {
            $p = payroll_readperiod($bd, $period_row);
            if ($p === null) {
                return ['error' => 'El período no existe.'];
            }
            if (trim((string) $p['T138Bloqueado']) === 'S' || payroll_posted($bd, $p)) {
                return ['error' => 'El período está bloqueado o contabilizado; sus novedades son de solo consulta.'];
            }
            if (payroll_advance_holds($bd, $p['T138Codigo'], $tax_id, $c['T137Codigo'])) {
                return ['error' => 'Ese descuento viene de vales de anticipo; agregue o anule un vale.'];
            }
            $bd->prepare('DELETE FROM T139NOVEDAD WHERE T139CodEmpresa = ? AND T139Nit = ? AND T139CodPeriodo = ? AND T139CodConcepto = ?')
                ->execute([$company, $tax_id, $p['T138Codigo'], $c['T137Codigo']]);
            if ($value === null) {
                audit($bd, $user, 'NOMINA NOVEDAD ' . $p['T138Codigo'] . '-' . $tax_id . '-' . $c['T137Codigo'], '3');
                return ['ok' => 'La novedad quedó quitada. Vuelva a liquidar para aplicarla.'];
            }
            $bd->prepare('INSERT INTO T139NOVEDAD (T139CodEmpresa, T139Nit, T139CodPeriodo, T139CodConcepto, T139Valor, T139Observacion) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$company, $tax_id, $p['T138Codigo'], $c['T137Codigo'], $value, $obs]);
            audit($bd, $user, 'NOMINA NOVEDAD ' . $p['T138Codigo'] . '-' . $tax_id . '-' . $c['T137Codigo']);
            return ['ok' => 'La novedad quedó guardada. Vuelva a liquidar para aplicarla.'];
        }, 'No se pudo guardar la novedad.');
    } finally {
        payroll_unlock($bd);
    }
}
