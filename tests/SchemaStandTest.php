<?php
// Der Weg, den der Server nach dem Hochladen geht: Die erste Anfrage ruft Db::aktualisieren() auf, das nur bei geändertem
// SCHEMA_STAND nachrüstet. Geprüft mit einer Datenbank im Stand vor der E-Rechnung in einer eigenen Wegwerf-Datenbank.
$alt = KBS_TEST_DB . '_import';
$server = Db::server();
$server->exec("DROP DATABASE IF EXISTS `$alt`");
$server->exec("CREATE DATABASE `$alt` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdoAlt = Db::verbinden($alt);
Db::schemaAnlegen($pdoAlt);

$neu = [
    'kbs_einkauf_eingangsrechnungen' => ['steuer'],
    'kbs_kontakte' => ['erechnung', 'leitweg_id'],
    'kbs_rechnungen' => ['e_stand', 'e_xml', 'e_geladen_am', 'leistung_von', 'leistung_bis', 'referenz', 'ust0_grund', 'ust0_paragraf'],
];
foreach ($neu as $tabelle => $spalten) {
    foreach ($spalten as $spalte) {
        $pdoAlt->exec("ALTER TABLE `$tabelle` DROP COLUMN `$spalte`");
    }
}
$pdoAlt->exec("ALTER TABLE kbs_rechnungen MODIFY art ENUM('rechnung','gutschrift') NOT NULL DEFAULT 'rechnung'");

// Die Standdatei gehört zur lokalen Entwicklungsdatenbank (DB_HOST|DB_NAME): sichern und wieder herstellen
$datei = KBS_WURZEL . '/daten/schema-stand-' . substr(hash('sha256', DB_HOST . '|' . DB_NAME), 0, 12) . '.txt';
$vorher = is_file($datei) ? (string)file_get_contents($datei) : null;
try {
    @mkdir(dirname($datei), 0775, true);
    file_put_contents($datei, "2026-12-21-tabellen\n");
    Db::aktualisieren($pdoAlt);
    $da = fn(string $t, string $s): string => (string)$pdoAlt->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' AND COLUMN_NAME = '$s'")->fetchColumn();
    foreach ($neu as $tabelle => $spalten) {
        foreach ($spalten as $spalte) {
            pruefe($da($tabelle, $spalte) !== '', "Erste Anfrage nach dem Hochladen legt $tabelle.$spalte an");
        }
    }
    pruefe(str_contains($da('kbs_rechnungen', 'art'), "'storno'"), 'Erste Anfrage nach dem Hochladen ergänzt die Belegart „storno“');
    pruefe(trim((string)file_get_contents($datei)) === Db::SCHEMA_STAND, 'Der erreichte Stand wird vermerkt');
} finally {
    $vorher !== null ? file_put_contents($datei, $vorher) : @unlink($datei);
    $server->exec("DROP DATABASE IF EXISTS `$alt`");
}
