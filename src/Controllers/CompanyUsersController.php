<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Security;

/**
 * Gestión de usuarios dentro de la empresa activa (para company_admin y superadmin).
 * Nunca permite crear ni modificar superadmins ni usuarios de otras empresas.
 */
final class CompanyUsersController extends BaseController
{
    public function index(): void
    {
        Auth::requireCompanyAdmin();
        $ctx = Auth::requireContext();
        $cid = (int)$ctx['company']['id'];

        $stmt = Database::pdo()->prepare(
            "SELECT id, name, email, role, is_active, last_login_at, created_at
             FROM users
             WHERE company_id = ? AND role IN ('company_admin', 'operador')
             ORDER BY role ASC, name ASC"
        );
        $stmt->execute([$cid]);
        $users = $stmt->fetchAll();

        $this->render('users/index', [
            'pageTitle' => 'Usuarios de ' . $ctx['company']['emisor_razon_social'],
            'activeNav' => 'company_users',
            'users'     => $users,
        ]);
    }

    public function create(): void
    {
        Auth::requireCompanyAdmin();
        $ctx = Auth::requireContext();
        $actor = $ctx['user'];
        $cid = (int)$ctx['company']['id'];
        Security::verifyCsrf();

        $name = trim((string)($_POST['name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $role = ($_POST['role'] ?? 'operador') === 'company_admin' ? 'company_admin' : 'operador';
        $password = (string)($_POST['password'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Security::flash('danger', 'Completá nombre y un correo electrónico válido.');
            Security::redirect('/usuarios');
        }
        if ($password === '') {
            $password = 'Fact-' . bin2hex(random_bytes(5));
        } elseif (strlen($password) < 10) {
            Security::flash('danger', 'La contraseña debe tener al menos 10 caracteres (o dejala vacía para generar una automática).');
            Security::redirect('/usuarios');
        }

        $pdo = Database::pdo();
        try {
            $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
            $stmt = $pdo->prepare(
                'INSERT INTO users (company_id, name, email, password_hash, role, is_active) VALUES (?, ?, ?, ?, ?, 1)'
            );
            $stmt->execute([$cid, mb_substr($name, 0, 120), mb_substr($email, 0, 180), $hash, $role]);
            Logger::audit((int)$actor['id'], 'company_user_created', "email={$email}, role={$role}", $cid);
            Security::flash('success', "Usuario {$email} creado correctamente. Contraseña inicial: {$password}");
        } catch (\Throwable $e) {
            Security::flash('danger', 'No se pudo crear el usuario (verificá que el correo no exista ya en el sistema).');
        }
        Security::redirect('/usuarios');
    }

    public function toggleActive(): void
    {
        Auth::requireCompanyAdmin();
        $ctx = Auth::requireContext();
        $actor = $ctx['user'];
        $cid = (int)$ctx['company']['id'];
        Security::verifyCsrf();

        $targetId = (int)($_POST['user_id'] ?? 0);
        if ($targetId === (int)$actor['id']) {
            Security::flash('danger', 'No podés desactivar tu propia cuenta.');
            Security::redirect('/usuarios');
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            "UPDATE users SET is_active = IF(is_active = 1, 0, 1)
             WHERE id = ? AND company_id = ? AND role IN ('company_admin', 'operador')"
        );
        $stmt->execute([$targetId, $cid]);
        if ($stmt->rowCount() > 0) {
            Logger::audit((int)$actor['id'], 'company_user_toggled', "target_user_id={$targetId}", $cid);
            Security::flash('success', 'Estado del usuario actualizado.');
        } else {
            Security::flash('danger', 'Usuario no encontrado en esta empresa.');
        }
        Security::redirect('/usuarios');
    }

    public function resetPassword(): void
    {
        Auth::requireCompanyAdmin();
        $ctx = Auth::requireContext();
        $actor = $ctx['user'];
        $cid = (int)$ctx['company']['id'];
        Security::verifyCsrf();

        $targetId = (int)($_POST['user_id'] ?? 0);
        $tempPass = 'Fact-' . bin2hex(random_bytes(5));
        $hash = password_hash($tempPass, PASSWORD_BCRYPT, ['cost' => 12]);

        $stmt = Database::pdo()->prepare(
            "UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL
             WHERE id = ? AND company_id = ? AND role IN ('company_admin', 'operador')"
        );
        $stmt->execute([$hash, $targetId, $cid]);
        if ($stmt->rowCount() > 0) {
            Logger::audit((int)$actor['id'], 'company_user_password_reset', "target_user_id={$targetId}", $cid);
            Security::flash('success', "Contraseña restablecida. Nueva contraseña temporal: {$tempPass}");
        } else {
            Security::flash('danger', 'Usuario no encontrado en esta empresa.');
        }
        Security::redirect('/usuarios');
    }
}
