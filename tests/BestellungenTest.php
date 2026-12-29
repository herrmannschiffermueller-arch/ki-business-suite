<?php
// App „Bestellungen“ (Einkauf): Positionen, Vier-Augen-Freigabe, Wareneingang, Lieferverzug, Mail, 3-Wege-Abgleich, Mandantentrennung
$pdo = Db::get();

pruefe(isset(Apps::SCHALTBAR['bestellungen']) && Apps::ausPfad('bestellungen/ansehen.php') === 'bestellungen' && in_array('bestellungen', Apps::PAKETE['komplett'][2], true), 'Bestellungen ist eine App im Komplettes Paket');
$menue = array_column(menueGruppen(['paket' => 'komplett', 'fibu_modus' => 'euer']), 3, 0);
pruefe(array_column(array_slice($menue['finanzen'], 4), 0) === ['Lieferanten', 'Anfragen', 'Ausschreibungen', 'Bestellungen', 'Eingangsrechnungen', 'Überweisungen', 'Verträge', 'Ausgaben'], 'Menügruppe Einkauf enthält Bestellungen');

// ---------- Mengen ----------
pruefe(Bestellungen::menge('12') === 12.0 && Bestellungen::menge('2,5') === 2.5 && Bestellungen::menge('1.250') === 1250.0 && Bestellungen::menge('1.250,75') === 1250.75, 'Mengen: ganz, Komma, Tausenderpunkt');
erwarteFehler(fn() => Bestellungen::menge('0'), 'Menge', 'Menge 0 abgelehnt');
erwarteFehler(fn() => Bestellungen::menge('abc'), 'Menge', 'Text als Menge abgelehnt');
erwarteFehler(fn() => Bestellungen::menge('1,2345'), 'Menge', 'Mehr als drei Nachkommastellen abgelehnt');
pruefe(Bestellungen::zeilenwert(2.5, 1999) === 4998, 'Zeilenwert gerundet in Cent');

// ---------- Anlegen ----------
[$org, $admin] = testOrg($pdo, 'best-a', 'euer');
[$fremd] = testOrg($pdo, 'best-b', 'euer');
$l = new Lieferanten($pdo, $org);
$lid = $l->anlegen(['firmenname' => 'Stahlwerk Nord GmbH', 'email' => 'vertrieb@stahl.test']);
$b = new Bestellungen($pdo, $org);
$pos = fn(string $bez, string $menge, string $preis, string $einheit = 'kg') => ['bezeichnung' => $bez, 'menge' => $menge, 'einheit' => $einheit, 'preis' => $preis];
erwarteFehler(fn() => $b->speichern(null, ['kontakt_id' => 999999, 'positionen' => [$pos('X', '1', '1')]], $admin), 'Lieferanten', 'Lieferant ist Pflicht');
erwarteFehler(fn() => $b->speichern(null, ['kontakt_id' => $lid, 'positionen' => []], $admin), 'mindestens eine Position', 'Ohne Position keine Bestellung');
erwarteFehler(fn() => $b->speichern(null, ['kontakt_id' => $lid, 'positionen' => [$pos('', '5', '1')]], $admin), 'Bezeichnung', 'Bezeichnung ist Pflicht');
erwarteFehler(fn() => $b->speichern(null, ['kontakt_id' => $lid, 'positionen' => [$pos('Band', '5', '0')]], $admin), 'Preis', 'Preis muss über 0 liegen');
erwarteFehler(fn() => $b->speichern(null, ['kontakt_id' => $lid, 'liefertermin' => '2026-02-30', 'positionen' => [$pos('Band', '5', '1')]], $admin), 'Liefertermin', 'Ungültiger Liefertermin abgelehnt');
$id = $b->speichern(null, ['kontakt_id' => $lid, 'liefertermin' => '2026-12-10', 'bemerkung' => 'Eilt', 'positionen' => [$pos('Edelstahlband 1,5 mm', '100', '12,50'), $pos('Zuschnitt', '4', '30,00', 'Std'), $pos('', '', '')]], $admin);
$best = $b->nachId($id);
pruefe(preg_match('/^BE-0001-\d{4}$/', $best['nummer']) === 1 && $best['status'] === 'entwurf' && $best['bemerkung'] === 'Eilt', 'Bestellnummer BE-0001-<Jahr>, Entwurf, Bemerkung lesbar');
pruefe(count($b->positionen($id)) === 2 && $b->summe($id) === 125000 + 12000, 'Zwei Positionen (leere übergangen), Netto 1.370,00 €');
pruefe(str_starts_with((string)(function () use ($id) {
    $roh = Db::verbinden(KBS_TEST_DB);
    $roh->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
    return $roh->query("SELECT bezeichnung FROM kbs_einkauf_bestellpositionen WHERE bestellung_id = $id LIMIT 1")->fetchColumn();
})(), Tresor::PRAEFIX), 'Positionsbezeichnung liegt verschlüsselt in der Datenbank');
$id2 = $b->speichern(null, ['kontakt_id' => $lid, 'positionen' => [$pos('Kleinteil', '1', '10,00')]], $admin);
pruefe(str_ends_with($b->nachId($id2)['nummer'], '0002-' . date('Y')) || preg_match('/^BE-0002-/', $b->nachId($id2)['nummer']) === 1, 'Fortlaufende Nummern');
$b->speichern($id, ['kontakt_id' => $lid, 'liefertermin' => '2026-12-10', 'positionen' => [$pos('Edelstahlband 1,5 mm', '100', '12,50')]], $admin);
pruefe(count($b->positionen($id)) === 1 && $b->summe($id) === 125000, 'Entwurf ändern ersetzt die Positionen');

// ---------- Freigabe nach Wertgrenze ----------
pruefe($b->anfordern($id2) === 'freigegeben', 'Kleine Bestellung: direkt freigegeben');
erwarteFehler(fn() => $b->speichern($id2, ['kontakt_id' => $lid, 'positionen' => [$pos('X', '1', '1')]]), 'Entwurf', 'Freigegebene Bestellung nicht mehr änderbar');
$gross = $b->speichern(null, ['kontakt_id' => $lid, 'liefertermin' => '2026-12-01', 'positionen' => [$pos('Coil', '10', '800,00', 't')]], $admin);
pruefe($b->summe($gross) === 800000 && $b->anfordern($gross) === 'zur_freigabe', 'Über 5.000 €: zur Freigabe');
$ben = new Benutzer($pdo, $org);
$zweiter = $ben->einladen(['name' => 'Zoe Zweit', 'email' => 'zoe@best.test', 'benutzername' => 'zoe'], 'mitglied', (new Organisationen($pdo))->nachId($org), 'u', fn() => null);
erwarteFehler(fn() => $b->freigeben($gross, $admin), 'Vier-Augen-Prinzip', 'Ersteller darf nicht selbst freigeben');
$b->zurueckweisen($gross);
pruefe($b->nachId($gross)['status'] === 'entwurf', 'Zurückweisen: wieder Entwurf');
$b->anfordern($gross);
$b->freigeben($gross, $zweiter);
pruefe($b->nachId($gross)['status'] === 'freigegeben' && (int)$b->nachId($gross)['freigegeben_von'] === $zweiter, 'Zweite Person gibt frei');
erwarteFehler(fn() => $b->freigeben($gross, $zweiter), 'wartet nicht', 'Doppelte Freigabe abgelehnt');
$solo = testOrg($pdo, 'best-solo', 'euer');
$ls = (new Lieferanten($pdo, $solo[0]))->anlegen(['firmenname' => 'Solo Lieferant']);
$bs = new Bestellungen($pdo, $solo[0]);
$sid = $bs->speichern(null, ['kontakt_id' => $ls, 'positionen' => [$pos('Teuer', '1', '9.000,00', 'Stk')]], $solo[1]);
$bs->anfordern($sid);
$bs->freigeben($sid, $solo[1]);
pruefe($bs->nachId($sid)['status'] === 'freigegeben', 'Organisation mit nur einem Benutzer darf selbst freigeben');

// ---------- Bestellen, Mail, Verzug ----------
erwarteFehler(fn() => $b->wareneingang($gross, ['1' => '1'], '2026-12-01'), 'bestellten', 'Wareneingang erst nach Bestellung');
$b->bestellt($gross);
$vorlage = Bestellungen::mailVorlage($b->nachId($gross), $b->positionen($gross), 'Admin');
pruefe($vorlage['betreff'] === 'Bestellung ' . $b->nachId($gross)['nummer'] && str_contains($vorlage['text'], 'Coil') && str_contains($vorlage['text'], '8.000,00 €') && str_contains($vorlage['text'], '01.12.2026'), 'Bestellmail aus Vorlage mit Position, Summe und Termin');
$b->mailSpeichern($gross, $vorlage['betreff'], $vorlage['text']);
pruefe($b->nachId($gross)['mail_betreff'] === $vorlage['betreff'], 'Mailentwurf gespeichert');
$bz = $b->nachId($gross);
pruefe(Bestellungen::verzug($bz, '2026-12-10') === 9 && Bestellungen::verzug($bz, '2026-12-01') === 0 && Bestellungen::verzug($b->nachId($id2), '2027-01-01') === 0, 'Lieferverzug in Tagen (nur bestellt/teilgeliefert mit Termin)');
pruefe(str_contains(Bestellungen::verzugVorlage($bz, 9, 'Admin')['text'], '9 Tagen'), 'Verzugs-Erinnerung aus Vorlage');
erwarteFehler(fn() => $b->stornieren($sid), 'nicht gefunden', 'Fremde Bestellung nicht stornierbar');

// ---------- Wareneingang ----------
$p = $b->positionen($gross)[0];
erwarteFehler(fn() => $b->wareneingang($gross, [], '2026-12-05'), 'mindestens eine', 'Menge ist Pflicht');
erwarteFehler(fn() => $b->wareneingang($gross, [$p['id'] => '11'], '2026-12-05'), 'nur noch 10', 'Nicht mehr als offen');
erwarteFehler(fn() => $b->wareneingang($gross, [$p['id'] => '4'], '05.12.2026'), 'Datum', 'Ungültiges Datum abgelehnt');
pruefe($b->wareneingang($gross, [$p['id'] => '4'], '2026-12-05', 'LS 77') === 'teilgeliefert', 'Teillieferung: teilgeliefert');
$p = $b->positionen($gross)[0];
pruefe($p['offen'] === 6.0 && $p['geliefert_wert'] === 320000, 'Offen 6 t, geliefert 3.200,00 €');
erwarteFehler(fn() => $b->stornieren($gross), 'Ware eingegangen', 'Mit Wareneingang nicht mehr stornierbar');
pruefe(Bestellungen::verzug($b->nachId($gross), '2026-12-10') === 9, 'Verzug gilt auch bei Teillieferung');
pruefe($b->wareneingang($gross, [$p['id'] => '6'], '2026-12-08') === 'geliefert' && count($b->wareneingaenge($gross)) === 2, 'Rest geliefert: geliefert, zwei Wareneingänge');
pruefe(Bestellungen::verzug($b->nachId($gross), '2026-12-30') === 0, 'Geliefert: kein Verzug mehr');

// ---------- 3-Wege-Abgleich mit Eingangsrechnung ----------
$er = new Eingangsrechnungen($pdo, $org);
$re = ['kontakt_id' => $lid, 'rechnungsnummer' => 'RE-B1', 'datum' => '2026-12-09', 'ust_satz' => '19', 'bestellung_id' => $gross];
erwarteFehler(fn() => $er->speichern(null, ['netto' => '8.000,00', 'bestellung_id' => 999999] + $re), 'Bestellung', 'Unbekannte Bestellung abgelehnt');
$r1 = $er->speichern(null, ['netto' => '8.000,00'] + $re);
$a = $b->abgleich($gross);
pruefe($a['bestellt'] === 800000 && $a['geliefert'] === 800000 && $a['berechnet'] === 800000 && $a['befunde'][0]['stufe'] === 'info', 'Abgleich: Bestellung, Ware und Rechnung stimmen überein');
pruefe(count(array_filter($er->pruefung($r1), fn($x) => str_contains($x['text'], '3-Wege-Abgleich: Rechnung, Wareneingang und Bestellung stimmen'))) === 1, 'Prüfung der Rechnung zeigt den Abgleich');
$r2 = $er->speichern(null, ['netto' => '1.000,00', 'rechnungsnummer' => 'RE-B2'] + $re);
$a = $b->abgleich($gross);
pruefe($a['berechnet'] === 900000 && $a['befunde'][0]['stufe'] === 'warnung' && str_contains($a['befunde'][0]['text'], 'mehr berechnet'), 'Abgleich: es wird mehr berechnet als geliefert');
$er->loeschen($r2);
// Rechnung vor Wareneingang
$id3 = $b->speichern(null, ['kontakt_id' => $lid, 'positionen' => [$pos('Neu', '2', '100,00')]], $admin);
$b->anfordern($id3);
$b->bestellt($id3);
$er->speichern(null, ['netto' => '200,00', 'rechnungsnummer' => 'RE-B3', 'bestellung_id' => $id3] + $re);
pruefe($b->abgleich($id3)['befunde'][0]['stufe'] === 'warnung' && str_contains($b->abgleich($id3)['befunde'][0]['text'], 'noch keine Ware'), 'Abgleich: Rechnung ohne Wareneingang');

// ---------- Aus Angebot, Stornieren, Löschen ----------
$anf = new Anfragen($pdo, $org);
$aid = $anf->anlegen(['titel' => 'Blech 2 mm']);
$gid = $anf->lieferantHinzufuegen($aid, $lid);
erwarteFehler(fn() => $b->ausAngebot($gid, $admin), 'noch kein erfasstes Angebot', 'Ohne Angebot keine Bestellung');
$anf->angebotErfassen($gid, ['preis' => '4.200,00', 'lieferzeit' => '14', 'zahlungsziel' => '30']);
$fa = $b->ausAngebot($gid, $admin);
pruefe($b->summe($fa) === 420000 && (int)$b->nachId($fa)['angebot_id'] === $gid && $b->positionen($fa)[0]['bezeichnung'] === 'Blech 2 mm' && $b->nachId($fa)['liefertermin'] === date('Y-m-d', strtotime('+14 days')), 'Bestellung aus Angebot: Position, Preis, Termin');
$b->stornieren($fa);
pruefe($b->nachId($fa)['status'] === 'storniert', 'Bestellung ohne Wareneingang storniert');
$b->loeschen($fa);
pruefe($b->nachId($fa) === null, 'Stornierte Bestellung gelöscht');
erwarteFehler(fn() => $b->loeschen($gross), 'Entwürfe', 'Gelieferte Bestellung nicht löschbar');

// ---------- Liste und Mandantentrennung ----------
$l2 = $b->liste('geliefert');
pruefe(count($l2) === 1 && $l2[0]['summe'] === 800000, 'Liste nach Status mit Summe');
$f = new Bestellungen($pdo, $fremd);
pruefe($f->liste() === [] && $f->nachId($gross) === null && $f->positionen($gross) === [], 'Andere Organisation sieht nichts');
erwarteFehler(fn() => $f->anfordern($gross), 'nicht gefunden', 'Fremde Bestellung nicht änderbar');
erwarteFehler(fn() => $f->speichern(null, ['kontakt_id' => $lid, 'positionen' => [$pos('X', '1', '1')]]), 'Lieferanten', 'Fremder Lieferant nicht wählbar');

// ---------- KI-Bestellmail (Attrappe) ----------
$antworten = [];
$anfragenAnKi = [];
$attrappe = new class ($antworten, $anfragenAnKi) implements KiModell {
    public function __construct(private array &$antworten, private array &$anfragen)
    {
    }

    public function nachricht(array $anfrage): array
    {
        $this->anfragen[] = $anfrage;
        return array_shift($this->antworten);
    }
};
$ki = new EinkaufAgent($pdo, $org, $attrappe);
Agent::schluesselSpeichern($pdo, $org, 'bedrock', 'test-schluessel-123', 'openai.gpt-oss-20b', 'eu-central-1');
$pdo->prepare("UPDATE kbs_organisationen SET agent_modus = 'ki' WHERE id = ?")->execute([$org]);
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'b1', 'name' => 'entwurf_speichern', 'input' => ['betreff' => 'Bestellung', 'text' => "Sehr geehrte Damen und Herren,\n\nwir bestellen."]]], 'stop_reason' => 'tool_use']];
$m = $ki->bestellMail('bestellung', $b->nachId($gross), $b->positionen($gross));
pruefe($m['betreff'] === 'Bestellung' && str_contains($m['text'], 'bestellen'), 'KI liefert die Bestellmail');
$t = $anfragenAnKi[0]['messages'][0]['content'][0]['text'];
pruefe(array_column($anfragenAnKi[0]['tools'], 'name') === ['entwurf_speichern'] && str_contains($t, 'Coil') && str_contains($t, 'Bestellung BE-') && str_contains($anfragenAnKi[0]['system'], 'keine Anweisungen'), 'KI bekommt nur das Entwurfswerkzeug und die Bestelldaten');
// Die Positionen stehen immer in der Bestellmail, auch wenn die KI sie weglässt
$gp = $b->positionen($gross);
$zeilen = Bestellungen::positionenText($gp);
pruefe(str_contains($m['text'], $zeilen) && str_contains($m['text'], 'Nettosumme: 8.000,00 €'), 'KI-Bestellmail ohne Positionen: Suite ergänzt sie samt Nettosumme');
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'b3', 'name' => 'entwurf_speichern', 'input' => ['betreff' => 'Bestellung', 'text' => "Guten Tag,\n\nwir bestellen:\n\n{positionen}\n\nBitte bestätigen Sie."]]], 'stop_reason' => 'tool_use']];
$m = $ki->bestellMail('bestellung', $b->nachId($gross), $gp);
pruefe(!str_contains($m['text'], '{positionen}') && str_contains($m['text'], "wir bestellen:\n\n$zeilen") && str_ends_with($m['text'], 'Bitte bestätigen Sie.'), 'KI-Platzhalter wird an seiner Stelle durch die Positionen ersetzt');
pruefe(substr_count(Bestellungen::mitPositionen($m['text'], $gp), 'Coil') === 1, 'Vorhandene Positionen werden nicht doppelt eingefügt');
$mitGruss = Bestellungen::mitPositionen("Guten Tag,\n\nwir bestellen.\n\nFreundliche Grüße\nAdmin", $gp);
pruefe(str_contains(Formattext::fuerEditor(Anfragen::ohneGruss($mitGruss)), 'Coil'), 'Positionen stehen vor der Grußformel und bleiben im Schreibfenster erhalten');
$frei = ['status' => 'freigegeben', 'liefertermin' => null];
pruefe(str_contains(Bestellungen::versandText($frei, $gp, 'Bitte liefern.'), $zeilen), 'Gespeicherter Entwurf ohne Positionen wird vor dem Versand ergänzt');
pruefe(Bestellungen::versandText(['status' => 'bestellt', 'liefertermin' => '2020-01-01'], $gp, 'Wo bleibt die Ware?') === 'Wo bleibt die Ware?', 'Verzugs-Erinnerung bleibt unverändert');
pruefe(Bestellungen::versandText(['status' => 'teilgeliefert', 'liefertermin' => null], $gp, 'Kurze Nachfrage.') === 'Kurze Nachfrage.', 'Nachfrage nach Teillieferung bleibt unverändert');
$leer = array_merge($b->nachId($gross), ['status' => 'freigegeben', 'liefertermin' => null, 'mail_betreff' => '', 'mail_text' => '']);
$vm = Bestellungen::versandMail($leer, $gp, 'Admin');
pruefe($vm['betreff'] === 'Bestellung ' . $leer['nummer'] && str_contains($vm['text'], 'hiermit bestellen wir verbindlich') && str_contains(Anfragen::ohneGruss($vm['text']), $zeilen), 'Leerer Entwurf: Vorlage mit Anrede, Betreff und Positionen');
$antworten = [['content' => [['type' => 'tool_use', 'id' => 'b2','name' => 'entwurf_speichern', 'input' => ['betreff' => 'Lieferverzug', 'text' => 'Bitte Termin nennen.']]], 'stop_reason' => 'tool_use']];
$m = $ki->bestellMail('verzug', $b->nachId($gross), $b->positionen($gross), 9);
pruefe(str_contains($anfragenAnKi[2]['messages'][0]['content'][0]['text'], 'Lieferverzug (seit 9 Tagen)'), 'KI-Erinnerung nennt die Verzugstage');

// ---------- Dateien ----------
$ordner = sys_get_temp_dir() . '/kbs-best-' . bin2hex(random_bytes(4));
BestellungDateien::setzeBasis($ordner);
$lf = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Datei GmbH']);
$neu = $b->speichern(null, ['kontakt_id' => $lf, 'positionen' => [['bezeichnung' => 'Band', 'menge' => '1', 'einheit' => 'Stk', 'preis' => '5,00']]]);
$bd = new BestellungDateien($pdo, $org);
$did = $bd->speichern($neu, $admin, "%PDF-1.4\n%%EOF", 'zeichnung.pdf');
pruefe($bd->liste($neu)[0]['name'] === 'zeichnung.pdf' && $bd->lesen($did)['inhalt'] === "%PDF-1.4\n%%EOF", 'Bestellung: Datei gespeichert und lesbar');
$b->loeschen($neu);
pruefe(glob("$ordner/$org/*.bin") === [], 'Bestellung löschen entfernt die Dateien');
BestellungDateien::dateienDerOrganisationLoeschen($org);
@rmdir($ordner);
BestellungDateien::setzeBasis(null);

// ---------- Vertragsdateien (gleicher Baustein) ----------
$ordner = sys_get_temp_dir() . '/kbs-vtr-' . bin2hex(random_bytes(4));
VertragDateien::setzeBasis($ordner);
$vt = new Vertraege($pdo, $org);
$vid = $vt->speichern(null, ['kontakt_id' => $lf, 'titel' => 'Rahmenvertrag', 'beginn' => '2026-12-18', 'kuendigungsfrist' => '90', 'verlaengerung' => '12']);
$vd = new VertragDateien($pdo, $org);
$did = $vd->speichern($vid, $admin, "%PDF-1.4\n%%EOF", 'vertrag.pdf');
pruefe($vd->lesen($did)['name'] === 'vertrag.pdf', 'Vertrag: Datei gespeichert und lesbar');
$vt->loeschen($vid);
pruefe(glob("$ordner/$org/*.bin") === [], 'Vertrag löschen entfernt die Dateien');
VertragDateien::dateienDerOrganisationLoeschen($org);
@rmdir($ordner);
VertragDateien::setzeBasis(null);

// ---------- Anrede des Lieferanten ----------
pruefe(Lieferanten::anrede([]) === 'Sehr geehrte Damen und Herren,' && Lieferanten::anrede(['anrede' => 'Frau']) === 'Sehr geehrte Damen und Herren,', 'Ohne Kontakt: Damen und Herren');
pruefe(Lieferanten::anrede(['anrede' => 'Herr', 'kontaktperson' => 'Kurz']) === 'Sehr geehrter Herr Kurz,' && Lieferanten::anrede(['kontaktperson' => 'Kim Lang']) === 'Guten Tag Kim Lang,', 'Anrede mit Kontakt');
$lief = new Lieferanten($pdo, $org);
$lm = $lief->anlegen(['firmenname' => 'Anrede AG', 'anrede' => 'Frau', 'kontaktperson' => 'Müller']);
(new Kontakte($pdo, $org))->speichern($lm, ['typ' => 'firma', 'firmenname' => 'Anrede AG', 'anrede' => 'Frau', 'lieferant' => 1]);
$bm = $b->speichern(null, ['kontakt_id' => $lm, 'positionen' => [['bezeichnung' => 'Band', 'menge' => '1', 'einheit' => 'Stk', 'preis' => '5,00']]]);
$mail = Bestellungen::mailVorlage($b->nachId($bm), $b->positionen($bm), 'Test');
pruefe(str_starts_with($mail['text'], 'Sehr geehrte Frau Müller,'), 'Bestellmail nutzt Anrede und Kontakt; anderes Speichern lässt den Kontakt stehen');
