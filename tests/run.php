<?php
/**
 * Runner del arnés de testing CCDB.
 *
 *   php tests/run.php            -> ejecuta todas las suites
 *   php tests/run.php esquema    -> solo las suites cuyo nombre coincide
 *
 * Requisitos: PHP 8.1+ con pdo_mysql. Sin composer, sin PHPUnit.
 * Lee la configuración de la app (config/database.php): en local usa XAMPP,
 * en hosting usa las variables DB_* del entorno.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Harness.php';

$only = $argv[1] ?? '';
$useAppDb = true;

// La salida de consola se guarda como evidencia de la corrida.
ob_start();

try {
    $db = Database::getConnection();
} catch (Throwable $e) {
    fwrite(STDERR, "No se pudo conectar a la base de datos: " . $e->getMessage() . PHP_EOL);
    exit(2);
}

$h = new Harness($db);
$suites = glob(__DIR__ . '/suites/*.php');
sort($suites);

$totalTime = microtime(true);
foreach ($suites as $file) {
    $name = basename($file, '.php');
    if ($only !== '' && stripos($name, $only) === false) {
        continue;
    }
    $fn = require $file;
    if (!is_callable($fn)) {
        fwrite(STDERR, "La suite $name no devolvió una función ejecutable." . PHP_EOL);
        exit(2);
    }
    $h->suite($name);
    echo PHP_EOL . "SUITE  $name" . PHP_EOL;
    $before = count($h->results);
    try {
        $fn($h);
    } catch (Throwable $e) {
        $h->assertTrue(false, 'La suite se ejecutó completa', 'Excepción: ' . $e->getMessage());
    }
    foreach (array_slice($h->results, $before) as $r) {
        if ($r['group'] !== '' && $r['group'] !== ($h->results[$before]['group'] ?? '')) {
            echo "  GRUPO " . $r['group'] . PHP_EOL;
        }
        $sym = $r['status'] === Harness::STATUS_PASS ? 'OK  ' : ($r['status'] === Harness::STATUS_FAIL ? 'FALLA' : 'SKIP');
        echo '  ' . $sym . ' ' . $r['name'];
        if ($r['detail'] !== '') {
            echo '  ->  ' . $r['detail'];
        }
        echo PHP_EOL;
    }
}

$c = $h->counts();
$secs = round(microtime(true) - $totalTime, 2);

echo PHP_EOL . str_repeat('=', 64) . PHP_EOL;
echo 'TOTAL ' . $c['total'] . ' asserts | ' . $c[Harness::STATUS_PASS] . ' OK | '
    . $c[Harness::STATUS_FAIL] . ' FALLA | ' . $c[Harness::STATUS_SKIP] . ' SKIP | ' . $secs . ' s' . PHP_EOL;
echo str_repeat('=', 64) . PHP_EOL;

$failures = array_values(array_filter($h->results, fn($r) => $r['status'] === Harness::STATUS_FAIL));
if ($failures) {
    echo PHP_EOL . 'FALLOS DETALLADOS (para triaje con IA):' . PHP_EOL;
    foreach ($failures as $f) {
        echo '- [' . $f['suite'] . '/' . $f['group'] . '] ' . $f['name']
            . ($f['detail'] !== '' ? ' :: ' . $f['detail'] : '') . PHP_EOL;
    }
}

// Reportes para la IA: el agente lee el JSON y propone el fix.
$dir = __DIR__ . '/reports';
if (!is_dir($dir)) {
    @mkdir($dir, 0755, true);
}
$stamp = date('Ymd_His');
file_put_contents($dir . "/resultado_$stamp.json", json_encode([
    'generado'  => date('c'),
    'base'      => $db->query('SELECT DATABASE()')->fetchColumn(),
    'resumen'   => $c,
    'segundos'  => $secs,
    'resultados' => $h->results,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

$md = "# Reporte de testing CCDB" . PHP_EOL . PHP_EOL
    . '- Generado: ' . date('c') . PHP_EOL
    . '- Base: ' . $db->query('SELECT DATABASE()')->fetchColumn() . PHP_EOL
    . '- Resumen: ' . $c['total'] . ' asserts, ' . $c[Harness::STATUS_PASS] . ' OK, '
      . $c[Harness::STATUS_FAIL] . ' FALLA, ' . $c[Harness::STATUS_SKIP] . ' SKIP (' . $secs . ' s)' . PHP_EOL . PHP_EOL
    . '| Suite | Grupo | Caso | Estado | Detalle |' . PHP_EOL
    . '| --- | --- | --- | --- | --- |' . PHP_EOL;
foreach ($h->results as $r) {
    $md .= '| ' . $r['suite'] . ' | ' . $r['group'] . ' | ' . $r['name'] . ' | ' . $r['status'] . ' | '
        . str_replace('|', '/', $r['detail']) . ' |' . PHP_EOL;
}
file_put_contents($dir . "/resultado_$stamp.md", $md);

echo PHP_EOL . 'Reportes: tests/reports/resultado_' . $stamp . '.{json,md}' . PHP_EOL;

$consola = ob_get_clean();
file_put_contents($dir . "/consola_$stamp.txt", $consola);
echo $consola;

exit($c[Harness::STATUS_FAIL] > 0 ? 1 : 0);
