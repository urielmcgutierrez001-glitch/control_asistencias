<?php
/**
 * Suite 02 - Reglas de negocio: horas, descuentos y cumplimiento.
 *
 * Recalcula desde las tablas base (procesos, asistencias, sanciones) las
 * formulas que expone vista_horas_proceso y las compara contra la vista.
 * La vista nunca se usa como valor esperado: solo como valor observado.
 *
 * Formulas verificadas:
 *   horas_brutas      = SUM(hora_salida - hora_entrada) de las asistencias
 *                       que tienen entrada y salida.
 *   horas_descontadas = SUM(sanciones.horas_descontadas) con estado ACTIVA.
 *   horas_acumuladas  = MAX(0, brutas - descontadas).
 *   horas_faltantes   = MAX(0, requeridas - acumuladas).
 *   porcentaje        = LEAST(100, acumuladas / requeridas * 100).
 */
return function (Harness $h) {

    // Recalculo independiente sobre las tablas base (no usa la vista).
    // n = cuantas asistencias aportan a la suma (la vista redondea cada fila
    // a 4 decimales, asi que el error acumulado no puede pasar de n*0.00005).
    $calc = "WITH calc AS (
        SELECT p.id_proceso,
               p.horas_requeridas,
               COALESCE((SELECT SUM(TIME_TO_SEC(TIMEDIFF(a.hora_salida, a.hora_entrada)) / 3600.0)
                         FROM asistencias a
                         WHERE a.id_proceso = p.id_proceso
                           AND a.hora_entrada IS NOT NULL
                           AND a.hora_salida IS NOT NULL), 0) AS b,
               COALESCE((SELECT SUM(s.horas_descontadas)
                         FROM sanciones s
                         WHERE s.id_proceso = p.id_proceso
                           AND s.estado = 'ACTIVA'), 0) AS d,
               (SELECT COUNT(*)
                FROM asistencias a
                WHERE a.id_proceso = p.id_proceso
                  AND a.hora_entrada IS NOT NULL
                  AND a.hora_salida IS NOT NULL) AS n
        FROM procesos p
    ) ";

    $h->group('Horas acumuladas');

    $h->check('La vista cubre exactamente los procesos con meta de horas', function () use ($h) {
        $vista = (int)$h->scalar('SELECT COUNT(*) FROM vista_horas_proceso');
        $esperados = (int)$h->scalar(
            "SELECT COUNT(*) FROM procesos pr
             LEFT JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
             WHERE pr.horas_requeridas IS NOT NULL AND pr.horas_requeridas > 0
               AND (m.nombre IS NULL OR m.nombre <> 'Proyecto de Grado')"
        );
        return $vista === $esperados
            ? true
            : "la vista tiene {$vista} filas y debería tener {$esperados}";
    });

    $h->check('Las horas brutas de la vista coinciden con la suma de las asistencias', function () use ($h, $calc) {
        // Tolerancia proporcional al redondeo a 4 decimales que hace la vista
        // por fila: 0.00005 h por asistencia mas el redondeo del total.
        $difs = $h->rows($calc . "SELECT v.id_proceso, v.horas_brutas AS vista, ROUND(c.b, 4) AS recalculado, c.n AS filas
            FROM vista_horas_proceso v
            INNER JOIN calc c ON c.id_proceso = v.id_proceso
            WHERE ABS(v.horas_brutas - ROUND(c.b, 4)) > 0.00005 * (c.n + 2)");
        if (!$difs) {
            return true;
        }
        $e = $difs[0];
        return count($difs) . " procesos difieren; ejemplo: id_proceso={$e['id_proceso']}"
            . " vista={$e['vista']} recalculado={$e['recalculado']} (asistencias={$e['filas']})";
    });

    $h->check('Las horas descontadas de la vista coinciden con las sanciones activas', function () use ($h, $calc) {
        $difs = $h->rows($calc . "SELECT v.id_proceso, v.horas_descontadas AS vista, ROUND(c.d, 2) AS recalculado
            FROM vista_horas_proceso v
            INNER JOIN calc c ON c.id_proceso = v.id_proceso
            WHERE ABS(v.horas_descontadas - ROUND(c.d, 2)) > 0.005");
        if (!$difs) {
            return true;
        }
        $e = $difs[0];
        return count($difs) . " procesos difieren; ejemplo: id_proceso={$e['id_proceso']}"
            . " vista={$e['vista']} recalculado={$e['recalculado']}";
    });

    $h->check('Las horas acumuladas de la vista coinciden con brutas menos descuentos', function () use ($h, $calc) {
        // 0.01 cubre el redondeo a 2 decimales de ambos lados; el resto es el
        // redondeo por fila de las horas brutas dentro de la vista.
        $difs = $h->rows($calc . "SELECT v.id_proceso, v.horas_acumuladas AS vista,
                ROUND(GREATEST(c.b - c.d, 0), 2) AS recalculado, c.n AS filas
            FROM vista_horas_proceso v
            INNER JOIN calc c ON c.id_proceso = v.id_proceso
            WHERE ABS(v.horas_acumuladas - ROUND(GREATEST(c.b - c.d, 0), 2)) > 0.01 + 0.00005 * (c.n + 2)");
        if (!$difs) {
            return true;
        }
        $e = $difs[0];
        return count($difs) . " procesos difieren; ejemplo: id_proceso={$e['id_proceso']}"
            . " vista={$e['vista']} recalculado={$e['recalculado']}";
    });

    $h->group('Porcentaje y faltantes');

    $h->check('El porcentaje completado coincide con acumuladas sobre requeridas', function () use ($h, $calc) {
        $difs = $h->rows($calc . "SELECT v.id_proceso, v.porcentaje_completado AS vista,
                ROUND(LEAST(GREATEST(c.b - c.d, 0) / c.horas_requeridas * 100, 100.0), 2) AS recalculado
            FROM vista_horas_proceso v
            INNER JOIN calc c ON c.id_proceso = v.id_proceso
            WHERE ABS(v.porcentaje_completado
                      - ROUND(LEAST(GREATEST(c.b - c.d, 0) / c.horas_requeridas * 100, 100.0), 2))
                      > 0.01 + 0.00005 * (c.n + 2) * 100 / c.horas_requeridas");
        if (!$difs) {
            return true;
        }
        $e = $difs[0];
        return count($difs) . " procesos difieren; ejemplo: id_proceso={$e['id_proceso']}"
            . " vista={$e['vista']} recalculado={$e['recalculado']}";
    });

    $h->check('El porcentaje completado está entre 0 y 100 en toda la vista', function () use ($h) {
        $malos = $h->rows(
            'SELECT id_proceso, porcentaje_completado FROM vista_horas_proceso
             WHERE porcentaje_completado IS NULL OR porcentaje_completado < 0 OR porcentaje_completado > 100'
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " procesos con porcentaje fuera de rango; ejemplo: id_proceso={$e['id_proceso']}"
            . " porcentaje={$e['porcentaje_completado']}";
    });

    $h->check('Las horas faltantes de la vista coinciden con lo que falta para la meta', function () use ($h, $calc) {
        $difs = $h->rows($calc . "SELECT v.id_proceso, v.horas_faltantes AS vista,
                ROUND(GREATEST(c.horas_requeridas - GREATEST(c.b - c.d, 0), 0), 2) AS recalculado
            FROM vista_horas_proceso v
            INNER JOIN calc c ON c.id_proceso = v.id_proceso
            WHERE ABS(v.horas_faltantes
                      - ROUND(GREATEST(c.horas_requeridas - GREATEST(c.b - c.d, 0), 0), 2))
                      > 0.01 + 0.00005 * (c.n + 2)");
        if (!$difs) {
            return true;
        }
        $e = $difs[0];
        return count($difs) . " procesos difieren; ejemplo: id_proceso={$e['id_proceso']}"
            . " vista={$e['vista']} recalculado={$e['recalculado']}";
    });

    $h->check('Las horas faltantes nunca son negativas', function () use ($h) {
        $malos = $h->rows('SELECT id_proceso, horas_faltantes FROM vista_horas_proceso WHERE horas_faltantes < 0');
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " procesos con horas faltantes negativas; ejemplo: id_proceso={$e['id_proceso']}"
            . " horas_faltantes={$e['horas_faltantes']}";
    });

    $h->check('Las horas acumuladas nunca son negativas', function () use ($h) {
        $malos = $h->rows('SELECT id_proceso, horas_acumuladas FROM vista_horas_proceso WHERE horas_acumuladas < 0');
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " procesos con horas acumuladas negativas; ejemplo: id_proceso={$e['id_proceso']}"
            . " horas_acumuladas={$e['horas_acumuladas']}";
    });

    $h->group('Días de Proyecto de Grado');

    $h->check('Los procesos de Proyecto de Grado no tienen meta de horas', function () use ($h) {
        $malos = $h->rows(
            "SELECT pr.id_proceso, pr.horas_requeridas
             FROM procesos pr
             INNER JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
             WHERE m.nombre = 'Proyecto de Grado' AND pr.horas_requeridas IS NOT NULL"
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " procesos de PG con horas_requeridas; ejemplo: id_proceso={$e['id_proceso']}"
            . " horas_requeridas={$e['horas_requeridas']}";
    });

    $h->check('Los procesos de Pasantía y Trabajo Dirigido tienen meta de horas mayor a cero', function () use ($h) {
        $malos = $h->rows(
            "SELECT pr.id_proceso, pr.horas_requeridas
             FROM procesos pr
             LEFT JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
             WHERE COALESCE(m.nombre, 'Pasantía') IN ('Pasantía', 'Trabajo Dirigido')
               AND (pr.horas_requeridas IS NULL OR pr.horas_requeridas <= 0)"
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " procesos sin meta de horas; ejemplo: id_proceso={$e['id_proceso']}"
            . " horas_requeridas=" . var_export($e['horas_requeridas'], true);
    });

    // La app calcula la meta de dias de un PG con meses_proyectados (solicitud)
    // y, si no hay solicitud, con los meses del periodo del proceso.
    // El test usa la misma regla para no marcar como error un caso valido.
    $sqlPg = "SELECT pr.id_proceso,
                     s.meses_proyectados,
                     COALESCE(s.meses_proyectados,
                              GREATEST(1, TIMESTAMPDIFF(MONTH, pr.fecha_inicio, pr.fecha_fin))) AS meses_meta,
                     (COALESCE(s.meses_proyectados,
                               GREATEST(1, TIMESTAMPDIFF(MONTH, pr.fecha_inicio, pr.fecha_fin))) * 26) AS meta_dias,
                     (SELECT COUNT(DISTINCT CASE WHEN DAYOFWEEK(a.fecha) <> 1 AND a.hora_entrada IS NOT NULL THEN a.fecha END)
                      FROM asistencias a WHERE a.id_proceso = pr.id_proceso) AS dias_asistidos,
                     (SELECT COUNT(DISTINCT CASE WHEN a.hora_entrada IS NOT NULL THEN a.fecha END)
                      FROM asistencias a WHERE a.id_proceso = pr.id_proceso) AS dias_brutos
              FROM procesos pr
              INNER JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
              LEFT JOIN solicitudes_modalidad s ON s.id_proceso = pr.id_proceso
              WHERE m.nombre = 'Proyecto de Grado'";

    $h->check('Los días asistidos de un PG no superan su meta de días', function () use ($h, $sqlPg) {
        $malos = $h->rows($sqlPg . " AND (SELECT COUNT(DISTINCT CASE WHEN DAYOFWEEK(a.fecha) <> 1 AND a.hora_entrada IS NOT NULL THEN a.fecha END)
                   FROM asistencias a WHERE a.id_proceso = pr.id_proceso) > COALESCE(s.meses_proyectados,
                   GREATEST(1, TIMESTAMPDIFF(MONTH, pr.fecha_inicio, pr.fecha_fin))) * 26");
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " procesos de PG con días asistidos por encima de la meta; ejemplo:"
            . " id_proceso={$e['id_proceso']} dias={$e['dias_asistidos']} meta={$e['meta_dias']}";
    });

    $h->check('Todo proceso de PG con días asistidos tiene meta de días calculable', function () use ($h, $sqlPg) {
        $malos = $h->rows($sqlPg . " AND s.meses_proyectados IS NULL
              AND (pr.fecha_fin IS NULL OR pr.fecha_fin <= pr.fecha_inicio)
              AND (SELECT COUNT(DISTINCT CASE WHEN DAYOFWEEK(a.fecha) <> 1 AND a.hora_entrada IS NOT NULL THEN a.fecha END)
                   FROM asistencias a WHERE a.id_proceso = pr.id_proceso) > 0");
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " procesos de PG sin forma de calcular la meta de días; ejemplo:"
            . " id_proceso={$e['id_proceso']} dias_asistidos={$e['dias_asistidos']}";
    });

    $h->check('Los meses proyectados de la solicitud coinciden con los meses del proceso', function () use ($h) {
        $malos = $h->rows(
            "SELECT pr.id_proceso, s.meses_proyectados,
                    TIMESTAMPDIFF(MONTH, pr.fecha_inicio, pr.fecha_fin) AS meses_proceso
             FROM procesos pr
             INNER JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
             INNER JOIN solicitudes_modalidad s ON s.id_proceso = pr.id_proceso
             WHERE m.nombre = 'Proyecto de Grado'
               AND pr.fecha_fin IS NOT NULL AND pr.fecha_fin > pr.fecha_inicio
               AND TIMESTAMPDIFF(MONTH, pr.fecha_inicio, pr.fecha_fin) <> s.meses_proyectados"
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " procesos de PG con meses proyectados distintos a la duración del proceso; ejemplo:"
            . " id_proceso={$e['id_proceso']} meses_solicitud={$e['meses_proyectados']}"
            . " meses_proceso={$e['meses_proceso']}";
    });

    // La app deja su propio conteo en la notificacion de COMPLETADO y en la
    // observacion del certificado: se usa como evidencia contrastable.
    $evidenciaDias = $h->rows(
        "SELECT n.id_notificacion, n.id_proceso, n.mensaje,
                (SELECT COUNT(DISTINCT CASE WHEN DAYOFWEEK(a.fecha) <> 1 AND a.hora_entrada IS NOT NULL THEN a.fecha END)
                 FROM asistencias a WHERE a.id_proceso = n.id_proceso) AS recalculado
         FROM notificaciones n
         INNER JOIN procesos pr ON pr.id_proceso = n.id_proceso
         INNER JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
         WHERE m.nombre = 'Proyecto de Grado' AND n.tipo = 'COMPLETADO'"
    );

    if (!$evidenciaDias) {
        $h->skip(
            'Los días asistidos que informa la app coinciden con el recálculo',
            'no hay notificaciones COMPLETADO de Proyecto de Grado para contrastar'
        );
    } else {
        $h->check('Los días asistidos que informa la app coinciden con el recálculo', function () use ($evidenciaDias) {
            $malos = [];
            foreach ($evidenciaDias as $f) {
                if (preg_match('/asisti[oó]\s+([0-9]+)\s+de\s+([0-9]+)\s+d[ií]as/u', (string)$f['mensaje'], $m)) {
                    if ((int)$m[1] !== (int)$f['recalculado']) {
                        $malos[] = "notificacion {$f['id_notificacion']} (proceso {$f['id_proceso']}):"
                            . " la app dice {$m[1]} días y el recálculo da {$f['recalculado']}";
                    }
                }
            }
            return $malos ? implode(' | ', $malos) : true;
        });
    }

    $h->group('Consistencia de asistencias');

    $h->check('Ninguna asistencia sale antes de entrar', function () use ($h) {
        $malos = $h->rows(
            'SELECT id_asistencia, id_proceso, fecha, hora_entrada, hora_salida
             FROM asistencias
             WHERE hora_entrada IS NOT NULL AND hora_salida IS NOT NULL AND hora_salida < hora_entrada'
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " asistencias con duración negativa; ejemplo: id_asistencia={$e['id_asistencia']}"
            . " proceso={$e['id_proceso']} fecha={$e['fecha']} entrada={$e['hora_entrada']} salida={$e['hora_salida']}";
    });

    $h->check('Ninguna asistencia tiene salida sin entrada', function () use ($h) {
        $malos = $h->rows(
            'SELECT id_asistencia, id_proceso, fecha, hora_entrada, hora_salida
             FROM asistencias
             WHERE hora_entrada IS NULL AND hora_salida IS NOT NULL'
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " asistencias con salida sin entrada; ejemplo: id_asistencia={$e['id_asistencia']}"
            . " proceso={$e['id_proceso']} fecha={$e['fecha']} salida={$e['hora_salida']}";
    });

    $h->check('Las horas por proceso de la tabla de asistencias coinciden con las de la vista', function () use ($h) {
        // Misma tolerancia proportional al redondeo por fila de la vista.
        $difs = $h->rows(
            "SELECT v.id_proceso, v.horas_brutas AS vista, ROUND(COALESCE(t.horas, 0), 4) AS tabla, COALESCE(t.n, 0) AS filas
             FROM vista_horas_proceso v
             LEFT JOIN (
                 SELECT id_proceso,
                        COUNT(*) AS n,
                        SUM(CASE WHEN hora_entrada IS NOT NULL AND hora_salida IS NOT NULL
                                 THEN TIME_TO_SEC(TIMEDIFF(hora_salida, hora_entrada)) / 3600.0
                                 ELSE 0 END) AS horas
                 FROM asistencias
                 GROUP BY id_proceso
             ) t ON t.id_proceso = v.id_proceso
             WHERE ABS(v.horas_brutas - ROUND(COALESCE(t.horas, 0), 4)) > 0.00005 * (COALESCE(t.n, 0) + 2)"
        );
        if (!$difs) {
            return true;
        }
        $e = $difs[0];
        return count($difs) . " procesos difieren entre la tabla de asistencias y la vista; ejemplo:"
            . " id_proceso={$e['id_proceso']} vista={$e['vista']} tabla={$e['tabla']} (asistencias={$e['filas']})";
    });

    $h->check('Las horas calculadas de cada asistencia coinciden con horas_totales', function () use ($h) {
        $malos = $h->rows(
            "SELECT id_asistencia, id_proceso, fecha, horas_totales,
                    ROUND(TIME_TO_SEC(TIMEDIFF(hora_salida, hora_entrada)) / 3600.0, 2) AS recalculado
             FROM asistencias
             WHERE hora_entrada IS NOT NULL AND hora_salida IS NOT NULL AND hora_salida >= hora_entrada
               AND ABS(horas_totales - ROUND(TIME_TO_SEC(TIMEDIFF(hora_salida, hora_entrada)) / 3600.0, 2)) > 0.005"
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " asistencias con horas_totales inconsistentes; ejemplo:"
            . " id_asistencia={$e['id_asistencia']} proceso={$e['id_proceso']}"
            . " fecha={$e['fecha']} horas_totales={$e['horas_totales']} recalculado={$e['recalculado']}";
    });

    $h->check('Las asistencias del proceso caen dentro de su periodo', function () use ($h) {
        $malos = $h->rows(
            "SELECT a.id_asistencia, a.id_proceso, a.fecha, pr.fecha_inicio, pr.fecha_fin
             FROM asistencias a
             INNER JOIN procesos pr ON pr.id_proceso = a.id_proceso
             WHERE a.fecha < pr.fecha_inicio
                OR (pr.fecha_fin IS NOT NULL AND a.fecha > pr.fecha_fin)"
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " asistencias fuera del periodo del proceso; ejemplo:"
            . " id_asistencia={$e['id_asistencia']} proceso={$e['id_proceso']} fecha={$e['fecha']}"
            . " inicio={$e['fecha_inicio']} fin=" . var_export($e['fecha_fin'], true);
    });
};
