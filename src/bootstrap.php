<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('STORAGE_PATH', BASE_PATH . '/storage');

date_default_timezone_set('America/Argentina/Buenos_Aires');

// Cargar variables de entorno desde .env (sin sobrescribir variables reales del servidor)
(function (): void {
    $envFile = BASE_PATH . '/.env';
    if (!is_file($envFile) || !is_readable($envFile)) {
        return;
    }
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $pos = strpos($line, '=');
        if ($pos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $pos));
        $val = trim(substr($line, $pos + 1));
        if ($key === '') {
            continue;
        }
        if ((str_starts_with($val, '"') && str_ends_with($val, '"')) ||
            (str_starts_with($val, "'") && str_ends_with($val, "'"))) {
            $val = substr($val, 1, -1);
        }
        if (getenv($key) === false) {
            putenv("{$key}={$val}");
            $_ENV[$key] = $val;
        }
    }
})();

function env_val(string $key, ?string $default = null): ?string
{
    $v = getenv($key);
    if ($v === false) {
        return $_ENV[$key] ?? $default;
    }
    return $v;
}

// Autoloader PSR-4 simple para App\*
spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = BASE_PATH . '/src/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

// Garantizar directorios internos
foreach (['certs', 'pdfs', 'uploads', 'logs'] as $dir) {
    $path = STORAGE_PATH . '/' . $dir;
    if (!is_dir($path)) {
        @mkdir($path, 0750, true);
    }
}

// Manejo seguro de errores: jamás exponer stack traces al cliente
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', STORAGE_PATH . '/logs/php_error.log');
error_reporting(E_ALL);

set_exception_handler(function (Throwable $e): void {
    \App\Core\Logger::error('Unhandled exception: ' . $e->getMessage(), [
        'type' => get_class($e),
        'file' => basename($e->getFile()),
        'line' => $e->getLine(),
    ]);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
    }
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Error del sistema</title>';
    echo '<style>body{font-family:system-ui,sans-serif;background:#f8fafc;color:#1e293b;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}';
    echo '.box{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:32px;max-width:460px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.05)}';
    echo 'a{display:inline-block;margin-top:16px;padding:10px 18px;background:#0f172a;color:#fff;text-decoration:none;border-radius:8px}</style></head>';
    echo '<body><div class="box"><h2>Ocurrió un error inesperado</h2><p>El incidente fue registrado internamente. Por favor, intentá nuevamente en unos instantes.</p><a href="/">Volver al inicio</a></div></body></html>';
    exit;
});

// Cabeceras de seguridad HTTP desde PHP (refuerzo sobre .htaccess)
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
    header_remove('X-Powered-By');
}

// Configuración segura de sesión
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('OTEOSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}
