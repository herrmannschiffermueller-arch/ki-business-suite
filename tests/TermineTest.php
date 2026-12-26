<?php
// Werkzeug „Kalender“: Termine, Serien, Rechte, Benutzer löschen, Export und Datensicherung
$pdo = Db::get();
[$o, $adminId] = testOrg($pdo, 'termine');
$orgs = new Organisationen($pdo);
$org = $orgs->nachId($o);
$benutzer = new Benutzer($pdo, $o);
$annaId = $benutzer->einladen(['name' => 'Anna Termin', 'email' => 'anna@termine.test', 'benutzername' => 'anna-termine'], 'mitglied', $org, 'u', fn() => null);
$benId = $benutzer->einladen(['name' => 'Ben Termin', 'email' => 'ben@termine.test', 'benutzername' => 'ben-termine'], 'mitglied', $org, 'u', fn() => null);
$anna = new Termine($pdo, $o, $annaId, false);
$ben = new Termine($pdo, $o, $benId, false);
$chef = new Termine($pdo, $o, $adminId, true);

$termin = static fn(array $mehr = []): array => $mehr + ['titel' => 'Jour fixe', 'beginn_datum' => '2027-03-22', 'beginn_zeit' => '09:00', 'ende_datum' => '2027-03-22', 'ende_zeit' => '10:00'];
/** Startzeiten aller Vorkommen einer Serie im Zeitraum. */
$starts = static function (string $serie, string $beginn, string $von, string $bis, array $mehr = []): array {
    $t = $mehr + ['start_am' => "$beginn:00", 'ende_am' => (new DateTimeImmutable($beginn))->modify('+1 hour')->format('Y-m-d H:i:s'),
        'ganztags' => 0, 'serie' => $serie, 'serie_bis' => null, 'ausfall' => ''];
    return array_map(static fn(array $v): string => $v[0]->format('m-d H:i'), Termine::vorkommen($t, new DateTimeImmutable($von), new DateTimeImmutable($bis)));
};

// ---------- Serien ----------
pruefe($starts('', '2027-03-22 09:00', '2027-03-22', '2027-03-23') === ['03-22 09:00'], 'Einzeltermin');
pruefe($starts('woechentlich', '2027-03-22 09:00', '2027-03-22', '2027-04-06') === ['03-22 09:00', '03-29 09:00', '04-05 09:00'], 'Zeitumstellung: Uhrzeit bleibt');
pruefe($starts('zweiwoechentlich', '2027-03-22 09:00', '2027-03-23', '2027-04-20') === ['04-05 09:00', '04-19 09:00'], 'Alle zwei Wochen');
pruefe($starts('monatlich', '2027-01-31 10:00', '2027-02-01', '2027-05-01') === ['02-28 10:00', '03-31 10:00', '04-30 10:00'], 'Monatsende');
pruefe($starts('jaehrlich', '2028-02-29 10:00', '2029-02-01', '2029-03-01') === ['02-28 10:00'], 'Schalttag');
pruefe(count($starts('taeglich', '2000-01-01 08:00', '2035-06-01', '2035-07-01')) === 30, 'Sehr alte Serie');
pruefe($starts('taeglich', '2027-03-01 08:00', '2027-03-01', '2027-03-10', ['serie_bis' => '2027-03-03', 'ausfall' => '2027-03-02']) === ['03-01 08:00', '03-03 08:00'], 'Serienende einschließlich, Ausfalltag fehlt');
pruefe($starts('woechentlich', '2027-03-22 09:00', '2027-03-01', '2027-03-22') === [], 'Vor dem Serienbeginn nichts');

// ---------- Speichern und Lesen ----------
$privat = $anna->speichern(null, $termin(['titel' => 'Zahnarzt privat', 'ort' => 'Praxis', 'notiz' => 'nüchtern']));
$frei = $anna->speichern(null, $termin(['titel' => 'Betriebsausflug', 'beginn_zeit' => '14:00', 'ende_zeit' => '18:00', 'freigegeben' => '1', 'erinnerung' => '1t']));
$t = $anna->laden($privat);
pruefe($t['titel'] === 'Zahnarzt privat' && $t['start_am'] === '2027-03-22 09:00:00' && $t['ende_am'] === '2027-03-22 10:00:00' && (int)$t['freigegeben'] === 0, 'Gespeichert, zunächst privat');
$roh = $pdo->query("SELECT HEX(titel) AS t, HEX(ort) AS o, HEX(notiz) AS n FROM kbs_termine WHERE id = $privat")->fetch();
$echt = fn(string $hex): bool => Tresor::istVerschluesselt((string)hex2bin($hex));
pruefe($echt($roh['t']) && $echt($roh['o']) && $echt($roh['n']), 'Titel, Ort und Notiz verschlüsselt');

$ganz = $anna->speichern(null, $termin(['titel' => 'Messe', 'ganztags' => '1', 'beginn_datum' => '2027-04-01', 'ende_datum' => '2027-04-03', 'erinnerung' => '1h']));
$g = $anna->laden($ganz);
pruefe($g['start_am'] === '2027-04-01 00:00:00' && $g['ende_am'] === '2027-04-04 00:00:00' && $g['erinnerung'] === '1t', 'Ganztägig über drei Tage, Erinnerung wird „1 Tag“');
erwarteFehler(fn() => $anna->speichern(null, $termin(['titel' => ''])), 'Titel', 'Titel fehlt');
erwarteFehler(fn() => $anna->speichern(null, $termin(['ende_zeit' => '08:00'])), 'Ende', 'Ende vor Beginn');
erwarteFehler(fn() => $anna->speichern(null, $termin(['beginn_datum' => '2027-02-30'])), 'Datum', 'Unmögliches Datum');
erwarteFehler(fn() => $anna->speichern(null, $termin(['serie' => 'stündlich'])), 'Wiederholung', 'Unbekannte Serie');
erwarteFehler(fn() => $anna->speichern(null, $termin(['serie' => 'taeglich', 'serie_bis' => '2027-03-01'])), 'Wiederholung', 'Serienende vor Beginn');

// ---------- Kontakt ----------
$kontakt = (new Kontakte($pdo, $o))->speichern(null, ['typ' => 'person', 'vorname' => 'Karl', 'nachname' => 'Kunde']);
$mitKontakt = $anna->speichern(null, $termin(['titel' => 'Beim Kunden', 'kontakt_id' => (string)$kontakt]));
pruefe(array_column($anna->fuerKontakt($kontakt), 'titel') === ['Beim Kunden'] && $ben->fuerKontakt($kontakt) === [], 'Kontakttermine nur, soweit sichtbar');
[$fremdOrg] = testOrg($pdo, 'termine2');
$fremdKontakt = (new Kontakte($pdo, $fremdOrg))->speichern(null, ['typ' => 'person', 'vorname' => 'F', 'nachname' => 'Remd']);
erwarteFehler(fn() => $anna->speichern(null, $termin(['kontakt_id' => (string)$fremdKontakt])), 'Kontakt', 'Kontakt einer fremden Organisation abgelehnt');
$pdo->prepare('DELETE FROM kbs_kontakte WHERE id = ?')->execute([$kontakt]);
pruefe($anna->laden($mitKontakt)['kontakt_id'] === null, 'Kontakt gelöscht → Verknüpfung leer');

// ---------- Rechte ----------
foreach ([['Mitglied', $ben], ['Administrator', $chef]] as [$wer, $fremder]) {
    erwarteFehler(fn() => $fremder->laden($privat), 'gibt es nicht', "$wer sieht fremden privaten Termin nicht");
    erwarteFehler(fn() => $fremder->speichern($privat, $termin()), 'gibt es nicht', "$wer ändert ihn nicht");
    erwarteFehler(fn() => $fremder->loeschen($privat), 'gibt es nicht', "$wer löscht ihn nicht");
    erwarteFehler(fn() => $fremder->ausfallen($privat, '2027-03-22'), 'gibt es nicht', "$wer lässt ihn nicht ausfallen");
}
$titelAm = static fn(Termine $t): array => array_column($t->zeitraum(new DateTimeImmutable('2027-03-22'), new DateTimeImmutable('2027-03-23')), 'titel');
pruefe($titelAm($ben) === ['Betriebsausflug'] && $titelAm($anna) === ['Beim Kunden', 'Zahnarzt privat', 'Betriebsausflug'], 'Zeitraum zeigt nur Sichtbares, nach Uhrzeit');
pruefe($ben->laden($frei)['titel'] === 'Betriebsausflug' && !$ben->darfAendern($ben->laden($frei)), 'Freigegeben: sehen, nicht ändern');
erwarteFehler(fn() => $ben->loeschen($frei), 'nicht ändern', 'Mitglied löscht fremden freigegebenen nicht');
$chef->speichern($frei, $termin(['titel' => 'Betriebsausflug (verlegt)', 'beginn_zeit' => '15:00', 'ende_zeit' => '18:00', 'erinnerung' => '1t']));
$nachher = $anna->laden($frei);
pruefe($nachher['titel'] === 'Betriebsausflug (verlegt)' && (int)$nachher['freigegeben'] === 1 && (int)$nachher['benutzer_id'] === $annaId, 'Admin ändert, Freigabe und Besitzer bleiben');

// ---------- Ausfalltage ----------
$serie = $anna->speichern(null, $termin(['titel' => 'Training', 'serie' => 'woechentlich']));
$anna->ausfallen($serie, '2027-03-29');
pruefe($anna->laden($serie)['ausfall'] === '2027-03-29', 'Ausfalltag gemerkt');
erwarteFehler(fn() => $anna->ausfallen($serie, '2027-03-30'), 'Termin', 'Nur Tage, an denen die Serie stattfindet');
erwarteFehler(fn() => $anna->ausfallen($privat, '2027-03-22'), 'Serie', 'Einzeltermin kann nicht ausfallen');
$anna->speichern($serie, $termin(['titel' => 'Training neu', 'serie' => 'woechentlich']));
pruefe($anna->laden($serie)['ausfall'] === '2027-03-29', 'Nur Titel geändert: Ausfalltage bleiben');
$anna->speichern($serie, $termin(['titel' => 'Training neu', 'serie' => 'woechentlich', 'beginn_datum' => '2027-03-15', 'ende_datum' => '2027-03-15']));
pruefe($anna->laden($serie)['ausfall'] === '', 'Beginn geändert: Ausfalltage zurückgesetzt');

// ---------- Export und Datensicherung ----------
$exportTitel = static function (?int $nur) use ($pdo, $o): string {
    return (new OrgExport($pdo, $o, $nur))->sql('kbs_termine')['inhalt'];
};
pruefe(str_contains($exportTitel($benId), 'Betriebsausflug') && !str_contains($exportTitel($benId), 'Zahnarzt'), 'Selbst-Export: eigene und freigegebene');
pruefe(str_contains($exportTitel(OrgExport::NIEMAND), 'Betriebsausflug') && !str_contains($exportTitel(OrgExport::NIEMAND), 'Zahnarzt'), 'Kündigung: nur freigegebene');
pruefe(str_contains($exportTitel(null), 'Zahnarzt'), 'Betreiber: alles');

$sicherung = new Datensicherung($pdo, $o);
$stand = $sicherung->sichern('Test', 'test', null, true);

// ---------- Benutzer löschen ----------
$benutzer->loeschen($annaId, $adminId, $org, fn() => null);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_termine WHERE id = $privat")->fetchColumn() === 0, 'Private Termine gehen mit dem Benutzer');
$geerbt = $chef->laden($frei);
pruefe((int)$geerbt['benutzer_id'] === $adminId && (int)$geerbt['uebertragen'] === 1, 'Freigegebene gehören dem löschenden Administrator');

$sicherung->zurueckspielen($stand['datei'], 'Test', $adminId);
Datensicherung::fortsetzen($o);
erwarteFehler(fn() => $chef->laden($privat), 'gibt es nicht', 'Nach dem Zurückspielen: private des Gelöschten bleiben unsichtbar');
erwarteFehler(fn() => $ben->laden($privat), 'gibt es nicht', '… auch für Mitglieder');
pruefe($chef->darfAendern($chef->laden($frei)), 'Herrenloser freigegebener Termin: Administrator darf ändern');

// ---------- Ansichten und Menü ----------
$z = Termine::ansichtZeitraum('monat', '2027-01-15', '2027-03-03');
pruefe($z['von']->format('Y-m-d') === '2026-12-28' && $z['bis']->format('Y-m-d') === '2027-02-01' && $z['titel'] === 'Januar 2027'
    && $z['zurueck'] === '2026-12-01' && $z['weiter'] === '2027-02-01', 'Monat: ganze Wochen um den Monat');
$z = Termine::ansichtZeitraum('woche', '2027-03-03', '2027-03-03');
pruefe($z['von']->format('Y-m-d') === '2027-03-01' && $z['bis']->format('Y-m-d') === '2027-03-08' && $z['weiter'] === '2027-03-08', 'Woche ab Montag');
$z = Termine::ansichtZeitraum('tag', '2027-03-03', '2027-03-03');
pruefe($z['von']->format('Y-m-d') === '2027-03-03' && $z['bis']->format('Y-m-d') === '2027-03-04' && $z['zurueck'] === '2027-03-02', 'Ein Tag');
pruefe(Termine::ansichtZeitraum('monat', '2027-13-99', '2027-03-03')['titel'] === 'März 2027', 'Unlesbares Datum → heute');
pruefe(isset(Apps::IMMER['kalender']) && in_array('kalender/index.php', array_column(array_column(menueGruppen(['paket' => null, 'fibu_modus' => null]), 3, 0)['werkzeuge'], 1), true),
    'Kalender steht unter Werkzeuge, in jeder Organisation');

// ---------- Stundenraster ----------
$v = static fn(string $von, string $bis, int $ganz = 0): array => ['start' => new DateTimeImmutable($von), 'ende' => new DateTimeImmutable($bis), 'ganztags' => $ganz, 'titel' => $von];
$minuten = static fn(array $r): array => array_map(static fn(array $b): array => [$b['von'], $b['bis'], $b['spalte'], $b['spalten']], $r['bloecke']);
$am = static fn(array $vorkommen, string $tag): array => Termine::raster($vorkommen, new DateTimeImmutable($tag));
pruefe($minuten($am([$v('2027-03-01 09:00', '2027-03-01 11:00'), $v('2027-03-01 10:00', '2027-03-01 12:00'), $v('2027-03-01 13:00', '2027-03-01 14:00')], '2027-03-01'))
    === [[540, 660, 0, 2], [600, 720, 1, 2], [780, 840, 0, 1]], 'Überschneidung teilt die Breite, danach wieder voll');
$nacht = $v('2027-03-01 23:00', '2027-03-02 01:00');
pruefe($minuten($am([$nacht], '2027-03-01')) === [[1380, 1440, 0, 1]] && $minuten($am([$nacht], '2027-03-02')) === [[0, 60, 0, 1]], 'Über Mitternacht an beiden Tagen abgeschnitten');
$messe = $v('2027-03-01 00:00', '2027-03-04 00:00', 1);
foreach (['2027-03-01', '2027-03-02', '2027-03-03'] as $d) {
    pruefe(count($am([$messe], $d)['ganztags']) === 1 && $am([$messe], $d)['bloecke'] === [], "Ganztägig am $d oben");
}
pruefe($am([$messe], '2027-03-04')['ganztags'] === [], 'Danach nicht mehr');
pruefe(count($am([$v('2027-03-01 18:00', '2027-03-03 08:00')], '2027-03-02')['ganztags']) === 1, 'Ganz abgedeckter Tag steht oben');
pruefe($minuten($am([$v('2027-03-01 09:00', '2027-03-01 09:00')], '2027-03-01')) === [[540, 570, 0, 1]], 'Ohne Dauer: Mindesthöhe');
pruefe($minuten($am([$v('2027-03-01 23:55', '2027-03-01 23:55')], '2027-03-01')) === [[1410, 1440, 0, 1]], 'Kurz vor Mitternacht bleibt im Raster');

// ---------- Hilfe ----------
pruefe((SuiteHilfe::suchen('Kalender Termin Serie')[0]['thema'] ?? '') === 'Kalender', 'Die Hilfe findet den Kalender');

// ---------- Nachbesserungen aus der Prüfung ----------
[$n, $nChef] = testOrg($pdo, 'termine3');
$nOrg = $orgs->nachId($n);
$nb = new Benutzer($pdo, $n);
$weg = $nb->einladen(['name' => 'Weg', 'email' => 'weg@termine3.test', 'benutzername' => 'weg-termine3'], 'mitglied', $nOrg, 'u', fn() => null);
$chefN = new Termine($pdo, $n, $nChef, true);
$wegT = new Termine($pdo, $n, $weg, false);
$geteilt = $wegT->speichern(null, $termin(['titel' => 'Geteilt', 'freigegeben' => '1', 'erinnerung' => '1t']));
$chefsache = $chefN->speichern(null, $termin(['titel' => 'Chefsache']));
$pdo->prepare('INSERT INTO kbs_termin_erinnert (org_id, termin_id, beginn, erinnert_am) VALUES (?, ?, ?, NOW())')->execute([$n, $geteilt, '2027-03-22 09:00:00']);
$pdo->prepare('INSERT INTO kbs_termin_erinnert (org_id, termin_id, beginn, erinnert_am) VALUES (?, ?, ?, NOW())')->execute([$n, $chefsache, '2027-03-22 09:00:00']);
foreach ([$nChef, $weg, OrgExport::NIEMAND] as $nur) {
    $ex = new OrgExport($pdo, $n, $nur);
    $zeilen = $ex->sql('kbs_termin_erinnert')['zeilen'];
    pruefe($zeilen === ($nur === $nChef ? 2 : 1) && $ex->csv('kbs_termin_erinnert') !== '', 'Erinnerungsmerker nur zu eigenen und freigegebenen Terminen');
}
$nb->loeschen($weg, $nChef, $nOrg, fn() => null);
$g = $chefN->laden($geteilt);
pruefe($g['erinnerung'] === '' && (int)$g['uebertragen'] === 1, 'Übernommen: ohne Erinnerung');
$chefN->speichern($geteilt, $termin(['titel' => 'Geteilt', 'erinnerung' => '1h']));
$g = $chefN->laden($geteilt);
pruefe($g['erinnerung'] === '1h' && (int)$g['uebertragen'] === 0, 'Wählt der neue Besitzer selbst eine Erinnerung, gilt sie');

// ---------- Befunde aus dem Abschlussreview ----------
$lang = static fn(string $serie, string $bis, array $mehr = []): array => $termin($mehr + ['serie' => $serie, 'beginn_datum' => '2027-01-01', 'ende_datum' => $bis]);
erwarteFehler(fn() => $chef->speichern(null, $lang('taeglich', '2027-12-31')), 'Wiederholen bis', 'Tägliche Serie mit Jahresdauer abgelehnt');
erwarteFehler(fn() => $chef->speichern(null, $lang('woechentlich', '2027-01-09')), 'höchstens 7 Tage', 'Wochenserie länger als eine Woche abgelehnt');
pruefe($chef->speichern(null, $lang('taeglich', '2027-01-01', ['ganztags' => '1'])) > 0 && $chef->speichern(null, $lang('woechentlich', '2027-01-07', ['ganztags' => '1'])) > 0
    && $chef->speichern(null, $lang('taeglich', '2027-01-02', ['beginn_zeit' => '22:00', 'ende_zeit' => '02:00'])) > 0, 'Dauer bis zum Serienabstand bleibt erlaubt');

$sid = $chef->speichern(null, $termin(['serie' => 'woechentlich']));
$chef->ausfallen($sid, '2027-03-29');
$chef->speichern($sid, $termin(['serie' => 'woechentlich', 'beginn_zeit' => '09:30']));
pruefe($chef->laden($sid)['ausfall'] === '2027-03-29', 'Nur die Uhrzeit geändert: Ausfalltage bleiben');
$chef->speichern($sid, $termin(['serie' => 'woechentlich', 'beginn_datum' => '2027-03-23', 'ende_datum' => '2027-03-23']));
pruefe($chef->laden($sid)['ausfall'] === '', 'Neues Datum: Ausfalltage werden geleert');

// Zurückspielen holt keine privaten Termine gelöschter Benutzer zurück
[$z, $zChef] = testOrg($pdo, 'termine4');
$zOrg = $orgs->nachId($z);
$zb = new Benutzer($pdo, $z);
$fort = $zb->einladen(['name' => 'Fort', 'email' => 'fort@termine4.test', 'benutzername' => 'fort-termine4'], 'mitglied', $zOrg, 'u', fn() => null);
$fortT = new Termine($pdo, $z, $fort, false);
$geheim = $fortT->speichern(null, $termin(['titel' => 'Geheim']));
$offen = $fortT->speichern(null, $termin(['titel' => 'Offen', 'freigegeben' => '1']));
$sich = new Datensicherung($pdo, $z);
$stand = $sich->sichern('Admin', immer: true);
$zb->loeschen($fort, $zChef, $zOrg, fn() => null);
$sich->zurueckspielen($stand['datei'], 'Admin', $zChef);
$ids = array_map('intval', $pdo->query("SELECT id FROM kbs_termine WHERE org_id = $z")->fetchAll(PDO::FETCH_COLUMN));
pruefe($ids === [$offen], 'Zurückspielen: privater Termin des Gelöschten bleibt gelöscht, der freigegebene bleibt');
pruefe(!str_contains(SuiteHilfe::suchen('Meine Woche Kalender Karte Google')[0]['text'] . implode(' ', array_column(SuiteHilfe::suchen(''), 'text')), 'wird eingerichtet und getrennt wird er'), 'Hilfetext ohne verunglückten Satz');
