<?php use App\Core\Security; ?>
<!doctype html>
<html lang="es" translate="no">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Iniciar sesión · Facturador ARCA</title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<div class="login-wrap">
    <div class="login-card">
        <h2 style="margin:0 0 4px">Facturador Electrónico ARCA</h2>
        <p class="muted" style="margin:0 0 20px">Gestión de clientes, emisión masiva, PDFs con QR y envío por correo.</p>

        <?php foreach ($flashes as $fl): ?>
            <div class="alert alert-<?= Security::e($fl['type']) ?>"><?= Security::e($fl['message']) ?></div>
        <?php endforeach; ?>

        <form method="post" action="/login">
            <?= Security::csrfField() ?>
            <div class="form-group">
                <label for="login_email">Correo electrónico</label>
                <input id="login_email" class="input" type="email" name="email" required autofocus autocomplete="username">
            </div>
            <div class="form-group">
                <label for="login_password">Contraseña</label>
                <input id="login_password" class="input" type="password" name="password" required autocomplete="current-password">
            </div>
            <button type="submit" class="btn btn-primary" style="width:100%;margin-top:6px">Ingresar</button>
        </form>
    </div>
</div>
</body>
</html>
