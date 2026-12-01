<?php
/** Referencia de Aiven para armar la data realista (solo lectura). */
$host = getenv('DB_HOST'); $port = getenv('DB_PORT') ?: '3306';
$name = getenv('DB_NAME'); $user = getenv('DB_USER'); $pass = getenv('DB_PASS');
$ssl  = getenv('DB_SSL_CA') ?: '';
$dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
if ($ssl !== '' && is_readable($ssl)) { $opts[PDO::MYSQL_ATTR_SSL_CA] = $ssl; }
$db = new PDO($dsn, $user, $pass, $opts);

$qs = [
  'carreras'   => 'SELECT id_carrera, nombre, id_universidad FROM carreras ORDER BY id_carrera',
  'instituciones' => 'SELECT id_institucion, nombre FROM instituciones ORDER BY id_institucion',
  'estados_proceso' => 'SELECT estado, COUNT(*) n FROM procesos GROUP BY estado',
  'turnos'     => 'SELECT id_turno, nombre, hora_inicio, hora_fin FROM turnos ORDER BY id_turno',
  'proceso_dias' => 'SELECT id_proceso, dia_semana, id_turno FROM proceso_dias ORDER BY id_proceso, dia_semana',
  'asistencias_por_proceso' => 'SELECT id_proceso, COUNT(*) n, MIN(fecha) f1, MAX(fecha) f2 FROM asistencias GROUP BY id_proceso',
  'roles'      => 'SELECT id_rol, nombre FROM roles ORDER BY id_rol',
  'solicitudes' => 'SELECT COUNT(*) n FROM solicitudes_modalidad',
  'notificaciones' => 'SELECT COUNT(*) n FROM notificaciones',
  'tutores'    => 'SELECT id_tutor, nombre, cargo FROM tutores ORDER BY id_tutor',
];
foreach ($qs as $k => $sql) {
    echo "== {$k}\n";
    try {
        foreach ($db->query($sql) as $r) { echo '  ' . implode(' | ', $r) . "\n"; }
    } catch (PDOException $e) { echo '  ERROR: ' . $e->getMessage() . "\n"; }
    echo "\n";
}
