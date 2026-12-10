<?php
use App\Core\Security;
use App\Services\ArcaClient;
?>
<div class="card">
    <form method="get" action="/comprobantes" class="toolbar">
        <input class="input" style="max-width:250px" type="search" name="q" value="<?= Security::e($q) ?>" placeholder="Buscar por cliente, CUIT o CAE...">
        <select name="mode" style="max-width:165px">
            <option value="">Todos los modos</option>
            <option value="produccion" <?= $mode === 'produccion' ? 'selected' : '' ?>>Producción</option>
            <option value="homologacion" <?= $mode === 'homologacion' ? 'selected' : '' ?>>Homologación</option>
            <option value="simulacion" <?= $mode === 'simulacion' ? 'selected' : '' ?>>Simulación</option>
        </select>
        <select name="email_status" style="max-width:170px">
            <option value="">Todos los correos</option>
            <option value="pending" <?= $emailStatus === 'pending' ? 'selected' : '' ?>>Pendientes de envío</option>
            <option value="sent" <?= $emailStatus === 'sent' ? 'selected' : '' ?>>Enviados</option>
            <option value="error" <?= $emailStatus === 'error' ? 'selected' : '' ?>>Con error</option>
            <option value="no_email" <?= $emailStatus === 'no_email' ? 'selected' : '' ?>>Sin correo</option>
        </select>
        <button type="submit" class="btn">Filtrar</button>
        <?php if ($batch > 0): ?>
            <a class="btn" href="/comprobantes">Quitar filtro de lote #<?= (int)$batch ?></a>
        <?php endif; ?>
    </form>

    <form id="bulk-invoices-form" method="post" action="/comprobantes/zip">
        <?= Security::csrfField() ?>
        <div class="toolbar">
            <button type="submit" class="btn btn-primary" data-bulk-action="/comprobantes/zip">Descargar PDFs seleccionados (.ZIP)</button>
            <button type="submit" class="btn btn-success" data-bulk-action="/comprobantes/enviar-mail"
                data-confirm="¿Enviar por correo electrónico las facturas seleccionadas con su PDF adjunto?">
                Enviar seleccionados por Email
            </button>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    <th><input type="checkbox" data-select-all=".js-inv-check" title="Seleccionar todos"></th>
                    <th>Comprobante</th>
                    <th>Fecha</th>
                    <th>Cliente / CUIT</th>
                    <th class="text-right">Total</th>
                    <th>CAE</th>
                    <th>Estado Email</th>
                    <th>PDF</th>
                </tr>
                </thead>
                <tbody>
                <?php if (empty($invoices)): ?>
                    <tr><td colspan="8" class="muted">No hay comprobantes emitidos para los filtros seleccionados.</td></tr>
                <?php else: ?>
                    <?php foreach ($invoices as $inv):
                        $num = str_pad((string)$inv['pto_vta'], 4, '0', STR_PAD_LEFT) . '-' . str_pad((string)$inv['cbte_nro'], 8, '0', STR_PAD_LEFT);
                        $es = (string)$inv['email_status'];
                        $badge = match ($es) {
                            'sent'     => ['badge-ok', 'Enviado'],
                            'error'    => ['badge-err', 'Error'],
                            'no_email' => ['badge-muted', 'Sin correo'],
                            default    => ['badge-warn', 'Pendiente'],
                        };
                    ?>
                        <tr>
                            <td><input type="checkbox" class="js-inv-check" name="invoice_ids[]" value="<?= (int)$inv['id'] ?>"></td>
                            <td>
                                <strong><?= Security::e(ArcaClient::cbteTipoLabel((int)$inv['cbte_tipo'])) ?> <?= Security::e($num) ?></strong>
                                <div class="muted"><?= Security::e(strtoupper((string)$inv['arca_mode'])) ?></div>
                            </td>
                            <td><?= Security::e(date('d/m/Y', strtotime((string)$inv['fecha_emision']))) ?></td>
                            <td>
                                <strong><?= Security::e((string)$inv['receptor_razon_social']) ?></strong>
                                <div class="muted">CUIT <?= Security::e((string)$inv['receptor_cuit']) ?></div>
                            </td>
                            <td class="text-right"><strong>$ <?= number_format((float)$inv['imp_total'], 2, ',', '.') ?></strong></td>
                            <td>
                                <code><?= Security::e((string)$inv['cae']) ?></code>
                                <div class="muted">Vto <?= Security::e(date('d/m/Y', strtotime((string)$inv['cae_vto']))) ?></div>
                            </td>
                            <td>
                                <span class="badge <?= $badge[0] ?>"><?= $badge[1] ?></span>
                                <?php if (!empty($inv['email_recipients'])): ?>
                                    <div class="muted"><?= Security::e((string)$inv['email_recipients']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($inv['email_error'])): ?>
                                    <div style="font-size:11px;color:#b91c1c"><?= Security::e(mb_substr((string)$inv['email_error'], 0, 120)) ?></div>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap">
                                <a class="btn btn-sm" href="/comprobantes/pdf?id=<?= (int)$inv['id'] ?>" target="_blank">Ver</a>
                                <a class="btn btn-sm" href="/comprobantes/pdf?id=<?= (int)$inv['id'] ?>&dl=1">Bajar</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </form>
</div>
