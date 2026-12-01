<?php
/** Diagnostico de filas que incumplen reglas en Aiven (solo lectura). */
$dsn = "mysql:host=" . getenv('DB_HOST') . ';port=' . (getenv('DB_PORT') ?: '3306')
     . ';dbname=' . getenv('DB_NAME') . ';charset=utf8mb4';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$ssl = getenv('DB_SSL_CA') ?: '';
if ($ssl !== '' && is_readable($ssl)) { $opts[PDO::MYSQL_ATTR_SSL_CA] = $ssl; }
$db = new PDO($dsn, getenv('DB_USER'), getenv('DB_PASS'), $opts);

$qs = [
  'procesos 1,2,3,8,10' =>
    "SELECT pr.id_proceso, pr.id_pasante, m.nombre AS modalidad, pr.estado, pr.fecha_inicio,
            pr.fecha_fin, pr.horas_requeridas, pr.id_turno
     FROM procesos pr LEFT JOIN modalidades m ON m.id_modalidad = pr.id_modalidad
     WHERE pr.id_proceso IN (1,2,3,8,10)",
  'EN_CURSO con fecha vencida' =>
    "SELECT id_proceso, id_pasante, fecha_inicio, fecha_fin, id_turno FROM procesos
     WHERE estado = 'EN_CURSO' AND fecha_fin IS NOT NULL AND fecha_fin < CURDATE()",
  'EN_CURSO sin horario ni turno' =>
    "SELECT id_proceso, id_pasante, fecha_inicio, fecha_fin FROM procesos pr
     WHERE pr.estado = 'EN_CURSO' AND pr.id_turno IS NULL
       AND NOT EXISTS (SELECT 1 FROM proceso_dias pd WHERE pd.id_proceso = pr.id_proceso)",
  'asistencias antes del inicio' =>
    "SELECT a.id_proceso, pr.fecha_inicio, MIN(a.fecha) primera, COUNT(*) n
     FROM asistencias a INNER JOIN procesos pr ON pr.id_proceso = a.id_proceso
     WHERE a.fecha < pr.fecha_inicio GROUP BY a.id_proceso, pr.fecha_inicio",
  'asistencias despues del fin' =>
    "SELECT a.id_proceso, pr.fecha_fin, MAX(a.fecha) ultima, COUNT(*) n
     FROM asistencias a INNER JOIN procesos pr ON pr.id_proceso = a.id_proceso
     WHERE pr.fecha_fin IS NOT NULL AND a.fecha > pr.fecha_fin GROUP BY a.id_proceso, pr.fecha_fin",
];
foreach ($qs as $k => $sql) {
    echo "== {$k}\n";
    foreach ($db->query($sql) as $r) { echo '  ' . implode(' | ', $r) . "\n"; }
    echo "\n";
}

// Contrasenas de los usuarios nuevos: deben verificar Admin123.
echo "== password_verify('Admin123') en usuarios nuevos\n";
$st = $db->query("SELECT usuario, password FROM usuarios
                  WHERE usuario IN ('josue.aticona', 'camila.flores', 'diego.vargas')");
foreach ($st as $r) {
    $ok = password_verify('Admin123', $r['password']);
    echo '  ' . ($ok ? 'OK   ' : 'FALLA') . " {$r['usuario']}\n";
}

// Todos los usuarios: ¿su contrasena es Admin123?
echo "\n== Usuarios de Aiven y contrasena Admin123\n";
foreach ($db->query('SELECT id_usuario, usuario, nombres, apellidos, id_rol, password
                     FROM usuarios ORDER BY id_usuario') as $r) {
    $ok = password_verify('Admin123', $r['password']);
    echo "  {$r['id_usuario']} | {$r['usuario']} | {$r['nombres']} {$r['apellidos']}"
       . ' | rol ' . $r['id_rol'] . ' | Admin123: ' . ($ok ? 'SI' : 'no') . "\n";
}
