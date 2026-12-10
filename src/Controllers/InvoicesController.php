<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Security;
use App\Services\ArcaClient;
use App\Services\SmtpMailer;
use ZipArchive;

final class InvoicesController extends BaseController
{
    public function index(): void
    {
        $ctx = Auth::requireContext();
        $cid = (int)$ctx['company']['id'];
        $pdo = Database::pdo();

        $batch = (int)($_GET['batch'] ?? 0);
        $emailStatus = (string)($_GET['email_status'] ?? '');
        $mode = (string)($_GET['mode'] ?? '');
        $q = trim((string)($_GET['q'] ?? ''));

        $where = ['company_id = ?'];
        $params = [$cid];
        if ($batch > 0) {
            $where[] = 'batch_id = ?';
            $params[] = $batch;
        }
        if (in_array($emailStatus, ['pending', 'sent', 'error', 'no_email'], true)) {
            $where[] = 'email_status = ?';
            $params[] = $emailStatus;
        }
        if (in_array($mode, ['simulacion', 'homologacion', 'produccion'], true)) {
            $where[] = 'arca_mode = ?';
            $params[] = $mode;
        }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(receptor_razon_social LIKE ? OR receptor_cuit LIKE ? OR cae LIKE ?)';
            array_push($params, $like, $like, $like);
        }

        $sql = 'SELECT * FROM invoices WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT 300';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $invoices = $stmt->fetchAll();

        $this->render('invoices/index', [
            'pageTitle'   => 'Comprobantes Emitidos',
            'activeNav'   => 'invoices',
            'invoices'    => $invoices,
            'batch'       => $batch,
            'emailStatus' => $emailStatus,
            'mode'        => $mode,
            'q'           => $q,
        ]);
    }

    public function downloadPdf(): void
    {
        $ctx = Auth::requireContext();
        $cid = (int)$ctx['company']['id'];
        $id = (int)($_GET['id'] ?? 0);

        $stmt = Database::pdo()->prepare('SELECT pdf_path FROM invoices WHERE id = ? AND company_id = ? LIMIT 1');
        $stmt->execute([$id, $cid]);
        $rel = (string)$stmt->fetchColumn();

        $abs = $this->resolveSafePdfPath($cid, $rel);
        if ($abs === null) {
            http_response_code(404);
            die('Archivo PDF no encontrado.');
        }

        $filename = basename($abs);
        $disposition = !empty($_GET['dl']) ? 'attachment' : 'inline';
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($abs));
        header('X-Content-Type-Options: nosniff');
        readfile($abs);
        exit;
    }

    public function downloadZip(): void
    {
        $ctx = Auth::requireContext();
        $company = $ctx['company'];
        $cid = (int)$company['id'];
        Security::verifyCsrf();

        $ids = array_values(array_filter(array_map('intval', (array)($_POST['invoice_ids'] ?? []))));
        if (empty($ids)) {
            Security::flash('warning', 'Seleccioná al menos un comprobante para descargar en ZIP.');
            Security::redirect('/comprobantes');
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = Database::pdo()->prepare("SELECT id, pdf_path FROM invoices WHERE company_id = ? AND id IN ({$placeholders})");
        $stmt->execute(array_merge([$cid], $ids));
        $rows = $stmt->fetchAll();

        $tmpZip = STORAGE_PATH . '/uploads/facturas_' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            Security::flash('danger', 'No se pudo generar el archivo ZIP.');
            Security::redirect('/comprobantes');
        }

        $added = 0;
        foreach ($rows as $r) {
            $abs = $this->resolveSafePdfPath($cid, (string)$r['pdf_path']);
            if ($abs !== null) {
                $zip->addFile($abs, basename($abs));
                $added++;
            }
        }
        $zip->close();

        if ($added === 0) {
            @unlink($tmpZip);
            Security::flash('warning', 'Ninguno de los comprobantes seleccionados tiene PDF generado.');
            Security::redirect('/comprobantes');
        }

        $slug = preg_replace('/[^a-z0-9_-]/i', '', (string)$company['slug']) ?: 'empresa';
        $zipName = 'facturas_' . $slug . '_' . date('Ymd_His') . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zipName . '"');
        header('Content-Length: ' . filesize($tmpZip));
        readfile($tmpZip);
        @unlink($tmpZip);
        exit;
    }

    public function sendEmails(): void
    {
        $ctx = Auth::requireContext();
        $user = $ctx['user'];
        $company = $ctx['company'];
        $cid = (int)$company['id'];
        Security::verifyCsrf();

        $ids = array_values(array_filter(array_map('intval', (array)($_POST['invoice_ids'] ?? []))));
        if (empty($ids)) {
            Security::flash('warning', 'Seleccioná al menos un comprobante para enviar por correo.');
            Security::redirect('/comprobantes');
        }

        @set_time_limit(180);

        $pdo = Database::pdo();
        $mailer = new SmtpMailer($company);

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(
            "SELECT i.*, c.emails AS current_client_emails
             FROM invoices i
             LEFT JOIN clients c ON c.id = i.client_id AND c.company_id = i.company_id
             WHERE i.company_id = ? AND i.id IN ({$placeholders})
             ORDER BY i.id ASC"
        );
        $stmt->execute(array_merge([$cid], $ids));
        $rows = $stmt->fetchAll();

        $updOk  = $pdo->prepare('UPDATE invoices SET email_status = "sent", email_recipients = ?, email_sent_at = NOW(), email_error = NULL WHERE id = ? AND company_id = ?');
        $updErr = $pdo->prepare('UPDATE invoices SET email_status = ?, email_error = ? WHERE id = ? AND company_id = ?');

        $sent = 0;
        $failed = 0;
        $noMail = 0;

        $subjTpl = (string)($company['email_subject_tpl'] ?: 'Factura {tipo} {numero} - {emisor}');
        $bodyTpl = (string)($company['email_body_tpl'] ?: "Adjuntamos factura {tipo} N° {numero}.\nTotal: $ {total}\nCAE: {cae}");
        $emisor = (string)($company['emisor_razon_social'] ?: 'Facturación');

        foreach ($rows as $inv) {
            $rawRcpts = trim((string)($inv['current_client_emails'] ?: $inv['email_recipients'] ?: ''));
            $parsed = Security::parseEmails($rawRcpts);
            if (empty($parsed['valid'])) {
                $updErr->execute(['no_email', 'Cliente sin correo electrónico válido', (int)$inv['id'], $cid]);
                $noMail++;
                continue;
            }

            $pdfAbs = $this->resolveSafePdfPath($cid, (string)$inv['pdf_path']);
            $tipo = ArcaClient::cbteTipoLabel((int)$inv['cbte_tipo']);
            $numero = str_pad((string)$inv['pto_vta'], 4, '0', STR_PAD_LEFT) . '-' . str_pad((string)$inv['cbte_nro'], 8, '0', STR_PAD_LEFT);

            $repl = [
                '{tipo}'    => $tipo,
                '{numero}'  => $numero,
                '{emisor}'  => $emisor,
                '{cliente}' => (string)$inv['receptor_razon_social'],
                '{total}'   => number_format((float)$inv['imp_total'], 2, ',', '.'),
                '{cae}'     => (string)$inv['cae'],
                '{cae_vto}' => date('d/m/Y', strtotime((string)$inv['cae_vto'])),
            ];

            $subject = strtr($subjTpl, $repl);
            $body = strtr($bodyTpl, $repl);
            if (($inv['arca_mode'] ?? '') !== 'produccion') {
                $subject = '[PRUEBA] ' . $subject;
            }

            try {
                $mailer->send($parsed['valid'], $subject, $body, $pdfAbs, $pdfAbs ? basename($pdfAbs) : null);
                $updOk->execute([implode(', ', $parsed['valid']), (int)$inv['id'], $cid]);
                $sent++;
            } catch (\Throwable $e) {
                Logger::error('SMTP send failed: ' . $e->getMessage(), ['company_id' => $cid, 'invoice_id' => $inv['id']]);
                $updErr->execute(['error', mb_substr($e->getMessage(), 0, 500), (int)$inv['id'], $cid]);
                $failed++;
            }
        }

        Logger::audit((int)$user['id'], 'invoices_emailed', "sent={$sent}, failed={$failed}, no_email={$noMail}", $cid);

        if ($sent > 0) {
            Security::flash('success', "Se enviaron {$sent} factura(s) por correo electrónico.");
        }
        if ($failed > 0) {
            Security::flash('danger', "{$failed} correo(s) fallaron al enviar. Revisá el detalle en la columna Estado Email o tu configuración SMTP.");
        }
        if ($noMail > 0) {
            Security::flash('warning', "{$noMail} comprobante(s) no se enviaron porque el cliente no tiene correo cargado.");
        }

        Security::redirect('/comprobantes');
    }

    private function resolveSafePdfPath(int $companyId, string $relPath): ?string
    {
        if ($relPath === '' || str_contains($relPath, '..')) {
            return null;
        }
        $companyBase = realpath(STORAGE_PATH . '/pdfs/company_' . $companyId);
        $full = realpath(STORAGE_PATH . '/pdfs/' . ltrim($relPath, '/'));
        if ($companyBase === false || $full === false || !str_starts_with($full, $companyBase) || !is_file($full)) {
            return null;
        }
        return $full;
    }
}
