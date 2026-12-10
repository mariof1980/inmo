<?php use App\Core\Security; ?>
<div class="card">
    <h3>Usuarios de <?= Security::e((string)$company['emisor_razon_social']) ?></h3>
    <p class="muted">Los usuarios creados aquí solo tienen acceso a esta empresa.</p>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Nombre</th>
                <th>Correo</th>
                <th>Rol</th>
                <th>Estado</th>
                <th>Último acceso</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php if (empty($users)): ?>
                <tr><td colspan="6" class="muted">No hay usuarios asignados todavía a esta empresa.</td></tr>
            <?php else: ?>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td><strong><?= Security::e((string)$u['name']) ?></strong></td>
                        <td><?= Security::e((string)$u['email']) ?></td>
                        <td>
                            <span class="badge <?= $u['role'] === 'company_admin' ? 'badge-info' : 'badge-muted' ?>">
                                <?= $u['role'] === 'company_admin' ? 'Admin Empresa' : 'Operador' ?>
                            </span>
                        </td>
                        <td>
                            <span class="badge <?= (int)$u['is_active'] ? 'badge-ok' : 'badge-err' ?>">
                                <?= (int)$u['is_active'] ? 'Activo' : 'Suspendido' ?>
                            </span>
                        </td>
                        <td class="muted"><?= Security::e((string)($u['last_login_at'] ?: 'Nunca')) ?></td>
                        <td style="white-space:nowrap">
                            <form method="post" action="/usuarios/reset-clave" style="display:inline">
                                <?= Security::csrfField() ?>
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <button type="submit" class="btn btn-sm" data-confirm="¿Generar una nueva contraseña temporal para <?= Security::e((string)$u['email']) ?>?">Resetear clave</button>
                            </form>
                            <form method="post" action="/usuarios/estado" style="display:inline">
                                <?= Security::csrfField() ?>
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <button type="submit" class="btn btn-sm"><?= (int)$u['is_active'] ? 'Suspender' : 'Activar' ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <h3>Crear usuario en <?= Security::e((string)$company['emisor_razon_social']) ?></h3>
    <form method="post" action="/usuarios/crear">
        <?= Security::csrfField() ?>
        <div class="grid-2">
            <div class="form-group">
                <label for="cu_name">Nombre y Apellido</label>
                <input id="cu_name" class="input" type="text" name="name" required maxlength="120">
            </div>
            <div class="form-group">
                <label for="cu_email">Correo electrónico</label>
                <input id="cu_email" class="input" type="email" name="email" required maxlength="180">
            </div>
            <div class="form-group">
                <label for="cu_role">Rol dentro de la empresa</label>
                <select id="cu_role" name="role">
                    <option value="operador">Operador (Clientes, Excels, Facturar, PDFs y Envíos)</option>
                    <option value="company_admin">Admin Empresa (incluye Ajustes ARCA/SMTP y Usuarios)</option>
                </select>
            </div>
            <div class="form-group">
                <label for="cu_pass">Contraseña inicial (opcional — vacío genera una segura automática)</label>
                <input id="cu_pass" class="input" type="password" name="password" minlength="10" placeholder="Dejar vacío para generar automáticamente">
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Crear usuario</button>
    </form>
</div>
