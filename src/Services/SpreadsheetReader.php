<?php
declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Lector puro en PHP para archivos .xlsx (multi-hoja) y .csv.
 * Seguro frente a XXE (LIBXML_NONET) y bombas ZIP (límite de tamaño descomprimido).
 */
final class SpreadsheetReader
{
    private const MAX_XML_BYTES = 25 * 1024 * 1024; // 25 MB máx por XML interno
    private const MAX_ROWS = 25000;

    /**
     * Devuelve los nombres de las hojas disponibles en un archivo .xlsx (o ['CSV'] para .csv).
     * @return string[]
     */
    public static function listSheets(string $filePath, string $ext): array
    {
        $ext = strtolower($ext);
        if ($ext === 'csv') {
            return ['CSV'];
        }
        if ($ext !== 'xlsx') {
            throw new RuntimeException('Formato no soportado. Exportá tu planilla como .xlsx o .csv desde Excel o Google Sheets.');
        }
        $zip = self::openZip($filePath);
        try {
            $sheets = self::resolveSheets($zip);
            return array_keys($sheets);
        } finally {
            $zip->close();
        }
    }

    /**
     * Lee filas de una hoja como arreglo indexado [0 => [col0, col1, ...], ...].
     * @return array{sheet: string, sheets: string[], rows: array<int, array<int, string>>}
     */
    public static function read(string $filePath, string $ext, ?string $preferredSheet = null): array
    {
        $ext = strtolower($ext);
        if ($ext === 'csv') {
            return [
                'sheet' => 'CSV',
                'sheets' => ['CSV'],
                'rows' => self::readCsv($filePath),
            ];
        }
        if ($ext !== 'xlsx') {
            throw new RuntimeException('Para leer planillas usá formato .xlsx o .csv (en Google Sheets: Archivo → Descargar → Microsoft Excel .xlsx).');
        }

        $zip = self::openZip($filePath);
        try {
            $sheetsMap = self::resolveSheets($zip);
            if (empty($sheetsMap)) {
                throw new RuntimeException('El archivo Excel no contiene hojas legibles.');
            }
            $sheetNames = array_keys($sheetsMap);
            $targetName = ($preferredSheet !== null && isset($sheetsMap[$preferredSheet]))
                ? $preferredSheet
                : $sheetNames[0];
            $targetPath = $sheetsMap[$targetName];

            $sharedStrings = self::readSharedStrings($zip);
            $dateStyles = self::readDateStyleIndexes($zip);
            $xmlStr = self::readEntrySafe($zip, $targetPath);
            $sheetXml = self::parseXmlSafe($xmlStr);

            $rows = [];
            $sheetData = $sheetXml->sheetData ?? null;
            if ($sheetData !== null) {
                $rowCount = 0;
                foreach ($sheetData->row as $rowEl) {
                    if (++$rowCount > self::MAX_ROWS) {
                        break;
                    }
                    $rowArr = [];
                    $maxCol = -1;
                    foreach ($rowEl->c as $cell) {
                        $ref = (string)($cell['r'] ?? '');
                        $colIdx = $ref !== '' ? self::colRefToIndex($ref) : ($maxCol + 1);
                        if ($colIdx > $maxCol) {
                            $maxCol = $colIdx;
                        }
                        $type = (string)($cell['t'] ?? '');
                        $styleIdx = isset($cell['s']) ? (int)$cell['s'] : -1;
                        $val = '';

                        if ($type === 's') {
                            $idx = (int)($cell->v ?? -1);
                            $val = $sharedStrings[$idx] ?? '';
                        } elseif ($type === 'inlineStr') {
                            if (isset($cell->is->t)) {
                                $val = (string)$cell->is->t;
                            } elseif (isset($cell->is->r)) {
                                foreach ($cell->is->r as $run) {
                                    $val .= (string)($run->t ?? '');
                                }
                            }
                        } elseif ($type === 'b') {
                            $val = ((string)($cell->v ?? '0') === '1') ? 'TRUE' : 'FALSE';
                        } elseif ($type === 'str' || $type === 'e') {
                            $val = (string)($cell->v ?? '');
                        } else {
                            $raw = (string)($cell->v ?? '');
                            if ($raw !== '' && is_numeric($raw) && $styleIdx >= 0 && isset($dateStyles[$styleIdx])) {
                                $val = self::excelSerialToDate((float)$raw);
                            } else {
                                $val = $raw;
                            }
                        }

                        $rowArr[$colIdx] = trim($val);
                    }

                    if ($maxCol >= 0) {
                        $dense = [];
                        $nonEmpty = false;
                        for ($i = 0; $i <= $maxCol; $i++) {
                            $v = $rowArr[$i] ?? '';
                            if ($v !== '') {
                                $nonEmpty = true;
                            }
                            $dense[] = $v;
                        }
                        if ($nonEmpty) {
                            $rows[] = $dense;
                        }
                    }
                }
            }

            return [
                'sheet' => $targetName,
                'sheets' => $sheetNames,
                'rows' => $rows,
            ];
        } finally {
            $zip->close();
        }
    }

    private static function openZip(string $filePath): ZipArchive
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('La extensión PHP zip no está habilitada en el servidor.');
        }
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException('El archivo .xlsx está dañado o no es un archivo Excel válido.');
        }
        return $zip;
    }

    private static function readEntrySafe(ZipArchive $zip, string $entryName): string
    {
        $entryName = ltrim($entryName, '/');
        $stat = $zip->statName($entryName);
        if ($stat === false) {
            throw new RuntimeException('Estructura interna inválida en el archivo .xlsx (' . basename($entryName) . ').');
        }
        if (($stat['size'] ?? 0) > self::MAX_XML_BYTES) {
            throw new RuntimeException('La hoja de Excel excede el límite seguro de tamaño interno.');
        }
        $content = $zip->getFromName($entryName);
        if ($content === false) {
            throw new RuntimeException('No se pudo leer contenido interno del archivo .xlsx.');
        }
        return $content;
    }

    private static function parseXmlSafe(string $xml): SimpleXMLElement
    {
        $prev = libxml_use_internal_errors(true);
        $el = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($el === false) {
            throw new RuntimeException('XML inválido dentro del archivo .xlsx.');
        }
        return $el;
    }

    /** @return array<string, string> sheetName => zipPath */
    private static function resolveSheets(ZipArchive $zip): array
    {
        $wbXml = self::parseXmlSafe(self::readEntrySafe($zip, 'xl/workbook.xml'));
        $relsXml = self::parseXmlSafe(self::readEntrySafe($zip, 'xl/_rels/workbook.xml.rels'));

        $rels = [];
        foreach ($relsXml->Relationship as $rel) {
            $id = (string)($rel['Id'] ?? '');
            $target = (string)($rel['Target'] ?? '');
            if ($id !== '' && $target !== '') {
                $target = ltrim($target, '/');
                if (!str_starts_with($target, 'xl/')) {
                    $target = 'xl/' . $target;
                }
                $rels[$id] = $target;
            }
        }

        $sheets = [];
        $nsR = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        if (isset($wbXml->sheets->sheet)) {
            foreach ($wbXml->sheets->sheet as $sh) {
                $name = (string)($sh['name'] ?? 'Hoja');
                $attrs = $sh->attributes($nsR);
                $rId = (string)($attrs['id'] ?? '');
                if ($rId !== '' && isset($rels[$rId])) {
                    $sheets[$name] = $rels[$rId];
                }
            }
        }
        return $sheets;
    }

    /** @return string[] */
    private static function readSharedStrings(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }
        $xml = self::parseXmlSafe(self::readEntrySafe($zip, 'xl/sharedStrings.xml'));
        $out = [];
        foreach ($xml->si as $si) {
            if (isset($si->t)) {
                $out[] = (string)$si->t;
            } elseif (isset($si->r)) {
                $buf = '';
                foreach ($si->r as $run) {
                    $buf .= (string)($run->t ?? '');
                }
                $out[] = $buf;
            } else {
                $out[] = '';
            }
        }
        return $out;
    }

    /** @return array<int, bool> */
    private static function readDateStyleIndexes(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/styles.xml') === false) {
            return [];
        }
        try {
            $xml = self::parseXmlSafe(self::readEntrySafe($zip, 'xl/styles.xml'));
        } catch (\Throwable) {
            return [];
        }
        $customDateFmts = [];
        if (isset($xml->numFmts->numFmt)) {
            foreach ($xml->numFmts->numFmt as $nf) {
                $id = (int)($nf['numFmtId'] ?? 0);
                $code = strtolower((string)($nf['formatCode'] ?? ''));
                if (preg_match('/[dmy]/', preg_replace('/"[^"]*"/', '', $code) ?? '')) {
                    $customDateFmts[$id] = true;
                }
            }
        }
        $builtinDateIds = [14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47];
        $dateStyles = [];
        $idx = 0;
        if (isset($xml->cellXfs->xf)) {
            foreach ($xml->cellXfs->xf as $xf) {
                $numFmtId = (int)($xf['numFmtId'] ?? 0);
                if (in_array($numFmtId, $builtinDateIds, true) || isset($customDateFmts[$numFmtId])) {
                    $dateStyles[$idx] = true;
                }
                $idx++;
            }
        }
        return $dateStyles;
    }

    private static function excelSerialToDate(float $serial): string
    {
        if ($serial < 1 || $serial > 100000) {
            return (string)$serial;
        }
        $unix = (int)round(($serial - 25569) * 86400);
        return gmdate('d/m/Y', $unix);
    }

    private static function colRefToIndex(string $ref): int
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($ref)) ?? '';
        $idx = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $idx = $idx * 26 + (ord($letters[$i]) - 64);
        }
        return max(0, $idx - 1);
    }

    /** @return array<int, array<int, string>> */
    private static function readCsv(string $filePath): array
    {
        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('No se pudo abrir el archivo CSV.');
        }
        $firstLine = fgets($handle) ?: '';
        rewind($handle);
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $rows = [];
        $count = 0;
        while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
            if (++$count > self::MAX_ROWS) {
                break;
            }
            if ($count === 1 && isset($data[0])) {
                $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', $data[0]) ?? $data[0];
            }
            $clean = array_map(static fn($v): string => trim((string)$v), $data);
            if (implode('', $clean) !== '') {
                $rows[] = $clean;
            }
        }
        fclose($handle);
        return $rows;
    }
}
