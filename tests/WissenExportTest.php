<?php
// Wissensdatenbank im Datenexport der Organisation (Markdown je Artikel, Anhänge über das Archiv, kein Suchindex) und beim Löschen der Organisation
$pdo = Db::get();
$d = __DIR__ . '/dateien/wissen/';
$orgs = new Organisationen($pdo);
[$org, $admin] = testOrg($pdo, 'wiss-ex');
[$fremd, $fremdAdmin] = testOrg($pdo, 'wiss-ex2');
Apps::paketeSpeichern($pdo, $org, ['wissen']);
Apps::paketeSpeichern($pdo, $fremd, ['wissen']);
$w = new Wissen($pdo, $org, $admin);
$wf = new Wissen($pdo, $fremd, $fremdAdmin);
$kat = $w->kategorieSpeichern(null, 'Größe & Qualität/Üben', 'alle');
$intern = $w->kategorieSpeichern(null, 'Intern', 'admin');
$katF = $wf->kategorieSpeichern(null, 'Fremd', 'alle');

$a1 = $w->artikelAnlegen($kat, 'Reklamation: Ablauf (neu)', "So läuft es ab.\n\n- Kunde anrufen\n- **Foto** anfordern", 'Kunde, Ärger');
$f1 = $w->artikel($a1)['offene_fassung']['id'];
$w->anhangInhaltHinzufuegen($f1, (string)file_get_contents($d . 'probe.txt'), 'Notiz ../zur Reklamation.txt');
$w->veroeffentlichen($f1);
$a2 = $w->artikelAnlegen($intern, 'Gehaltsbänder', 'Nur intern.', '');
$w->veroeffentlichen($w->artikel($a2)['offene_fassung']['id']);
$a3 = $w->artikelAnlegen($kat, 'Noch ein Entwurf', 'Halbfertig.', '');
$a4 = $w->artikelAnlegen($kat, 'Alte Regel', 'Gilt nicht mehr.', '');
$w->veroeffentlichen($w->artikel($a4)['offene_fassung']['id']);
$w->ueberholtSetzen($a4);
$f1neu = $w->neueFassung($a1);   // zweite, noch offene Fassung zum veröffentlichten Artikel
$w->entwurfSpeichern($f1neu, 'Reklamation: Ablauf (neu)', 'Geplante Änderung.', 'Kunde', '', (string)$w->fassung($f1neu)['stand']);
$wf->veroeffentlichen($wf->artikel($wf->artikelAnlegen($katF, 'Fremdes Wissen', 'Geheim der anderen', ''))['offene_fassung']['id']);

$ex = new OrgExport($pdo, $org);
$tabellen = $ex->tabellen();
pruefe(in_array('kbs_wissen_artikel', $tabellen, true) && in_array('kbs_wissen_fassungen', $tabellen, true) && !in_array('kbs_wissen_index', $tabellen, true), 'Wissens-Tabellen sind im Export, der Suchindex fehlt');
$sql = $ex->sql('kbs_wissen_fassungen')['inhalt'];
pruefe(str_contains($sql, 'Reklamation: Ablauf (neu)') && !str_contains($sql, Tresor::PRAEFIX) && !str_contains($sql, 'Geheim der anderen'), 'Fassungen entschlüsselt und nur die eigene Organisation');

$dateien = $ex->dateien();
$md = array_filter(array_keys($dateien), fn($p) => str_starts_with($p, 'wissen/'));
sort($md);
pruefe($md === [
    'wissen/Groesse_Qualitaet_Ueben/W-0001-Reklamation_Ablauf_neu.md',
    'wissen/Groesse_Qualitaet_Ueben/W-0001-Reklamation_Ablauf_neu_entwurf.md',
    'wissen/Groesse_Qualitaet_Ueben/W-0003-Noch_ein_Entwurf_entwurf.md',
    'wissen/Groesse_Qualitaet_Ueben/W-0004-Alte_Regel.md',
    'wissen/Intern/W-0002-Gehaltsbaender.md',
], 'Je Artikel eine Markdown-Datei (veröffentlichte und offene Fassung), Pfade ohne Sonderzeichen: ' . implode(', ', $md));
$text = $dateien['wissen/Groesse_Qualitaet_Ueben/W-0001-Reklamation_Ablauf_neu.md'] ?? '';
pruefe(str_starts_with($text, "# Reklamation: Ablauf (neu)\n") && str_contains($text, 'W-0001') && str_contains($text, 'Größe & Qualität/Üben') && str_contains($text, 'veröffentlicht')
    && str_contains($text, 'Kunde, Ärger') && str_contains($text, "- **Foto** anfordern") && !str_contains($text, 'Geplante Änderung'), 'Markdown: Titel, Nummer, Kategorie, Status, Schlagwörter und Text der veröffentlichten Fassung');
pruefe(str_contains($dateien['wissen/Groesse_Qualitaet_Ueben/W-0001-Reklamation_Ablauf_neu_entwurf.md'], 'Geplante Änderung') && str_contains($dateien['wissen/Groesse_Qualitaet_Ueben/W-0003-Noch_ein_Entwurf_entwurf.md'], 'Entwurf'), 'Offene Fassungen als „_entwurf“');
pruefe(str_contains($dateien['wissen/Groesse_Qualitaet_Ueben/W-0004-Alte_Regel.md'], 'überholt'), 'Überholte Artikel sind als überholt gekennzeichnet');
pruefe(array_filter($dateien, fn($v) => str_contains((string)$v, 'Geheim der anderen')) === [], 'Nichts aus einer anderen Organisation');
pruefe(count(array_filter(array_keys($dateien), fn($p) => str_contains($p, '..'))) === 0, 'Kein Pfad mit „..“');
$anhang = array_filter(array_keys($dateien), fn($p) => str_starts_with($p, 'dateien/archiv/') && str_contains($p, 'zur_Reklamation'));
pruefe(count($anhang) === 1 && str_contains($dateien[array_values($anhang)[0]], 'Reklamationsprozess'), 'Anhang kommt über den Archiv-Export in „dateien/archiv/“');

$zipPfad = tempnam(sys_get_temp_dir(), 'kbs-export-');
$u = $ex->zipSchreiben($zipPfad);
$roh = (string)file_get_contents($zipPfad);
@unlink($zipPfad);
pruefe(str_contains($roh, 'wissen/Groesse_Qualitaet_Ueben/W-0001-Reklamation_Ablauf_neu.md') && isset($u['tabellen']['kbs_wissen_artikel']) && !isset($u['tabellen']['kbs_wissen_index']), 'ZIP enthält die Markdown-Dateien; Übersicht ohne Suchindex');

// Löschen der Organisation: alle Wissenszeilen und Archiv-Dateien weg, die andere Organisation bleibt
$archivDateien = (int)$pdo->query("SELECT COUNT(*) FROM kbs_archiv WHERE org_id = $org AND quelle = 'wissen'")->fetchColumn();
pruefe($archivDateien === 1 && (int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_index WHERE org_id = $org")->fetchColumn() > 0, 'Vor dem Löschen: Archiv-Anhang und Index vorhanden');
$ordner = Archiv::basis() . '/' . $org;
(new Plattform($pdo))->loeschen($org);
foreach (['kategorien', 'artikel', 'fassungen', 'anhaenge', 'verweise', 'index', 'einstellungen', 'protokoll'] as $t) {
    pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_$t WHERE org_id = $org")->fetchColumn() === 0, "Nach dem Löschen keine Zeilen in kbs_wissen_$t");
}
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_archiv WHERE org_id = $org")->fetchColumn() === 0 && !is_dir($ordner), 'Archiv-Zeilen und -Dateien der Wissensdatenbank sind gelöscht');
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_wissen_artikel WHERE org_id = $fremd")->fetchColumn() === 1, 'Andere Organisation behält ihre Artikel');
