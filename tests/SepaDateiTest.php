<?php
// SEPA-Überweisungsdatei pain.001.001.09: Aufbau, Zeichensatz, ganz oder gar nicht, unverändert wiederholbar, Verwerfen
$pdo = Db::get();
$xsd = __DIR__ . '/fixtures/pain.001.001.09.xsd'; // nicht im Repository (ohne Lizenzangabe), siehe README
$gueltig = function (string $x, string $name) use ($xsd): void {
    $dom = new DOMDocument();
    pruefe($dom->loadXML($x) && $dom->documentElement->namespaceURI === 'urn:iso:std:iso:20022:tech:xsd:pain.001.001.09', "$name: gültiges XML");
    if (!is_file($xsd)) {
        echo "  (übersprungen: $name gegen das Schema – $xsd fehlt)\n";
        return;
    }
    pruefe($dom->schemaValidate($xsd), "$name: Schema erfüllt");
};

$auftraggeber = ['name' => 'Org', 'iban' => 'DE89370400440532013000', 'bic' => ''];
$posten = ['id' => 7, 'er_nummer' => 'ER-00001-2026', 'empfaenger' => 'Müller & <Söhne>', 'iban' => 'DE02500105170137075030', 'betrag_cent' => 11662, 'zweck' => 'R-1'];
$x = SepaDatei::xml('KBS-1-20261228-1', '2026-12-28T10:00:00', $auftraggeber, '2026-12-28', [$posten]);
$gueltig($x, 'Ein Posten');
pruefe(str_contains($x, '<CtrlSum>116.62</CtrlSum>') && str_contains($x, '<NbOfTxs>1</NbOfTxs>'), 'Summe und Anzahl');
pruefe(str_contains($x, '<EndToEndId>ER-00001-2026</EndToEndId>') && str_contains($x, '<Id>NOTPROVIDED</Id>') && str_contains($x, '<ChrgBr>SLEV</ChrgBr>'), 'ER-Nummer, ohne BIC, Entgeltregel');
pruefe(str_contains($x, 'Müller &amp; .Söhne.'), 'Umlaute und & bleiben, nicht zugelassene Zeichen werden ersetzt');
$y = SepaDatei::xml('KBS-1-20261228-2', '2026-12-28T10:00:00', ['bic' => 'COBADEFFXXX'] + $auftraggeber, '2026-12-28',
    [$posten, ['id' => 8, 'empfaenger' => str_repeat('Ä', 90), 'iban' => 'DE02120300000000202051', 'betrag_cent' => 5, 'zweck' => "Rén_1 – „x“\n" . str_repeat('z', 200)] + $posten]);
$gueltig($y, 'Zwei Posten mit BIC und Überlängen');
pruefe(str_contains($y, '<CtrlSum>116.67</CtrlSum>') && str_contains($y, '<NbOfTxs>2</NbOfTxs>') && str_contains($y, '<BICFI>COBADEFFXXX</BICFI>') && str_contains($y, '<Ustrd>Ren-1 - .x. zzz'), 'Zwei Posten: Summe, BIC, Zeichen ersetzt');

// An den Überweisungen
[$o, $u] = testOrg($pdo, 'sepa', 'euer', ['iban' => 'DE89370400440532013000']);
$lid = (new Lieferanten($pdo, $o))->anlegen(['firmenname' => 'Sepalieferant GmbH', 'iban' => 'DE02500105170137075030']);
$er = new Eingangsrechnungen($pdo, $o);
$ueb = new Ueberweisungen($pdo, $o);
$admin = (new Benutzer($pdo, $o))->nachId($u);
$neu = function (string $nr) use ($er, $ueb, $lid, $admin): int {
    $id = $er->speichern(null, ['kontakt_id' => $lid, 'rechnungsnummer' => $nr, 'datum' => date('Y-m-d'), 'netto' => '100,00', 'ust_satz' => '19']);
    $er->statusSetzen($id, 'geprueft');
    $er->statusSetzen($id, 'freigegeben');
    return $ueb->vorbereiten($id, $admin);
};
$wert = fn(int $uid, string $spalte) => $pdo->query("SELECT $spalte FROM kbs_einkauf_ueberweisungen WHERE id = $uid")->fetchColumn();
[$a, $b, $c] = [$neu('A-1'), $neu('B-1'), $neu('C-1')];
erwarteFehler(fn() => $ueb->dateiAnlegen([$a], ['rolle' => 'mitglied'] + $admin), 'Administrator', 'Nicht-Admin abgewiesen');
erwarteFehler(fn() => $ueb->dateiAnlegen([], $admin), 'auswählen', 'Ohne Auswahl keine Datei');
$ueb->qr($c, $admin);
erwarteFehler(fn() => $ueb->dateiAnlegen([$a, $c], $admin), 'QR-Code', 'Nach dem QR-Code in keine Datei');
pruefe($wert($a, 'weg') === null && (int)$pdo->query("SELECT COUNT(*) FROM kbs_einkauf_ueberweisungsdateien WHERE org_id = $o")->fetchColumn() === 0, 'Ganz oder gar nicht');

$d = $ueb->dateiAnlegen([$b, $a], $admin);
pruefe($wert($a, 'weg') === 'datei' && (int)$wert($b, 'datei_id') === $d, 'Posten hängen an der Datei');
$inhalt = $ueb->dateiInhalt($d, $admin);
$gueltig($inhalt['xml'], 'Datei aus der Suite');
pruefe(str_ends_with($inhalt['name'], '.xml') && str_contains($inhalt['xml'], '<CtrlSum>238.00</CtrlSum>') && str_contains($inhalt['xml'], 'ER-0000'), 'Name, Summe, ER-Nummern');
pruefe($ueb->dateiInhalt($d, $admin) === $inhalt, 'Zweiter Abruf liefert dasselbe XML');
$roh = (string)(new PDO('mysql:host=' . DB_HOST . ';dbname=' . KBS_TEST_DB . ';charset=utf8mb4', DB_USER, DB_PASS))->query("SELECT inhalt FROM kbs_einkauf_ueberweisungsdateien WHERE id = $d")->fetchColumn();
pruefe($roh !== '' && !str_contains($roh, 'DE02500105170137075030'), 'Dateiinhalt liegt verschlüsselt in der Datenbank');
erwarteFehler(fn() => $ueb->dateiInhalt($d, ['rolle' => 'mitglied'] + $admin), 'Administrator', 'Laden nur für Admins');
erwarteFehler(fn() => $ueb->qr($a, $admin), 'SEPA-Datei', 'In der Datei: kein QR-Code');
erwarteFehler(fn() => $ueb->dateiAnlegen([$a], $admin), 'SEPA-Datei', 'In keine zweite Datei');
[$o2, $u2] = testOrg($pdo, 'sepa-fremd', 'euer');
erwarteFehler(fn() => (new Ueberweisungen($pdo, $o2))->dateiInhalt($d, (new Benutzer($pdo, $o2))->nachId($u2)), 'nicht gefunden', 'Fremde Organisation sieht die Datei nicht');

// Verwerfen vor der Bestätigung: die ganze Datei
$ueb->verwerfen($a, $admin);
pruefe($wert($a, 'status') === 'verworfen' && $wert($b, 'status') === 'verworfen', 'Ohne bestätigten Posten: alle Posten verworfen');
erwarteFehler(fn() => $ueb->dateiInhalt($d, $admin), 'nicht mehr laden', 'Verworfene Datei ist nicht mehr ladbar');

// Nach einer Bestätigung gilt die Datei als eingereicht: nur der abgelehnte Posten wird verworfen
[$e, $f, $g] = [$neu('E-1'), $neu('F-1'), $neu('G-1')];
$d2 = $ueb->dateiAnlegen([$e, $f, $g], $admin);
try {
    $ueb->bestaetigen($e, date('Y-m-d'), $admin, null);
} catch (EingabeFehler) {
    // ohne Konten bleibt die Buchung offen
}
erwarteFehler(fn() => $ueb->dateiInhalt($d2, $admin), 'nicht mehr laden', 'Nach einer Bestätigung nicht mehr ladbar');
$ueb->verwerfen($f, $admin);
pruefe($wert($f, 'status') === 'verworfen' && $wert($g, 'status') === 'offen', 'Mit bestätigtem Posten: nur der eine verworfen');
