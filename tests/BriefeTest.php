<?php
// Geschäftsbriefe: speichern, Rechte, Empfänger aus Kontakten, kopieren, löschen
$pdo = Db::get();
[$o, $adminId] = testOrg($pdo, 'briefe');
[$fremdOrg, $fremdAdmin] = testOrg($pdo, 'briefe-fremd');
$orgZeile = (new Organisationen($pdo))->nachId($o);
$ben = new Benutzer($pdo, $o);
$a = $ben->einladen(['name' => 'Anna Autor', 'email' => 'anna@briefe.test', 'benutzername' => 'anna'], 'mitglied', $orgZeile, 'u', fn() => null);
$b = $ben->einladen(['name' => 'Bert Blick', 'email' => 'bert@briefe.test', 'benutzername' => 'bert'], 'mitglied', $orgZeile, 'u', fn() => null);
$alsA = new Briefe($pdo, $o, $a, false);
$alsB = new Briefe($pdo, $o, $b, false);
$alsAdmin = new Briefe($pdo, $o, $adminId, true);

$eingabe = ['empfaenger' => "Muster AG\nFrau Eva Muster\nHauptstraße 5\n90402 Nürnberg\n\n", 'betreff' => 'Unser Angebot Oktober', 'anrede' => 'Sehr geehrte Frau Muster,',
    'text' => "Absatz eins.\r\n\r\nAbsatz zwei.", 'gruss' => '', 'datum' => '2026-03-02', 'unterschrift' => '1'];
$id = $alsA->speichern(null, $eingabe);
$br = $alsA->finden($id);
pruefe($br !== null && $br['betreff'] === 'Unser Angebot Oktober' && $br['datum'] === '2026-03-02' && $br['status'] === 'entwurf'
    && $br['unterschrift'] === true && $br['benutzer_id'] === $a && $br['text'] === "Absatz eins.\n\nAbsatz zwei."
    && $br['empfaenger'] === "Muster AG\nFrau Eva Muster\nHauptstraße 5\n90402 Nürnberg", 'Speichern und Laden');
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
$roh = (string)$pdo->query("SELECT daten FROM kbs_briefe WHERE id = $id")->fetchColumn();
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TresorStatement::class]);
pruefe($roh !== '' && !str_contains($roh, 'Angebot'), 'Inhalt liegt verschlüsselt in der Datenbank');
$alsA->speichern($id, ['betreff' => 'Neuer Betreff'] + $eingabe);
pruefe($alsA->finden($id)['betreff'] === 'Neuer Betreff', 'Ändern');

pruefe($alsB->finden($id) === null && $alsB->liste() === [], 'Anderes Mitglied sieht den Brief nicht');
erwarteFehler(fn() => $alsB->speichern($id, $eingabe), 'nicht gefunden', 'Anderes Mitglied kann ihn nicht ändern');
erwarteFehler(fn() => $alsB->loeschen($id), 'nicht gefunden', 'Anderes Mitglied kann ihn nicht löschen');
pruefe($alsAdmin->finden($id) !== null && ($alsAdmin->liste()[0]['verfasser'] ?? '') === 'Anna Autor', 'Administrator sieht ihn samt Verfasser');
pruefe((new Briefe($pdo, $fremdOrg, $fremdAdmin, true))->finden($id) === null, 'Fremde Organisation sieht ihn nie');

erwarteFehler(fn() => $alsA->speichern(null, ['empfaenger' => str_repeat("Zeile\n", 7)] + $eingabe), 'Anschrift', 'Mehr als 6 Anschriftzeilen');
erwarteFehler(fn() => $alsA->speichern(null, ['empfaenger' => str_repeat('x', 61)] + $eingabe), 'Anschrift', 'Zu lange Anschriftzeile');
$mm80 = 80 * 2.834645;
$breit = new MinimalPdf();
erwarteFehler(fn() => $alsA->speichern(null, ['empfaenger' => str_repeat('W', 40)] + $eingabe), 'Anschrift', 'Zeile breiter als das Fenster (80 mm)');
$lang = (new Kontakte($pdo, $o))->speichern(null, ['typ' => 'firma', 'firmenname' => 'WWWWWWWWWWWWWWWWWWWW Informationstechnik und Organisationsberatung', 'strasse' => 'Weg 3', 'plz' => '90402', 'ort' => 'Nürnberg']);
pruefe(max(array_map(fn($z) => $breit->breite($z, 10.5), explode("\n", $alsA->vorbelegung($lang)['empfaenger']))) <= $mm80, 'Vorbelegung bricht nach Breite um');
$merker = [];
$neuEingabe = ['entwurf_token' => 'abc123', 'betreff' => 'Einmal'] + $eingabe;
$erst = $alsA->speichernEinmal(null, $neuEingabe, $merker);
pruefe($alsA->speichernEinmal(null, $neuEingabe, $merker) === $erst, 'Zweites Absenden desselben Formulars legt keinen zweiten Brief an');
pruefe($alsA->speichernEinmal(null, ['entwurf_token' => 'def456'] + $neuEingabe, $merker) !== $erst, 'Neues Formular legt einen neuen Brief an');
$alsA->loeschen($erst);
pruefe($alsA->speichernEinmal(null, $neuEingabe, $merker) !== $erst, 'Gelöschter Brief: Merker zählt nicht mehr');
erwarteFehler(fn() => $alsA->speichern(null, ['datum' => '2026-02-30'] + $eingabe), 'Datum', 'Ungültiges Datum');
erwarteFehler(fn() => $alsA->speichern(null, ['betreff' => str_repeat('b', 191)] + $eingabe), 'Betreff', 'Zu langer Betreff');

$kontakte = new Kontakte($pdo, $o);
$person = $kontakte->speichern(null, ['typ' => 'person', 'anrede' => 'Frau', 'vorname' => 'Ute', 'nachname' => 'Müller', 'strasse' => 'Ring 2', 'plz' => '91541', 'ort' => 'Rothenburg']);
$firma = $kontakte->speichern(null, ['typ' => 'firma', 'firmenname' => 'Gesellschaft für außerordentlich lange Firmenbezeichnungen und Beratung mbH', 'strasse' => 'Weg 3', 'plz' => '90402', 'ort' => 'Nürnberg']);
pruefe($alsA->vorbelegung($person) === ['empfaenger' => "Frau Ute Müller\nRing 2\n91541 Rothenburg", 'anrede' => 'Sehr geehrte Frau Müller,'], 'Vorbelegung Person');
$v = $alsA->vorbelegung($firma);
pruefe($v['anrede'] === 'Sehr geehrte Damen und Herren,' && max(array_map('mb_strlen', explode("\n", $v['empfaenger']))) <= 60, 'Vorbelegung Firma: lange Namen werden umbrochen');
erwarteFehler(fn() => (new Briefe($pdo, $fremdOrg, $fremdAdmin, true))->vorbelegung($person), 'nicht gefunden', 'Fremder Kontakt');
$mitKontakt = $alsA->speichern(null, ['kontakt_id' => (string)$person] + $eingabe);
pruefe($alsA->finden($mitKontakt)['kontakt_id'] === $person, 'Brief merkt sich den Kontakt');
$kontakte->loeschen($person);
pruefe($alsA->finden($mitKontakt)['kontakt_id'] === null && $alsA->finden($mitKontakt)['empfaenger'] !== '', 'Gelöschter Kontakt: Anschrift bleibt');

$kopie = $alsAdmin->kopieren($id);
$k = $alsAdmin->finden($kopie);
pruefe($k['benutzer_id'] === $adminId && $k['status'] === 'entwurf' && $k['datum'] === date('Y-m-d') && $k['betreff'] === 'Neuer Betreff', 'Kopie gehört dem Kopierenden');
$pdo->prepare("INSERT INTO kbs_brief_versand (org_id, brief_id, versendet_am, datei, sha256, erstellt_am) VALUES (?, ?, CURDATE(), 'x', ?, NOW())")
    ->execute([$o, $id, str_repeat('0', 64)]);
erwarteFehler(fn() => $alsA->loeschen($id), 'versendet', 'Versendete Briefe lassen sich nicht löschen');
$alsA->loeschen($mitKontakt);
pruefe($alsA->finden($mitKontakt) === null, 'Entwurf löschen');
