<?php
/**
 * Certificados por cumplimiento - Centro Cultural Don Bosco
 *
 * Tres tracks con su métrica: Pasantía y Trabajo Dirigido por horas,
 * Proyecto de Grado por días. Al completar se crea el registro (una vez
 * por proceso) y el interesado o el staff lo imprime.
 */
require_once __DIR__ . '/notificaciones.php';

function certificadoDelProceso(PDO $db, int $idProceso): ?array {
    $stmt = $db->prepare('SELECT * FROM certificaciones WHERE id_proceso = :id ORDER BY id_certificacion DESC LIMIT 1');
    $stmt->execute([':id' => $idProceso]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Datos listos para certificar si el proceso completó su meta, o null.
 * track: pasantes | td | pg (métrica horas vs días).
 */
function datosParaCertificado(PDO $db, int $idProceso): ?array {
    $stmt = $db->prepare("SELECT pr.*, COALESCE(m.nombre, 'Pasantía') AS modalidad
                          FROM procesos pr LEFT JOIN modalidades m ON pr.id_modalidad = m.id_modalidad
                          WHERE pr.id_proceso = :id LIMIT 1");
    $stmt->execute([':id' => $idProceso]);
    $pr = $stmt->fetch();
    if (!$pr) {
        return null;
    }
    $who = nombreProceso($db, $idProceso);
    $mod = $pr['modalidad'] ?? 'Pasantía';

    if ($mod === 'Proyecto de Grado') {
        $metaMeses = 6;
        if (!empty($pr['fecha_inicio']) && !empty($pr['fecha_fin'])) {
            $dd1 = new DateTime($pr['fecha_inicio']);
            $dd2 = new DateTime($pr['fecha_fin']);
            if ($dd2 > $dd1) {
                $ddiff = $dd1->diff($dd2);
                $metaMeses = max(1, $ddiff->y * 12 + $ddiff->m);
            }
        }
        $metaDias = $metaMeses * 26;
        $stmtD = $db->prepare("SELECT COUNT(DISTINCT CASE WHEN DAYOFWEEK(fecha) <> 1 AND hora_entrada IS NOT NULL THEN fecha END) AS dias,
                                      ROUND(COALESCE(SUM(CASE WHEN hora_entrada IS NOT NULL AND hora_salida IS NOT NULL THEN TIME_TO_SEC(TIMEDIFF(hora_salida, hora_entrada)) / 3600.0 ELSE 0 END), 0), 2) AS hrs
                               FROM asistencias WHERE id_proceso = :id");
        $stmtD->execute([':id' => $idProceso]);
        $r = $stmtD->fetch();
        if ((int)$r['dias'] < $metaDias) {
            return null;
        }
        return [
            'track' => 'pg', 'modalidad' => $mod, 'nombre' => $who['nombre'],
            'dias' => (int)$r['dias'], 'meta_dias' => $metaDias,
            'horas' => (float)$r['hrs'], 'fecha_inicio' => $pr['fecha_inicio'], 'fecha_fin' => $pr['fecha_fin'],
        ];
    }

    $stmtV = $db->prepare('SELECT horas_acumuladas, horas_requeridas, porcentaje_completado FROM vista_horas_proceso WHERE id_proceso = :id LIMIT 1');
    $stmtV->execute([':id' => $idProceso]);
    $v = $stmtV->fetch();
    if (!$v || $v['horas_requeridas'] === null || (float)$v['porcentaje_completado'] < 100) {
        return null;
    }
    return [
        'track' => ($mod === 'Trabajo Dirigido' ? 'td' : 'pasantes'),
        'modalidad' => $mod, 'nombre' => $who['nombre'],
        'horas' => (float)$v['horas_acumuladas'], 'meta_horas' => (int)$v['horas_requeridas'],
        'fecha_inicio' => $pr['fecha_inicio'], 'fecha_fin' => $pr['fecha_fin'],
    ];
}

/**
 * Crea el certificado si corresponde (una vez por proceso). Devuelve la fila.
 */
function emitirCertificado(PDO $db, int $idProceso, $emitidoPor = null): ?array {
    if (certificadoDelProceso($db, $idProceso)) {
        return certificadoDelProceso($db, $idProceso);
    }
    $d = datosParaCertificado($db, $idProceso);
    if ($d === null) {
        return null;
    }
    $tipo = $d['modalidad'];
    $horas = $d['track'] === 'pg' ? $d['horas'] : $d['horas'];
    $obs = $d['track'] === 'pg'
        ? ("Asistió " . $d['dias'] . " de " . $d['meta_dias'] . " días (" . $d['horas'] . " hrs registradas).")
        : ("Acumuló " . $d['horas'] . " de " . $d['meta_horas'] . " horas requeridas.");
    $stmtI = $db->prepare("INSERT INTO certificaciones (id_proceso, emitido_por, fecha_emision, horas_cumplidas, tipo_certificado, numero_certificado, observacion, estado)
                           VALUES (:proc, :por, CURDATE(), :horas, :tipo, 'PENDIENTE', :obs, 'EMITIDO')");
    $stmtI->execute([':proc' => $idProceso, ':por' => $emitidoPor, ':horas' => $horas, ':tipo' => $tipo, ':obs' => $obs]);
    $id = (int)$db->lastInsertId();
    $numero = 'CCDB-' . date('Y') . '-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
    $db->prepare('UPDATE certificaciones SET numero_certificado = :n WHERE id_certificacion = :id')
       ->execute([':n' => $numero, ':id' => $id]);
    return certificadoDelProceso($db, $idProceso);
}
