<?php
// Workflow „Stichwort im Posteingang“ (PosteingangWorkflow): Rechte, nur neue Mails, Suche, Schutz vor Schleifen,
// Obergrenze je Tag, Fehler und erneutes Senden. Postfach und Versand sind nachgestellt.
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'pe');
$benutzer = new Benutzer($pdo, $org);
$anna = $benutzer->anlegen(['name' => 'Anna Adler', 'email' => 'pe-anna@privat.test', 'benutzername' => 'pe-anna', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$bob = $benutzer->anlegen(['name' => 'Bob', 'email' => 'pe-bob@privat.test', 'benutzername' => 'pe-bob', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');

/** Nachgestellter Posteingang: UID => Rohmail. */
$mails = new ArrayObject();
$gueltig = new ArrayObject([1]);
Postfachzugriff::$imapFabrik = static fn() => new class($mails, $gueltig) extends Imap {
    public function __construct(private ArrayObject $mails, private ArrayObject $gueltig)
    {
    }

    public function verbinden(): void
    {
    }

    public function ordner(): array
    {
        return [];
    }

    public function schliessen(): void
    {
    }

    public function stand(string $pfad): array
    {
        return ['gueltig' => (int)$this->gueltig[0], 'naechste' => count($this->mails) ? max(array_keys($this->mails->getArrayCopy())) + 1 : 1];
    }

    public function uidSuche(array $kriterien): array
    {
        $uids = array_keys($this->mails->getArrayCopy());
        sort($uids);
        return $uids; // wie IMAP „n:*“ auch Älteres: die Klasse muss selbst filtern
    }

    public function uidHole(array $uids, int $maxBytes = 0): array
    {
        return array_intersect_key($this->mails->getArrayCopy(), array_flip($uids));
    }
};
Postfachzugriff::$smtpPruefung = static fn(): bool => true;
$gesendet = new ArrayObject();
$kaputt = new ArrayObject([false]);
Postfachzugriff::$versandFunktion = static function (string $mime) use ($gesendet, $kaputt): void {
    if ($kaputt[0]) {
        throw new RuntimeException('Versand fehlgeschlagen: Server nicht erreichbar');
    }
    $gesendet[] = $mime;
};
// Freigabe wie im Browser: alle wartenden Treffer einer Besitzerin senden
$alleSenden = static function (PosteingangWorkflow $pw, int $benutzer, string $heute): int {
    $n = 0;
    foreach (array_reverse($pw->treffer($benutzer, 1000)) as $t) {
        if ($t['status'] === 'offen') {
            try {
                $pw->freigeben((int)$t['id'], $benutzer, $heute);
                $n++;
            } catch (EingabeFehler) {
            }
        }
    }
    return $n;
};
$mail = static fn(string $von, string $betreff, string $text, string $mehr = ''): string
    => "From: $von\r\nSubject: $betreff\r\n{$mehr}Content-Type: text/plain; charset=utf-8\r\n\r\n$text\r\n";

$bp = new BenutzerPostfach($pdo, $org);
$bp->serverSpeichern(['domain' => 'pe.test', 'imap_host' => '93.184.215.14', 'smtp_host' => '93.184.215.14', 'smtp_port' => 587, 'sicherheit' => 'tls']);
$bp->adresseSetzen($anna, 'anna@pe.test');
$bp->speichern($anna, ['passwort' => 'Anna-Geheim-1', 'funktion' => '', 'telefon' => '']);
MarketingMail::postfachSpeichern($pdo, $org, ['host' => '93.184.215.14', 'port' => 587, 'sicherheit' => 'tls', 'user' => 'info@pe.test', 'pass' => 'x-Geheim-1',
    'absender' => 'info@pe.test', 'absender_name' => 'Büro', 'imap_host' => '93.184.215.14']);

$pw = new PosteingangWorkflow($pdo, $org);
pruefe(array_keys($pw->konten($anna)) === ['eigen'] && array_keys($pw->konten($admin)) === ['firma'] && $pw->konten($bob) === [], 'Postfächer je nach Recht');
$daten = ['name' => 'Reklamationen', 'postfach' => 'eigen', 'begriffe' => 'Reklamation, Mahnung , reklamation', 'absender' => '', 'empfaenger' => 'chef@firma.test',
    'betreff' => 'Treffer {suchwort}', 'text' => 'Von {absender}: {betreff} ({datum})'];
erwarteFehler(fn() => $pw->speichern(null, $daten, $bob), 'nicht zur Verfügung', 'Ohne Postfach keine Regel');
erwarteFehler(fn() => $pw->speichern(null, ['empfaenger' => 'Anna@pe.test'] + $daten, $anna), 'selbst', 'Empfänger nicht das eigene Postfach');
erwarteFehler(fn() => $pw->speichern(null, ['begriffe' => ' , '] + $daten, $anna), 'Suchbegriffe', 'Begriffe sind Pflicht');
erwarteFehler(fn() => $pw->speichern(null, ['text' => '{inhalt}'] + $daten, $anna), 'Platzhalter', 'Unbekannter Platzhalter');
$r = $pw->speichern(null, $daten, $anna);
pruefe(PosteingangWorkflow::begriffe((string)$pw->regel($r, $anna)['begriffe']) === ['reklamation', 'Mahnung'] && (int)$pw->regel($r, $anna)['aktiv'] === 0, 'Angelegt: ausgeschaltet, Begriffe einmal');
pruefe($pw->regel($r, $admin) === null && $pw->regeln($admin) === [], 'Eigenes Postfach: auch Administratoren sehen die Regel nicht');
erwarteFehler(fn() => $pw->schalten($r, true, $admin), 'nicht gefunden', 'und dürfen sie nicht schalten');
$roh = $pdo->query("SELECT begriffe LIKE 'kbs1:%', empfaenger LIKE 'kbs1:%' FROM kbs_posteingang_regeln WHERE id = $r")->fetch(PDO::FETCH_NUM);
pruefe(array_map('intval', $roh) === [1, 1], 'Regel liegt verschlüsselt in der Datenbank');

$mails[5] = $mail('Kunde <kunde@extern.test>', 'Reklamation alt', 'vor dem Einschalten');
$pw->schalten($r, true, $anna);
PosteingangWorkflow::lauf($pdo, '2027-03-01');
pruefe(count($gesendet) === 0 && $pw->treffer($anna) === [], 'Vorhandene Mails zählen nicht');

$mails[6] = $mail('Kunde <kunde@extern.test>', 'Frage', 'Das ist eine REKLAMATION zur Lieferung.');
$mails[7] = $mail('kunde@extern.test', 'Nichts Besonderes', 'Gruß');
$mails[8] = $mail('robot@extern.test', 'Reklamation', 'automatisch', "Auto-Submitted: auto-replied\r\n");
$mails[9] = $mail('anna@pe.test', 'Reklamation', 'von mir selbst');
$erg = PosteingangWorkflow::lauf($pdo, '2027-03-01');
pruefe($erg['neu'] === 1 && $erg['fehler'] === 0, 'Nur die passende neue Mail löst aus (keine Automatik, nicht vom Postfach selbst)');
$t = $pw->treffer($anna)[0];
pruefe(count($gesendet) === 0 && $t['status'] === 'offen' && $pw->anzahlOffen($anna) === 1 && $pw->anzahlOffen($admin) === 0, 'Ohne Freigabe geht nichts raus, der Treffer wartet');
$v = $pw->vorschau((int)$t['id'], $anna);
pruefe($v['an'] === 'chef@firma.test' && $v['betreff'] === 'Treffer reklamation' && str_contains($v['text'], 'kunde@extern.test') && str_contains($v['text'], 'Frage'), 'Vorschau zeigt Empfänger, Betreff und Text');
erwarteFehler(fn() => $pw->freigeben((int)$t['id'], $admin), 'nicht gefunden', 'Fremde Treffer lassen sich nicht freigeben');
erwarteFehler(fn() => $pw->verwerfen((int)$t['id'], $admin), 'nicht gefunden', 'und nicht verwerfen');
$pw->freigeben((int)$t['id'], $anna, '2027-03-01');
pruefe(count($gesendet) === 1, 'Freigabe sendet');
erwarteFehler(fn() => $pw->freigeben((int)$t['id'], $anna), 'wartet nicht', 'Kein zweiter Versand durch erneutes Freigeben');
$m = (string)$gesendet[0];
pruefe(str_contains($m, 'To: chef@firma.test') && str_contains($m, 'Subject: Treffer reklamation') && str_contains($m, 'Auto-Submitted: auto-generated')
    && str_contains($m, 'anna@pe.test') && str_contains($m, 'kunde@extern.test'), 'Nachricht: Empfänger, Betreff, Absenderpostfach, Kennzeichnung');
pruefe(!str_contains($m, 'zur Lieferung'), 'Inhalt der gefundenen Mail geht nicht mit');
$t = $pw->treffer($anna);
pruefe(count($t) === 1 && $t[0]['status'] === 'gesendet' && $t[0]['betreff'] === 'Frage' && $pw->treffer($admin) === [], 'Treffer nur für die Besitzerin');
PosteingangWorkflow::lauf($pdo, '2027-03-01');
pruefe(count($gesendet) === 1, 'Dieselbe Mail wird nicht noch einmal gemeldet');

// Absender-Filter
$pw->speichern($r, ['absender' => '@wichtig.test'] + $daten, $anna);
$mails[10] = $mail('a@extern.test', 'Mahnung', 'x');
$mails[11] = $mail('Chefin <c@Wichtig.test>', 'Mahnung', 'x');
PosteingangWorkflow::lauf($pdo, '2027-03-02');
$alleSenden($pw, $anna, '2027-03-02');
pruefe(count($gesendet) === 2 && str_contains((string)$gesendet[1], 'c@Wichtig.test'), 'Absender-Filter');
$pw->speichern($r, $daten, $anna);

// Versandfehler und erneutes Senden
$kaputt[0] = true;
$mails[12] = $mail('a@extern.test', 'Mahnung', 'x');
PosteingangWorkflow::lauf($pdo, '2027-03-03');
erwarteFehler(fn() => $pw->freigeben((int)$pw->treffer($anna)[0]['id'], $anna, '2027-03-03'), 'nicht erreichbar', 'Versandfehler wird gemeldet');
$t = $pw->treffer($anna)[0];
pruefe($t['status'] === 'fehler' && str_contains((string)$t['meldung'], 'nicht erreichbar'), 'Versandfehler steht am Treffer');
PosteingangWorkflow::lauf($pdo, '2027-03-03');
pruefe(count($gesendet) === 2, 'Kein automatischer zweiter Versuch');
erwarteFehler(fn() => $pw->erneutSenden((int)$t['id'], $admin), 'nicht gefunden', 'Fremde Treffer lassen sich nicht senden');
$kaputt[0] = false;
$pw->erneutSenden((int)$t['id'], $anna, '2027-03-03');
pruefe(count($gesendet) === 3 && $pw->treffer($anna)[0]['status'] === 'gesendet', 'Erneut versuchen sendet');

// Obergrenze je Tag gilt beim Freigeben
for ($i = 100; $i < 100 + PosteingangWorkflow::JE_TAG + 2; $i++) {
    $mails[$i] = $mail('a@extern.test', "Mahnung $i", 'x');
}
$vorher = count($gesendet);
PosteingangWorkflow::lauf($pdo, '2027-03-04');
pruefe(count($gesendet) === $vorher && $alleSenden($pw, $anna, '2027-03-04') === PosteingangWorkflow::JE_TAG && $pw->anzahlOffen($anna) === 2, 'Höchstens ' . PosteingangWorkflow::JE_TAG . ' Nachrichten am Tag, der Rest wartet');
$wartet = array_values(array_filter($pw->treffer($anna, 1000), fn($t) => $t['status'] === 'offen'));
erwarteFehler(fn() => $pw->freigeben((int)$wartet[0]['id'], $anna, '2027-03-04'), 'Obergrenze', 'Die Obergrenze wird genannt');
$vorher = count($gesendet);
$pw->verwerfen((int)$wartet[0]['id'], $anna);
erwarteFehler(fn() => $pw->freigeben((int)$wartet[0]['id'], $anna), 'wartet nicht', 'Verworfene Treffer werden nie gesendet');
pruefe(count($gesendet) === $vorher && $pw->anzahlOffen($anna) === 1, 'Verwerfen sendet nichts');
// Ein alter wartender Treffer bleibt in der Liste, auch wenn viele neuere gescheiterte davorstehen (Stand danach wiederherstellen)
$annaRegeln = implode(',', array_map('intval', array_column($pw->regeln($anna), 'id')));
$stand = $pdo->query("SELECT id, status FROM kbs_posteingang_treffer WHERE regel_id IN ($annaRegeln)")->fetchAll(PDO::FETCH_KEY_PAIR);
$aelteste = (int)min(array_keys($stand));
$pdo->exec("UPDATE kbs_posteingang_treffer SET status = IF(id = $aelteste, 'offen', 'fehler') WHERE regel_id IN ($annaRegeln)");
pruefe(in_array($aelteste, array_map('intval', array_column($pw->treffer($anna, 3), 'id')), true), 'Wartende Treffer stehen vor allen anderen in der Liste');
foreach ($stand as $id => $status) {
    $pdo->prepare('UPDATE kbs_posteingang_treffer SET status = ? WHERE id = ?')->execute([$status, $id]);
}

// Postfach: neue Nummernvergabe und Ausfall
$gueltig[0] = 2;
$vorher = count($gesendet);
PosteingangWorkflow::lauf($pdo, '2027-03-05');
pruefe(count($gesendet) === $vorher, 'Neu vergebene Nummern: nichts Altes erneut melden');
$bp->entfernen($anna);
$erg = PosteingangWorkflow::lauf($pdo, '2027-03-05');
pruefe($erg['fehler'] === 1 && str_contains((string)$pw->regel($r, $anna)['fehler'], 'Postfach'), 'Postfach weg: Meldung am Workflow');

// Postfach der Organisation: Administratoren und Freigegebene
$f = $pw->speichern(null, ['name' => 'Büro', 'postfach' => 'firma'] + $daten, $admin);
pruefe($pw->regel($f, $admin) !== null && $pw->regel($f, $anna) === null, 'Organisationspostfach: nur mit Recht sichtbar');
$pdo->prepare('UPDATE kbs_benutzer SET postfach_org = 1 WHERE id = ?')->execute([$bob]);
pruefe($pw->regel($f, $bob) !== null, 'Freigegebene Benutzer sehen die Regel');
$pw->schalten($f, true, $bob);
$mails[500] = $mail('a@extern.test', 'Mahnung', 'x');
$vorher = count($gesendet);
PosteingangWorkflow::lauf($pdo, '2027-03-06');
$alleSenden($pw, $bob, '2027-03-06');
pruefe(count($gesendet) - $vorher === 1 && str_contains((string)$gesendet[$vorher], 'info@pe.test'), 'Organisationspostfach sendet von seiner Adresse');
$pw->loeschen($f, $admin);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_posteingang_treffer WHERE regel_id = $f")->fetchColumn() === 0, 'Löschen entfernt die Treffer mit');

$pdo->exec('DELETE FROM kbs_posteingang_regeln');

// Derselbe Weg mit dem echten IMAP-Client gegen den Test-Server (tests/fake-imap.php)
$log = tempnam(sys_get_temp_dir(), 'kbs-pe');
$prozesse = [];
Postfachzugriff::$imapFabrik = static function (array $konto) use (&$prozesse, $log): Imap {
    $p = proc_open([PHP_BINARY, __DIR__ . '/fake-imap.php', $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $port = (int)trim((string)fgets($rohre[1]));
    $prozesse[] = [$p, $rohre];
    return new Imap('127.0.0.1', $port, $konto['benutzer'], $konto['passwort'], 5, "tcp://127.0.0.1:$port");
};
$e = $pw->speichern(null, ['name' => 'Echt', 'postfach' => 'firma', 'begriffe' => 'Angebot für das Seminar'] + $daten, $admin);
$pw->schalten($e, true, $admin);
$z = $pdo->query("SELECT uid_gueltig, letzte_uid FROM kbs_posteingang_regeln WHERE id = $e")->fetch(PDO::FETCH_NUM);
pruefe(array_map('intval', $z) === [9, 7], 'Stand aus UIDVALIDITY und UIDNEXT');
$pdo->exec("UPDATE kbs_posteingang_regeln SET letzte_uid = 5 WHERE id = $e");
$vorher = count($gesendet);
$erg = PosteingangWorkflow::lauf($pdo, '2027-03-07');
$alleSenden($pw, $admin, '2027-03-07');
pruefe($erg['fehler'] === 0 && count($gesendet) - $vorher === 1, 'Echter Abruf: die neue Mail mit dem Wortlaut im Text löst aus');
$t = $pw->treffer($admin);
pruefe(count($t) === 1 && $t[0]['absender'] === 'mueller@example.com' && $t[0]['betreff'] === 'Angebot über Seminar', 'Kodierte Kopfzeilen werden gelesen');
$befehle = (string)file_get_contents($log);
pruefe(str_contains($befehle, 'UID SEARCH UID 6:*') && str_contains($befehle, 'BODY.PEEK[]<0.200000>') && str_contains($befehle, 'EXAMINE') && !str_contains($befehle, 'SELECT "'),
    'Befehle: Bereichssuche, Abholen ohne Gelesen-Markierung');
foreach ($prozesse as [$p, $rohre]) {
    array_map('fclose', $rohre);
    proc_terminate($p);
}
@unlink($log);
$pdo->exec('DELETE FROM kbs_posteingang_regeln');
Postfachzugriff::$imapFabrik = null;
Postfachzugriff::$smtpPruefung = null;
Postfachzugriff::$versandFunktion = null;
