<?php
// Global search: third parties, products, invoices and warehouse documents, only in the modules the user can view.
// Invoices and warehouse documents match by the start of the number or prefix, or by part of the third party name.
// An exact document, code or number goes first.
// FILE: app/core/search.php

const SEARCH_MIN = 2;
const SEARCH_LIMIT = 8;

// Escape the characters that LIKE treats as wildcards
function like_escape(string $s): string
{
    return addcslashes($s, '%_\\');
}

// Returns groups: [title, [[text, detail, link], ...]]
function search_global(string $q): array
{
    $q = trim($q);
    $length = text_len($q);
    if ($length < SEARCH_MIN || $length > 60) {
        return [];
    }
    $pdo = db_client();
    $company = company_code($pdo);
    $starts = like_escape($q) . '%';
    $has = '%' . like_escape($q) . '%';
    $groups = [];

    if (perm('terceros')) {
        $st = $pdo->prepare('SELECT T12CodEmpresa AS k0, T12Nit AS k1, T12Nit AS nit, ' . contact_name('t') . ' AS name
            FROM T12TERCERO t WHERE T12CodEmpresa = ? AND (T12Nit LIKE ? OR ' . contact_name('t') . ' LIKE ?)
            ORDER BY (T12Nit = ?) DESC, name LIMIT ' . SEARCH_LIMIT);
        $st->execute([$company, $starts, $has, $q]);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $items[] = [$r['name'] !== '' ? $r['name'] : $r['nit'], 'Documento ' . $r['nit'],
                '/modulo/terceros/ver?' . http_build_query(['k0' => $r['k0'], 'k1' => $r['k1']])];
        }
        $groups[] = ['Clientes y proveedores', $items];
    }

    if (perm('productos')) {
        $st = $pdo->prepare('SELECT T603CodEmpresa AS k0, T603Codigo AS k1, T603CodTemporada AS k2, T603Codigo AS code, T603Nombre AS name
            FROM T603CONCEPTO WHERE T603CodEmpresa = ? AND (T603Codigo LIKE ? OR T603Nombre LIKE ? OR T603Detalle LIKE ?)
            ORDER BY (T603Codigo = ?) DESC, ' . barcode_sql('T603Detalle') . ' DESC, T603Nombre LIMIT ' . SEARCH_LIMIT);
        $st->execute([$company, $starts, $has, $has, $q, $q]);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $items[] = [$r['name'], 'Código ' . $r['code'],
                '/modulo/productos/ver?' . http_build_query(['k0' => $r['k0'], 'k1' => $r['k1'], 'k2' => $r['k2']])];
        }
        $groups[] = ['Productos', $items];
    }

    if (perm('facturas')) {
        $st = $pdo->prepare('SELECT f.T604CodEmpresa AS k0, f.T604Prefijo AS k1, f.T604NumFactura AS k2, f.T604Prefijo AS pre, f.T604NumFactura AS num,
                f.T604Fecha AS dt, f.T604Total AS total, ' . contact_name('t') . ' AS name
            FROM T604FACTURA f LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = f.T604CodEmpresa AND t.T12Nit = f.T604CodTercero
            WHERE f.T604CodEmpresa = ? AND (f.T604NumFactura LIKE ? OR f.T604Prefijo LIKE ? OR CONCAT(f.T604Prefijo, \'-\', f.T604NumFactura) LIKE ?
                OR ' . contact_name('t') . ' LIKE ?)
            ORDER BY (f.T604NumFactura = ? OR CONCAT(f.T604Prefijo, \'-\', f.T604NumFactura) = ?) DESC, CAST(f.T604NumFactura AS UNSIGNED) DESC LIMIT ' . SEARCH_LIMIT);
        $st->execute([$company, $starts, $starts, $starts, $has, $q, $q]);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $items[] = ['Factura ' . $r['pre'] . '-' . $r['num'], trim($r['name'] . ' · ' . $r['dt'] . ' · ' . num_format((float) $r['total'], 2)),
                '/modulo/facturas/ver?' . http_build_query(['k0' => $r['k0'], 'k1' => $r['k1'], 'k2' => $r['k2']])];
        }
        $groups[] = ['Facturas de venta', $items];
    }

    if (perm('compras')) {
        $st = $pdo->prepare('SELECT d.T611CodEmpresa AS k0, d.T611Agno AS k1, d.T611TipoTransaccion AS k2, d.T611NumeroDoc AS k3,
                d.T611NumeroDoc AS num, COALESCE(x.T617Nombre, \'\') AS kind, d.T611Fecha AS dt, d.T611ValorTtFactura AS total, ' . contact_name('t') . ' AS name
            FROM T611DOCUMENTO d LEFT JOIN T12TERCERO t ON t.T12CodEmpresa = d.T611CodEmpresa AND t.T12Nit = d.T611CodProveedor
            LEFT JOIN T617TIPOTRANSACCION x ON x.T617Codigo = d.T611TipoTransaccion
            WHERE d.T611CodEmpresa = ? AND (d.T611NumeroDoc LIKE ? OR d.T611NumFactura LIKE ? OR ' . contact_name('t') . ' LIKE ?)
            ORDER BY (d.T611NumeroDoc = ? OR d.T611NumFactura = ?) DESC, d.T611Agno DESC, CAST(d.T611NumeroDoc AS UNSIGNED) DESC LIMIT ' . SEARCH_LIMIT);
        $st->execute([$company, $starts, $starts, $has, $q, $q]);
        $items = [];
        foreach ($st->fetchAll() as $r) {
            $items[] = [ucfirst(mb_strtolower(trim($r['kind']) !== '' ? trim($r['kind']) : 'Documento')) . ' ' . $r['num'], trim($r['name'] . ' · ' . $r['dt'] . ' · ' . num_format((float) $r['total'], 2)),
                '/modulo/compras/ver?' . http_build_query(['k0' => $r['k0'], 'k1' => $r['k1'], 'k2' => $r['k2'], 'k3' => $r['k3']])];
        }
        $groups[] = ['Documentos de almacén', $items];
    }

    return $groups;
}
