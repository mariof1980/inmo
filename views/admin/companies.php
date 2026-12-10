<?php use App\Core\Security; ?>
<div class="card">
    <h3>Empresas registradas (Multi-Tenant)</h3>
    <p class="muted">Cada empresa tiene su propia configuración ARCA (certificado .crt/.key y punto de venta), su propio SMTP, clientes, PDFs y numeración 100% aislados.</p>
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Empresa / CUIT</th>
                <th>IVA / PV</th>
                <th>Entorno ARCA</th>
                <th>Certificado / SMTP</th>
                <th>Métricas</th>
                <th>Estado</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($companies as $c): ?>
                <tr>
                    <td>
                        <strong><?= Security::e((string)$c['emisor_razon_social']) ?></strong>
                        <div class="muted">CUIT: <?= Security::e((string)($c['emisor_cuit'] ?: 'Sin configurar')) ?></div>
                    </td>
                    <td>
                        <span class="badge badge-info"><?= Security::e((string)$c['emisor_condicion_iva']) ?></span>
                        <div class="muted">PV <?= str_pad((string)$c['arca_pto_vta'], 4, '0', STR_PAD_LEFT) ?></div>
                    </td>
                    <td>
                        <?php
                        $m = (string)$c['arca_mode'];
                        $mc = match ($m) { 'produccion' => 'badge-ok', 'homologacion' => 'badge-info', default => 'badge-warn' };
                        ?>
                        <span class="badge <?= $mc ?>"><?= Security::e(strtoupper($m)) ?></span>
                    </td>
                    <td style="font-size:12px">
                        Cert: <?= (!empty($c['arca_cert_path']) && !empty($c['arca_key_path'])) ? '<span class="badge badge-ok">Cargado</span>' : '<span class="badge badge-muted">Falta</span>' ?><br>
                        SMTP: <?= !empty($c['smtp_host']) ? '<span class="badge badge-ok">Configurado</span>' : '<span class="badge badge-muted">Falta</span>' ?>
                    </td>
                    <td class="muted">
                        <?= (int)$c['users_count'] ?> usuarios · <?= (int)$c['clients_count'] ?> clientes<br>
                        <?= (int)$c['invoices_month'] ?> facturas este mes
                    </td>
                    <td>
                        <span class="badge <?= (int)$c['is_active'] ? 'badge-ok' : 'badge-err' ?>">
                            <?= (int)$c['is_active'] ? 'Activa' : 'Suspendida' ?>
                        </span>
                    </td>
                    <td style="white-space:nowrap">
                        <form method="post" action="/admin/cambiar-empresa" style="display:inline">
                            <?= Security::csrfField() ?>
                            <input type="hidden" name="company_id" value="<?= (int)$c['id'] ?>">
                            <input type="hidden" name="return_to" value="/ajustes">
                            <button type="submit" class="btn btn-sm btn-primary">Operar / ARCA</button>
                        </form>
                        <button type="button" class="btn btn-sm js-edit-company"
                            data-id="<?= (int)$c['id'] ?>"
                            data-razon="<?= Security::e((string)$c['emisor_razon_social']) ?>"
                            data-cuit="<?= Security::e((string)$c['emisor_cuit']) ?>"
                            data-iva="<?= Security::e((string)$c['emisor_condicion_iva']) ?>"
                            data-domicilio="<?= Security::e((string)$c['emisor_domicilio']) ?>"
                            data-pto="<?= (int)$c['arca_pto_vta'] ?>"
                            data-mode="<?= Security::e((string)$c['arca_mode']) ?>">Editar</button>
                        <form method="post" action="/admin/empresas/estado" style="display:inline">
                            <?= Security::csrfField() ?>
                            <input type="hidden" name="company_id" value="<?= (int)$c['id'] ?>">
                            <button type="submit" class="btn btn-sm"><?= (int)$c['is_active'] ? 'Suspender' : 'Activar' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <h3 id="company-form-title">Nueva empresa</h3>
    <form id="company-form" method="post" action="/admin/empresas/guardar">
        <?= Security::csrfField() ?>
        <input type="hidden" name="id" value="">
        <div class="grid-3">
            <div class="form-group">
                <label for="ac_razon">Razón Social / Nombre (ej: DYA, Oteo)</label>
                <input id="ac_razon" class="input" type="text" name="emisor_razon_social" required maxlength="200">
            </div>
            <div class="form-group">
                <label for="ac_cuit">CUIT Emisor (11 dígitos, opcional al crear)</label>
                <input id="ac_cuit" class="input" type="text" name="emisor_cuit" maxlength="15" placeholder="30XXXXXXXXX">
            </div>
            <div class="form-group">
                <label for="ac_iva">Condición IVA</label>
                <select id="ac_iva" name="emisor_condicion_iva">
                    <option value="RI">Responsable Inscripto (A / B)</option>
                    <option value="MONOTRIBUTO">Monotributista (C)</option>
                </select>
            </div>
            <div class="form-group">
                <label for="ac_dom">Domicilio Comercial</label>
                <input id="ac_dom" class="input" type="text" name="emisor_domicilio" maxlength="255">
            </div>
            <div class="form-group">
                <label for="ac_pto">Punto de Venta Web Services</label>
                <input id="ac_pto" class="input" type="number" min="1" max="99999" name="arca_pto_vta" value="2">
            </div>
            <div class="form-group">
                <label for="ac_mode">Entorno ARCA inicial</label>
                <select id="ac_mode" name="arca_mode">
                    <option value="simulacion">Simulación (pruebas sin certificado)</option>
                    <option value="homologacion">Homologación ARCA</option>
                    <option value="produccion">Producción ARCA</option>
                </select>
            </div>
        </div>
        <div class="toolbar" style="margin-bottom:0">
            <button type="submit" class="btn btn-primary">Guardar empresa</button>
            <button type="button" id="company-form-reset" class="btn">Limpiar</button>
        </div>
    </form>
</div>
