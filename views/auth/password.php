<?php use App\Core\Security; ?>
<div class="card" style="max-width:520px">
    <h3>Cambiar mi contraseña</h3>
    <form method="post" action="/mi-clave">
        <?= Security::csrfField() ?>
        <div class="form-group">
            <label for="pw_cur">Contraseña actual</label>
            <input id="pw_cur" class="input" type="password" name="current_password" required autocomplete="current-password">
        </div>
        <div class="form-group">
            <label for="pw_new">Nueva contraseña (mínimo 10 caracteres)</label>
            <input id="pw_new" class="input" type="password" name="new_password" minlength="10" required autocomplete="new-password">
        </div>
        <div class="form-group">
            <label for="pw_cfm">Confirmar nueva contraseña</label>
            <input id="pw_cfm" class="input" type="password" name="confirm_password" minlength="10" required autocomplete="new-password">
        </div>
        <button type="submit" class="btn btn-primary">Actualizar contraseña</button>
    </form>
</div>
