<?php use App\Core\Security; ?>
<div class="card">
    <h3>Todos los usuarios del sistema</h3>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Nombre / Correo</th>
                <th>Rol</th>
                <th>Empresa asignada</th>
                <th>Estado</th>
                <th>Último acceso</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td>
                        <strong><?= Security::e((string)$u['name']) ?></strong>
                        <div class="muted"><?= Security::e((string)$u['email']) ?></div>
                    </td>
                    <td>
                        <?php
                        $r = (string)$u['role'];
                        $rc = match ($r) { 'superadmin' => 'badge-ok', 'company_admin' => 'badge-info', default => 'badge-muted' };
                        ?>
                        <span class="badge <?= $rc ?>"><?= Security::e($r) ?></span>
                    </td>
                    <td><?= $r === 'superadmin' ? '<span class="muted">Todas (Global)</span>' : Security::e((string)($u['company_name'] ?? 'Sin asignar')) ?></td>
                    <td>
                        <span class="badge <?= (int)$u['is_active'] ? 'badge-ok' : 'badge-err' ?>">
                            <?= (int)$u['is_active'] ? 'Activo' : 'Suspendido' ?>
                        </span>
                    </td>
                    <td class="muted"><?= Security::e((string)($u['last_login_at'] ?: 'Nunca')) ?></td>
                    <td style="white-space:nowrap">
                        <form method="post" action="/admin/usuarios/reset-clave" style="display:inline">
                            <?= Security::csrfField() ?>
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <button type="submit" class="btn btn-sm" data-confirm="¿Generar una nueva contraseña temporal para <?= Security::e((string)$u['email']) ?>?">Resetear clave</button>
                        </form>
                        <?php if ((int)$u['id'] !== (int)$user['id']): ?>
                            <form method="post" action="/admin/usuarios/estado" style="display:inline">
                                <?= Security::csrfField() ?>
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <button type="submit" class="btn btn-sm"><?= (int)$u['is_active'] ? 'Suspender' : 'Activar' ?></button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <h3>Crear nuevo usuario</h3>
    <form method="post" action="/admin/usuarios/guardar">
        <?= Security::csrfField() ?>
        <div class="grid-3">
            <div class="form-group">
                <label for="au_name">Nombre y Apellido</label>
                <input id="au_name" class="input" type="text" name="name" required maxlength="120">
            </div>
            <div class="form-group">
                <label for="au_email">Correo electrónico</label>
                <input id="au_email" class="input" type="email" name="email" required maxlength="180">
            </div>
            <div class="form-group">
                <label for="au_role">Rol</label>
                <select id="au_role" name="role">
                    <option value="operador">Operador (1 empresa)</option>
                    <option value="company_admin">Admin de Empresa (1 empresa + ARCA/SMTP + Usuarios)</option>
                    <option value="superadmin">Superadmin (Acceso global)</option>
                </select>
            </div>
            <div class="form-group" id="au_company_wrap">
                <label for="au_company">Empresa asignada</label>
                <select id="au_company" name="company_id">
                    <?php foreach ($companies as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= Security::e((string)$c['emisor_razon_social']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="au_pass">Contraseña inicial (opcional — vacío genera automática)</label>
                <input id="au_pass" class="input" type="password" name="password" minlength="10" placeholder="Dejar vacío para generar automáticamente">
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Crear usuario</button>
    </form>
</div>
