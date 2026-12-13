<?php
// Kündigung: Fristen nach AGB § 10, Tabelle kbs_kuendigungen, Status „beendet“ und Vertragsbeginn
$pdo = Db::get();
$orgs = new Organisationen($pdo);

// Vertragsende = letzter nutzbarer Tag
$v = fn($e) => Kuendigung::vertragsende('monatlich', $e, '2026-01-01');
pruefe($v('2026-01-17') === '2026-01-31' && $v('2026-01-18') === '2026-02-28', 'Monatlich: 14 Tage zum Monatsende (31 Tage)');
pruefe($v('2026-04-16') === '2026-04-30' && $v('2026-04-17') === '2026-05-31', 'Monatlich: 30 Tage');
pruefe($v('2028-02-15') === '2028-02-29' && $v('2028-02-16') === '2028-03-31', 'Monatlich: Schaltjahr');
pruefe($v('2026-12-20') === '2027-01-31', 'Monatlich: Jahreswechsel');
$j = fn($e, $b) => Kuendigung::vertragsende('jaehrlich', $e, $b);
pruefe($j('2026-03-01', '2026-01-10') === '2027-01-09', 'Jährlich: rechtzeitig zum ersten Laufzeitende');
pruefe($j('2026-12-09', '2026-01-10') === '2027-01-09' && $j('2026-12-20', '2026-01-10') === '2027-01-20', 'Jährlich: zu spät → Eingang + 1 Monat');
pruefe($j('2028-06-15', '2026-01-10') === '2028-07-15', 'Jährlich: nach der ersten Laufzeit 1 Monat');
pruefe($j('2026-01-31', '2024-01-01') === '2026-02-28', 'Ein Monat ab dem 31. endet am Monatsletzten');
pruefe($j('2028-03-01', '2028-02-29') === '2029-02-28', 'Beginn am 29.02.');
pruefe($j('2026-03-01', '2026-03-01') === '2027-02-28' && $j('2027-03-01', '2027-03-01') === '2028-02-29', 'Jährlich: Beginn am 01.03. endet am letzten Februartag');
erwarteFehler(fn() => $v('2026-02-30'), 'Datum', 'Unmögliches Datum wird abgelehnt');

// Nachrüsten eines Bestands ohne Tabelle, Spalte und Status „beendet“ – auch wiederholt
[$orgAlt] = testOrg($pdo, 'frist-alt');
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'gesperrt' WHERE id = ?")->execute([$orgAlt]);
$pdo->exec('DROP TABLE IF EXISTS kbs_kuendigungen');
$pdo->exec('ALTER TABLE kbs_organisationen DROP COLUMN IF EXISTS vertrag_beginn');
$pdo->exec("ALTER TABLE kbs_organisationen MODIFY freigabe_status ENUM('wartend','freigegeben','gesperrt') NOT NULL DEFAULT 'freigegeben'");
Db::nachruesten($pdo);
Db::nachruesten($pdo);
$spalte = fn(string $tabelle, string $name): string => (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$tabelle' AND COLUMN_NAME = '$name'")->fetchColumn();
pruefe(str_contains($spalte('kbs_organisationen', 'freigabe_status'), "'beendet'"), 'Nachrüsten ergänzt den Status „beendet“');
pruefe($spalte('kbs_organisationen', 'vertrag_beginn') === 'date', 'Nachrüsten ergänzt die Spalte vertrag_beginn');
pruefe($orgs->nachId($orgAlt)['freigabe_status'] === 'gesperrt' && $orgs->nachId($orgAlt)['vertrag_beginn'] === null,
    'Bestehende Organisationen behalten ihren Status, ohne Vertragsbeginn');
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben' WHERE id = ?")->execute([$orgAlt]); // für spätere Tests
$spalten = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kbs_kuendigungen' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
pruefe($spalten === ['id', 'organisation_id', 'offen', 'status', 'vorher_gesperrt', 'kennung', 'org_name', 'admin_name', 'admin_email', 'pakete', 'preis_cent', 'zahlungsweise', 'wechsel_entfallen', 'wechsel_entfallen_ab', 'pause_bis',
    'erfasst_durch', 'eingang', 'vertragsende', 'begruendung', 'gekuendigt_am', 'zurueckgenommen_am', 'export_am', 'export_datei', 'export_sha256', 'export_fehler',
    'link_hash', 'link_schluessel', 'link_bis', 'link_gesendet_am', 'link_erinnert_am', 'link_verlaengert_am', 'downloads', 'loeschung_erinnert_am', 'freigegeben_am', 'geloescht_am'],
    'Nachrüsten legt kbs_kuendigungen mit allen Spalten an');
$pdo->exec('ALTER TABLE kbs_kuendigungen DROP COLUMN vorher_gesperrt');
Db::nachruesten($pdo);
Db::nachruesten($pdo);
pruefe($spalte('kbs_kuendigungen', 'vorher_gesperrt') === 'tinyint(1)', 'Nachrüsten ergänzt vorher_gesperrt (wiederholbar)');
// Stand 2026-12-05 (ohne link_verlaengert_am): Nachrüsten ergänzt die Spalte, ein zweiter Durchlauf ändert nichts
$pdo->exec('ALTER TABLE kbs_kuendigungen DROP COLUMN link_verlaengert_am');
Db::nachruesten($pdo);
Db::nachruesten($pdo);
pruefe($spalte('kbs_kuendigungen', 'link_verlaengert_am') === 'datetime' && Db::SCHEMA_STAND !== '2026-12-05-kuendigung',
    'Nachrüsten ergänzt link_verlaengert_am (wiederholbar), Schemastand angehoben');
pruefe($spalte('kbs_kuendigungen', 'org_name') === 'text' && $spalte('kbs_kuendigungen', 'admin_name') === 'text' && $spalte('kbs_kuendigungen', 'admin_email') === 'text'
    && $spalte('kbs_kuendigungen', 'link_schluessel') === 'text', 'Verschlüsselte Angaben stehen in TEXT-Spalten');

// Je Organisation höchstens eine laufende Kündigung; das Protokoll überlebt die Löschung
[$orgWeg] = testOrg($pdo, 'frist-weg');
$neu = fn(?int $offen) => $pdo->prepare("INSERT INTO kbs_kuendigungen (organisation_id, offen, status, kennung, org_name, admin_name, admin_email, erfasst_durch, eingang, vertragsende, gekuendigt_am)
    VALUES (?, ?, 'gekuendigt', 'KBS-000001', 'x', 'x', 'x', 'kunde', '2026-01-01', '2026-01-31', '2026-01-01 10:00:00')")->execute([$orgWeg, $offen]);
$neu(null);
$neu(null);
$neu(1);
$doppelt = false;
try {
    $neu(1);
} catch (PDOException) {
    $doppelt = true;
}
pruefe($doppelt, 'Nur eine laufende Kündigung je Organisation, abgeschlossene beliebig viele');
pruefe(!in_array('kbs_kuendigungen', (new OrgExport($pdo, $orgWeg))->tabellen(), true), 'Kündigungen gehören nicht zum Datenexport der Organisation');
(new Plattform($pdo))->loeschen($orgWeg);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_kuendigungen WHERE organisation_id = $orgWeg")->fetchColumn() === 3, 'Löschprotokoll bleibt nach der Löschung der Organisation');
$pdo->exec("DELETE FROM kbs_kuendigungen WHERE organisation_id = $orgWeg");

// Vertragsbeginn: beim Wechsel vom Test zum Kunden, nur wenn noch leer
Mail::$abfangen = function (): void {
};
[$orgTest] = testOrg($pdo, 'frist-test');
Apps::testStarten($pdo, $orgTest);
pruefe($orgs->nachId($orgTest)['vertrag_beginn'] === null, 'Im Testzeitraum noch kein Vertragsbeginn');
KundeWerden::abschliessen($pdo, $orgTest, ['finanzen'], [], 'jaehrlich');
pruefe($orgs->nachId($orgTest)['vertrag_beginn'] === date('Y-m-d'), '„Kunde werden“ setzt den Vertragsbeginn auf heute');
$pdo->prepare("UPDATE kbs_organisationen SET vertrag_beginn = '2025-04-01' WHERE id = ?")->execute([$orgTest]);
Apps::testBeenden($pdo, $orgTest);
pruefe($orgs->nachId($orgTest)['vertrag_beginn'] === '2025-04-01', 'Ein vorhandener Vertragsbeginn bleibt');

// Laufzeitbeginn: nach einem Wechsel von monatlich auf jährlich zählt die neue Laufzeit
pruefe(Kuendigung::laufzeitBeginn(['vertrag_beginn' => '2026-01-10', 'laufzeit_beginn' => '2027-04-01']) === '2027-04-01'
    && Kuendigung::laufzeitBeginn(['vertrag_beginn' => '2026-01-10', 'laufzeit_beginn' => null]) === '2026-01-10', 'Laufzeitbeginn, sonst Vertragsbeginn');
[$orgLauf] = testOrg($pdo, 'frist-lauf');
Apps::paketeSpeichern($pdo, $orgLauf, ['finanzen']);
Apps::zahlungsweiseSpeichern($pdo, $orgLauf, 'jaehrlich');
$pdo->prepare("UPDATE kbs_organisationen SET freigabe_status = 'freigegeben', testzeitraum = 0, vertrag_beginn = '2026-01-10', laufzeit_beginn = '2027-04-01' WHERE id = ?")
    ->execute([$orgLauf]);
$kLauf = (new Kuendigung($pdo))->erfassen($orgLauf, '2027-05-01', null, '', strtotime('2027-05-01 10:00:00'));
pruefe($kLauf['vertragsende'] === '2028-03-31', 'Laufzeitbeginn 01.04.2027, Kündigung am 01.05.2027: Vertragsende 31.03.2028');
$pdo->exec("DELETE FROM kbs_kuendigungen WHERE organisation_id = $orgLauf");
Mail::$abfangen = null;
