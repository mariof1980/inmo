<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Security;

/**
 * Panel Global de Superadministrador:
 * - Alta/edición/suspensión de empresas (tenants) con su propio ARCA y SMTP
 * - Gestión global de usuarios y asignación a empresas
 * - Cambio de contexto de empresa activa
 * - Auditoría global multi-empresa
 */
final class AdminController extends BaseController
{
    public function companies(): void
    {
        Auth::requireSuperadmin();
        $pdo = Database::pdo();
        $companies = $pdo->query(
            "SELECT c.*,
                    (SELECT COUNT(*) FROM users u WHERE u.company_id = c.id) AS users_count,
                    (SELECT COUNT(*) FROM clients cl WHERE cl.company_id = c.id) AS clients_count,
                    (SELECT COUNT(*) FROM invoices i WHERE i.company_id = c.id AND DATE_FORMAT(i.fecha_emision, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')) AS invoices_month
             FROM companies c
             ORDER BY c.is_active DESC, c.id ASC"
        )->fetchAll();

        $this->render('admin/companies', [
            'pageTitle' => 'Panel Global · Empresas',
            'activeNav' => 'admin_companies',
            'companies' => $companies,
        ]);
    }

    public function saveCompany(): void
    {
        $actor = Auth::requireSuperadmin();
        Security::verifyCsrf();

        $id = (int)($_POST['id'] ?? 0);
        $razon = trim((string)($_POST['emisor_razon_social'] ?? ''));
        $cuit = Security::normalizeCuit((string)($_POST['emisor_cuit'] ?? ''));
        $condIva = ($_POST['emisor_condicion_iva'] ?? 'RI') === 'MONOTRIBUTO' ? 'MONOTRIBUTO' : 'RI';
        $dom = trim((string)($_POST['emisor_domicilio'] ?? ''));
        $ptoVta = max(1, min(99999, (int)($_POST['arca_pto_vta'] ?? 2)));
        $mode = in_array($_POST['arca_mode'] ?? 'simulacion', ['simulacion', 'homologacion', 'produccion'], true)
            ? (string)$_POST['arca_mode']
            : 'simulacion';

        if ($razon === '') {
            Security::flash('danger', 'Ingresá la Razón Social / Nombre de la empresa.');
            Security::redirect('/admin/empresas');
        }
        if ($cuit !== '' && !Security::isValidCuit($cuit)) {
            Security::flash('danger', 'El CUIT ingresado no es válido.');
            Security::redirect('/admin/empresas');
        }

        $pdo = Database::pdo();
        try {
            if ($id > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE companies SET emisor_razon_social=?, emisor_cuit=?, emisor_condicion_iva=?, emisor_domicilio=?, arca_pto_vta=?, arca_mode=? WHERE id=?'
                );
                $stmt->execute([$razon, $cuit, $condIva, $dom, $ptoVta, $mode, $id]);
                Logger::audit((int)$actor['id'], 'admin_company_updated', "company_id={$id}, razon={$razon}", $id);
                Security::flash('success', 'Empresa "' . $razon . '" actualizada.');
            } else {
                $baseSlug = strtolower(trim((string)preg_replace('/[^a-zA-Z0-9]+/', '-', $razon), '-')) ?: 'empresa';
                $slug = mb_substr($baseSlug, 0, 60) . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
                $bodyTpl = "Estimado/a {cliente},\n\nAdjuntamos la factura electrónica {tipo} N° {numero} por un importe total de $ {total}.\nCAE: {cae} (Vto: {cae_vto}).\n\nSaludos cordiales,\n{emisor}";
                $stmt = $pdo->prepare(
                    'INSERT INTO companies (slug, emisor_razon_social, emisor_cuit, emisor_condicion_iva, emisor_domicilio, arca_pto_vta, arca_mode, smtp_from_name, email_body_tpl, is_active)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
                );
                $stmt->execute([$slug, $razon, $cuit, $condIva, $dom, $ptoVta, $mode, 'Facturación ' . mb_substr($razon, 0, 120), $bodyTpl]);
                $newId = (int)$pdo->lastInsertId();
                Logger::audit((int)$actor['id'], 'admin_company_created', "company_id={$newId}, razon={$razon}", $newId);
                Security::flash('success', 'Empresa "' . $razon . '" creada correctamente. Ya podés operar en ella y cargar sus certificados ARCA y SMTP.');
            }
        } catch (\Throwable $e) {
            Logger::error('Save company error: ' . $e->getMessage());
            Security::flash('danger', 'No se pudo guardar la empresa.');
        }
        Security::redirect('/admin/empresas');
    }

    public function toggleCompany(): void
    {
        $actor = Auth::requireSuperadmin();
        Security::verifyCsrf();
        $id = (int)($_POST['company_id'] ?? 0);
        if ($id <= 0) {
            Security::redirect('/admin/empresas');
        }
        $stmt = Database::pdo()->prepare('UPDATE companies SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?');
        $stmt->execute([$id]);
        Logger::audit((int)$actor['id'], 'admin_company_toggled', "company_id={$id}", $id);
        Security::flash('success', 'Estado de la empresa actualizado.');
        Security::redirect('/admin/empresas');
    }

    public function switchCompany(): void
    {
        Auth::requireSuperadmin();
        Security::verifyCsrf();
        $cid = (int)($_POST['company_id'] ?? 0);
        $returnTo = (string)($_POST['return_to'] ?? '/');
        if (!str_starts_with($returnTo, '/') || str_starts_with($returnTo, '//')) {
            $returnTo = '/';
        }
        if (Auth::switchCompany($cid)) {
            Security::flash('success', 'Cambiaste de empresa activa.');
        } else {
            Security::flash('danger', 'Empresa no encontrada.');
        }
        Security::redirect($returnTo);
    }

    public function users(): void
    {
        Auth::requireSuperadmin();
        $pdo = Database::pdo();
        $users = $pdo->query(
            'SELECT u.id, u.company_id, u.name, u.email, u.role, u.is_active, u.last_login_at, u.created_at,
                    c.emisor_razon_social AS company_name
             FROM users u
             LEFT JOIN companies c ON c.id = u.company_id
             ORDER BY u.role ASC, c.emisor_razon_social ASC, u.name ASC'
        )->fetchAll();

        $companies = Database::listCompanies(false);

        $this->render('admin/users', [
            'pageTitle' => 'Panel Global · Usuarios',
            'activeNav' => 'admin_users',
            'users'     => $users,
            'companies' => $companies,
        ]);
    }

    public function saveUser(): void
    {
        $actor = Auth::requireSuperadmin();
        Security::verifyCsrf();

        $name = trim((string)($_POST['name'] ?? ''));
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $role = in_array($_POST['role'] ?? 'operador', ['superadmin', 'company_admin', 'operador'], true)
            ? (string)$_POST['role']
            : 'operador';
        $companyId = $role === 'superadmin' ? null : (int)($_POST['company_id'] ?? 0);
        $password = (string)($_POST['password'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Security::flash('danger', 'Completá nombre y correo electrónico válido.');
            Security::redirect('/admin/usuarios');
        }
        if ($role !== 'superadmin' && (!$companyId || !Database::getCompany($companyId))) {
            Security::flash('danger', 'Seleccioná una empresa válida para este usuario.');
            Security::redirect('/admin/usuarios');
        }
        if ($password === '') {
            $password = 'Fact-' . bin2hex(random_bytes(5));
        } elseif (strlen($password) < 10) {
            Security::flash('danger', 'La contraseña debe tener al menos 10 caracteres (o dejala vacía para generar una automática).');
            Security::redirect('/admin/usuarios');
        }

        try {
            $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
            $stmt = Database::pdo()->prepare(
                'INSERT INTO users (company_id, name, email, password_hash, role, is_active) VALUES (?, ?, ?, ?, ?, 1)'
            );
            $stmt->execute([$companyId, mb_substr($name, 0, 120), mb_substr($email, 0, 180), $hash, $role]);
            Logger::audit((int)$actor['id'], 'admin_user_created', "email={$email}, role={$role}", $companyId);
            Security::flash('success', "Usuario {$email} ({$role}) creado. Contraseña inicial: {$password}");
        } catch (\Throwable $e) {
            Security::flash('danger', 'No se pudo crear el usuario (verificá que el correo no esté registrado).');
        }
        Security::redirect('/admin/usuarios');
    }

    public function toggleUser(): void
    {
        $actor = Auth::requireSuperadmin();
        Security::verifyCsrf();
        $uid = (int)($_POST['user_id'] ?? 0);
        if ($uid === (int)$actor['id']) {
            Security::flash('danger', 'No podés desactivar tu propia cuenta.');
            Security::redirect('/admin/usuarios');
        }
        Database::pdo()->prepare('UPDATE users SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?')->execute([$uid]);
        Logger::audit((int)$actor['id'], 'admin_user_toggled', "target_user_id={$uid}");
        Security::flash('success', 'Estado de usuario actualizado.');
        Security::redirect('/admin/usuarios');
    }

    public function resetUserPassword(): void
    {
        $actor = Auth::requireSuperadmin();
        Security::verifyCsrf();
        $uid = (int)($_POST['user_id'] ?? 0);
        $tempPass = 'Fact-' . bin2hex(random_bytes(5));
        $hash = password_hash($tempPass, PASSWORD_BCRYPT, ['cost' => 12]);
        Database::pdo()->prepare('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?')->execute([$hash, $uid]);
        Logger::audit((int)$actor['id'], 'admin_user_password_reset', "target_user_id={$uid}");
        Security::flash('success', "Contraseña restablecida. Nueva contraseña temporal: {$tempPass}");
        Security::redirect('/admin/usuarios');
    }

    public function audit(): void
    {
        Auth::requireSuperadmin();
        $cid = (int)($_GET['company_id'] ?? 0);
        $pdo = Database::pdo();
        $where = $cid > 0 ? 'WHERE a.company_id = ?' : '';
        $stmt = $pdo->prepare(
            "SELECT a.*, u.email AS user_email, c.emisor_razon_social AS company_name
             FROM audit_logs a
             LEFT JOIN users u ON u.id = a.user_id
             LEFT JOIN companies c ON c.id = a.company_id
             {$where}
             ORDER BY a.id DESC LIMIT 200"
        );
        $stmt->execute($cid > 0 ? [$cid] : []);
        $logs = $stmt->fetchAll();

        $this->render('admin/audit', [
            'pageTitle' => 'Panel Global · Auditoría',
            'activeNav' => 'admin_audit',
            'logs'      => $logs,
            'companies' => Database::listCompanies(false),
            'filterCid' => $cid,
        ]);
    }
}
