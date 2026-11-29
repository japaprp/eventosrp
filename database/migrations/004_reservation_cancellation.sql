-- Aplicar UMA VEZ depois da migração 003; fazer backup antes.
USE encontro;
ALTER TABLE reservations
 ADD COLUMN cancelled_by ENUM('guest','host','system') NULL AFTER payment_id,
 ADD COLUMN cancelled_at DATETIME NULL AFTER cancelled_by;
