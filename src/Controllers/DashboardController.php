<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;

final class DashboardController extends BaseController
{
    public function index(): void
    {
        $ctx = Auth::requireContext();
        $company = $ctx['company'];
        $cid = (int)$company['id'];
        $pdo = Database::pdo();

        $s1 = $pdo->prepare('SELECT COUNT(*) FROM clients WHERE company_id = ?');
        $s1->execute([$cid]);
        $clientsTotal = (int)$s1->fetchColumn();

        $s2 = $pdo->prepare("SELECT COUNT(*) FROM clients WHERE company_id = ? AND (emails IS NULL OR emails = '')");
        $s2->execute([$cid]);
        $clientsNoEmail = (int)$s2->fetchColumn();

        $s3 = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(imp_total), 0) FROM invoices WHERE company_id = ? AND DATE_FORMAT(fecha_emision, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')");
        $s3->execute([$cid]);
        $mRow = $s3->fetch(\PDO::FETCH_NUM);

        $s4 = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE company_id = ? AND email_status IN ('pending', 'error')");
        $s4->execute([$cid]);
        $emailsPending = (int)$s4->fetchColumn();

        $stats = [
            'clients_total'    => $clientsTotal,
            'clients_no_email' => $clientsNoEmail,
            'invoices_month'   => (int)($mRow[0] ?? 0),
            'billed_month'     => (float)($mRow[1] ?? 0),
            'emails_pending'   => $emailsPending,
        ];

        $bStmt = $pdo->prepare(
            'SELECT b.*,
                    (SELECT COUNT(*) FROM billing_items bi WHERE bi.batch_id = b.id AND bi.company_id = b.company_id) AS total_items,
                    (SELECT COUNT(*) FROM billing_items bi WHERE bi.batch_id = b.id AND bi.company_id = b.company_id AND bi.invoice_id IS NOT NULL) AS billed_items
             FROM billing_batches b WHERE b.company_id = ? ORDER BY b.id DESC LIMIT 6'
        );
        $bStmt->execute([$cid]);
        $recentBatches = $bStmt->fetchAll();

        $iStmt = $pdo->prepare(
            'SELECT id, arca_mode, cbte_tipo, pto_vta, cbte_nro, fecha_emision, receptor_razon_social, imp_total, cae, email_status
             FROM invoices WHERE company_id = ? ORDER BY id DESC LIMIT 8'
        );
        $iStmt->execute([$cid]);
        $recentInvoices = $iStmt->fetchAll();

        $this->render('dashboard/index', [
            'pageTitle'      => 'Panel · ' . $company['emisor_razon_social'],
            'activeNav'      => 'dashboard',
            'stats'          => $stats,
            'recentBatches'  => $recentBatches,
            'recentInvoices' => $recentInvoices,
        ]);
    }
}
