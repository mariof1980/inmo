<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Logger;
use App\Core\Security;
use App\Services\ArcaClient;
use App\Services\ClientImporter;
use App\Services\TemplateGenerator;

final class ClientsController extends BaseController
{
    public function index(): void
    {
        $ctx = Auth::requireContext();
        $cid = (int)$ctx['company']['id'];
        $pdo = Database::pdo();
        $q = trim((string)($_GET['q'] ?? ''));
        $filter = (string)($_GET['filter'] ?? 'all');

        $where = ['c.company_id = ?'];
        $params = [$cid];
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where[] = '(c.nombre LIKE ? OR c.razon_social LIKE ? OR c.cuit LIKE ? OR c.emails LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }
        if ($filter === 'no_email') {
            $where[] = "(c.emails IS NULL OR c.emails = '')";
        }

        $sql = 'SELECT c.*, (SELECT GROUP_CONCAT(alias_raw SEPARATOR " | ") FROM client_aliases ca WHERE ca.client_id = c.id AND ca.company_id = c.company_id) AS aliases_str
                FROM clients c WHERE ' . implode(' AND ', $where) . ' ORDER BY c.nombre ASC LIMIT 500';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $clients = $stmt->fetchAll();

        $this->render('clients/index', [
            'pageTitle' => 'Clientes',
            'activeNav' => 'clients',
            'clients'   => $clients,
            'q'         => $q,
            'filter'    => $filter,
        ]);
    }

    public function showImport(): void
    {
        Auth::requireContext();
        $this->render('clients/import', [
            'pageTitle' => 'Importar Clientes',
            'activeNav' => 'clients',
            'result'    => $_SESSION['_client_import_result'] ?? null,
        ]);
        unset($_SESSION['_client_import_result']);
    }

    public function downloadTemplate(): void
    {
        Auth::requireContext();
        TemplateGenerator::outputXlsx('plantilla-clientes.xlsx', 'CONTACTOS', [
            ['NOMBRE', 'RAZON SOCIAL', 'CUIT', 'CONDICION IVA', 'DOMICILIO', 'NOMBRE DEL CONTACTO', 'CORREO', 'TELEFONO'],
            ['EMPRESA EJEMPLO', 'EMPRESA EJEMPLO S.A.', '30707629165', 'IVA_RI', 'Av. Siempreviva 123', 'Maria Gomez', 'facturacion@ejemplo.com.ar', '3624400000'],
            ['CLIENTE MONO', 'JUAN PEREZ', '20201798842', 'MONOTRIBUTO', 'San Martin 456', 'Juan Perez', 'juan@ejemplo.com', '3624411111'],
        ]);
    }

    public function import(): void
    {
        $ctx = Auth::requireContext();
        $user = $ctx['user'];
        $cid = (int)$ctx['company']['id'];
        Security::verifyCsrf();

        try {
            $ext = Security::validateUpload(
                $_FILES['excel'] ?? [],
                ['xlsx', 'csv'],
                [
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/zip',
                    'application/octet-stream',
                    'text/csv',
                    'text/plain',
                    'application/csv',
                ],
                15 * 1024 * 1024
            );

            $tmpSaved = STORAGE_PATH . '/uploads/cl_' . bin2hex(random_bytes(8)) . '.' . $ext;
            if (!move_uploaded_file((string)$_FILES['excel']['tmp_name'], $tmpSaved)) {
                throw new \RuntimeException('No se pudo mover el archivo subido.');
            }

            try {
                $sheetName = trim((string)($_POST['sheet_name'] ?? ''));
                $res = ClientImporter::import($cid, $tmpSaved, $ext, $sheetName !== '' ? $sheetName : null);
                $_SESSION['_client_import_result'] = $res;
                Logger::audit((int)$user['id'], 'clients_import', json_encode([
                    'sheet' => $res['sheet'],
                    'inserted' => $res['inserted'],
                    'updated' => $res['updated'],
                    'skipped' => $res['skipped'],
                ]), $cid);
                Security::flash(
                    'success',
                    sprintf('Importación completada (hoja "%s"): %d nuevos, %d actualizados, %d omitidos.', $res['sheet'], $res['inserted'], $res['updated'], $res['skipped'])
                );
            } finally {
                @unlink($tmpSaved);
            }
        } catch (\Throwable $e) {
            Security::flash('danger', $e->getMessage());
        }

        Security::redirect('/clientes/importar');
    }

    public function save(): void
    {
        $ctx = Auth::requireContext();
        $user = $ctx['user'];
        $cid = (int)$ctx['company']['id'];
        Security::verifyCsrf();

        $id = (int)($_POST['id'] ?? 0);
        $nombre = trim((string)($_POST['nombre'] ?? ''));
        $razon = trim((string)($_POST['razon_social'] ?? ''));
        $cuit = Security::normalizeCuit((string)($_POST['cuit'] ?? ''));
        $ivaRaw = (string)($_POST['condicion_iva'] ?? 'IVA_RI');
        $domicilio = trim((string)($_POST['domicilio_fiscal'] ?? ''));
        $contacto = trim((string)($_POST['nombre_contacto'] ?? ''));
        $emailsRaw = trim((string)($_POST['emails'] ?? ''));
        $telefono = trim((string)($_POST['telefono'] ?? ''));
        $newAlias = trim((string)($_POST['new_alias'] ?? ''));

        if ($nombre === '' || $razon === '' || !Security::isValidCuit($cuit)) {
            Security::flash('danger', 'Completá Nombre, Razón Social y un CUIT válido de 11 dígitos.');
            Security::redirect('/clientes');
        }

        $parsed = Security::parseEmails($emailsRaw);
        $emailsClean = implode(', ', $parsed['valid']);
        $ivaMap = ['IVA_RI' => 1, 'EXENTO' => 4, 'CONSUMIDOR_FINAL' => 5, 'MONOTRIBUTO' => 6, 'NO_CATEGORIZADO' => 7];
        if (!isset($ivaMap[$ivaRaw])) {
            $ivaRaw = 'IVA_RI';
        }
        $ivaId = $ivaMap[$ivaRaw];

        $pdo = Database::pdo();
        try {
            if ($id > 0) {
                $stmt = $pdo->prepare(
                    'UPDATE clients SET nombre=?, razon_social=?, cuit=?, condicion_iva=?, condicion_iva_arca_id=?, domicilio_fiscal=?, nombre_contacto=?, emails=?, telefono=?
                     WHERE id=? AND company_id=?'
                );
                $stmt->execute([$nombre, $razon, $cuit, $ivaRaw, $ivaId, $domicilio ?: null, $contacto ?: null, $emailsClean ?: null, $telefono ?: null, $id, $cid]);
                if ($stmt->rowCount() === 0) {
                    $chk = $pdo->prepare('SELECT id FROM clients WHERE id = ? AND company_id = ?');
                    $chk->execute([$id, $cid]);
                    if (!$chk->fetch()) {
                        http_response_code(403);
                        Security::flash('danger', 'Cliente no pertenece a la empresa activa.');
                        Security::redirect('/clientes');
                    }
                }
                $clientId = $id;
            } else {
                $stmt = $pdo->prepare(
                    'INSERT INTO clients (company_id, nombre, razon_social, cuit, condicion_iva, condicion_iva_arca_id, domicilio_fiscal, nombre_contacto, emails, telefono)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([$cid, $nombre, $razon, $cuit, $ivaRaw, $ivaId, $domicilio ?: null, $contacto ?: null, $emailsClean ?: null, $telefono ?: null]);
                $clientId = (int)$pdo->lastInsertId();
            }

            if ($newAlias !== '') {
                $norm = Security::normalizeAlias($newAlias);
                if ($norm !== '') {
                    $al = $pdo->prepare(
                        'INSERT INTO client_aliases (company_id, alias_normalized, alias_raw, client_id) VALUES (?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE client_id = VALUES(client_id), alias_raw = VALUES(alias_raw)'
                    );
                    $al->execute([$cid, $norm, mb_substr($newAlias, 0, 200), $clientId]);
                }
            }

            Logger::audit((int)$user['id'], 'client_saved', "client_id={$clientId}, cuit={$cuit}", $cid);
            Security::flash('success', 'Cliente guardado correctamente.');
        } catch (\Throwable $e) {
            Logger::error('Client save error: ' . $e->getMessage(), ['company_id' => $cid]);
            Security::flash('danger', 'No se pudo guardar el cliente (verificá que el CUIT no esté duplicado en esta empresa).');
        }

        Security::redirect('/clientes');
    }

    public function syncPadron(): void
    {
        $ctx = Auth::requireContext();
        $user = $ctx['user'];
        $company = $ctx['company'];
        $cid = (int)$company['id'];
        Security::verifyCsrf();

        $id = (int)($_POST['id'] ?? 0);
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM clients WHERE id = ? AND company_id = ? LIMIT 1');
        $stmt->execute([$id, $cid]);
        $client = $stmt->fetch();
        if (!$client) {
            Security::flash('danger', 'Cliente no encontrado.');
            Security::redirect('/clientes');
        }

        try {
            $arca = new ArcaClient($company);
            $info = $arca->queryPadronA5((string)$client['cuit']);
            $upd = $pdo->prepare(
                'UPDATE clients SET razon_social = COALESCE(NULLIF(?, ""), razon_social),
                 domicilio_fiscal = COALESCE(NULLIF(?, ""), domicilio_fiscal),
                 condicion_iva = ?, condicion_iva_arca_id = ?, padron_synced_at = NOW()
                 WHERE id = ? AND company_id = ?'
            );
            $upd->execute([
                $info['razon_social'],
                $info['domicilio_fiscal'],
                $info['condicion_iva'],
                $info['condicion_iva_arca_id'],
                $id,
                $cid,
            ]);
            Logger::audit((int)$user['id'], 'client_padron_sync', "client_id={$id}", $cid);
            Security::flash('success', 'Datos actualizados desde Padrón A5 de ARCA (' . $info['condicion_iva'] . ').');
        } catch (\Throwable $e) {
            Logger::error('ARCA queryPadronA5 error: ' . $e->getMessage(), [
                'company_id' => $cid,
                'client_id'  => $id,
                'type'       => get_class($e),
                'faultcode'  => $e instanceof \SoapFault ? (string)($e->faultcode ?? '') : '',
            ]);
            $msg = trim($e->getMessage());
            if ($msg === '' && $e instanceof \SoapFault) {
                $msg = trim((string)($e->faultstring ?? $e->faultcode ?? ''));
            }
            if ($msg === '') {
                $msg = 'ARCA Padrón A5 devolvió un error sin detalle. Verificá que el servicio ws_sr_padron_a5 esté autorizado en ARCA WSASS y que el CUIT exista en el padrón.';
            }
            Security::flash('danger', 'Padrón ARCA: ' . $msg);
        }

        Security::redirect('/clientes');
    }
}
