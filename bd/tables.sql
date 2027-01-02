-- SORI tables that the previous program does not have. Applied to every client database
-- (by sori_imp.php for a new client and by sorisetup.sh --update for the existing ones).
-- Safe to run again: tables are created only if missing and the stock rule only touches negative rows.
-- Values keep the style of the previous program: text columns, dates as dd/mm/yyyy.

-- Delivery note (remision): goods leave the warehouse and are invoiced later, in full or in parts.
CREATE TABLE IF NOT EXISTS SORI_REMISION (
    Empresa     varchar(5)   NOT NULL,
    Numero      varchar(10)  NOT NULL,
    Fecha       varchar(10)  NOT NULL,
    Tercero     varchar(15)  NOT NULL,
    Detalle     varchar(100) NOT NULL DEFAULT ' ',
    Anulada     char(1)      NOT NULL DEFAULT 'N',
    Digita      varchar(30)  NOT NULL DEFAULT ' ',
    Hora        varchar(10)  NOT NULL DEFAULT ' ',
    PRIMARY KEY (Empresa, Numero)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS SORI_REMISIONDET (
    Empresa     varchar(5)   NOT NULL,
    Numero      varchar(10)  NOT NULL,
    Consecutivo varchar(5)   NOT NULL,
    Concepto    varchar(20)  NOT NULL,
    Cantidad    varchar(15)  NOT NULL,
    Valor       varchar(20)  NOT NULL,
    ValorIVA    varchar(20)  NOT NULL,
    PorcIVA     varchar(10)  NOT NULL,
    Descuento   varchar(20)  NOT NULL,
    Bodega      varchar(5)   NOT NULL,
    Costo       varchar(20)  NOT NULL,
    Facturado   varchar(15)  NOT NULL DEFAULT '0',
    Devuelto    varchar(15)  NOT NULL DEFAULT '0',
    PRIMARY KEY (Empresa, Numero, Consecutivo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which invoice took which quantity of a delivery note line
CREATE TABLE IF NOT EXISTS SORI_REMISIONFAC (
    Empresa     varchar(5)   NOT NULL,
    Numero      varchar(10)  NOT NULL,
    Consecutivo varchar(5)   NOT NULL,
    Prefijo     varchar(5)   NOT NULL,
    NumFactura  varchar(10)  NOT NULL,
    Cantidad    varchar(15)  NOT NULL,
    PRIMARY KEY (Empresa, Numero, Consecutivo, Prefijo, NumFactura)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dated stock entries from delivery-note returns.
CREATE TABLE IF NOT EXISTS SORI_REMISIONDEV (
    Id       bigint unsigned NOT NULL AUTO_INCREMENT,
    Empresa  varchar(5)      NOT NULL,
    Numero   varchar(10)     NOT NULL,
    Fecha    date            NOT NULL,
    Concepto varchar(20)     NOT NULL,
    Bodega   varchar(5)      NOT NULL,
    Cantidad decimal(15,2)   NOT NULL,
    PRIMARY KEY (Id),
    KEY idx_producto_fecha (Empresa, Concepto, Fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Archived bank reconciliation report, keyed by account and cut.
CREATE TABLE IF NOT EXISTS SORI_CONCILIACION (
    Empresa varchar(5)  NOT NULL,
    Cuenta  varchar(20) NOT NULL,
    Corte   date        NOT NULL,
    PDF     longblob    NOT NULL,
    PRIMARY KEY (Empresa, Cuenta, Corte)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Amount returned to a prepaid voucher by a customer return (type 6).
CREATE TABLE IF NOT EXISTS SORI_BONOREINTEGRO (
    Empresa varchar(5)    NOT NULL,
    Agno    varchar(4)    NOT NULL,
    Numero  varchar(20)   NOT NULL,
    Bono    varchar(5)    NOT NULL,
    Importe decimal(18,2) NOT NULL,
    PRIMARY KEY (Empresa, Agno, Numero),
    KEY (Empresa, Bono)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Source purchase line of each supplier return line.
CREATE TABLE IF NOT EXISTS SORI_DEVCOMPRADET (
    Empresa         varchar(5)  NOT NULL,
    AgnoDevolucion  varchar(4)  NOT NULL,
    Devolucion      varchar(20) NOT NULL,
    LineaDevolucion varchar(5)  NOT NULL,
    AgnoCompra      varchar(4)  NOT NULL,
    LineaCompra     varchar(5)  NOT NULL,
    PRIMARY KEY (Empresa, AgnoDevolucion, Devolucion, LineaDevolucion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- POS (point of sale). Settings: the invoice prefix and the third party that receives the sales (final consumer).
CREATE TABLE IF NOT EXISTS SORI_POS_CONFIG (
    Empresa     varchar(5)   NOT NULL,
    Prefijo     varchar(20)  NOT NULL DEFAULT ' ',
    Tercero     varchar(15)  NOT NULL DEFAULT ' ',
    PRIMARY KEY (Empresa)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cashier shift: opening base, and at the close the cash expected, counted by denomination and the difference.
-- Estado is A (open) or C (closed). Conteo is "denomination:count" pairs separated by commas.
CREATE TABLE IF NOT EXISTS SORI_POS_TURNO (
    Empresa     varchar(5)   NOT NULL,
    Numero      varchar(10)  NOT NULL,
    Cajero      varchar(30)  NOT NULL,
    Fecha       varchar(10)  NOT NULL,
    Hora        varchar(8)   NOT NULL DEFAULT ' ',
    Base        varchar(20)  NOT NULL DEFAULT '0',
    Estado      char(1)      NOT NULL DEFAULT 'A',
    FechaCierre varchar(10)  NOT NULL DEFAULT ' ',
    HoraCierre  varchar(8)   NOT NULL DEFAULT ' ',
    Esperado    varchar(20)  NOT NULL DEFAULT '0',
    Contado     varchar(20)  NOT NULL DEFAULT '0',
    Diferencia  varchar(20)  NOT NULL DEFAULT '0',
    Conteo      varchar(200) NOT NULL DEFAULT ' ',
    PRIMARY KEY (Empresa, Numero)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Payment sources of each POS sale. Recibido and Cambio are filled only on the cash row.
CREATE TABLE IF NOT EXISTS SORI_POS_PAGO (
    Empresa     varchar(5)   NOT NULL,
    Prefijo     varchar(20)  NOT NULL,
    Factura     varchar(10)  NOT NULL,
    Consecutivo varchar(3)   NOT NULL,
    Turno       varchar(10)  NOT NULL,
    Fuente      varchar(20)  NOT NULL,
    Valor       varchar(20)  NOT NULL,
    Recibido    varchar(20)  NOT NULL DEFAULT '0',
    Cambio      varchar(20)  NOT NULL DEFAULT '0',
    PRIMARY KEY (Empresa, Prefijo, Factura, Consecutivo),
    KEY idx_turno (Empresa, Turno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Request identifiers already consumed by a payment transaction. The table name also covers requests from older POS versions.
CREATE TABLE IF NOT EXISTS SORI_POS_COBRO (
    Empresa varchar(5) NOT NULL,
    Solicitud char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (Empresa, Solicitud)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Shift of each cash return of a POS sale. The return time keeps only the minute, so the shift is saved instead of guessed.
CREATE TABLE IF NOT EXISTS SORI_POS_DEVOLUCION (
    Empresa     varchar(5)   NOT NULL,
    Agno        varchar(4)   NOT NULL,
    Numero      varchar(20)  NOT NULL,
    Turno       varchar(10)  NOT NULL,
    PRIMARY KEY (Empresa, Agno, Numero),
    KEY idx_turno (Empresa, Turno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Layaway: products reserved while the customer pays in parts. Estado is A (active), F (invoiced) or X (cancelled).
CREATE TABLE IF NOT EXISTS SORI_POS_APARTADO (
    Empresa     varchar(5)   NOT NULL,
    Numero      varchar(10)  NOT NULL,
    Fecha       varchar(10)  NOT NULL,
    Hora        varchar(8)   NOT NULL,
    Cliente     varchar(15)  NOT NULL,
    Vendedor    varchar(10)  NOT NULL DEFAULT ' ',
    Total       varchar(20)  NOT NULL,
    Cuenta      varchar(20)  NOT NULL,
    Estado      char(1)      NOT NULL DEFAULT 'A',
    Prefijo     varchar(20)  NOT NULL DEFAULT ' ',
    Factura     varchar(10)  NOT NULL DEFAULT ' ',
    Usuario     varchar(30)  NOT NULL,
    PRIMARY KEY (Empresa, Numero),
    KEY idx_factura (Empresa, Prefijo, Factura)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS SORI_POS_APARTADO_LINEA (
    Empresa     varchar(5)   NOT NULL,
    Numero      varchar(10)  NOT NULL,
    Consecutivo varchar(3)   NOT NULL,
    Concepto    varchar(20)  NOT NULL,
    Bodega      varchar(10)  NOT NULL,
    Lista       varchar(10)  NOT NULL,
    Cantidad    varchar(20)  NOT NULL,
    Precio      varchar(20)  NOT NULL,
    Descuento   varchar(20)  NOT NULL DEFAULT '0',
    PRIMARY KEY (Empresa, Numero, Consecutivo),
    KEY idx_concepto (Empresa, Concepto, Bodega)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Payments of a layaway, each with its accounting document. A negative value gives money back.
CREATE TABLE IF NOT EXISTS SORI_POS_ABONO (
    Empresa     varchar(5)   NOT NULL,
    Apartado    varchar(10)  NOT NULL,
    Consecutivo varchar(3)   NOT NULL,
    Turno       varchar(10)  NOT NULL,
    Fecha       varchar(10)  NOT NULL,
    Hora        varchar(8)   NOT NULL,
    Fuente      varchar(20)  NOT NULL,
    Valor       varchar(20)  NOT NULL,
    Agno        varchar(4)   NOT NULL,
    TipoDoc     varchar(10)  NOT NULL,
    Documento   varchar(20)  NOT NULL,
    Usuario     varchar(30)  NOT NULL,
    PRIMARY KEY (Empresa, Apartado, Consecutivo),
    KEY idx_turno (Empresa, Turno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cash put into (Tipo E) or taken out of (Tipo S) the drawer of a shift without a sale. Estado is A (valid) or X (annulled).
CREATE TABLE IF NOT EXISTS SORI_POS_VALE (
    Empresa     varchar(5)   NOT NULL,
    Numero      varchar(10)  NOT NULL,
    Turno       varchar(10)  NOT NULL,
    Tipo        char(1)      NOT NULL,
    Fecha       varchar(10)  NOT NULL,
    Hora        varchar(8)   NOT NULL,
    Persona     varchar(60)  NOT NULL,
    Motivo      varchar(100) NOT NULL,
    Valor       varchar(20)  NOT NULL,
    Estado      char(1)      NOT NULL DEFAULT 'A',
    PRIMARY KEY (Empresa, Numero),
    KEY idx_turno (Empresa, Turno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cash count made while the shift stays open. Conteo has the format of SORI_POS_TURNO.
CREATE TABLE IF NOT EXISTS SORI_POS_ARQUEO (
    Empresa     varchar(5)   NOT NULL,
    Numero      varchar(10)  NOT NULL,
    Turno       varchar(10)  NOT NULL,
    Fecha       varchar(10)  NOT NULL,
    Hora        varchar(8)   NOT NULL,
    Esperado    varchar(20)  NOT NULL,
    Contado     varchar(20)  NOT NULL,
    Diferencia  varchar(20)  NOT NULL,
    Conteo      varchar(200) NOT NULL DEFAULT ' ',
    Nota        varchar(100) NOT NULL DEFAULT ' ',
    PRIMARY KEY (Empresa, Numero),
    KEY idx_turno (Empresa, Turno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- POS categories. A product belongs to at most one category; products without one show only under "Todas".
CREATE TABLE IF NOT EXISTS SORI_POS_CATEGORIA (
    Empresa     varchar(5)   NOT NULL,
    Codigo      varchar(5)   NOT NULL,
    Nombre      varchar(40)  NOT NULL,
    PRIMARY KEY (Empresa, Codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS SORI_POS_PRODUCTO_CAT (
    Empresa     varchar(5)   NOT NULL,
    Concepto    varchar(20)  NOT NULL,
    Categoria   varchar(5)   NOT NULL,
    PRIMARY KEY (Empresa, Concepto),
    KEY idx_categoria (Empresa, Categoria)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- No stock is below zero. A negative one coming from the previous program becomes zero;
-- what it was stays here, as the list of items to count.
CREATE TABLE IF NOT EXISTS SORI_EXISTENCIA_NEGATIVA (
    Empresa     varchar(5)    NOT NULL,
    Producto    varchar(20)   NOT NULL,
    Bodega      varchar(20)   NOT NULL,
    Cantidad    decimal(20,4) NOT NULL,
    Fecha       datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (Empresa, Producto, Bodega)
);

INSERT IGNORE INTO SORI_EXISTENCIA_NEGATIVA (Empresa, Producto, Bodega, Cantidad)
    SELECT T637CodEmpresa, T637CodConcepto, T637CodCentro,
        CAST(COALESCE(NULLIF(TRIM(T637CantEntrada), ''), '0') AS DECIMAL(20,4)) - CAST(COALESCE(NULLIF(TRIM(T637CantSalida), ''), '0') AS DECIMAL(20,4))
    FROM T637TOTALES
    WHERE CAST(COALESCE(NULLIF(TRIM(T637CantEntrada), ''), '0') AS DECIMAL(20,4)) < CAST(COALESCE(NULLIF(TRIM(T637CantSalida), ''), '0') AS DECIMAL(20,4));

UPDATE T637TOTALES SET T637CantSalida = T637CantEntrada, T637TotalSalida = T637TotalEntrada
    WHERE CAST(COALESCE(NULLIF(TRIM(T637CantEntrada), ''), '0') AS DECIMAL(20,4)) < CAST(COALESCE(NULLIF(TRIM(T637CantSalida), ''), '0') AS DECIMAL(20,4));

-- An item without units is worth zero, and its value is never negative
UPDATE T637TOTALES SET T637TotalSalida = T637TotalEntrada
    WHERE (CAST(COALESCE(NULLIF(TRIM(T637CantEntrada), ''), '0') AS DECIMAL(20,4)) <= CAST(COALESCE(NULLIF(TRIM(T637CantSalida), ''), '0') AS DECIMAL(20,4))
        AND CAST(COALESCE(NULLIF(TRIM(T637TotalEntrada), ''), '0') AS DECIMAL(20,4)) <> CAST(COALESCE(NULLIF(TRIM(T637TotalSalida), ''), '0') AS DECIMAL(20,4)))
        OR CAST(COALESCE(NULLIF(TRIM(T637TotalEntrada), ''), '0') AS DECIMAL(20,4)) < CAST(COALESCE(NULLIF(TRIM(T637TotalSalida), ''), '0') AS DECIMAL(20,4));

-- Payments need a payment account. A client without any starts with the cash and bank accounts of its accounting setup.
INSERT INTO T627BANCO (T627Codigo, T627Nombre, T627Activo)
    SELECT c.Codigo, LEFT(COALESCE(MAX(NULLIF(TRIM(a.T100Nombre), '')), CONCAT(MIN(c.Tipo), ' ', c.Codigo)), 30), 'S'
    FROM (SELECT TRIM(T620Caja) AS Codigo, 'Caja' AS Tipo FROM T620CONCEPTOCONTAB UNION SELECT TRIM(T620Banco), 'Banco' FROM T620CONCEPTOCONTAB) c
    LEFT JOIN T100CUENTA a ON a.T100CodCta = c.Codigo
    WHERE c.Codigo <> '' AND NOT EXISTS (SELECT 1 FROM T627BANCO)
    GROUP BY c.Codigo;

-- Forms and entries use cost center 00 unless another one is chosen. It is not a warehouse.
INSERT IGNORE INTO T24CENTROCOSTO (T24CodEmpresa, T24CodCentro, T24Nivel, T24Nombre, T24EsBodega)
    SELECT T10CodEmpresa, '00', '2', 'GENERAL', 'N' FROM T10EMPRESA;

-- The POS search shows the supplier of the last purchase of each product; this index keeps that lookup fast.
CREATE INDEX IF NOT EXISTS idx_sori_mov_articulo ON T612MOVIMIENTO (T612CodEmpresa, T612CodArticulo);

-- The balance of an invoice adds up its payments; this index finds them by invoice.
CREATE INDEX IF NOT EXISTS idx_sori_abono_factura ON T626ABONO (T626CodEmpresa, T626Prefijo, T626NumFactura);

-- Vouchers created by a customer return that kept the value as a balance.
CREATE TABLE IF NOT EXISTS SORI_BONOSALDO (
    Empresa    varchar(5)  NOT NULL,
    Bono       varchar(5)  NOT NULL,
    Agno       varchar(4)  NOT NULL,
    Devolucion varchar(20) NOT NULL,
    Cuenta     varchar(20) NOT NULL,
    PRIMARY KEY (Empresa, Bono)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Open order of a restaurant table: the cart as JSON and the quantities already sent to the kitchen
CREATE TABLE IF NOT EXISTS SORI_POS_PEDIDO (
    Empresa     varchar(5)   NOT NULL,
    Mesa        varchar(17)  NOT NULL,
    Lineas      mediumtext   NOT NULL,
    Cocina      mediumtext   NOT NULL,
    Cliente     varchar(15)  NOT NULL DEFAULT '',
    Vendedor    varchar(10)  NOT NULL DEFAULT '',
    Version     int          NOT NULL DEFAULT 1,
    Abierto     tinyint(1)   NOT NULL DEFAULT 1,
    Usuario     varchar(30)  NOT NULL,
    PRIMARY KEY (Empresa, Mesa)
) ENGINE=InnoDB;

ALTER TABLE SORI_POS_TURNO MODIFY Cajero varchar(30) NOT NULL;
ALTER TABLE SORI_POS_APARTADO MODIFY Usuario varchar(30) NOT NULL;
ALTER TABLE SORI_POS_ABONO MODIFY Usuario varchar(30) NOT NULL;
ALTER TABLE SORI_POS_PEDIDO MODIFY Usuario varchar(30) NOT NULL;
ALTER TABLE SORI_POS_PEDIDO ADD COLUMN IF NOT EXISTS Abierto tinyint(1) NOT NULL DEFAULT 1 AFTER Version;
ALTER TABLE CAUDITORIA MODIFY Usuario varchar(30) NULL;
ALTER TABLE SORI_REMISION MODIFY Digita varchar(30) NOT NULL DEFAULT ' ';
-- Voluntary tips: off until a liability account is chosen. A tip is owed to the staff, it is not a sale
ALTER TABLE SORI_POS_CONFIG ADD COLUMN IF NOT EXISTS CuentaPropina varchar(20) NOT NULL DEFAULT '';
CREATE TABLE IF NOT EXISTS SORI_POS_PROPINA (
    Empresa     varchar(5)   NOT NULL,
    Prefijo     varchar(20)  NOT NULL,
    Factura     varchar(10)  NOT NULL,
    Turno       varchar(10)  NOT NULL,
    Fuente      varchar(20)  NOT NULL,
    Valor       varchar(20)  NOT NULL,
    Agno        varchar(4)   NOT NULL,
    TipoDoc     varchar(5)   NOT NULL,
    Documento   varchar(20)  NOT NULL,
    PRIMARY KEY (Empresa, Prefijo, Factura),
    KEY idx_turno (Empresa, Turno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which invoice came out of a quote. A quote has one invoice that is not annulled; annulled ones stay here
CREATE TABLE IF NOT EXISTS SORI_COTIZACION_FACTURA (
    Empresa        varchar(5)   NOT NULL,
    Prefijo        varchar(20)  NOT NULL,
    Numero         varchar(20)  NOT NULL,
    FacturaPrefijo varchar(20)  NOT NULL,
    FacturaNumero  varchar(20)  NOT NULL,
    PRIMARY KEY (Empresa, Prefijo, Numero, FacturaPrefijo, FacturaNumero)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Salary advances: where the money leaves from and which deduction concept collects them.
CREATE TABLE IF NOT EXISTS SORI_NOMINA_VALE_CONFIG (
    Empresa     varchar(5)   NOT NULL,
    TipoDoc     varchar(5)   NOT NULL,
    Cuenta      varchar(20)  NOT NULL,
    Concepto    varchar(10)  NOT NULL,
    PRIMARY KEY (Empresa)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per advance delivered to an employee. Anulado is S or N.
CREATE TABLE IF NOT EXISTS SORI_NOMINA_VALE (
    Empresa     varchar(5)   NOT NULL,
    Numero      varchar(10)  NOT NULL,
    Fecha       varchar(10)  NOT NULL,
    Nit         varchar(15)  NOT NULL,
    Periodo     varchar(10)  NOT NULL,
    Concepto    varchar(10)  NOT NULL,
    Valor       varchar(20)  NOT NULL,
    Motivo      varchar(200) NOT NULL,
    Agno        varchar(4)   NOT NULL,
    TipoDoc     varchar(5)   NOT NULL,
    Documento   varchar(10)  NOT NULL,
    Anulado     char(1)      NOT NULL DEFAULT 'N',
    Usuario     varchar(30)  NOT NULL,
    PRIMARY KEY (Empresa, Numero),
    KEY idx_periodo (Empresa, Periodo, Nit, Concepto)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
ALTER TABLE SORI_NOMINA_VALE MODIFY Usuario varchar(30) NOT NULL;

-- Workshop technicians and the usual percentage of each.
CREATE TABLE IF NOT EXISTS SORI_TECNICO (
    Empresa     varchar(5)   NOT NULL,
    Nit         varchar(15)  NOT NULL,
    Porcentaje  varchar(6)   NOT NULL,
    PRIMARY KEY (Empresa, Nit)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Technician of a work order, with the percentage agreed for it.
CREATE TABLE IF NOT EXISTS SORI_ORDEN_TECNICO (
    Empresa     varchar(5)   NOT NULL,
    Orden       varchar(10)  NOT NULL,
    Nit         varchar(15)  NOT NULL,
    Porcentaje  varchar(6)   NOT NULL,
    PRIMARY KEY (Empresa, Orden)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Agreed commission at invoicing, by invoice line and technician.
CREATE TABLE IF NOT EXISTS SORI_TEC_FACTURA (
    Empresa varchar(5) NOT NULL,
    Prefijo varchar(20) NOT NULL,
    Factura varchar(10) NOT NULL,
    Linea varchar(10) NOT NULL,
    Nit varchar(15) NOT NULL,
    Fecha date NOT NULL,
    Base decimal(15,4) NOT NULL,
    Cantidad decimal(9,2) NOT NULL,
    Porcentaje decimal(5,2) NOT NULL,
    Participacion decimal(5,2) NOT NULL DEFAULT 100,
    Descuenta char(1) NOT NULL,
    PRIMARY KEY (Empresa, Prefijo, Factura, Linea, Nit),
    KEY idx_tecnico (Empresa, Nit, Fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS SORI_TEC_LIQUIDACION (
    Id bigint unsigned NOT NULL AUTO_INCREMENT,
    Empresa varchar(5) NOT NULL,
    Nit varchar(15) NOT NULL,
    Desde date NOT NULL,
    Hasta date NOT NULL,
    Total decimal(17,2) NOT NULL,
    Pago varchar(100) DEFAULT NULL,
    FechaPago date DEFAULT NULL,
    PRIMARY KEY (Id),
    KEY idx_tecnico (Empresa, Nit, Hasta)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS SORI_TEC_AJUSTE (
    Id bigint unsigned NOT NULL AUTO_INCREMENT,
    Empresa varchar(5) NOT NULL,
    Prefijo varchar(20) NOT NULL,
    Factura varchar(10) NOT NULL,
    Agno varchar(4) NOT NULL,
    Nota varchar(10) NOT NULL,
    Nit varchar(15) NOT NULL,
    Fecha date NOT NULL,
    Base decimal(15,4) NOT NULL,
    Porcentaje decimal(5,2) NOT NULL,
    ComisionExacta decimal(27,12) DEFAULT NULL,
    Valor decimal(17,2) NOT NULL,
    Estado varchar(12) NOT NULL,
    Sentido char(1) NOT NULL,
    Original bigint unsigned DEFAULT NULL,
    LiquidacionOrigen bigint unsigned DEFAULT NULL,
    Motivo varchar(200) DEFAULT NULL,
    PRIMARY KEY (Id),
    UNIQUE KEY idx_nota (Empresa, Agno, Nota, Nit, Sentido),
    UNIQUE KEY idx_reversion (Original),
    KEY idx_tecnico (Empresa, Nit, Fecha)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS SORI_TEC_LIQ_LINEA (
    Id bigint unsigned NOT NULL AUTO_INCREMENT,
    Liquidacion bigint unsigned NOT NULL,
    Empresa varchar(5) NOT NULL,
    Nit varchar(15) NOT NULL,
    Prefijo varchar(20) DEFAULT NULL,
    Factura varchar(10) DEFAULT NULL,
    Ajuste bigint unsigned DEFAULT NULL,
    Valor decimal(17,2) NOT NULL,
    Posterior tinyint NOT NULL DEFAULT 0,
    PRIMARY KEY (Id),
    UNIQUE KEY idx_factura (Empresa, Nit, Prefijo, Factura),
    UNIQUE KEY idx_aplicado (Liquidacion, Ajuste, Posterior),
    KEY idx_ajuste (Ajuste)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE SORI_TECNICO ADD COLUMN IF NOT EXISTS Descuenta char(1) NOT NULL DEFAULT 'N';
ALTER TABLE SORI_ORDEN_TECNICO ADD COLUMN IF NOT EXISTS Descuenta char(1) NOT NULL DEFAULT 'N';

-- Excess of a supplier return over the outstanding balance of the original purchase.
CREATE TABLE IF NOT EXISTS SORI_DEVCOMPRAFAVOR (
    Empresa    varchar(5)    NOT NULL,
    Agno       varchar(4)    NOT NULL,
    Devolucion varchar(20)   NOT NULL,
    Importe    decimal(17,2) NOT NULL,
    PRIMARY KEY (Empresa, Agno, Devolucion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE SORI_TEC_AJUSTE ADD COLUMN IF NOT EXISTS ComisionExacta decimal(27,12) DEFAULT NULL AFTER Porcentaje;
ALTER TABLE SORI_TEC_LIQ_LINEA ADD UNIQUE KEY IF NOT EXISTS idx_aplicado (Liquidacion, Ajuste, Posterior), DROP INDEX IF EXISTS idx_aplicacion;
