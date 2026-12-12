-- SORI tables that the previous program does not have. Applied to every client database
-- (by sori_imp.php for a new client and by sori.sh --update for the existing ones).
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
    Digita      varchar(20)  NOT NULL DEFAULT ' ',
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
    Cajero      varchar(20)  NOT NULL,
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

-- Shift of each cash return of a POS sale. The return time keeps only the minute, so the shift is saved instead of guessed.
CREATE TABLE IF NOT EXISTS SORI_POS_DEVOLUCION (
    Empresa     varchar(5)   NOT NULL,
    Agno        varchar(4)   NOT NULL,
    Numero      varchar(20)  NOT NULL,
    Turno       varchar(10)  NOT NULL,
    PRIMARY KEY (Empresa, Agno, Numero),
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

-- The POS search shows the supplier of the last purchase of each product; this index keeps that lookup fast.
CREATE INDEX IF NOT EXISTS idx_sori_mov_articulo ON T612MOVIMIENTO (T612CodEmpresa, T612CodArticulo);
