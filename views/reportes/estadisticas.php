<?php
/**
 * Reportes estadísticos para decisiones - staff.
 * Tardanzas, asistencia por día, sanciones por tipo y cumplimiento por modalidad.
 */
require_once __DIR__ . '/../../config/auth.php';
Auth::requireStaff();

$pageTitle = 'Reportes Estadísticos';
$activeMenu = 'estadisticas';
$db = Database::getConnection();

$fecha_desde = trim($_GET['desde'] ?? date('Y-m-d', strtotime('-30 days')));
$fecha_hasta = trim($_GET['hasta'] ?? date('Y-m-d'));
if ($fecha_hasta < $fecha_desde) {
    [$fecha_desde, $fecha_hasta] = [$fecha_hasta, $fecha_desde];
}

// 1) Tardanzas por persona (top 15)
$stmtT = $db->prepare("SELECT p.nombres, p.apellidos, p.ci, s.postulante AS sol_postulante, COUNT(*) AS tardanzas
                       FROM asistencias a
                       INNER JOIN procesos pr ON a.id_proceso = pr.id_proceso
                       LEFT JOIN pasantes p ON pr.id_pasante = p.id_pasante
                       LEFT JOIN solicitudes_modalidad s ON s.id_proceso = pr.id_proceso
                       LEFT JOIN proceso_dias pd ON pd.id_proceso = pr.id_proceso AND pd.dia_semana = WEEKDAY(a.fecha) + 1
                       LEFT JOIN turnos t ON t.id_turno = COALESCE(pd.id_turno, pr.id_turno)
                       WHERE a.fecha BETWEEN :d AND :h AND a.hora_entrada IS NOT NULL
                         AND a.hora_entrada > COALESCE(t.hora_inicio, '09:00:00')
                       GROUP BY pr.id_proceso ORDER BY tardanzas DESC LIMIT 15");
$stmtT->execute([':d' => $fecha_desde, ':h' => $fecha_hasta]);
$tardanzas = $stmtT->fetchAll();
$maxTarde = 0;
foreach ($tardanzas as $t) {
    $maxTarde = max($maxTarde, (int)$t['tardanzas']);
}

// 2) Asistencia por día de semana (jornadas = proceso+fecha distintos)
$stmtD = $db->prepare("SELECT DAYOFWEEK(fecha) AS dow, COUNT(DISTINCT CONCAT(id_proceso, '-', fecha)) AS jornadas
                       FROM asistencias WHERE fecha BETWEEN :d AND :h GROUP BY dow");
$stmtD->execute([':d' => $fecha_desde, ':h' => $fecha_hasta]);
$porDia = [2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0, 1 => 0];
foreach ($stmtD->fetchAll() as $r) {
    $porDia[(int)$r['dow']] = (int)$r['jornadas'];
}
$maxDia = max(1, max($porDia));
$nombresDia = [2 => 'Lunes', 3 => 'Martes', 4 => 'Miércoles', 5 => 'Jueves', 6 => 'Viernes', 7 => 'Sábado', 1 => 'Domingo'];

// 3) Sanciones por tipo
$stmtS = $db->prepare("SELECT ts.nombre, COUNT(*) AS n, COALESCE(SUM(s.horas_descontadas), 0) AS hrs
                       FROM sanciones s INNER JOIN tipos_sancion ts ON s.id_tipo_sancion = ts.id_tipo_sancion
                       WHERE s.fecha BETWEEN :d AND :h GROUP BY ts.nombre ORDER BY n DESC");
$stmtS->execute([':d' => $fecha_desde, ':h' => $fecha_hasta]);
$sanciones = $stmtS->fetchAll();

// 4) Cumplimiento por modalidad
$cumplimiento = $db->query("SELECT modalidad, COUNT(*) AS n, ROUND(AVG(porcentaje_completado), 2) AS prom,
                                   SUM(porcentaje_completado >= 100) AS al100
                            FROM vista_horas_proceso GROUP BY modalidad")->fetchAll();

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/../../includes/navbar.php'; ?>

    <main class="content-body">
        <div class="card no-print" style="margin-bottom: 20px;">
            <div class="card-header-flex">
                <div>
                    <h3 class="card-title">Reportes Estadísticos</h3>
                    <p style="font-size: 0.85rem; color: var(--text-muted); margin-top: 4px;">
                        Rango: <?= htmlspecialchars($fecha_desde) ?> al <?= htmlspecialchars($fecha_hasta) ?>
                    </p>
                </div>
                <button onclick="window.print()" class="btn btn-primary">
                    <i class="fa-solid fa-print"></i> Imprimir
                </button>
            </div>
            <form method="GET" action="estadisticas.php" style="display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-end;">
                <div>
                    <label style="font-size: 0.8rem; font-weight: 700; color: #475569;">Desde:</label>
                    <input type="date" name="desde" class="form-control" value="<?= htmlspecialchars($fecha_desde) ?>">
                </div>
                <div>
                    <label style="font-size: 0.8rem; font-weight: 700; color: #475569;">Hasta:</label>
                    <input type="date" name="hasta" class="form-control" value="<?= htmlspecialchars($fecha_hasta) ?>">
                </div>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter"></i> Filtrar</button>
            </form>
        </div>

        <?php
        $totTarde = 0;
        foreach ($tardanzas as $t) { $totTarde += (int)$t['tardanzas']; }
        $mejorDia = '';
        $mejorDiaN = 0;
        foreach ($nombresDia as $dow => $nomD) {
            if ($porDia[$dow] > $mejorDiaN) { $mejorDiaN = $porDia[$dow]; $mejorDia = $nomD; }
        }
        $totSanc = 0;
        $hrsSanc = 0;
        foreach ($sanciones as $s) { $totSanc += (int)$s['n']; $hrsSanc += (float)$s['hrs']; }
        $mejorMod = '-';
        $mejorProm = 0;
        foreach ($cumplimiento as $c) {
            if ((float)$c['prom'] > $mejorProm) { $mejorProm = (float)$c['prom']; $mejorMod = $c['modalidad']; }
        }
        ?>
        <div class="no-print" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 12px; margin-bottom: 20px;">
            <div class="card" style="padding: 14px 16px; margin: 0;">
                <div style="font-size: 0.72rem; color: #ea580c; font-weight: 700;">TARDANZAS EN RANGO</div>
                <div style="font-size: 1.5rem; font-weight: 800;"><?= $totTarde ?></div>
            </div>
            <div class="card" style="padding: 14px 16px; margin: 0;">
                <div style="font-size: 0.72rem; color: #0284c7; font-weight: 700;">DÍA CON MÁS JORNADAS</div>
                <div style="font-size: 1.5rem; font-weight: 800;"><?= htmlspecialchars($mejorDia ?: '-') ?> <small style="font-size: 0.85rem; color: var(--text-muted);"><?= $mejorDiaN ?></small></div>
            </div>
            <div class="card" style="padding: 14px 16px; margin: 0;">
                <div style="font-size: 0.72rem; color: #dc2626; font-weight: 700;">SANCIONES</div>
                <div style="font-size: 1.5rem; font-weight: 800;"><?= $totSanc ?> <small style="font-size: 0.85rem; color: var(--text-muted);">(-<?= $hrsSanc ?> hrs)</small></div>
            </div>
            <div class="card" style="padding: 14px 16px; margin: 0;">
                <div style="font-size: 0.72rem; color: #15803d; font-weight: 700;">MEJOR MODALIDAD</div>
                <div style="font-size: 1.1rem; font-weight: 800;"><?= htmlspecialchars($mejorMod) ?> <small style="font-size: 0.85rem; color: var(--text-muted);"><?= $mejorProm ?>%</small></div>
            </div>
        </div>

        <div class="print-report">
            <div class="print-watermark" aria-hidden="true">
                <img src="<?= APP_ROOT ?>assets/img/ccdb/marca_agua_suave.png" alt="">
            </div>
            <div class="print-report-head">
                <h2>Reportes Estadísticos</h2>
                <p>Rango: <?= htmlspecialchars($fecha_desde) ?> al <?= htmlspecialchars($fecha_hasta) ?>.</p>
                <p><strong>Fecha del reporte:</strong> <?= date('d/m/Y') ?></p>
            </div>

            <h3>Tardanzas por persona (top 15)</h3>
            <table class="print-table">
                <thead><tr><th>Persona</th><th>Tardanzas</th><th>Nivel</th></tr></thead>
                <tbody>
                    <?php if (empty($tardanzas)): ?>
                        <tr><td colspan="3" style="text-align: center;">Sin tardanzas en el rango.</td></tr>
                    <?php else: ?>
                        <?php foreach ($tardanzas as $t):
                            $nomT = trim(($t['nombres'] ?? '') . ' ' . ($t['apellidos'] ?? ''));
                            if ($nomT === '') { $nomT = $t['sol_postulante'] ?? '-'; }
                            $pct = $maxTarde > 0 ? round((int)$t['tardanzas'] / $maxTarde * 100) : 0;
                        ?>
                        <tr>
                            <td><?= htmlspecialchars($nomT) ?></td>
                            <td><?= (int)$t['tardanzas'] ?></td>
                            <td><div style="background: #e2e8f0; border-radius: 999px; height: 12px;"><div style="background: #ea580c; height: 12px; border-radius: 999px; width: <?= $pct ?>%;"></div></div></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <h3 style="margin-top: 14px;">Asistencia por día de semana (jornadas)</h3>
            <table class="print-table">
                <thead><tr><th>Día</th><th>Jornadas</th><th>Nivel</th></tr></thead>
                <tbody>
                    <?php foreach ($nombresDia as $dow => $nomD):
                        $pct = round($porDia[$dow] / $maxDia * 100);
                    ?>
                    <tr>
                        <td><?= $nomD ?></td>
                        <td><?= $porDia[$dow] ?></td>
                        <td><div style="background: #e2e8f0; border-radius: 999px; height: 12px;"><div style="background: #0284c7; height: 12px; border-radius: 999px; width: <?= $pct ?>%;"></div></div></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <h3 style="margin-top: 14px;">Sanciones por tipo</h3>
            <table class="print-table">
                <thead><tr><th>Tipo</th><th>Cantidad</th><th>Horas descontadas</th></tr></thead>
                <tbody>
                    <?php if (empty($sanciones)): ?>
                        <tr><td colspan="3" style="text-align: center;">Sin sanciones en el rango.</td></tr>
                    <?php else: ?>
                        <?php foreach ($sanciones as $s): ?>
                        <tr>
                            <td><?= htmlspecialchars($s['nombre']) ?></td>
                            <td><?= (int)$s['n'] ?></td>
                            <td><?= htmlspecialchars($s['hrs']) ?> hrs</td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <h3 style="margin-top: 14px;">Cumplimiento por modalidad</h3>
            <table class="print-table">
                <thead><tr><th>Modalidad</th><th>Procesos</th><th>Promedio</th><th>Al 100%</th></tr></thead>
                <tbody>
                    <?php foreach ($cumplimiento as $c): ?>
                    <tr>
                        <td><?= htmlspecialchars($c['modalidad']) ?></td>
                        <td><?= (int)$c['n'] ?></td>
                        <td><?= htmlspecialchars($c['prom']) ?>%</td>
                        <td><?= (int)$c['al100'] ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p class="print-foot">Documento generado por el Sistema de Control y Seguimiento de Pasantes CCDB.</p>
        </div>
    </main>

    <?php require_once __DIR__ . '/../../includes/footer.php'; ?>
</div>

<style>
@media print {
    .sidebar, .top-navbar, .main-footer, .btn, .no-print {
        display: none !important;
    }
    .main-wrapper {
        margin-left: 0 !important;
        width: 100% !important;
    }
}
</style>
