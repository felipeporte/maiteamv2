START TRANSACTION;

-- Evento de gala vigente (uno activo a la vez). Precios y montos en CLP enteros.
CREATE TABLE IF NOT EXISTS gala_eventos (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 slug VARCHAR(60) NOT NULL,
 nombre VARCHAR(160) NOT NULL,
 subtitulo VARCHAR(200) DEFAULT NULL,
 fecha_hora DATETIME DEFAULT NULL,
 lugar VARCHAR(160) DEFAULT NULL,
 direccion VARCHAR(200) DEFAULT NULL,
 precio INT UNSIGNED NOT NULL DEFAULT 0,
 cupo INT UNSIGNED NOT NULL DEFAULT 0,
 max_por_compra TINYINT UNSIGNED NOT NULL DEFAULT 10,
 venta_abierta TINYINT(1) NOT NULL DEFAULT 0,
 activo TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_gala_evento_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO gala_eventos (slug, nombre, subtitulo, fecha_hora, lugar, direccion, venta_abierta, activo)
VALUES ('alicia-2026', 'Alicia en el País de las Maravillas', 'Gala de fin de año 2026 · Club MaiTeam',
        '2027-01-09 18:00:00', 'Gimnasio Liceo Andrés Bello', 'Soto Aguilar 1241, San Miguel', 0, 1)
ON DUPLICATE KEY UPDATE slug = slug;

-- Compras de entradas. El token da acceso a la página privada con los QR.
CREATE TABLE IF NOT EXISTS gala_ordenes (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 evento_id INT UNSIGNED NOT NULL,
 nombre VARCHAR(120) NOT NULL,
 email VARCHAR(160) DEFAULT NULL,
 telefono VARCHAR(40) DEFAULT NULL,
 cantidad SMALLINT UNSIGNED NOT NULL,
 monto INT UNSIGNED NOT NULL,
 estado ENUM('pending','paid','cancelled','expired','rejected') NOT NULL DEFAULT 'pending',
 origen ENUM('online','cortesia') NOT NULL DEFAULT 'online',
 token CHAR(32) NOT NULL,
 mp_preference_id VARCHAR(80) DEFAULT NULL,
 mp_payment_id VARCHAR(40) DEFAULT NULL,
 email_enviado_at DATETIME DEFAULT NULL,
 creada_por INT UNSIGNED DEFAULT NULL,
 expira_at DATETIME DEFAULT NULL,
 paid_at DATETIME DEFAULT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_gala_orden_token (token),
 KEY idx_gala_orden_evento_estado (evento_id, estado),
 FOREIGN KEY (evento_id) REFERENCES gala_eventos(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Una fila por entrada; el código es lo que va dentro del QR.
CREATE TABLE IF NOT EXISTS gala_entradas (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 orden_id INT UNSIGNED NOT NULL,
 evento_id INT UNSIGNED NOT NULL,
 numero SMALLINT UNSIGNED NOT NULL,
 codigo VARCHAR(20) NOT NULL,
 estado ENUM('valida','usada','anulada') NOT NULL DEFAULT 'valida',
 usada_at DATETIME DEFAULT NULL,
 usada_por INT UNSIGNED DEFAULT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_gala_entrada_codigo (codigo),
 KEY idx_gala_entrada_evento_estado (evento_id, estado),
 FOREIGN KEY (orden_id) REFERENCES gala_ordenes(id) ON DELETE RESTRICT,
 FOREIGN KEY (evento_id) REFERENCES gala_eventos(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Usuarios de gestión. pin_hash es HMAC-SHA256 del PIN con GALA_PIN_SECRET,
-- así cada PIN es único y el login es solo con PIN.
CREATE TABLE IF NOT EXISTS gala_usuarios (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 nombre VARCHAR(120) NOT NULL,
 rol ENUM('admin','validador','cajero') NOT NULL,
 pin_hash CHAR(64) NOT NULL,
 activo TINYINT(1) NOT NULL DEFAULT 1,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_gala_usuario_pin (pin_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gala_login_intentos (
 ip VARCHAR(45) NOT NULL PRIMARY KEY,
 fallos SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 bloqueado_hasta DATETIME DEFAULT NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Casino: productos y ventas (cobro con efectivo o tarjeta vía SumUp, aparte).
CREATE TABLE IF NOT EXISTS gala_productos (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 evento_id INT UNSIGNED NOT NULL,
 nombre VARCHAR(80) NOT NULL,
 precio INT UNSIGNED NOT NULL,
 activo TINYINT(1) NOT NULL DEFAULT 1,
 orden SMALLINT NOT NULL DEFAULT 0,
 FOREIGN KEY (evento_id) REFERENCES gala_eventos(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gala_ventas (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 evento_id INT UNSIGNED NOT NULL,
 usuario_id INT UNSIGNED NOT NULL,
 total INT UNSIGNED NOT NULL,
 metodo ENUM('efectivo','tarjeta') NOT NULL,
 recibido INT UNSIGNED DEFAULT NULL,
 anulada TINYINT(1) NOT NULL DEFAULT 0,
 anulada_por INT UNSIGNED DEFAULT NULL,
 anulada_at DATETIME DEFAULT NULL,
 created_at DATETIME NOT NULL,
 KEY idx_gala_venta_evento (evento_id, anulada),
 FOREIGN KEY (evento_id) REFERENCES gala_eventos(id) ON DELETE RESTRICT,
 FOREIGN KEY (usuario_id) REFERENCES gala_usuarios(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS gala_venta_items (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 venta_id INT UNSIGNED NOT NULL,
 producto_id INT UNSIGNED DEFAULT NULL,
 nombre VARCHAR(80) NOT NULL,
 precio_unit INT UNSIGNED NOT NULL,
 cantidad SMALLINT UNSIGNED NOT NULL,
 subtotal INT UNSIGNED NOT NULL,
 FOREIGN KEY (venta_id) REFERENCES gala_ventas(id) ON DELETE CASCADE,
 FOREIGN KEY (producto_id) REFERENCES gala_productos(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

COMMIT;
