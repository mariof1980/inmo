<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Security;
use RuntimeException;

/**
 * Importa planillas de trámites / conceptos a facturar aisladas por empresa (company_id).
 */
final class BillingImporter
{
    public static function createBatch(
        array $company,
        int $userId,
        string $filePath,
        string $originalFilename,
        string $ext,
        ?string $sheetName,
        string $groupingMode,
        string $periodoLabel,
        ?string $servDesde,
        ?string $servHasta,
        ?string $vtoPago
    ): int {
        $companyId = (int)$company['id'];
        $data = SpreadsheetReader::read($filePath, $ext, $sheetName);
        $rows = $data['rows'];
        if (count($rows) < 2) {
            throw new RuntimeException('La hoja "' . $data['sheet'] . '" no contiene filas de datos.');
        }

        $headerIdx = 0;
        $colMap = [];
        for ($r = 0; $r < min(6, count($rows)); $r++) {
            $candidate = self::mapHeaders($rows[$r]);
            if (isset($candidate['empresa']) || isset($candidate['cuit']) || isset($candidate['certificacion']) || isset($candidate['importe'])) {
                $headerIdx = $r;
                $colMap = $candidate;
                break;
            }
        }

        if (!isset($colMap['empresa']) && !isset($colMap['cuit'])) {
            throw new RuntimeException('No se encontró la columna EMPRESA, CLIENTE o CUIT en la hoja "' . $data['sheet'] . '".');
        }

        $pdo = Database::pdo();
        $defaultIva = ($company['emisor_condicion_iva'] ?? 'RI') === 'MONOTRIBUTO'
            ? 0.00
            : (float)($company['arca_alicuota_iva_default'] ?? 21.00);

        $cStmt = $pdo->prepare('SELECT id, nombre, razon_social, cuit, emails FROM clients WHERE company_id = ?');
        $cStmt->execute([$companyId]);
        $clients = $cStmt->fetchAll();

        $byCuit = [];
        $byNorm = [];
        $byId = [];
        foreach ($clients as $c) {
            $byId[(int)$c['id']] = $c;
            $byCuit[$c['cuit']] = $c;
            $n1 = Security::normalizeAlias((string)$c['nombre']);
            $n2 = Security::normalizeAlias((string)$c['razon_social']);
            if ($n1 !== '') {
                $byNorm[$n1] = $c;
            }
            if ($n2 !== '') {
                $byNorm[$n2] = $c;
            }
        }

        $aStmt = $pdo->prepare('SELECT alias_normalized, client_id FROM client_aliases WHERE company_id = ?');
        $aStmt->execute([$companyId]);
        foreach ($aStmt->fetchAll() as $a) {
            if (isset($byId[(int)$a['client_id']])) {
                $byNorm[$a['alias_normalized']] = $byId[(int)$a['client_id']];
            }
        }

        $pdo->beginTransaction();
        try {
            $bStmt = $pdo->prepare(
                'INSERT INTO billing_batches (company_id, user_id, original_filename, sheet_name, grouping_mode, periodo_label, fch_serv_desde, fch_serv_hasta, fch_vto_pago, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "preview")'
            );
            $bStmt->execute([
                $companyId,
                $userId,
                mb_substr($originalFilename, 0, 255),
                mb_substr($data['sheet'], 0, 120),
                in_array($groupingMode, ['grouped', 'individual'], true) ? $groupingMode : 'grouped',
                mb_substr($periodoLabel, 0, 60),
                $servDesde ?: null,
                $servHasta ?: null,
                $vtoPago ?: null,
            ]);
            $batchId = (int)$pdo->lastInsertId();

            $iStmt = $pdo->prepare(
                'INSERT INTO billing_items (company_id, batch_id, row_num, fecha_item, empresa_raw, client_id, firmantes, descripcion, cantidad, importe_unitario, importe_total, alicuota_iva, selected, validation_warning)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );

            $insertedItems = 0;
            for ($r = $headerIdx + 1; $r < count($rows); $r++) {
                $row = $rows[$r];
                $excelRow = $r + 1;

                $empresaRaw = trim((string)($row[$colMap['empresa'] ?? -1] ?? ''));
                $cuitRaw = Security::normalizeCuit((string)($row[$colMap['cuit'] ?? -1] ?? ''));
                $fecha = trim((string)($row[$colMap['fecha'] ?? -1] ?? ''));
                $firmantes = trim((string)($row[$colMap['firmantes'] ?? -1] ?? ''));
                $cert = trim((string)($row[$colMap['certificacion'] ?? -1] ?? ''));
                $descExtra = trim((string)($row[$colMap['descripcion'] ?? -1] ?? ''));
                $lega = trim((string)($row[$colMap['legalizacion'] ?? -1] ?? ''));
                $ctaEs = trim((string)($row[$colMap['cta'] ?? -1] ?? ''));

                if ($empresaRaw === '' && $cuitRaw === '' && $cert === '' && $descExtra === '') {
                    continue;
                }

                $descParts = [];
                if ($fecha !== '') {
                    $descParts[] = $fecha;
                }
                if ($ctaEs !== '') {
                    $descParts[] = 'Ref ' . $ctaEs;
                }
                if ($cert !== '') {
                    $descParts[] = $cert;
                }
                if ($firmantes !== '') {
                    $descParts[] = 'Firmantes: ' . $firmantes;
                }
                if ($lega !== '') {
                    $descParts[] = $lega;
                }
                if ($descExtra !== '' && $descExtra !== $cert) {
                    $descParts[] = $descExtra;
                }
                $descripcion = implode(' | ', $descParts) ?: 'Servicios profesionales / gestiones';

                $cantidad = self::parseDecimal((string)($row[$colMap['cantidad'] ?? -1] ?? '1'));
                if ($cantidad <= 0) {
                    $cantidad = 1.0;
                }

                $importeTotal = self::parseDecimal((string)($row[$colMap['importe'] ?? -1] ?? '0'));
                $importeUnit = $importeTotal > 0 ? round($importeTotal / $cantidad, 2) : 0.00;

                $matched = null;
                if ($cuitRaw !== '' && isset($byCuit[$cuitRaw])) {
                    $matched = $byCuit[$cuitRaw];
                } elseif ($empresaRaw !== '') {
                    $norm = Security::normalizeAlias($empresaRaw);
                    if (isset($byNorm[$norm])) {
                        $matched = $byNorm[$norm];
                    } else {
                        $firstToken = Security::normalizeAlias(explode('/', $empresaRaw)[0]);
                        if ($firstToken !== '' && isset($byNorm[$firstToken])) {
                            $matched = $byNorm[$firstToken];
                        } else {
                            $candidates = [];
                            foreach ($byNorm as $k => $cl) {
                                if (strlen($norm) >= 4 && (str_starts_with($k, $norm) || str_starts_with($norm, $k))) {
                                    $candidates[(int)$cl['id']] = $cl;
                                }
                            }
                            if (count($candidates) === 1) {
                                $matched = reset($candidates);
                            }
                        }
                    }
                }

                $warnings = [];
                if ($matched === null) {
                    $warnings[] = 'Empresa sin cliente asignado';
                } elseif (empty($matched['emails'])) {
                    $warnings[] = 'Cliente sin correo electrónico';
                }
                if ($importeTotal <= 0) {
                    $warnings[] = 'Falta importe';
                }

                $iStmt->execute([
                    $companyId,
                    $batchId,
                    $excelRow,
                    mb_substr($fecha, 0, 30),
                    mb_substr($empresaRaw !== '' ? $empresaRaw : ($cuitRaw !== '' ? $cuitRaw : 'SIN EMPRESA'), 0, 200),
                    $matched ? (int)$matched['id'] : null,
                    $firmantes !== '' ? mb_substr($firmantes, 0, 255) : null,
                    $descripcion,
                    $cantidad,
                    $importeUnit,
                    $importeTotal,
                    $defaultIva,
                    ($matched !== null && $importeTotal > 0) ? 1 : 0,
                    $warnings ? implode(' · ', $warnings) : null,
                ]);
                $insertedItems++;
            }

            if ($insertedItems === 0) {
                throw new RuntimeException('No se detectaron renglones válidos en la hoja "' . $data['sheet'] . '".');
            }

            $pdo->commit();
            return $batchId;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** @param string[] $headerRow @return array<string, int> */
    private static function mapHeaders(array $headerRow): array
    {
        $map = [];
        foreach ($headerRow as $idx => $raw) {
            $h = mb_strtoupper(trim($raw), 'UTF-8');
            $h = strtr($h, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N']);
            if ($h === '') {
                continue;
            }
            if (str_contains($h, 'EMPRESA') || str_contains($h, 'CLIENTE') || str_contains($h, 'RAZON') || str_contains($h, 'INQUILINO')) {
                $map['empresa'] = $idx;
            } elseif (str_contains($h, 'CUIT')) {
                $map['cuit'] = $idx;
            } elseif ($h === 'FECHA' || str_contains($h, 'FECHA')) {
                $map['fecha'] = $idx;
            } elseif (str_contains($h, 'FIRMANT')) {
                $map['firmantes'] = $idx;
            } elseif (str_contains($h, 'CERTIFICAC') || str_contains($h, 'CONCEPTO') || str_contains($h, 'TRAMITE') || str_contains($h, 'SERVICIO')) {
                $map['certificacion'] = $idx;
            } elseif (str_contains($h, 'DESCRIP') || str_contains($h, 'DETALLE')) {
                $map['descripcion'] = $idx;
            } elseif (str_contains($h, 'APOSTIL') || str_contains($h, 'LEGA')) {
                $map['legalizacion'] = $idx;
            } elseif (str_contains($h, 'CTA') || str_contains($h, 'ACTA')) {
                if (!isset($map['cta'])) {
                    $map['cta'] = $idx;
                }
            } elseif (str_contains($h, 'IMPORTE') || str_contains($h, 'TOTAL') || str_contains($h, 'MONTO') || str_contains($h, 'PRECIO') || str_contains($h, 'HONORAR') || str_contains($h, 'VALOR')) {
                $map['importe'] = $idx;
            } elseif ($h === 'CANT' || $h === 'CANTIDAD') {
                $map['cantidad'] = $idx;
            }
        }
        return $map;
    }

    public static function parseDecimal(string $raw): float
    {
        $s = trim(str_replace(['$', 'ARS', 'USD', ' '], '', $raw));
        if ($s === '') {
            return 0.0;
        }
        if (str_contains($s, ',') && str_contains($s, '.')) {
            if (strrpos($s, ',') > strrpos($s, '.')) {
                $s = str_replace('.', '', $s);
                $s = str_replace(',', '.', $s);
            } else {
                $s = str_replace(',', '', $s);
            }
        } elseif (str_contains($s, ',')) {
            $parts = explode(',', $s);
            if (strlen(end($parts)) <= 2) {
                $s = str_replace(',', '.', $s);
            } else {
                $s = str_replace(',', '', $s);
            }
        }
        return is_numeric($s) ? round((float)$s, 2) : 0.0;
    }
}
