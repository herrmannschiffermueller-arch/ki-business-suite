<?php
// Debitoren und Kreditoren: Zuordnung, Listenfilter, Menü, Bewertung und Vorschlag für das Zahlungsverhalten
$pdo = Db::get();

// ---------- Zuordnung ----------
pruefe(Kontakte::kennzeichen('debitor', true) === ['kunde' => 1, 'lieferant' => 0, 'partner' => 1]
    && Kontakte::kennzeichen('beide', false) === ['kunde' => 1, 'lieferant' => 1, 'partner' => 0]
    && Kontakte::kennzeichen('partner', false) === ['kunde' => 0, 'lieferant' => 0, 'partner' => 1]
    && Kontakte::kennzeichen('sonstige', true) === ['kunde' => 0, 'lieferant' => 0, 'partner' => 0], 'Zuordnung wird auf die drei Kennzeichen abgebildet');
pruefe(Kontakte::zuordnung(['kunde' => 1, 'lieferant' => 1, 'partner' => 0]) === 'beide' && Kontakte::zuordnung(['kunde' => 0, 'lieferant' => 1, 'partner' => 1]) === 'kreditor'
    && Kontakte::zuordnung(['kunde' => 0, 'lieferant' => 0, 'partner' => 1]) === 'partner' && Kontakte::zuordnung(['kunde' => 0, 'lieferant' => 0, 'partner' => 0]) === 'sonstige', 'Kennzeichen ergeben die Zuordnung');

// ---------- Listenfilter ----------
[$org] = testOrg($pdo, 'deb-a', 'euer');
$k = new Kontakte($pdo, $org);
$deb = $k->speichern(null, ['typ' => 'firma', 'firmenname' => 'Debitor AG', 'kunde' => 1]);
$kred = $k->speichern(null, ['typ' => 'firma', 'firmenname' => 'Kreditor AG', 'lieferant' => 1]);
$solo = $k->speichern(null, ['typ' => 'person', 'nachname' => 'Solo', 'kunde' => 1, 'lieferant' => 1]);
$mit = $k->speichern(null, ['typ' => 'person', 'nachname' => 'Angestellt', 'firma_id' => $deb]);
$par = $k->speichern(null, ['typ' => 'firma', 'firmenname' => 'Partner AG', 'partner' => 1]);
$son = $k->speichern(null, ['typ' => 'firma', 'firmenname' => 'Sonstige AG']);
$ids = fn(string $rolle) => (function (array $l) { sort($l); return $l; })(array_map(fn($z) => (int)$z['id'], $k->liste('', '', $rolle)));
pruefe($ids('sonstige') === [$son] && $ids('partner') === [$par] && $ids('lieferant') === [$kred, $solo] && $ids('kunde') === [$deb, $solo, $mit], 'Filter Debitoren, Kreditoren, Partner, Sonstige');

// ---------- Menü ----------
$menue = array_column(menueGruppen(['paket' => 'komplett', 'fibu_modus' => 'euer']), 3, 0);
pruefe(array_column($menue['kontakte'], 0) === ['Alle Kontakte', 'Debitoren', 'Kreditoren', 'Partner', 'Sonstige'], 'Klappe Kontakte');
$_GET['rolle'] = 'lieferant';
pruefe(array_values(array_map(fn($e) => $e[0], array_filter($menue['kontakte'], fn($e) => menueAktiv($e, 'kontakte')))) === ['Kreditoren'], 'Nur die gewählte Liste ist aktiv');
unset($_GET['rolle']);
pruefe(array_values(array_map(fn($e) => $e[0], array_filter($menue['kontakte'], fn($e) => menueAktiv($e, 'kontakte')))) === ['Alle Kontakte']
    && !menueAktiv($menue['kontakte'][0], 'crm'), 'Ohne Filter ist „Alle Kontakte“ aktiv, außerhalb der Kontakte keiner');

// ---------- Bewerten ----------
$d = new Debitoren($pdo, $org);
pruefe(Debitoren::gesamtnote(['zahlung' => 5, 'umsatz' => 3, 'zusammenarbeit' => 1]) === 3.6, 'Gewichtung 50/30/20');
pruefe($d->bewertbar($deb) !== null && $d->bewertbar($solo) !== null && $d->bewertbar($mit) === null && $d->bewertbar($kred) === null, 'Bewertbar: Debitoren als Firma oder Person ohne Firma');
erwarteFehler(fn() => $d->bewerten($mit, ['zahlung' => 3, 'umsatz' => 3, 'zusammenarbeit' => 3]), 'nicht gefunden', 'Person mit Firma wird nicht selbst bewertet');
erwarteFehler(fn() => $d->bewerten($deb, ['zahlung' => 6, 'umsatz' => 3, 'zusammenarbeit' => 3]), 'Note von 1 bis 5', 'Note über 5 abgelehnt');
$bid = $d->bewerten($deb, ['zahlung' => 5, 'umsatz' => 5, 'zusammenarbeit' => 5, 'bemerkung' => 'sehr gut', 'datum' => '2026-01-01']);
$d->bewerten($deb, ['zahlung' => 3, 'umsatz' => 3, 'zusammenarbeit' => 3]);
pruefe($d->noten()[$deb] === 4.0 && count($d->bewertungen($deb)) === 2 && $d->bewertungen($deb)[1]['bemerkung'] === 'sehr gut', 'Durchschnitt, neueste zuerst, Bemerkung lesbar');
pruefe($pdo->query("SELECT bemerkung FROM kbs_debitoren_bewertungen WHERE id = $bid")->fetchColumn() !== false
    && !str_contains((string)(new PDO('mysql:host=' . DB_HOST . ';dbname=' . KBS_TEST_DB . ';charset=utf8mb4', DB_USER, DB_PASS))->query("SELECT bemerkung FROM kbs_debitoren_bewertungen WHERE id = $bid")->fetchColumn(), 'sehr gut'), 'Bemerkung liegt verschlüsselt in der Datenbank');
$d->aendern($deb, $bid, ['zahlung' => 1, 'umsatz' => 1, 'zusammenarbeit' => 1, 'datum' => '2026-01-01']);
pruefe($d->noten()[$deb] === 2.0, 'Bewertung ändern');
[$fremd] = testOrg($pdo, 'deb-b', 'euer');
$f = new Debitoren($pdo, $fremd);
$f->loeschen($deb, $bid);
pruefe($f->noten() === [] && $f->bewertbar($deb) === null && count($d->bewertungen($deb)) === 2, 'Mandantentrennung');
$d->loeschen($deb, $bid);
pruefe(count($d->bewertungen($deb)) === 1, 'Bewertung löschen');

// ---------- Kreditoren als Person ----------
$l = new Lieferanten($pdo, $org);
pruefe($l->bewertbar($solo) !== null && $l->lieferant($solo) === null && $l->bewertbar($mit) === null, 'Person ohne Firma ist bewertbar, im Einkauf aber nicht wählbar');
$l->bewerten($solo, ['qualitaet' => 5, 'liefertreue' => 5, 'preis' => 5]);
pruefe(!in_array($solo, array_column($l->liste(), 'id'), true) && in_array($solo, array_column($l->liste('', true), 'id'), true)
    && $l->noten()[$solo] === 5.0, 'Personen nur in der App Kreditoren');

// ---------- Vorschlag Zahlungsverhalten ----------
pruefe(Debitoren::zahlungsnote(0) === 5 && Debitoren::zahlungsnote(7) === 4 && Debitoren::zahlungsnote(14) === 3 && Debitoren::zahlungsnote(30) === 2 && Debitoren::zahlungsnote(31) === 1, 'Stufen der Zahlungsnote');
pruefe($d->vorschlag($deb, '2026-12-29') === null, 'Ohne Rechnungen kein Vorschlag');
$rechnung = function (int $kontakt, string $status, string $faellig, ?string $bezahlt, string $art = 'rechnung', ?int $bezug = null, int $verrechnet = 0, string $brutto = '119.00') use ($pdo, $org): int {
    $w = Tresor::werteZu($org, 'kbs_rechnungen', ['empfaenger' => 'x', 'leistungsdatum' => '', 'betreff' => 'x', 'netto' => $brutto, 'ust' => '0.00', 'brutto' => $brutto]);
    $w += ['org_id' => $org, 'kontakt_id' => $kontakt, 'datum' => '2026-09-01', 'faellig_am' => $faellig, 'bezahlt_am' => $bezahlt, 'status' => $status, 'art' => $art, 'bezug_id' => $bezug, 'verrechnet' => $verrechnet];
    $pdo->prepare('INSERT INTO kbs_rechnungen (' . implode(', ', array_keys($w)) . ') VALUES (' . implode(', ', array_fill(0, count($w), '?')) . ')')->execute(array_values($w));
    return (int)$pdo->lastInsertId();
};
$rechnung($deb, 'bezahlt', '2026-09-15', '2026-09-10');
$rechnung($mit, 'bezahlt', '2026-09-15', '2026-09-25');
$v = $d->vorschlag($deb, '2026-12-29');
pruefe($v === ['note' => 4, 'anzahl' => 2, 'verzug' => 5, 'ueberfaellig' => 0], 'Früh zählt als pünktlich, Rechnungen an Personen zählen für die Firma');
$weg = $rechnung($deb, 'bezahlt', '2026-09-15', '2026-12-01');
$rechnung($deb, 'bezahlt', '2026-12-01', '2026-12-01', 'gutschrift', $weg, 1, '119.00');
$rechnung($deb, 'storniert', '2026-09-15', null);
$rechnung($deb, 'offen', '2027-01-31', null);
pruefe($d->vorschlag($deb, '2026-12-29') === $v, 'Verrechnete, stornierte und noch nicht fällige Rechnungen zählen nicht');
$rechnung($deb, 'offen', '2026-12-09', null);
$v = $d->vorschlag($deb, '2026-12-29');
pruefe($v['anzahl'] === 3 && $v['ueberfaellig'] === 1 && $v['verzug'] === 10 && $v['note'] === 3, 'Überfällige offene Rechnung zählt bis heute');

// ---------- Zähler und Import ----------
pruefe(array_sum($k->anzahl('partner')) === 1 && array_sum($k->anzahl('sonstige')) === 1 && array_sum($k->anzahl()) === 6, 'Zähler passen zur gewählten Liste');
$csv = "Firma;Debitor;Kreditor;Rolle\r\nNeu A;ja;ja;\r\nNeu B;;;Kreditor\r\nNeu C;;;Debitor\r\nNeu D;;;\r\nAlt E;;;Lieferant\r\n";
$zeilen = [];
foreach (KontakteImport::lesen($csv)['zeilen'] as $z) {
    $z = KontakteImport::deuten($z);
    $zeilen[$z['firmenname']] = [$z['kunde'], $z['lieferant']];
}
pruefe($zeilen === ['Neu A' => [1, 1], 'Neu B' => [0, 1], 'Neu C' => [1, 0], 'Neu D' => [1, 0], 'Alt E' => [0, 1]], 'Import versteht Debitor, Kreditor und die alten Wörter; ohne Angabe Debitor');

