<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use RuntimeException;

final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $host = env_val('DB_HOST');
        $port = env_val('DB_PORT', '3306');
        $name = env_val('DB_NAME');
        $user = env_val('DB_USER');
        $pass = env_val('DB_PASS');

        if (!$host || !$name || !$user || $pass === null) {
            throw new RuntimeException('Configuración de base de datos incompleta.');
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, (int)$port, $name);

        self::$pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        ]);

        return self::$pdo;
    }

    public static function getCompany(int $companyId): ?array
    {
        $stmt = self::pdo()->prepare('SELECT * FROM companies WHERE id = ? LIMIT 1');
        $stmt->execute([$companyId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** @return array<int, array<string, mixed>> */
    public static function listCompanies(bool $onlyActive = false): array
    {
        $sql = $onlyActive
            ? 'SELECT * FROM companies WHERE is_active = 1 ORDER BY emisor_razon_social ASC'
            : 'SELECT * FROM companies ORDER BY is_active DESC, emisor_razon_social ASC';
        return self::pdo()->query($sql)->fetchAll();
    }
}
