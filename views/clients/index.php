<?php use App\Core\Security; ?>
<div class="card">
    <div class="toolbar">
        <form method="get" action="/clientes" class="toolbar" style="margin:0;flex:1">
            <input class="input" style="max-width:300px" type="search" name="q" value="<?= Security::e($q) ?>" placeholder="Buscar por nombre, razón social, CUIT o correo...">
            <select name="filter" style="max-width:190px">
                <option value="all" <?= $filter === 'all' ? 'selected' : '' ?>>Todos los clientes</option>
                <option value="no_email" <?= $filter === 'no_email' ? 'selected' : '' ?>>Solo sin correo</option>
            </select>
            <button type="submit" class="btn">Filtrar</button>
        </form>
        <a class="btn btn-primary" href="/clientes/importar">Importar Excel (CONTACTOS)</a>
    </div>

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Nombre / Alias</th>
                <th>Razón Social</th>
                <th>CUIT</th>
                <th>IVA</th>
                <th>Correos</th>
                <th>Acciones</th>
            </tr>
            </thead>
            <tbody>
            <?php if (empty($clients)): ?>
                <tr><td colspan="6" class="muted">No hay clientes cargados aún. Usá "Importar Excel (CONTACTOS)" o creá uno abajo.</td></tr>
            <?php else: ?>
                <?php foreach ($clients as $c): ?>
                    <tr>
                        <td>
                            <strong><?= Security::e((string)$c['nombre']) ?></strong>
                            <?php if (!empty($c['aliases_str'])): ?>
                                <div class="muted">Alias: <?= Security::e(mb_substr((string)$c['aliases_str'], 0, 80)) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= Security::e((string)$c['razon_social']) ?>
                            <?php if (!empty($c['domicilio_fiscal'])): ?>
                                <div class="muted"><?= Security::e((string)$c['domicilio_fiscal']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td><code><?= Security::e((string)$c['cuit']) ?></code></td>
                        <td><span class="badge badge-info"><?= Security::e((string)$c['condicion_iva']) ?></span></td>
                        <td>
                            <?php if (!empty($c['emails'])): ?>
                                <?= Security::e((string)$c['emails']) ?>
                            <?php else: ?>
                                <span class="badge badge-warn">Sin correo</span>
                            <?php endif; ?>
                        </td>
                        <td style="white-space:nowrap">
                            <button type="button" class="btn btn-sm js-edit-client"
                                data-id="<?= (int)$c['id'] ?>"
                                data-nombre="<?= Security::e((string)$c['nombre']) ?>"
                                data-razon="<?= Security::e((string)$c['razon_social']) ?>"
                                data-cuit="<?= Security::e((string)$c['cuit']) ?>"
                                data-iva="<?= Security::e((string)$c['condicion_iva']) ?>"
                                data-domicilio="<?= Security::e((string)($c['domicilio_fiscal'] ?? '')) ?>"
                                data-contacto="<?= Security::e((string)($c['nombre_contacto'] ?? '')) ?>"
                                data-emails="<?= Security::e((string)($c['emails'] ?? '')) ?>"
                                data-telefono="<?= Security::e((string)($c['telefono'] ?? '')) ?>">Editar</button>
                            <form method="post" action="/clientes/padron" style="display:inline">
                                <?= Security::csrfField() ?>
                                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                <button type="submit" class="btn btn-sm" title="Consultar Razón Social, Domicilio e IVA en Padrón A5 de ARCA">Padrón ARCA</button>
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
    <h3 id="client-form-title">Nuevo cliente</h3>
    <form id="client-form" method="post" action="/clientes/guardar">
        <?= Security::csrfField() ?>
        <input type="hidden" name="id" value="">
        <div class="grid-3">
            <div class="form-group">
                <label for="cl_nombre">Nombre / Empresa (como figura en planilla)</label>
                <input id="cl_nombre" class="input" type="text" name="nombre" required maxlength="200">
            </div>
            <div class="form-group">
                <label for="cl_razon">Razón Social</label>
                <input id="cl_razon" class="input" type="text" name="razon_social" required maxlength="255">
            </div>
            <div class="form-group">
                <label for="cl_cuit">CUIT (11 dígitos)</label>
                <input id="cl_cuit" class="input" type="text" name="cuit" required maxlength="15" placeholder="30707629165">
            </div>
            <div class="form-group">
                <label for="cl_iva">Condición frente al IVA</label>
                <select id="cl_iva" name="condicion_iva">
                    <option value="IVA_RI">IVA Responsable Inscripto</option>
                    <option value="MONOTRIBUTO">Responsable Monotributo</option>
                    <option value="EXENTO">IVA Sujeto Exento</option>
                    <option value="CONSUMIDOR_FINAL">Consumidor Final</option>
                </select>
            </div>
            <div class="form-group">
                <label for="cl_emails">Correo(s) electrónico(s) (separados por coma)</label>
                <input id="cl_emails" class="input" type="text" name="emails" placeholder="facturacion@empresa.com, pagos@empresa.com">
            </div>
            <div class="form-group">
                <label for="cl_domicilio">Domicilio Fiscal</label>
                <input id="cl_domicilio" class="input" type="text" name="domicilio_fiscal" maxlength="255">
            </div>
            <div class="form-group">
                <label for="cl_contacto">Nombre del Contacto</label>
                <input id="cl_contacto" class="input" type="text" name="nombre_contacto" maxlength="200">
            </div>
            <div class="form-group">
                <label for="cl_telefono">Teléfono</label>
                <input id="cl_telefono" class="input" type="text" name="telefono" maxlength="120">
            </div>
            <div class="form-group">
                <label for="cl_alias">Agregar alias adicional (opcional)</label>
                <input id="cl_alias" class="input" type="text" name="new_alias" placeholder="Ej: AUTONEA">
            </div>
        </div>
        <div class="toolbar" style="margin-bottom:0">
            <button type="submit" class="btn btn-primary">Guardar cliente</button>
            <button type="button" id="client-form-reset" class="btn">Limpiar</button>
        </div>
    </form>
</div>
