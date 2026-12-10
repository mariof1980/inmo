<?php use App\Core\Security; ?>
<div class="card">
    <form method="get" action="/admin/auditoria" class="toolbar">
        <label for="aud_comp" style="font-weight:600">Filtrar por empresa:</label>
        <select id="aud_comp" name="company_id" style="max-width:260px">
            <option value="0">Todas las empresas</option>
            <?php foreach ($companies as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= $filterCid === (int)$c['id'] ? 'selected' : '' ?>>
                    <?= Security::e((string)$c['emisor_razon_social']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn">Filtrar</button>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Fecha</th>
                <th>Empresa</th>
                <th>Usuario</th>
                <th>Acción</th>
                <th>Detalle</th>
                <th>IP</th>
            </tr>
            </thead>
            <tbody>
            <?php if (empty($logs)): ?>
                <tr><td colspan="6" class="muted">Sin registros de auditoría.</td></tr>
            <?php else: ?>
                <?php foreach ($logs as $l): ?>
                    <tr>
                        <td class="muted" style="white-space:nowrap"><?= Security::e((string)$l['created_at']) ?></td>
                        <td><?= Security::e((string)($l['company_name'] ?: 'Global')) ?></td>
                        <td><?= Security::e((string)($l['user_email'] ?: '-')) ?></td>
                        <td><code><?= Security::e((string)$l['action']) ?></code></td>
                        <td style="font-size:12px"><?= Security::e((string)$l['details']) ?></td>
                        <td class="muted"><?= Security::e((string)$l['ip_address']) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
