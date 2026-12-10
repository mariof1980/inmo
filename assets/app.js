'use strict';

document.addEventListener('DOMContentLoaded', function () {
    // Selector rápido de empresa para Superadmin
    document.querySelectorAll('.js-company-switcher').forEach(function (sel) {
        sel.addEventListener('change', function () {
            if (sel.form) sel.form.submit();
        });
    });

    // Selección masiva de checkboxes
    document.querySelectorAll('[data-select-all]').forEach(function (master) {
        master.addEventListener('change', function () {
            var target = master.getAttribute('data-select-all');
            if (!target) return;
            document.querySelectorAll(target).forEach(function (cb) {
                if (!cb.disabled) cb.checked = master.checked;
            });
            recalcPreviewTotals();
        });
    });

    // Recalcular totales en vista previa de lote
    function recalcPreviewTotals() {
        var totalEl = document.getElementById('preview-total-amount');
        var countEl = document.getElementById('preview-selected-count');
        if (!totalEl || !countEl) return;
        var sum = 0;
        var count = 0;
        document.querySelectorAll('.js-preview-row').forEach(function (tr) {
            var cb = tr.querySelector('.js-item-check');
            var amt = tr.querySelector('.js-item-amount');
            if (cb && cb.checked && amt) {
                var v = parseFloat(amt.value || '0');
                if (!isNaN(v) && v > 0) sum += v;
                count++;
            }
        });
        countEl.textContent = String(count);
        totalEl.textContent = '$ ' + sum.toLocaleString('es-AR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    document.querySelectorAll('.js-item-check, .js-item-amount').forEach(function (el) {
        el.addEventListener('input', recalcPreviewTotals);
        el.addEventListener('change', recalcPreviewTotals);
    });
    recalcPreviewTotals();

    // Confirmaciones seguras
    document.querySelectorAll('[data-confirm]').forEach(function (el) {
        el.addEventListener('click', function (ev) {
            var msg = el.getAttribute('data-confirm');
            if (msg && !window.confirm(msg)) ev.preventDefault();
        });
    });

    // Edición de cliente en /clientes
    document.querySelectorAll('.js-edit-client').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var form = document.getElementById('client-form');
            if (!form) return;
            form.querySelector('[name="id"]').value = btn.dataset.id || '';
            form.querySelector('[name="nombre"]').value = btn.dataset.nombre || '';
            form.querySelector('[name="razon_social"]').value = btn.dataset.razon || '';
            form.querySelector('[name="cuit"]').value = btn.dataset.cuit || '';
            form.querySelector('[name="condicion_iva"]').value = btn.dataset.iva || 'IVA_RI';
            form.querySelector('[name="domicilio_fiscal"]').value = btn.dataset.domicilio || '';
            form.querySelector('[name="nombre_contacto"]').value = btn.dataset.contacto || '';
            form.querySelector('[name="emails"]').value = btn.dataset.emails || '';
            form.querySelector('[name="telefono"]').value = btn.dataset.telefono || '';
            form.querySelector('[name="new_alias"]').value = '';
            var title = document.getElementById('client-form-title');
            if (title) title.textContent = 'Editar cliente: ' + (btn.dataset.nombre || '');
            form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    });

    var resetBtn = document.getElementById('client-form-reset');
    if (resetBtn) {
        resetBtn.addEventListener('click', function () {
            var form = document.getElementById('client-form');
            if (!form) return;
            form.reset();
            form.querySelector('[name="id"]').value = '';
            var title = document.getElementById('client-form-title');
            if (title) title.textContent = 'Nuevo cliente';
        });
    }

    // Edición de empresa en /admin/empresas
    document.querySelectorAll('.js-edit-company').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var form = document.getElementById('company-form');
            if (!form) return;
            form.querySelector('[name="id"]').value = btn.dataset.id || '';
            form.querySelector('[name="emisor_razon_social"]').value = btn.dataset.razon || '';
            form.querySelector('[name="emisor_cuit"]').value = btn.dataset.cuit || '';
            form.querySelector('[name="emisor_condicion_iva"]').value = btn.dataset.iva || 'RI';
            form.querySelector('[name="emisor_domicilio"]').value = btn.dataset.domicilio || '';
            form.querySelector('[name="arca_pto_vta"]').value = btn.dataset.pto || '2';
            form.querySelector('[name="arca_mode"]').value = btn.dataset.mode || 'simulacion';
            var title = document.getElementById('company-form-title');
            if (title) title.textContent = 'Editar empresa: ' + (btn.dataset.razon || '');
            form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
    });

    var compReset = document.getElementById('company-form-reset');
    if (compReset) {
        compReset.addEventListener('click', function () {
            var form = document.getElementById('company-form');
            if (!form) return;
            form.reset();
            form.querySelector('[name="id"]').value = '';
            var title = document.getElementById('company-form-title');
            if (title) title.textContent = 'Nueva empresa';
        });
    }

    // Ocultar selector de empresa cuando el rol es superadmin en /admin/usuarios
    var roleSel = document.getElementById('au_role');
    var compWrap = document.getElementById('au_company_wrap');
    if (roleSel && compWrap) {
        function syncRoleCompany() {
            compWrap.style.display = roleSel.value === 'superadmin' ? 'none' : 'block';
        }
        roleSel.addEventListener('change', syncRoleCompany);
        syncRoleCompany();
    }

    // Acciones múltiples sobre comprobantes (ZIP vs Enviar Email)
    document.querySelectorAll('[data-bulk-action]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var form = document.getElementById('bulk-invoices-form');
            if (!form) return;
            form.action = btn.getAttribute('data-bulk-action');
        });
    });
});
