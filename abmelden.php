<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

if (istPost()) {
    csrfPruefen();
    $orgId = (int)($_SESSION['org_id'] ?? 0);
    $benutzerId = (int)($_SESSION['benutzer_id'] ?? 0);
    Auth::abmelden();
    Datensicherung::nachAbmeldung($orgId, $benutzerId);
    sitzungStarten();
}
umleiten('anmelden.php');
