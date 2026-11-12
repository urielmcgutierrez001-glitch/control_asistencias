-- ============================================================
-- MIGRACIÓN 04: certificados emitidos por el sistema (sin usuario)
-- Ejecutar UNA vez por base existente (local XAMPP y Aiven).
-- Las instalaciones nuevas ya lo traen via database_setup.sql.
-- IDEMPOTENTE: puede ejecutarse las veces que haga falta.
-- ============================================================

-- Suelta la FK previa solo si existe
SET @ddl = IF(
    (SELECT COUNT(*) FROM information_schema.table_constraints
      WHERE constraint_schema = DATABASE() AND table_name = 'certificaciones'
        AND constraint_name = 'fk_certificaciones_usuario') > 0,
    'ALTER TABLE certificaciones DROP FOREIGN KEY fk_certificaciones_usuario',
    'SELECT 1');
PREPARE st FROM @ddl; EXECUTE st; DEALLOCATE PREPARE st;

-- emitido_por admite NULL (el sistema emite el certificado al completar la meta)
ALTER TABLE certificaciones MODIFY COLUMN emitido_por INT UNSIGNED NULL;

-- Vuelve a crear la FK con ON DELETE SET NULL solo si no existe
SET @ddl = IF(
    (SELECT COUNT(*) FROM information_schema.table_constraints
      WHERE constraint_schema = DATABASE() AND table_name = 'certificaciones'
        AND constraint_name = 'fk_certificaciones_usuario') = 0,
    'ALTER TABLE certificaciones ADD CONSTRAINT fk_certificaciones_usuario FOREIGN KEY (emitido_por) REFERENCES usuarios(id_usuario) ON UPDATE CASCADE ON DELETE SET NULL',
    'SELECT 1');
PREPARE st FROM @ddl; EXECUTE st; DEALLOCATE PREPARE st;
