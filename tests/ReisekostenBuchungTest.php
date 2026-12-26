<?php
// Reisekosten: Buchung in EÜR und doppelter Buchführung, Vorschuss, Erstattung, Schutz vor doppelter Buchung
declare(strict_types=1);
$pdo = Db::get();
Mail::$abfangen = fn() => null;
$daten = ['anlass' => 'Messe', 'ziel' => 'Nürnberg', 'beginn' => '2026-03-02T07:00', 'ende' => '2026-03-04T18:00', 'land' => 'DE', 'personenart' => 'arbeitnehmer'];

$welt = function (string $kuerzel, string $modus) use ($pdo, $daten): array {
    [$org, $admin] = testOrg($pdo, $kuerzel, $modus);
    $reisen = new Reisen($pdo, $org, $admin, true);
    $ablauf = new ReiseAblauf($pdo, $org, $admin, true);
    $anlegen = function (array $posten, array $kopf = [], string $vorschuss = '') use ($reisen, $ablauf, $daten): int {
        $id = $reisen->speichern(null, $kopf + $daten);
        foreach ($posten as $p) {
            $reisen->postenSpeichern($id, null, $p + ['datum' => '2026-03-02', 'art' => 'bahn']);
        }
        if ($vorschuss !== '') {
            $reisen->vorschussSpeichern($id, $vorschuss, '2026-03-01', 0);
        }
        $ablauf->einreichen($id);
        return $id;
    };
    return [$org, $admin, $reisen, $ablauf, new ReiseBuchung($pdo, $org), $anlegen, fn(int $id) => $reisen->nachId($id)];
};
$frei = fn(ReiseAblauf $a, int $id) => $a->freigeben($id, $a->stand($id));

// ---------- EÜR ----------
[$org, $admin, $reisen, $ablauf, $buchung, $anlegen, $r] = $welt('rkeuer', 'euer');
$zeilen = function (string $nummer) use ($pdo, $org): array {
    $s = $pdo->prepare('SELECT datum, typ, brutto, ust_satz, `text` FROM kbs_euer_buchungen WHERE org_id = ? ORDER BY id');
    $s->execute([$org]);
    return array_values(array_filter($s->fetchAll(), fn($z) => str_contains($z['text'], $nummer)));
};
// Stornos nennen nur den Beleg, sie zählen über storno_von_id mit
$summe = function (string $nummer) use ($pdo, $org): int {
    $s = $pdo->prepare('SELECT id, storno_von_id, typ, brutto, `text` FROM kbs_euer_buchungen WHERE org_id = ? ORDER BY id');
    $s->execute([$org]);
    $ids = [];
    $summe = 0;
    foreach ($s->fetchAll() as $z) {
        if (str_contains($z['text'], $nummer) || isset($ids[(int)$z['storno_von_id']])) {
            $ids[(int)$z['id']] = true;
            $summe += ($z['typ'] === 'ausgabe' ? 1 : -1) * Geld::ausDb($z['brutto']);
        }
    }
    return $summe;
};

$a = $anlegen([['betrag' => '190,00'], ['betrag' => '33,00', 'firma_bezahlt' => '1', 'art' => 'flug']]);
$frei($ablauf, $a);
pruefe($zeilen($r($a)['nummer']) === [], 'EÜR: Freigabe ohne Vorschuss bucht nichts');
pruefe($buchung->erstattung($a, '2026-03-10', 0) === true, 'Erstattung vermerkt');
pruefe($summe($r($a)['nummer']) === 19000 && count($zeilen($r($a)['nummer'])) === 1, 'Erstattung bucht den Betrag ohne die von der Firma bezahlten Posten');
pruefe($buchung->erstattung($a, '2026-03-10', 0) === false && count($zeilen($r($a)['nummer'])) === 1 && $r($a)['status'] === 'erledigt', 'Zweiter Aufruf bucht nichts');

$nr = $r($a)['nummer'];
$euer = new Euer($pdo, $org);
$konto = (int)$euer->konten(true)[0]['id'];
$kat = $euer->kategorieNachName('Reisekosten', 'ausgabe');
erwarteFehler(fn() => $euer->buchen(['datum' => '2026-03-10', 'typ' => 'ausgabe', 'konto_id' => $konto, 'kategorie_id' => $kat, 'text' => "Überweisung $nr", 'brutto' => 19000, 'ust_satz' => 0]),
    $nr, 'Freie Buchung mit Nummer und Betrag wird abgewiesen');
$pruefZeile = ['datum' => '2026-03-10', 'typ' => 'ausgabe', 'brutto' => 19000, 'text' => "Überweisung $nr"];
pruefe(ReiseGebucht::doppelt($pdo, $org, $pruefZeile['text'], 19000) !== null && ReiseGebucht::doppelt($pdo, $org, $pruefZeile['text'], 18000) === null, 'Importzeile: nur gleicher Betrag');
$euer->buchen(['datum' => '2026-03-10', 'typ' => 'ausgabe', 'konto_id' => $konto, 'kategorie_id' => $kat, 'text' => "Gebühr zu $nr", 'brutto' => 500, 'ust_satz' => 0]);
pruefe(true, 'Anderer Betrag mit Nummer bleibt erlaubt');

$buchung->erstattungZuruecknehmen($a);
pruefe($r($a)['erstattet_am'] === null && $r($a)['status'] === 'freigegeben' && $summe($nr) === 500, 'Vermerk zurückgenommen, Buchung storniert');
$frem = $euer->buchen(['datum' => '2026-03-11', 'typ' => 'ausgabe', 'konto_id' => $konto, 'kategorie_id' => $kat, 'text' => "Bank $nr", 'brutto' => 19000, 'ust_satz' => 0]);
erwarteFehler(fn() => $buchung->erstattung($a, '2026-03-11', 0), 'steht schon', 'Erst importiert, dann erstattet: Fehler');
pruefe($r($a)['erstattet_am'] === null, 'Vermerk bleibt aus');

$voll = $anlegen([['betrag' => '190,00']], [], '190,00');
$frei($ablauf, $voll);
pruefe($summe($r($voll)['nummer']) === 19000 && $r($voll)['status'] === 'erledigt', 'Vorschuss deckt genau: Ausgabe bei der Freigabe');
pruefe($zeilen($r($voll)['nummer'])[0]['datum'] === '2026-03-01', 'Vorschussanteil zum Datum des Vorschusses');

$teil = $anlegen([['betrag' => '107,00', 'steuer' => [7 => '107,00']], ['betrag' => '83,00', 'steuer' => [19 => '83,00']]], [], '50,00');
$frei($ablauf, $teil);
$n = $r($teil)['nummer'];
pruefe(array_map(fn($z) => [Geld::ausDb($z['brutto']), (int)$z['ust_satz']], $zeilen($n)) === [[2816, 7], [2184, 19]], 'Teilvorschuss anteilig je Satz');
$buchung->erstattung($teil, '2026-03-12', 0);
pruefe(array_map(fn($z) => [Geld::ausDb($z['brutto']), (int)$z['ust_satz']], array_slice($zeilen($n), 2)) === [[7884, 7], [6116, 19]], 'Erstattung bucht je Satz den Rest');

$gleich = $anlegen([['betrag' => '100,00']], [], '50,00');
$frei($ablauf, $gleich);
pruefe($buchung->erstattung($gleich, '2026-03-12', 0) === true && $summe($r($gleich)['nummer']) === 10000, 'Erstattung in Höhe der Freigabebuchung gelingt');

$viel = $anlegen([['betrag' => '30,00']], [], '50,00');
$frei($ablauf, $viel);
$n = $r($viel)['nummer'];
pruefe($summe($n) === 3000 && $r($viel)['status'] === 'freigegeben', 'Überschuss: nur der gedeckte Teil ist Ausgabe');
pruefe($buchung->rueckzahlung($viel, '2026-03-15', 0) === true && $summe($n) === 3000 && $r($viel)['status'] === 'erledigt', 'Rückzahlung: nur Vermerk');
pruefe($buchung->rueckzahlung($viel, '2026-03-15', 0) === false, 'Rückzahlung nur einmal');
$buchung->rueckzahlungZuruecknehmen($viel);
pruefe($r($viel)['rueckzahlung_am'] === null && $r($viel)['status'] === 'freigegeben', 'Rückzahlung zurücknehmen');

$ablauf->aufheben($voll, 'falsch');
pruefe($summe($r($voll)['nummer']) === 0 && $r($voll)['buchungen'] === '', 'Aufheben storniert alle Freigabebuchungen');

$inhaber = $anlegen([['betrag' => '10,00', 'datum' => '2026-03-02'], ['betrag' => '20,00', 'datum' => '2026-03-03']], ['personenart' => 'unternehmer', 'ohne_auszahlung' => '1']);
$frei($ablauf, $inhaber);
pruefe(array_map(fn($z) => [$z['datum'], Geld::ausDb($z['brutto'])], $zeilen($r($inhaber)['nummer'])) === [['2026-03-02', 1000], ['2026-03-03', 2000]], 'Inhaber ohne Überweisung: je Posten am Tag der Auslage');

$ohneKonto = $anlegen([['betrag' => '40,00']], [], '40,00');
$pdo->exec("UPDATE kbs_euer_konten SET aktiv = 0 WHERE org_id = $org");
erwarteFehler(fn() => $frei($ablauf, $ohneKonto), 'Konto', 'Ohne aktives Konto keine Freigabe');
pruefe($r($ohneKonto)['status'] === 'eingereicht' && $zeilen($r($ohneKonto)['nummer']) === [], 'Status und FIBU unverändert');

// ---------- Doppelte Buchführung ----------
[$org, $admin, $reisen, $ablauf, $buchung, $anlegen, $r] = $welt('rkdopp', 'doppik');
$rahmen = Kontenrahmen::fuerOrgId($pdo, $org);
$saldo = function (string $zweck) use ($pdo, $org, $rahmen): int {
    $s = $pdo->prepare('SELECT z.soll, z.haben FROM kbs_dp_zeilen z JOIN kbs_dp_buchungen b ON b.id = z.buchung_id JOIN kbs_dp_konten k ON k.id = z.konto_id WHERE b.org_id = ? AND k.nummer = ?');
    $s->execute([$org, $zweck === 'vst19' ? (new DpKonten($pdo, $org))->nachUstSchluessel('vst19')['nummer'] : Kontenrahmen::konto($rahmen, $zweck)]);
    return array_sum(array_map(fn($z) => Geld::ausDb($z['soll']) - Geld::ausDb($z['haben']), $s->fetchAll()));
};

$a = $anlegen([['betrag' => '119,00', 'steuer' => [19 => '119,00']], ['betrag' => '71,00']]);
$frei($ablauf, $a);
pruefe($saldo('reise_arbeitnehmer') === 17100 && $saldo('vst19') === 1900 && $saldo('verb_lohn') === -19000, 'Doppik: Aufwand und Vorsteuer gegen Verbindlichkeit');
$buchung->erstattung($a, '2026-03-10', 0);
pruefe($saldo('verb_lohn') === 0 && $saldo('bank') === -19000, 'Erstattung: Verbindlichkeit an Bank');
$belege = (int)$pdo->query("SELECT COUNT(*) FROM kbs_dp_buchungen WHERE org_id = $org")->fetchColumn();
pruefe($buchung->erstattung($a, '2026-03-10', 0) === false && (int)$pdo->query("SELECT COUNT(*) FROM kbs_dp_buchungen WHERE org_id = $org")->fetchColumn() === $belege, 'Kein zweites Mal');
$nr = $r($a)['nummer'];
erwarteFehler(fn() => (new DpBuchungen($pdo, $org))->buchen('2026-03-10', "Auszug $nr", [['konto' => Kontenrahmen::konto($rahmen, 'verb_lohn'), 'soll' => 19000], ['konto' => Kontenrahmen::konto($rahmen, 'bank'), 'haben' => 19000]]),
    $nr, 'Doppik: freie Buchung derselben Zahlung wird abgewiesen');

$e = $anlegen([['betrag' => '50,00']], ['personenart' => 'sonstige'], '80,00');
pruefe($saldo('forderung_personal') === 8000, 'Vorschuss: Forderung gegen Bank');
$frei($ablauf, $e);
pruefe($saldo('forderung_personal') === 3000 && $saldo('verb_reise') === 0, 'Vorschuss verrechnet, Rest bleibt Forderung');
$buchung->rueckzahlung($e, '2026-03-20', 0);
pruefe($saldo('forderung_personal') === 0, 'Rückzahlung: Bank gegen Forderung');
$buchung->rueckzahlungZuruecknehmen($e);
$ablauf->aufheben($e, 'x');
pruefe($saldo('forderung_personal') === 8000, 'Aufheben stellt die Vorschussforderung wieder her');
$reisen->vorschussSpeichern($e, '0', '', 0);
pruefe($saldo('forderung_personal') === 0, 'Vorschuss entfernt: storniert');

$jahre = new DpJahre($pdo, $org);
if ($jahre->fuerDatum('2025-03-04') === null) {
    $jahre->anlegen(2025);
}
$jahre->setzeSperre((int)$jahre->fuerDatum('2025-03-04')['id'], true);
$alt = $anlegen([['betrag' => '12,00', 'datum' => '2025-03-02']], ['beginn' => '2025-03-02T07:00', 'ende' => '2025-03-04T18:00']);
$frei($ablauf, $alt);
$s = $pdo->prepare('SELECT datum FROM kbs_dp_buchungen WHERE org_id = ? ORDER BY id DESC LIMIT 1');
$s->execute([$org]);
pruefe($s->fetchColumn() === date('Y-m-d'), 'Gesperrtes Geschäftsjahr: gebucht wird heute');
Mail::$abfangen = null;
