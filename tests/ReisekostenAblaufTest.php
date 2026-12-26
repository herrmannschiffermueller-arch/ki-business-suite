<?php
// Reisekosten: Einreichen, Zurückgeben, Kürzen, Freigeben, Aufheben und die Mails dazu
declare(strict_types=1);
$pdo = Db::get();
$mails = [];
Mail::$abfangen = function (string $an, array $m) use (&$mails): void {
    $mails[] = [$an, $m];
};

[$org, $admin] = testOrg($pdo, 'rkab', 'euer');
$einladen = fn(string $k, string $rolle) => (new Benutzer($pdo, $org))->einladen(['name' => "Person $k", 'email' => "$k@rkab.test", 'benutzername' => "$k-rkab"],
    $rolle, (new Organisationen($pdo))->nachId($org), 'u', fn() => null);
$anna = $einladen('anna', 'mitglied');
$einladen('zweite', 'admin');
$alsAdmin = new Reisen($pdo, $org, $admin, true);
$alsAnna = new Reisen($pdo, $org, $anna, false);
$chef = new ReiseAblauf($pdo, $org, $admin, true);
$selbst = new ReiseAblauf($pdo, $org, $anna, false);
$daten = ['anlass' => 'Messe', 'ziel' => 'Nürnberg', 'beginn' => '2026-03-02T07:00', 'ende' => '2026-03-04T18:00', 'land' => 'DE', 'personenart' => 'arbeitnehmer'];
$anlegen = function (Reisen $wer, array $mehr = []) use ($daten): array {
    $id = $wer->speichern(null, $mehr + $daten);
    $pid = $wer->postenSpeichern($id, null, ['art' => 'parken', 'datum' => '2026-03-02', 'betrag' => '11,90', 'steuer' => [19 => '11,90']]);
    return [$id, $pid];
};
$r = fn(int $id) => $alsAdmin->nachId($id);
$an = function () use (&$mails): array {
    return array_column($mails, 0);
};

$leer = $alsAnna->speichern(null, $daten);
erwarteFehler(fn() => $selbst->einreichen($leer), 'Posten', 'Ohne Posten kein Einreichen');
[$id, $pid] = $anlegen($alsAnna);
pruefe($selbst->einreichen($id) === ['mailfehler' => false], 'Einreichen angenommen');
pruefe($r($id)['status'] === 'eingereicht' && $r($id)['nummer'] === 'RK-00001-2026', 'Nummer beim Einreichen vergeben');
$e = $an();
sort($e);
pruefe($e === ['admin@rkab.test', 'zweite@rkab.test'], 'Je aktivem Admin eine Mail');
pruefe(str_contains($mails[0][1]['knopf']['url'], 'reisekosten/reise.php?id=' . $id) && str_contains(json_encode($mails[0][1]['angaben'], JSON_UNESCAPED_UNICODE), 'RK-00001-2026'), 'Mail nennt Nummer und führt zur Reise');
erwarteFehler(fn() => $selbst->einreichen($id), 'bereits', 'Nicht zweimal einreichen');

erwarteFehler(fn() => $selbst->freigeben($id, $selbst->stand($id)), 'Administrator', 'Mitglied gibt nicht frei');
erwarteFehler(fn() => $selbst->zurueckgeben($id, 'x'), 'Administrator', 'Mitglied gibt nicht zurück');
erwarteFehler(fn() => $chef->zurueckgeben($id, ' '), 'Begründung', 'Zurückgeben braucht einen Grund');
erwarteFehler(fn() => $chef->kuerzen($id, $pid, '5,00', ''), 'Begründung', 'Kürzen braucht einen Grund');
erwarteFehler(fn() => $chef->kuerzen($id, $pid, '20,00', 'zu viel'), 'höchstens', 'Kürzung nicht über den Betrag');
$chef->kuerzen($id, $pid, '5,95', 'nur die Hälfte');
$p = $alsAdmin->posten($id)[0];
pruefe((int)$p['betrag_cent'] === 1190 && (int)$p['gekuerzt_cent'] === 595 && $p['kuerzung_grund'] === 'nur die Hälfte', 'Ursprünglicher Betrag bleibt sichtbar');
pruefe(ReiseRechner::steuer($p) === [19 => 595], 'Steueranteil sinkt im Verhältnis');
erwarteFehler(fn() => $chef->kuerzen($id, $pid, '5,95', 'x', [19 => '12,00']), 'höchstens', 'Steueranteil nie höher als ursprünglich');
$chef->kuerzen($id, $pid, '5,95', 'nur die Hälfte', [19 => '2,00']);
pruefe(ReiseRechner::steuer($alsAdmin->posten($id)[0]) === [19 => 200], 'Admin überschreibt den Steueranteil');

$mails = [];
$chef->zurueckgeben($id, 'Beleg fehlt');
pruefe($r($id)['status'] === 'zurueck' && $r($id)['grund'] === 'Beleg fehlt' && $an() === ['anna@rkab.test'], 'Zurückgeben mailt dem Mitarbeiter einmal');
$selbst->einreichen($id);
pruefe($r($id)['nummer'] === 'RK-00001-2026' && $r($id)['grund'] === '', 'Erneutes Einreichen behält die Nummer');

$gesehen = $chef->stand($id);
$chef->kuerzen($id, $pid, '4,00', 'neu');
erwarteFehler(fn() => $chef->freigeben($id, $gesehen), 'inzwischen geändert', 'Freigegeben wird nur der gesehene Stand');
$mails = [];
pruefe($chef->freigeben($id, $chef->stand($id)) === true, 'Freigabe');
pruefe($r($id)['status'] === 'freigegeben' && (int)$r($id)['freigegeben_von'] === $admin && (int)$r($id)['selbst_freigegeben'] === 0 && $r($id)['freigegeben_name'] === 'Admin rkab' && $an() === ['anna@rkab.test'], 'Status, Freigeber und eine Mail');
pruefe($chef->freigeben($id, $chef->stand($id)) === false && count($mails) === 1, 'Zweite Freigabe: false, keine Mail');
erwarteFehler(fn() => $alsAnna->postenLoeschen($id, $pid), 'gesperrt', 'Nach der Freigabe gesperrt');
erwarteFehler(fn() => $chef->zurueckgeben($id, 'x'), 'eingereicht', 'Freigegebenes wird nicht zurückgegeben');

erwarteFehler(fn() => $selbst->aufheben($id, 'x'), 'Administrator', 'Mitglied hebt nicht auf');
erwarteFehler(fn() => $chef->aufheben($id, ''), 'Begründung', 'Aufheben braucht einen Grund');
$chef->aufheben($id, 'falsches Datum');
pruefe($r($id)['status'] === 'zurueck' && $r($id)['freigegeben_von'] === null && $r($id)['grund'] === 'falsches Datum' && $alsAnna->bearbeitbar($alsAnna->nachId($id)), 'Aufgehoben: wieder bearbeitbar');
$selbst->einreichen($id);
$chef->freigeben($id, $chef->stand($id));
$pdo->exec("UPDATE kbs_reisen SET status = 'erledigt', erstattet_am = '2026-03-10' WHERE id = $id");
erwarteFehler(fn() => $chef->aufheben($id, 'x'), 'Erstattungsvermerk', 'Nach der Erstattung nicht aufheben');

// Eigene Reise, ohne Auszahlung, Vorschuss deckt genau
[$eigen] = $anlegen($alsAdmin, ['personenart' => 'unternehmer', 'ohne_auszahlung' => '1']);
$chef->einreichen($eigen);
$chef->freigeben($eigen, $chef->stand($eigen));
pruefe((int)$r($eigen)['selbst_freigegeben'] === 1 && (int)$r($eigen)['freigegeben_von'] === (int)$r($eigen)['benutzer_id'], 'Selbst freigegeben');
pruefe($r($eigen)['status'] === 'erledigt', 'Inhaber ohne Überweisung: mit der Freigabe erledigt');
[$deckt] = $anlegen($alsAnna);
$alsAdmin->vorschussSpeichern($deckt, '11,90', '2026-03-01', 0);
$selbst->einreichen($deckt);
$chef->freigeben($deckt, $chef->stand($deckt));
pruefe($r($deckt)['status'] === 'erledigt', 'Vorschuss deckt genau: erledigt');
[$zuviel] = $anlegen($alsAnna);
$alsAdmin->vorschussSpeichern($zuviel, '50,00', '2026-03-01', 0);
$selbst->einreichen($zuviel);
$chef->freigeben($zuviel, $chef->stand($zuviel));
pruefe($r($zuviel)['status'] === 'freigegeben', 'Rückzahlung offen: noch nicht erledigt');
Mail::$abfangen = null;
