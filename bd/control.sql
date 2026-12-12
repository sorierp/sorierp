-- Tablas de control de SORI: clientes y usuarios. Cada cliente tiene su propia base de datos.
-- FILE: bd/control.sql

CREATE TABLE IF NOT EXISTS sori_clientes (
    id     INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    codigo_cliente VARCHAR(30) NOT NULL UNIQUE,
    nombre VARCHAR(100) NOT NULL,
    activo TINYINT(1)   NOT NULL DEFAULT 1,
    creado TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sori_usuarios (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    cliente_id INT UNSIGNED NULL,
    usuario    VARCHAR(30)  NOT NULL UNIQUE,
    nombre     VARCHAR(100) NOT NULL,
    clave_hash VARCHAR(255) NOT NULL,
    rol        VARCHAR(20)  NOT NULL DEFAULT 'usuario',
    activo     TINYINT(1)   NOT NULL DEFAULT 1,
    creado     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_usuarios_cliente FOREIGN KEY (cliente_id)
        REFERENCES sori_clientes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sori_intentos (
    ip      VARCHAR(45) NOT NULL,
    intentado_en TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ip_momento (ip, intentado_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sori_consultas (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    cliente_id INT UNSIGNED NOT NULL,
    nombre     VARCHAR(100) NOT NULL,
    definicion TEXT         NOT NULL,
    usuario    VARCHAR(30)  NOT NULL,
    creado     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_consulta_cliente_nombre (cliente_id, nombre),
    CONSTRAINT fk_consultas_cliente FOREIGN KEY (cliente_id)
        REFERENCES sori_clientes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sori_grupos (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    cliente_id INT UNSIGNED NOT NULL,
    nombre     VARCHAR(50)  NOT NULL,
    creado     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_grupo_cliente_nombre (cliente_id, nombre),
    CONSTRAINT fk_grupos_cliente FOREIGN KEY (cliente_id)
        REFERENCES sori_clientes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sori_grupo_permisos (
    grupo_id INT UNSIGNED NOT NULL,
    modulo   VARCHAR(40)  NOT NULL,
    permiso  VARCHAR(20)  NOT NULL,
    PRIMARY KEY (grupo_id, modulo, permiso),
    CONSTRAINT fk_permisos_grupo FOREIGN KEY (grupo_id)
        REFERENCES sori_grupos (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS sori_usuario_grupos (
    usuario_id INT UNSIGNED NOT NULL,
    grupo_id   INT UNSIGNED NOT NULL,
    PRIMARY KEY (usuario_id, grupo_id),
    CONSTRAINT fk_ug_usuario FOREIGN KEY (usuario_id)
        REFERENCES sori_usuarios (id) ON DELETE CASCADE,
    CONSTRAINT fk_ug_grupo FOREIGN KEY (grupo_id)
        REFERENCES sori_grupos (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Receipt logo of the POS: one small image per client, kept here so a client database update does not lose it.
CREATE TABLE IF NOT EXISTS sori_logos (
    cliente_id INT UNSIGNED NOT NULL PRIMARY KEY,
    tipo       VARCHAR(20)  NOT NULL,
    datos      MEDIUMBLOB   NOT NULL,
    CONSTRAINT fk_logos_cliente FOREIGN KEY (cliente_id)
        REFERENCES sori_clientes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
