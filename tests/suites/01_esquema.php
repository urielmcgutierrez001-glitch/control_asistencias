<?php
/**
 * Suite 01 - Esquema e integridad referencial.
 *
 * Checks genéricos derivados de information_schema: se adaptan solos si el
 * esquema cambia (no hay listas de tablas escritas a mano).
 */
return function (Harness $h) {

    $h->group('Integridad referencial');

    // Cada FK debe tener su fila padre: se recorre el catálogo, no una lista fija.
    $fks = $h->rows(
        "SELECT k.table_name, k.column_name, k.referenced_table_name, k.referenced_column_name
         FROM information_schema.key_column_usage k
         WHERE k.table_schema = DATABASE() AND k.referenced_table_name IS NOT NULL
         ORDER BY k.table_name, k.column_name"
    );
    $h->assertGreaterThan(20, count($fks), 'El esquema declara claves foraneas');

    foreach ($fks as $fk) {
        $t = $fk['table_name'];
        $c = $fk['column_name'];
        $rt = $fk['referenced_table_name'];
        $rc = $fk['referenced_column_name'];
        $h->check(
            "Sin huerfanas en {$t}.{$c} -> {$rt}.{$rc}",
            function () use ($h, $t, $c, $rt, $rc) {
                $n = (int)$h->scalar(
                    "SELECT COUNT(*) FROM `{$t}` o
                     LEFT JOIN `{$rt}` p ON o.`{$c}` = p.`{$rc}`
                     WHERE o.`{$c}` IS NOT NULL AND p.`{$rc}` IS NULL"
                );
                return $n === 0 ? true : "{$n} filas huerfanas";
            }
        );
    }

    $h->group('Restricciones declaradas');

    $h->check('Todo proceso tiene institucion valida', function () use ($h) {
        $n = (int)$h->scalar("SELECT COUNT(*) FROM procesos pr
            LEFT JOIN instituciones i ON pr.id_institucion = i.id_institucion
            WHERE i.id_institucion IS NULL");
        return $n === 0 ? true : "{$n} procesos sin institucion";
    });

    $h->check('Todo pasante tiene carrera que pertenece a su universidad', function () use ($h) {
        $n = (int)$h->scalar("SELECT COUNT(*) FROM pasantes p
            JOIN carreras c ON p.id_carrera = c.id_carrera
            WHERE c.id_universidad <> p.id_universidad");
        return $n === 0 ? true : "{$n} pasantes con carrera ajena";
    });

    $h->check('Todo turno termina despues de empezar', function () use ($h) {
        $n = (int)$h->scalar("SELECT COUNT(*) FROM turnos WHERE hora_fin <= hora_inicio");
        return $n === 0 ? true : "{$n} turnos invalidos";
    });

    $h->check('Los dias de proceso_dias van de 1 a 6 (lunes a sabado)', function () use ($h) {
        $n = (int)$h->scalar("SELECT COUNT(*) FROM proceso_dias WHERE dia_semana < 1 OR dia_semana > 6");
        return $n === 0 ? true : "{$n} dias fuera de rango";
    });

    $h->group('Unicidad y duplicados');

    $h->check('No hay dos asistencias para el mismo proceso y fecha', function () use ($h) {
        $n = (int)$h->scalar("SELECT COUNT(*) FROM (
            SELECT id_proceso, fecha FROM asistencias GROUP BY id_proceso, fecha HAVING COUNT(*) > 1
        ) x");
        return $n === 0 ? true : "{$n} combinaciones duplicadas";
    });

    $h->check('No hay dos dias iguales en el horario de un proceso', function () use ($h) {
        $n = (int)$h->scalar("SELECT COUNT(*) FROM (
            SELECT id_proceso, dia_semana FROM proceso_dias GROUP BY id_proceso, dia_semana HAVING COUNT(*) > 1
        ) x");
        return $n === 0 ? true : "{$n} procesos con dia duplicado";
    });

    $h->check('No hay dos solicitudes para el mismo proceso', function () use ($h) {
        $n = (int)$h->scalar("SELECT COUNT(*) FROM (
            SELECT id_proceso FROM solicitudes_modalidad GROUP BY id_proceso HAVING COUNT(*) > 1
        ) x");
        return $n === 0 ? true : "{$n} procesos con doble solicitud";
    });

    $h->check('Los numeros de certificado son unicos', function () use ($h) {
        $n = (int)$h->scalar("SELECT COUNT(*) FROM (
            SELECT numero_certificado FROM certificaciones GROUP BY numero_certificado HAVING COUNT(*) > 1
        ) x");
        return $n === 0 ? true : "{$n} numeros repetidos";
    });

    $h->group('Objetos del sistema');

    $h->check('Existe la vista de horas por proceso', function () use ($h) {
        $n = (int)$h->scalar("SELECT COUNT(*) FROM information_schema.views
            WHERE table_schema = DATABASE() AND table_name = 'vista_horas_proceso'");
        return $n === 1 ? true : "vista no encontrada";
    });

    $h->check('Las tablas del nucleo existen', function () use ($h) {
        $faltan = [];
        foreach (['procesos', 'asistencias', 'proceso_dias', 'sanciones', 'notificaciones', 'certificaciones'] as $t) {
            if (!$h->scalar("SHOW TABLES LIKE " . $h->db()->quote($t))) {
                $faltan[] = $t;
            }
        }
        return empty($faltan) ? true : 'faltan: ' . implode(', ', $faltan);
    });

    $h->check('La columna fuera_horario existe en asistencias', function () use ($h) {
        return $h->scalar("SHOW COLUMNS FROM asistencias LIKE 'fuera_horario'")
            ? true
            : 'no existe';
    });

    $h->check('La columna id_proceso existe en notificaciones', function () use ($h) {
        return $h->scalar("SHOW COLUMNS FROM notificaciones LIKE 'id_proceso'")
            ? true
            : 'no existe';
    });
};
