<?php
// Workflow „Stichwort im Posteingang“: prüft die eingeschalteten Regeln aller Organisationen und sendet die Nachrichten
// (lib/PosteingangWorkflow.php). Alle 10 Minuten per Cron aufrufen, z. B.:
//   */10 * * * * /usr/bin/php /usr/www/users/…/ki-business-suite/bin/workflow-posteingang.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../includes/bootstrap.php';

@set_time_limit(540);
$erg = PosteingangWorkflow::lauf(Db::get());
echo date('Y-m-d H:i') . " – Posteingang-Workflows: {$erg['regeln']} geprüft, {$erg['gesendet']} Nachricht(en) gesendet" . ($erg['fehler'] > 0 ? ", Fehler: {$erg['fehler']}" : '') . "\n";
exit($erg['fehler'] > 0 ? 1 : 0);
