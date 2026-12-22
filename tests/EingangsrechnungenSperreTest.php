<?php
// Gleichzeitiges Arbeiten an einer Eingangsrechnung: Ändern, Status, Löschen und Bezahlen dürfen nie auf einem veralteten Stand handeln
$pdo = Db::get();

[$org] = testOrg($pdo, 'er-sperre', 'euer');
$lid = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Sperr GmbH']);
$er = new Eingangsrechnungen($pdo, $org);
$daten = ['kontakt_id' => $lid, 'datum' => '2026-11-12', 'netto' => '100,00', 'ust_satz' => '19'];

// Führt $aktion aus, während ein zweiter Prozess seine Änderung ($sql) noch nicht abgeschlossen hat
$gleichzeitig = function (string $sql, callable $aktion): ?string {
    $kind = proc_open([PHP_BINARY, __DIR__ . '/sperre-kind.php', KBS_TEST_DB, $sql], [1 => ['pipe', 'w']], $rohre);
    if ($kind === false || trim((string)fgets($rohre[1])) !== 'bereit') {
        throw new RuntimeException('Hilfsprozess nicht gestartet');
    }
    try {
        $aktion();
        return null;
    } catch (EingabeFehler $e) {
        return $e->getMessage();
    } finally {
        fclose($rohre[1]);
        proc_close($kind);
    }
};
$neu = fn(string $nummer): int => $er->speichern(null, ['rechnungsnummer' => $nummer] + $daten);
$bezahlen = fn(int $id): string => "UPDATE kbs_einkauf_eingangsrechnungen SET status = 'bezahlt', bezahlt_cent = 11900 WHERE id = $id";
$status = fn(int $id): string => (string)($er->nachId($id)['status'] ?? 'gelöscht');

$id = $neu('S-1');
$m = $gleichzeitig($bezahlen($id), fn() => $er->speichern($id, ['rechnungsnummer' => 'S-1'] + $daten));
pruefe(str_contains((string)$m, 'bezahlte Rechnung') && $status($id) === 'bezahlt', 'Speichern während des Bezahlens öffnet die bezahlte Rechnung nicht wieder');

$id = $neu('S-2');
$m = $gleichzeitig($bezahlen($id), fn() => $er->statusSetzen($id, 'geprueft'));
pruefe(str_contains((string)$m, 'bezahlte Rechnung') && $status($id) === 'bezahlt', 'Statuswechsel während des Bezahlens wird abgelehnt');

$id = $neu('S-3');
$m = $gleichzeitig($bezahlen($id), fn() => $er->loeschen($id));
pruefe(str_contains((string)$m, 'bezahlte Rechnung') && $status($id) === 'bezahlt', 'Löschen während des Bezahlens wird abgelehnt');

$id = $neu('S-4');
$er->statusSetzen($id, 'geprueft');
$er->statusSetzen($id, 'freigegeben');
$m = $gleichzeitig("UPDATE kbs_einkauf_eingangsrechnungen SET netto_cent = 20000, brutto_cent = 23800 WHERE id = $id", fn() => $er->bezahlen($id, '2026-11-30'));
pruefe($m === null && (int)$er->nachId($id)['bezahlt_cent'] === 23800, 'Bezahlen nimmt den Betrag, der nach der gleichzeitigen Änderung gilt');

$id = $neu('S-5');
$er->statusSetzen($id, 'geprueft');
$er->statusSetzen($id, 'freigegeben');
$m = $gleichzeitig("UPDATE kbs_einkauf_eingangsrechnungen SET status = 'erfasst' WHERE id = $id", fn() => $er->bezahlen($id, '2026-11-30'));
pruefe(str_contains((string)$m, 'freigegebene') && $status($id) === 'erfasst', 'Wurde die Rechnung gerade geändert, wird die alte Freigabe nicht bezahlt');

// Ohne Gleichzeitigkeit: unverändertes Speichern ist kein Fehler
$id = $neu('S-6');
pruefe($er->speichern($id, ['rechnungsnummer' => 'S-6'] + $daten) === $id && $er->speichern($id, ['rechnungsnummer' => 'S-6'] + $daten) === $id && !$pdo->inTransaction(),
    'Unverändert erneut speichern geht, keine Transaktion bleibt offen');
