-- Venta de entradas en la puerta: orden pagada en efectivo o tarjeta, con ingreso directo.
ALTER TABLE gala_ordenes
  MODIFY origen ENUM('online','cortesia','puerta') NOT NULL DEFAULT 'online',
  ADD COLUMN IF NOT EXISTS metodo_pago ENUM('efectivo','tarjeta') DEFAULT NULL AFTER origen,
  ADD COLUMN IF NOT EXISTS recibido INT UNSIGNED DEFAULT NULL AFTER metodo_pago;
