<?php
/**
 * Genera el documento de 2 hojas del DEMO a partir de la ultima corrida real.
 *
 *   php documentos/generar_demo.php
 *
 * Los numeros del documento NO se escriben a mano: se leen del reporte JSON
 * que deja tests/run.php. Si el arnes falla, el documento lo muestra.
 */
require_once __DIR__ . '/../config/database.php';

$dirReportes = __DIR__ . '/../tests/reports';
$archivos = glob($dirReportes . '/resultado_*.json');
if (!$archivos) {
    fwrite(STDERR, "No hay reportes: corré primero 'php tests/run.php'." . PHP_EOL);
    exit(1);
}
sort($archivos);
$ruta = end($archivos);
$reporte = json_decode((string)file_get_contents($ruta), true);
if (!$reporte) {
    fwrite(STDERR, "No se pudo leer el reporte $ruta" . PHP_EOL);
    exit(1);
}

// Consola de la misma corrida (el .txt se escribe junto al .json)
$consolaTxt = preg_replace('/resultado_/', 'consola_', basename($ruta, '.json')) . '.txt';
$consola = is_file($dirReportes . '/' . $consolaTxt)
    ? (string)file_get_contents($dirReportes . '/' . $consolaTxt)
    : '';

// Recorte de la consola: arranque y cierre, con el medio elido.
$lineas = array_values(array_filter(array_map('rtrim', explode("\n", $consola)), 'strlen'));
$total = count($lineas);
$inicio = array_slice($lineas, 0, 4);
$final = array_slice($lineas, -6);
$muestra = implode("\n", $inicio)
    . "\n  ... (" . max(0, $total - count($inicio) - count($final)) . " lineas omitidas)"
    . "\n" . implode("\n", $final);

// Resumen por suite
$descripciones = [
    '01_esquema'        => ['Esquema', 'FK sin huerfanas (recorre information_schema), unicidad, CHECK de turnos y dias'],
    '02_reglas_negocio' => ['Reglas de negocio', 'Recalcula horas, descuentos, % y meta de dias desde las tablas base y lo compara con la vista'],
    '03_migraciones'    => ['Migraciones', 'Instala en una base descartable y corre cada migracion DOS veces: deben ser idempotentes'],
    '04_dominio'        => ['Dominio', 'Procesos sin horario, notificaciones huerfanas, certificados sin meta cumplida'],
    '05_logica'         => ['Logica pura', 'Tabla de sanciones, fechas de entrega y ventanas de marcado (fixture con ROLLBACK)'],
    '06_autorizacion'   => ['Autorizacion', 'Vistas de personal exigen rol, el pasante acotado a su proceso, sin eval/exec'],
];
$porSuite = [];
foreach ($reporte['resultados'] as $r) {
    $porSuite[$r['suite']]['total'] = ($porSuite[$r['suite']]['total'] ?? 0) + 1;
    $porSuite[$r['suite']][$r['status']] = ($porSuite[$r['suite']][$r['status']] ?? 0) + 1;
}
$filas = '';
$n = 0;
foreach ($porSuite as $suite => $c) {
    $n++;
    $desc = $descripciones[$suite] ?? ['Suite', ''];
    $filas .= '<tr><td>' . $n . '</td><td><b>' . htmlspecialchars($desc[0]) . '</b><br><small>' . htmlspecialchars($suite) . '</small></td>'
        . '<td>' . (int)$c['total'] . '</td><td>' . htmlspecialchars($desc[1]) . '</td></tr>';
}

$resumen = $reporte['resumen'];
$reemplazos = [
    '{{FECHA}}'      => date('d/m/Y', strtotime($reporte['generado'])),
    '{{BASE}}'       => (string)$reporte['base'],
    '{{TOTAL_ASSERTS}}' => (int)$resumen['total'],
    '{{OK}}'         => (int)$resumen['PASS'],
    '{{FALLA}}'      => (int)$resumen['FAIL'],
    '{{SKIP}}'       => (int)$resumen['SKIP'],
    '{{SEGUNDOS}}'   => (float)$reporte['segundos'],
    '{{N_SUITES}}'   => count($porSuite),
    '{{TABLA_SUITES}}' => $filas,
    '{{MUESTRA_SALIDA}}' => htmlspecialchars($muestra),
];

$html = (string)file_get_contents(__DIR__ . '/demo_template.html');
foreach ($reemplazos as $k => $v) {
    $html = str_replace($k, (string)$v, $html);
}
$restantes = preg_match_all('/\{\{[A-Z_]+\}\}/', $html);
if ($restantes) {
    fwrite(STDERR, "Faltan marcadores sin reemplazar en la plantilla." . PHP_EOL);
    exit(1);
}

$destinoDir = __DIR__ . '/../Documentacion/Base_de_Datos_2';
if (!is_dir($destinoDir)) {
    @mkdir($destinoDir, 0755, true);
}
$destino = $destinoDir . '/DEMO_Testing_IA_CCDB.html';
file_put_contents($destino, $html);
echo 'HTML generado: ' . $destino . PHP_EOL;
echo 'Datos del reporte: ' . basename($ruta) . PHP_EOL;
echo 'Resumen: ' . $resumen['total'] . ' asserts, ' . $resumen['PASS'] . ' OK, '
    . $resumen['FAIL'] . ' FALLA, ' . $resumen['SKIP'] . ' SKIP' . PHP_EOL;
