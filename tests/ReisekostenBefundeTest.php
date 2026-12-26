<?php
// Reisekosten: Befunde der Abschlussprüfung (Person, IBAN, Vorschuss, FIBU-Wechsel, Zeitänderung, Sperren, Grenzen)
declare(strict_types=1);
$pdo = Db::get();
Mail::$abfangen = fn() => null;
$daten = ['anlass' => 'Messe', 'ziel' => 'Ulm', 'beginn' => '2026-03-02T07:00', 'ende' => '2026-03-04T18:00', 'land' => 'DE', 'personenart' => 'arbeitnehmer'];
$belegOrdner = sys_get_temp_dir() . '/kbs-rkbef-' . bin2hex(random_bytes(4));
ReiseBelege::setzeBasis($belegOrdner);
$welt = function (string $kuerzel, ?string $modus) use ($pdo, $daten): array {
    [$org, $admin] = testOrg($pdo, $kuerzel, $modus);
    $reisen = new Reisen($pdo, $org, $admin, true);
    $ablauf = new ReiseAblauf($pdo, $org, $admin, true);
    $anlegen = function (string $betrag, array $kopf = [], string $vorschuss = '') use ($reisen, $ablauf, $daten): int {
        $id = $reisen->speichern(null, $kopf + $daten);
        $reisen->postenSpeichern($id, null, ['art' => 'bahn', 'datum' => '2026-03-02', 'betrag' => $betrag]);
        if ($vorschuss !== '') {
            $reisen->vorschussSpeichern($id, $vorschuss, '2026-03-01', 0);
        }
        $ablauf->einreichen($id);
        return $id;
    };
    return [$org, $admin, $reisen, $ablauf, $anlegen];
};
$frei = fn(ReiseAblauf $a, int $id) => $a->freigeben($id, $a->stand($id));

[$org, $admin, $reisen, $ablauf, $anlegen] = $welt('rkbef', 'doppik');
// 1: Das Formular schickt den eigenen Namen mit – die Reise bleibt die eigene
$eigen = $reisen->speichern(null, ['person_name' => 'Admin rkbef'] + $daten);
pruefe((int)$reisen->nachId($eigen)['benutzer_id'] === $admin, 'Eigene Reise mit mitgeschicktem Namen behält den Benutzer');

// 2: Personenwechsel verwirft die mitgeschickte alte IBAN
$fremd = $reisen->speichern(null, ['person_name' => 'Anna A', 'iban' => 'DE89370400440532013000'] + $daten);
$reisen->speichern($fremd, ['person_name' => 'Bert B', 'iban' => 'DE89370400440532013000'] + $daten);
pruefe($reisen->nachId($fremd)['person_name'] === 'Bert B' && $reisen->nachId($fremd)['iban'] === '', 'Alte IBAN geht nicht auf die neue Person über');

// 3: „Ohne Auszahlung“ mit zu hohem Vorschuss bleibt offen, bis die Rückzahlung da ist
$id = $anlegen('100,00', ['personenart' => 'unternehmer', 'ohne_auszahlung' => '1'], '150,00');
$frei($ablauf, $id);
pruefe($reisen->nachId($id)['status'] === 'freigegeben', 'Rückzahlung offen: nicht erledigt');
pruefe((new ReiseBuchung($pdo, $org))->rueckzahlung($id, '2026-03-10', 0) === true && $reisen->nachId($id)['status'] === 'erledigt', 'Rückzahlung lässt sich vermerken');

// 5: Hinweis, wenn eine kurze Reise über Mitternacht ohne Häkchen zwei Tage rechnet
$nacht = $reisen->speichern(null, ['beginn' => '2026-03-02T20:00', 'ende' => '2026-03-03T02:00'] + $daten);
pruefe($reisen->mitternachtHinweis($reisen->nachId($nacht)) !== null && $reisen->mitternachtHinweis($reisen->nachId($eigen)) === null, 'Hinweis bei Reise über Mitternacht');

// 7: Geänderte Zeiten ziehen Datum der Pauschale mit, zu viele Nächte fallen beim Einreichen auf
$z = $reisen->speichern(null, $daten);
$reisen->postenSpeichern($z, null, ['art' => 'verpflegung']);
$reisen->speichern($z, ['beginn' => '2025-12-02T07:00', 'ende' => '2025-12-04T18:00'] + $daten);
pruefe(array_column($reisen->posten($z), 'datum', 'art')['verpflegung'] === '2025-12-02', 'Pauschale folgt dem neuen Datum, auch bei gleichem Betrag');
$reisen->postenSpeichern($z, null, ['art' => 'uebernachtung_pauschale', 'datum' => '2025-12-02', 'naechte' => '2']);
$reisen->speichern($z, ['beginn' => '2025-12-02T07:00', 'ende' => '2025-12-02T18:00'] + $daten);
erwarteFehler(fn() => $ablauf->einreichen($z), 'Übernachtung', 'Mehr Nächte als die Reise hat');

// 9: Kürzen und Vorschuss warten auf die Sperre der Reise
$s = $anlegen('100,00');
$pid = (int)$reisen->posten($s)[0]['id'];
$zweite = new PDO('mysql:host=' . DB_HOST . ';dbname=' . $pdo->query('SELECT DATABASE()')->fetchColumn() . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET innodb_lock_wait_timeout = 1');
foreach (['Kürzen' => fn() => $ablauf->kuerzen($s, $pid, '10,00', 'x'), 'Vorschuss' => fn() => $reisen->vorschussSpeichern($s, '10,00', '2026-03-01', 0)] as $was => $fn) {
    $zweite->beginTransaction();
    $zweite->query("SELECT id FROM kbs_reisen WHERE id = $s FOR UPDATE")->fetchAll();
    $wartet = false;
    try {
        $fn();
    } catch (PDOException) {
        $wartet = true;
    }
    $zweite->rollBack();
    pruefe($wartet && !$pdo->inTransaction(), "$was wartet auf die Sperre");
}
$pdo->exec('SET innodb_lock_wait_timeout = 50');

// 11: Gesperrtes Jahr nennt den Ausweg
$g = $anlegen('100,00');
$jahre = new DpJahre($pdo, $org);
$jahr = $jahre->fuerDatum(date('Y-m-d')) ?? [];
if ($jahr === []) {
    $jahre->anlegen((int)date('Y'));
    $jahr = $jahre->fuerDatum(date('Y-m-d'));
}
$jahre->setzeSperre((int)$jahr['id'], true);
erwarteFehler(fn() => $frei($ablauf, $g), 'FIBU → Jahresabschluss wieder öffnen', 'Gesperrtes Jahr: Meldung mit Ausweg');
$jahre->setzeSperre((int)$jahr['id'], false);

// Große Beträge: Fremdwährung passt, Unsinn gibt eine Meldung
$gr = $reisen->speichern(null, $daten);
$reisen->postenSpeichern($gr, null, ['art' => 'bahn', 'datum' => '2026-03-02', 'betrag' => '2.800,00', 'waehrung' => 'IDR', 'original_betrag' => '50.000.000']);
pruefe((int)$reisen->posten($gr)[0]['original_betrag'] === 5000000000, '50 Millionen in Fremdwährung');
erwarteFehler(fn() => $reisen->postenSpeichern($gr, null, ['art' => 'bahn', 'datum' => '2026-03-02', 'betrag' => '99.999.999']), 'zu hoch', 'Riesiger Euro-Betrag');
erwarteFehler(fn() => $reisen->vorschussSpeichern($gr, '99.999.999', '2026-03-01', 0), 'zu hoch', 'Riesiger Vorschuss');

// 4: FIBU erst nach der Freigabe eingerichtet – nicht halb buchen
[$org2, , $reisen2, $ablauf2, $anlegen2] = $welt('rkbefo', null);
$o = $anlegen2('100,00');
$frei($ablauf2, $o);
$pdo->exec("UPDATE kbs_organisationen SET fibu_modus = 'doppik' WHERE id = $org2");
erwarteFehler(fn() => (new ReiseBuchung($pdo, $org2))->erstattung($o, '2026-03-10', 0), 'Freigabe aufheben', 'Erstattung ohne gebuchten Aufwand wird abgewiesen');
pruefe($reisen2->nachId($o)['erstattet_am'] === null, 'Nichts vermerkt');
[$org3, , $reisen3, $ablauf3, $anlegen3] = $welt('rkbefv', null);
$v = $anlegen3('100,00', [], '40,00');
$pdo->exec("UPDATE kbs_organisationen SET fibu_modus = 'doppik' WHERE id = $org3");
erwarteFehler(fn() => $frei($ablauf3, $v), 'Vorschuss', 'Nie gebuchter Vorschuss wird nicht verrechnet');
$reisen3->vorschussSpeichern($v, '40,00', '2026-03-01', 0);
pruefe($frei($ablauf3, $v) === true, 'Nach erneutem Speichern des Vorschusses geht die Freigabe');

foreach ([$org, $org2, $org3] as $o) {
    ReiseBelege::dateienDerOrganisationLoeschen($o);
}
@rmdir($belegOrdner);
ReiseBelege::setzeBasis(null);
