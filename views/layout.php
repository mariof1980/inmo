<?php
use App\Core\Auth;
use App\Core\Security;

$isSuper = Auth::isSuperadmin($user);
$isCompAdmin = Auth::isCompanyAdmin($user);
$mode = (string)($company['arca_mode'] ?? 'simulacion');
$modeLabel = match ($mode) {
    'produccion'   => 'ARCA PRODUCCIÓN',
    'homologacion' => 'ARCA HOMOLOGACIÓN',
    default        => 'MODO SIMULACIÓN',
};
$modeClass = 'mode-' . $mode;
$roleBadge = match ((string)($user['role'] ?? '')) {
    'superadmin'    => 'Superadmin',
    'company_admin' => 'Admin Empresa',
    default         => 'Operador',
};
$cssVer = @filemtime(BASE_PATH . '/assets/app.css') ?: 1;
$jsVer  = @filemtime(BASE_PATH . '/assets/app.js') ?: 1;
?>
<!doctype html>
<html lang="es" translate="no">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= Security::e($pageTitle) ?> · Facturador ARCA</title>
    <link rel="stylesheet" href="/assets/app.css?v=<?= (int)$cssVer ?>">
</head>
<body>
<div class="app-shell">
    <aside class="sidebar">
        <div class="brand">
            <h1>Facturador ARCA</h1>
            <small><?= Security::e((string)($company['emisor_razon_social'] ?? 'Sin empresa')) ?></small>
        </div>

        <?php if ($isSuper && !empty($allCompanies)): ?>
            <form method="post" action="/admin/cambiar-empresa" style="margin-bottom:10px">
                <?= Security::csrfField() ?>
                <input type="hidden" name="return_to" value="/">
                <label for="sw_company" style="font-size:11px;color:#94a3b8;display:block;margin-bottom:4px">Empresa activa:</label>
                <div style="display:flex;gap:6px;align-items:center">
                    <select id="sw_company" name="company_id" class="input input-sm js-company-switcher" style="background:#1e293b;color:#fff;border-color:#334155;flex:1;min-width:0">
                        <?php foreach ($allCompanies as $co): ?>
                            <option value="<?= (int)$co['id'] ?>" <?= ($company && (int)$company['id'] === (int)$co['id']) ? 'selected' : '' ?>>
                                <?= Security::e((string)$co['emisor_razon_social']) ?><?= !(int)$co['is_active'] ? ' (Suspendida)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-sm btn-ghost-dark" style="width:auto;padding:6px 9px;flex-shrink:0" title="Cambiar empresa">Ir</button>
                </div>
            </form>
        <?php endif; ?>

        <div style="font-size:10px;text-transform:uppercase;letter-spacing:.08em;color:#64748b;padding:4px 10px">Operación</div>
        <a class="nav-link <?= $activeNav === 'dashboard' ? 'active' : '' ?>" href="/">Inicio</a>
        <a class="nav-link <?= $activeNav === 'clients' ? 'active' : '' ?>" href="/clientes">Clientes</a>
        <a class="nav-link <?= $activeNav === 'billing' ? 'active' : '' ?>" href="/facturar">Facturar Excel</a>
        <a class="nav-link <?= $activeNav === 'invoices' ? 'active' : '' ?>" href="/comprobantes">Comprobantes y Envíos</a>

        <?php if ($isCompAdmin): ?>
            <div style="font-size:10px;text-transform:uppercase;letter-spacing:.08em;color:#64748b;padding:10px 10px 4px">Empresa</div>
            <a class="nav-link <?= $activeNav === 'settings' ? 'active' : '' ?>" href="/ajustes">Ajustes ARCA / SMTP</a>
            <a class="nav-link <?= $activeNav === 'company_users' ? 'active' : '' ?>" href="/usuarios">Usuarios empresa</a>
        <?php endif; ?>

        <?php if ($isSuper): ?>
            <div style="font-size:10px;text-transform:uppercase;letter-spacing:.08em;color:#93c5fd;padding:10px 10px 4px">Admin Global</div>
            <a class="nav-link <?= $activeNav === 'admin_companies' ? 'active' : '' ?>" href="/admin/empresas">Empresas</a>
            <a class="nav-link <?= $activeNav === 'admin_users' ? 'active' : '' ?>" href="/admin/usuarios">Usuarios globales</a>
            <a class="nav-link <?= $activeNav === 'admin_audit' ? 'active' : '' ?>" href="/admin/auditoria">Auditoría</a>
        <?php endif; ?>

        <div class="sidebar-footer">
            <div><strong><?= Security::e((string)($user['name'] ?? '')) ?></strong> <span class="badge badge-info" style="font-size:10px"><?= Security::e($roleBadge) ?></span></div>
            <div style="margin-bottom:6px"><?= Security::e((string)($user['email'] ?? '')) ?></div>
            <a class="nav-link <?= $activeNav === 'password' ? 'active' : '' ?>" href="/mi-clave" style="padding:6px 8px;font-size:12px">Cambiar contraseña</a>
            <form method="post" action="/logout">
                <?= Security::csrfField() ?>
                <button type="submit" class="btn btn-sm btn-ghost-dark">Cerrar sesión</button>
            </form>
        </div>
    </aside>

    <main class="main">
        <div class="topbar">
            <h2><?= Security::e($pageTitle) ?></h2>
            <?php if ($company): ?>
                <span class="mode-pill <?= Security::e($modeClass) ?>">
                    <?= Security::e((string)$company['emisor_razon_social']) ?> · <?= Security::e($modeLabel) ?>
                </span>
            <?php endif; ?>
        </div>

        <?php foreach ($flashes as $fl): ?>
            <div class="alert alert-<?= Security::e($fl['type']) ?>">
                <?= Security::e($fl['message']) ?>
            </div>
        <?php endforeach; ?>

        <?= $content ?>
    </main>
</div>
<script src="/assets/app.js?v=<?= (int)$jsVer ?>"></script>
</body>
</html>
