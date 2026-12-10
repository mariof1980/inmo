<?php
declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class Security
{
    public static function e(?string $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf_token'];
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="_csrf" value="' . self::e(self::csrfToken()) . '">';
    }

    public static function verifyCsrf(): void
    {
        $token = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        $expected = $_SESSION['_csrf_token'] ?? '';
        if (!is_string($token) || $token === '' || !is_string($expected) || $expected === '' || !hash_equals($expected, $token)) {
            http_response_code(403);
            die('Token CSRF inválido o expirado. Recargá la página e intentá nuevamente.');
        }
    }

    private static function appKeyBytes(): string
    {
        $hex = (string)env_val('APP_KEY', '');
        if (!preg_match('/^[a-f0-9]{64}$/i', $hex)) {
            throw new RuntimeException('APP_KEY inválida o ausente.');
        }
        return hex2bin($hex);
    }

    public static function encrypt(string $plaintext): string
    {
        if ($plaintext === '') {
            return '';
        }
        $key = self::appKeyBytes();
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false) {
            throw new RuntimeException('No se pudo cifrar el dato sensible.');
        }
        return base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(?string $encoded): string
    {
        if ($encoded === null || $encoded === '') {
            return '';
        }
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 28) {
            return '';
        }
        $key = self::appKeyBytes();
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? '' : $plain;
    }

    public static function normalizeCuit(string $raw): string
    {
        return preg_replace('/\D+/', '', $raw) ?? '';
    }

    public static function isValidCuit(string $cuit): bool
    {
        $cuit = self::normalizeCuit($cuit);
        if (strlen($cuit) !== 11) {
            return false;
        }
        $mult = [5, 4, 3, 2, 7, 6, 5, 4, 3, 2];
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $sum += ((int)$cuit[$i]) * $mult[$i];
        }
        $mod = 11 - ($sum % 11);
        if ($mod === 11) {
            $mod = 0;
        } elseif ($mod === 10) {
            $mod = 9;
        }
        return $mod === (int)$cuit[10];
    }

    /**
     * Extrae y valida múltiples correos electrónicos desde una celda sucia (espacios, /, ;, ,, caracteres extra como >).
     * @return array{valid: string[], invalid: string[]}
     */
    public static function parseEmails(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return ['valid' => [], 'invalid' => []];
        }
        $cleaned = str_replace(['<', '>', '"', "'", '(', ')'], ' ', $raw);
        $parts = preg_split('/[\s,;\/|]+/', $cleaned, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $valid = [];
        $invalid = [];
        foreach ($parts as $p) {
            $candidate = trim(strtolower($p), ".,;:");
            if ($candidate === '') {
                continue;
            }
            if (filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                if (!in_array($candidate, $valid, true)) {
                    $valid[] = $candidate;
                }
            } else {
                $invalid[] = $p;
            }
        }
        return ['valid' => $valid, 'invalid' => $invalid];
    }

    public static function normalizeAlias(string $text): string
    {
        $text = mb_strtoupper(trim($text), 'UTF-8');
        $text = str_replace(['"', "'", '“', '”', '´', '`', ',', '.'], '', $text);
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;
        return trim($text);
    }

    public static function sanitizeHeaderValue(string $value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], '', $value));
    }

    /**
     * Valida archivo subido por extensión, tamaño máximo y MIME real.
     * @param array<string, mixed> $file
     * @param string[] $allowedExts
     * @param string[] $allowedMimes
     */
    public static function validateUpload(array $file, array $allowedExts, array $allowedMimes, int $maxBytes): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Error al subir el archivo. Verificá que no supere el límite permitido.');
        }
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            throw new RuntimeException('Archivo de subida inválido.');
        }
        if (($file['size'] ?? 0) <= 0 || ($file['size'] ?? 0) > $maxBytes) {
            throw new RuntimeException('El archivo supera el tamaño máximo permitido (' . round($maxBytes / 1048576, 1) . ' MB).');
        }
        $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExts, true)) {
            throw new RuntimeException('Extensión no permitida (.' . $ext . '). Permitidas: ' . implode(', ', $allowedExts));
        }
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo ? (string)finfo_file($finfo, $file['tmp_name']) : '';
            if ($finfo) {
                finfo_close($finfo);
            }
            if ($mime !== '' && !in_array($mime, $allowedMimes, true)) {
                throw new RuntimeException('Tipo MIME de archivo no permitido (' . $mime . ').');
            }
        }
        return $ext;
    }

    public static function flash(string $type, string $message): void
    {
        $_SESSION['_flashes'][] = ['type' => $type, 'message' => $message];
    }

    /** @return array<int, array{type: string, message: string}> */
    public static function pullFlashes(): array
    {
        $f = $_SESSION['_flashes'] ?? [];
        unset($_SESSION['_flashes']);
        return is_array($f) ? $f : [];
    }

    public static function redirect(string $path): never
    {
        header('Location: ' . $path);
        exit;
    }
}
