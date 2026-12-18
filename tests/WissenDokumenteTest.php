<?php
// Dokumentensuche: Aufnehmen, Archiv-Verweis, Warteschlange und Lesen, Grenzen, Rechte, Mandantentrennung, Aufräumen
$pdo = Db::get();
$d = __DIR__ . '/dateien/wissen/';
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'wiss-d');
Apps::paketeSpeichern($pdo, $org, ['komplett']);
[$org2, $admin2] = testOrg($pdo, 'wiss-d2');
Apps::paketeSpeichern($pdo, $org2, ['komplett']);
$ben = new Benutzer($pdo, $org);
$mitglied = $ben->einladen(['name' => 'Mia Eins', 'email' => 'm1@wiss-d.test', 'benutzername' => 'm1-wiss-d'], 'mitglied', $orgs->nachId($org), 'u', fn() => null);
$wA = new Wissen($pdo, $org, $admin);
$dA = new WissenDokumente($pdo, $org, $admin);
$dM = new WissenDokumente($pdo, $org, $mitglied);
$dF = new WissenDokumente($pdo, $org2, $admin2);
$arch = Archiv::fuerWissen($pdo, $org, $admin);
$alle = $wA->kategorieSpeichern(null, 'Allgemein', 'alle');
$intern = $wA->kategorieSpeichern(null, 'Intern', 'admin');
$personal = $wA->kategorieSpeichern(null, 'Personal', 'app', 'personal');
$lies = fn(string $n) => (string)file_get_contents($d . $n);
$datei = function (string $name, string $inhalt): array {
    $tmp = tempnam(sys_get_temp_dir(), 'kbsdok');
    file_put_contents($tmp, $inhalt);
    return ['name' => $name, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($inhalt)];
};
$hinein = fn(WissenDokumente $w, int $kat, string $name, string $inhalt) => $w->hinzufuegen($kat, $datei($name, $inhalt), false);
$zeile = fn(int $id) => $pdo->query("SELECT * FROM kbs_wissen_dokumente WHERE id = $id")->fetch();
$anzahl = fn(string $tabelle, string $wo) => (int)$pdo->query("SELECT COUNT(*) FROM $tabelle WHERE $wo")->fetchColumn();

// ---------- Rechte ----------
erwarteFehler(fn() => $dM->hinzufuegen($alle, $datei('x.txt', 'Inhalt')), 'Berechtigung', 'Mitglied nimmt kein Dokument auf');
erwarteFehler(fn() => $dM->verarbeiten(), 'Berechtigung', 'Mitglied startet das Lesen nicht');
erwarteFehler(fn() => $dM->entfernen(1), 'Berechtigung', 'Mitglied entfernt kein Dokument');
erwarteFehler(fn() => $dA->hinzufuegen(999999, $datei('x.txt', 'Inhalt'), false), 'Kategorie', 'Unbekannte Kategorie abgelehnt');
erwarteFehler(fn() => $dA->hinzufuegen($alle, null), 'Datei', 'Ohne Datei abgelehnt');
erwarteFehler(fn() => $dA->hinzufuegen($alle, $datei('x.exe', "MZ\x90\x00\x03binär"), false), 'Format', 'Nicht erlaubtes Format abgelehnt');

// ---------- Aufnehmen und Lesen ----------
$pdfId = $hinein($dA, $alle, 'Kündigung (3 Seiten).pdf', $lies('probe-seiten.pdf'));
$z = $zeile($pdfId);
pruefe($z['status'] === 'wartet' && (int)$z['eigene_datei'] === 1 && (int)$z['org_id'] === $org, 'Aufgenommenes Dokument wartet');
$e = $arch->finden((int)$z['archiv_id'], true);
pruefe($e['quelle'] === 'wissen' && $e['dokumentart'] === 'wissensunterlage' && $e['status'] === 'aktiv', 'Datei liegt im Archiv (Quelle Wissen, Wissensunterlage)');
$s = $dA->verarbeiten();
$z = $zeile($pdfId);
pruefe($z['status'] === 'fertig' && (int)$z['abschnitte'] === 3 && (int)$z['seiten'] === 3 && (int)$z['bytes'] > 0 && $s['offen'] === 0 && $s['gelesen'] === 1, 'PDF mit drei Seiten gelesen: drei Abschnitte, drei Seiten');
$roh = $pdo->query("SELECT CONCAT('#', `text`) FROM kbs_wissen_abschnitte WHERE dokument_id = $pdfId ORDER BY nummer")->fetchAll(PDO::FETCH_COLUMN);
pruefe(count($roh) === 3 && Tresor::istVerschluesselt(substr($roh[1], 1)) && !str_contains($roh[1], 'Kündigungsfrist'), 'Abschnittstexte verschlüsselt');
$klar = $pdo->query("SELECT `text`, seite FROM kbs_wissen_abschnitte WHERE dokument_id = $pdfId AND nummer = 2")->fetch();
pruefe(str_contains($klar['text'], 'Kündigungsfrist') && (int)$klar['seite'] === 2, 'Zweiter Abschnitt: Text und Seite');
pruefe($anzahl('kbs_wissen_abschnitt_index', "abschnitt_id IN (SELECT id FROM kbs_wissen_abschnitte WHERE dokument_id = $pdfId)") > 5, 'Index der Abschnitte vorhanden');

$ids = [
    'docx' => $hinein($dA, $alle, 'Urlaub.docx', $lies('probe.docx')),
    'odt' => $hinein($dA, $alle, 'Reise.odt', $lies('probe.odt')),
    'md' => $hinein($dA, $alle, 'Reisekosten.md', $lies('probe.md')),
    'xlsx' => $hinein($dA, $alle, 'Lieferanten.xlsx', $lies('probe.xlsx')),
    'csv' => $hinein($dA, $alle, 'Artikel.csv', $lies('probe.csv')),
    'txt' => $hinein($dA, $alle, 'Reklamation.txt', $lies('probe.txt')),
];
$s = $dA->verarbeiten();
$stand = [];
foreach ($ids as $art => $id) {
    $stand[$art] = $zeile($id)['status'];
}
pruefe(array_values(array_unique($stand)) === ['fertig'] && $s['offen'] === 0, 'DOCX, ODT, MD, XLSX, CSV und TXT gelesen: ' . json_encode($stand));
pruefe($zeile($ids['docx'])['seiten'] == 0 && $zeile($ids['docx'])['abschnitte'] == 1, 'Ohne Seitenmarken: eine Seite zählt nicht');

// ---------- Fehler je Dokument ----------
$kaputt = $hinein($dA, $alle, 'kaputt.pdf', $lies('kaputt.pdf'));
$scan = $hinein($dA, $alle, 'scan.png', $lies('scan.png'));
$gut = $hinein($dA, $alle, 'gut.txt', 'Brandschutz im Betrieb: Fluchtwege frei halten.');
$s = $dA->verarbeiten();
pruefe($zeile($kaputt)['status'] === 'fehler' && str_contains((string)$zeile($kaputt)['meldung'], 'vermutlich gescannt'), 'Kaputtes PDF: Fehler mit Meldung');
pruefe($zeile($scan)['status'] === 'fehler' && str_contains((string)$zeile($scan)['meldung'], 'vermutlich gescannt'), 'Scan ohne KI-Erkennung: Fehler mit Meldung');
pruefe($zeile($gut)['status'] === 'fertig', 'Ein Fehler hält die übrigen Dokumente nicht auf');
pruefe($anzahl('kbs_wissen_abschnitte', "dokument_id IN ($kaputt, $scan)") === 0, 'Fehlerhafte Dokumente haben keine Abschnitte');
$rohMeldung = (string)$pdo->query("SELECT CONCAT('#', meldung) FROM kbs_wissen_dokumente WHERE id = $scan")->fetchColumn();
pruefe(Tresor::istVerschluesselt(substr($rohMeldung, 1)), 'Meldung verschlüsselt gespeichert');

// ---------- KI-Texterkennung für Scans (Opt-in) ----------
if (!class_exists('DokuKiAttrappe')) {
    final class DokuKiAttrappe implements KiModell
    {
        public int $aufrufe = 0;
        public function nachricht(array $anfrage): array
        {
            $this->aufrufe++;
            return ['content' => [['type' => 'text', 'text' => 'Rechnung Sammelbestellung Büromaterial']], 'stop_reason' => 'end_turn'];
        }
    }
}
KiModelle::zugangSpeichern($pdo, $org, 'bedrock', 'ABSKbedrock-schluessel-1', ['anthropic.claude-sonnet-5-5'], 'eu-west-1');
KiModelle::standardSetzen($pdo, $org, 'bedrock:anthropic.claude-sonnet-5-5');
WissenKi::setzen($pdo, $org, 'automatisch');
$ki = new DokuKiAttrappe();
$dA->kiModellSetzen($ki);
$scan2 = $hinein($dA, $alle, 'scan2.png', $lies('scan.png'));
$scanIntern = $hinein($dA, $intern, 'scan3.png', $lies('scan.png'));
$dA->verarbeiten();
pruefe($zeile($scan2)['status'] === 'fertig' && $ki->aufrufe === 1, 'Scan mit eingeschalteter KI-Erkennung gelesen (ein Modellaufruf)');
pruefe($zeile($scanIntern)['status'] === 'fehler' && $ki->aufrufe === 1, 'Scan in Kategorie „nur Administratoren“ geht nie an die KI');
pruefe($anzahl('kbs_wissen_protokoll', "org_id = $org AND aktion = 'ki_erkennung'") === 1, 'KI-Erkennung steht im Protokoll');
WissenKi::setzen($pdo, $org, 'aus');

// ---------- Archiv-Verweis ----------
$archivId = $arch->ablegen('Verfahrensanweisung Gefahrstoffe: Schutzbrille tragen.', 'Gefahrstoffe.txt', 'manuell', 'sonstiges');
$ref = $dA->ausArchiv($archivId, $alle);
pruefe((int)$zeile($ref)['eigene_datei'] === 0 && $zeile($ref)['status'] === 'wartet', 'Archiveintrag aufgenommen: Verweis ohne eigene Datei');
erwarteFehler(fn() => $dA->ausArchiv($archivId, $alle), 'schon in der Dokumentensuche', 'Derselbe Archiveintrag nicht zweimal');
erwarteFehler(fn() => $dA->ausArchiv((int)$zeile($pdfId)['archiv_id'], $alle), 'nicht gefunden', 'Wissensdateien lassen sich nicht als Archiv-Verweis aufnehmen');
erwarteFehler(fn() => $dA->ausArchiv(999999, $alle), 'nicht gefunden', 'Unbekannter Archiveintrag abgelehnt');
erwarteFehler(fn() => $dM->ausArchiv($archivId, $alle), 'Berechtigung', 'Mitglied nimmt keinen Archiveintrag auf');
$dA->verarbeiten();
pruefe($zeile($ref)['status'] === 'fertig', 'Archiv-Verweis gelesen');
$dA->entfernen($ref);
pruefe($arch->finden($archivId, true)['status'] === 'aktiv' && $zeile($ref) === false && $anzahl('kbs_wissen_abschnitte', "dokument_id = $ref") === 0, 'Verweis entfernt: Archivdatei bleibt, Abschnitte weg');

// ---------- Entfernen, Abgleich, Abbruch ----------
$archivPdf = (int)$zeile($pdfId)['archiv_id'];
$dA->entfernen($pdfId);
pruefe($zeile($pdfId) === false && $anzahl('kbs_wissen_abschnitte', "dokument_id = $pdfId") === 0 && $arch->finden($archivPdf, true)['status'] === 'vernichtet', 'Eigene Datei entfernt: Dokument, Abschnitte, Index weg, Archivdatei vernichtet');
pruefe($anzahl('kbs_wissen_abschnitt_index', "org_id = $org AND abschnitt_id NOT IN (SELECT id FROM kbs_wissen_abschnitte)") === 0, 'Kein verwaister Index');
$archivTxt = $arch->ablegen('Zweite Anweisung Lärmschutz', 'Laerm.txt', 'manuell', 'sonstiges');
$ref2 = $dA->ausArchiv($archivTxt, $alle);
$dA->verarbeiten();
$pdo->prepare("UPDATE kbs_archiv SET status = 'vernichtet' WHERE id = ? AND org_id = ?")->execute([$archivTxt, $org]);
$liste = $dA->liste();
$z2 = $zeile($ref2);
pruefe($z2['status'] === 'fehler' && $anzahl('kbs_wissen_abschnitte', "dokument_id = $ref2") === 0 && str_contains((string)$z2['meldung'], 'vernichtet'), 'Vernichteter Archiveintrag: Dokument nicht mehr durchsuchbar, Abschnitte weg');
pruefe(in_array($ref2, array_column($liste, 'id'), true), 'Das Dokument bleibt mit Meldung in der Liste');

$abgebrochen = $hinein($dA, $alle, 'abgebrochen.txt', 'Text zum Fortsetzen nach dem Abbruch');
$pdo->exec("UPDATE kbs_wissen_dokumente SET status = 'wird_gelesen', gelesen_am = NOW() WHERE id = $abgebrochen");
$s = $dA->verarbeiten();
pruefe($zeile($abgebrochen)['status'] === 'wird_gelesen' && $s['offen'] >= 1, 'Frisch begonnenes Dokument wird nicht doppelt gelesen');
$pdo->exec("UPDATE kbs_wissen_dokumente SET gelesen_am = DATE_SUB(NOW(), INTERVAL 5 MINUTE) WHERE id = $abgebrochen");
$dA->verarbeiten();
pruefe($zeile($abgebrochen)['status'] === 'fertig', 'Abgebrochenes Dokument wird nach zwei Minuten neu gelesen');

// ---------- Grenzen ----------
$gross = str_repeat('a', $dA->limitDatei() + 10);
erwarteFehler(fn() => $dA->hinzufuegen($alle, $datei('gross.txt', $gross), false), 'zu groß', 'Datei über der Grenze abgelehnt');
unset($gross);
$wartet = $hinein($dA, $alle, 'knapp.txt', 'Wenig Text zum Lesen hier'); // wird aufgenommen, solange noch Platz ist
$pdo->prepare('UPDATE kbs_wissen_dokumente SET bytes = ? WHERE id = ?')->execute([$dA->limitOrg() - 5, $gut]);
erwarteFehler(fn() => $hinein($dA, $alle, 'noch.txt', 'Mehr Text als fünf Bytes'), 'aufgebraucht', 'Neues Dokument bei vollem Platz abgelehnt');
$dA->verarbeiten();
pruefe($zeile($wartet)['status'] === 'fehler' && str_contains((string)$zeile($wartet)['meldung'], 'Platz') && $anzahl('kbs_wissen_abschnitte', "dokument_id = $wartet") === 0
    && $anzahl('kbs_wissen_abschnitt_index', "abschnitt_id NOT IN (SELECT id FROM kbs_wissen_abschnitte)") === 0, 'Reicht der Platz beim Lesen nicht, bleibt nichts Halbes im Index');
$pdo->prepare('UPDATE kbs_wissen_dokumente SET bytes = 100 WHERE id = ?')->execute([$gut]);
pruefe($dA->belegung() < $dA->limitOrg(), 'Belegung zählt Dateien, Abschnitte und Index');

// ---------- Einstellbare Grenzen der Plattform ----------
pruefe(WissenDokumente::grenzen($pdo) === ['datei' => 25, 'org' => 500] && $dA->limitDatei() === 25 * 1048576 && $dA->limitOrg() === 500 * 1048576, 'Standard: 25 MB je Datei, 500 MB je Organisation');
erwarteFehler(fn() => WissenDokumente::grenzenSpeichern($pdo, '0', '500'), 'Dateigröße', 'Dateigrenze 0 abgelehnt');
erwarteFehler(fn() => WissenDokumente::grenzenSpeichern($pdo, '101', '500'), 'Dateigröße', 'Dateigrenze über dem Höchstwert abgelehnt');
erwarteFehler(fn() => WissenDokumente::grenzenSpeichern($pdo, '10', 'viel'), 'Platz', 'Keine Zahl abgelehnt');
erwarteFehler(fn() => WissenDokumente::grenzenSpeichern($pdo, '50', '20'), 'nicht größer', 'Datei größer als der Gesamtplatz abgelehnt');
pruefe(WissenDokumente::grenzen($pdo)['datei'] === 25, 'Abgelehnte Werte ändern nichts');
$vorher = $pdo->query("SELECT COUNT(*) FROM kbs_wissen_dokumente WHERE org_id = $org")->fetchColumn();
$belegtJetzt = $dA->belegung();
// Dateigrenze genau 1 MB: eine Datei von genau 1 MB geht, eine Datei mit einem Byte mehr nicht; wirkt sofort
WissenDokumente::grenzenSpeichern($pdo, '1', '500');
$genau = substr(str_repeat("Zeile mit etwas Text\n", 60000), 0, 1048576);
$id1 = $hinein($dA, $alle, 'genau.txt', $genau);
pruefe($zeile($id1) !== false, 'Datei genau am Limit wird aufgenommen');
erwarteFehler(fn() => $hinein($dA, $alle, 'eins-mehr.txt', $genau . ' '), 'zu groß', 'Ein Byte über der Dateigrenze abgelehnt');
$dA->entfernen($id1);
WissenDokumente::grenzenSpeichern($pdo, '2', '500');
$id2 = $hinein($dA, $alle, 'jetzt-ok.txt', $genau . ' ');
pruefe($zeile($id2) !== false, 'Erhöhte Dateigrenze wirkt sofort');
$dA->entfernen($id2);
// Platz je Organisation: Grenze genau auf Belegung plus Dateigröße
$bel = $dA->belegung();
$klein = 'Passt gerade noch hinein, mit etwas mehr Text.';
$mb = (int)ceil(($bel + strlen($klein)) / 1048576);
WissenDokumente::grenzenSpeichern($pdo, '1', (string)max(1, $mb));
$gesamt = $dA->limitOrg();
$rest = $gesamt - $dA->belegung();
$pdo->prepare('UPDATE kbs_wissen_dokumente SET bytes = bytes + ? WHERE id = ?')->execute([$rest - strlen($klein), $gut]);
$idP = $hinein($dA, $alle, 'passt.txt', $klein);
pruefe($zeile($idP) !== false && $dA->belegung() === $dA->limitOrg(), 'Datei, die den Platz genau ausfüllt, wird aufgenommen');
erwarteFehler(fn() => $hinein($dA, $alle, 'ein-byte.txt', 'Noch ein Text'), 'aufgebraucht', 'Über dem Platz abgelehnt');
$dA->entfernen($idP);
$pdo->prepare('UPDATE kbs_wissen_dokumente SET bytes = 100 WHERE id = ?')->execute([$gut]);
WissenDokumente::grenzenSpeichern($pdo, '25', '500');
pruefe(WissenDokumente::grenzen($pdo) === ['datei' => 25, 'org' => 500], 'Grenzen zurückgesetzt');
$pdo->prepare("INSERT INTO kbs_plattform_einstellungen (schluessel, wert) VALUES ('wissen_max_mb_datei', 'kaputt') ON DUPLICATE KEY UPDATE wert = VALUES(wert)")->execute();
pruefe(WissenDokumente::grenzen($pdo)['datei'] === 25, 'Ungültiger gespeicherter Wert: Standard gilt');
WissenDokumente::grenzenSpeichern($pdo, '25', '500');

// ---------- Liste und Kategorien ----------
$li = $dM->liste();
pruefe(count($li) > 0 && count(array_filter($li, fn($x) => $x['kategorie_id'] === $intern)) === 0, 'Mitglied sieht keine Dokumente aus „nur Administratoren“');
$adminListe = $dA->liste();
pruefe(count(array_filter($adminListe, fn($x) => $x['kategorie_id'] === $intern)) === 1, 'Administrator sieht Dokumente aller Kategorien');
$dA->kategorieAendern($gut, $personal);
pruefe((int)$zeile($gut)['kategorie_id'] === $personal && count(array_filter($dM->liste(), fn($x) => $x['id'] === $gut)) === 1, 'Kategorie geändert; Mitglied mit der App sieht das Dokument');
$pdo->prepare("UPDATE kbs_benutzer SET apps_gesperrt = 'personal' WHERE id = ?")->execute([$mitglied]);
pruefe(count(array_filter((new WissenDokumente($pdo, $org, $mitglied))->liste(), fn($x) => $x['id'] === $gut)) === 0, 'Mitglied ohne die App sieht das Dokument nicht');
erwarteFehler(fn() => $dA->kategorieAendern($gut, 999999), 'Kategorie', 'Unbekannte Kategorie beim Ändern abgelehnt');
erwarteFehler(fn() => $dA->kategorieAendern(999999, $alle), 'Dokument', 'Unbekanntes Dokument beim Ändern abgelehnt');

// ---------- Mandanten ----------
pruefe($dF->liste() === [] && $dF->verarbeiten()['gelesen'] === 0, 'Andere Organisation sieht und liest keine Dokumente');
erwarteFehler(fn() => $dF->entfernen($gut), 'nicht gefunden', 'Andere Organisation entfernt kein fremdes Dokument');
$fremdKat = (new Wissen($pdo, $org2, $admin2))->kategorieSpeichern(null, 'Fremd', 'alle');
erwarteFehler(fn() => $dF->ausArchiv($archivId, $fremdKat), 'nicht gefunden', 'Fremder Archiveintrag lässt sich nicht aufnehmen');
erwarteFehler(fn() => $dA->hinzufuegen($fremdKat, $datei('x.txt', 'Inhalt'), false), 'Kategorie', 'Fremde Kategorie nicht erreichbar');

// ---------- Protokoll ----------
$pr = $pdo->query("SELECT aktion, details FROM kbs_wissen_protokoll WHERE org_id = $org AND aktion LIKE 'dokument%'")->fetchAll();
pruefe(count($pr) > 5 && count(array_filter($pr, fn($p) => str_contains((string)$p['details'], 'pdf') || str_contains((string)$p['details'], 'Kündigung'))) === 0, 'Protokoll: Aktionen ohne Dateinamen und Inhalte');

// ---------- Aufnehmbare Archiveinträge, erneut lesen ----------
$a1 = $arch->ablegen('Rundschreiben Winterdienst: Streupflicht ab 7 Uhr.', 'Winterdienst.txt', 'manuell', 'sonstiges');
$a2 = $arch->ablegen($lies('scan.png'), 'foto.png', 'manuell', 'sonstiges');
$k = $dA->archivKandidaten();
pruefe(in_array($a1, array_column($k, 'id'), true) && !in_array($a2, array_column($k, 'id'), true), 'Kandidaten: lesbare Formate ja, Bilder nein');
pruefe(!in_array($archivPdf, array_column($k, 'id'), true) && array_filter($k, fn($x) => str_starts_with($x['dateiname'], 'Gefahrstoffe')) !== [], 'Kandidaten: aufgenommene Einträge fehlen nicht fälschlich');
pruefe($dA->aufnehmbar($arch->finden($a1, true)) && !$dM->aufnehmbar($arch->finden($a1, true)) && $dM->archivKandidaten() === [], 'Nur Administratoren sehen und nehmen Kandidaten auf');
$wk = $hinein($dA, $alle, 'doppelt.txt', 'Zweimal');
pruefe(!$dA->aufnehmbar($arch->finden((int)$zeile($wk)['archiv_id'], true)), 'Wissensdateien sind nicht aufnehmbar');
$dA->verarbeiten();
$pdo->prepare("UPDATE kbs_wissen_dokumente SET status = 'fehler', meldung = ? WHERE id = ?")->execute([Tresor::zu($org, 'x'), $wk]);
erwarteFehler(fn() => $dM->neuLesen($wk), 'Berechtigung', 'Mitglied liest nicht erneut');
$dA->neuLesen($wk);
pruefe($zeile($wk)['status'] === 'wartet', 'Erneut lesen: zurück in die Warteschlange');
erwarteFehler(fn() => $dA->neuLesen($wk), 'nicht erneut', 'Nur fehlerhafte Dokumente lassen sich erneut lesen');
$dA->verarbeiten();
pruefe($zeile($wk)['status'] === 'fertig', 'Erneut gelesen');

// ---------- Löschen der Organisation ----------
$pdo->prepare('DELETE FROM kbs_organisationen WHERE id = ?')->execute([$org2]);
$pdo->prepare('DELETE FROM kbs_organisationen WHERE id = ?')->execute([$org]);
pruefe($anzahl('kbs_wissen_dokumente', "org_id IN ($org, $org2)") === 0 && $anzahl('kbs_wissen_abschnitte', "org_id IN ($org, $org2)") === 0
    && $anzahl('kbs_wissen_abschnitt_index', "org_id IN ($org, $org2)") === 0, 'Löschen der Organisation löscht Dokumente, Abschnitte und Index');
