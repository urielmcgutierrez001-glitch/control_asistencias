<?php
/**
 * Inspecciona el estado actual de Aiven (solo lectura).
 * Uso: . .\set-aiven.ps1; php documentos/aiven_estado.php
 */
$host = getenv('DB_HOST') ?: '';
$port = getenv('DB_PORT') ?: '3306';
$name = getenv('DB_NAME') ?: 'sistema_pasantes_ccdb';
$user = getenv('DB_USER') ?: '';
$pass = getenv('DB_PASS') ?: '';
$ssl  = getenv('DB_SSL_CA') ?: '';

if ($host === '' || $user === '') {
    fwrite(STDERR, "Faltan variables de entorno. Corre antes: . .\set-aiven.ps1\n");
    exit(1);
}

$dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
$opts = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];
if ($ssl !== '' && is_readable($ssl)) {
    $opts[PDO::MYSQL_ATTR_SSL_CA] = $ssl;
}

try {
    $db = new PDO($dsn, $user, $pass, $opts);
} catch (PDOException $e) {
    fwrite(STDERR, "Conexion fallida: " . $e->getMessage() . "\n");
    exit(1);
}

echo "Conectado a {$host} / {$name}\n\n";

$tablas = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
echo "Tablas: " . count($tablas) . "\n\n";

foreach (['usuarios', 'pasantes', 'procesos', 'certificaciones', 'modalidades'] as $t) {
    if (!in_array($t, $tablas, true)) {
        echo "== {$t}: NO EXISTE\n\n";
        continue;
    }
    $n = $db->query("SELECT COUNT(*) FROM {$t}")->fetchColumn();
    echo "== {$t}: {$n} filas\n";
    if ((int)$n > 0) {
        $sql = match ($t) {
            'usuarios'      => 'SELECT id_usuario, usuario, nombres, apellidos, id_rol, estado FROM usuarios ORDER BY id_usuario',
            'pasantes'      => 'SELECT id_pasante, nombres, apellidos, ci FROM pasantes ORDER BY id_pasante',
            'procesos'      => 'SELECT id_proceso, id_pasante, id_modalidad, fecha_inicio, fecha_fin, horas_requeridas, estado FROM procesos ORDER BY id_proceso',
            'certificaciones' => 'SELECT id_certificacion, id_proceso, numero_certificado, tipo_certificado, horas_cumplidas, fecha_emision FROM certificaciones ORDER BY id_certificacion',
            'modalidades'   => 'SELECT id_modalidad, nombre, horas_requeridas_base FROM modalidades ORDER BY id_modalidad',
        };
        foreach ($db->query($sql) as $r) {
            echo '  ' . implode(' | ', array_map(fn($v) => (string)$v, $r)) . "\n";
        }
    }
    echo "\n";
}
