<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Generador vectorial PDF 1.4 puro en PHP para Facturas Electrónicas Argentinas (A / B / C)
 * con Código QR reglamentario de ARCA (RG 4892) dibujado vectorialmente.
 * Sin dependencias externas ni binarios; compatible con PHP 8.3 en Hostinger.
 */
final class PdfInvoiceGenerator
{
    private const PAGE_W = 595.28; // A4 width in pt
    private const PAGE_H = 841.89; // A4 height in pt

    /**
     * Genera el PDF de la factura y lo guarda en storage/pdfs/company_{id}/YYYY/MM/<filename>.pdf.
     * Devuelve la ruta relativa dentro de storage/pdfs/.
     */
    public static function generate(array $invoice, array $company): string
    {
        $companyId = (int)($company['id'] ?? 1);
        $year = substr((string)$invoice['fecha_emision'], 0, 4) ?: date('Y');
        $month = substr((string)$invoice['fecha_emision'], 5, 2) ?: date('m');
        $relDir = "company_{$companyId}/{$year}/{$month}";
        $absDir = STORAGE_PATH . '/pdfs/' . $relDir;
        if (!is_dir($absDir) && !@mkdir($absDir, 0750, true)) {
            throw new RuntimeException('No se pudo crear el directorio para almacenar los PDFs.');
        }

        $letter = ArcaClient::cbteLetter((int)$invoice['cbte_tipo']);
        $pto = str_pad((string)$invoice['pto_vta'], 4, '0', STR_PAD_LEFT);
        $nro = str_pad((string)$invoice['cbte_nro'], 8, '0', STR_PAD_LEFT);
        $cuit = preg_replace('/\D+/', '', (string)$invoice['receptor_cuit']) ?: '0';
        $prefix = ($invoice['arca_mode'] ?? 'simulacion') === 'produccion' ? 'FAC' : strtoupper(substr((string)$invoice['arca_mode'], 0, 3));
        $filename = sprintf('%s_%s_%s-%s_%s.pdf', $prefix, $letter, $pto, $nro, $cuit);
        $relPath = $relDir . '/' . $filename;
        $absPath = $absDir . '/' . $filename;

        $items = json_decode((string)($invoice['items_json'] ?? '[]'), true);
        if (!is_array($items)) {
            $items = [];
        }

        // Paginar ítems si exceden 22 renglones
        $chunks = array_chunk($items ?: [['descripcion' => 'Servicios profesionales', 'cantidad' => 1, 'importe_unitario' => $invoice['imp_total'], 'importe_total' => $invoice['imp_total'], 'alicuota_iva' => 0]], 22);
        $totalPages = count($chunks);

        $qrMatrix = QrCodeEncoder::encode((string)$invoice['qr_url']);

        $pageStreams = [];
        foreach ($chunks as $pIdx => $pageItems) {
            $pageStreams[] = self::renderPage($invoice, $company, $pageItems, $qrMatrix, $pIdx + 1, $totalPages);
        }

        $pdfBinary = self::assemblePdf($pageStreams);
        if (file_put_contents($absPath, $pdfBinary, LOCK_EX) === false) {
            throw new RuntimeException('No se pudo escribir el archivo PDF en disco.');
        }

        return $relPath;
    }

    private static function renderPage(
        array $inv,
        array $cfg,
        array $items,
        array $qrMatrix,
        int $pageNum,
        int $totalPages
    ): string {
        $s = '';
        $mode = (string)($inv['arca_mode'] ?? 'simulacion');
        $letter = ArcaClient::cbteLetter((int)$inv['cbte_tipo']);
        $codStr = 'COD. ' . str_pad((string)$inv['cbte_tipo'], 3, '0', STR_PAD_LEFT);
        $ptoStr = str_pad((string)$inv['pto_vta'], 4, '0', STR_PAD_LEFT);
        $nroStr = str_pad((string)$inv['cbte_nro'], 8, '0', STR_PAD_LEFT);
        $isMonotributo = in_array((int)$inv['cbte_tipo'], [11, 13], true);

        // Banner superior de advertencia en Simulación / Homologación
        if ($mode !== 'produccion') {
            $bannerText = $mode === 'simulacion'
                ? 'COMPROBANTE DE SIMULACION - SIN VALIDEZ FISCAL'
                : 'ENTORNO HOMOLOGACION ARCA - COMPROBANTE DE PRUEBA SIN VALIDEZ FISCAL';
            $s .= self::fillRect(36, 804, 523, 20, 0.99, 0.90, 0.54);
            $s .= self::strokeRect(36, 804, 523, 20, 0.85, 0.47, 0.02, 0.8);
            $s .= self::text(54, 811, $bannerText, 'F2', 8.5, 0.57, 0.25, 0.05);
        }

        // Caja encabezado principal (y=675..798)
        $s .= self::strokeRect(36, 675, 523, 123, 0.15, 0.20, 0.28, 1.0);
        // Línea vertical divisoria central
        $s .= self::line(297.6, 675, 297.6, 756, 0.15, 0.20, 0.28, 0.8);

        // Cuadro letra A/B/C centrado arriba
        $s .= self::fillRect(275.6, 756, 44, 42, 0.06, 0.09, 0.16);
        $s .= self::text(290.5, 773, $letter, 'F2', 22, 1, 1, 1);
        $s .= self::text(281.5, 761, $codStr, 'F1', 6.5, 0.9, 0.93, 0.98);

        // Izquierda: Datos del emisor
        $emisorNombre = (string)($cfg['emisor_razon_social'] ?: 'Oteo');
        $emisorCuit = self::fmtCuit((string)($cfg['emisor_cuit'] ?: '20000000001'));
        $emisorIva = ($cfg['emisor_condicion_iva'] ?? 'RI') === 'MONOTRIBUTO'
            ? 'Responsable Monotributo'
            : 'IVA Responsable Inscripto';
        $emisorDom = (string)($cfg['emisor_domicilio'] ?: 'Domicilio comercial a configurar');
        $emisorIibb = (string)($cfg['emisor_ingresos_brutos'] ?: '-');
        $emisorIni = !empty($cfg['emisor_inicio_actividades'])
            ? date('d/m/Y', strtotime((string)$cfg['emisor_inicio_actividades']))
            : '-';

        $s .= self::text(46, 778, self::truncate($emisorNombre, 34), 'F2', 13, 0.06, 0.09, 0.16);
        $s .= self::text(46, 758, 'Razon Social: ' . self::truncate($emisorNombre, 36), 'F1', 8.5);
        $s .= self::text(46, 743, 'Domicilio: ' . self::truncate($emisorDom, 40), 'F1', 8.5);
        $s .= self::text(46, 728, 'Condicion frente al IVA: ' . $emisorIva, 'F2', 8.5);
        $s .= self::text(46, 690, 'ORIGINAL', 'F2', 8, 0.35, 0.40, 0.48);

        // Derecha: Datos del comprobante
        $titulo = strtoupper(ArcaClient::cbteTipoLabel((int)$inv['cbte_tipo']));
        $fechaFmt = date('d/m/Y', strtotime((string)$inv['fecha_emision']));
        $s .= self::text(332, 778, $titulo, 'F2', 13, 0.06, 0.09, 0.16);
        $s .= self::text(332, 758, "Punto de Venta: {$ptoStr}   Comp. Nro: {$nroStr}", 'F2', 9);
        $s .= self::text(332, 743, "Fecha de Emision: {$fechaFmt}", 'F1', 8.5);
        $s .= self::text(332, 728, "CUIT: {$emisorCuit}", 'F1', 8.5);
        $s .= self::text(332, 713, "Ingresos Brutos: {$emisorIibb}", 'F1', 8.5);
        $s .= self::text(332, 698, "Inicio de Actividades: {$emisorIni}", 'F1', 8.5);
        $s .= self::text(510, 684, "Pag. {$pageNum}/{$totalPages}", 'F1', 7.5, 0.4, 0.45, 0.52);

        // Franja de período facturado (Servicios)
        $s .= self::strokeRect(36, 648, 523, 22, 0.15, 0.20, 0.28, 0.8);
        $desde = !empty($inv['fch_serv_desde']) ? date('d/m/Y', strtotime((string)$inv['fch_serv_desde'])) : $fechaFmt;
        $hasta = !empty($inv['fch_serv_hasta']) ? date('d/m/Y', strtotime((string)$inv['fch_serv_hasta'])) : $fechaFmt;
        $vto   = !empty($inv['fch_vto_pago']) ? date('d/m/Y', strtotime((string)$inv['fch_vto_pago'])) : $fechaFmt;
        $s .= self::text(46, 656, "Periodo Facturado Desde: {$desde}     Hasta: {$hasta}     Fecha de Vto. para el pago: {$vto}", 'F1', 8.5);

        // Caja datos del receptor (y=582..643)
        $s .= self::strokeRect(36, 582, 523, 61, 0.15, 0.20, 0.28, 0.8);
        $recCuit = self::fmtCuit((string)$inv['receptor_cuit']);
        $recNombre = (string)$inv['receptor_razon_social'];
        $recIva = self::condicionIvaLabel((string)$inv['receptor_condicion_iva']);
        $recDom = (string)($inv['receptor_domicilio'] ?: '-');

        $s .= self::text(46, 628, 'CUIT Receptor: ' . $recCuit, 'F2', 8.8);
        $s .= self::text(230, 628, 'Razon Social: ' . self::truncate($recNombre, 48), 'F2', 8.8);
        $s .= self::text(46, 611, 'Condicion frente al IVA: ' . $recIva, 'F1', 8.5);
        $s .= self::text(280, 611, 'Condicion de venta: Cuenta Corriente / Contado', 'F1', 8.5);
        $s .= self::text(46, 594, 'Domicilio: ' . self::truncate($recDom, 80), 'F1', 8.5);

        // Encabezado de tabla de ítems (y=554..574)
        $s .= self::fillRect(36, 554, 523, 20, 0.93, 0.95, 0.98);
        $s .= self::strokeRect(36, 554, 523, 20, 0.15, 0.20, 0.28, 0.8);
        $s .= self::text(42, 561, 'Descripcion / Tramite', 'F2', 8.2);
        $s .= self::text(348, 561, 'Cant.', 'F2', 8.2);
        $s .= self::text(392, 561, 'P. Unit.', 'F2', 8.2);
        if (!$isMonotributo) {
            $s .= self::text(456, 561, 'IVA', 'F2', 8.2);
        }
        $s .= self::text(496, 561, 'Subtotal', 'F2', 8.2);

        // Filas de ítems (y desciende desde 538 hasta ~190)
        $y = 538;
        $rowH = 16;
        foreach ($items as $idx => $it) {
            if ($idx % 2 === 1) {
                $s .= self::fillRect(36, $y - 4, 523, $rowH, 0.98, 0.99, 1.0);
            }
            $desc = self::truncate((string)($it['descripcion'] ?? 'Servicio'), 64);
            $cant = number_format((float)($it['cantidad'] ?? 1), 2, ',', '.');
            $pUnit = number_format((float)($it['importe_unitario'] ?? 0), 2, ',', '.');
            $subt = number_format((float)($it['importe_total'] ?? 0), 2, ',', '.');
            $ivaP = number_format((float)($it['alicuota_iva'] ?? 0), 1, ',', '.') . '%';

            $s .= self::text(42, $y, $desc, 'F1', 8.0);
            $s .= self::text(348, $y, $cant, 'F1', 8.0);
            $s .= self::text(388, $y, '$ ' . $pUnit, 'F1', 8.0);
            if (!$isMonotributo) {
                $s .= self::text(454, $y, $ivaP, 'F1', 8.0);
            }
            $s .= self::text(492, $y, '$ ' . $subt, 'F1', 8.0);
            $y -= $rowH;
        }

        // Borde contenedor de tabla
        $s .= self::strokeRect(36, 180, 523, 374, 0.78, 0.82, 0.88, 0.6);

        // Caja de Totales (solo en última página o en todas como referencia)
        $s .= self::strokeRect(345, 114, 214, 60, 0.15, 0.20, 0.28, 0.9);
        if (!$isMonotributo) {
            $s .= self::text(355, 158, 'Importe Neto Gravado:', 'F1', 8.5);
            $s .= self::text(472, 158, '$ ' . number_format((float)$inv['imp_neto'], 2, ',', '.'), 'F1', 8.5);
            $s .= self::text(355, 143, 'IVA:', 'F1', 8.5);
            $s .= self::text(472, 143, '$ ' . number_format((float)$inv['imp_iva'], 2, ',', '.'), 'F1', 8.5);
        } else {
            $s .= self::text(355, 153, 'Subtotal:', 'F1', 8.5);
            $s .= self::text(472, 153, '$ ' . number_format((float)$inv['imp_total'], 2, ',', '.'), 'F1', 8.5);
        }
        $s .= self::line(345, 134, 559, 134, 0.15, 0.20, 0.28, 0.7);
        $s .= self::text(355, 121, 'IMPORTE TOTAL:', 'F2', 10, 0.06, 0.09, 0.16);
        $s .= self::text(464, 121, '$ ' . number_format((float)$inv['imp_total'], 2, ',', '.'), 'F2', 10, 0.06, 0.09, 0.16);

        // Pie fiscal: Código QR vectorial ARCA + CAE y Vencimiento
        $qrSizePt = 84.0;
        $s .= self::drawQrVector($qrMatrix, 40, 32, $qrSizePt);

        $cae = (string)$inv['cae'];
        $caeVto = date('d/m/Y', strtotime((string)$inv['cae_vto']));
        $s .= self::text(136, 94, 'ARCA - Comprobante Autorizado', 'F2', 9.5, 0.06, 0.09, 0.16);
        $s .= self::text(136, 78, 'Esta Administracion Federal no se responsabiliza por los datos ingresados', 'F1', 7.2, 0.35, 0.40, 0.48);
        $s .= self::text(136, 68, 'en el detalle de la operacion.', 'F1', 7.2, 0.35, 0.40, 0.48);

        $s .= self::text(355, 86, 'CAE Nro: ' . $cae, 'F2', 10, 0.06, 0.09, 0.16);
        $s .= self::text(355, 70, 'Fecha de Vto. de CAE: ' . $caeVto, 'F2', 9.2, 0.06, 0.09, 0.16);

        return $s;
    }

    /** Dibuja matriz QR como rectángulos vectoriales puros dentro del stream PDF */
    private static function drawQrVector(array $matrix, float $x0, float $y0, float $totalSize): string
    {
        $n = count($matrix);
        if ($n === 0) {
            return '';
        }
        $quiet = 2;
        $cell = $totalSize / ($n + 2 * $quiet);
        $out = "q 1 1 1 rg " . sprintf('%.2F %.2F %.2F %.2F re f ', $x0, $y0, $totalSize, $totalSize);
        $out .= "0 0 0 rg\n";
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                if ($matrix[$r][$c]) {
                    $x = $x0 + ($c + $quiet) * $cell;
                    // En PDF el eje Y crece hacia arriba; fila 0 va arriba
                    $y = $y0 + ($n + $quiet - 1 - $r) * $cell;
                    $out .= sprintf("%.2F %.2F %.2F %.2F re f\n", $x, $y, $cell + 0.08, $cell + 0.08);
                }
            }
        }
        $out .= "Q\n";
        return $out;
    }

    private static function fillRect(float $x, float $y, float $w, float $h, float $r, float $g, float $b): string
    {
        return sprintf("q %.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f Q\n", $r, $g, $b, $x, $y, $w, $h);
    }

    private static function strokeRect(float $x, float $y, float $w, float $h, float $r, float $g, float $b, float $lw): string
    {
        return sprintf("q %.2F w %.3F %.3F %.3F RG %.2F %.2F %.2F %.2F re S Q\n", $lw, $r, $g, $b, $x, $y, $w, $h);
    }

    private static function line(float $x1, float $y1, float $x2, float $y2, float $r, float $g, float $b, float $lw): string
    {
        return sprintf("q %.2F w %.3F %.3F %.3F RG %.2F %.2F m %.2F %.2F l S Q\n", $lw, $r, $g, $b, $x1, $y1, $x2, $y2);
    }

    private static function text(float $x, float $y, string $txt, string $font, float $size, float $r = 0.08, float $g = 0.11, float $b = 0.16): string
    {
        $encoded = self::pdfEscape(self::toWinAnsi($txt));
        return sprintf("q %.3F %.3F %.3F rg BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET Q\n", $r, $g, $b, $font, $size, $x, $y, $encoded);
    }

    private static function toWinAnsi(string $utf8): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $utf8);
        return $converted === false ? $utf8 : $converted;
    }

    private static function pdfEscape(string $bytes): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $bytes);
    }

    private static function truncate(string $text, int $max): string
    {
        $text = preg_replace('/\s+/', ' ', trim($text)) ?? trim($text);
        if (mb_strlen($text, 'UTF-8') <= $max) {
            return $text;
        }
        return mb_substr($text, 0, $max - 3, 'UTF-8') . '...';
    }

    private static function fmtCuit(string $cuit): string
    {
        $d = preg_replace('/\D+/', '', $cuit) ?? '';
        if (strlen($d) !== 11) {
            return $cuit;
        }
        return substr($d, 0, 2) . '-' . substr($d, 2, 8) . '-' . substr($d, 10, 1);
    }

    private static function condicionIvaLabel(string $code): string
    {
        return match ($code) {
            'IVA_RI' => 'IVA Responsable Inscripto',
            'MONOTRIBUTO' => 'Responsable Monotributo',
            'EXENTO' => 'IVA Sujeto Exento',
            'CONSUMIDOR_FINAL' => 'Consumidor Final',
            default => $code,
        };
    }

    /** Ensambla el binario PDF 1.4 completo con fuentes Helvetica + Helvetica-Bold (WinAnsiEncoding) */
    private static function assemblePdf(array $pageStreams): string
    {
        $objects = [];
        // 1: Catalog, 2: Pages, 3: Font F1, 4: Font F2
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        $pageIds = [];
        $nextId = 5;
        foreach ($pageStreams as $stream) {
            $compressed = function_exists('gzcompress') ? gzcompress($stream) : false;
            $contentId = $nextId++;
            $pageId = $nextId++;
            $pageIds[] = "{$pageId} 0 R";

            if ($compressed !== false) {
                $objects[$contentId] = '<< /Filter /FlateDecode /Length ' . strlen($compressed) . " >>\nstream\n" . $compressed . "\nendstream";
            } else {
                $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
            }

            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::PAGE_W,
                self::PAGE_H,
                $contentId
            );
        }

        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $pageIds) . '] /Count ' . count($pageIds) . ' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefPos = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";

        return $pdf;
    }
}
