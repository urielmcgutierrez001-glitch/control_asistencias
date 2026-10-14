-- ============================================================
-- MIGRACIÓN 04: certificados emitidos por el sistema (sin usuario)
-- Ejecutar UNA vez por base existente (local XAMPP y Aiven).
-- Las instalaciones nuevas ya lo traen vía database_setup.sql.
-- ============================================================

ALTER TABLE certificaciones DROP FOREIGN KEY fk_certificaciones_usuario;

ALTER TABLE certificaciones MODIFY COLUMN emitido_por INT UNSIGNED NULL;

ALTER TABLE certificaciones ADD CONSTRAINT fk_certificaciones_usuario
    FOREIGN KEY (emitido_por)
    REFERENCES usuarios(id_usuario)
    ON UPDATE CASCADE
    ON DELETE SET NULL;
