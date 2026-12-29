<?php
// Der Weg, den der Server nach dem Hochladen geht: Die erste Anfrage ruft Db::aktualisieren() auf, das nur bei geändertem
// SCHEMA_STAND nachrüstet. Vermerkt ist der vorige Stand: Wer Spalten ergänzt, ohne SCHEMA_STAND anzuheben, fällt hier auf (Vermerk dabei nachziehen). Geprüft in einer eigenen Wegwerf-Datenbank.
$alt = KBS_TEST_DB . '_import';
$server = Db::server();
$server->exec("DROP DATABASE IF EXISTS `$alt`");
$server->exec("CREATE DATABASE `$alt` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdoAlt = Db::verbinden($alt);
Db::schemaAnlegen($pdoAlt);

$neu = [
    'kbs_aufgaben' => ['beginn_am'],
    'kbs_agent_zugaenge' => ['bestaetigt_am', 'bestaetigt_von'],
    'kbs_einkauf_eingangsrechnungen' => ['steuer', 'er_nummer'],
    'kbs_kontakte' => ['erechnung', 'leitweg_id', 'letzter_auftrag_am'],
    'kbs_organisationen' => ['mkt_pilot'],
    'kbs_mkt_kampagnen' => ['anlass', 'abgleich_am'],
    'kbs_mkt_empfaenger' => ['chance_id', 'anruf', 'anruf_am'],
    'kbs_dp_jahre' => ['ergebnis_konto'],
    'kbs_rechnungen' => ['e_stand', 'e_xml', 'e_geladen_am', 'leistung_von', 'leistung_bis', 'referenz', 'ust0_grund', 'ust0_paragraf'],
];
$pdoAlt->exec('ALTER TABLE kbs_einkauf_eingangsrechnungen DROP INDEX uq_kbs_einkauf_er_nummer');
$pdoAlt->exec('ALTER TABLE kbs_mkt_empfaenger DROP FOREIGN KEY fk_kbs_mkt_e_chance');
foreach ($neu as $tabelle => $spalten) {
    foreach ($spalten as $spalte) {
        $pdoAlt->exec("ALTER TABLE `$tabelle` DROP COLUMN `$spalte`");
    }
}
$pdoAlt->exec('DROP TABLE kbs_fibu_abschluesse, kbs_mkt_vorschlaege, kbs_mkt_werbestatus, kbs_debitoren_bewertungen');
$pdoAlt->exec("ALTER TABLE kbs_rechnungen MODIFY art ENUM('rechnung','gutschrift') NOT NULL DEFAULT 'rechnung'");
$pdoAlt->exec("ALTER TABLE kbs_aufgaben MODIFY status ENUM('offen','in_arbeit','erledigt') NOT NULL DEFAULT 'offen'");
$pdoAlt->exec("ALTER TABLE kbs_lieferanten_bewertungen MODIFY bemerkung VARCHAR(255) NOT NULL DEFAULT ''");

// Die Standdatei gehört zur lokalen Entwicklungsdatenbank (DB_HOST|DB_NAME): sichern und wieder herstellen
$datei = KBS_WURZEL . '/daten/schema-stand-' . substr(hash('sha256', DB_HOST . '|' . DB_NAME), 0, 12) . '.txt';
$vorher = is_file($datei) ? (string)file_get_contents($datei) : null;
try {
    @mkdir(dirname($datei), 0775, true);
    file_put_contents($datei, "2026-12-26-jahresabschluss\n");
    Db::aktualisieren($pdoAlt);
    $da = fn(string $t, string $s): string => (string)$pdoAlt->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' AND COLUMN_NAME = '$s'")->fetchColumn();
    foreach ($neu as $tabelle => $spalten) {
        foreach ($spalten as $spalte) {
            pruefe($da($tabelle, $spalte) !== '', "Erste Anfrage nach dem Hochladen legt $tabelle.$spalte an");
        }
    }
    pruefe(str_contains($da('kbs_rechnungen', 'art'), "'storno'"), 'Erste Anfrage nach dem Hochladen ergänzt die Belegart „storno“');
    pruefe($da('kbs_aufgaben', 'status') === "enum('offen','in_arbeit','abnahme','erledigt')", 'Erste Anfrage nach dem Hochladen ergänzt die Phase „Abnahme“');
    pruefe($da('kbs_fibu_abschluesse', 'archiv_ids') !== '', 'Erste Anfrage nach dem Hochladen legt das Protokoll der Jahresabschlüsse an');
    pruefe($da('kbs_mkt_werbestatus', 'adresse_hash') !== '' && $da('kbs_mkt_vorschlaege', 'entscheidung') !== '', 'Erste Anfrage nach dem Hochladen legt Werbestatus und Vorschläge an');
    pruefe($da('kbs_debitoren_bewertungen', 'zahlung') !== '', 'Erste Anfrage nach dem Hochladen legt die Debitorenbewertungen an');
    pruefe(str_starts_with($da('kbs_lieferanten_bewertungen', 'bemerkung'), 'text'), 'Erste Anfrage nach dem Hochladen rüstet die Bemerkung der Kreditorenbewertung auf TEXT um');
    pruefe(trim((string)file_get_contents($datei)) === Db::SCHEMA_STAND, 'Der erreichte Stand wird vermerkt');
} finally {
    $vorher !== null ? file_put_contents($datei, $vorher) : @unlink($datei);
    $server->exec("DROP DATABASE IF EXISTS `$alt`");
}
