-- SORI tables that the previous program does not have. Applied to every client database
-- (by sori_imp.php for a new client and by sori.sh --update for the existing ones).
-- Safe to run again: every statement is CREATE TABLE IF NOT EXISTS.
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
