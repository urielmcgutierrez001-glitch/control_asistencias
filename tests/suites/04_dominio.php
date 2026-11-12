<?php
/**
 * Suite 04 - Reglas del dominio: procesos, solicitudes, notificaciones y
 * certificaciones.
 *
 * Solo consultas de lectura. Cada caso describe una invariante del negocio:
 * si falla, hay un dato incoherente o una regla del dominio incumplida.
 */
return function (Harness $h) {

    // Cumplimiento de meta, con la misma regla que aplica la app:
    // horas para Pasantía/Trabajo Dirigido y días (meses x 26) para PG.
    $cumple = "WITH base AS (
        SELECT pr.id_proceso,
               COALESCE(m.nombre, 'Pasantía') AS modalidad,
               pr.horas_requeridas,
               v.horas_acumuladas,
               v.porcentaje_completado,
               pr.fecha_inicio,
               pr.fecha_fin,
               (SELECT COUNT(DISTINCT CASE WHEN DAYOFWEEK(a.fecha) <> 1 AND a.hora_entrada IS NOT NULL THEN a.fecha END)
                FROM asistencias a WHERE a.id_proceso = pr.id_proceso) AS dias,
               CASE WHEN pr.fecha_fin IS NOT NULL AND pr.fecha_fin > pr.fecha_inicio
                    THEN GREATEST(1, TIMESTAMPDIFF(MONTH, pr.fecha_inicio, pr.fecha_fin))
                    ELSE 6 END AS meta_meses
        FROM procesos pr
        LEFT JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
        LEFT JOIN vista_horas_proceso v ON v.id_proceso = pr.id_proceso
    ) ";

    $h->group('Procesos');

    $h->check('Todo proceso EN_CURSO tiene horario semanal (proceso_dias o turno)', function () use ($h) {
        $malos = $h->rows(
            "SELECT pr.id_proceso, pr.id_institucion, pr.id_pasante
             FROM procesos pr
             WHERE pr.estado = 'EN_CURSO'
               AND pr.id_turno IS NULL
               AND NOT EXISTS (SELECT 1 FROM proceso_dias pd WHERE pd.id_proceso = pr.id_proceso)
             ORDER BY pr.id_proceso"
        );
        if (!$malos) {
            return true;
        }
        $ids = array_map(function ($r) {
            return $r['id_proceso'];
        }, $malos);
        return count($malos) . " procesos EN_CURSO sin horario ni turno: " . implode(', ', $ids);
    });

    $h->check('Todo proceso tiene fecha de fin igual o posterior a la de inicio', function () use ($h) {
        $malos = $h->rows(
            'SELECT id_proceso, fecha_inicio, fecha_fin FROM procesos
             WHERE fecha_fin IS NOT NULL AND fecha_fin < fecha_inicio
             ORDER BY id_proceso'
        );
        $conFin = (int)$h->scalar('SELECT COUNT(*) FROM procesos WHERE fecha_fin IS NOT NULL');
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " de {$conFin} procesos con fecha de fin anterior al inicio; ejemplo:"
            . " id_proceso={$e['id_proceso']} inicio={$e['fecha_inicio']} fin={$e['fecha_fin']}";
    });

    $h->check('Los procesos EN_CURSO no tienen fecha de fin vencida', function () use ($h) {
        $malos = $h->rows(
            'SELECT id_proceso, fecha_fin FROM procesos
             WHERE estado = \'EN_CURSO\' AND fecha_fin IS NOT NULL AND fecha_fin < CURDATE()
             ORDER BY id_proceso'
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " procesos EN_CURSO con el periodo terminado; ejemplo:"
            . " id_proceso={$e['id_proceso']} fecha_fin={$e['fecha_fin']} hoy=" . date('Y-m-d');
    });

    $h->check('Todo pasante con usuario tiene el usuario activo o el pasante inactivo', function () use ($h) {
        $malos = $h->rows(
            "SELECT p.id_pasante, p.ci, p.estado AS estado_pasante, u.estado AS estado_usuario
             FROM pasantes p
             INNER JOIN usuarios u ON u.id_usuario = p.id_usuario
             WHERE u.estado <> 1 AND p.estado = 'ACTIVO'
             ORDER BY p.id_pasante"
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " pasantes activos con usuario inactivo; ejemplo:"
            . " id_pasante={$e['id_pasante']} ci={$e['ci']} estado_pasante={$e['estado_pasante']}"
            . " estado_usuario={$e['estado_usuario']}";
    });

    $h->group('Solicitudes y modalidades');

    $h->check('Todo proceso de Proyecto de Grado tiene solicitud o pasante vinculado', function () use ($h) {
        $malos = $h->rows(
            "SELECT pr.id_proceso
             FROM procesos pr
             INNER JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
             WHERE m.nombre = 'Proyecto de Grado'
               AND pr.id_pasante IS NULL
               AND NOT EXISTS (SELECT 1 FROM solicitudes_modalidad s WHERE s.id_proceso = pr.id_proceso)
             ORDER BY pr.id_proceso"
        );
        if (!$malos) {
            return true;
        }
        $ids = array_map(function ($r) {
            return $r['id_proceso'];
        }, $malos);
        return count($malos) . " procesos de PG sin solicitud ni pasante: " . implode(', ', $ids);
    });

    $h->check('Toda solicitud de modalidad declara meses proyectados mayores a cero', function () use ($h) {
        $malos = $h->rows(
            'SELECT id_solicitud, id_proceso, meses_proyectados FROM solicitudes_modalidad
             WHERE meses_proyectados IS NULL OR meses_proyectados <= 0
             ORDER BY id_solicitud'
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " solicitudes sin meses proyectados válidos; ejemplo:"
            . " id_solicitud={$e['id_solicitud']} proceso={$e['id_proceso']}"
            . " meses=" . var_export($e['meses_proyectados'], true);
    });

    $h->check('Toda solicitud informa universidad y carrera', function () use ($h) {
        $malos = $h->rows(
            "SELECT id_solicitud, id_proceso, postulante, universidad, carrera
             FROM solicitudes_modalidad
             WHERE TRIM(COALESCE(postulante, '')) = ''
                OR TRIM(COALESCE(universidad, '')) = ''
                OR TRIM(COALESCE(carrera, '')) = ''
             ORDER BY id_solicitud"
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " solicitudes con datos incompletos; ejemplo:"
            . " id_solicitud={$e['id_solicitud']} proceso={$e['id_proceso']}"
            . " postulante=" . var_export($e['postulante'], true)
            . " universidad=" . var_export($e['universidad'], true)
            . " carrera=" . var_export($e['carrera'], true);
    });

    $h->check('Ninguna solicitud de modalidad repite el CI de un pasante existente', function () use ($h) {
        $coincidencias = $h->rows(
            "SELECT s.id_solicitud, s.id_proceso, s.ci, s.postulante,
                    p.id_pasante, p.nombres, p.apellidos
             FROM solicitudes_modalidad s
             INNER JOIN pasantes p ON p.ci = s.ci
             WHERE s.ci IS NOT NULL AND TRIM(s.ci) <> ''
             ORDER BY s.id_solicitud"
        );
        if (!$coincidencias) {
            return true;
        }
        $detalles = [];
        foreach ($coincidencias as $c) {
            $detalles[] = "solicitud {$c['id_solicitud']} (CI {$c['ci']}, '{$c['postulante']}')"
                . " coincide con el pasante {$c['id_pasante']} ('{$c['nombres']} {$c['apellidos']}')";
        }
        return count($coincidencias) . " coincidencias de CI: " . implode(' | ', $detalles);
    });

    $h->check('La solicitud que coincide con un pasante describe a la misma persona', function () use ($h) {
        $coincidencias = $h->rows(
            "SELECT s.id_solicitud, s.id_proceso, s.ci, s.postulante,
                    p.id_pasante, p.nombres, p.apellidos
             FROM solicitudes_modalidad s
             INNER JOIN pasantes p ON p.ci = s.ci
             WHERE s.ci IS NOT NULL AND TRIM(s.ci) <> ''
             ORDER BY s.id_solicitud"
        );
        if (!$coincidencias) {
            return true;
        }
        $normalizar = function ($s) {
            $s = strtoupper((string)$s);
            $s = strtr($s, 'ÁÉÍÓÚÜÑ', 'AEIOUUN');
            return preg_replace('/[^A-Z]/', '', $s);
        };
        $malos = [];
        foreach ($coincidencias as $c) {
            $sol = $normalizar($c['postulante']);
            $pas = $normalizar($c['nombres'] . ' ' . $c['apellidos']);
            if ($sol !== $pas) {
                $malos[] = "solicitud {$c['id_solicitud']} (CI {$c['ci']}): el postulante es '{$c['postulante']}'"
                    . " y el pasante {$c['id_pasante']} es '{$c['nombres']} {$c['apellidos']}'";
            }
        }
        return $malos ? implode(' | ', $malos) : true;
    });

    $h->group('Notificaciones');

    $h->check('Ninguna notificación está huérfana (sin proceso y sin pasante)', function () use ($h) {
        $malos = $h->rows(
            'SELECT id_notificacion, titulo, tipo FROM notificaciones
             WHERE id_proceso IS NULL AND id_pasante IS NULL
             ORDER BY id_notificacion'
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " notificaciones sin proceso ni pasante; ejemplo:"
            . " id_notificacion={$e['id_notificacion']} tipo={$e['tipo']}";
    });

    $h->check('No hay notificaciones COMPLETADO para procesos que no cumplen su meta', function () use ($h, $cumple) {
        $malos = $h->rows($cumple . "SELECT b.id_proceso, b.modalidad, b.horas_requeridas, b.horas_acumuladas, b.dias, b.meta_meses
            FROM notificaciones n
            INNER JOIN base b ON b.id_proceso = n.id_proceso
            WHERE n.tipo = 'COMPLETADO'
              AND NOT (
                    (b.modalidad = 'Proyecto de Grado' AND b.dias >= b.meta_meses * 26)
                 OR (b.modalidad <> 'Proyecto de Grado'
                     AND b.horas_requeridas IS NOT NULL AND b.horas_requeridas > 0
                     AND b.horas_acumuladas >= b.horas_requeridas)
              )");
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " notificaciones COMPLETADO sin meta cumplida; ejemplo:"
            . " id_proceso={$e['id_proceso']} modalidad={$e['modalidad']}"
            . " acumuladas={$e['horas_acumuladas']} requeridas={$e['horas_requeridas']}"
            . " dias={$e['dias']} meta_dias=" . ((int)$e['meta_meses'] * 26);
    });

    $h->check('Las notificaciones POR_COMPLETAR van a procesos entre 95% y 100%', function () use ($h) {
        $malos = $h->rows(
            "SELECT n.id_notificacion, n.id_proceso, v.porcentaje_completado
             FROM notificaciones n
             INNER JOIN procesos pr ON pr.id_proceso = n.id_proceso
             LEFT JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
             LEFT JOIN vista_horas_proceso v ON v.id_proceso = n.id_proceso
             WHERE n.tipo = 'POR_COMPLETAR'
               AND COALESCE(m.nombre, 'Pasantía') <> 'Proyecto de Grado'
               AND (v.porcentaje_completado IS NULL
                    OR v.porcentaje_completado < 95
                    OR v.porcentaje_completado >= 100)"
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " notificaciones POR_COMPLETAR fuera del rango 95%-100%; ejemplo:"
            . " id_notificacion={$e['id_notificacion']} proceso={$e['id_proceso']}"
            . " porcentaje=" . var_export($e['porcentaje_completado'], true);
    });

    $h->group('Certificaciones');

    $h->check('No hay certificaciones para procesos que no cumplen su meta', function () use ($h, $cumple) {
        $malos = $h->rows($cumple . "SELECT b.id_proceso, b.modalidad, b.horas_requeridas, b.horas_acumuladas, b.dias, b.meta_meses
            FROM certificaciones ce
            INNER JOIN base b ON b.id_proceso = ce.id_proceso
            WHERE NOT (
                    (b.modalidad = 'Proyecto de Grado' AND b.dias >= b.meta_meses * 26)
                 OR (b.modalidad <> 'Proyecto de Grado'
                     AND b.horas_requeridas IS NOT NULL AND b.horas_requeridas > 0
                     AND b.horas_acumuladas >= b.horas_requeridas)
              )");
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " certificaciones sin meta cumplida; ejemplo:"
            . " id_proceso={$e['id_proceso']} modalidad={$e['modalidad']}"
            . " acumuladas={$e['horas_acumuladas']} requeridas={$e['horas_requeridas']}"
            . " dias={$e['dias']} meta_dias=" . ((int)$e['meta_meses'] * 26);
    });

    $h->check('No hay certificaciones duplicadas por proceso', function () use ($h) {
        $malos = $h->rows(
            'SELECT id_proceso, COUNT(*) AS n FROM certificaciones
             GROUP BY id_proceso HAVING COUNT(*) > 1
             ORDER BY id_proceso'
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " procesos con más de una certificación; ejemplo:"
            . " id_proceso={$e['id_proceso']} certificaciones={$e['n']}";
    });

    $h->check('Las horas certificadas coinciden con las horas acumuladas del proceso', function () use ($h) {
        $malos = $h->rows(
            "SELECT ce.id_certificacion, ce.id_proceso, ce.horas_cumplidas, v.horas_acumuladas
             FROM certificaciones ce
             INNER JOIN procesos pr ON pr.id_proceso = ce.id_proceso
             LEFT JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
             LEFT JOIN vista_horas_proceso v ON v.id_proceso = ce.id_proceso
             WHERE COALESCE(m.nombre, 'Pasantía') <> 'Proyecto de Grado'
               AND (v.horas_acumuladas IS NULL
                    OR ABS(ce.horas_cumplidas - v.horas_acumuladas) > 0.005)"
        );
        if (!$malos) {
            return true;
        }
        $e = $malos[0];
        return count($malos) . " certificaciones con horas distintas de las acumuladas; ejemplo:"
            . " id_certificacion={$e['id_certificacion']} proceso={$e['id_proceso']}"
            . " horas_cumplidas={$e['horas_cumplidas']} horas_acumuladas=" . var_export($e['horas_acumuladas'], true);
    });

    $certificaciones = $h->rows(
        "SELECT ce.id_certificacion, ce.id_proceso, ce.observacion,
                ce.horas_cumplidas, v.horas_acumuladas, v.horas_requeridas
         FROM certificaciones ce
         INNER JOIN procesos pr ON pr.id_proceso = ce.id_proceso
         LEFT JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
         LEFT JOIN vista_horas_proceso v ON v.id_proceso = ce.id_proceso
         WHERE COALESCE(m.nombre, 'Pasantía') <> 'Proyecto de Grado'"
    );

    if (!$certificaciones) {
        $h->skip(
            'La observación del certificado declara las horas y la meta correctas',
            'no hay certificaciones por horas para contrastar'
        );
    } else {
        $h->check('La observación del certificado declara las horas y la meta correctas', function () use ($certificaciones) {
            $malos = [];
            foreach ($certificaciones as $f) {
                $obs = (string)$f['observacion'];
                if (!preg_match('/Acumul.{1,3}\s+([0-9]+(?:\.[0-9]+)?)\s+de\s+([0-9]+)\s+horas/', $obs, $m)) {
                    $malos[] = "certificación {$f['id_certificacion']}: la observación no declara el formato esperado ({$obs})";
                    continue;
                }
                if (abs((float)$m[1] - (float)$f['horas_acumuladas']) > 0.005) {
                    $malos[] = "certificación {$f['id_certificacion']}: la observación dice {$m[1]} horas"
                        . " y el proceso acumuló {$f['horas_acumuladas']}";
                }
                if ((int)$m[2] !== (int)$f['horas_requeridas']) {
                    $malos[] = "certificación {$f['id_certificacion']}: la observación dice una meta de {$m[2]} horas"
                        . " y el proceso requiere {$f['horas_requeridas']}";
                }
            }
            return $malos ? implode(' | ', $malos) : true;
        });
    }
};
