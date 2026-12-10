<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Security;
use RuntimeException;

/**
 * Cliente SMTP autenticado puro en PHP (soporta STARTTLS 587, SSL/TLS 465 y adjuntos PDF).
 * Sanitiza todos los headers para prevenir SMTP Header Injection.
 */
final class SmtpMailer
{
    private array $settings;

    public function __construct(array $settings)
    {
        $this->settings = $settings;
    }

    /**
     * @param string[] $recipients
     */
    public function send(array $recipients, string $subject, string $bodyText, ?string $pdfAbsolutePath = null, ?string $pdfFilename = null): void
    {
        $host = trim((string)($this->settings['smtp_host'] ?? ''));
        $port = (int)($this->settings['smtp_port'] ?? 587);
        $enc  = (string)($this->settings['smtp_encryption'] ?? 'tls');
        $user = trim((string)($this->settings['smtp_user'] ?? ''));
        $pass = Security::decrypt($this->settings['smtp_pass_enc'] ?? null);
        $fromEmail = trim((string)($this->settings['smtp_from_email'] ?: $user));
        $fromName  = Security::sanitizeHeaderValue((string)($this->settings['smtp_from_name'] ?: 'Facturación'));

        if ($host === '' || $port <= 0 || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Configuración SMTP incompleta. Revisá host, puerto y remitente en Ajustes.');
        }

        $cleanRecipients = [];
        foreach ($recipients as $rcpt) {
            $rcpt = Security::sanitizeHeaderValue(strtolower(trim($rcpt)));
            if (filter_var($rcpt, FILTER_VALIDATE_EMAIL) && !in_array($rcpt, $cleanRecipients, true)) {
                $cleanRecipients[] = $rcpt;
            }
        }
        if (empty($cleanRecipients)) {
            throw new RuntimeException('No hay destinatarios de correo válidos.');
        }

        $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);
        $fp = @stream_socket_client($remote, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            throw new RuntimeException("No se pudo conectar al servidor SMTP ({$host}:{$port}): {$errstr}");
        }
        stream_set_timeout($fp, 20);

        try {
            $this->expect($fp, [220]);
            $ehloDomain = preg_replace('/[^a-zA-Z0-9.-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
            $this->cmd($fp, "EHLO {$ehloDomain}", [250]);

            if ($enc === 'tls') {
                $this->cmd($fp, 'STARTTLS', [220]);
                $cryptoOk = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                if (!$cryptoOk) {
                    throw new RuntimeException('No se pudo negociar STARTTLS con el servidor SMTP.');
                }
                $this->cmd($fp, "EHLO {$ehloDomain}", [250]);
            }

            if ($user !== '') {
                $this->cmd($fp, 'AUTH LOGIN', [334]);
                $this->cmd($fp, base64_encode($user), [334]);
                $this->cmd($fp, base64_encode($pass), [235]);
            }

            $this->cmd($fp, "MAIL FROM:<{$fromEmail}>", [250]);
            foreach ($cleanRecipients as $rcpt) {
                $this->cmd($fp, "RCPT TO:<{$rcpt}>", [250, 251]);
            }

            $this->cmd($fp, 'DATA', [354]);
            $rawMime = $this->buildMime($fromEmail, $fromName, $cleanRecipients, $subject, $bodyText, $pdfAbsolutePath, $pdfFilename);
            // Dot-stuffing según RFC 5321
            $safeData = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $rawMime));
            $safeData = str_replace("\n", "\r\n", (string)$safeData);

            fwrite($fp, $safeData . "\r\n.\r\n");
            $this->expect($fp, [250]);
            $this->cmd($fp, 'QUIT', [221, 250]);
        } finally {
            fclose($fp);
        }
    }

    /** @param string[] $recipients */
    private function buildMime(
        string $fromEmail,
        string $fromName,
        array $recipients,
        string $subject,
        string $bodyText,
        ?string $pdfPath,
        ?string $pdfFilename
    ): string {
        $boundary = 'bnd_' . bin2hex(random_bytes(12));
        $encodedSubject = '=?UTF-8?B?' . base64_encode(Security::sanitizeHeaderValue($subject)) . '?=';
        $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $msgId = '<' . bin2hex(random_bytes(12)) . '@' . (explode('@', $fromEmail)[1] ?? 'localhost') . '>';

        $headers = [
            'Date: ' . date('r'),
            "Message-ID: {$msgId}",
            "From: {$encodedFromName} <{$fromEmail}>",
            'To: ' . implode(', ', $recipients),
            "Subject: {$encodedSubject}",
            'MIME-Version: 1.0',
            "Content-Type: multipart/mixed; boundary=\"{$boundary}\"",
        ];

        $body = "--{$boundary}\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($bodyText)) . "\r\n";

        if ($pdfPath !== null && is_file($pdfPath)) {
            $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)($pdfFilename ?: basename($pdfPath)));
            $pdfData = (string)file_get_contents($pdfPath);
            $body .= "--{$boundary}\r\n";
            $body .= "Content-Type: application/pdf; name=\"{$safeName}\"\r\n";
            $body .= "Content-Transfer-Encoding: base64\r\n";
            $body .= "Content-Disposition: attachment; filename=\"{$safeName}\"\r\n\r\n";
            $body .= chunk_split(base64_encode($pdfData)) . "\r\n";
        }

        $body .= "--{$boundary}--\r\n";
        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }

    /** @param int[] $expected */
    private function cmd($fp, string $command, array $expected): string
    {
        fwrite($fp, $command . "\r\n");
        return $this->expect($fp, $expected);
    }

    /** @param int[] $expected */
    private function expect($fp, array $expected): string
    {
        $response = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $response .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        $code = (int)substr($response, 0, 3);
        if (!in_array($code, $expected, true)) {
            throw new RuntimeException('El servidor SMTP respondió con error (' . $code . '): ' . trim($response));
        }
        return $response;
    }
}
