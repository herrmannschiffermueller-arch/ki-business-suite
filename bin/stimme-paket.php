<?php
// Baut das Paket der Vorlese-Stimme für das GitHub-Release „stimme-1“: daten/stimme.zip aus assets/stimme/.
// Aufruf: php -d extension=zip bin/stimme-paket.php – die ausgegebene Prüfsumme gehört als KBS_STIMME_SHA256
// in installiere_kbs_neu.php. Jeder neue Bau ergibt eine andere Summe: genau die gebaute Datei veröffentlichen.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$wurzel = dirname(__DIR__);
$ziel = $wurzel . '/daten/stimme.zip';
$dateien = glob($wurzel . '/assets/stimme/*') ?: [];
if (count($dateien) < 7) {
    exit("assets/stimme ist unvollständig – zuerst „npm run stimme“ ausführen.\n");
}
if (!is_dir(dirname($ziel))) {
    mkdir(dirname($ziel), 0775, true);
}
$zip = new ZipArchive();
if ($zip->open($ziel, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    exit("Das Paket lässt sich nicht anlegen.\n");
}
foreach ($dateien as $datei) {
    $zip->addFile($datei, 'assets/stimme/' . basename($datei));
}
$zip->close();
echo $ziel . "\n" . round(filesize($ziel) / 1048576, 1) . " MB\nSHA-256 " . hash_file('sha256', $ziel) . "\n";
