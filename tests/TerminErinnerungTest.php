<?php
// Erinnerung an Termine des Suite-Kalenders (Cron)
$pdo = Db::get();
[$o, $chef] = testOrg($pdo, 'erinnern');
$orgs = new Organisationen($pdo);
$org = $orgs->nachId($o);
$mia = (new Benutzer($pdo, $o))->einladen(['name' => 'Mia', 'email' => 'mia@erinnern.test', 'benutzername' => 'mia-erinnern'], 'mitglied', $org, 'u', fn() => null);
$t = new Termine($pdo, $o, $chef, true);
$termin = static fn(string $datum, string $zeit, array $mehr = []): array => $mehr + ['titel' => 'Abgabe', 'beginn_datum' => $datum, 'beginn_zeit' => $zeit, 'ende_datum' => $datum, 'ende_zeit' => $zeit, 'erinnerung' => '1h'];

$post = [];
$geht = true;
/** Lauf zum angegebenen Zeitpunkt; zurück kommen nur die Mails dieser Organisation. */
$lauf = static function (string $jetzt) use ($pdo, &$post, &$geht): array {
    $post = [];
    TerminErinnerung::senden($pdo, new DateTimeImmutable($jetzt), static function (string $an, string $name, array $mail) use (&$post, &$geht): void {
        if (!str_ends_with($an, '@erinnern.test')) {
            return;
        }
        if (!$geht) {
            throw new RuntimeException('Mailserver weg');
        }
        $post[] = ['an' => $an, 'mail' => $mail];
    });
    return $post;
};

$id = $t->speichern(null, $termin('2031-05-07', '10:00', ['titel' => "Abgabe\r\nBericht", 'ort' => 'Raum 7']));
pruefe($lauf('2031-05-07 08:59') === [], '61 Minuten vorher noch nichts');
$p = $lauf('2031-05-07 09:01');
pruefe(count($p) === 1 && $p[0]['an'] === 'admin@erinnern.test' && $p[0]['mail']['betreff'] === 'Erinnerung: Abgabe Bericht'
    && $p[0]['mail']['angaben'] === [['Wann', 'Mittwoch, 07.05.2031, 10:00 Uhr'], ['Wo', 'Raum 7']] && str_contains($p[0]['mail']['knopf']['url'], "kalender/termin.php?id=$id"), '59 Minuten vorher eine Mail mit Zeit, Ort und Link');
pruefe($lauf('2031-05-07 09:05') === [], 'Nur einmal');
$t->speichern($id, $termin('2031-05-07', '11:00'));
pruefe(count($lauf('2031-05-07 10:30')) === 1, 'Verschoben: erinnert neu');
$t->loeschen($id);

$id = $t->speichern(null, $termin('2031-06-02', '10:00'));
pruefe($lauf('2031-06-02 10:00') === [] && $lauf('2031-06-02 10:05') === [], 'Ab Beginn keine Erinnerung mehr');
$t->loeschen($id);

$id = $t->speichern(null, $termin('2031-07-01', '10:00', ['erinnerung' => '1t', 'serie' => 'woechentlich']));
pruefe($lauf('2031-06-30 09:59') === [] && count($lauf('2031-06-30 10:00')) === 1 && $lauf('2031-07-01 09:00') === [], 'Einen Tag vorher, gleiche Uhrzeit');
pruefe(count($lauf('2031-07-07 12:00')) === 1, 'Serie erinnert je Vorkommen');
$t->loeschen($id);

$id = $t->speichern(null, $termin('2031-08-05', '10:00', ['ganztags' => '1', 'erinnerung' => '1t']));
pruefe($lauf('2031-08-04 08:59') === [] && count($p = $lauf('2031-08-04 09:00')) === 1 && $p[0]['mail']['angaben'][0] === ['Wann', 'Dienstag, 05.08.2031, ganztägig'], 'Ganztägig: am Vortag um 9 Uhr');
$t->loeschen($id);

$id = $t->speichern(null, $termin('2031-09-01', '10:00'));
$geht = false;
pruefe($lauf('2031-09-01 09:10') === [], 'Versand scheitert');
$geht = true;
pruefe(count($lauf('2031-09-01 09:20')) === 1, 'Nächster Lauf holt es nach');
$t->loeschen($id);

// ---------- Wer keine Mail bekommt ----------
$id = (new Termine($pdo, $o, $mia, false))->speichern(null, $termin('2031-10-01', '10:00'));
$stumm = static function (string $sql, string $zurueck, string $was) use ($pdo, $lauf): void {
    $pdo->exec($sql);
    pruefe($lauf('2031-10-01 09:10') === [], $was);
    $pdo->exec($zurueck);
};
$stumm("UPDATE kbs_benutzer SET aktiv = 0 WHERE id = $mia", "UPDATE kbs_benutzer SET aktiv = 1 WHERE id = $mia", 'Gesperrter Benutzer');
$stumm("UPDATE kbs_termine SET uebertragen = 1 WHERE id = $id", "UPDATE kbs_termine SET uebertragen = 0 WHERE id = $id", 'Übernommener Termin');
$stumm("UPDATE kbs_organisationen SET freigabe_status = 'wartend' WHERE id = $o", "UPDATE kbs_organisationen SET freigabe_status = 'freigegeben' WHERE id = $o", 'Organisation nicht freigegeben');
$stumm("UPDATE kbs_organisationen SET testzeitraum = 1, freigegeben_am = '2020-01-01' WHERE id = $o", "UPDATE kbs_organisationen SET testzeitraum = 0 WHERE id = $o", 'Testzeitraum abgelaufen');
// Ablageort wie beim Zurückspielen (private Methode der Datensicherung)
$ordner = (new ReflectionMethod(Datensicherung::class, 'anlegen'))->invoke(null, $o);
file_put_contents("$ordner/pausiert", '1');
pruefe($lauf('2031-10-01 09:10') === [], 'Organisation pausiert (Zurückspielen)');
Datensicherung::fortsetzen($o);
pruefe(count($p = $lauf('2031-10-01 09:10')) === 1 && $p[0]['an'] === 'mia@erinnern.test', 'Danach bekommt Mia ihre Erinnerung, nicht der Administrator');
