<?php
// Controlador frontal de SORI: toda solicitud que no sea un archivo estático llega aquí
// FILE: publico/index.php
declare(strict_types=1);

$ruta = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';

// Servidor integrado de PHP (pruebas): deja que sirva los archivos estáticos
if (PHP_SAPI === 'cli-server' && $ruta !== '/' && is_file(__DIR__ . $ruta)
    && !str_ends_with($ruta, '.php')) {
    return false;
}

require __DIR__ . '/../aplicacion/biblioteca.php';
require __DIR__ . '/../aplicacion/escritura.php';
require __DIR__ . '/../aplicacion/factura.php';
require __DIR__ . '/../aplicacion/abono.php';
require __DIR__ . '/../aplicacion/devolucion_venta.php';
require __DIR__ . '/../aplicacion/compra.php';
require __DIR__ . '/../aplicacion/devolucion_compra.php';
require __DIR__ . '/../aplicacion/tercero.php';
require __DIR__ . '/../aplicacion/producto.php';
require __DIR__ . '/../aplicacion/pago_proveedor.php';
require __DIR__ . '/../aplicacion/movimiento.php';
require __DIR__ . '/../aplicacion/impresion.php';
require __DIR__ . '/../aplicacion/consultador.php';
require __DIR__ . '/../aplicacion/seguridad.php';

// Las fechas siguen la zona horaria que el instalador detectó en el servidor
if (!@date_default_timezone_set(entorno()['ZONA_HORARIA'] ?? 'UTC')) {
    error_log('sori: ZONA_HORARIA no válida en la configuración');
    fallar(500, 'Error de configuración');
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' https://cdnjs.cloudflare.com; font-src https://cdnjs.cloudflare.com; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'");

abrir_sesion();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$modulos = require __DIR__ . '/../aplicacion/modulos.php';

// Ingreso y salida
if ($ruta === '/ingresar') {
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $error = ingresar(trim((string) ($_POST['usuario'] ?? '')), (string) ($_POST['clave'] ?? ''));
            if ($error === null) {
                redirigir('/');
            }
        }
    }
    vista('ingreso', ['error' => $error]);
    exit;
}
if ($ruta === '/salir' && $method === 'POST') {
    if (csrf_valido()) {
        $_SESSION = [];
        session_destroy();
    }
    redirigir('/ingresar');
}

$u = exigir_sesion();
$es_super = $u['codigo_cliente'] === null;

// Administrador de la plataforma: gestiona clientes, no tiene datos de cliente
if ($ruta === '/admin') {
    if (!$es_super) {
        fallar(403, 'Prohibido');
    }
    $clientes = bd()->query(
        'SELECT c.codigo_cliente, c.nombre, c.activo, c.creado,
                (SELECT COUNT(*) FROM sori_usuarios u WHERE u.cliente_id = c.id) AS usuarios
         FROM sori_clientes c ORDER BY c.nombre'
    )->fetchAll();
    vista('admin', ['u' => $u, 'clientes' => $clientes]);
    exit;
}
if ($es_super) {
    redirigir('/admin');
}

if ($ruta === '/') {
    $conteo = static function (string $tabla): ?int {
        try {
            return (int) bd_cliente()->query('SELECT COUNT(*) FROM `' . $tabla . '`')->fetchColumn();
        } catch (PDOException) {
            return null;
        }
    };
    vista('inicio', ['u' => $u, 'modulos' => array_values(array_filter($modulos, static fn($x) => permiso($x['id'], 'consultar'))), 'conteo' => $conteo]);
    exit;
}

if ($ruta === '/informes' && $method === 'GET') {
    permiso('informes', 'consultar') || fallar(403, 'Prohibido');
    require __DIR__ . '/../aplicacion/informes.php';
    $opciones = informe_opciones();
    $clase = campo($_GET['informe'] ?? 'ventas');
    if (!isset($opciones[$clase])) {
        fallar(404, 'No encontrado');
    }

    $hoy = new DateTimeImmutable('today');
    $usar_desde = in_array($clase, ['ventas', 'clientes', 'articulos', 'recaudos', 'movimientos', 'banco_revision', 'libro', 'prueba', 'ventas_vendedor', 'ventas_tipo', 'ventas_vendedor_tipo', 'facturas_resumen', 'impacto', 'rotacion', 'iva_ventas', 'cierre_caja', 'diario', 'devoluciones_clientes', 'comision_contado', 'comision_credito', 'comision_recaudo', 'comision_articulo', 'compras_fecha'], true);
    $usar_codigo = !in_array($clase, ['ventas_vendedor', 'ventas_tipo', 'ventas_vendedor_tipo', 'iva_ventas', 'cierre_caja', 'diario', 'comision_contado', 'comision_credito', 'comision_recaudo', 'comision_articulo'], true);
    $usar_hasta = $usar_desde || in_array($clase, ['balance', 'cargue'], true);
    $desde = $usar_desde ? campo($_GET['desde'] ?? $hoy->format('Y-01-01')) : '';
    $hasta = $usar_hasta ? campo($_GET['hasta'] ?? $hoy->format('Y-m-d')) : '';
    $codigo = campo($_GET['codigo'] ?? '');
    $codigo_etiqueta = match ($clase) {
        'articulos', 'inventario', 'movimientos', 'impacto', 'rotacion', 'devoluciones_clientes' => 'Código de producto',
        'cargue' => 'Prefijo-factura inicial-factura final',
        'compras_fecha' => 'Documento del proveedor',
        'libro', 'prueba', 'balance' => 'Prefijo de cuenta',
        'pagos' => 'Documento del proveedor',
        'banco_revision' => 'Cuenta contable',
        default => 'Documento del cliente',
    };
    $query = ['informe' => $clase, 'desde' => $desde, 'hasta' => $hasta, 'codigo' => $codigo];
    $filtro_etiquetas = $clase === 'recaudos' ? ['vendedor' => 'Vendedor', 'departamento' => 'Departamento', 'ciudad' => 'Ciudad'] : [];
    if (in_array($clase, ['ventas_vendedor', 'ventas_tipo', 'ventas_vendedor_tipo', 'impacto', 'cierre_caja', 'diario', 'comision_contado', 'comision_credito', 'comision_recaudo', 'comision_articulo'], true)) {
        $filtro_etiquetas = ['vendedor' => 'Código de vendedor'];
    } elseif ($clase === 'facturas_resumen') {
        $filtro_etiquetas = ['forma' => 'Forma de pago'];
    }
    $filtros = [];
    foreach ($filtro_etiquetas as $clave => $etiqueta) {
        $filtros[$clave] = campo($_GET[$clave] ?? '');
    }
    if ($clase === 'banco_revision') {
        $estado = campo($_GET['estado'] ?? '');
        $filtros['estado'] = in_array($estado, ['pendiente', 'conciliado'], true) ? $estado : '';
    }
    $query += $filtros;
    $exportar = campo($_GET['exportar'] ?? '');
    $datos = null;
    $error = null;
    $demasiados = false;
    if (($usar_desde && !informe_fecha($desde)) || ($usar_hasta && !informe_fecha($hasta))
        || ($usar_desde && $desde > $hasta) || ($clase === 'prueba' && substr($desde, 0, 4) !== substr($hasta, 0, 4))) {
        $error = 'Período no válido.';
    } elseif (largo_texto($codigo) > 20 || array_filter($filtros, static fn($valor) => largo_texto($valor) > 20)) {
        $error = 'Código no válido.';
    } elseif ($clase === 'banco_revision' && $codigo === '') {
        $error = 'Indique la cuenta contable.';
    } elseif (in_array($clase, ['movimientos', 'impacto'], true) && $codigo === '') {
        $error = 'Indique el código del producto.';
    } elseif ($clase === 'cargue' && !preg_match('/^[A-Za-z0-9]{1,5}-\d{1,10}-\d{1,10}$/', $codigo)) {
        $error = 'Use prefijo-factura inicial-factura final, por ejemplo 1-100-120.';
    } else {
        $datos = informe_datos(bd_cliente(), $clase, $desde ?: '1900-01-01', $hasta ?: $hoy->format('Y-m-d'), $codigo, $filtros);
        $demasiados = count($datos['filas']) > INFORME_FILAS_LIMITE;
        if ($demasiados) {
            $error = 'El informe supera 30.000 filas. Ajuste los filtros.';
            $datos = null;
        }
    }

    if ($exportar !== '') {
        if ($error !== null) {
            fallar(422, $error);
        }
        if (!in_array($exportar, ['xlsx', 'pdf'], true)) {
            fallar(404, 'No encontrado');
        }
        permiso('informes', 'imprimir') || fallar(403, 'Prohibido');
        require __DIR__ . '/../aplicacion/informe_exportar.php';
        $encabezados = array_map(static fn($col): string => $col[0], $datos['columnas']);
        $context = implode(' · ', array_filter([$desde, $hasta, $codigo, $datos['nota']], 'strlen'));
        $contenido = $exportar === 'xlsx'
            ? informe_xlsx($encabezados, $datos['filas'], $datos['columnas'])
            : informe_pdf($opciones[$clase], $context, $encabezados, $datos['filas']);
        header('Content-Type: ' . ($exportar === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
        header('Content-Disposition: attachment; filename="sori-' . $clase . '.' . $exportar . '"');
        header('Cache-Control: no-store');
        echo $contenido;
        exit;
    }
    vista('informes', compact('opciones', 'clase', 'usar_codigo', 'usar_desde', 'usar_hasta', 'desde', 'hasta', 'codigo', 'codigo_etiqueta', 'query', 'datos', 'error', 'demasiados', 'filtro_etiquetas', 'filtros'));
    exit;
}

if ($ruta === '/modulo/contabilidad/nuevo' || $ruta === '/modulo/contabilidad/periodos') {
    permiso('contabilidad', 'grabar') || fallar(403, 'Prohibido');
    require __DIR__ . '/../aplicacion/informes.php';
    require __DIR__ . '/../aplicacion/contabilidad.php';
    $periodos = $ruta === '/modulo/contabilidad/periodos';
    $empresa = empresa_codigo(bd_cliente());
    $error = null;
    $anterior = $method === 'POST' ? $_POST : [];
    $fecha = campo($anterior['fecha'] ?? $_GET['fecha'] ?? date('Y-m-d'));
    $mes = campo($anterior['mes'] ?? date('Y-m'));
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } elseif ($periodos) {
            $alcance = campo($_POST['alcance'] ?? 'mes');
            $periodo = $alcance === 'dia' ? campo($_POST['dia'] ?? '') : $mes;
            $error = contabilidad_periodo_fijar(bd_cliente(), $u['usuario'], $periodo, $alcance, campo($_POST['accion'] ?? ''));
            if ($error === null) {
                $_SESSION['aviso'] = 'Período actualizado.';
                redirigir($ruta);
            }
        } else {
            $resultado = manual_contabilidad_guardar(bd_cliente(), $u['usuario'], $_POST);
            if (isset($resultado['claves'])) {
                redirigir('/modulo/contabilidad/ver?' . http_build_query($resultado['claves']));
            }
            $error = $resultado['error'];
        }
    }
    if (!informe_fecha($fecha)) {
        $error ??= 'Fecha no válida.';
        $fecha = date('Y-m-d');
    }
    $meses = $periodos ? contabilidad_meses(bd_cliente(), $empresa) : [];
    $tipos = $periodos ? [] : manual_contabilidad_tipos(bd_cliente(), $empresa, substr($fecha, 0, 4));
    $dias = $periodos ? contabilidad_dias(bd_cliente(), $empresa) : [];
    vista('contabilidad_formulario', compact('periodos', 'error', 'anterior', 'fecha', 'mes', 'meses', 'dias', 'tipos'));
    exit;
}

// Consultas del formulario de cotización. Solo un editor escribe, así que solo un editor busca.
if ($ruta === '/api/buscar') {
    (permiso('facturas', 'grabar') || permiso('cotizaciones', 'grabar')) || fallar(403, 'Prohibido');
    $q = trim((string) ($_GET['q'] ?? ''));
    $tipo = (string) ($_GET['tipo'] ?? '');
    $res = [];
    if ($q !== '' && largo_texto($q) <= 60) {
        $res = match ($tipo) {
            'tercero' => buscar_terceros(bd_cliente(), $q),
            'articulo' => buscar_articulos(bd_cliente(), $q, campo($_GET['lista'] ?? '') ?: '1'),
            default => [],
        };
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

// Cotización o factura nueva. Solo un editor escribe.
$nuevo_rutas = [
    '/modulo/cotizaciones/nuevo' => [
        'modulo' => 'cotizaciones', 'guardar' => 'cotizacion_guardar', 'vista' => '/modulo/cotizaciones/ver',
        'tabla' => ['T638COTIZACION', 'T638Prefijo'],
        'documento' => ['ruta' => '/modulo/cotizaciones/nuevo', 'titulo' => 'Nueva cotización', 'articulos' => 'Ítems de la cotización', 'button' => 'Guardar cotización'],
    ],
    '/modulo/facturas/nuevo' => [
        'modulo' => 'facturas', 'guardar' => 'factura_guardar', 'vista' => '/modulo/facturas/ver',
        'tabla' => ['T604FACTURA', 'T604Prefijo'],
        'documento' => ['ruta' => '/modulo/facturas/nuevo', 'titulo' => 'Nueva factura', 'articulos' => 'Ítems de la factura', 'button' => 'Guardar factura', 'desbloqueo' => true],
    ],
];
if (isset($nuevo_rutas[$ruta])) {
    permiso($nuevo_rutas[$ruta]['modulo'], 'grabar') || fallar(403, 'Prohibido');
    $nuevo = $nuevo_rutas[$ruta];
    $modulo = current(array_filter($modulos, static fn($x) => $x['id'] === $nuevo['modulo']));
    $anterior = null;
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $anterior = $_POST;
        } else {
            $r = $nuevo['guardar'](bd_cliente(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                if (!empty($r['aviso'])) {
                    $_SESSION['aviso'] = $r['aviso'];
                }
                redirigir($nuevo['vista'] . '?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $anterior = $_POST;
        }
    }
    vista('documento_nuevo', [
        'u' => $u, 'modulo' => $modulo, 'opciones' => documento_opciones(bd_cliente(), $nuevo['tabla'][0], $nuevo['tabla'][1]),
        'anterior' => $anterior, 'error' => $error, 'documento' => $nuevo['documento'],
    ]);
    exit;
}

// Nuevo abono recibido en una factura a crédito
if ($ruta === '/modulo/cobros/nuevo') {
    permiso('cobros', 'grabar') || fallar(403, 'Prohibido');
    $modulo = current(array_filter($modulos, static fn($x) => $x['id'] === 'cobros'));
    $anterior = null;
    $error = null;
    $q = ['p' => campo($_GET['p'] ?? $_POST['prefijo'] ?? ''), 'n' => campo($_GET['n'] ?? $_POST['numero'] ?? '')];
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $anterior = $_POST;
        } else {
            $r = abono_guardar(bd_cliente(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = $r['aviso'] ?? 'El abono quedó registrado.';
                redirigir('/modulo/cobros/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $anterior = $_POST;
        }
    }
    $factura = $q['p'] !== '' && $q['n'] !== '' ? factura_for_abono(bd_cliente(), empresa_codigo(bd_cliente()), $q['p'], $q['n']) : null;
    vista('abono_nuevo', ['u' => $u, 'modulo' => $modulo, 'opciones' => abono_opciones(bd_cliente()), 'factura' => $factura, 'q' => $q, 'anterior' => $anterior, 'error' => $error]);
    exit;
}

// Tercero nuevo y editado. Solo un editor escribe.
if ($ruta === '/modulo/terceros/nuevo' || $ruta === '/modulo/terceros/editar') {
    permiso('terceros', 'grabar') || fallar(403, 'Prohibido');
    $modulo = current(array_filter($modulos, static fn($x) => $x['id'] === 'terceros'));
    $editar = $ruta === '/modulo/terceros/editar';
    $empresa_id = empresa_codigo(bd_cliente());
    $anterior = null;
    $error = null;
    if ($editar) {
        $nit = campo($_GET['k1'] ?? $_POST['nit'] ?? '');
        $actual_fila = tercero_leer(bd_cliente(), $empresa_id, $nit);
        $actual_fila !== null || fallar(404, 'No encontrado');
        $anterior = $actual_fila;
    }
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $anterior = $_POST;
        } else {
            $r = tercero_guardar(bd_cliente(), $u['usuario'], $_POST, !$editar);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = 'El tercero quedó guardado.';
                redirigir('/modulo/terceros/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $anterior = $_POST + ($editar ? ['digito_verificacion' => $actual_fila['digito_verificacion']] : []);
        }
    }
    vista('tercero_formulario', ['u' => $u, 'modulo' => $modulo, 'opciones' => tercero_opciones(bd_cliente()), 'anterior' => $anterior, 'error' => $error, 'editar' => $editar]);
    exit;
}

// Producto o servicio nuevo y editado. Solo un editor escribe.
if ($ruta === '/modulo/productos/nuevo' || $ruta === '/modulo/productos/editar') {
    permiso('productos', 'grabar') || fallar(403, 'Prohibido');
    $modulo = current(array_filter($modulos, static fn($x) => $x['id'] === 'productos'));
    $editar = $ruta === '/modulo/productos/editar';
    $anterior = null;
    $error = null;
    if ($editar) {
        $actual_fila = producto_leer(bd_cliente(), empresa_codigo(bd_cliente()), campo($_GET['k1'] ?? $_POST['codigo'] ?? ''));
        $actual_fila !== null || fallar(404, 'No encontrado');
        $anterior = $actual_fila;
    }
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $anterior = $_POST;
        } else {
            $r = producto_guardar(bd_cliente(), $u['usuario'], $_POST, !$editar);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = 'El producto quedó guardado.';
                redirigir('/modulo/productos/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $anterior = $_POST;
        }
    }
    vista('producto_formulario', ['u' => $u, 'modulo' => $modulo, 'opciones' => producto_opciones(bd_cliente()), 'anterior' => $anterior, 'error' => $error, 'editar' => $editar]);
    exit;
}

// Nuevo pago a un proveedor en una compra a crédito
if ($ruta === '/modulo/pagos/nuevo') {
    permiso('pagos', 'grabar') || fallar(403, 'Prohibido');
    $modulo = current(array_filter($modulos, static fn($x) => $x['id'] === 'pagos'));
    $anterior = null;
    $error = null;
    $q = ['y' => campo($_GET['y'] ?? $_POST['anio'] ?? ''), 't' => campo($_GET['t'] ?? $_POST['tipo'] ?? ''), 'n' => campo($_GET['n'] ?? $_POST['numero'] ?? '')];
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $anterior = $_POST;
        } else {
            $r = pago_proveedor_guardar(bd_cliente(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = $r['aviso'] ?? 'El pago quedó registrado.';
                redirigir('/modulo/pagos/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $anterior = $_POST;
        }
    }
    $compra = $q['t'] !== '' && $q['n'] !== '' ? compra_documento(bd_cliente(), empresa_codigo(bd_cliente()), $q['t'], $q['n'], $q['y']) : null;
    $opciones = compra_opciones(bd_cliente()) + ['accounts' => bd_cliente()->query("SELECT T627Codigo AS codigo, T627Nombre AS nombre FROM T627BANCO WHERE T627Activo = 'S' ORDER BY T627Nombre")->fetchAll()];
    vista('pago_proveedor_nuevo', ['u' => $u, 'modulo' => $modulo, 'opciones' => $opciones, 'compra' => $compra, 's' => $compra ? compra_balance(bd_cliente(), empresa_codigo(bd_cliente()), $compra) : null, 'q' => $q, 'anterior' => $anterior, 'error' => $error]);
    exit;
}

// Nueva entrada o salida de inventario, o nuevo traslado entre bodegas. Solo un editor escribe.
$rutas_movimiento = ['/modulo/inventario/entrada' => 'entrada', '/modulo/inventario/salida' => 'salida', '/modulo/traslados/nuevo' => 'traslado'];
if (isset($rutas_movimiento[$ruta])) {
    $clase = $rutas_movimiento[$ruta];
    $modulo_id = $clase === 'traslado' ? 'traslados' : 'inventario';
    permiso($modulo_id, 'grabar') || fallar(403, 'Prohibido');
    $modulo = current(array_filter($modulos, static fn($x) => $x['id'] === $modulo_id));
    $anterior = null;
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $anterior = $_POST;
        } else {
            $r = $clase === 'traslado'
                ? traslado_guardar(bd_cliente(), $u['usuario'], $_POST)
                : movimiento_guardar(bd_cliente(), $u['usuario'], $_POST, $clase);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = $r['aviso'];
                redirigir($clase === 'traslado' ? '/modulo/traslados/ver?' . http_build_query($r['claves']) : '/modulo/inventario');
            }
            $error = $r['error'];
            $anterior = $_POST;
        }
    }
    vista('movimiento_nuevo', ['u' => $u, 'modulo' => $modulo, 'clase' => $clase, 'ruta' => $ruta, 'opciones' => movimiento_opciones(bd_cliente()), 'anterior' => $anterior, 'error' => $error]);
    exit;
}

// Seguridad del cliente: usuarios, grupos y permisos por módulo. Solo el administrador del cliente.
if ($ruta === '/seguridad') {
    es_administrador() || fallar(403, 'Prohibido');
    $cliente_id = (int) $u['cliente_id'];
    $modulos_permiso = modulos_permiso($modulos);
    $aviso_seguridad = null;
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $accion = campo($_POST['accion'] ?? '');
            $grupos_post = array_map('intval', (array) ($_POST['grupos'] ?? []));
            if ($accion === 'usuario_crear') {
                $error = usuario_crear($cliente_id, campo($_POST['usuario'] ?? ''), campo($_POST['nombre'] ?? ''), (string) ($_POST['clave'] ?? ''), campo($_POST['rol'] ?? ''), $grupos_post);
                $aviso_seguridad = $error === null ? 'Usuario creado.' : null;
            } elseif ($accion === 'usuario_actualizar') {
                $error = usuario_actualizar($cliente_id, (int) ($_POST['id'] ?? 0), (int) $u['id'], campo($_POST['nombre'] ?? ''), campo($_POST['rol'] ?? ''), ($_POST['activo'] ?? '') === '1', (string) ($_POST['clave'] ?? ''), $grupos_post);
                $aviso_seguridad = $error === null ? 'Usuario actualizado.' : null;
            } elseif ($accion === 'grupo_crear') {
                $nombre_grupo = campo($_POST['nombre'] ?? '');
                if ($nombre_grupo === '' || largo_texto($nombre_grupo) > 50) {
                    $error = 'Indique el nombre del grupo, de hasta 50 caracteres.';
                } else {
                    try {
                        bd()->prepare('INSERT INTO sori_grupos (cliente_id, nombre) VALUES (?, ?)')->execute([$cliente_id, $nombre_grupo]);
                        $aviso_seguridad = 'Grupo creado.';
                    } catch (PDOException) {
                        $error = 'Ya existe un grupo con ese nombre.';
                    }
                }
            } elseif ($accion === 'grupo_permisos') {
                $grupo_id = (int) ($_POST['id'] ?? 0);
                if (grupo_valido($cliente_id, $grupo_id)) {
                    bd()->beginTransaction();
                    permisos_grupo_guardar($grupo_id, (array) ($_POST['p'] ?? []), $modulos_permiso);
                    bd()->commit();
                    $aviso_seguridad = 'Permisos guardados.';
                } else {
                    $error = 'Grupo no encontrado.';
                }
            } elseif ($accion === 'grupo_eliminar') {
                $grupo_id = (int) ($_POST['id'] ?? 0);
                if (grupo_valido($cliente_id, $grupo_id)) {
                    bd()->prepare('DELETE FROM sori_grupos WHERE cliente_id = ? AND id = ?')->execute([$cliente_id, $grupo_id]);
                    $aviso_seguridad = 'Grupo eliminado.';
                } else {
                    $error = 'Grupo no encontrado.';
                }
            } elseif ($accion === 'grupos_importar') {
                try {
                    $aviso_seguridad = grupos_importar(bd_cliente(), $cliente_id, $modulos_permiso) . ' grupos traídos del programa anterior.';
                } catch (Throwable $ex) {
                    error_log('sori: grupos del programa anterior no importados: ' . $ex->getMessage());
                    $error = 'No se pudieron traer los grupos del programa anterior.';
                }
            }
        }
    }
    $grupo_editar = isset($_GET['grupo']) && grupo_valido($cliente_id, (int) $_GET['grupo']) ? (int) $_GET['grupo'] : null;
    if ($method === 'POST' && ($_POST['accion'] ?? '') === 'grupo_permisos' && $error === null) {
        $grupo_editar = (int) ($_POST['id'] ?? 0);
    }
    vista('seguridad', ['u' => $u, 'modulos_permiso' => $modulos_permiso, 'usuarios' => usuarios_cliente($cliente_id), 'grupos' => grupos_cliente($cliente_id),
        'grupo_editar' => $grupo_editar, 'permisos_editar' => $grupo_editar ? permisos_grupo($grupo_editar) : [], 'error' => $error, 'aviso_seguridad' => $aviso_seguridad]);
    exit;
}

// Consultador: consultas de solo lectura armadas por el usuario, que puede guardar y descargar en CSV
if ($ruta === '/consultador') {
    permiso('consultador', 'consultar') || fallar(403, 'Prohibido');
    $bd_cliente = bd_cliente();
    $cliente_id = (int) ($u['cliente_id'] ?? 0);
    $esquema = consultador_esquema($bd_cliente);
    $definicion = ['tablas' => [], 'campos' => [], 'condiciones' => []];
    $resultado = null;
    $error = null;
    $aviso_consulta = null;
    if ($method === 'GET' && isset($_GET['id'])) {
        $guardada = consulta_guardada($cliente_id, (int) $_GET['id']);
        $guardada !== null || fallar(404, 'No encontrado');
        $definicion = consultador_definicion((array) json_decode($guardada['definicion'], true));
        $_POST = [];
    } elseif ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $definicion = consultador_definicion_formulario($_POST);
            $accion = campo($_POST['accion'] ?? 'actualizar');
            if ($accion === 'eliminar' && permiso('consultador', 'grabar')) {
                bd()->prepare('DELETE FROM sori_consultas WHERE cliente_id = ? AND id = ?')->execute([$cliente_id, (int) ($_POST['id'] ?? 0)]);
                redirigir('/consultador');
            }
            if ($accion === 'guardar') {
                $construida = consultador_construir($esquema, $definicion);
                $error = permiso('consultador', 'grabar') ? ($construida['error'] ?? consulta_guardar($cliente_id, $u['usuario'], campo($_POST['nombre'] ?? ''), $definicion)) : 'Solo un editor guarda consultas.';
                $aviso_consulta = $error === null ? 'Consulta guardada.' : null;
            } elseif (in_array($accion, ['consultar', 'csv'], true)) {
                $construida = consultador_construir($esquema, $definicion);
                if (isset($construida['error'])) {
                    $error = $construida['error'];
                } else {
                    $resultado = consultador_ejecutar($bd_cliente, $construida);
                    $error = $resultado['error'] ?? null;
                    if ($error === null && $accion === 'csv') {
                        header('Content-Type: text/csv; charset=utf-8');
                        header('Content-Disposition: attachment; filename="consulta-sori.csv"');
                        header('Cache-Control: no-store');
                        echo consultador_csv($resultado['titulos'], $resultado['filas']);
                        exit;
                    }
                }
            }
        }
    }
    vista('consultador', ['u' => $u, 'esquema' => $esquema, 'definicion' => $definicion, 'resultado' => $resultado, 'error' => $error, 'aviso_consulta' => $aviso_consulta,
        'guardadas' => $cliente_id > 0 ? consultas_guardadas($cliente_id) : []]);
    exit;
}

// Imprimir una factura: la pantalla de formato y registradora (GET) y la impresión (POST)
if ($ruta === '/modulo/facturas/imprimir') {
    $entrada = $method === 'POST' ? $_POST : $_GET;
    $empresa_id = empresa_codigo(bd_cliente());
    $claves = ['k0' => $empresa_id, 'k1' => campo($entrada['k1'] ?? ''), 'k2' => campo($entrada['k2'] ?? '')];
    $datos = factura_para_imprimir(bd_cliente(), $empresa_id, $claves['k1'], $claves['k2']);
    $datos !== null || fallar(404, 'No encontrado');
    permiso('facturas', 'imprimir') || fallar(403, 'Prohibido');
    ($datos['factura']['T604Impresa'] ?? 'N') !== 'S' || permiso('facturas', 'reimprimir') || fallar(403, 'Prohibido');
    $registradora = ($datos['empresa']['T10ManejaRegistradora'] ?? 'N') === 'S';
    $error = null;
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
        } else {
            $formato = campo($entrada['formato'] ?? '');
            isset(FORMATOS_FACTURA[$formato]) || fallar(404, 'No encontrado');
            $recibido = $registradora ? decimal_positivo($entrada['recibido'] ?? '', true) : null;
            {
                $pdo = bd_cliente();
                $pdo->beginTransaction();
                factura_marcar_impresa($pdo, $u['usuario'], $datos['factura']);
                $pdo->commit();
            }
            require __DIR__ . '/../aplicacion/vistas/factura_imprimir.php';
            exit;
        }
    }
    vista('factura_caja', ['u' => $u, 'modulo' => current(array_filter($modulos, static fn($x) => $x['id'] === 'facturas')), 'datos' => $datos, 'claves' => $claves, 'registradora' => $registradora, 'error' => $error]);
    exit;
}

// Nueva compra a un proveedor
if ($ruta === '/modulo/compras/nuevo' || $ruta === '/modulo/pedidos/nuevo') {
    $pedido = $ruta === '/modulo/pedidos/nuevo';
    $modulo_id = $pedido ? 'pedidos' : 'compras';
    require __DIR__ . '/../aplicacion/pedido.php';
    permiso($modulo_id, 'grabar') || fallar(403, 'Prohibido');
    $modulo = current(array_filter($modulos, static fn($x) => $x['id'] === $modulo_id));
    $anterior = null;
    $error = null;
    if (!$pedido && $method === 'GET' && isset($_GET['pedido'], $_GET['anio'])) {
        $anterior = pedido_compra_valores(bd_cliente(), campo($_GET['anio']), campo($_GET['pedido']));
        if ($anterior === null) {
            fallar(404, 'No encontrado');
        }
    }
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $anterior = $_POST;
        } else {
            $r = $pedido ? pedido_guardar(bd_cliente(), $u['usuario'], $_POST) : compra_guardar(bd_cliente(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                redirigir('/modulo/' . $modulo_id . '/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $anterior = $_POST;
        }
    }
    $pedido_filtros = [];
    $pedido_resultados = null;
    if (!$pedido && $method === 'GET' && isset($_GET['buscar_pedido'])) {
        foreach (['numero', 'proveedor', 'fecha', 'concepto'] as $clave) {
            $pedido_filtros[$clave] = campo($_GET[$clave] ?? '');
        }
        $pedido_resultados = pedido_busqueda(bd_cliente(), $pedido_filtros);
    }
    vista('compra_nueva', ['u' => $u, 'modulo' => $modulo, 'opciones' => compra_opciones(bd_cliente()),
        'anterior' => $anterior, 'error' => $error, 'pedido' => $pedido,
        'pedido_filtros' => $pedido_filtros, 'pedido_resultados' => $pedido_resultados]);
    exit;
}

// Nueva devolución de mercancía a un proveedor
if ($ruta === '/modulo/compras/devolucion') {
    permiso('compras', 'grabar') || fallar(403, 'Prohibido');
    $modulo = current(array_filter($modulos, static fn($x) => $x['id'] === 'compras'));
    $anterior = null;
    $error = null;
    $q = ['t' => campo($_GET['t'] ?? $_POST['tipo'] ?? ''), 'n' => campo($_GET['n'] ?? $_POST['numero'] ?? '')];
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $anterior = $_POST;
        } else {
            $r = devolucion_compra_guardar(bd_cliente(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = $r['aviso'] ?? 'La devolución quedó registrada.';
                redirigir('/modulo/compras/ver?' . http_build_query($r['claves']));
            }
            $error = $r['error'];
            $anterior = $_POST;
        }
    }
    $compra = $q['t'] !== '' && $q['n'] !== '' ? compra_documento(bd_cliente(), empresa_codigo(bd_cliente()), $q['t'], $q['n']) : null;
    $lineas = $compra ? devolucion_compra_lineas(bd_cliente(), empresa_codigo(bd_cliente()), $compra) : [];
    vista('devolucion_compra_nueva', ['u' => $u, 'modulo' => $modulo, 'opciones' => compra_opciones(bd_cliente()), 'compra' => $compra, 'lineas' => $lineas, 'q' => $q, 'anterior' => $anterior, 'error' => $error]);
    exit;
}

// Nueva devolución de cliente en una factura de venta
if ($ruta === '/modulo/facturas/devolucion') {
    permiso('facturas', 'grabar') || fallar(403, 'Prohibido');
    $modulo = current(array_filter($modulos, static fn($x) => $x['id'] === 'facturas'));
    $anterior = null;
    $error = null;
    $q = ['p' => campo($_GET['p'] ?? $_POST['prefijo'] ?? ''), 'n' => campo($_GET['n'] ?? $_POST['numero'] ?? '')];
    if ($method === 'POST') {
        if (!csrf_valido()) {
            $error = 'Sesión caducada. Intente de nuevo.';
            $anterior = $_POST;
        } else {
            $r = devolucion_venta_guardar(bd_cliente(), $u['usuario'], $_POST);
            if (isset($r['claves'])) {
                $_SESSION['aviso'] = $r['aviso'] ?? 'La devolución quedó registrada.';
                redirigir('/modulo/facturas/ver?' . http_build_query(['k0' => empresa_codigo(bd_cliente()), 'k1' => $q['p'], 'k2' => $q['n']]));
            }
            $error = $r['error'];
            $anterior = $_POST;
        }
    }
    $factura = $q['p'] !== '' && $q['n'] !== '' ? factura_for_abono(bd_cliente(), empresa_codigo(bd_cliente()), $q['p'], $q['n']) : null;
    $lineas = $factura ? devolucion_venta_lineas(bd_cliente(), empresa_codigo(bd_cliente()), $q['p'], $q['n']) : [];
    vista('devolucion_venta_nueva', [
        'u' => $u, 'modulo' => $modulo, 'opciones' => documento_opciones(bd_cliente(), 'T604FACTURA', 'T604Prefijo'),
        'factura' => $factura, 'lineas' => $lineas, 'q' => $q, 'anterior' => $anterior, 'error' => $error,
    ]);
    exit;
}

// Anula una factura. La respuesta siempre es una página con un aviso: la factura, o la lista si falló el token.
if ($ruta === '/modulo/facturas/anular' && $method === 'POST') {
    permiso('facturas', 'anular') || fallar(403, 'Prohibido');
    if (!csrf_valido()) {
        $_SESSION['aviso'] = 'Sesión caducada. Intente de nuevo.';
        redirigir('/modulo/facturas');
    }
    $r = factura_anular(bd_cliente(), $u['usuario'], $_POST);
    $_SESSION['aviso'] = $r['aviso'] ?? $r['error'];
    if (isset($r['claves'])) {
        redirigir('/modulo/facturas/ver?' . http_build_query($r['claves']));
    }
    // Un intento fallido vuelve a la factura si existe, y a la lista si no existe
    $claves = ['k0' => empresa_codigo(bd_cliente()), 'k1' => campo($_POST['k1'] ?? ''), 'k2' => campo($_POST['k2'] ?? '')];
    $st = bd_cliente()->prepare('SELECT COUNT(*) FROM T604FACTURA WHERE T604CodEmpresa = ? AND T604Prefijo = ? AND T604NumFactura = ?');
    $st->execute([$claves['k0'], $claves['k1'], $claves['k2']]);
    redirigir((int) $st->fetchColumn() ? '/modulo/facturas/ver?' . http_build_query($claves) : '/modulo/facturas');
}

if ($ruta === '/modulo/cotizaciones/eliminar' && $method === 'POST') {
    permiso('cotizaciones', 'borrar') || fallar(403, 'Prohibido');
    $_SESSION['aviso'] = csrf_valido()
        ? cotizacion_eliminar(bd_cliente(), $u['usuario'], $_POST)
        : 'Sesión caducada. Intente de nuevo.';
    redirigir('/modulo/cotizaciones');
}

// Anula una compra o una cotización. La respuesta siempre es una página con un aviso: el documento, o la lista si no existe.
$anular_rutas = ['/modulo/compras/anular' => ['compra_anular', 'compras'], '/modulo/cotizaciones/anular' => ['cotizacion_anular', 'cotizaciones']];
if (isset($anular_rutas[$ruta]) && $method === 'POST') {
    permiso($anular_rutas[$ruta][1], 'anular') || fallar(403, 'Prohibido');
    [$anular_fn, $anular_modulo] = $anular_rutas[$ruta];
    if (!csrf_valido()) {
        $_SESSION['aviso'] = 'Sesión caducada. Intente de nuevo.';
        redirigir('/modulo/' . $anular_modulo);
    }
    $r = $anular_fn(bd_cliente(), $u['usuario'], $_POST);
    $_SESSION['aviso'] = $r['aviso'] ?? $r['error'];
    if (!empty($r['falta'])) {
        redirigir('/modulo/' . $anular_modulo);
    }
    $claves = $r['claves'] ?? ['k0' => empresa_codigo(bd_cliente()), 'k1' => campo($_POST['k1'] ?? ''), 'k2' => campo($_POST['k2'] ?? ''), 'k3' => campo($_POST['k3'] ?? '')];
    redirigir('/modulo/' . $anular_modulo . '/ver?' . http_build_query($claves));
}

if (preg_match('#^/modulo/([a-z_]+)(/ver)?$#', $ruta, $m)) {
    permiso($m[1], 'consultar') || fallar(403, 'Prohibido');
    $pantallas = require __DIR__ . '/../aplicacion/pantallas.php';
    foreach ($modulos as $modulo) {
        if ($modulo['id'] !== $m[1]) {
            continue;
        }
        $pantalla = $pantallas[$modulo['id']] ?? null;
        if ($pantalla === null) {
            vista('pendiente', ['u' => $u, 'modulo' => $modulo]);
        } elseif (isset($m[2])) {
            // El detalle necesita la clave del registro, así que un módulo sin clave no tiene detalle
            $pantalla['pk'] ?? fallar(404, 'No encontrado');
            vista('detalle', ['u' => $u, 'modulo' => $modulo, 'pantalla' => $pantalla]);
        } else {
            vista('lista', ['u' => $u, 'modulo' => $modulo, 'pantalla' => $pantalla]);
        }
        exit;
    }
}

fallar(404, 'No encontrado');
