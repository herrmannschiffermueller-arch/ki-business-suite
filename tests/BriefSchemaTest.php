<?php
// Geschäftsbrief: Tabellen, Spalten und Einordnung in die Datensicherung
$pdo = Db::get();
$spalten = function (string $tabelle) use ($pdo): array {
    $s = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
    $s->execute([$tabelle]);
    return $s->fetchAll(PDO::FETCH_COLUMN);
};
foreach ([
    'kbs_briefe' => ['id', 'org_id', 'benutzer_id', 'kontakt_id', 'datum', 'status', 'daten', 'archiv_id', 'erstellt_am', 'geaendert_am'],
    'kbs_brief_versand' => ['id', 'org_id', 'brief_id', 'weg', 'versendet_am', 'datei', 'sha256', 'benutzer_id', 'erstellt_am',
        'status', 'test', 'extern_id', 'extern_status', 'sendung', 'optionen', 'seiten', 'preis', 'waehrung', 'schluessel', 'geprueft_am'],
    'kbs_brief_vorlagen' => ['org_id', 'vorlage', 'geaendert_am'],
    'kbs_brief_papier' => ['id', 'org_id', 'datei', 'erstellt_am'],
] as $tabelle => $erwartet) {
    pruefe($spalten($tabelle) === $erwartet, "Spalten von $tabelle");
    pruefe(in_array($tabelle, Datensicherung::SICHERN, true), "$tabelle wird gesichert");
}
pruefe(in_array('unterschrift', $spalten('kbs_benutzer'), true), 'Spalte kbs_benutzer.unterschrift');
pruefe(in_array('brief_online', $spalten('kbs_benutzer'), true), 'Spalte kbs_benutzer.brief_online');
pruefe(Db::SCHEMA_STAND === '2026-12-29-ueberweisungen-3', 'Schema-Stand angehoben');
