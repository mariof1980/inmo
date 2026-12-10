<?php
declare(strict_types=1);

namespace App\Core;

final class Auth
{
    private const MAX_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;

    public static function user(): ?array
    {
        if (empty($_SESSION['user_id'])) {
            return null;
        }
        static $cached = null;
        if ($cached !== null && (int)$cached['id'] === (int)$_SESSION['user_id']) {
            return $cached;
        }
        $stmt = Database::pdo()->prepare(
            'SELECT id, company_id, name, email, role, is_active FROM users WHERE id = ? AND is_active = 1 LIMIT 1'
        );
        $stmt->execute([(int)$_SESSION['user_id']]);
        $row = $stmt->fetch();
        if (!$row) {
            self::logout();
            return null;
        }
        $cached = $row;
        return $cached;
    }

    public static function isSuperadmin(?array $u = null): bool
    {
        $u = $u ?? self::user();
        return $u !== null && ($u['role'] ?? '') === 'superadmin';
    }

    public static function isCompanyAdmin(?array $u = null): bool
    {
        $u = $u ?? self::user();
        return $u !== null && in_array((string)($u['role'] ?? ''), ['superadmin', 'company_admin'], true);
    }

    public static function requireAuth(): array
    {
        $u = self::user();
        if ($u === null) {
            Security::redirect('/login');
        }
        return $u;
    }

    public static function requireSuperadmin(): array
    {
        $u = self::requireAuth();
        if ($u['role'] !== 'superadmin') {
            http_response_code(403);
            Security::flash('danger', 'Solo el Superadministrador puede acceder al panel global.');
            Security::redirect('/');
        }
        return $u;
    }

    public static function requireCompanyAdmin(): array
    {
        $u = self::requireAuth();
        if (!in_array($u['role'], ['superadmin', 'company_admin'], true)) {
            http_response_code(403);
            Security::flash('danger', 'No tenés permisos de administración para esta sección.');
            Security::redirect('/');
        }
        return $u;
    }

    /**
     * Resuelve la empresa activa del usuario actual con aislamiento estricto:
     * - Usuarios comunes (company_admin / operador): SIEMPRE forzados a su propio company_id activo.
     * - Superadmin: usa $_SESSION['active_company_id'] o la primera empresa disponible.
     */
    public static function activeCompany(): ?array
    {
        $u = self::user();
        if ($u === null) {
            return null;
        }

        if ($u['role'] !== 'superadmin') {
            $cid = (int)($u['company_id'] ?? 0);
            if ($cid <= 0) {
                self::logout();
                return null;
            }
            $comp = Database::getCompany($cid);
            if (!$comp || !(int)$comp['is_active']) {
                self::logout();
                Security::flash('danger', 'Tu empresa está suspendida o inactiva. Contactá al administrador.');
                Security::redirect('/login');
            }
            return $comp;
        }

        $sessCid = (int)($_SESSION['active_company_id'] ?? 0);
        if ($sessCid > 0) {
            $comp = Database::getCompany($sessCid);
            if ($comp) {
                return $comp;
            }
        }

        $all = Database::listCompanies(true);
        if (empty($all)) {
            $all = Database::listCompanies(false);
        }
        if (!empty($all)) {
            $_SESSION['active_company_id'] = (int)$all[0]['id'];
            return $all[0];
        }
        return null;
    }

    /** @return array{user: array, company: array} */
    public static function requireContext(): array
    {
        $u = self::requireAuth();
        $c = self::activeCompany();
        if ($c === null) {
            if ($u['role'] === 'superadmin') {
                Security::flash('warning', 'Creá una empresa primero para comenzar a operar.');
                Security::redirect('/admin/empresas');
            }
            self::logout();
            Security::redirect('/login');
        }
        return ['user' => $u, 'company' => $c];
    }

    public static function switchCompany(int $companyId): bool
    {
        $u = self::requireSuperadmin();
        $comp = Database::getCompany($companyId);
        if (!$comp) {
            return false;
        }
        $_SESSION['active_company_id'] = (int)$comp['id'];
        Logger::audit((int)$u['id'], 'switch_company', 'Contexto cambiado a ' . $comp['emisor_razon_social'], (int)$comp['id']);
        return true;
    }

    /** @return array{ok: bool, error?: string} */
    public static function attempt(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            return ['ok' => false, 'error' => 'Credenciales inválidas.'];
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !(int)$user['is_active']) {
            return ['ok' => false, 'error' => 'Credenciales inválidas.'];
        }

        if (!empty($user['locked_until']) && strtotime((string)$user['locked_until']) > time()) {
            return ['ok' => false, 'error' => 'Cuenta temporalmente bloqueada por múltiples intentos fallidos. Intentá en unos minutos.'];
        }

        if (!password_verify($password, (string)$user['password_hash'])) {
            $attempts = (int)$user['failed_attempts'] + 1;
            $lockedUntil = $attempts >= self::MAX_ATTEMPTS
                ? date('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60)
                : null;
            $upd = $pdo->prepare('UPDATE users SET failed_attempts = ?, locked_until = ? WHERE id = ?');
            $upd->execute([$attempts, $lockedUntil, (int)$user['id']]);
            Logger::audit((int)$user['id'], 'login_failed', 'Intento fallido #' . $attempts, $user['company_id'] ? (int)$user['company_id'] : null);
            return ['ok' => false, 'error' => 'Credenciales inválidas.'];
        }

        // Si no es superadmin, verificar que su empresa esté activa
        if ($user['role'] !== 'superadmin') {
            $comp = $user['company_id'] ? Database::getCompany((int)$user['company_id']) : null;
            if (!$comp || !(int)$comp['is_active']) {
                return ['ok' => false, 'error' => 'Tu empresa se encuentra suspendida o sin asignar. Contactá al administrador.'];
            }
        }

        $upd = $pdo->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?');
        $upd->execute([(int)$user['id']]);

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        if ($user['role'] !== 'superadmin') {
            $_SESSION['active_company_id'] = (int)$user['company_id'];
        }

        Logger::audit((int)$user['id'], 'login_success', 'Inicio de sesión exitoso', $user['company_id'] ? (int)$user['company_id'] : null);
        return ['ok' => true];
    }

    public static function logout(): void
    {
        $uid = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $cid = isset($_SESSION['active_company_id']) ? (int)$_SESSION['active_company_id'] : null;
        if ($uid) {
            Logger::audit($uid, 'logout', 'Cierre de sesión', $cid);
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool)$params['secure'], (bool)$params['httponly']);
        }
        session_destroy();
    }
}
