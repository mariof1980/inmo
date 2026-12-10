<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

use App\Controllers\AdminController;
use App\Controllers\AuthController;
use App\Controllers\BillingController;
use App\Controllers\ClientsController;
use App\Controllers\CompanyUsersController;
use App\Controllers\DashboardController;
use App\Controllers\InvoicesController;
use App\Controllers\SettingsController;

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uriPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$path = '/' . trim($uriPath, '/');
if ($path === '/index.php') {
    $path = '/';
}

// Tabla de rutas explícita (whitelist estricta)
$routes = [
    'GET' => [
        '/'                       => [DashboardController::class, 'index'],
        '/login'                  => [AuthController::class, 'showLogin'],
        '/mi-clave'               => [AuthController::class, 'showPassword'],
        '/clientes'               => [ClientsController::class, 'index'],
        '/clientes/importar'      => [ClientsController::class, 'showImport'],
        '/plantillas/clientes'    => [ClientsController::class, 'downloadTemplate'],
        '/facturar'               => [BillingController::class, 'showUpload'],
        '/facturar/lote'          => [BillingController::class, 'preview'],
        '/plantillas/facturacion' => [BillingController::class, 'downloadTemplate'],
        '/comprobantes'           => [InvoicesController::class, 'index'],
        '/comprobantes/pdf'       => [InvoicesController::class, 'downloadPdf'],
        '/ajustes'                => [SettingsController::class, 'index'],
        '/usuarios'               => [CompanyUsersController::class, 'index'],
        '/admin/empresas'         => [AdminController::class, 'companies'],
        '/admin/usuarios'         => [AdminController::class, 'users'],
        '/admin/auditoria'        => [AdminController::class, 'audit'],
    ],
    'POST' => [
        '/login'                       => [AuthController::class, 'login'],
        '/logout'                      => [AuthController::class, 'logout'],
        '/mi-clave'                    => [AuthController::class, 'changePassword'],
        '/clientes/importar'           => [ClientsController::class, 'import'],
        '/clientes/guardar'            => [ClientsController::class, 'save'],
        '/clientes/padron'             => [ClientsController::class, 'syncPadron'],
        '/facturar/subir'              => [BillingController::class, 'upload'],
        '/facturar/lote/guardar'       => [BillingController::class, 'savePreview'],
        '/facturar/lote/emitir'        => [BillingController::class, 'emit'],
        '/comprobantes/zip'            => [InvoicesController::class, 'downloadZip'],
        '/comprobantes/enviar-mail'    => [InvoicesController::class, 'sendEmails'],
        '/ajustes/guardar'             => [SettingsController::class, 'save'],
        '/ajustes/probar-arca'         => [SettingsController::class, 'testArca'],
        '/ajustes/probar-smtp'         => [SettingsController::class, 'testSmtp'],
        '/ajustes/cambiar-clave'       => [AuthController::class, 'changePassword'],
        '/usuarios/crear'              => [CompanyUsersController::class, 'create'],
        '/usuarios/estado'             => [CompanyUsersController::class, 'toggleActive'],
        '/usuarios/reset-clave'        => [CompanyUsersController::class, 'resetPassword'],
        '/admin/empresas/guardar'      => [AdminController::class, 'saveCompany'],
        '/admin/empresas/estado'       => [AdminController::class, 'toggleCompany'],
        '/admin/cambiar-empresa'       => [AdminController::class, 'switchCompany'],
        '/admin/usuarios/guardar'      => [AdminController::class, 'saveUser'],
        '/admin/usuarios/estado'       => [AdminController::class, 'toggleUser'],
        '/admin/usuarios/reset-clave'  => [AdminController::class, 'resetUserPassword'],
    ],
];

if (!isset($routes[$method][$path])) {
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><title>404</title></head><body style="font-family:system-ui;padding:40px;text-align:center"><h2>Página no encontrada</h2><p><a href="/">Volver al panel</a></p></body></html>';
    exit;
}

[$controllerClass, $action] = $routes[$method][$path];
$controller = new $controllerClass();
$controller->$action();
