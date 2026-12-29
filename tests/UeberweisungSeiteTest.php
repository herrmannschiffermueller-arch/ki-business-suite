<?php
// Seite „Überweisungen“: nur Administratoren, nur per Formular mit Token, und der Weg von der Freigabe bis zur Buchung
$pdo = Db::get();
[$o, $u] = testOrg($pdo, 'ue-seite', 'euer', ['iban' => 'DE89370400440532013000']);
$mitglied = (new Benutzer($pdo, $o))->anlegen(['name' => 'Mitglied', 'email' => 'm@ue-seite.test', 'benutzername' => 'mitglied-seite', 'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1']);
$pdo->exec("UPDATE kbs_benutzer SET passwort_wechseln = 0 WHERE org_id = $o");
// Wie in der Suite nach der Paketwahl und beim Nachrüsten: die Vorlagen samt aktivem Überweisungs-Workflow
WorkflowVorlagen::nachlegen($pdo, $o);
pruefe(count((new WorkflowDefinitionen($pdo, $o))->aktiveFuerAusloeser('eingangsrechnung_ueberwiesen')) === 1, 'Der Überweisungs-Workflow ist angelegt und aktiv');

$seite = function (string $pfad, array $get = [], array $post = [], ?int $als = null) use ($o, $u): array {
    $auftrag = tempnam(sys_get_temp_dir(), 'kbs');
    file_put_contents($auftrag, json_encode(['db' => KBS_TEST_DB, 'benutzer' => $als ?? $u, 'org' => $o, 'seite' => $pfad, 'get' => $get, 'post' => $post, 'belege' => sys_get_temp_dir()]));
    $p = proc_open([PHP_BINARY, __DIR__ . '/seite-kind.php', $auftrag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    $aus = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
    proc_close($p);
    unlink($auftrag);
    $teile = explode("\n@@STATUS ", $aus);
    return ['html' => $teile[0]] + (json_decode($teile[1] ?? '', true) ?: ['code' => 0, 'flash' => []]);
};
$zeige = function (array $a, string $name, array $enthaelt = [], array $fehlt = []): void {
    $text = html_entity_decode($a['html']);
    $mangel = array_merge(array_filter($enthaelt, fn($t) => !str_contains($text, $t)), array_map(fn($t) => 'zu viel: ' . $t, array_filter($fehlt, fn($t) => str_contains($text, $t))));
    $sauber = $a['code'] === 200 && !preg_match('/(Fatal error|Warning:|Deprecated:|Notice:|Uncaught)/', $a['html']);
    pruefe($sauber && $mangel === [], $name);
    if (!$sauber || $mangel !== []) {
        preg_match('/(Fatal error|Warning|Deprecated|Notice|Uncaught).{0,300}/s', $a['html'], $m);
        echo '    ' . $a['code'] . ' ' . implode(' | ', [...$a['flash'], ...$mangel]) . ' ' . ($m[0] ?? '') . "\n";
    }
};
$pfad = 'eingangsrechnungen/ueberweisungen.php';

$zeige($seite($pfad), 'Leer: drei Abschnitte mit Hinweis', ['Freigegebene Rechnungen', 'Offene Überweisungen', 'Bezahlt, noch nicht gebucht', 'Keine freigegebene Rechnung']);

$lid = (new Lieferanten($pdo, $o))->anlegen(['firmenname' => '<b>Seiten & Söhne</b>', 'iban' => 'DE02500105170137075030']);
$er = new Eingangsrechnungen($pdo, $o);
$neu = function (string $nr, array $extra = []) use ($er, $lid): int {
    $id = $er->speichern(null, $extra + ['kontakt_id' => $lid, 'rechnungsnummer' => $nr, 'datum' => date('Y-m-d'), 'netto' => '100,00', 'ust_satz' => '19']);
    $er->statusSetzen($id, 'geprueft');
    $er->statusSetzen($id, 'freigegeben');
    return $id;
};
$id = $neu('S-1');
$abweichend = $neu('S-2', ['iban' => 'DE02120300000000202051']);
$ueb = new Ueberweisungen($pdo, $o);

$a = $seite($pfad);
$zeige($a, 'Freigegebene Rechnungen mit IBAN, Betrag, Abweichung und Knopf', ['DE02 5001 0517 0137 0750 30', 'DE02 1203 0000 0000 2020 51', '119,00', 'weicht', 'Überweisung vorbereiten']);
pruefe(str_contains($a['html'], '&lt;b&gt;Seiten &amp; Söhne') && !str_contains($a['html'], '<b>Seiten'), 'Lieferantenname maskiert');
pruefe($ueb->offene() === [], 'Ansehen (GET) ändert nichts');
pruefe($seite($pfad, [], ['csrf' => 'falsch', 'aktion' => 'vorbereiten', 'id' => $id])['code'] === 400 && $ueb->offene() === [], 'Ohne gültiges Token passiert nichts');

pruefe($seite($pfad, [], [], $mitglied)['code'] === 403, 'Mitglieder bekommen 403');
pruefe($seite($pfad, [], ['aktion' => 'vorbereiten', 'id' => $id], $mitglied)['code'] === 403 && $ueb->offene() === [], 'Mitglieder können nichts vorbereiten');
$zeige($seite('eingangsrechnungen/index.php', [], [], $mitglied), 'Mitglieder sehen keinen Menüpunkt', [], [$pfad]);
$zeige($seite('eingangsrechnungen/index.php'), 'Administratoren sehen den Menüpunkt', [$pfad]);

$a = $seite($pfad, [], ['aktion' => 'vorbereiten', 'id' => $id]);
pruefe($a['code'] === 303 && count($ueb->offene()) === 1, 'Vorbereiten');
$uid = (int)$ueb->offene()[0]['id'];
$zeige($seite($pfad), 'Offene Überweisung zeigt alle Angaben für die Bank; mit aktivem Workflow ohne Kontenwahl', ['S-1 vom', 'DE02 5001 0517 0137 0750 30', 'Verwerfen', 'name="datum"'], ['name="konten[']);
$zeige($seite('eingangsrechnungen/ansehen.php', ['id' => $id]), 'Rechnung: Hinweis auf die Überweisung, gesperrte Knöpfe fehlen', ['In Überweisung', $pfad], ['Rechnung bezahlt', 'Rechnung löschen', 'Zahlung erfassen', 'Zurück auf „Erfasst“', 'eingangsrechnungen/bearbeiten.php?id=']);

$a = $seite($pfad, [], ['aktion' => 'bestaetigen', 'id' => $uid, 'datum' => '2999-01-01']);
pruefe($a['code'] === 303 && str_contains(implode(' ', $a['flash']), 'Zukunft') && count($ueb->offene()) === 1, 'Datum in der Zukunft: Meldung, weiter offen');

$a = $seite($pfad, [], ['aktion' => 'bestaetigen', 'id' => $uid, 'datum' => date('Y-m-d')]);
$r = $er->nachId($id);
$lauf = (int)$pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $o AND bezug_typ = 'eingangsrechnung' AND bezug_id = $id AND status = 'zu_pruefen'")->fetchColumn();
pruefe($a['code'] === 303 && $r['status'] === 'bezahlt' && $r['euer_buchung_id'] === null && $lauf > 0, 'Mit Workflow: als bezahlt markiert, die Buchung wartet auf die Freigabe im Lauf');
$zeige($seite('workflows/eigener-lauf.php', ['id' => $lauf]), 'Lauf zeigt die Kontenwahl für die Buchung', ['Geldkonto', 'Ausgabenkategorie']);
$zeige($seite($pfad), 'Wartende Buchung steht unter „noch nicht gebucht“', ['Jetzt buchen', 'name="konten[konto]"']);
$euerKonten = function (int $orgId) use ($pdo): array {
    $euer = new Euer($pdo, $orgId);
    foreach ($euer->kategorien('ausgabe', true) as $k) {
        if (!Euer::istUstKategorie('ausgabe', $k['name'])) {
            return ['konto' => (string)$euer->konten(true)[0]['id'], 'kategorie' => (string)$k['id']];
        }
    }
    return [];
};
$a = $seite($pfad, [], ['aktion' => 'buchen', 'id' => $id, 'konten' => $euerKonten($o)]);
pruefe($a['code'] === 303 && $ueb->ungebuchte() === [] && $er->nachId($id)['euer_buchung_id'] !== null, 'Jetzt buchen');

// Workflow ausgeschaltet: Konten beim Bestätigen, gebucht wird sofort
$pdo->prepare('UPDATE kbs_workflow_definitionen SET aktiv = 0 WHERE org_id = ?')->execute([$o]);
$id3 = $neu('S-3');
$seite($pfad, [], ['aktion' => 'vorbereiten', 'id' => $id3]);
$uid3 = (int)$ueb->offene()[0]['id'];
$zeige($seite($pfad), 'Ohne Workflow: Kontenwahl beim Bestätigen', ['name="konten[konto]"', 'name="konten[kategorie]"']);
$a = $seite($pfad, [], ['aktion' => 'bestaetigen', 'id' => $uid3, 'datum' => date('Y-m-d'), 'konten' => $euerKonten($o)]);
pruefe($a['code'] === 303 && $er->nachId($id3)['euer_buchung_id'] !== null && $ueb->ungebuchte() === [], 'Ohne Workflow: sofort gebucht');

// Verwerfen und verwaiste Überweisung
$seite($pfad, [], ['aktion' => 'vorbereiten', 'id' => $abweichend]);
$uid2 = (int)$ueb->offene()[0]['id'];
$pdo->prepare('DELETE FROM kbs_einkauf_eingangsrechnungen WHERE id = ?')->execute([$abweichend]);
$zeige($seite($pfad), 'Verwaiste Überweisung wird angezeigt', ['Die Rechnung dazu gibt es nicht mehr']);
$a = $seite($pfad, [], ['aktion' => 'verwerfen', 'id' => $uid2]);
pruefe($a['code'] === 303 && $ueb->offene() === [], 'Verwerfen');

// Doppelte Buchführung und ohne FIBU
foreach (['doppik' => 'Doppik', '' => 'Ohne FIBU'] as $modus => $name) {
    [$o2, $u2] = testOrg($pdo, 'ue-seite-' . ($modus ?: 'ohne'), $modus ?: null, ['iban' => 'DE89370400440532013000']);
    $pdo->exec("UPDATE kbs_benutzer SET passwort_wechseln = 0 WHERE org_id = $o2");
    $lid2 = (new Lieferanten($pdo, $o2))->anlegen(['firmenname' => 'Lieferant', 'iban' => 'DE02500105170137075030']);
    $er2 = new Eingangsrechnungen($pdo, $o2);
    $rid = $er2->speichern(null, ['kontakt_id' => $lid2, 'rechnungsnummer' => 'M-1', 'datum' => date('Y-m-d'), 'netto' => '100,00', 'ust_satz' => '19']);
    $er2->statusSetzen($rid, 'geprueft');
    $er2->statusSetzen($rid, 'freigegeben');
    $u2b = new Ueberweisungen($pdo, $o2);
    $als = fn(array $post = []) => (function () use ($o2, $u2, $post, $pfad): array {
        $auftrag = tempnam(sys_get_temp_dir(), 'kbs');
        file_put_contents($auftrag, json_encode(['db' => KBS_TEST_DB, 'benutzer' => $u2, 'org' => $o2, 'seite' => $pfad, 'get' => [], 'post' => $post, 'belege' => sys_get_temp_dir()]));
        $p = proc_open([PHP_BINARY, __DIR__ . '/seite-kind.php', $auftrag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
        $aus = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
        proc_close($p);
        unlink($auftrag);
        $teile = explode("\n@@STATUS ", $aus);
        return ['html' => $teile[0]] + (json_decode($teile[1] ?? '', true) ?: ['code' => 0, 'flash' => []]);
    })();
    $als(['aktion' => 'vorbereiten', 'id' => $rid]);
    $uidM = (int)$u2b->offene()[0]['id'];
    if ($modus === 'doppik') {
        $zeige($als(), "$name: Kontenfelder, Bank vorgewählt", ['name="konten[aufwand]"', 'name="konten[geld]"', 'selected>' . Kontenrahmen::konto(Kontenrahmen::vonOrg((new Organisationen($pdo))->nachId($o2)), 'bank')]);
        $konten = ['aufwand' => (string)$er2->zahlungsKonten()['aufwand'][0]['nummer'], 'geld' => (string)$er2->zahlungsKonten()['geld'][0]['nummer']];
        $als(['aktion' => 'bestaetigen', 'id' => $uidM, 'datum' => date('Y-m-d'), 'konten' => $konten]);
        pruefe($er2->nachId($rid)['dp_buchung_id'] !== null && $u2b->ungebuchte() === [], "$name: gebucht");
    } else {
        $zeige($als(), "$name: keine Kontenfelder", ['name="datum"'], ['name="konten[']);
        $als(['aktion' => 'bestaetigen', 'id' => $uidM, 'datum' => date('Y-m-d')]);
        pruefe($er2->nachId($rid)['status'] === 'bezahlt' && $u2b->ungebuchte() === [], "$name: als bezahlt markiert, nichts offen");
    }
}

// GiroCode und SEPA-Datei
$q = $neu('Q-1');
$f1 = $neu('D-1');
$f2 = $neu('D-2');
foreach ([$q, $f1, $f2] as $r) {
    $seite($pfad, [], ['aktion' => 'vorbereiten', 'id' => $r]);
}
[$uq, $u1, $u2] = array_map(fn(int $r): int => (int)$ueb->fuerRechnung($r)['id'], [$q, $f1, $f2]);
$zeige($seite($pfad), 'Offene Überweisungen: QR-Code, Auswahl und Datei-Knopf', ['QR-Code anzeigen', 'name="ids[]"', 'SEPA-Datei erstellen'], ['<svg xmlns', 'SEPA-Datei laden']);
$zeige($seite($pfad, ['qr' => $uq]), 'Aufruf allein mit ?qr= zeigt und ändert nichts', ['QR-Code anzeigen'], ['<svg xmlns']);
pruefe($ueb->fuerRechnung($q)['weg'] === null, 'GET setzt keinen Weg');
$a = $seite($pfad, [], ['aktion' => 'qr', 'id' => $uq]);
pruefe($a['code'] === 303 && $ueb->fuerRechnung($q)['weg'] === 'qr', 'QR-Code angefordert: Weg vermerkt');
$zeige($seite($pfad, ['qr' => $uq]), 'QR-Code wird angezeigt, ohne Auswahl für die Datei', ['<svg xmlns', 'GiroCode'], ['value="' . $uq . '" form="dateiform"']);
$a = $seite($pfad, [], ['aktion' => 'datei']);
pruefe($a['code'] === 303 && str_contains(implode(' ', $a['flash']), 'auswählen'), 'Datei ohne Auswahl: Meldung');
$a = $seite($pfad, [], ['aktion' => 'datei', 'ids' => [(string)$u1, (string)$u2]]);
$d = (int)$ueb->fuerRechnung($f1)['datei_id'];
pruefe($a['code'] === 303 && $d > 0 && (int)$ueb->fuerRechnung($f2)['datei_id'] === $d, 'Datei über zwei Überweisungen erstellt');
$zeige($seite($pfad), 'Datei lässt sich laden; Verwerfen nennt die ganze Datei', ['SEPA-Datei laden', 'ganze SEPA-Datei'], ['value="' . $u1 . '" form="dateiform"']);
$a = $seite($pfad, ['laden' => (string)$d]);
pruefe(str_starts_with($a['html'], '<?xml') && str_contains($a['html'], '<NbOfTxs>2</NbOfTxs>') && !str_contains($a['html'], '<!DOCTYPE'), 'Download liefert nur das XML');
pruefe($seite($pfad, ['laden' => (string)$d], [], $mitglied)['code'] === 403, 'Mitglieder können nicht laden');
$seite($pfad, [], ['aktion' => 'bestaetigen', 'id' => $u1, 'datum' => date('Y-m-d'), 'konten' => $euerKonten($o)]);
$zeige($seite($pfad), 'Nach einer Bestätigung: Datei nicht mehr ladbar, nur der einzelne Posten verwerfbar', ['gilt als eingereicht'], ['SEPA-Datei laden', 'ganze SEPA-Datei']);
$a = $seite($pfad, ['laden' => (string)$d]);
pruefe($a['code'] === 303 && str_contains(implode(' ', $a['flash']), 'nicht mehr laden'), 'Alter Link: Meldung statt Datei');
