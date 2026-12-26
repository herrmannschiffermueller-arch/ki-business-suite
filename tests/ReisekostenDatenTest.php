<?php
// Reisekosten: Reisen, Posten, Belege und Rechte
declare(strict_types=1);
$pdo = Db::get();
$belegOrdner = sys_get_temp_dir() . '/kbs-reise-belege-test-' . getmypid();
ReiseBelege::setzeBasis($belegOrdner);

[$org, $admin] = testOrg($pdo, 'rkdat', 'euer');
$einladen = fn(string $k) => (new Benutzer($pdo, $org))->einladen(['name' => "Person $k", 'email' => "$k@rkdat.test", 'benutzername' => "$k-rkdat"],
    'mitglied', (new Organisationen($pdo))->nachId($org), 'u', fn() => null);
$anna = $einladen('anna');
$bert = $einladen('bert');
$alsAdmin = new Reisen($pdo, $org, $admin, true);
$alsAnna = new Reisen($pdo, $org, $anna, false);
$alsBert = new Reisen($pdo, $org, $bert, false);
$reise = ['anlass' => 'Messe', 'ziel' => 'Nürnberg', 'beginn' => '2026-03-02T07:00', 'ende' => '2026-03-04T18:00', 'land' => 'DE', 'personenart' => 'arbeitnehmer'];

$id = $alsAnna->speichern(null, $reise);
$r = $alsAnna->nachId($id);
pruefe($r['person_name'] === 'Person anna' && (int)$r['benutzer_id'] === $anna && $r['status'] === 'entwurf' && $r['ziel'] === 'Nürnberg', 'Mitglied legt eigene Reise an');
pruefe(str_starts_with((string)$pdo->query("SELECT HEX(ziel) FROM kbs_reisen WHERE id = $id")->fetchColumn(), strtoupper(bin2hex('kbs1:'))), 'Ziel liegt verschlüsselt in der Datenbank');
pruefe($alsBert->nachId($id) === null && $alsBert->liste() === [], 'Mitglied sieht fremde Reise nicht');
pruefe($alsAdmin->nachId($id) !== null && count($alsAdmin->liste()) === 1, 'Admin sieht alle Reisen');
erwarteFehler(fn() => $alsBert->speichern($id, $reise), 'nicht gefunden', 'Mitglied kann fremde Reise nicht ändern');
$fremd = $alsBert->speichern(null, ['benutzer_id' => $anna, 'person_name' => 'Jemand'] + $reise);
pruefe((int)$alsBert->nachId($fremd)['benutzer_id'] === $bert, 'Mitglied kann nicht für andere anlegen');
$extern = $alsAdmin->speichern(null, ['person_name' => 'Erika Ehrenamt', 'personenart' => 'sonstige', 'iban' => 'DE89 3704 0044 0532 0130 00'] + $reise);
$e = $alsAdmin->nachId($extern);
pruefe($e['person_name'] === 'Erika Ehrenamt' && $e['benutzer_id'] === null && $e['iban'] === 'DE89370400440532013000', 'Admin legt Reise nur mit Namen und IBAN an');
erwarteFehler(fn() => $alsAdmin->speichern(null, ['iban' => 'DE00 1234'] + $reise), 'IBAN', 'Ungültige IBAN wird abgewiesen');
erwarteFehler(fn() => $alsAnna->speichern(null, ['ende' => '2026-03-01T10:00'] + $reise), 'Ende liegt vor dem Beginn', 'Ende vor Beginn');
erwarteFehler(fn() => $alsAnna->speichern(null, ['ohne_auszahlung' => '1'] + $reise), 'Unternehmer', 'Ohne Auszahlung nicht für Arbeitnehmer');
erwarteFehler(fn() => $alsAnna->speichern(null, ['ohne_auszahlung' => '1', 'personenart' => 'sonstige'] + $reise), 'Unternehmer', 'Ohne Auszahlung nicht für Sonstige');

// ---------- Posten ----------
$km = $alsAnna->postenSpeichern($id, null, ['art' => 'km_pkw', 'datum' => '2026-03-02', 'km' => '300']);
$p = fn(int $pid, int $rid) => array_values(array_filter($alsAdmin->posten($rid), fn($z) => (int)$z['id'] === $pid))[0] ?? null;
pruefe((int)$p($km, $id)['betrag_cent'] === 9000 && (int)$p($km, $id)['satz_cent'] === 30, '300 km Pkw = 90,00 €');
$alsAdmin->einstellungenSpeichern(['km_pkw' => '0,35', 'km_motor' => '0,20', 'vma_8h' => '14,00', 'vma_24h' => '28,00', 'uebernachtung' => '20,00']);
$alsAnna->postenSpeichern($id, $km, ['art' => 'km_pkw', 'datum' => '2026-03-02', 'km' => '300']);
pruefe((int)$p($km, $id)['satz_cent'] === 30 && $alsAdmin->einstellungen()['km_pkw'] === 35, 'Satzänderung lässt erfassten Posten unverändert');
erwarteFehler(fn() => $alsAnna->einstellungenSpeichern([]), 'Administrator', 'Mitglied ändert keine Sätze');

$vma = $alsAnna->postenSpeichern($id, null, ['art' => 'verpflegung']);
pruefe((int)$p($vma, $id)['betrag_cent'] === 5600, 'Verpflegung berechnet');
erwarteFehler(fn() => $alsAnna->postenSpeichern($id, null, ['art' => 'verpflegung']), 'bereits', 'Verpflegung nur einmal je Reise');
$alsAnna->speichern($id, ['ende' => '2026-03-03T18:00', 'fruehstueck' => '1'] + $reise);
pruefe((int)$p($vma, $id)['betrag_cent'] === 2800 - 560, 'Verpflegung bei neuen Zeiten neu berechnet');

$nacht = $alsAnna->postenSpeichern($id, null, ['art' => 'uebernachtung_pauschale', 'datum' => '2026-03-02', 'naechte' => '1']);
pruefe((int)$p($nacht, $id)['betrag_cent'] === 2000, 'Übernachtungspauschale für Arbeitnehmer');
erwarteFehler(fn() => $alsAnna->speichern($id, ['personenart' => 'unternehmer'] + $reise), 'Übernachtungspauschale', 'Personenart passt nicht zur Pauschale');
foreach (['unternehmer', 'sonstige'] as $art) {
    $x = $alsAnna->speichern(null, ['personenart' => $art] + $reise);
    erwarteFehler(fn() => $alsAnna->postenSpeichern($x, null, ['art' => 'uebernachtung_pauschale', 'datum' => '2026-03-02', 'naechte' => '1']), 'Arbeitnehmer', "Keine Pauschale für $art");
}

$beleg = ['art' => 'parken', 'datum' => '2026-03-02', 'text' => 'Parkhaus', 'betrag' => '11,90'];
erwarteFehler(fn() => $alsAnna->postenSpeichern($id, null, ['waehrung' => 'CHF', 'original_betrag' => '20,00', 'betrag' => ''] + $beleg), 'Euro-Betrag', 'Fremdwährung ohne Euro-Betrag');
erwarteFehler(fn() => $alsAnna->postenSpeichern($id, null, ['auslandsbeleg' => '1', 'steuer' => [19 => '11,90']] + $beleg), 'ausländisch', 'Keine Vorsteuer aus ausländischem Beleg');
erwarteFehler(fn() => $alsAnna->postenSpeichern($id, null, ['waehrung' => 'CHF', 'original_betrag' => '20,00', 'steuer' => [19 => '11,90']] + $beleg), 'ausländisch', 'Keine Vorsteuer in Fremdwährung');
erwarteFehler(fn() => $alsAnna->postenSpeichern($id, null, ['steuer' => [19 => '10,00', 7 => '5,00']] + $beleg), 'übersteigen', 'Steueranteile über Brutto');
erwarteFehler(fn() => $alsAnna->postenSpeichern($id, null, ['steuer' => [16 => '5,00']] + $beleg), 'Steuersatz', 'Unbekannter Steuersatz');
$pdo->exec("UPDATE kbs_organisationen SET kleinunternehmer = 1 WHERE id = $org");
erwarteFehler(fn() => $alsAnna->postenSpeichern($id, null, ['steuer' => [19 => '11,90']] + $beleg), 'Kleinunternehmer', 'Kleinunternehmer ohne Vorsteuer');
$pdo->exec("UPDATE kbs_organisationen SET kleinunternehmer = 0 WHERE id = $org");
$ausland = $alsAnna->speichern(null, ['land' => 'CH'] + $reise);
$park = $alsAnna->postenSpeichern($ausland, null, ['steuer' => [19 => '11,90']] + $beleg);
pruefe($p($park, $ausland)['steuer'] === [19 => 1190], 'Inlandsbeleg auf Auslandsreise trägt Steuer');
erwarteFehler(fn() => $alsAnna->postenSpeichern($ausland, null, ['art' => 'verpflegung']), 'Tagessätze', 'Ausland ohne eingetragene Sätze');
$alsAnna->speichern($ausland, ['land' => 'CH', 'vma_8h_ausland' => '40,00', 'vma_24h_ausland' => '60,00'] + $reise);
$vmaCh = $alsAnna->postenSpeichern($ausland, null, ['art' => 'verpflegung']);
pruefe((int)$p($vmaCh, $ausland)['betrag_cent'] === 14000, 'Auslandssätze gelten');

// ---------- Belege ----------
$pdf = "%PDF-1.4\n%Beleg\n%%EOF\n";
$b = $alsAnna->belegSpeichern($id, $km, $pdf, 'tank.pdf');
pruefe($alsAnna->belegLesen($id, $b)['inhalt'] === $pdf && $p($km, $id)['belege'][0]['name'] === 'tank.pdf', 'Beleg gespeichert und gelesen');
$datei = glob("$belegOrdner/$org/*.bin")[0];
pruefe(!str_contains((string)file_get_contents($datei), '%Beleg'), 'Beleg liegt verschlüsselt auf der Platte');
erwarteFehler(fn() => $alsBert->belegLesen($id, $b), 'nicht gefunden', 'Fremder Beleg nicht lesbar');
erwarteFehler(fn() => $alsAnna->belegSpeichern($id, $km, "<?php echo 1;\n", 'x.php'), 'PDF', 'Nur PDF und Bilder');
$alsAnna->postenLoeschen($id, $km);
pruefe($p($km, $id) === null && glob("$belegOrdner/$org/*.bin") === [], 'Posten löschen entfernt auch die Belegdatei');

// ---------- Vorschuss, Löschen ----------
erwarteFehler(fn() => $alsAnna->vorschussSpeichern($id, '50,00', '2026-03-01', 0), 'Administrator', 'Mitglied trägt keinen Vorschuss ein');
$alsAdmin->vorschussSpeichern($id, '50,00', '2026-03-01', 0);
pruefe($alsAdmin->nachId($id)['nummer'] === 'RK-00001-2026' && (int)$alsAdmin->nachId($id)['vorschuss_cent'] === 5000, 'Vorschuss vergibt die Nummer');
erwarteFehler(fn() => $alsAnna->loeschen($id), 'Vorschuss', 'Entwurf mit Vorschuss bleibt');
$weg = $alsAnna->speichern(null, $reise);
erwarteFehler(fn() => $alsBert->loeschen($weg), 'nicht gefunden', 'Fremden Entwurf nicht löschen');
$alsAnna->loeschen($weg);
pruefe($alsAdmin->nachId($weg) === null, 'Ersteller löscht seinen Entwurf');
$pdo->exec("UPDATE kbs_reisen SET status = 'eingereicht' WHERE id = $ausland");
erwarteFehler(fn() => $alsAnna->loeschen($ausland), 'Entwürfe', 'Eingereichtes ist nicht löschbar');
erwarteFehler(fn() => $alsAnna->postenSpeichern($ausland, null, $beleg), 'gesperrt', 'Eingereichtes ist gesperrt');
$pdo->exec("UPDATE kbs_reisen SET status = 'freigegeben' WHERE id = $ausland");
erwarteFehler(fn() => $alsAdmin->vorschussSpeichern($ausland, '10,00', '2026-03-01', 0), 'Freigabe', 'Kein Vorschuss nach der Freigabe');

(new Benutzer($pdo, $org))->loeschen($anna, $admin, (new Organisationen($pdo))->nachId($org), fn() => null);
$nach = $alsAdmin->nachId($id);
pruefe($nach !== null && $nach['person_name'] === 'Person anna' && $nach['benutzer_id'] === null, 'Reise bleibt nach dem Löschen des Benutzers');

ReiseBelege::dateienDerOrganisationLoeschen($org);
@rmdir($belegOrdner);
ReiseBelege::setzeBasis(null);
