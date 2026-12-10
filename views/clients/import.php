<?php use App\Core\Security; ?>
<div class="card">
    <div class="toolbar" style="justify-content:space-between">
        <h3 style="margin:0">Importar clientes desde Excel (.xlsx) o CSV</h3>
        <a class="btn" href="/plantillas/clientes">Descargar plantilla Excel de ejemplo</a>
    </div>
    <p class="muted">
        Detecta automáticamente encabezados estándar (<code>NOMBRE</code>, <code>RAZON SOCIAL</code>, <code>CUIT</code>, <code>CONDICION IVA</code>, <code>CORREO</code>, <code>TELEFONO</code>) y la hoja <code>CONTACTOS</code>.
        Valida CUIT por módulo 11, limpia múltiples correos por celda y repara columnas invertidas entre contacto y correo.
    </p>
    <form method="post" action="/clientes/importar" enctype="multipart/form-data">
        <?= Security::csrfField() ?>
        <div class="grid-2">
            <div class="form-group">
                <label for="cl_excel">Archivo Excel (.xlsx o .csv, máx. 15 MB)</label>
                <input id="cl_excel" class="input" type="file" name="excel" accept=".xlsx,.csv" required>
            </div>
            <div class="form-group">
                <label for="cl_sheet">Nombre de hoja (opcional — por defecto busca "CONTACTOS")</label>
                <input id="cl_sheet" class="input" type="text" name="sheet_name" placeholder="CONTACTOS">
            </div>
        </div>
        <button type="submit" class="btn btn-primary">Importar clientes</button>
        <a class="btn" href="/clientes">Volver a clientes</a>
    </form>
</div>

<?php if (!empty($result)): ?>
<div class="card">
    <h3>Resultado de importación — Hoja "<?= Security::e((string)$result['sheet']) ?>"</h3>
    <div class="grid-3">
        <div class="kpi"><div class="label">Nuevos</div><div class="val"><?= (int)$result['inserted'] ?></div></div>
        <div class="kpi"><div class="label">Actualizados</div><div class="val"><?= (int)$result['updated'] ?></div></div>
        <div class="kpi"><div class="label">Omitidos</div><div class="val"><?= (int)$result['skipped'] ?></div></div>
    </div>
    <?php if (!empty($result['warnings'])): ?>
        <h4>Observaciones detectadas (<?= count($result['warnings']) ?>)</h4>
        <ul style="max-height:280px;overflow:auto;font-size:12px;color:#475569">
            <?php foreach ($result['warnings'] as $w): ?>
                <li><?= Security::e((string)$w) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
<?php endif; ?>
