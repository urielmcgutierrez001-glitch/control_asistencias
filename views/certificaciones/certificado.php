<?php
/**
 * Certificado por cumplimiento - visible para staff y para el interesado.
 * Si el proceso completó y aún no hay registro, se genera al abrir.
 */
require_once __DIR__ . '/../../config/auth.php';
Auth::requireLogin();
require_once __DIR__ . '/../../includes/certificados.php';

$pageTitle = 'Certificado';
$activeMenu = 'reportes';
$db = Database::getConnection();

$id_proceso = (int)($_GET['id_proceso'] ?? 0);
$esStaff = Auth::isStaff();

if (!$esStaff) {
    $pp = procesosPropios($db) ?? [];
    if ($id_proceso > 0 && !in_array($id_proceso, $pp, true)) {
        $id_proceso = 0;
    }
    if ($id_proceso <= 0 && !empty($pp)) {
        // Prefiere un proceso con certificado, si no el primero en curso
        $id_proceso = 0;
        foreach ($pp as $cand) {
            if (certificadoDelProceso($db, $cand)) {
                $id_proceso = $cand;
                break;
            }
        }
        if ($id_proceso <= 0 && !empty($pp)) {
            // Procesos propios en curso: el constructor IN es seguro (enteros del helper)
            $in = implode(',', array_map('intval', $pp));
            $rowP = $db->query("SELECT id_proceso FROM procesos WHERE id_proceso IN ($in) AND estado = 'EN_CURSO' ORDER BY id_proceso DESC LIMIT 1")->fetch();
            $id_proceso = $rowP ? (int)$rowP['id_proceso'] : 0;
        }
    }
}

$cert = ($id_proceso > 0) ? (certificadoDelProceso($db, $id_proceso) ?: emitirCertificado($db, $id_proceso)) : null;
$info = ['nombre' => '-', 'ci' => '-', 'modalidad' => '-', 'fecha_inicio' => '', 'fecha_fin' => ''];
if ($id_proceso > 0) {
    $who = nombreProceso($db, $id_proceso);
    $info['nombre'] = $who['nombre'];
    $stmtC = $db->prepare("SELECT p.ci, s.ci AS sol_ci, COALESCE(m.nombre, 'Pasantía') AS modalidad, pr.fecha_inicio, pr.fecha_fin
                           FROM procesos pr
                           LEFT JOIN pasantes p ON pr.id_pasante = p.id_pasante
                           LEFT JOIN solicitudes_modalidad s ON s.id_proceso = pr.id_proceso
                           LEFT JOIN modalidades m ON pr.id_modalidad = m.id_modalidad
                           WHERE pr.id_proceso = :id LIMIT 1");
    $stmtC->execute([':id' => $id_proceso]);
    if ($r = $stmtC->fetch()) {
        $info['ci'] = $r['ci'] ?? $r['sol_ci'] ?? '-';
        $info['modalidad'] = $r['modalidad'];
        $info['fecha_inicio'] = $r['fecha_inicio'];
        $info['fecha_fin'] = $r['fecha_fin'];
    }
}

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="main-wrapper">
    <?php require_once __DIR__ . '/../../includes/navbar.php'; ?>

    <main class="content-body">
        <?php if (!$cert): ?>
            <div class="card" style="max-width: 720px; margin: 0 auto; text-align: center; padding: 30px;">
                <h3 class="card-title">Aún no cumple los requisitos</h3>
                <p style="color: var(--text-muted);">Este proceso todavía no completó el tiempo requerido para certificar.</p>
                <a href="<?= APP_ROOT ?>views/modalidades/reporte_avance.php" class="btn btn-outline">Volver a Reportes</a>
            </div>
        <?php else: ?>
            <div class="card no-print" style="max-width: 720px; margin: 0 auto 20px auto;">
                <div class="card-header-flex">
                    <div>
                        <h3 class="card-title">Certificado <?= htmlspecialchars($cert['numero_certificado']) ?></h3>
                        <p style="font-size: 0.85rem; color: var(--text-muted); margin-top: 4px;">
                            <?= htmlspecialchars($info['nombre']) ?> &bull; <?= htmlspecialchars($cert['tipo_certificado']) ?>
                        </p>
                    </div>
                    <button onclick="window.print()" class="btn btn-primary">
                        <i class="fa-solid fa-print"></i> Imprimir Certificado
                    </button>
                </div>
            </div>

            <div class="print-report" style="display: block;">
                <div class="print-watermark" aria-hidden="true">
                    <img src="<?= APP_ROOT ?>assets/img/ccdb/marca_agua_suave.png" alt="">
                </div>
                <div style="max-width: 680px; margin: 0 auto; border: 3px double #0d3b66; border-radius: 12px; padding: 36px 40px; text-align: center; position: relative; background: #fff;">
                    <img src="<?= APP_ROOT ?>assets/img/ccdb/banner1_ccdb_sin_fondo.png" alt="CCDB" style="height: 64px; margin-bottom: 8px;">
                    <div style="font-size: 0.8rem; letter-spacing: 2px; color: #0d3b66; font-weight: 800;">CENTRO CULTURAL DON BOSCO</div>
                    <h1 style="font-family: Georgia, serif; font-size: 2rem; color: #0d3b66; margin: 12px 0 4px 0;">CERTIFICADO</h1>
                    <div style="font-size: 0.85rem; color: #64748b;">Nº <?= htmlspecialchars($cert['numero_certificado']) ?></div>
                    <p style="margin: 18px 0 6px 0; font-size: 0.95rem;">Otorgado a:</p>
                    <div style="font-size: 1.5rem; font-weight: 800; color: #0f172a;"><?= htmlspecialchars($info['nombre']) ?></div>
                    <div style="font-size: 0.9rem; color: #475569;">CI: <?= htmlspecialchars($info['ci']) ?></div>
                    <p style="margin: 16px 0; font-size: 0.95rem; line-height: 1.6;">
                        Por haber cumplido satisfactoriamente con la modalidad de
                        <strong><?= htmlspecialchars($cert['tipo_certificado']) ?></strong><br>
                        <?= htmlspecialchars($cert['observacion'] ?? '') ?>
                    </p>
                    <p style="font-size: 0.85rem; color: #64748b;">
                        Periodo: <?= htmlspecialchars($info['fecha_inicio'] ?? '') ?> al <?= htmlspecialchars($info['fecha_fin'] ?? '') ?>
                        &bull; Emitido: <?= htmlspecialchars($cert['fecha_emision']) ?>
                    </p>
                    <div style="display: flex; justify-content: space-around; margin-top: 40px; font-size: 0.85rem;">
                        <div style="border-top: 1px solid #0d3b66; padding-top: 6px; min-width: 180px;">Director General CCDB</div>
                        <div style="border-top: 1px solid #0d3b66; padding-top: 6px; min-width: 180px;">Tutor / Supervisor</div>
                    </div>
                </div>
                <p class="print-foot">Documento generado por el Sistema de Control y Seguimiento de Pasantes CCDB.</p>
            </div>
        <?php endif; ?>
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
