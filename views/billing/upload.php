<?php use App\Core\Security; ?>
<div class="card">
    <div class="toolbar" style="justify-content:space-between">
        <h3 style="margin:0">Subir planilla de conceptos / trámites a facturar</h3>
        <a class="btn" href="/plantillas/facturacion">Descargar plantilla Excel de ejemplo</a>
    </div>
    <p class="muted">
        Subí tu archivo <code>.xlsx</code> o <code>.csv</code>. No se emitirá nada en ARCA todavía: pasarás primero a una
        <strong>vista previa editable</strong> donde podrás controlar clientes, alias e importes.
    </p>
    <form method="post" action="/facturar/subir" enctype="multipart/form-data">
        <?= Security::csrfField() ?>
        <div class="grid-3">
            <div class="form-group">
                <label for="b_excel">Archivo Excel (.xlsx o .csv)</label>
                <input id="b_excel" class="input" type="file" name="excel" accept=".xlsx,.csv" required>
            </div>
            <div class="form-group">
                <label for="b_sheet">Nombre exacto de la hoja (opcional)</label>
                <input id="b_sheet" class="input" type="text" name="sheet_name" placeholder="Ej: DIA o FACTURACION (vacío = 1ª hoja)">
            </div>
            <div class="form-group">
                <label for="b_group">Agrupación de facturas</label>
                <select id="b_group" name="grouping_mode">
                    <option value="grouped">1 factura agrupada por empresa (con detalle de ítems)</option>
                    <option value="individual">1 factura individual por cada fila del Excel</option>
                </select>
            </div>
            <div class="form-group">
                <label for="b_periodo">Etiqueta de período</label>
                <input id="b_periodo" class="input" type="text" name="periodo_label" value="<?= Security::e(date('Y-m')) ?>" required>
            </div>
            <div class="form-group">
                <label for="b_desde">Servicio Desde (ARCA)</label>
                <input id="b_desde" class="input" type="date" name="fch_serv_desde" value="<?= Security::e(date('Y-m-01')) ?>">
            </div>
            <div class="form-group">
                <label for="b_hasta">Servicio Hasta (ARCA)</label>
                <input id="b_hasta" class="input" type="date" name="fch_serv_hasta" value="<?= Security::e(date('Y-m-t')) ?>">
            </div>
            <div class="form-group">
                <label for="b_vto">Vencimiento de Pago (ARCA)</label>
                <input id="b_vto" class="input" type="date" name="fch_vto_pago" value="<?= Security::e(date('Y-m-d', strtotime('+10 days'))) ?>">
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Cargar y abrir vista previa</button>
    </form>
</div>

<div class="card">
    <h3>Lotes cargados</h3>
    <?php if (empty($batches)): ?>
        <p class="muted">Todavía no hay lotes cargados para esta empresa.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>#</th><th>Archivo</th><th>Hoja</th><th>Modo</th><th>Período</th><th>Facturados</th><th>Fecha</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($batches as $b): ?>
                    <tr>
                        <td>#<?= (int)$b['id'] ?></td>
                        <td><?= Security::e((string)$b['original_filename']) ?></td>
                        <td><code><?= Security::e((string)$b['sheet_name']) ?></code></td>
                        <td><?= $b['grouping_mode'] === 'grouped' ? 'Agrupado por empresa' : 'Individual por fila' ?></td>
                        <td><?= Security::e((string)$b['periodo_label']) ?></td>
                        <td><?= (int)$b['billed_items'] ?> / <?= (int)$b['total_items'] ?></td>
                        <td class="muted"><?= Security::e((string)$b['created_at']) ?></td>
                        <td><a class="btn btn-sm btn-primary" href="/facturar/lote?id=<?= (int)$b['id'] ?>">Ver / Editar</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
