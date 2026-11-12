-- ============================================================
-- MIGRACIÓN 03: notificaciones por proceso (incluye modalidad sin pasante)
-- Ejecutar UNA vez por base existente (local XAMPP y Aiven).
-- Las instalaciones nuevas ya lo traen via database_setup.sql.
-- IDEMPOTENTE: puede ejecutarse las veces que haga falta.
-- ============================================================

-- id_pasante pasa a admitir NULL (las notificaciones de modalidad no tienen pasante)
ALTER TABLE notificaciones MODIFY COLUMN id_pasante INT UNSIGNED NULL;

-- Agrega id_proceso solo si no existe
SET @ddl = IF(
    (SELECT COUNT(*) FROM information_schema.columns
      WHERE table_schema = DATABASE() AND table_name = 'notificaciones'
        AND column_name = 'id_proceso') = 0,
    'ALTER TABLE notificaciones ADD COLUMN id_proceso INT UNSIGNED NULL AFTER id_pasante',
    'SELECT 1');
PREPARE st FROM @ddl; EXECUTE st; DEALLOCATE PREPARE st;

-- Agrega la FK solo si no existe
SET @ddl = IF(
    (SELECT COUNT(*) FROM information_schema.table_constraints
      WHERE constraint_schema = DATABASE() AND table_name = 'notificaciones'
        AND constraint_name = 'fk_notificaciones_proceso') = 0,
    'ALTER TABLE notificaciones ADD CONSTRAINT fk_notificaciones_proceso FOREIGN KEY (id_proceso) REFERENCES procesos(id_proceso) ON UPDATE CASCADE ON DELETE CASCADE',
    'SELECT 1');
PREPARE st FROM @ddl; EXECUTE st; DEALLOCATE PREPARE st;

-- Crea el indice solo si no existe
SET @ddl = IF(
    (SELECT COUNT(*) FROM information_schema.statistics
      WHERE table_schema = DATABASE() AND table_name = 'notificaciones'
        AND index_name = 'idx_notificaciones_proceso') = 0,
    'CREATE INDEX idx_notificaciones_proceso ON notificaciones(id_proceso)',
    'SELECT 1');
PREPARE st FROM @ddl; EXECUTE st; DEALLOCATE PREPARE st;
