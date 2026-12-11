<?php
use App\Core\Security;
$hasCert = !empty($settings['arca_cert_path']);
$hasKey  = !empty($settings['arca_key_path']);
$hasSmtp = !empty($settings['smtp_host']);
?>
<div class="card">
    <h3>Estado y Pruebas Rápidas</h3>
    <div class="toolbar" style="margin-bottom:0;justify-content:space-between">
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
            <span>Certificado (.crt): <?= $hasCert ? '<span class="badge badge-ok">Cargado</span>' : '<span class="badge badge-muted">Falta</span>' ?></span>
            <span>Clave privada (.key): <?= $hasKey ? '<span class="badge badge-ok">Cargada</span>' : '<span class="badge badge-muted">Falta</span>' ?></span>
            <span>SMTP: <?= $hasSmtp ? '<span class="badge badge-ok">Configurado</span>' : '<span class="badge badge-muted">Falta</span>' ?></span>
        </div>
        <div class="toolbar" style="margin-bottom:0">
            <form method="post" action="/ajustes/probar-arca">
                <?= Security::csrfField() ?>
                <button type="submit" class="btn btn-primary">Probar conexión ARCA</button>
            </form>
            <form method="post" action="/ajustes/probar-smtp">
                <?= Security::csrfField() ?>
                <button type="submit" class="btn">Enviar correo de prueba SMTP</button>
            </form>
        </div>
    </div>
</div>

<form method="post" action="/ajustes/guardar" enctype="multipart/form-data">
    <?= Security::csrfField() ?>

    <div class="card">
        <h3>1. Datos del Emisor y Conexión ARCA (ex-AFIP)</h3>
        <div class="grid-3">
            <div class="form-group">
                <label for="s_razon">Razón Social / Nombre Emisor</label>
                <input id="s_razon" class="input" type="text" name="emisor_razon_social" value="<?= Security::e((string)$settings['emisor_razon_social']) ?>" required>
            </div>
            <div class="form-group">
                <label for="s_cuit">CUIT Emisor (11 dígitos sin guiones)</label>
                <input id="s_cuit" class="input" type="text" name="emisor_cuit" value="<?= Security::e((string)$settings['emisor_cuit']) ?>" placeholder="30XXXXXXXXX">
            </div>
            <div class="form-group">
                <label for="s_iva">Condición frente al IVA del Emisor</label>
                <select id="s_iva" name="emisor_condicion_iva">
                    <option value="RI" <?= ($settings['emisor_condicion_iva'] ?? 'RI') === 'RI' ? 'selected' : '' ?>>Responsable Inscripto (Factura A / B)</option>
                    <option value="MONOTRIBUTO" <?= ($settings['emisor_condicion_iva'] ?? '') === 'MONOTRIBUTO' ? 'selected' : '' ?>>Monotributista (Factura C)</option>
                </select>
            </div>
            <div class="form-group">
                <label for="s_dom">Domicilio Comercial</label>
                <input id="s_dom" class="input" type="text" name="emisor_domicilio" value="<?= Security::e((string)$settings['emisor_domicilio']) ?>">
            </div>
            <div class="form-group">
                <label for="s_iibb">Ingresos Brutos</label>
                <input id="s_iibb" class="input" type="text" name="emisor_ingresos_brutos" value="<?= Security::e((string)$settings['emisor_ingresos_brutos']) ?>">
            </div>
            <div class="form-group">
                <label for="s_ini">Inicio de Actividades</label>
                <input id="s_ini" class="input" type="date" name="emisor_inicio_actividades" value="<?= Security::e((string)($settings['emisor_inicio_actividades'] ?? '')) ?>">
            </div>
            <div class="form-group">
                <label for="s_pto">Punto de Venta Web Services (RECE)</label>
                <input id="s_pto" class="input" type="number" min="1" max="99999" name="arca_pto_vta" value="<?= (int)$settings['arca_pto_vta'] ?>">
            </div>
            <div class="form-group">
                <label for="s_conc">Concepto por defecto</label>
                <select id="s_conc" name="arca_concepto_default">
                    <option value="2" <?= (int)$settings['arca_concepto_default'] === 2 ? 'selected' : '' ?>>2 - Servicios</option>
                    <option value="1" <?= (int)$settings['arca_concepto_default'] === 1 ? 'selected' : '' ?>>1 - Productos</option>
                    <option value="3" <?= (int)$settings['arca_concepto_default'] === 3 ? 'selected' : '' ?>>3 - Productos y Servicios</option>
                </select>
            </div>
            <div class="form-group">
                <label for="s_mode">Entorno ARCA</label>
                <select id="s_mode" name="arca_mode">
                    <option value="simulacion" <?= ($settings['arca_mode'] ?? '') === 'simulacion' ? 'selected' : '' ?>>Simulación (sin certificado, pruebas locales)</option>
                    <option value="homologacion" <?= ($settings['arca_mode'] ?? '') === 'homologacion' ? 'selected' : '' ?>>Homologación ARCA (certificado de pruebas)</option>
                    <option value="produccion" <?= ($settings['arca_mode'] ?? '') === 'produccion' ? 'selected' : '' ?>>Producción ARCA (facturas fiscales reales)</option>
                </select>
            </div>
            <div class="form-group">
                <label for="s_cert">
                    Certificado ARCA (.crt / .pem)
                    <?= $hasCert ? '<span class="badge badge-ok">Cargado</span>' : '<span class="badge badge-muted">Falta</span>' ?>
                </label>
                <input id="s_cert" class="input" type="file" name="arca_cert" accept=".crt,.pem,.cer">
                <?php if ($hasCert): ?>
                    <small class="muted">Ya hay un certificado guardado. Dejá vacío si no querés reemplazarlo.</small>
                <?php endif; ?>
            </div>
            <div class="form-group">
                <label for="s_key">
                    Clave Privada (.key)
                    <?= $hasKey ? '<span class="badge badge-ok">Cargada</span>' : '<span class="badge badge-muted">Falta</span>' ?>
                </label>
                <input id="s_key" class="input" type="file" name="arca_key" accept=".key,.pem">
                <?php if ($hasKey): ?>
                    <small class="muted">Ya hay una clave privada guardada. Dejá vacío si no querés reemplazarla.</small>
                <?php endif; ?>
            </div>
            <div class="form-group">
                <label for="s_kpass">Passphrase clave privada (opcional, cifrada AES-256)</label>
                <input id="s_kpass" class="input" type="password" name="arca_key_pass" placeholder="Dejar vacío para mantener actual">
            </div>
        </div>
        <button type="submit" class="btn btn-primary" style="margin-top:8px">Guardar configuración ARCA</button>
    </div>

    <div class="card">
        <h3>2. Correo Saliente (SMTP) y Plantilla de Envío</h3>
        <div class="grid-3">
            <div class="form-group">
                <label for="s_shost">Servidor SMTP (ej: smtp.hostinger.com o smtp.gmail.com)</label>
                <input id="s_shost" class="input" type="text" name="smtp_host" value="<?= Security::e((string)($settings['smtp_host'] ?? '')) ?>">
            </div>
            <div class="form-group">
                <label for="s_sport">Puerto SMTP</label>
                <input id="s_sport" class="input" type="number" name="smtp_port" value="<?= (int)($settings['smtp_port'] ?? 587) ?>">
            </div>
            <div class="form-group">
                <label for="s_senc">Cifrado</label>
                <select id="s_senc" name="smtp_encryption">
                    <option value="tls" <?= ($settings['smtp_encryption'] ?? 'tls') === 'tls' ? 'selected' : '' ?>>STARTTLS (puerto 587)</option>
                    <option value="ssl" <?= ($settings['smtp_encryption'] ?? '') === 'ssl' ? 'selected' : '' ?>>SSL/TLS (puerto 465)</option>
                    <option value="none" <?= ($settings['smtp_encryption'] ?? '') === 'none' ? 'selected' : '' ?>>Sin cifrado</option>
                </select>
            </div>
            <div class="form-group">
                <label for="s_suser">Usuario SMTP</label>
                <input id="s_suser" class="input" type="text" name="smtp_user" value="<?= Security::e((string)($settings['smtp_user'] ?? '')) ?>">
            </div>
            <div class="form-group">
                <label for="s_spass">
                    Contraseña SMTP (cifrada AES-256)
                    <?= !empty($settings['smtp_pass_enc']) ? '<span class="badge badge-ok">Guardada</span>' : '' ?>
                </label>
                <input id="s_spass" class="input" type="password" name="smtp_pass" placeholder="Dejar vacío para mantener actual">
            </div>
            <div class="form-group">
                <label for="s_sfrom">Correo remitente (From)</label>
                <input id="s_sfrom" class="input" type="email" name="smtp_from_email" value="<?= Security::e((string)($settings['smtp_from_email'] ?? '')) ?>">
            </div>
            <div class="form-group">
                <label for="s_sname">Nombre remitente</label>
                <input id="s_sname" class="input" type="text" name="smtp_from_name" value="<?= Security::e((string)($settings['smtp_from_name'] ?? 'Facturación')) ?>">
            </div>
            <div class="form-group" style="grid-column:span 2">
                <label for="s_subj">Asunto del correo (variables: {tipo}, {numero}, {emisor}, {cliente}, {total}, {cae}, {cae_vto})</label>
                <input id="s_subj" class="input" type="text" name="email_subject_tpl" value="<?= Security::e((string)($settings['email_subject_tpl'] ?? '')) ?>">
            </div>
        </div>
        <div class="form-group">
            <label for="s_body">Cuerpo del correo</label>
            <textarea id="s_body" name="email_body_tpl" rows="5"><?= Security::e((string)($settings['email_body_tpl'] ?? '')) ?></textarea>
        </div>

        <button type="submit" class="btn btn-primary">Guardar toda la configuración</button>
    </div>
</form>

<div class="card">
    <h3>3. Cambiar mi contraseña</h3>
    <form method="post" action="/ajustes/cambiar-clave">
        <?= Security::csrfField() ?>
        <input type="hidden" name="return_to" value="/ajustes">
        <div class="grid-3">
            <div class="form-group">
                <label for="pw_cur">Contraseña actual</label>
                <input id="pw_cur" class="input" type="password" name="current_password" required>
            </div>
            <div class="form-group">
                <label for="pw_new">Nueva contraseña (mín. 10 caracteres)</label>
                <input id="pw_new" class="input" type="password" name="new_password" minlength="10" required>
            </div>
            <div class="form-group">
                <label for="pw_cfm">Confirmar nueva contraseña</label>
                <input id="pw_cfm" class="input" type="password" name="confirm_password" minlength="10" required>
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Actualizar contraseña</button>
    </form>
</div>
