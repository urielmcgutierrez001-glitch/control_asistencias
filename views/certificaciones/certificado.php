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
$info = [
    'nombre' => '-', 'ci' => '-', 'modalidad' => '-', 'fecha_inicio' => '', 'fecha_fin' => '',
    'institucion' => 'Centro Cultural Don Bosco', 'tutor' => '', 'cargo_tutor' => '',
    'dias' => 0, 'meta_dias' => 0, 'track' => 'pasantes', 'meta_horas' => 0,
];
if ($id_proceso > 0) {
    $who = nombreProceso($db, $id_proceso);
    $info['nombre'] = $who['nombre'];
    $stmtC = $db->prepare("SELECT p.ci, s.ci AS sol_ci, COALESCE(m.nombre, 'Pasantía') AS modalidad,
                                  pr.fecha_inicio, pr.fecha_fin, i.nombre AS institucion,
                                  tu.nombre AS tutor, tu.cargo AS cargo_tutor
                           FROM procesos pr
                           LEFT JOIN pasantes p ON pr.id_pasante = p.id_pasante
                           LEFT JOIN solicitudes_modalidad s ON s.id_proceso = pr.id_proceso
                           LEFT JOIN modalidades m ON pr.id_modalidad = m.id_modalidad
                           LEFT JOIN instituciones i ON pr.id_institucion = i.id_institucion
                           LEFT JOIN tutores tu ON pr.id_tutor = tu.id_tutor
                           WHERE pr.id_proceso = :id LIMIT 1");
    $stmtC->execute([':id' => $id_proceso]);
    if ($r = $stmtC->fetch()) {
        $info['ci'] = $r['ci'] ?? $r['sol_ci'] ?? '-';
        $info['modalidad'] = $r['modalidad'];
        $info['fecha_inicio'] = $r['fecha_inicio'];
        $info['fecha_fin'] = $r['fecha_fin'];
        $info['institucion'] = $r['institucion'] ?: $info['institucion'];
        $info['tutor'] = $r['tutor'] ?: '';
        $info['cargo_tutor'] = $r['cargo_tutor'] ?: 'Tutor / Supervisor';
    }
    // La metrica que exige el cuerpo del certificado (dias en PG, horas en el resto).
    if ($cert && ($d = datosParaCertificado($db, $id_proceso)) !== null) {
        $info['track'] = $d['track'];
        $info['dias'] = $d['dias'] ?? 0;
        $info['meta_dias'] = $d['meta_dias'] ?? 0;
        $info['meta_horas'] = $d['meta_horas'] ?? 0;
    } elseif ($cert) {
        $info['meta_horas'] = (int)preg_replace('/[^0-9]/', '', (string)($cert['observacion'] ?? ''));
    }
}

/**
 * Fecha en castellano largo: "13 de octubre de 2026".
 */
function fechaLarga(?string $fecha): string
{
    if (!$fecha) {
        return '';
    }
    $meses = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
              'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    $d = new DateTime($fecha);
    return ((int)$d->format('j')) . ' de ' . $meses[(int)$d->format('n')] . ' de ' . $d->format('Y');
}

/**
 * Número con separador de miles: 344 -> 344, 1000 -> 1.000.
 */
function miles($n): string
{
    return number_format((float)$n, 0, ',', '.');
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
                <div class="cert-marco">
                    <div class="cert-encabezado">
                        <img src="<?= APP_ROOT ?>assets/img/ccdb/banner1_ccdb_sin_fondo.png" alt="CCDB" class="cert-logo">
                        <div class="cert-institucion">CENTRO CULTURAL DON BOSCO</div>
                        <div class="cert-subtitulo">Sistema de Control y Seguimiento de Pasantes</div>
                        <div class="cert-titulo">CERTIFICADO DE PRÁCTICA ACADÉMICA</div>
                        <div class="cert-numero">Nº <?= htmlspecialchars($cert['numero_certificado']) ?></div>
                    </div>

                    <div class="cert-cuerpo">
                        <p class="cert-saludo">EL CENTRO CULTURAL DON BOSCO, a través de la Dirección General de
                        Estudios y Prácticas, hace constar que:</p>

                        <p class="cert-texto">
                            En aplicación de las normativas académicas vigentes y en cumplimiento de los requisitos
                            establecidos para la modalidad de <strong><?= htmlspecialchars($info['modalidad']) ?></strong>,
                            el/la Sr(a). <strong><?= htmlspecialchars($info['nombre']) ?></strong>
                            con Cédula de Identidad N° <strong><?= htmlspecialchars($info['ci']) ?></strong>,
                            <?php if ($info['track'] === 'pg'): ?>
                                desarrolló su Proyecto de Grado en la institución
                                <em><?= htmlspecialchars($info['institucion']) ?></em>,
                                desde el <?= fechaLarga($info['fecha_inicio']) ?> hasta el <?= fechaLarga($info['fecha_fin']) ?>,
                                asistiendo un total de <strong><?= miles($info['dias']) ?> de <?= miles($info['meta_dias']) ?> días</strong>
                                requeridos,
                            <?php else: ?>
                                realizó sus prácticas en la institución
                                <em><?= htmlspecialchars($info['institucion']) ?></em>,
                                desde el <?= fechaLarga($info['fecha_inicio']) ?> hasta el <?= fechaLarga($info['fecha_fin']) ?>,
                                devengando un total de <strong><?= miles($cert['horas_cumplidas']) ?> horas</strong>
                                frente a las <?= miles($info['meta_horas']) ?> horas requeridas para la modalidad,
                            <?php endif; ?>
                            cumpliendo con todos los requisitos y obligaciones encomendadas, demostrando capacidad,
                            responsabilidad, puntualidad y alto espíritu de colaboración y superación.
                        </p>

                        <p class="cert-cierre">
                            Es cuanto certifica en honor a la verdad, pudiendo el interesado hacer uso de este
                            documento para trámites administrativos y académicos que considere conveniente.
                        </p>

                        <p class="cert-lugar">
                            LA PAZ, <?= fechaLarga($cert['fecha_emision']) ?>
                        </p>
                    </div>

                    <div class="cert-firmas">
                        <div class="cert-firma">
                            <div class="cert-firma-linea"></div>
                            <div class="cert-firma-nombre"><?= htmlspecialchars($info['tutor'] ?: '___________________') ?></div>
                            <div class="cert-firma-cargo"><?= htmlspecialchars($info['tutor'] ? $info['cargo_tutor'] : 'Tutor / Supervisor') ?></div>
                        </div>
                        <div class="cert-firma">
                            <div class="cert-firma-linea"></div>
                            <div class="cert-firma-nombre">Director General CCDB</div>
                            <div class="cert-firma-cargo">Dirección General de Estudios</div>
                        </div>
                    </div>
                </div>
                <p class="print-foot">Documento generado por el Sistema de Control y Seguimiento de Pasantes CCDB.</p>
            </div>
        <?php endif; ?>
    </main>

    <?php require_once __DIR__ . '/../../includes/footer.php'; ?>
</div>

<style>
/* --- Certificado institucional --- */
.cert-marco {
    max-width: 700px;
    margin: 0 auto;
    border: 2px solid #0d3b66;
    outline: 1px solid #0d3b66;
    outline-offset: 4px;
    border-radius: 6px;
    padding: 34px 44px 30px 44px;
    background: #fff;
    position: relative;
    color: #0f172a;
}
.cert-encabezado { text-align: center; margin-bottom: 6px; }
.cert-logo { height: 58px; margin-bottom: 6px; }
.cert-institucion {
    font-size: 0.95rem; font-weight: 800; letter-spacing: 2.5px;
    color: #0d3b66; text-transform: uppercase;
}
.cert-subtitulo { font-size: 0.72rem; color: #64748b; letter-spacing: 1px; margin-top: 2px; }
.cert-titulo {
    font-family: Georgia, "Times New Roman", serif;
    font-size: 1.5rem; font-weight: 700; color: #0d3b66;
    letter-spacing: 1.5px; margin-top: 14px; text-transform: uppercase;
    border-top: 1px solid #0d3b66; border-bottom: 1px solid #0d3b66;
    padding: 8px 0; display: inline-block;
}
.cert-numero { font-size: 0.85rem; color: #334155; margin-top: 8px; letter-spacing: 1px; }

.cert-cuerpo { text-align: left; margin-top: 18px; }
.cert-saludo {
    font-size: 0.92rem; line-height: 1.7; text-align: center;
    font-weight: 600; color: #1e293b; margin-bottom: 14px;
}
.cert-texto { font-size: 0.95rem; line-height: 2; text-align: justify; }
.cert-texto strong { font-weight: 700; color: #0d3b66; }
.cert-texto em { font-style: italic; }
.cert-cierre {
    font-size: 0.92rem; line-height: 1.9; text-align: justify;
    margin-top: 16px; font-style: italic; color: #334155;
}
.cert-lugar {
    text-align: right; font-size: 0.92rem; font-weight: 600;
    margin-top: 18px; color: #1e293b;
}

.cert-firmas {
    display: flex; justify-content: space-between;
    margin-top: 46px; gap: 40px;
}
.cert-firma { flex: 1; text-align: center; }
.cert-firma-linea { border-top: 1px solid #0d3b66; margin-bottom: 6px; }
.cert-firma-nombre { font-size: 0.88rem; font-weight: 700; color: #0f172a; min-height: 1.2em; }
.cert-firma-cargo { font-size: 0.78rem; color: #475569; margin-top: 2px; }

@media print {
    .sidebar, .top-navbar, .main-footer, .btn, .no-print {
        display: none !important;
    }
    .main-wrapper {
        margin-left: 0 !important;
        width: 100% !important;
    }
    .cert-marco { border-width: 2px; }
}
</style>
