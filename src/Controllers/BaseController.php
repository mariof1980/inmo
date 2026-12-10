<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Security;

abstract class BaseController
{
    protected function render(string $view, array $data = [], bool $useLayout = true): void
    {
        $user = Auth::user();
        $company = $user ? Auth::activeCompany() : null;
        $allCompanies = ($user && Auth::isSuperadmin($user)) ? Database::listCompanies(false) : [];
        $flashes = Security::pullFlashes();

        extract($data, EXTR_SKIP);
        $viewFile = BASE_PATH . '/views/' . $view . '.php';

        if (!$useLayout) {
            require $viewFile;
            return;
        }

        ob_start();
        require $viewFile;
        $content = (string)ob_get_clean();

        $pageTitle = (string)($data['pageTitle'] ?? 'Facturador ARCA');
        $activeNav = (string)($data['activeNav'] ?? '');
        require BASE_PATH . '/views/layout.php';
    }
}
