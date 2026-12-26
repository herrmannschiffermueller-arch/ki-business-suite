<?php
// Bezahlte Rechnung: keine E-Mail mehr an den Kunden und keine zweite Buchung derselben Zahlung
$pdo = Db::get();
$post = [];
MarketingMail::$abfangen = function (array $m) use (&$post): void { $post[] = $m; };
$tag = fn(int $n): string => date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days'));
$heute = date('Y-m-d');
$anlegen = function (string $kuerzel, string $fibu) use ($pdo, $tag): array {
    [$o, $admin] = testOrg($pdo, $kuerzel, $fibu);
    $pdo->prepare('UPDATE kbs_organisationen SET steuernummer = ? WHERE id = ?')->execute([Tresor::zu($o, '203/999/00000'), $o]);
    $k = (new Kontakte($pdo, $o))->speichern(null, ['typ' => 'firma', 'kunde' => 1, 'firmenname' => 'Kunde AG', 'strasse' => 'Weg 1', 'plz' => '12345', 'ort' => 'Ort', 'email' => 'k@kunde.test']);
    $r = new Rechnungen($pdo, $o);
    $neu = function (array $positionen, int $alter = -20) use ($r, $k, $tag): int {
        $id = $r->entwurfSpeichern(null, ['kontakt_id' => $k, 'datum' => $tag($alter), 'faellig_am' => $tag($alter + 10)], $positionen);
        $r->stellen($id);
        return $id;
    };
    return [$o, $admin, $r, $neu, $k];
};
$p = fn(string $preis, int $satz = 19): array => ['text' => 'Anstrich', 'menge' => '1', 'einzelpreis' => $preis, 'ust_satz' => $satz];
$zahl = fn(int $o, string $tabelle): int => (int)$pdo->query("SELECT COUNT(*) FROM $tabelle WHERE org_id = $o")->fetchColumn();

// ---------- E-Mail ----------
[$o, $admin, $r, $neu, $kunde] = $anlegen('rbz-a', 'euer');
$id = $neu([$p('100,00'), $p('50,00', 7)]);
$nr = $r->nachId($id)['nummer'];
$r->perMailSenden($id, 'k@kunde.test', 'Rechnung', 'Anbei.', $admin, 'Admin');
pruefe(count($post) === 1 && Rechnungen::versendbar($r->nachId($id)), 'Offene Rechnung lässt sich senden');
$gesendet = $r->nachId($id)['versendet_am'];

// Zahlungserinnerung ausgelöst, dann bezahlt, dann erst ausgeführt
$wd = new WorkflowDefinitionen($pdo, $o);
$chef = (new Benutzer($pdo, $o))->nachId($admin);
$def = function (string $ausloeser) use ($wd, $chef): array {
    $d = (int)$wd->speichern(null, ['name' => 'M ' . $ausloeser, 'bereich' => 'rechnungen', 'ausloeser' => $ausloeser, 'schritte' => [['typ' => 'mail_senden', 'betreff' => 'B', 'text' => 'T']]], $chef);
    $wd->aktivSetzen($d, true, $chef);
    return $wd->nachId($d);
};
$engine = new WorkflowEngine($pdo, $o);
$mailEingabe = ['s1' => ['an' => 'k@kunde.test', 'betreff' => 'B', 'text' => 'T', 'senden' => true]];
$erinnerung = $engine->ausloesen($def('rechnung_ueberfaellig'), $id, null);
$r->bezahlt($id, $heute);
$post = [];
erwarteFehler(fn() => $r->perMailSenden($id, 'k@kunde.test', 'Rechnung', 'Anbei.', $admin, 'Admin'), 'ist bezahlt', 'Bezahlte Rechnung wird nicht gesendet');
pruefe($post === [] && !Rechnungen::versendbar($r->nachId($id)) && $r->nachId($id)['versendet_am'] === $gesendet, 'Nichts gesendet, der Versandvermerk bleibt');
$engine->ausfuehren($erinnerung, $chef, 'Admin', $mailEingabe);
$schritt = $engine->lauf($erinnerung)['schritte'][0];
pruefe($post === [] && $schritt['status'] === 'uebersprungen' && str_contains($schritt['meldung'], 'inzwischen bezahlt'), 'Zahlungserinnerung nach der Zahlung: übersprungen');
$dank = $engine->ausloesen($def('rechnung_bezahlt'), $id, null);
$engine->ausfuehren($dank, $chef, 'Admin', $mailEingabe);
pruefe(count($post) === 1, 'Der eigens eingerichtete Dank für die Zahlung geht weiter raus');
pruefe(Rechnungen::versendbar(['art' => 'gutschrift', 'status' => 'bezahlt']) && Rechnungen::versendbar(['art' => 'storno', 'status' => 'storniert'])
    && !Rechnungen::versendbar(['art' => 'rechnung', 'status' => 'storniert']), 'Gutschrift und Stornorechnung bleiben sendbar');

// Workflow „Chance gewonnen“: Rechnung vor dem Ausführen von Hand gestellt und bezahlt
$crm = new Crm($pdo, $o);
$chance = $crm->speichern(null, ['titel' => 'Fassade', 'kontakt_id' => $kunde, 'phase' => 'gewonnen', 'wert' => '300,00']);
$wf = new Workflows($pdo, $o);
$lauf = $wf->ausloesen('chance_gewonnen', $chance, $admin);
$rid = (int)$wf->rechnung($wf->lauf($lauf))['id'];
$r->stellen($rid);
$r->bezahlt($rid, $heute);
$post = [];
$wf->ausfuehren($lauf, ['mit_mail' => true, 'an' => 'k@kunde.test', 'betreff' => 'B', 'text' => 'T'], $admin, 'Admin');
$l = $wf->lauf($lauf);
pruefe($post === [] && $l['status'] === 'erledigt' && $l['schritte']['mail']['status'] === 'uebersprungen', 'Rechnungs-Workflow läuft durch, sendet die bezahlte Rechnung aber nicht');

// ---------- EÜR: keine zweite Buchung ----------
$euer = new Euer($pdo, $o);
$frei = fn(string $text, int $brutto, string $typ = 'einnahme', ?string $datum = null): int => $euer->buchen(['datum' => $datum ?? $heute, 'typ' => $typ, 'konto_id' => (int)$euer->konten()[0]['id'],
    'kategorie_id' => (int)$euer->kategorien($typ)[0]['id'], 'text' => $text, 'brutto' => $brutto, 'ust_satz' => 0]);
$vorher = $zahl($o, 'kbs_euer_buchungen');
erwarteFehler(fn() => $r->bezahlt($id, $heute), 'offene', 'Ein zweites Mal bezahlt markieren geht nicht');
erwarteFehler(fn() => $frei("Eingang $nr Kunde", 17250), 'schon gebucht', 'Freie Einnahme über die Summe abgelehnt');
erwarteFehler(fn() => $frei('eingang ' . strtolower($nr), 11900), 'schon gebucht', 'Auch über den Betrag eines Steuersatzes');
pruefe($zahl($o, 'kbs_euer_buchungen') === $vorher, 'Keine zusätzliche Buchung');
$frei("Mahngebühr zu $nr", 500);
$frei("Erstattung $nr", 17250, 'ausgabe');
$frei('Barverkauf', 17250);
pruefe($zahl($o, 'kbs_euer_buchungen') === $vorher + 3, 'Mahngebühr, Erstattung und Buchungen ohne RE-Nummer gehen weiter');
[$fremd, , , ] = $anlegen('rbz-b', 'euer');
pruefe(RechnungGebucht::euerDoppelt($pdo, $fremd, "Eingang $nr", 17250) === null, 'Andere Organisation: eigene Nummern');
$csv = EuerImport::pruefen($pdo, $o, EuerImport::lesen("Datum;Text;Betrag;Art\n" . date('d.m.Y') . ";Eingang $nr;172,50;Einnahme\n", 'skr04')['zeilen'], 'skr04', (int)$euer->konten()[0]['id'])['zeilen'];
pruefe(($csv[0]['status'] ?? '') === 'doppelt' && str_contains($csv[0]['hinweis'], $nr), 'Import: Zeile wird als doppelt übersprungen');
foreach ($pdo->query("SELECT id FROM kbs_euer_buchungen WHERE rechnung_id = $id")->fetchAll(PDO::FETCH_COLUMN) as $b) {
    $euer->stornieren((int)$b);
}
$frei("Eingang $nr", 17250);
pruefe(true, 'Nach dem Storno der Zahlung lässt sie sich neu buchen');

// Umgekehrt: zuerst von Hand gebucht, dann als bezahlt markiert
$id2 = $neu([$p('200,00')]);
$nr2 = $r->nachId($id2)['nummer'];
$hand = $frei("Zahlung $nr2", 23800);
erwarteFehler(fn() => $r->bezahlt($id2, $heute), 'nicht doppelt gebucht', 'Schon von Hand gebucht: Hinweis statt zweiter Buchung');
pruefe($r->nachId($id2)['status'] === 'offen', 'Die Rechnung bleibt offen');
$euer->stornieren($hand);
$r->bezahlt($id2, $heute);
pruefe($r->nachId($id2)['status'] === 'bezahlt', 'Nach dem Storno der Handbuchung klappt es');

// ---------- Doppelte Buchführung ----------
[$d, , $rd, $neuD] = $anlegen('rbz-d', 'doppik');
$dp = new DpBuchungen($pdo, $d);
$satz = fn(string $text, string $soll, string $haben, int $betrag, ?string $ust = null): int => $dp->buchen($heute, $text, [['konto' => $soll, 'soll' => $betrag], ['konto' => $haben, 'haben' => $betrag, 'ust' => $ust]]);
$x = $neuD([$p('100,00')], 0);
$nx = $rd->nachId($x)['nummer'];
$rd->bezahlt($x, $heute);
erwarteFehler(fn() => $satz("Zahlung $nx", '1800', '1200', 11900), 'schon gebucht', 'Doppik: Bank an Forderungen abgelehnt');
erwarteFehler(fn() => $satz("Zahlung $nx", '1600', '4400', 11900, 'ust19'), 'schon gebucht', 'Doppik: Kasse an Erlöse abgelehnt');
$satz("Rücklastschrift $nx", '1200', '1800', 11900);
$satz("Einzahlung $nx", '1800', '1600', 11900);
pruefe(true, 'Doppik: Rücklastschrift und Umbuchung gehen weiter');
$y = $neuD([$p('300,00')], 0);
$satz('Zahlung ' . $rd->nachId($y)['nummer'], '1800', '1200', 35700);
erwarteFehler(fn() => $rd->bezahlt($y, $heute), 'nicht doppelt gebucht', 'Doppik: schon von Hand gebucht');
MarketingMail::$abfangen = null;
