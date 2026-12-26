<?php
// Erzeugt AGB-KBS-2026.pdf und AVV-KBS-2026.pdf im Wurzelverzeichnis aus lib/Agb.php und lib/Avv.php
// (Anbieterangaben aus RECHNUNG_BETREIBER in config.php).
// Aufruf: php bin/agb-pdf.php [--server]   (--server wie bei bin/cron.php: Angaben aus config.server.php)
declare(strict_types=1);
if (in_array('--server', $argv, true)) {
    putenv('KBS_KONFIG=server');
}
require __DIR__ . '/../includes/bootstrap.php';

foreach ([Agb::DATEI => Agb::pdf(), Avv::DATEI => Avv::pdf()] as $datei => $inhalt) {
    $ziel = KBS_WURZEL . '/' . $datei;
    file_put_contents($ziel, $inhalt);
    echo 'Geschrieben: ' . $ziel . "\n";
}
