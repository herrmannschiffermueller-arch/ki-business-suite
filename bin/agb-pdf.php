<?php
// Erzeugt AGB-KBS-2026.pdf und AVV-KBS-2026.pdf im Wurzelverzeichnis aus lib/Agb.php und lib/Avv.php
// (Anbieterangaben aus RECHNUNG_BETREIBER in config.php).
// Aufruf: php bin/agb-pdf.php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

foreach ([Agb::DATEI => Agb::pdf(), Avv::DATEI => Avv::pdf()] as $datei => $inhalt) {
    $ziel = KBS_WURZEL . '/' . $datei;
    file_put_contents($ziel, $inhalt);
    echo 'Geschrieben: ' . $ziel . "\n";
}
