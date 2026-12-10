<?php
use App\Core\Security;
$isMono = ($company['emisor_condicion_iva'] ?? 'RI') === 'MONOTRIBUTO';
$arcaMode = (string)($company['arca_mode'] ?? 'simulacion');
?>
<div class="card">
    <div class="toolbar" style="justify-content:space-between;margin-bottom:8px">
        <div>
            <strong>Lote #<?= (int)$batch['id'] ?></strong> ·
            Archivo: <code><?= Security::e((string)$batch['original_filename']) ?></code> ·
            Hoja: <code><?= Security::e((string)$batch['sheet_name']) ?></code>
        </div>
        <div>
            Seleccionados: <strong id="preview-selected-count">0</strong> ·
            Total estimado: <strong id="preview-total-amount">$ 0,00</strong>
        </div>
    </div>

    <form method="post" action="/facturar/lote/guardar">
        <?= Security::csrfField() ?>
        <input type="hidden" name="batch_id" value="<?= (int)$batch['id'] ?>">

        <div class="toolbar">
            <label for="pv_group" style="font-weight:600">Agrupación:</label>
            <select id="pv_group" name="grouping_mode" style="max-width:280px">
                <option value="grouped" <?= $batch['grouping_mode'] === 'grouped' ? 'selected' : '' ?>>1 factura agrupada por empresa</option>
                <option value="individual" <?= $batch['grouping_mode'] === 'individual' ? 'selected' : '' ?>>1 factura individual por fila</option>
            </select>
            <label style="display:flex;align-items:center;gap:6px;cursor:pointer">
                <input type="checkbox" name="save_aliases" value="1" checked>
                Guardar alias de empresa para futuros lotes
            </label>
            <button type="submit" class="btn btn-primary" style="margin-left:auto">Guardar cambios</button>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th><input type="checkbox" data-select-all=".js-item-check" title="Seleccionar todos"></th>
                    <th>Fila</th>
                    <th>Empresa Excel / Cliente asignado</th>
                    <th>Descripción del comprobante</th>
                    <th style="width:72px">Cant.</th>
                    <th style="width:125px">Importe ($)</th>
                    <?php if (!$isMono): ?><th style="width:82px">IVA %</th><?php endif; ?>
                    <th>Estado</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $it):
                    $iid = (int)$it['id'];
                    $alreadyBilled = !empty($it['invoice_id']);
                ?>
                    <tr class="js-preview-row">
                        <td>
                            <input type="hidden" name="item_id[]" value="<?= $iid ?>">
                            <input type="checkbox" class="js-item-check" name="selected[<?= $iid ?>]" value="1"
                                <?= !empty($it['selected']) && !$alreadyBilled ? 'checked' : '' ?>
                                <?= $alreadyBilled ? 'disabled' : '' ?>>
                        </td>
                        <td class="muted">#<?= (int)$it['row_num'] ?></td>
                        <td style="min-width:220px">
                            <div style="font-size:11px;color:#64748b;margin-bottom:3px">Excel: <strong><?= Security::e((string)$it['empresa_raw']) ?></strong></div>
                            <select class="input input-sm" name="client_id[<?= $iid ?>]" <?= $alreadyBilled ? 'disabled' : '' ?>>
                                <option value="0">-- Seleccionar cliente --</option>
                                <?php foreach ($clients as $cl): ?>
                                    <option value="<?= (int)$cl['id'] ?>" <?= (int)$it['client_id'] === (int)$cl['id'] ? 'selected' : '' ?>>
                                        <?= Security::e((string)$cl['nombre']) ?> (<?= Security::e((string)$cl['cuit']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                        <td style="min-width:250px">
                            <input class="input input-sm" type="text" name="descripcion[<?= $iid ?>]" value="<?= Security::e((string)$it['descripcion']) ?>" <?= $alreadyBilled ? 'disabled' : '' ?>>
                        </td>
                        <td>
                            <input class="input input-sm" type="number" step="0.01" min="0.01" name="cantidad[<?= $iid ?>]" value="<?= Security::e((string)$it['cantidad']) ?>" <?= $alreadyBilled ? 'disabled' : '' ?>>
                        </td>
                        <td>
                            <input class="input input-sm js-item-amount" type="number" step="0.01" min="0" name="importe_total[<?= $iid ?>]" value="<?= Security::e((string)$it['importe_total']) ?>" <?= $alreadyBilled ? 'disabled' : '' ?>>
                        </td>
                        <?php if (!$isMono): ?>
                        <td>
                            <input class="input input-sm" type="number" step="0.5" min="0" max="27" name="alicuota_iva[<?= $iid ?>]" value="<?= Security::e((string)$it['alicuota_iva']) ?>" <?= $alreadyBilled ? 'disabled' : '' ?>>
                        </td>
                        <?php else: ?>
                            <input type="hidden" name="alicuota_iva[<?= $iid ?>]" value="0">
                        <?php endif; ?>
                        <td>
                            <?php if ($alreadyBilled): ?>
                                <a class="badge badge-ok" href="/comprobantes/pdf?id=<?= (int)$it['invoice_id'] ?>" target="_blank">Facturado #<?= (int)$it['invoice_id'] ?></a>
                            <?php elseif (!empty($it['validation_warning'])): ?>
                                <span class="badge badge-warn"><?= Security::e((string)$it['validation_warning']) ?></span>
                            <?php else: ?>
                                <span class="badge badge-ok">Listo</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </form>
</div>

<div class="card">
    <h3>Emitir facturas seleccionadas (<?= Security::e(strtoupper($arcaMode)) ?>)</h3>
    <p class="muted">
        Recordá presionar <strong>"Guardar cambios"</strong> arriba si modificaste importes o clientes antes de emitir.
        Se generarán los comprobantes con CAE (o simulados según el modo activo) y sus archivos PDF con código QR listos para descargar y enviar por correo.
    </p>
    <form method="post" action="/facturar/lote/emitir" class="toolbar" style="margin-bottom:0">
        <?= Security::csrfField() ?>
        <input type="hidden" name="batch_id" value="<?= (int)$batch['id'] ?>">
        <div>
            <label for="em_fecha" style="font-size:12px;font-weight:600;display:block">Fecha de emisión</label>
            <input id="em_fecha" class="input" type="date" name="fecha_emision" value="<?= Security::e(date('Y-m-d')) ?>" required>
        </div>
        <?php if (!$isMono): ?>
        <div>
            <label for="em_pmode" style="font-size:12px;font-weight:600;display:block">Interpretación de importes (RI)</label>
            <select id="em_pmode" name="price_mode">
                <option value="final">Importe Final (IVA incluido)</option>
                <option value="neto">Importe Neto (+ IVA aparte)</option>
            </select>
        </div>
        <?php else: ?>
            <input type="hidden" name="price_mode" value="final">
        <?php endif; ?>
        <button type="submit" class="btn btn-success" style="margin-top:16px"
            data-confirm="¿Confirmás emitir las facturas seleccionadas en modo <?= Security::e(strtoupper($arcaMode)) ?>?">
            Emitir facturas y generar PDFs
        </button>
    </form>
</div>
