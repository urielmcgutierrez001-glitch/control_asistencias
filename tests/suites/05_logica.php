<?php
/**
 * Suite 05 - Logica de negocio: reglas de sancion y ventanas de marcado.
 *
 * includes/sanciones_reglas.php  -> material, sorteo, exceso y fecha de entrega.
 * includes/marcado.php           -> turno programado y ventanas de entrada/salida.
 *
 * Esta suite es la unica que crea datos: el fixture (proceso + dias) se
 * inserta dentro de una transaccion y se revierte con ROLLBACK en un bloque
 * finally, pase lo que pase con los asserts.
 */
return function (Harness $h) {

    require_once __DIR__ . '/../../includes/sanciones_reglas.php';
    require_once __DIR__ . '/../../includes/marcado.php';

    $h->group('Reglas de sanción');

    $h->check('Un atraso de hasta 5 minutos en la primera vez pide rollos', function () {
        $r = reglaAtraso(5, 1);
        $ok = stripos($r['material'], 'rollos') !== false
            && $r['sorteo'] === null
            && $r['exceso'] === false;
        return $ok ? true : 'material="' . $r['material'] . '" sorteo=' . var_export($r['sorteo'], true)
            . ' exceso=' . var_export($r['exceso'], true);
    });

    $h->check('Un atraso de 9 minutos entra a sorteo', function () {
        $r = reglaAtraso(9, 1);
        $ok = $r['sorteo'] !== null && $r['exceso'] === false;
        return $ok ? true : 'material="' . $r['material'] . '" sorteo=' . var_export($r['sorteo'], true)
            . ' exceso=' . var_export($r['exceso'], true);
    });

    $h->check('Un atraso de 10 minutos entra a sorteo', function () {
        $r = reglaAtraso(10, 1);
        $ok = $r['sorteo'] !== null && $r['exceso'] === false;
        return $ok ? true : 'material="' . $r['material'] . '" sorteo=' . var_export($r['sorteo'], true)
            . ' exceso=' . var_export($r['exceso'], true);
    });

    $h->check('Un atraso de más de 10 minutos es caso de exceso', function () {
        $r = reglaAtraso(11, 1);
        $ok = $r['exceso'] === true && $r['sorteo'] === null;
        return $ok ? true : 'material="' . $r['material'] . '" sorteo=' . var_export($r['sorteo'], true)
            . ' exceso=' . var_export($r['exceso'], true);
    });

    $h->check('La entrega de una sanción cae el lunes siguiente, nunca antes', function () {
        $jueves = new DateTime('2026-11-12');
        $entrega = fechaEntregaSancion($jueves, false);
        $d = new DateTime($entrega);
        $ok = $d->format('N') === '1' && $entrega >= $jueves->format('Y-m-d');
        return $ok ? true : "la entrega cayó en {$entrega} (día de la semana {$d->format('N')})";
    });

    $h->check('La entrega de una sanción impuesta un lunes va al lunes siguiente', function () {
        $lunes = new DateTime('2026-11-09');
        $entrega = fechaEntregaSancion($lunes, false);
        $d = new DateTime($entrega);
        $ok = $d->format('N') === '1' && $entrega > $lunes->format('Y-m-d');
        return $ok ? true : "la entrega cayó en {$entrega} (día de la semana {$d->format('N')})";
    });

    $h->check('La entrega de un caso de exceso cae 15 días después', function () {
        $base = new DateTime('2026-11-12');
        $entrega = fechaEntregaSancion($base, true);
        $esperada = (clone $base)->modify('+15 days')->format('Y-m-d');
        return $entrega === $esperada ? true : "la entrega cayó en {$entrega} y debía caer en {$esperada}";
    });

    $h->group('Ventanas de marcado');

    $db = $h->db();
    $idProceso = null;

    $db->beginTransaction();
    try {
        // Turno de prueba 09:00-12:00 (se reutiliza el existente si lo hay).
        $turno = $h->one(
            "SELECT id_turno, nombre, hora_inicio, hora_fin FROM turnos
             WHERE hora_inicio = '09:00:00' AND hora_fin = '12:00:00'
             ORDER BY id_turno LIMIT 1"
        );
        if ($turno === null) {
            $db->prepare(
                "INSERT INTO turnos (nombre, hora_inicio, hora_fin, estado) VALUES ('Prueba harness', '09:00:00', '12:00:00', 1)"
            )->execute();
            $turno = [
                'id_turno' => (int)$db->lastInsertId(),
                'nombre' => 'Prueba harness',
                'hora_inicio' => '09:00:00',
                'hora_fin' => '12:00:00',
            ];
        }
        $idTurno = (int)$turno['id_turno'];

        // Proceso de pasantia sin turno global, con horario propio por dia.
        $idInstitucion = (int)$h->scalar('SELECT MIN(id_institucion) FROM instituciones');
        $db->prepare(
            "INSERT INTO procesos (id_institucion, id_modalidad, fecha_inicio, horas_requeridas, estado, id_turno)
             VALUES (:inst, NULL, :ini, 100, 'EN_CURSO', NULL)"
        )->execute([':inst' => $idInstitucion > 0 ? $idInstitucion : 1, ':ini' => '2026-11-16']);
        $idProceso = (int)$db->lastInsertId();

        // Solo el lunes 1 (ISO) trabaja en este proceso.
        $db->prepare(
            'INSERT INTO proceso_dias (id_proceso, dia_semana, id_turno) VALUES (:p, 1, :t)'
        )->execute([':p' => $idProceso, ':t' => $idTurno]);

        $h->check('El turno programado del lunes es el configurado para el proceso', function () use ($db, $idProceso) {
            $t = turnoProgramado($db, $idProceso, 1);
            if (!is_array($t)) {
                return 'turnoProgramado devolvió null para un día con fila en proceso_dias';
            }
            $ok = substr((string)$t['hora_inicio'], 0, 8) === '09:00:00'
                && substr((string)$t['hora_fin'], 0, 8) === '12:00:00';
            return $ok ? true : 'el turno recuperado es ' . json_encode($t, JSON_UNESCAPED_UNICODE);
        });

        $h->check('El domingo no tiene turno programado', function () use ($db, $idProceso) {
            $t = turnoProgramado($db, $idProceso, 7);
            return $t === null ? true : 'el domingo devolvió ' . json_encode($t, JSON_UNESCAPED_UNICODE);
        });

        $h->check('Un día sin fila en proceso_dias no tiene turno programado', function () use ($db, $idProceso) {
            $t = turnoProgramado($db, $idProceso, 3);
            return $t === null ? true : 'el miércoles devolvió ' . json_encode($t, JSON_UNESCAPED_UNICODE);
        });

        $h->check('La entrada dentro del horario no se marca fuera de horario', function () use ($db, $idProceso) {
            $v = ventanaEntrada($db, $idProceso, new DateTime('2026-11-16 10:00:00'));
            $ok = $v['fuera_horario'] === false && $v['hora_entrada'] === '10:00:00';
            return $ok ? true : json_encode($v, JSON_UNESCAPED_UNICODE);
        });

        $h->check('La entrada antes del horario se marca fuera de horario', function () use ($db, $idProceso) {
            $v = ventanaEntrada($db, $idProceso, new DateTime('2026-11-16 07:00:00'));
            $ok = $v['fuera_horario'] === true;
            return $ok ? true : json_encode($v, JSON_UNESCAPED_UNICODE);
        });

        $h->check('La salida muy posterior al horario se registra tal cual y queda marcada', function () use ($db, $idProceso) {
            // Contrato del sistema: dentro del margen de cortesia (30 min) la salida
            // se topa al fin del turno; mas alla del margen se registra la hora real
            // y se marca fuera de horario, para no recortar trabajo real.
            $v = ventanaMarcacion($db, $idProceso, new DateTime('2026-11-16 18:20:00'));
            $ok = $v['hora_salida'] === '18:20:00' && $v['fuera_horario'] === true && $v['tope_aplicado'] === false;
            return $ok ? true : json_encode($v, JSON_UNESCAPED_UNICODE);
        });

        $h->check('La salida dentro del margen se topa al fin del turno', function () use ($db, $idProceso) {
            $v = ventanaMarcacion($db, $idProceso, new DateTime('2026-11-16 12:20:00'));
            $ok = $v['hora_salida'] === '12:00:00' && $v['tope_aplicado'] === true && $v['fuera_horario'] === false;
            return $ok ? true : json_encode($v, JSON_UNESCAPED_UNICODE);
        });

        $h->check('La entrada antes del turno dentro del margen se ajusta al inicio', function () use ($db, $idProceso) {
            $v = ventanaEntrada($db, $idProceso, new DateTime('2026-11-16 08:45:00'));
            $ok = $v['hora_entrada'] === '09:00:00' && $v['ajustada'] === true && $v['fuera_horario'] === false;
            return $ok ? true : json_encode($v, JSON_UNESCAPED_UNICODE);
        });

        $h->check('El domingo toda marcación queda fuera de horario', function () use ($db, $idProceso) {
            $entrada = ventanaEntrada($db, $idProceso, new DateTime('2026-11-15 10:00:00'));
            $salida = ventanaMarcacion($db, $idProceso, new DateTime('2026-11-15 11:00:00'));
            $ok = $entrada['fuera_horario'] === true && $salida['fuera_horario'] === true;
            return $ok ? true : json_encode(['entrada' => $entrada, 'salida' => $salida], JSON_UNESCAPED_UNICODE);
        });
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }

    $h->check('El fixture de prueba fue revertido (ROLLBACK)', function () use ($h, $idProceso) {
        if ($idProceso === null) {
            return 'no se pudo crear el proceso de prueba';
        }
        $procesos = (int)$h->scalar('SELECT COUNT(*) FROM procesos WHERE id_proceso = :id', [':id' => $idProceso]);
        $dias = (int)$h->scalar('SELECT COUNT(*) FROM proceso_dias WHERE id_proceso = :id', [':id' => $idProceso]);
        if ($procesos === 0 && $dias === 0) {
            return true;
        }
        return "quedaron {$procesos} procesos y {$dias} filas de proceso_dias del fixture";
    });
};
