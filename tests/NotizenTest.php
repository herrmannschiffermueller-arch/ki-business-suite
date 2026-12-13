<?php
// Notizblock (Werkzeuge): privat je Benutzer, verschlüsselt, Suche, Schlagwörter, Erinnerung, Papierkorb, Anhänge, PDF, ZIP, Export, KI
$pdo = Db::get();
$ordner = sys_get_temp_dir() . '/kbs-notiz-test-' . getmypid();
Notizen::setzeBasis($ordner);

[$org, $admin] = testOrg($pdo, 'notiz', 'euer');
[$fremdOrg, $fremdAdmin] = testOrg($pdo, 'notiz-fremd', 'euer');
$mia = (new Benutzer($pdo, $org))->anlegen(['name' => 'Mia Notiz', 'email' => 'mia@notiz.test', 'benutzername' => 'mia-notiz',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$n = new Notizen($pdo, $org, $mia);
$a = new Notizen($pdo, $org, $admin);
$f = new Notizen($pdo, $fremdOrg, $fremdAdmin);

// ---------- Anlegen und Speichern ----------
$id = $n->anlegen();
$leer = $n->laden($id);
pruefe($leer['titel'] === '' && $leer['text'] === '' && $leer['version'] === 1 && $leer['anhaenge'] === [], 'Neue Notiz ist leer, Version 1');
$v = $n->speichern($id, ['titel' => ' Einkaufsliste ', 'text' => "Geheimer Kaffee\r\nund Milch", 'schlagwoerter' => 'Büro, Einkauf, büro, ', 'erinnerung_am' => '2020-01-05'], 1);
$x = $n->laden($id);
pruefe($v === 2 && $x['titel'] === 'Einkaufsliste' && $x['text'] === "Geheimer Kaffee\nund Milch" && $x['schlagwoerter'] === ['Büro', 'Einkauf'] && $x['erinnerung_am'] === '2020-01-05',
    'Gespeichert: Titel getrimmt, Zeilenumbrüche, Schlagwörter ohne Dubletten');
$roh = $pdo->query("SELECT CONCAT('#', titel), CONCAT('#', `text`), CONCAT('#', schlagwoerter) FROM kbs_notizen WHERE id = $id")->fetch(PDO::FETCH_NUM);
pruefe(count(array_filter($roh, fn($s) => str_starts_with($s, '#' . Tresor::PRAEFIX))) === 3, 'Titel, Text und Schlagwörter verschlüsselt gespeichert');
$konflikt = false;
try {
    $n->speichern($id, ['titel' => 'Alt'], 1);
} catch (NotizKonflikt) {
    $konflikt = true;
}
pruefe($konflikt && $n->laden($id)['titel'] === 'Einkaufsliste', 'Veraltete Version: Konflikt, nichts überschrieben');
erwarteFehler(fn() => $n->speichern($id, ['titel' => 'x', 'erinnerung_am' => '2026-02-30'], 2), 'Datum', 'Ungültiges Datum abgelehnt');
erwarteFehler(fn() => $n->speichern($id, ['titel' => str_repeat('a', 201)], 2), '200', 'Titel höchstens 200 Zeichen');
erwarteFehler(fn() => $n->speichern($id, ['text' => str_repeat('a', 50001)], 2), '50.000', 'Text höchstens 50.000 Zeichen');
erwarteFehler(fn() => $n->speichern($id, ['schlagwoerter' => implode(',', range(1, 11))], 2), '10', 'Höchstens 10 Schlagwörter');
pruefe($n->laden($id)['version'] === 2, 'Nach Fehlern unverändert');

// ---------- Privat ----------
foreach ([[$a, 'Administrator derselben Organisation'], [$f, 'Fremde Organisation']] as [$anderer, $wer]) {
    erwarteFehler(fn() => $anderer->laden($id), 'gibt es nicht', "$wer: nicht lesbar");
    erwarteFehler(fn() => $anderer->speichern($id, ['titel' => 'fremd'], 2), 'gibt es nicht', "$wer: nicht änderbar");
    erwarteFehler(fn() => $anderer->loeschen($id), 'gibt es nicht', "$wer: nicht löschbar");
    erwarteFehler(fn() => $anderer->pdf($id), 'gibt es nicht', "$wer: kein PDF");
    pruefe($anderer->liste() === [] && $anderer->fuerAssistent('Kaffee') === [] && $anderer->faelligAnzahl() === 0, "$wer: weder Liste noch Assistent noch Zähler");
}

// ---------- Suche, Schlagwörter, Anheften, Erinnerung ----------
$zwei = $n->anlegen();
$n->speichern($zwei, ['titel' => 'Telefonat Müller', 'text' => 'Angebot nachfassen', 'schlagwoerter' => 'Vertrieb', 'erinnerung_am' => '2999-01-01'], 1);
pruefe(array_column($n->liste(), 'id') === [$zwei, $id], 'Neueste oben');
pruefe(array_column($n->liste('MILCH einkauf'), 'id') === [$id] && array_column($n->liste('müller'), 'id') === [$zwei] && $n->liste('gibtsnicht') === [], 'Suche über Titel, Text und Schlagwörter, alle Wörter');
pruefe(array_column($n->liste('', 'vertrieb'), 'id') === [$zwei] && $n->schlagwoerter() === ['Büro', 'Einkauf', 'Vertrieb'], 'Filter nach Schlagwort');
$n->anheften($id, true);
pruefe(array_column($n->liste(), 'id') === [$id, $zwei], 'Angeheftete stehen oben');
pruefe($n->faelligAnzahl() === 1 && $n->liste()[0]['faellig'] === true && $n->liste()[1]['faellig'] === false, 'Vergangenes Datum ist fällig, künftiges nicht');
$n->erledigt($id);
pruefe($n->faelligAnzahl() === 0 && $n->laden($id)['erinnerung_am'] === null && $n->laden($id)['titel'] === 'Einkaufsliste', '„Erledigt“ entfernt nur die Erinnerung');
pruefe($n->laden($id)['version'] === 3, '„Erledigt“ zählt die Version hoch, ein offener alter Stand überschreibt das Datum nicht');

// ---------- Anhänge ----------
$datei = $n->anhaengen($id, "PK\x03\x04GEHEIMER-INHALT", '../../Nach weis.zip');
pruefe($n->anhang($datei) === ['name' => 'Nach weis.zip', 'inhalt' => "PK\x03\x04GEHEIMER-INHALT"], 'Anhang lesbar, sicherer Dateiname');
$platte = glob("$ordner/$org/*.bin") ?: [];
pruefe(count($platte) === 1 && !str_contains((string)file_get_contents($platte[0]), 'GEHEIMER-INHALT'), 'Anhang verschlüsselt auf der Platte');
erwarteFehler(fn() => $a->anhang($datei), 'gibt es nicht', 'Administrator liest den Anhang nicht');
erwarteFehler(fn() => $a->anhangEntfernen($datei), 'gibt es nicht', 'Administrator entfernt ihn nicht');
erwarteFehler(fn() => $a->anhaengen($id, 'x', 'x.txt'), 'gibt es nicht', 'Administrator hängt nichts an');
erwarteFehler(fn() => $n->anhaengen($id, '', 'leer'), 'leer', 'Leere Datei');
erwarteFehler(fn() => $n->anhaengen($id, str_repeat('x', 5 * 1048576 + 1), 'g'), '5 MB', 'Mehr als 5 MB abgelehnt');
for ($i = 2; $i <= 10; $i++) {
    $n->anhaengen($zwei, 'x', "d$i");
}
$n->anhaengen($zwei, 'x', 'd11');
erwarteFehler(fn() => $n->anhaengen($zwei, 'x', 'd12'), '10', 'Höchstens 10 Anhänge je Notiz');

// ---------- PDF und ZIP ----------
$pdf = $n->pdf($id);
pruefe(str_starts_with($pdf, '%PDF-') && str_contains($pdf, 'Einkaufsliste') && str_contains($pdf, 'Geheimer Kaffee') && str_contains($pdf, 'Nach weis.zip'), 'PDF mit Titel, Text und Anhangnamen');
$lang = $n->anlegen();
$n->speichern($lang, ['titel' => 'Lang', 'text' => str_repeat("Zeile\n", 400)], 1);
pruefe(substr_count($n->pdf($lang), '/Type /Page ') >= 2 || substr_count($n->pdf($lang), '/Type /Page') > 2, 'Lange Notiz bekommt mehrere Seiten');
$zipPfad = tempnam(sys_get_temp_dir(), 'kbs-notiz-zip-');
$n->zip($zipPfad);
$namen = ZipSchreiber::eintraege($zipPfad);
$roh = (string)file_get_contents($zipPfad);
$inhalte = [];
for ($i = 0; substr($roh, $i, 4) === "PK\x03\x04";) { // lokale Köpfe
    $k = unpack('Vsig/vv/vf/vm/vt/vd/Vcrc/Vc/Vu/vn/ve', substr($roh, $i, 30));
    $daten = substr($roh, $i + 30 + $k['n'] + $k['e'], $k['c']);
    $inhalte[substr($roh, $i + 30, $k['n'])] = $k['m'] === 8 ? (string)gzinflate($daten) : $daten;
    $i += 30 + $k['n'] + $k['e'] + $k['c'];
}
$textDatei = $inhalte["$id Einkaufsliste.txt"] ?? '';
pruefe(in_array("$id Einkaufsliste.txt", $namen, true) && in_array("$id Einkaufsliste/{$datei}_Nach weis.zip", $namen, true)
    && str_contains($textDatei, 'Geheimer Kaffee') && str_contains($textDatei, 'Büro, Einkauf'), 'ZIP: Textdatei je Notiz plus Anhänge');
unlink($zipPfad);
$n->loeschen($lang);
$n->endgueltigLoeschen($lang);

// ---------- KI-Assistent ----------
$treffer = $n->fuerAssistent('kaffee');
pruefe(count($treffer) === 1 && $treffer[0]['titel'] === 'Einkaufsliste' && str_contains($treffer[0]['text'], 'Milch') && !isset($treffer[0]['anhaenge']), 'Assistent findet eigene Notiz ohne Anhänge');
$n->speichern($id, ['ki_verborgen' => '1'], $n->laden($id)['version']);
pruefe($n->fuerAssistent('kaffee') === [] && $n->laden($id)['titel'] === 'Einkaufsliste', 'Verborgene Notiz bleibt dem Assistenten verborgen, übrige Felder unverändert');
$agent = new Agent($pdo, $org, $mia);
pruefe(!str_contains($agent->ausfuehren('notizen_suchen', ['begriff' => 'kaffee']), 'Milch'), 'KI-Werkzeug liefert die verborgene Notiz nicht');
pruefe(str_contains((new Agent($pdo, $org, $admin))->ausfuehren('notizen_suchen', ['begriff' => 'kaffee']), 'Keine'), 'KI-Werkzeug des Administrators findet fremde Notizen nicht');
pruefe(isset(Agent::WERKZEUG_NAMEN['notizen_suchen']) && !isset(Agent::WERKZEUG_APP['notizen_suchen']), 'Werkzeug „notizen_suchen“ in jeder Organisation');
$n->speichern($id, ['ki_verborgen' => ''], $n->laden($id)['version']);

// ---------- Papierkorb ----------
$n->loeschen($zwei);
pruefe(array_column($n->liste(), 'id') === [$id] && array_column($n->liste('', '', true), 'id') === [$zwei] && $n->fuerAssistent('Angebot') === [], 'Gelöscht: nur im Papierkorb, nicht beim Assistenten');
erwarteFehler(fn() => $n->speichern($zwei, ['titel' => 'x'], 3), 'Papierkorb', 'Im Papierkorb nicht änderbar');
erwarteFehler(fn() => $n->anhaengen($zwei, 'x', 'x'), 'Papierkorb', 'Im Papierkorb keine Anhänge');
$n->wiederherstellen($zwei);
pruefe(count($n->liste()) === 2, 'Wiederhergestellt');
erwarteFehler(fn() => $n->endgueltigLoeschen($zwei), 'Papierkorb', 'Endgültig löschen nur aus dem Papierkorb');
$n->loeschen($zwei);
$pdo->exec("UPDATE kbs_notizen SET geloescht_am = DATE_SUB(NOW(), INTERVAL 29 DAY) WHERE id = $zwei");
$n->aufraeumen();
pruefe(count($n->liste('', '', true)) === 1, 'Nach 29 Tagen noch da');
$pdo->exec("UPDATE kbs_notizen SET geloescht_am = DATE_SUB(NOW(), INTERVAL 31 DAY) WHERE id = $zwei");
$n->aufraeumen();
pruefe($n->liste('', '', true) === [] && count(glob("$ordner/$org/*.bin") ?: []) === 1, 'Nach 30 Tagen endgültig gelöscht, samt Dateien');

// ---------- Export ----------
$adminNotiz = $a->anlegen();
$a->speichern($adminNotiz, ['titel' => 'Chefsache', 'text' => 'Nur für den Administrator'], 1);
$sql = fn(?int $nur, string $t) => (new OrgExport($pdo, $org, $nur))->sql($t);
pruefe($sql(null, 'kbs_notizen')['zeilen'] === 2 && $sql($admin, 'kbs_notizen')['zeilen'] === 1 && $sql(OrgExport::NIEMAND, 'kbs_notizen')['zeilen'] === 0, 'Export: Betreiber alle, Selbst nur eigene, Kündigung keine');
pruefe($sql(null, 'kbs_notiz_anhaenge')['zeilen'] === 1 && $sql($admin, 'kbs_notiz_anhaenge')['zeilen'] === 0, 'Anhang-Zeilen ebenso');
$exportDateien = function (?int $nur) use ($pdo, $org): array {
    $fehlend = [];
    $m = new ReflectionMethod(OrgExport::class, 'dateiEintraege');
    $pfade = [];
    foreach ($m->invokeArgs(new OrgExport($pdo, $org, $nur), [&$fehlend]) as $pfad => $inhalt) {
        if (str_starts_with($pfad, 'dateien/notizen/')) {
            $pfade[] = $pfad;
        }
    }
    return $pfade;
};
pruefe(count($exportDateien(null)) === 1 && count($exportDateien($mia)) === 1 && $exportDateien($admin) === [] && $exportDateien(OrgExport::NIEMAND) === [], 'Dateien im Export nach derselben Regel');

// ---------- Benutzer löschen ----------
(new Benutzer($pdo, $org))->loeschen($mia, $admin, (new Organisationen($pdo))->nachId($org), fn() => null);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_notizen WHERE benutzer_id = $mia")->fetchColumn() === 0
    && (int)$pdo->query("SELECT COUNT(*) FROM kbs_notiz_anhaenge WHERE benutzer_id = $mia")->fetchColumn() === 0
    && (glob("$ordner/$org/*.bin") ?: []) === [] && count($a->liste()) === 1, 'Benutzer gelöscht: Notizen und Dateien weg, die des Administrators bleiben');
Notizen::dateienDerOrganisationLoeschen($org);
pruefe(!is_dir("$ordner/$org"), 'Organisation gelöscht: Ordner weg');
Notizen::setzeBasis(null);
