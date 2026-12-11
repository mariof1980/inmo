<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Security;
use App\Services\ArcaClient;
use App\Services\SmtpMailer;

final class SettingsController extends BaseController
{
    public function index(): void
    {
        Auth::requireCompanyAdmin();
        $ctx = Auth::requireContext();
        $this->render('settings/index', [
            'pageTitle' => 'Ajustes ARCA y SMTP · ' . $ctx['company']['emisor_razon_social'],
            'activeNav' => 'settings',
            'settings'  => $ctx['company'],
        ]);
    }

    public function save(): void
    {
        Auth::requireCompanyAdmin();
        $ctx = Auth::requireContext();
        $user = $ctx['user'];
        $current = $ctx['company'];
        $cid = (int)$current['id'];
        Security::verifyCsrf();

        $pdo = Database::pdo();

        $razon = trim((string)($_POST['emisor_razon_social'] ?? $current['emisor_razon_social']));
        $cuit = Security::normalizeCuit((string)($_POST['emisor_cuit'] ?? ''));
        if ($cuit !== '' && !Security::isValidCuit($cuit)) {
            Security::flash('danger', 'El CUIT del emisor no es válido (debe tener 11 dígitos con dígito verificador correcto).');
            Security::redirect('/ajustes');
        }

        $condIva = ($_POST['emisor_condicion_iva'] ?? 'RI') === 'MONOTRIBUTO' ? 'MONOTRIBUTO' : 'RI';
        $dom = trim((string)($_POST['emisor_domicilio'] ?? ''));
        $iibb = trim((string)($_POST['emisor_ingresos_brutos'] ?? ''));
        $iniAct = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['emisor_inicio_actividades'] ?? ''))
            ? (string)$_POST['emisor_inicio_actividades']
            : null;
        $ptoVta = max(1, min(99999, (int)($_POST['arca_pto_vta'] ?? 2)));
        $concepto = in_array((int)($_POST['arca_concepto_default'] ?? 2), [1, 2, 3], true)
            ? (int)$_POST['arca_concepto_default']
            : 2;
        $ivaDef = max(0.0, min(27.0, (float)($_POST['arca_alicuota_iva_default'] ?? 21)));
        $mode = in_array($_POST['arca_mode'] ?? 'simulacion', ['simulacion', 'homologacion', 'produccion'], true)
            ? (string)$_POST['arca_mode']
            : 'simulacion';

        $certDir = STORAGE_PATH . '/certs/company_' . $cid;
        if (!is_dir($certDir)) {
            @mkdir($certDir, 0750, true);
        }

        $certPath = $current['arca_cert_path'] ?? null;
        $keyPath  = $current['arca_key_path'] ?? null;

        try {
            if (!empty($_FILES['arca_cert']['name'])) {
                Security::validateUpload($_FILES['arca_cert'], ['crt', 'pem', 'cer'], ['text/plain', 'application/x-x509-ca-cert', 'application/pkix-cert', 'application/x-pem-file', 'application/octet-stream'], 256 * 1024);
                $fname = 'arca_cert_' . bin2hex(random_bytes(6)) . '.crt';
                if (!move_uploaded_file((string)$_FILES['arca_cert']['tmp_name'], $certDir . '/' . $fname)) {
                    throw new \RuntimeException('No se pudo guardar el certificado .crt.');
                }
                @chmod($certDir . '/' . $fname, 0600);
                if (!empty($certPath) && is_file($certDir . '/' . basename((string)$certPath))) {
                    @unlink($certDir . '/' . basename((string)$certPath));
                }
                $certPath = $fname;
            }

            if (!empty($_FILES['arca_key']['name'])) {
                Security::validateUpload($_FILES['arca_key'], ['key', 'pem'], ['text/plain', 'application/octet-stream', 'application/x-pem-file', 'application/pkcs8'], 256 * 1024);
                $fname = 'arca_key_' . bin2hex(random_bytes(6)) . '.key';
                if (!move_uploaded_file((string)$_FILES['arca_key']['tmp_name'], $certDir . '/' . $fname)) {
                    throw new \RuntimeException('No se pudo guardar la clave privada .key.');
                }
                @chmod($certDir . '/' . $fname, 0600);
                if (!empty($keyPath) && is_file($certDir . '/' . basename((string)$keyPath))) {
                    @unlink($certDir . '/' . basename((string)$keyPath));
                }
                $keyPath = $fname;
            }
        } catch (\Throwable $e) {
            Security::flash('danger', $e->getMessage());
            Security::redirect('/ajustes');
        }

        $keyPassEnc = $current['arca_key_pass_enc'] ?? null;
        if (isset($_POST['arca_key_pass']) && (string)$_POST['arca_key_pass'] !== '') {
            $keyPassEnc = Security::encrypt((string)$_POST['arca_key_pass']);
        }

        $smtpHost = trim((string)($_POST['smtp_host'] ?? ''));
        $smtpPort = max(1, min(65535, (int)($_POST['smtp_port'] ?? 587)));
        $smtpEnc  = in_array($_POST['smtp_encryption'] ?? 'tls', ['tls', 'ssl', 'none'], true)
            ? (string)$_POST['smtp_encryption']
            : 'tls';
        $smtpUser = trim((string)($_POST['smtp_user'] ?? ''));
        $smtpFrom = trim((string)($_POST['smtp_from_email'] ?? ''));
        $smtpName = trim((string)($_POST['smtp_from_name'] ?? 'Facturación'));
        $subjTpl  = trim((string)($_POST['email_subject_tpl'] ?? 'Factura {tipo} {numero} - {emisor}'));
        $bodyTpl  = trim((string)($_POST['email_body_tpl'] ?? ''));

        $smtpPassEnc = $current['smtp_pass_enc'] ?? null;
        if (isset($_POST['smtp_pass']) && (string)$_POST['smtp_pass'] !== '') {
            $smtpPassEnc = Security::encrypt((string)$_POST['smtp_pass']);
        }

        $stmt = $pdo->prepare(
            'UPDATE companies SET emisor_razon_social=?, emisor_cuit=?, emisor_condicion_iva=?, emisor_domicilio=?,
             emisor_ingresos_brutos=?, emisor_inicio_actividades=?, arca_pto_vta=?, arca_concepto_default=?,
             arca_alicuota_iva_default=?, arca_mode=?, arca_cert_path=?, arca_key_path=?, arca_key_pass_enc=?,
             smtp_host=?, smtp_port=?, smtp_encryption=?, smtp_user=?, smtp_pass_enc=?, smtp_from_email=?,
             smtp_from_name=?, email_subject_tpl=?, email_body_tpl=?
             WHERE id = ?'
        );
        $stmt->execute([
            $razon, $cuit, $condIva, $dom, $iibb, $iniAct, $ptoVta, $concepto, $ivaDef, $mode,
            $certPath, $keyPath, $keyPassEnc,
            $smtpHost ?: null, $smtpPort, $smtpEnc, $smtpUser ?: null, $smtpPassEnc,
            $smtpFrom ?: null, $smtpName, $subjTpl, $bodyTpl, $cid,
        ]);

        if (!empty($_FILES['arca_cert']['name']) || !empty($_FILES['arca_key']['name'])) {
            $pdo->prepare('DELETE FROM arca_tokens WHERE company_id = ?')->execute([$cid]);
        }

        Logger::audit((int)$user['id'], 'company_settings_updated', "mode={$mode}, pto_vta={$ptoVta}, iva={$condIva}", $cid);
        Security::flash('success', 'Configuración de ' . $razon . ' guardada correctamente.');
        Security::redirect('/ajustes');
    }

    public function testArca(): void
    {
        Auth::requireCompanyAdmin();
        $ctx = Auth::requireContext();
        Security::verifyCsrf();
        $arca = new ArcaClient($ctx['company']);
        $res = $arca->testConnection();
        Security::flash($res['ok'] ? 'success' : 'danger', $res['message']);
        Security::redirect('/ajustes');
    }

    public function testSmtp(): void
    {
        Auth::requireCompanyAdmin();
        $ctx = Auth::requireContext();
        $user = $ctx['user'];
        $company = $ctx['company'];
        Security::verifyCsrf();
        try {
            $mailer = new SmtpMailer($company);
            $mailer->send(
                [(string)$user['email']],
                'Prueba SMTP - ' . $company['emisor_razon_social'],
                "Hola {$user['name']},\n\nEste es un correo de prueba enviado correctamente desde el Facturador ARCA para la empresa {$company['emisor_razon_social']}.\nFecha: " . date('d/m/Y H:i:s')
            );
            Security::flash('success', 'Correo de prueba enviado correctamente a ' . $user['email'] . '.');
        } catch (\Throwable $e) {
            Security::flash('danger', 'Falló la prueba SMTP: ' . $e->getMessage());
        }
        Security::redirect('/ajustes');
    }
}
