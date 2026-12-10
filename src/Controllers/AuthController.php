<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Security;

final class AuthController extends BaseController
{
    public function showLogin(): void
    {
        if (Auth::user() !== null) {
            Security::redirect('/');
        }
        $this->render('auth/login', ['pageTitle' => 'Iniciar sesión'], false);
    }

    public function login(): void
    {
        Security::verifyCsrf();
        $email = (string)($_POST['email'] ?? '');
        $pass  = (string)($_POST['password'] ?? '');

        $res = Auth::attempt($email, $pass);
        if (!$res['ok']) {
            Security::flash('danger', $res['error'] ?? 'Credenciales inválidas.');
            Security::redirect('/login');
        }
        Security::redirect('/');
    }

    public function logout(): void
    {
        Security::verifyCsrf();
        Auth::logout();
        Security::redirect('/login');
    }

    public function showPassword(): void
    {
        Auth::requireAuth();
        $this->render('auth/password', [
            'pageTitle' => 'Cambiar mi contraseña',
            'activeNav' => 'password',
        ]);
    }

    public function changePassword(): void
    {
        $user = Auth::requireAuth();
        Security::verifyCsrf();

        $current = (string)($_POST['current_password'] ?? '');
        $newPass = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');

        $redirectTo = ($_POST['return_to'] ?? '') === '/ajustes' ? '/ajustes' : '/mi-clave';

        if (strlen($newPass) < 10) {
            Security::flash('danger', 'La nueva contraseña debe tener al menos 10 caracteres.');
            Security::redirect($redirectTo);
        }
        if ($newPass !== $confirm) {
            Security::flash('danger', 'La confirmación de contraseña no coincide.');
            Security::redirect($redirectTo);
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([(int)$user['id']]);
        $hash = (string)$stmt->fetchColumn();

        if (!password_verify($current, $hash)) {
            Security::flash('danger', 'La contraseña actual es incorrecta.');
            Security::redirect($redirectTo);
        }

        $newHash = password_hash($newPass, PASSWORD_BCRYPT, ['cost' => 12]);
        $upd = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $upd->execute([$newHash, (int)$user['id']]);

        Logger::audit((int)$user['id'], 'password_changed', 'Contraseña actualizada', $user['company_id'] ? (int)$user['company_id'] : null);
        Security::flash('success', 'Contraseña actualizada correctamente.');
        Security::redirect($redirectTo);
    }
}
