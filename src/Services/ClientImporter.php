<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Security;
use RuntimeException;

/**
 * Importador multi-empresa para hojas de clientes (CONTACTOS / CLIENTES).
 * Estricto aislamiento por company_id.
 */
final class ClientImporter
{
    /** @return array{inserted: int, updated: int, skipped: int, warnings: string[], sheet: string} */
    public static function import(int $companyId, string $filePath, string $ext, ?string $sheetName = null): array
    {
        $sheets = SpreadsheetReader::listSheets($filePath, $ext);
        if ($sheetName === null || $sheetName === '') {
            foreach ($sheets as $sh) {
                if (stripos($sh, 'contacto') !== false || stripos($sh, 'cliente') !== false) {
                    $sheetName = $sh;
                    break;
                }
            }
        }

        $data = SpreadsheetReader::read($filePath, $ext, $sheetName);
        $rows = $data['rows'];
        if (count($rows) < 2) {
            throw new RuntimeException('La hoja seleccionada no tiene filas de datos para importar.');
        }

        $headerIdx = 0;
        $colMap = [];
        for ($r = 0; $r < min(5, count($rows)); $r++) {
            $candidate = self::mapHeaders($rows[$r]);
            if (isset($candidate['cuit'])) {
                $headerIdx = $r;
                $colMap = $candidate;
                break;
            }
        }

        if (!isset($colMap['cuit'])) {
            throw new RuntimeException('No se encontró la columna CUIT en la hoja "' . $data['sheet'] . '". Encabezados esperados: NOMBRE, RAZON SOCIAL, CUIT, NOMBRE DEL CONTACTO, CORREO, TELEFONO.');
        }

        $pdo = Database::pdo();
        $inserted = 0;
        $updated = 0;
        $skipped = 0;
        $warnings = [];

        $findStmt = $pdo->prepare('SELECT id FROM clients WHERE company_id = ? AND cuit = ? LIMIT 1');
        $insertStmt = $pdo->prepare(
            'INSERT INTO clients (company_id, nombre, razon_social, cuit, condicion_iva, condicion_iva_arca_id, domicilio_fiscal, nombre_contacto, emails, telefono)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $updateStmt = $pdo->prepare(
            'UPDATE clients SET nombre = ?, razon_social = ?, condicion_iva = COALESCE(NULLIF(?, ""), condicion_iva),
             condicion_iva_arca_id = IF(? > 0, ?, condicion_iva_arca_id),
             domicilio_fiscal = COALESCE(NULLIF(?, ""), domicilio_fiscal),
             nombre_contacto = COALESCE(NULLIF(?, ""), nombre_contacto),
             emails = COALESCE(NULLIF(?, ""), emails),
             telefono = COALESCE(NULLIF(?, ""), telefono)
             WHERE id = ? AND company_id = ?'
        );
        $aliasStmt = $pdo->prepare(
            'INSERT INTO client_aliases (company_id, alias_normalized, alias_raw, client_id)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE client_id = VALUES(client_id), alias_raw = VALUES(alias_raw)'
        );

        for ($i = $headerIdx + 1; $i < count($rows); $i++) {
            $row = $rows[$i];
            $excelRow = $i + 1;

            $rawCuit = (string)($row[$colMap['cuit']] ?? '');
            $cuit = Security::normalizeCuit($rawCuit);
            if ($cuit === '') {
                $skipped++;
                continue;
            }
            if (!Security::isValidCuit($cuit)) {
                $warnings[] = "Fila {$excelRow}: CUIT inválido ({$rawCuit}) — fila omitida.";
                $skipped++;
                continue;
            }

            $nombre = trim((string)($row[$colMap['nombre'] ?? -1] ?? ''), "\"'“” ");
            $razon = trim((string)($row[$colMap['razon_social'] ?? -1] ?? ''), "\"'“” ");
            $contacto = trim((string)($row[$colMap['contacto'] ?? -1] ?? ''));
            $correoRaw = trim((string)($row[$colMap['correo'] ?? -1] ?? ''));
            $telefono = trim((string)($row[$colMap['telefono'] ?? -1] ?? ''));
            $domicilio = trim((string)($row[$colMap['domicilio'] ?? -1] ?? ''));
            $ivaRaw = trim((string)($row[$colMap['iva'] ?? -1] ?? ''));

            if ($razon === '' && $nombre !== '') {
                $razon = $nombre;
            }
            if ($nombre === '' && $razon !== '') {
                $nombre = $razon;
            }
            if ($razon === '') {
                $warnings[] = "Fila {$excelRow}: sin Nombre ni Razón Social (CUIT {$cuit}) — omitida.";
                $skipped++;
                continue;
            }

            if (!str_contains($correoRaw, '@') && str_contains($contacto, '@')) {
                $tmp = $correoRaw;
                $correoRaw = $contacto;
                $contacto = $tmp;
                $warnings[] = "Fila {$excelRow} ({$nombre}): se detectaron y corrigieron las columnas CONTACTO y CORREO invertidas.";
            }

            $parsedEmails = Security::parseEmails($correoRaw);
            if (!empty($parsedEmails['invalid'])) {
                $warnings[] = "Fila {$excelRow} ({$nombre}): correo(s) con formato inválido descartado(s): " . implode(', ', $parsedEmails['invalid']);
            }
            $emailsClean = implode(', ', $parsedEmails['valid']);
            if ($emailsClean === '') {
                $warnings[] = "Fila {$excelRow} ({$nombre}): sin correo electrónico cargado.";
            }

            [$ivaCode, $ivaArcaId] = self::parseCondicionIva($ivaRaw);

            $findStmt->execute([$companyId, $cuit]);
            $existing = $findStmt->fetch();
            if ($existing) {
                $clientId = (int)$existing['id'];
                $updateStmt->execute([
                    mb_substr($nombre, 0, 200),
                    mb_substr($razon, 0, 255),
                    $ivaRaw !== '' ? $ivaCode : '',
                    $ivaRaw !== '' ? $ivaArcaId : 0,
                    $ivaArcaId,
                    mb_substr($domicilio, 0, 255),
                    mb_substr($contacto, 0, 200),
                    $emailsClean,
                    mb_substr($telefono, 0, 120),
                    $clientId,
                    $companyId,
                ]);
                $updated++;
            } else {
                $insertStmt->execute([
                    $companyId,
                    mb_substr($nombre, 0, 200),
                    mb_substr($razon, 0, 255),
                    $cuit,
                    $ivaCode,
                    $ivaArcaId,
                    $domicilio !== '' ? mb_substr($domicilio, 0, 255) : null,
                    $contacto !== '' ? mb_substr($contacto, 0, 200) : null,
                    $emailsClean !== '' ? $emailsClean : null,
                    $telefono !== '' ? mb_substr($telefono, 0, 120) : null,
                ]);
                $clientId = (int)$pdo->lastInsertId();
                $inserted++;
            }

            foreach (array_unique([$nombre, $razon]) as $al) {
                $norm = Security::normalizeAlias($al);
                if ($norm !== '') {
                    $aliasStmt->execute([$companyId, mb_substr($norm, 0, 200), mb_substr($al, 0, 200), $clientId]);
                }
            }
        }

        return [
            'inserted' => $inserted,
            'updated'  => $updated,
            'skipped'  => $skipped,
            'warnings' => $warnings,
            'sheet'    => $data['sheet'],
        ];
    }

    /** @param string[] $headerRow @return array<string, int> */
    private static function mapHeaders(array $headerRow): array
    {
        $map = [];
        foreach ($headerRow as $idx => $raw) {
            $h = mb_strtoupper(trim($raw), 'UTF-8');
            $h = strtr($h, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N']);
            if ($h === 'CUIT' || str_contains($h, 'CUIT') || str_contains($h, 'CUIL')) {
                $map['cuit'] = $idx;
            } elseif ($h === 'RAZON SOCIAL' || str_contains($h, 'RAZON')) {
                $map['razon_social'] = $idx;
            } elseif (str_contains($h, 'CONTACTO')) {
                $map['contacto'] = $idx;
            } elseif ($h === 'NOMBRE' || $h === 'EMPRESA' || $h === 'CLIENTE' || $h === 'ALIAS') {
                $map['nombre'] = $idx;
            } elseif (str_contains($h, 'CORREO') || str_contains($h, 'MAIL') || str_contains($h, 'EMAIL')) {
                $map['correo'] = $idx;
            } elseif (str_contains($h, 'TELEFONO') || str_contains($h, 'TEL') || str_contains($h, 'CEL')) {
                $map['telefono'] = $idx;
            } elseif (str_contains($h, 'DOMICILIO') || str_contains($h, 'DIRECCION')) {
                $map['domicilio'] = $idx;
            } elseif (str_contains($h, 'IVA') || str_contains($h, 'CONDICION')) {
                $map['iva'] = $idx;
            }
        }
        return $map;
    }

    /** @return array{0: string, 1: int} */
    public static function parseCondicionIva(string $raw): array
    {
        $u = mb_strtoupper(trim($raw), 'UTF-8');
        if (str_contains($u, 'MONO')) {
            return ['MONOTRIBUTO', 6];
        }
        if (str_contains($u, 'EXENT')) {
            return ['EXENTO', 4];
        }
        if (str_contains($u, 'CONS') || str_contains($u, 'FINAL')) {
            return ['CONSUMIDOR_FINAL', 5];
        }
        if (str_contains($u, 'NO CAT')) {
            return ['NO_CATEGORIZADO', 7];
        }
        return ['IVA_RI', 1];
    }
}
