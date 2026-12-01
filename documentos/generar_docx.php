<?php
/**
 * Genera el DEMO en formato Word (.docx) a partir del MISMO HTML que se
 * convierte a PDF, para que ambos entregables no puedan divergir.
 *
 *   php documentos/generar_demo.php      # genera el HTML con los numeros reales
 *   php documentos/generar_docx.php       # genera el .docx desde ese HTML
 *
 * El HTML se parsea con DOMDocument y se traduce a WordprocessingML.
 * El paquete .docx se arma en una carpeta temporal y se comprime con
 * Compress-Archive de PowerShell (esta build de PHP no trae ZipArchive).
 */
require_once __DIR__ . '/../config/database.php';

$htmlPath = __DIR__ . '/../Documentacion/Base_de_Datos_2/DEMO_Testing_IA_CCDB.html';
if (!is_file($htmlPath)) {
    fwrite(STDERR, "No existe el HTML: corré primero 'php documentos/generar_demo.php'." . PHP_EOL);
    exit(1);
}

libxml_use_internal_errors(true);
$dom = new DOMDocument();
$dom->loadHTML('<?xml encoding="UTF-8">' . file_get_contents($htmlPath));
$xpath = new DOMXPath($dom);

$AZUL = '0D3b66';
$GRIS_BORDE = 'cbd5e1';
$GRIS_FILA = 'f8fafc';

function esc(string $s): string
{
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function run(string $texto, array $opts = []): string
{
    $rpr = '';
    if (!empty($opts['b'])) {
        $rpr .= '<w:b/>';
    }
    if (!empty($opts['i'])) {
        $rpr .= '<w:i/>';
    }
    if (!empty($opts['code'])) {
        $rpr .= '<w:rFonts w:ascii="Consolas" w:hAnsi="Consolas"/><w:sz w:val="15"/><w:shd w:val="clear" w:fill="f1f5f9"/>';
    }
    if (!empty($opts['color'])) {
        $rpr .= '<w:color w:val="' . $opts['color'] . '"/>';
    }
    if (!empty($opts['sz'])) {
        $rpr .= '<w:sz w:val="' . $opts['sz'] . '"/>';
    }
    if ($rpr !== '') {
        $rpr = '<w:rPr>' . $rpr . '</w:rPr>';
    }
    return '<w:r>' . $rpr . '<w:t xml:space="preserve">' . esc($texto) . '</w:t></w:r>';
}

/**
 * Convierte los nodos hijos de un elemento en runs de Word.
 */
function runs(DOMNode $nodo, array $opts = []): string
{
    $out = '';
    foreach ($nodo->childNodes as $c) {
        if ($c instanceof DOMText) {
            $out .= run($c->textContent, $opts);
        } elseif ($c instanceof DOMElement) {
            $tag = strtolower($c->tagName);
            if ($tag === 'br') {
                $out .= '<w:r><w:br/></w:r>';
            } elseif ($tag === 'b' || $tag === 'strong') {
                $out .= runs($c, $opts + ['b' => true]);
            } elseif ($tag === 'i' || $tag === 'em') {
                $out .= runs($c, $opts + ['i' => true]);
            } elseif ($tag === 'code') {
                $out .= runs($c, $opts + ['code' => true]);
            } elseif ($tag === 'img') {
                continue; // el watermark y el banner no van al documento de texto
            } else {
                $out .= runs($c, $opts);
            }
        }
    }
    return $out;
}

function parrafo(DOMNode $nodo, string $estilo = 'Normal', array $opts = []): string
{
    $ppr = '<w:pPr><w:pStyle w:val="' . $estilo . '"/></w:pPr>';
    $contenido = runs($nodo, $opts);
    if ($contenido === '') {
        $contenido = '';
    }
    return '<w:p>' . $ppr . $contenido . '</w:p>';
}

/**
 * Tabla de Word a partir de una tabla HTML.
 */
function tabla(DOMNode $tablaHtml, string $borde, string $grisFila): string
{
    global $AZUL, $GRIS_FILA;
    $filas = [];
    foreach ($tablaHtml->childNodes as $tr) {
        if (!($tr instanceof DOMElement) || strtolower($tr->tagName) !== 'tr') {
            continue;
        }
        $esCabecera = false;
        foreach ($tr->childNodes as $th) {
            if ($th instanceof DOMElement && strtolower($th->tagName) === 'th') {
                $esCabecera = true;
            }
        }
        $celdas = '';
        foreach ($tr->childNodes as $td) {
            if (!($td instanceof DOMElement)) {
                continue;
            }
            if (!in_array(strtolower($td->tagName), ['td', 'th'], true)) {
                continue;
            }
            $tcpr = '<w:tcPr><w:tcW w:w="0" w:type="auto"/>';
            if ($esCabecera) {
                $tcpr .= '<w:shd w:val="clear" w:color="auto" w:fill="' . $AZUL . '"/>';
            }
            $tcpr .= '<w:vAlign w:val="center"/></w:tcPr>';
            $opts = $esCabecera ? ['b' => true, 'color' => 'FFFFFF', 'sz' => 17] : ['sz' => 17];
            // El contenido puede venir en <p> o directamente como texto y elementos en linea.
            $tieneParrafos = false;
            foreach ($td->childNodes as $ch) {
                if ($ch instanceof DOMElement && strtolower($ch->tagName) === 'p') {
                    $tieneParrafos = true;
                    break;
                }
            }
            $contenido = '';
            if ($tieneParrafos) {
                foreach ($td->childNodes as $p) {
                    if ($p instanceof DOMElement && strtolower($p->tagName) === 'p') {
                        $contenido .= '<w:p><w:pPr><w:spacing w:before="20" w:after="20"/></w:pPr>' . runs($p, $opts) . '</w:p>';
                    }
                }
            } else {
                $contenido = '<w:p><w:pPr><w:spacing w:before="20" w:after="20"/></w:pPr>' . runs($td, $opts) . '</w:p>';
            }
            if ($contenido === '') {
                $contenido = '<w:p/>';
            }
            $celdas .= '<w:tc>' . $tcpr . $contenido . '</w:tc>';
        }
        $trpr = $esCabecera ? '<w:trPr><w:tblHeader/></w:trPr>' : '';
        $filas[] = '<w:tr>' . $trpr . $celdas . '</w:tr>';
    }
    if (!$filas) {
        return '';
    }
    $bordes = '<w:tblBorders>'
        . '<w:top w:val="single" w:sz="4" w:color="' . $borde . '"/>'
        . '<w:left w:val="single" w:sz="4" w:color="' . $borde . '"/>'
        . '<w:bottom w:val="single" w:sz="4" w:color="' . $borde . '"/>'
        . '<w:right w:val="single" w:sz="4" w:color="' . $borde . '"/>'
        . '<w:insideH w:val="single" w:sz="4" w:color="' . $borde . '"/>'
        . '<w:insideV w:val="single" w:sz="4" w:color="' . $borde . '"/>'
        . '</w:tblBorders>';
    return '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/>' . $bordes
        . '<w:tblCellMar><w:top w:w="40" w:type="dxa"/><w:left w:w="80" w:type="dxa"/>'
        . '<w:bottom w:w="40" w:type="dxa"/><w:right w:w="80" w:type="dxa"/></w:tblCellMar>'
        . '</w:tblPr>' . implode('', $filas) . '</w:tbl><w:p/>';
}

/**
 * Fila de tarjetas (.cards) como tabla de una fila.
 */
function filaTarjetas(DOMNode $cont, string $borde, string $grisFila): string
{
    global $AZUL;
    $celdas = '';
    foreach ($cont->childNodes as $card) {
        if (!($card instanceof DOMElement) || !str_contains($card->getAttribute('class'), 'card')) {
            continue;
        }
        // La tarjeta tiene tres bloques: numero grande, etiqueta y descripcion.
        $contenido = '';
        foreach ($card->childNodes as $bloque) {
            if (!($bloque instanceof DOMElement)) {
                continue;
            }
            $clase = $bloque->getAttribute('class');
            if (str_contains($clase, 'n')) {
                $contenido .= '<w:p><w:pPr><w:spacing w:before="20" w:after="0"/><w:jc w:val="left"/></w:pPr>'
                    . '<w:r><w:rPr><w:b/><w:color w:val="' . $AZUL . '"/><w:sz w:val="28"/></w:rPr>'
                    . '<w:t xml:space="preserve">' . esc(trim($bloque->textContent)) . '</w:t></w:r></w:p>';
            } elseif (str_contains($clase, 'l')) {
                $contenido .= '<w:p><w:pPr><w:spacing w:before="0" w:after="20"/><w:jc w:val="left"/></w:pPr>'
                    . '<w:r><w:rPr><w:color w:val="64748b"/><w:sz w:val="14"/></w:rPr>'
                    . '<w:t xml:space="preserve">' . esc(trim($bloque->textContent)) . '</w:t></w:r></w:p>';
            } else {
                $contenido .= '<w:p><w:pPr><w:spacing w:before="0" w:after="20"/><w:jc w:val="left"/></w:pPr>'
                    . runs($bloque, ['sz' => 15]) . '</w:p>';
            }
        }
        if ($contenido === '') {
            $contenido = '<w:p/>';
        }
        $celdas .= '<w:tc><w:tcPr><w:tcW w:w="1250" w:type="pct"/>'
            . '<w:tcBorders><w:top w:val="single" w:sz="18" w:color="' . $AZUL . '"/>'
            . '<w:left w:val="single" w:sz="4" w:color="' . $borde . '"/>'
            . '<w:bottom w:val="single" w:sz="4" w:color="' . $borde . '"/>'
            . '<w:right w:val="single" w:sz="4" w:color="' . $borde . '"/>'
            . '</w:tcBorders><w:shd w:val="clear" w:color="auto" w:fill="ffffff"/></w:tcPr>'
            . $contenido . '</w:tc>';
    }
    if (!$celdas) {
        return '';
    }
    return '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/></w:tblPr>'
        . '<w:tr>' . $celdas . '</w:tr></w:tbl><w:p/>';
}

/**
 * Diagrama de pasos (.flow) como tabla de una fila.
 */
function filaPasos(DOMNode $cont, string $borde, string $grisFila): string
{
    global $AZUL, $GRIS_FILA;
    $celdas = '';
    foreach ($cont->childNodes as $step) {
        if (!($step instanceof DOMElement) || !str_contains($step->getAttribute('class'), 'step')) {
            continue;
        }
        $celdas .= '<w:tc><w:tcPr><w:tcW w:w="1000" w:type="pct"/>'
            . '<w:tcBorders><w:top w:val="single" w:sz="4" w:color="' . $borde . '"/>'
            . '<w:left w:val="single" w:sz="4" w:color="' . $borde . '"/>'
            . '<w:bottom w:val="single" w:sz="4" w:color="' . $borde . '"/>'
            . '<w:right w:val="single" w:sz="4" w:color="' . $borde . '"/>'
            . '</w:tcBorders><w:shd w:val="clear" w:color="auto" w:fill="' . $grisFila . '"/></w:tcPr>'
            . '<w:p><w:pPr><w:spacing w:before="20" w:after="20"/></w:pPr>' . runs($step, ['sz' => 15]) . '</w:p></w:tc>';
    }
    if (!$celdas) {
        return '';
    }
    return '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/></w:tblPr>'
        . '<w:tr>' . $celdas . '</w:tr></w:tbl><w:p/>';
}

/**
 * Traduce un elemento del cuerpo a WordprocessingML.
 */
function bloque(DOMNode $nodo, string $borde, string $grisFila): string
{
    if ($nodo instanceof DOMText) {
        $t = trim($nodo->textContent);
        if ($t === '') {
            return '';
        }
        return '<w:p><w:pPr><w:pStyle w:val="Normal"/></w:pPr>' . run($t) . '</w:p>';
    }
    if (!($nodo instanceof DOMElement)) {
        return '';
    }
    $tag = strtolower($nodo->tagName);
    $clase = $nodo->getAttribute('class');

    switch ($tag) {
        case 'h1':
            return parrafo($nodo, 'Titulo1');
        case 'h2':
            return parrafo($nodo, 'Titulo2');
        case 'h3':
            return parrafo($nodo, 'Titulo3');
        case 'p':
            if (str_contains($clase, 'kicker')) {
                return parrafo($nodo, 'Kicker');
            }
            if (str_contains($clase, 'sub')) {
                return parrafo($nodo, 'Sub');
            }
            if (str_contains($clase, 'note')) {
                return parrafo($nodo, 'Nota');
            }
            if (str_contains($clase, 'find')) {
                return parrafo($nodo, 'Hallazgo');
            }
            if (str_contains($clase, 'foot')) {
                return parrafo($nodo, 'Pie');
            }
            return parrafo($nodo, 'Normal');
        case 'pre':
            $lineas = preg_split('/\r?\n/', trim($nodo->textContent));
            $out = '';
            foreach ($lineas as $i => $l) {
                $out .= '<w:p><w:pPr><w:pStyle w:val="Codigo"/></w:pPr>'
                    . run($l, ['code' => true])
                    . ($i < count($lineas) - 1 ? '' : '')
                    . '</w:p>';
            }
            return $out;
        case 'table':
            return tabla($nodo, $borde, $grisFila);
        case 'div':
            if (str_contains($clase, 'cards')) {
                return filaTarjetas($nodo, $borde, $grisFila);
            }
            if (str_contains($clase, 'flow')) {
                return filaPasos($nodo, $borde, $grisFila);
            }
            if (str_contains($clase, 'print-watermark')) {
                return '';
            }
            // Bloques con estilo propio (kicker, sub, nota, hallazgo, pie)
            foreach ([
                'kicker' => 'Kicker',
                'sub'    => 'Sub',
                'note'   => 'Nota',
                'find'   => 'Hallazgo',
                'foot'   => 'Pie',
            ] as $marca => $estilo) {
                if (str_contains($clase, $marca)) {
                    return parrafo($nodo, $estilo);
                }
            }
            $out = '';
            foreach ($nodo->childNodes as $c) {
                $out .= bloque($c, $borde, $grisFila);
            }
            return $out;
        case 'section':
            $out = '';
            foreach ($nodo->childNodes as $c) {
                $out .= bloque($c, $borde, $grisFila);
            }
            return $out;
        default:
            $out = '';
            foreach ($nodo->childNodes as $c) {
                $out .= bloque($c, $borde, $grisFila);
            }
            return $out;
    }
}

// --- Armado del documento ---
$cuerpo = '';
$secciones = $xpath->query('//section[@class="page"]');
foreach ($secciones as $i => $seccion) {
    if ($i > 0) {
        $cuerpo .= '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
    }
    foreach ($seccion->childNodes as $c) {
        $cuerpo .= bloque($c, $GRIS_BORDE, $GRIS_FILA);
    }
}

$sectPr = '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>'
    . '<w:pgMar w:top="850" w:right="1000" w:bottom="850" w:left="1000" w:header="708" w:footer="708" w:gutter="0"/>'
    . '</w:sectPr>';

$documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
    . '<w:body>' . $cuerpo . $sectPr . '</w:body></w:document>';

function estilo(string $id, string $nombre, string $basedOn, string $ppr, string $rpr): string
{
    return '<w:style w:type="paragraph" w:styleId="' . $id . '"><w:name w:val="' . $nombre . '"/>'
        . '<w:basedOn w:val="' . $basedOn . '"/><w:qFormat/>'
        . ($ppr !== '' ? '<w:pPr>' . $ppr . '</w:pPr>' : '')
        . ($rpr !== '' ? '<w:rPr>' . $rpr . '</w:rPr>' : '')
        . '</w:style>';
}

$stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
    . '<w:docDefaults><w:rPrDefault><w:rPr>'
    . '<w:rFonts w:ascii="Segoe UI" w:hAnsi="Segoe UI" w:cs="Segoe UI"/>'
    . '<w:sz w:val="16"/><w:szCs w:val="16"/><w:lang w:val="es-ES"/>'
    . '</w:rPr></w:rPrDefault>'
    . '<w:pPrDefault><w:pPr><w:spacing w:after="90" w:line="252" w:lineRule="auto"/>'
    . '<w:jc w:val="both"/></w:pPr></w:pPrDefault></w:docDefaults>'
    . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
    . estilo('Titulo1', 'Titulo 1', 'Normal',
        '<w:spacing w:before="0" w:after="80"/><w:jc w:val="left"/>',
        '<w:b/><w:color w:val="' . $AZUL . '"/><w:sz w:val="30"/>')
    . estilo('Titulo2', 'Titulo 2', 'Normal',
        '<w:spacing w:before="200" w:after="70"/><w:jc w:val="left"/>'
        . '<w:pBdr><w:bottom w:val="single" w:sz="12" w:space="2" w:color="' . $AZUL . '"/></w:pBdr>',
        '<w:b/><w:color w:val="' . $AZUL . '"/><w:sz w:val="22"/>')
    . estilo('Titulo3', 'Titulo 3', 'Normal',
        '<w:spacing w:before="140" w:after="50"/><w:jc w:val="left"/>',
        '<w:b/><w:color w:val="' . $AZUL . '"/><w:sz w:val="18"/>')
    . estilo('Kicker', 'Kicker', 'Normal',
        '<w:spacing w:before="0" w:after="20"/><w:jc w:val="left"/>',
        '<w:b/><w:color w:val="c81d25"/><w:sz w:val="13"/><w:spacing w:val="40"/>')
    . estilo('Sub', 'Subtitulo', 'Normal',
        '<w:spacing w:before="0" w:after="140"/><w:jc w:val="left"/>',
        '<w:color w:val="64748b"/><w:sz w:val="16"/>')
    . estilo('Nota', 'Nota', 'Normal',
        '<w:spacing w:before="90" w:after="90"/><w:ind w:left="170"/>'
        . '<w:pBdr><w:left w:val="single" w:sz="18" w:space="6" w:color="' . $AZUL . '"/></w:pBdr>'
        . '<w:shd w:val="clear" w:color="auto" w:fill="eff6ff"/>',
        '<w:sz w:val="16"/>')
    . estilo('Hallazgo', 'Hallazgo', 'Normal',
        '<w:spacing w:before="90" w:after="90"/><w:ind w:left="170"/>'
        . '<w:pBdr><w:left w:val="single" w:sz="18" w:space="6" w:color="dc2626"/></w:pBdr>'
        . '<w:shd w:val="clear" w:color="auto" w:fill="fef2f2"/>',
        '<w:sz w:val="16"/>')
    . estilo('Codigo', 'Codigo', 'Normal',
        '<w:spacing w:before="20" w:after="20" w:line="216" w:lineRule="auto"/><w:jc w:val="left"/>'
        . '<w:shd w:val="clear" w:color="auto" w:fill="f8fafc"/>'
        . '<w:ind w:left="120" w:right="120"/>',
        '<w:rFonts w:ascii="Consolas" w:hAnsi="Consolas"/><w:sz w:val="14"/>')
    . estilo('Pie', 'Pie', 'Normal',
        '<w:spacing w:before="120" w:after="0"/><w:jc w:val="left"/>'
        . '<w:pBdr><w:top w:val="single" w:sz="4" w:space="4" w:color="cbd5e1"/></w:pBdr>',
        '<w:color w:val="64748b"/><w:sz w:val="14"/>')
    . '</w:styles>';

$contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    . '<Default Extension="xml" ContentType="application/xml"/>'
    . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
    . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
    . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
    . '</Types>';

$rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
    . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
    . '</Relationships>';

$docRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
    . '</Relationships>';

$core = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
    . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
    . ' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/"'
    . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
    . '<dc:title>Testing asistido por IA - DEMO Sistema CCDB</dc:title>'
    . '<dc:creator>Centro Cultural Don Bosco - Base de Datos 2</dc:creator>'
    . '<cp:lastModifiedBy>Generador DEMO</cp:lastModifiedBy>'
    . '<dcterms:created xsi:type="dcterms:W3CDTF">' . date('c') . '</dcterms:created>'
    . '</cp:coreProperties>';

// --- Paquete en disco ---
$tmp = sys_get_temp_dir() . '/docx_build_' . getmypid();
@mkdir($tmp . '/_rels', 0755, true);
@mkdir($tmp . '/word/_rels', 0755, true);
@mkdir($tmp . '/docProps', 0755, true);
file_put_contents($tmp . '/[Content_Types].xml', $contentTypes);
file_put_contents($tmp . '/_rels/.rels', $rels);
file_put_contents($tmp . '/word/document.xml', $documentXml);
file_put_contents($tmp . '/word/styles.xml', $stylesXml);
file_put_contents($tmp . '/word/_rels/document.xml.rels', $docRels);
file_put_contents($tmp . '/docProps/core.xml', $core);

/**
 * Empaqueta un directorio como ZIP sin compresion (entradas "stored").
 * Un .docx es un ZIP: Word y pandoc aceptan entradas sin comprimir, y asi
 * no hace falta ZipArchive ni ejecutar comandos externos.
 */
function empaquetarZip(string $dir): string
{
    $archivos = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        if ($f->isFile()) {
            $ruta = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
            $archivos[$ruta] = file_get_contents($f->getPathname());
        }
    }
    ksort($archivos);

    $zip = '';
    $central = '';
    $offset = 0;
    $fecha = getdate();
    $dosTime = ($fecha['hours'] << 11) | ($fecha['minutes'] << 5) | ($fecha['seconds'] >> 1);
    $dosDate = (($fecha['year'] - 1980) << 9) | ($fecha['mon'] << 5) | $fecha['mday'];

    foreach ($archivos as $nombre => $datos) {
        $crc = crc32($datos);
        $len = strlen($datos);
        $cabecera = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, $dosTime, $dosDate, $crc, $len, $len, strlen($nombre), 0)
            . $nombre;
        $zip .= $cabecera . $datos;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, $dosTime, $dosDate, $crc, $len, $len,
            strlen($nombre), 0, 0, 0, 0, 0, $offset) . $nombre;
        $offset += strlen($cabecera) + $len;
    }

    $fin = pack('VvvvvVVv', 0x06054b50, 0, 0, count($archivos), count($archivos), strlen($central), $offset, 0);
    return $zip . $central . $fin;
}

$zipBin = empaquetarZip($tmp);
$zipTmp = sys_get_temp_dir() . '/demo_docx_' . getmypid() . '.zip';
if (file_put_contents($zipTmp, $zipBin) === false) {
    fwrite(STDERR, "No se pudo escribir el paquete temporal." . PHP_EOL);
    exit(1);
}

$destino = __DIR__ . '/../Documentacion/Base_de_Datos_2/DEMO_Testing_IA_CCDB.docx';
// Si el destino esta abierto (Word, visor de PDF) la escritura falla:
// se avisa y se deja una copia con otro nombre en vez de perder el trabajo.
$guardado = @copy($zipTmp, $destino);
if (!$guardado) {
    @unlink($destino);
    $guardado = @copy($zipTmp, $destino);
}
if (!$guardado) {
    $alterno = dirname($destino) . '/DEMO_Testing_IA_CCDB (nuevo).docx';
    @copy($zipTmp, $alterno);
    fwrite(STDERR, "El documento esta abierto en otro programa y no se pudo reemplazar." . PHP_EOL);
    fwrite(STDERR, "Version nueva en: " . $alterno . PHP_EOL);
    fwrite(STDERR, "Cerralo (Word) y volve a correr este script." . PHP_EOL);
    exit(1);
}
@unlink($zipTmp);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
    $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
}
@rmdir($tmp);

echo 'DOCX generado: ' . $destino . PHP_EOL;
echo 'Tamaño: ' . filesize($destino) . ' bytes' . PHP_EOL;
