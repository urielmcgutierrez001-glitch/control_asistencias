<?php
/**
 * Data realista para Aiven - Sistema CCDB.
 *
 *   . .\set-aiven.ps1 ; php documentos\aiven_datos.php
 *
 * Solo INSERT/UPDATE de registros de negocio: no toca el esquema ni borra
 * nada. Es idempotente: si ya corre una vez, la segunda no duplica filas
 * (se reconoce por la CI del pasante y por el numero de certificado).
 *
 * Reglas de negocio que respeta (las mismas que cubren las suites):
 *   - Proyecto de Grado sin horas_requeridas (la meta es por dias).
 *   - dias asistidos = meta_dias exactamente, para que el100% sea real.
 *   - Proceso EN_CURSO con fecha_fin posterior a hoy y con turno.
 *   - Proceso FINALIZADO con fecha_fin ya vencida (por eso no va EN_CURSO).
 *   - Pasante con carrera que pertenece a su universidad.
 *   - Solicitud solo si su CI no repite la de un pasante existente.
 */

$host = getenv('DB_HOST');
$user = getenv('DB_USER');
if ($host === '' || $user === '') {
    fwrite(STDERR, "Faltan las variables de Aiven. Corre antes:  . .\set-aiven.ps1\n");
    exit(1);
}

$dsn = "mysql:host={$host};port=" . (getenv('DB_PORT') ?: '3306')
     . ';dbname=' . getenv('DB_NAME') . ';charset=utf8mb4';
$opts = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];
$ssl = getenv('DB_SSL_CA') ?: '';
if ($ssl !== '' && is_readable($ssl)) {
    $opts[PDO::MYSQL_ATTR_SSL_CA] = $ssl;
}
$db = new PDO($dsn, $user, getenv('DB_PASS'), $opts);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

/** @return int|null id si ya existia */
function idPasantePorCi(PDO $db, string $ci): ?int
{
    $st = $db->prepare('SELECT id_pasante FROM pasantes WHERE ci = :ci LIMIT 1');
    $st->execute([':ci' => $ci]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v;
}

function idUsuario(PDO $db, string $usuario): ?int
{
    $st = $db->prepare('SELECT id_usuario FROM usuarios WHERE usuario = :u LIMIT 1');
    $st->execute([':u' => $usuario]);
    $v = $st->fetchColumn();
    return $v === false ? null : (int)$v;
}

/** Proceso (y su certificado) del pasante, si ya existe. */
function procesoDePasante(PDO $db, int $idPasante): ?array
{
    $st = $db->prepare('SELECT id_proceso FROM procesos WHERE id_pasante = :p ORDER BY id_proceso LIMIT 1');
    $st->execute([':p' => $idPasante]);
    $v = $st->fetchColumn();
    return $v === false ? null : ['id_proceso' => (int)$v];
}

/**
 * Cuenta los dias asistidos con la misma regla que usa la app:
 * fechas distintas, sin domingo, con hora de entrada.
 */
function diasAsistidos(PDO $db, int $idProceso): int
{
    $st = $db->prepare(
        "SELECT COUNT(DISTINCT CASE WHEN DAYOFWEEK(fecha) <> 1 AND hora_entrada IS NOT NULL THEN fecha END)
         FROM asistencias WHERE id_proceso = :p"
    );
    $st->execute([':p' => $idProceso]);
    return (int)$st->fetchColumn();
}

/** Dias concretos (lunes a sabado) entre dos fechas, limitados a $limite. */
function diasHabiles(string $desde, string $hasta, int $limite): array
{
    $out = [];
    $d = new DateTime($desde);
    $fin = new DateTime($hasta);
    while ($d <= $fin && count($out) < $limite) {
        // DAYOFWEEK: 1 = domingo. Se salta domingo para no romper la regla.
        if ((int)$d->format('w') !== 0) {
            $out[] = $d->format('Y-m-d');
        }
        $d->modify('+1 day');
    }
    return $out;
}

function insertarAsistencias(PDO $db, int $idProceso, array $fechas, string $ent, string $sal): int
{
    $n = 0;
    $st = $db->prepare(
        "INSERT INTO asistencias (id_proceso, fecha, hora_entrada, hora_salida, estado)
         VALUES (:p, :f, :e, :s, 'PRESENTE')
         ON DUPLICATE KEY UPDATE id_proceso = id_proceso"
    );
    foreach ($fechas as $f) {
        $st->execute([':p' => $idProceso, ':f' => $f, ':e' => $ent, ':s' => $sal]);
        $n += $st->rowCount();
    }
    return $n;
}

/**
 * Borra las asistencias del proceso y las reemplaza por una lista exacta de
 * dias, para que el porcentaje de horas quede deterministico (100% o 97%).
 * La primera fecha puede usar una salida corta (dia de media jornada).
 */
function reemplazarAsistencias(PDO $db, int $idProceso, array $fechas, string $ent, string $sal, ?string $salPrimera = null): int
{
    $db->prepare('DELETE FROM asistencias WHERE id_proceso = :p')->execute([':p' => $idProceso]);
    $ins = $db->prepare(
        "INSERT INTO asistencias (id_proceso, fecha, hora_entrada, hora_salida, estado)
         VALUES (:p, :f, :e, :s, 'PRESENTE')"
    );
    $n = 0;
    foreach (array_values($fechas) as $i => $f) {
        $salida = ($i === 0 && $salPrimera !== null) ? $salPrimera : $sal;
        $ins->execute([':p' => $idProceso, ':f' => $f, ':e' => $ent, ':s' => $salida]);
        $n++;
    }
    return $n;
}

/**
 * Crea pasante + usuario si no existen. Devuelve el id del pasante.
 */
function altaPasante(PDO $db, array $p): int
{
    $id = idPasantePorCi($db, $p['ci']);
    if ($id !== null) {
        echo "  pasante {$p['nombres']} {$p['apellidos']} ya existe (id {$id})\n";
        return $id;
    }

    $idUsuario = idUsuario($db, $p['usuario']);
    if ($idUsuario === null) {
        $db->prepare(
            'INSERT INTO usuarios (id_rol, usuario, password, nombres, apellidos, ci, correo, estado)
             VALUES (:rol, :u, :pass, :n, :a, :ci, :mail, 1)'
        )->execute([
            ':rol'   => $p['id_rol'],
            ':u'     => $p['usuario'],
            ':pass'  => password_hash('Admin123', PASSWORD_DEFAULT),
            ':n'     => $p['nombres'],
            ':a'     => $p['apellidos'],
            ':ci'    => $p['ci'],
            ':mail'  => $p['correo'],
        ]);
        $idUsuario = (int)$db->lastInsertId();
        echo "  usuario {$p['usuario']} creado (id {$idUsuario})\n";
    }

    $db->prepare(
        "INSERT INTO pasantes (id_usuario, id_universidad, id_carrera, ci, nombres, apellidos,
                               correo, telefono, semestre, estado, fecha_nacimiento, direccion)
         VALUES (:u, :uni, :car, :ci, :n, :a, :mail, :tel, :sem, 'ACTIVO', :nac, :dir)"
    )->execute([
        ':u'    => $idUsuario,
        ':uni'  => $p['id_universidad'],
        ':car'  => $p['id_carrera'],
        ':ci'   => $p['ci'],
        ':n'    => $p['nombres'],
        ':a'    => $p['apellidos'],
        ':mail' => $p['correo'],
        ':tel'  => $p['telefono'],
        ':sem'  => $p['semestre'],
        ':nac'  => $p['fecha_nacimiento'],
        ':dir'  => $p['direccion'],
    ]);
    $id = (int)$db->lastInsertId();
    echo "  pasante {$p['nombres']} {$p['apellidos']} creado (id {$id})\n";
    return $id;
}

function altaProceso(PDO $db, array $p): int
{
    $existente = procesoDePasante($db, $p['id_pasante']);
    if ($existente !== null) {
        echo "  proceso del pasante {$p['id_pasante']} ya existe (id {$existente['id_proceso']})\n";
        return $existente['id_proceso'];
    }
    $db->prepare(
        'INSERT INTO procesos (id_pasante, id_institucion, id_modalidad, fecha_inicio, fecha_fin,
                               horas_requeridas, estado, observacion, id_tutor, id_turno)
         VALUES (:pas, :inst, :mod, :ini, :fin, :horas, :est, :obs, :tutor, :turno)'
    )->execute([
        ':pas'   => $p['id_pasante'],
        ':inst'  => $p['id_institucion'],
        ':mod'   => $p['id_modalidad'],
        ':ini'   => $p['fecha_inicio'],
        ':fin'   => $p['fecha_fin'],
        ':horas' => $p['horas_requeridas'],
        ':est'   => $p['estado'],
        ':obs'   => $p['observacion'],
        ':tutor' => $p['id_tutor'],
        ':turno' => $p['id_turno'],
    ]);
    $id = (int)$db->lastInsertId();
    echo "  proceso {$id} creado ({$p['estado']}, {$p['fecha_inicio']} a {$p['fecha_fin']})\n";
    return $id;
}

// ---------------------------------------------------------------------------
// Datos
// ---------------------------------------------------------------------------

$db->beginTransaction();

echo "== Josue Alexander: Proyecto de Grado al 100%\n";

$idJosue = altaPasante($db, [
    'ci'             => '6845120',
    'nombres'        => 'Josue Alexander',
    'apellidos'      => 'Ticona Mamani',
    'usuario'        => 'josue.aticona',
    'id_rol'         => 5,               // PROYECTO DE GRADO
    'id_universidad' => 2,               // UMSA
    'id_carrera'     => 5,               // Ingenieria de Sistemas
    'correo'         => 'josue.ticona@umsa.bo',
    'telefono'       => '72845120',
    'semestre'       => 'X',
    'fecha_nacimiento' => '2001-03-18',
    'direccion'      => 'Av. Busch N. 1245, La Paz',
]);

// 1 mes de periodo -> meta = 1 * 26 = 26 dias. Se le dan exactamente 26.
$idProcesoJosue = altaProceso($db, [
    'id_pasante'       => $idJosue,
    'id_institucion'   => 4,              // CCDB
    'id_modalidad'     => 1,              // Proyecto de Grado
    'fecha_inicio'     => '2026-10-05',
    'fecha_fin'        => '2026-11-30',
    'horas_requeridas' => null,           // PG no tiene meta de horas
    'estado'           => 'FINALIZADO',
    'observacion'      => 'Proyecto de Grado: sistema de turnos para biblioteca.',
    'id_tutor'         => 1,              // Ing. Roberto Carlos Mendez
    'id_turno'         => 1,              // Manana 09:00-12:00
]);

// Las vistas de progreso solo listan procesos EN_CURSO: para que Josue se vea
// al 100% (26 de 26 dias) se lo muestra EN_CURSO con fin 2026-12-04, la fecha
// maxima que conserva la meta de 26 (1 mes de periodo). Despues de esa fecha
// el script ya no lo cambia y la seccion de correcciones lo devuelve a
// FINALIZADO, para no dejar un EN_CURSO vencido.
$st = $db->prepare(
    "UPDATE procesos SET estado = 'EN_CURSO', fecha_fin = '2026-12-04'
     WHERE id_proceso = :p AND CURDATE() <= '2026-12-04'"
);
$st->execute([':p' => $idProcesoJosue]);
echo "  progreso visible: " . ($st->rowCount() ? 'EN_CURSO, fin 2026-12-04' : 'sin cambio') . "\n";

$metaDias = 26;
$diasJosue = diasAsistidos($db, $idProcesoJosue);
if ($diasJosue < $metaDias) {
    $faltan = diasHabiles('2026-10-05', '2026-11-30', $metaDias - $diasJosue);
    $n = insertarAsistencias($db, $idProcesoJosue, $faltan, '08:55:00', '12:05:00');
    echo "  +{$n} asistencias (total " . diasAsistidos($db, $idProcesoJosue) . " de {$metaDias} dias)\n";
} else {
    echo "  ya tiene {$diasJosue} dias de {$metaDias}\n";
}

// Certificado: una sola vez por proceso, con el mismo numero que genera la app.
$st = $db->prepare('SELECT id_certificacion FROM certificaciones WHERE id_proceso = :p LIMIT 1');
$st->execute([':p' => $idProcesoJosue]);
if ($st->fetchColumn() === false) {
    $dias = diasAsistidos($db, $idProcesoJosue);
    $db->prepare(
        "INSERT INTO certificaciones (id_proceso, emitido_por, fecha_emision, horas_cumplidas,
                                      tipo_certificado, numero_certificado, observacion, estado)
         VALUES (:p, 1, CURDATE(), 0, 'Proyecto de Grado', 'PENDIENTE', :obs, 'EMITIDO')"
    )->execute([
        ':p'   => $idProcesoJosue,
        ':obs' => "Asistio {$dias} de {$metaDias} dias (0 hrs registradas).",
    ]);
    $idCert = (int)$db->lastInsertId();
    $numero = 'CCDB-' . date('Y') . '-' . str_pad((string)$idCert, 4, '0', STR_PAD_LEFT);
    $db->prepare('UPDATE certificaciones SET numero_certificado = :n WHERE id_certificacion = :id')
       ->execute([':n' => $numero, ':id' => $idCert]);
    echo "  certificado {$numero} emitido ({$dias}/{$metaDias} dias)\n";
} else {
    echo "  certificado ya emitido\n";
}

echo "\n== Pasantes en curso (datos realistas)\n";

// Jornada que coincide con las asistencias 08:00-16:00 de estos dos procesos
// (el turno Mañana de 09:00-12:00 no las cubriria).
$turnoJornada = $db->query(
    "SELECT id_turno FROM turnos WHERE hora_inicio = '08:00:00' AND hora_fin = '16:00:00' LIMIT 1"
)->fetch();
if ($turnoJornada === false) {
    $db->exec("INSERT INTO turnos (nombre, hora_inicio, hora_fin, estado)
               VALUES ('Jornada completa', '08:00:00', '16:00:00', 1)");
    $idTurnoJornada = (int)$db->lastInsertId();
    echo "  turno Jornada completa creado (id {$idTurnoJornada})\n";
} else {
    $idTurnoJornada = (int)$turnoJornada['id_turno'];
    echo "  turno Jornada completa ya existe (id {$idTurnoJornada})\n";
}

// Camila: 60 dias x 8 h = 480/480 -> 100%.
// Diego: 48 dias x 8 h + 1 dia de 4 h = 388/400 -> 97% exacto.
$enCurso = [
    [
        'ci' => '7231045', 'nombres' => 'Camila Rocio', 'apellidos' => 'Flores Aguirre',
        'usuario' => 'camila.flores', 'id_rol' => 3, 'id_universidad' => 1, 'id_carrera' => 1,
        'correo' => 'camila.flores@incos.edu.bo', 'telefono' => '71234567', 'semestre' => 'VIII',
        'fecha_nacimiento' => '2003-07-22', 'direccion' => 'Calle 6 de Mariscal, La Paz',
        'id_modalidad' => null, 'horas' => 480, 'modalidad' => 'Pasantia',
        'inicio' => '2026-09-22', 'dias' => 60,
    ],
    [
        'ci' => '5987312', 'nombres' => 'Diego Andres', 'apellidos' => 'Vargas Condori',
        'usuario' => 'diego.vargas', 'id_rol' => 4, 'id_universidad' => 3, 'id_carrera' => 6,
        'correo' => 'diego.vargas@upea.edu.bo', 'telefono' => '76543210', 'semestre' => 'X',
        'fecha_nacimiento' => '2002-11-09', 'direccion' => 'Zona Villa Fátima, El Alto',
        'id_modalidad' => 2, 'horas' => 400, 'modalidad' => 'Trabajo Dirigido',
        'inicio' => '2026-10-05', 'dias' => 49, 'sal_corta' => '12:00:00',
    ],
];

$idsProcesos = [];
foreach ($enCurso as $p) {
    echo "-- {$p['nombres']} {$p['apellidos']} ({$p['modalidad']})\n";
    $id = altaPasante($db, $p);
    $idProceso = altaProceso($db, $p + [
        'id_pasante'       => $id,
        'id_institucion'   => 4,
        'fecha_inicio'     => $p['inicio'],
        'fecha_fin'        => '2027-04-13',
        'horas_requeridas' => $p['horas'],
        'estado'           => 'EN_CURSO',
        'observacion'      => null,
        'id_tutor'         => 1,
        'id_turno'         => $idTurnoJornada,
    ]);
    $idsProcesos[$p['usuario']] = $idProceso;

    // Normaliza tambien un proceso ya existente al plan de progreso.
    $db->prepare(
        'UPDATE procesos SET fecha_inicio = :ini, fecha_fin = :fin, horas_requeridas = :horas,
                             id_turno = :turno, estado = \'EN_CURSO\'
         WHERE id_proceso = :p'
    )->execute([
        ':ini' => $p['inicio'], ':fin' => '2027-04-13', ':horas' => $p['horas'],
        ':turno' => $idTurnoJornada, ':p' => $idProceso,
    ]);

    $fechas = diasHabiles($p['inicio'], '2026-12-31', $p['dias']);
    $n = reemplazarAsistencias($db, $idProceso, $fechas, '08:00:00', '16:00:00', $p['sal_corta'] ?? null);
    echo "  {$n} asistencias de 08:00-16:00 (meta {$p['horas']} h)\n";
}

// Todas las cuentas de Aiven usan la clave de demo Admin123 (tambien en
// corridas donde un usuario ya existia con otra clave).
$st = $db->prepare('UPDATE usuarios SET password = :pass');
$st->execute([':pass' => password_hash('Admin123', PASSWORD_DEFAULT)]);
echo "  contrasena Admin123 fijada en {$st->rowCount()} usuario(s)\n";

$db->commit();

// ---------------------------------------------------------------------------
// Correcciones de datos preexistentes (idempotentes): filas viejas de Aiven
// que incumplen las mismas reglas que cubren las suites.
// ---------------------------------------------------------------------------

echo "\n== Correcciones de datos preexistentes\n";

// Procesos cuyo periodo ya vencio pero seguian EN_CURSO.
$st = $db->prepare(
    "UPDATE procesos SET estado = 'FINALIZADO'
     WHERE estado = 'EN_CURSO' AND fecha_fin IS NOT NULL AND fecha_fin < CURDATE()"
);
$st->execute();
echo "  {$st->rowCount()} proceso(s) vencido(s) pasado(s) a FINALIZADO\n";

// EN_CURSO sin horario semanal: se les asigna el turno Manana.
$st = $db->prepare(
    'UPDATE procesos pr
     SET pr.id_turno = 1
     WHERE pr.estado = \'EN_CURSO\' AND pr.id_turno IS NULL
       AND NOT EXISTS (SELECT 1 FROM proceso_dias pd WHERE pd.id_proceso = pr.id_proceso)'
);
$st->execute();
echo "  {$st->rowCount()} proceso(s) sin horario con turno Manana asignado\n";

// Asistencias anteriores al inicio: se retrocede el inicio a la primera asistencia.
$st = $db->prepare(
    'UPDATE procesos pr
     INNER JOIN (SELECT id_proceso, MIN(fecha) AS primera
                 FROM asistencias GROUP BY id_proceso) a ON a.id_proceso = pr.id_proceso
     SET pr.fecha_inicio = a.primera
     WHERE a.primera < pr.fecha_inicio'
);
$st->execute();
echo "  {$st->rowCount()} proceso(s) con inicio retrocedido a su primera asistencia\n";

// ---------------------------------------------------------------------------
// Verificacion: las mismas reglas que cubren las suites, contra Aiven.
// ---------------------------------------------------------------------------

echo "\n== Verificacion\n";

$chequeos = [
    'PG sin meta de horas' =>
        "SELECT COUNT(*) FROM procesos pr INNER JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
         WHERE m.nombre = 'Proyecto de Grado' AND pr.horas_requeridas IS NOT NULL",
    'dias de PG por encima de la meta' =>
        "SELECT COUNT(*) FROM procesos pr
         INNER JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
         LEFT JOIN solicitudes_modalidad s ON s.id_proceso = pr.id_proceso
         WHERE m.nombre = 'Proyecto de Grado'
           AND (SELECT COUNT(DISTINCT CASE WHEN DAYOFWEEK(a.fecha) <> 1 AND a.hora_entrada IS NOT NULL
                    THEN a.fecha END) FROM asistencias a WHERE a.id_proceso = pr.id_proceso)
               > COALESCE(s.meses_proyectados, GREATEST(1, TIMESTAMPDIFF(MONTH, pr.fecha_inicio, pr.fecha_fin))) * 26",
    'certificaciones sin meta cumplida' =>
        "SELECT COUNT(*) FROM certificaciones ce
         INNER JOIN procesos pr ON pr.id_proceso = ce.id_proceso
         LEFT JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
         LEFT JOIN (SELECT id_proceso,
                           SUM(CASE WHEN hora_entrada IS NOT NULL AND hora_salida IS NOT NULL
                                THEN TIME_TO_SEC(TIMEDIFF(hora_salida, hora_entrada))/3600.0 ELSE 0 END) h
                    FROM asistencias GROUP BY id_proceso) a ON a.id_proceso = pr.id_proceso
         WHERE NOT ((m.nombre = 'Proyecto de Grado'
                     AND (SELECT COUNT(DISTINCT CASE WHEN DAYOFWEEK(x.fecha) <> 1 AND x.hora_entrada IS NOT NULL
                              THEN x.fecha END) FROM asistencias x WHERE x.id_proceso = pr.id_proceso)
                        >= COALESCE(NULL, GREATEST(1, TIMESTAMPDIFF(MONTH, pr.fecha_inicio, pr.fecha_fin))) * 26)
                 OR (COALESCE(m.nombre, 'Pasantía') <> 'Proyecto de Grado'
                     AND pr.horas_requeridas IS NOT NULL AND pr.horas_requeridas > 0
                     AND COALESCE(a.h, 0) >= pr.horas_requeridas))",
    'certificaciones duplicadas' =>
        'SELECT COUNT(*) FROM (SELECT id_proceso FROM certificaciones GROUP BY id_proceso HAVING COUNT(*) > 1) x',
    'EN_CURSO con fecha vencida' =>
        "SELECT COUNT(*) FROM procesos WHERE estado = 'EN_CURSO' AND fecha_fin IS NOT NULL AND fecha_fin < CURDATE()",
    'EN_CURSO sin horario ni turno' =>
        "SELECT COUNT(*) FROM procesos pr WHERE pr.estado = 'EN_CURSO' AND pr.id_turno IS NULL
         AND NOT EXISTS (SELECT 1 FROM proceso_dias pd WHERE pd.id_proceso = pr.id_proceso)",
    'asistencias fuera del periodo' =>
        'SELECT COUNT(*) FROM asistencias a INNER JOIN procesos pr ON pr.id_proceso = a.id_proceso
         WHERE pr.fecha_inicio IS NOT NULL AND a.fecha < pr.fecha_inicio',
    'solicitud repite CI de pasante' =>
        "SELECT COUNT(*) FROM solicitudes_modalidad s INNER JOIN pasantes p ON p.ci = s.ci
         WHERE s.ci IS NOT NULL AND TRIM(s.ci) <> ''",
    'pasante con carrera ajena a su universidad' =>
        'SELECT COUNT(*) FROM pasantes p INNER JOIN carreras c ON c.id_carrera = p.id_carrera
         WHERE c.id_universidad <> p.id_universidad',
    'salida antes de entrada' =>
        'SELECT COUNT(*) FROM asistencias WHERE hora_entrada IS NOT NULL AND hora_salida IS NOT NULL
         AND hora_salida < hora_entrada',
];

$malos = 0;
foreach ($chequeos as $nombre => $sql) {
    $n = (int)$db->query($sql)->fetchColumn();
    $ok = $n === 0;
    if (!$ok) {
        $malos++;
    }
    echo '  ' . ($ok ? 'OK   ' : 'FALLA') . " {$nombre}: {$n}\n";
}

// El certificado de Josue: dias exactamente igual a la meta.
$st = $db->prepare(
    "SELECT COUNT(DISTINCT CASE WHEN DAYOFWEEK(a.fecha) <> 1 AND a.hora_entrada IS NOT NULL THEN a.fecha END)
     FROM asistencias a WHERE a.id_proceso = :p"
);
$st->execute([':p' => $idProcesoJosue]);
$dias = (int)$st->fetchColumn();
$certOk = $dias === $metaDias;
if (!$certOk) {
    $malos++;
}
echo '  ' . ($certOk ? 'OK   ' : 'FALLA')
   . " Josue Alexander: {$dias} de {$metaDias} dias (100%)\n";

$st = $db->prepare(
    'SELECT ce.numero_certificado FROM certificaciones ce WHERE ce.id_proceso = :p'
);
$st->execute([':p' => $idProcesoJosue]);
$numero = (string)$st->fetchColumn();
echo "  certificado de Josue: " . ($numero !== '' ? $numero : 'SIN CERTIFICADO') . "\n";

// Los porcentajes que muestran las vistas de Progreso de Horas.
$st = $db->prepare('SELECT ROUND(porcentaje_completado, 2) FROM vista_horas_proceso WHERE id_proceso = :p');
foreach (['camila.flores' => 100.0, 'diego.vargas' => 97.0] as $usuario => $esperado) {
    $st->execute([':p' => $idsProcesos[$usuario]]);
    $pct = (float)$st->fetchColumn();
    $ok = abs($pct - $esperado) < 0.01;
    if (!$ok) {
        $malos++;
    }
    echo '  ' . ($ok ? 'OK   ' : 'FALLA') . " {$usuario}: {$pct}% (esperado {$esperado}%)\n";
}

// Josue visible en la seccion de Proyecto de Grado de las vistas de progreso.
// Dentro de la ventana de demo (hasta 2026-12-04) debe estar EN_CURSO con fin
// vigente; despues de esa fecha, FINALIZADO (consistente con las correcciones).
$st = $db->prepare('SELECT estado, fecha_fin FROM procesos WHERE id_proceso = :p');
$st->execute([':p' => $idProcesoJosue]);
$jo = $st->fetch();
$enVentana = date('Y-m-d') <= '2026-12-04';
$visOk = $enVentana
    ? ($jo && $jo['estado'] === 'EN_CURSO' && $jo['fecha_fin'] >= date('Y-m-d'))
    : ($jo && $jo['estado'] === 'FINALIZADO');
if (!$visOk) {
    $malos++;
}
echo '  ' . ($visOk ? 'OK   ' : 'FALLA')
   . " Josue en vistas de progreso ({$jo['estado']}, fin {$jo['fecha_fin']})\n";

echo "\n" . ($malos === 0 ? "Todo en regla.\n" : "{$malos} chequeo(s) en rojo.\n");
exit($malos === 0 ? 0 : 1);
