<?php
declare(strict_types=1);

namespace App\Core;

final class Logger
{
    public static function error(string $message, array $context = []): void
    {
        self::writeFile('ERROR', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::writeFile('INFO', $message, $context);
    }

    public static function audit(?int $userId, string $action, string $details = '', ?int $companyId = null): void
    {
        try {
            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            $stmt = Database::pdo()->prepare(
                'INSERT INTO audit_logs (company_id, user_id, action, details, ip_address) VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([$companyId, $userId, mb_substr($action, 0, 80), mb_substr($details, 0, 2000), mb_substr($ip, 0, 45)]);
        } catch (\Throwable $e) {
            self::writeFile('ERROR', 'Audit log write failed: ' . $e->getMessage());
        }
    }

    private static function writeFile(string $level, string $message, array $context = []): void
    {
        $sensitiveKeys = ['password', 'pass', 'token', 'sign', 'secret', 'key', 'smtp_pass', 'arca_key'];
        $safeContext = [];
        foreach ($context as $k => $v) {
            $lk = strtolower((string)$k);
            $blocked = false;
            foreach ($sensitiveKeys as $sk) {
                if (str_contains($lk, $sk)) {
                    $blocked = true;
                    break;
                }
            }
            $safeContext[$k] = $blocked ? '[REDACTED]' : $v;
        }
        $line = sprintf(
            "[%s] [%s] %s %s\n",
            date('Y-m-d H:i:s'),
            $level,
            $message,
            $safeContext ? json_encode($safeContext, JSON_UNESCAPED_UNICODE) : ''
        );
        @file_put_contents(STORAGE_PATH . '/logs/app.log', $line, FILE_APPEND | LOCK_EX);
    }
}
