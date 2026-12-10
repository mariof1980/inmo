<?php
use App\Core\Auth;
use App\Core\Security;
use App\Services\ArcaClient;
?>
<div class="grid-4">
    <div class="kpi">
        <div class="label">Clientes cargados</div>
        <div class="val"><?= (int)$stats['clients_total'] ?></div>
        <div class="muted"><?= (int)$stats['clients_no_email'] ?> sin correo</div>
    </div>
    <div class="kpi">
        <div class="label">Facturas del mes</div>
        <div class="val"><?= (int)$stats['invoices_month'] ?></div>
        <div class="muted">Punto de venta <?= str_pad((string)($company['arca_pto_vta'] ?? 2), 4, '0', STR_PAD_LEFT) ?></div>
    </div>
    <div class="kpi">
        <div class="label">Facturado este mes</div>
        <div class="val">$ <?= number_format((float)$stats['billed_month'], 2, ',', '.') ?></div>
        <div class="muted">Condición: <?= Security::e((string)($company['emisor_condicion_iva'] ?? 'RI')) ?></div>
    </div>
    <div class="kpi">
        <div class="label">Correos pendientes / error</div>
        <div class="val"><?= (int)$stats['emails_pending'] ?></div>
        <div class="muted"><a href="/comprobantes?email_status=pending">Ver pendientes</a></div>
    </div>
</div>

<div class="card">
    <h3>Flujo rápido — <?= Security::e((string)$company['emisor_razon_social']) ?></h3>
    <div class="toolbar">
        <a class="btn btn-primary" href="/clientes/importar">1. Subir Excel de Clientes</a>
        <a class="btn btn-primary" href="/facturar">2. Subir Excel a Facturar</a>
        <a class="btn btn-success" href="/comprobantes">3. Descargar PDFs / ZIP y Enviar Mails</a>
        <?php if (Auth::isCompanyAdmin($user)): ?>
            <a class="btn" href="/ajustes">4. Configurar ARCA y SMTP</a>
        <?php endif; ?>
        <?php if (Auth::isSuperadmin($user)): ?>
            <a class="btn" href="/admin/empresas">Administrar Empresas</a>
        <?php endif; ?>
    </div>
</div>

<div class="grid-2">
    <div class="card">
        <h3>Últimos lotes cargados</h3>
        <?php if (empty($recentBatches)): ?>
            <p class="muted">Todavía no subiste ninguna planilla a facturar para esta empresa.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>#</th><th>Archivo / Hoja</th><th>Avance</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($recentBatches as $b): ?>
                        <tr>
                            <td>#<?= (int)$b['id'] ?></td>
                            <td>
                                <strong><?= Security::e((string)$b['original_filename']) ?></strong><br>
                                <span class="muted"><?= Security::e((string)$b['sheet_name']) ?> · <?= Security::e((string)$b['periodo_label']) ?></span>
                            </td>
                            <td><?= (int)$b['billed_items'] ?> / <?= (int)$b['total_items'] ?></td>
                            <td><a class="btn btn-sm" href="/facturar/lote?id=<?= (int)$b['id'] ?>">Abrir</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <h3>Últimos comprobantes emitidos</h3>
        <?php if (empty($recentInvoices)): ?>
            <p class="muted">Todavía no hay comprobantes emitidos para esta empresa.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Comprobante</th><th>Cliente</th><th class="text-right">Total</th><th>Mail</th></tr></thead>
                    <tbody>
                    <?php foreach ($recentInvoices as $inv): ?>
                        <tr>
                            <td>
                                <a href="/comprobantes/pdf?id=<?= (int)$inv['id'] ?>" target="_blank">
                                    <?= Security::e(ArcaClient::cbteTipoLabel((int)$inv['cbte_tipo'])) ?>
                                    <?= str_pad((string)$inv['pto_vta'], 4, '0', STR_PAD_LEFT) ?>-<?= str_pad((string)$inv['cbte_nro'], 8, '0', STR_PAD_LEFT) ?>
                                </a>
                            </td>
                            <td><?= Security::e((string)$inv['receptor_razon_social']) ?></td>
                            <td class="text-right">$ <?= number_format((float)$inv['imp_total'], 2, ',', '.') ?></td>
                            <td>
                                <?php
                                $es = (string)$inv['email_status'];
                                $cls = match ($es) { 'sent' => 'badge-ok', 'error' => 'badge-err', 'no_email' => 'badge-muted', default => 'badge-warn' };
                                ?>
                                <span class="badge <?= $cls ?>"><?= Security::e($es) ?></span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
