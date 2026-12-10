<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Security;
use App\Services\ArcaClient;
use App\Services\BillingImporter;
use App\Services\PdfInvoiceGenerator;
use App\Services\TemplateGenerator;

final class BillingController extends BaseController
{
    public function showUpload(): void
    {
        $ctx = Auth::requireContext();
        $cid = (int)$ctx['company']['id'];
        $pdo = Database::pdo();

        $stmt = $pdo->prepare(
            'SELECT b.*,
                    (SELECT COUNT(*) FROM billing_items bi WHERE bi.batch_id = b.id AND bi.company_id = b.company_id) AS total_items,
                    (SELECT COUNT(*) FROM billing_items bi WHERE bi.batch_id = b.id AND bi.company_id = b.company_id AND bi.invoice_id IS NOT NULL) AS billed_items
             FROM billing_batches b WHERE b.company_id = ? ORDER BY b.id DESC LIMIT 20'
        );
        $stmt->execute([$cid]);
        $batches = $stmt->fetchAll();

        $this->render('billing/upload', [
            'pageTitle' => 'Cargar Planilla a Facturar',
            'activeNav' => 'billing',
            'batches'   => $batches,
        ]);
    }

    public function downloadTemplate(): void
    {
        Auth::requireContext();
        TemplateGenerator::outputXlsx('plantilla-facturacion.xlsx', 'FACTURACION', [
            ['FECHA', 'EMPRESA', 'CUIT', 'CONCEPTO', 'DESCRIPCION', 'CANTIDAD', 'IMPORTE'],
            [date('d/m/Y'), 'EMPRESA EJEMPLO', '30707629165', 'Servicios mensuales', 'Honorarios profesionales mes actual', 1, 121000],
            [date('d/m/Y'), 'CLIENTE MONO', '20201798842', 'Gestión / Certificación', 'Trámite administrativo', 2, 45000],
        ]);
    }

    public function upload(): void
    {
        $ctx = Auth::requireContext();
        $user = $ctx['user'];
        $company = $ctx['company'];
        $cid = (int)$company['id'];
        Security::verifyCsrf();

        try {
            $ext = Security::validateUpload(
                $_FILES['excel'] ?? [],
                ['xlsx', 'csv'],
                [
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/zip',
                    'application/octet-stream',
                    'text/csv',
                    'text/plain',
                    'application/csv',
                ],
                15 * 1024 * 1024
            );

            $tmpSaved = STORAGE_PATH . '/uploads/bill_' . bin2hex(random_bytes(8)) . '.' . $ext;
            if (!move_uploaded_file((string)$_FILES['excel']['tmp_name'], $tmpSaved)) {
                throw new \RuntimeException('No se pudo almacenar temporalmente la planilla.');
            }

            try {
                $sheetName = trim((string)($_POST['sheet_name'] ?? ''));
                $grouping = (string)($_POST['grouping_mode'] ?? 'grouped');
                $periodo  = trim((string)($_POST['periodo_label'] ?? date('Y-m')));
                $servDesde = trim((string)($_POST['fch_serv_desde'] ?? date('Y-m-01')));
                $servHasta = trim((string)($_POST['fch_serv_hasta'] ?? date('Y-m-t')));
                $vtoPago   = trim((string)($_POST['fch_vto_pago'] ?? date('Y-m-d', strtotime('+10 days'))));

                $batchId = BillingImporter::createBatch(
                    $company,
                    (int)$user['id'],
                    $tmpSaved,
                    (string)($_FILES['excel']['name'] ?? 'planilla.' . $ext),
                    $ext,
                    $sheetName !== '' ? $sheetName : null,
                    $grouping,
                    $periodo,
                    $servDesde,
                    $servHasta,
                    $vtoPago
                );

                Logger::audit((int)$user['id'], 'batch_created', "batch_id={$batchId}", $cid);
                Security::flash('success', 'Planilla cargada. Revisá los clientes e importes antes de emitir.');
                Security::redirect('/facturar/lote?id=' . $batchId);
            } finally {
                @unlink($tmpSaved);
            }
        } catch (\Throwable $e) {
            Security::flash('danger', $e->getMessage());
            Security::redirect('/facturar');
        }
    }

    public function preview(): void
    {
        $ctx = Auth::requireContext();
        $company = $ctx['company'];
        $cid = (int)$company['id'];
        $batchId = (int)($_GET['id'] ?? 0);
        $pdo = Database::pdo();

        $bStmt = $pdo->prepare('SELECT * FROM billing_batches WHERE id = ? AND company_id = ? LIMIT 1');
        $bStmt->execute([$batchId, $cid]);
        $batch = $bStmt->fetch();
        if (!$batch) {
            Security::flash('danger', 'Lote de facturación no encontrado.');
            Security::redirect('/facturar');
        }

        $iStmt = $pdo->prepare(
            'SELECT bi.*, c.nombre AS client_nombre, c.razon_social AS client_razon, c.cuit AS client_cuit,
                    c.emails AS client_emails, c.condicion_iva_arca_id AS client_iva_id
             FROM billing_items bi
             LEFT JOIN clients c ON c.id = bi.client_id AND c.company_id = bi.company_id
             WHERE bi.batch_id = ? AND bi.company_id = ?
             ORDER BY bi.id ASC'
        );
        $iStmt->execute([$batchId, $cid]);
        $items = $iStmt->fetchAll();

        $cStmt = $pdo->prepare('SELECT id, nombre, razon_social, cuit, emails FROM clients WHERE company_id = ? ORDER BY nombre ASC');
        $cStmt->execute([$cid]);
        $clients = $cStmt->fetchAll();

        $this->render('billing/preview', [
            'pageTitle' => 'Vista Previa Lote #' . $batchId,
            'activeNav' => 'billing',
            'batch'     => $batch,
            'items'     => $items,
            'clients'   => $clients,
        ]);
    }

    public function savePreview(): void
    {
        $ctx = Auth::requireContext();
        $user = $ctx['user'];
        $cid = (int)$ctx['company']['id'];
        Security::verifyCsrf();

        $batchId = (int)($_POST['batch_id'] ?? 0);
        $grouping = in_array($_POST['grouping_mode'] ?? '', ['grouped', 'individual'], true)
            ? (string)$_POST['grouping_mode']
            : 'grouped';
        $saveAliases = !empty($_POST['save_aliases']);

        $pdo = Database::pdo();
        $chkBatch = $pdo->prepare('SELECT id FROM billing_batches WHERE id = ? AND company_id = ? LIMIT 1');
        $chkBatch->execute([$batchId, $cid]);
        if (!$chkBatch->fetch()) {
            http_response_code(403);
            Security::flash('danger', 'Lote inválido o sin permisos.');
            Security::redirect('/facturar');
        }

        $pdo->prepare('UPDATE billing_batches SET grouping_mode = ? WHERE id = ? AND company_id = ?')->execute([$grouping, $batchId, $cid]);

        $itemIds = $_POST['item_id'] ?? [];
        if (is_array($itemIds)) {
            $upd = $pdo->prepare(
                'UPDATE billing_items SET client_id = ?, descripcion = ?, cantidad = ?, importe_unitario = ?, importe_total = ?, alicuota_iva = ?, selected = ?, validation_warning = ?
                 WHERE id = ? AND batch_id = ? AND company_id = ? AND invoice_id IS NULL'
            );
            $aliasUpd = $pdo->prepare(
                'INSERT INTO client_aliases (company_id, alias_normalized, alias_raw, client_id) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE client_id = VALUES(client_id), alias_raw = VALUES(alias_raw)'
            );
            $getRaw = $pdo->prepare('SELECT empresa_raw FROM billing_items WHERE id = ? AND batch_id = ? AND company_id = ? LIMIT 1');
            $getClient = $pdo->prepare('SELECT id, emails FROM clients WHERE id = ? AND company_id = ? LIMIT 1');

            foreach ($itemIds as $rawId) {
                $iid = (int)$rawId;
                $reqClientId = (int)($_POST['client_id'][$iid] ?? 0);
                $clientId = 0;
                $clientEmails = '';
                if ($reqClientId > 0) {
                    // Anti-IDOR: verificar que el cliente pertenece a esta empresa
                    $getClient->execute([$reqClientId, $cid]);
                    $cRow = $getClient->fetch();
                    if ($cRow) {
                        $clientId = (int)$cRow['id'];
                        $clientEmails = (string)($cRow['emails'] ?? '');
                    }
                }

                $desc = trim((string)($_POST['descripcion'][$iid] ?? 'Servicios'));
                $cant = max(0.01, (float)($_POST['cantidad'][$iid] ?? 1));
                $total = max(0.0, round((float)($_POST['importe_total'][$iid] ?? 0), 2));
                $unit = round($total / $cant, 2);
                $iva = max(0.0, min(27.0, (float)($_POST['alicuota_iva'][$iid] ?? 21)));
                $selected = isset($_POST['selected'][$iid]) ? 1 : 0;

                $warns = [];
                if ($clientId <= 0) {
                    $warns[] = 'Empresa sin cliente asignado';
                } else {
                    if ($clientEmails === '') {
                        $warns[] = 'Cliente sin correo electrónico';
                    }
                    if ($saveAliases) {
                        $getRaw->execute([$iid, $batchId, $cid]);
                        $empRaw = (string)$getRaw->fetchColumn();
                        $norm = Security::normalizeAlias($empRaw);
                        if ($norm !== '' && $norm !== 'SIN EMPRESA') {
                            $aliasUpd->execute([$cid, mb_substr($norm, 0, 200), mb_substr($empRaw, 0, 200), $clientId]);
                        }
                    }
                }
                if ($total <= 0) {
                    $warns[] = 'Falta importe';
                }

                $upd->execute([
                    $clientId > 0 ? $clientId : null,
                    $desc,
                    $cant,
                    $unit,
                    $total,
                    $iva,
                    $selected,
                    $warns ? implode(' · ', $warns) : null,
                    $iid,
                    $batchId,
                    $cid,
                ]);
            }
        }

        Logger::audit((int)$user['id'], 'batch_preview_saved', "batch_id={$batchId}", $cid);
        Security::flash('success', 'Cambios guardados en la vista previa.');
        Security::redirect('/facturar/lote?id=' . $batchId);
    }

    public function emit(): void
    {
        $ctx = Auth::requireContext();
        $user = $ctx['user'];
        $company = $ctx['company'];
        $cid = (int)$company['id'];
        Security::verifyCsrf();

        $batchId = (int)($_POST['batch_id'] ?? 0);
        $priceMode = ($_POST['price_mode'] ?? 'final') === 'neto' ? 'neto' : 'final';
        $fechaEmision = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['fecha_emision'] ?? ''))
            ? (string)$_POST['fecha_emision']
            : date('Y-m-d');

        $pdo = Database::pdo();
        $bStmt = $pdo->prepare('SELECT * FROM billing_batches WHERE id = ? AND company_id = ? LIMIT 1');
        $bStmt->execute([$batchId, $cid]);
        $batch = $bStmt->fetch();
        if (!$batch) {
            Security::flash('danger', 'Lote no encontrado.');
            Security::redirect('/facturar');
        }

        $arca = new ArcaClient($company);

        $iStmt = $pdo->prepare(
            'SELECT bi.*, c.id AS c_id, c.razon_social, c.cuit, c.condicion_iva, c.condicion_iva_arca_id, c.domicilio_fiscal, c.emails
             FROM billing_items bi
             INNER JOIN clients c ON c.id = bi.client_id AND c.company_id = bi.company_id
             WHERE bi.batch_id = ? AND bi.company_id = ? AND bi.selected = 1 AND bi.invoice_id IS NULL AND bi.importe_total > 0
             ORDER BY bi.client_id ASC, bi.id ASC'
        );
        $iStmt->execute([$batchId, $cid]);
        $items = $iStmt->fetchAll();

        if (empty($items)) {
            Security::flash('warning', 'No hay ítems seleccionados con cliente válido e importe mayor a 0 pendientes de facturar.');
            Security::redirect('/facturar/lote?id=' . $batchId);
        }

        $groups = [];
        foreach ($items as $it) {
            $key = $batch['grouping_mode'] === 'grouped'
                ? 'C_' . $it['c_id']
                : 'I_' . $it['id'];
            $groups[$key][] = $it;
        }

        $emittedCount = 0;
        $errors = [];

        $checkIdemp = $pdo->prepare('SELECT id FROM invoices WHERE company_id = ? AND idempotency_key = ? LIMIT 1');
        $insInv = $pdo->prepare(
            'INSERT INTO invoices (company_id, batch_id, client_id, user_id, idempotency_key, arca_mode, cbte_tipo, pto_vta, cbte_nro, fecha_emision, concepto, fch_serv_desde, fch_serv_hasta, fch_vto_pago, receptor_razon_social, receptor_cuit, receptor_condicion_iva, receptor_condicion_iva_id, receptor_domicilio, imp_neto, imp_iva, imp_total, items_json, cae, cae_vto, qr_url, arca_response_json, pdf_path, email_status, email_recipients)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $linkItem = $pdo->prepare('UPDATE billing_items SET invoice_id = ? WHERE id = ? AND company_id = ?');

        $ptoVta = (int)($company['arca_pto_vta'] ?? 2);
        $concepto = (int)($company['arca_concepto_default'] ?? 2);
        $isMono = ($company['emisor_condicion_iva'] ?? 'RI') === 'MONOTRIBUTO';

        foreach ($groups as $gItems) {
            $first = $gItems[0];
            $clientId = (int)$first['c_id'];
            $ids = array_map(static fn($r): int => (int)$r['id'], $gItems);
            sort($ids);
            $idempKey = hash('sha256', $cid . '|' . $batchId . '|' . $clientId . '|' . implode(',', $ids));

            $checkIdemp->execute([$cid, $idempKey]);
            if ($checkIdemp->fetch()) {
                continue;
            }

            $cbteTipo = $arca->resolveCbteTipo((int)$first['condicion_iva_arca_id']);

            $impNeto = 0.0;
            $impIva = 0.0;
            $impTotal = 0.0;
            $ivaBuckets = [];
            $snapshotItems = [];

            foreach ($gItems as $it) {
                $alicuota = $isMono ? 0.0 : (float)$it['alicuota_iva'];
                $rawAmount = round((float)$it['importe_total'], 2);

                if ($isMono || $alicuota <= 0) {
                    $neto = $rawAmount;
                    $ivaAmt = 0.0;
                    $tot = $rawAmount;
                } elseif ($priceMode === 'neto') {
                    $neto = $rawAmount;
                    $ivaAmt = round($neto * ($alicuota / 100), 2);
                    $tot = round($neto + $ivaAmt, 2);
                } else {
                    $tot = $rawAmount;
                    $neto = round($tot / (1 + $alicuota / 100), 2);
                    $ivaAmt = round($tot - $neto, 2);
                }

                $impNeto = round($impNeto + $neto, 2);
                $impIva = round($impIva + $ivaAmt, 2);
                $impTotal = round($impTotal + $tot, 2);

                if (!$isMono) {
                    $ivaCode = match (true) {
                        abs($alicuota - 21.0) < 0.01 => 5,
                        abs($alicuota - 10.5) < 0.01 => 4,
                        abs($alicuota - 27.0) < 0.01 => 6,
                        default => 3,
                    };
                    if (!isset($ivaBuckets[$ivaCode])) {
                        $ivaBuckets[$ivaCode] = ['id' => $ivaCode, 'base' => 0.0, 'importe' => 0.0];
                    }
                    $ivaBuckets[$ivaCode]['base'] = round($ivaBuckets[$ivaCode]['base'] + $neto, 2);
                    $ivaBuckets[$ivaCode]['importe'] = round($ivaBuckets[$ivaCode]['importe'] + $ivaAmt, 2);
                }

                $snapshotItems[] = [
                    'descripcion'      => (string)$it['descripcion'],
                    'cantidad'         => (float)$it['cantidad'],
                    'importe_unitario' => round($tot / max(0.01, (float)$it['cantidad']), 2),
                    'importe_total'    => $tot,
                    'alicuota_iva'     => $alicuota,
                ];
            }

            try {
                $arcaRes = $arca->emitInvoice([
                    'pto_vta'                   => $ptoVta,
                    'cbte_tipo'                 => $cbteTipo,
                    'fecha_emision'             => $fechaEmision,
                    'concepto'                  => $concepto,
                    'fch_serv_desde'            => $batch['fch_serv_desde'] ?: $fechaEmision,
                    'fch_serv_hasta'            => $batch['fch_serv_hasta'] ?: $fechaEmision,
                    'fch_vto_pago'              => $batch['fch_vto_pago'] ?: $fechaEmision,
                    'receptor_cuit'             => (string)$first['cuit'],
                    'receptor_condicion_iva_id' => (int)$first['condicion_iva_arca_id'],
                    'imp_neto'                  => $impNeto,
                    'imp_iva'                   => $impIva,
                    'imp_total'                 => $impTotal,
                    'iva_breakdown'             => array_values($ivaBuckets),
                ]);

                $invPayload = [
                    'arca_mode'              => $arca->mode(),
                    'cbte_tipo'              => $cbteTipo,
                    'pto_vta'                => $ptoVta,
                    'cbte_nro'               => $arcaRes['cbte_nro'],
                    'fecha_emision'          => $fechaEmision,
                    'fch_serv_desde'         => $batch['fch_serv_desde'] ?: $fechaEmision,
                    'fch_serv_hasta'         => $batch['fch_serv_hasta'] ?: $fechaEmision,
                    'fch_vto_pago'           => $batch['fch_vto_pago'] ?: $fechaEmision,
                    'receptor_razon_social'  => (string)$first['razon_social'],
                    'receptor_cuit'          => (string)$first['cuit'],
                    'receptor_condicion_iva' => (string)$first['condicion_iva'],
                    'receptor_domicilio'     => (string)($first['domicilio_fiscal'] ?? ''),
                    'imp_neto'               => $impNeto,
                    'imp_iva'                => $impIva,
                    'imp_total'              => $impTotal,
                    'items_json'             => json_encode($snapshotItems, JSON_UNESCAPED_UNICODE),
                    'cae'                    => $arcaRes['cae'],
                    'cae_vto'                => $arcaRes['cae_vto'],
                    'qr_url'                 => $arcaRes['qr_url'],
                ];

                $pdfRelPath = PdfInvoiceGenerator::generate($invPayload, $company);
                $emails = trim((string)($first['emails'] ?? ''));
                $emailStatus = $emails !== '' ? 'pending' : 'no_email';

                $pdo->beginTransaction();
                $insInv->execute([
                    $cid,
                    $batchId,
                    $clientId,
                    (int)$user['id'],
                    $idempKey,
                    $arca->mode(),
                    $cbteTipo,
                    $ptoVta,
                    $arcaRes['cbte_nro'],
                    $fechaEmision,
                    $concepto,
                    $batch['fch_serv_desde'] ?: $fechaEmision,
                    $batch['fch_serv_hasta'] ?: $fechaEmision,
                    $batch['fch_vto_pago'] ?: $fechaEmision,
                    (string)$first['razon_social'],
                    (string)$first['cuit'],
                    (string)$first['condicion_iva'],
                    (int)$first['condicion_iva_arca_id'],
                    $first['domicilio_fiscal'] ?: null,
                    $impNeto,
                    $impIva,
                    $impTotal,
                    $invPayload['items_json'],
                    $arcaRes['cae'],
                    $arcaRes['cae_vto'],
                    $arcaRes['qr_url'],
                    json_encode($arcaRes['raw'], JSON_UNESCAPED_UNICODE),
                    $pdfRelPath,
                    $emailStatus,
                    $emails !== '' ? $emails : null,
                ]);
                $invoiceId = (int)$pdo->lastInsertId();
                foreach ($ids as $iid) {
                    $linkItem->execute([$invoiceId, $iid, $cid]);
                }
                $pdo->commit();
                $emittedCount++;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                Logger::error('Invoice emit error: ' . $e->getMessage(), ['company_id' => $cid, 'client_id' => $clientId]);
                $errors[] = $first['razon_social'] . ': ' . $e->getMessage();
            }
        }

        $remStmt = $pdo->prepare('SELECT COUNT(*) FROM billing_items WHERE batch_id = ? AND company_id = ? AND invoice_id IS NULL');
        $remStmt->execute([$batchId, $cid]);
        $remaining = (int)$remStmt->fetchColumn();
        $newStatus = $remaining === 0 ? 'completed' : ($emittedCount > 0 ? 'partial' : 'preview');
        $pdo->prepare('UPDATE billing_batches SET status = ? WHERE id = ? AND company_id = ?')->execute([$newStatus, $batchId, $cid]);

        Logger::audit((int)$user['id'], 'batch_emitted', "batch_id={$batchId}, emitted={$emittedCount}, errors=" . count($errors), $cid);

        if ($emittedCount > 0) {
            Security::flash('success', "Se emitieron {$emittedCount} factura(s) y se generaron sus PDFs con código QR.");
        }
        if (!empty($errors)) {
            Security::flash('danger', 'Algunos comprobantes no pudieron emitirse: ' . implode(' | ', array_slice($errors, 0, 5)));
        }

        Security::redirect('/comprobantes?batch=' . $batchId);
    }
}
