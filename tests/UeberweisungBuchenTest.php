<?php
// Überweisung bestätigen: als bezahlt markieren und genau einmal buchen, auch nach einem zurückgespielten Stand
$pdo = Db::get();
$wirft = function (callable $f): string {
    try {
        $f();
        return '';
    } catch (EingabeFehler $e) {
        return $e->getMessage();
    }
};
$aufbau = function (string $kuerzel, ?string $fibu, array $extra = [], array $rechnung = []) use ($pdo): array {
    [$org, $adminId] = testOrg($pdo, $kuerzel, $fibu, $extra + ['iban' => 'DE89370400440532013000']);
    $lid = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Buch GmbH', 'iban' => 'DE02500105170137075030']);
    $er = new Eingangsrechnungen($pdo, $org);
    $d = $rechnung + ['kontakt_id' => $lid, 'rechnungsnummer' => 'B-1', 'datum' => '2026-11-12', 'netto' => '100,00', 'ust_satz' => '19', 'skonto_prozent' => '2', 'skonto_tage' => '14'];
    $id = $er->speichern(null, $d);
    $er->statusSetzen($id, 'geprueft');
    $er->statusSetzen($id, 'freigegeben');
    // Hier geht es um den Weg ohne Workflow (den mit Workflow prüft WorkflowUeberweisungTest)
    $pdo->exec("UPDATE kbs_workflow_definitionen SET aktiv = 0 WHERE org_id = $org AND ausloeser = 'eingangsrechnung_ueberwiesen'");
    $u = new Ueberweisungen($pdo, $org);
    $admin = (new Benutzer($pdo, $org))->nachId($adminId);
    $uid = $u->vorbereiten($id, $admin, '2026-11-20');
    $konten = [];
    if ($fibu === 'euer') {
        $e = new Euer($pdo, $org);
        $konten = ['konto' => (int)$e->konten()[0]['id'], 'kategorie' => (int)$e->kategorien('ausgabe')[0]['id']];
    } elseif ($fibu === 'doppik') {
        $konten = ['aufwand' => $er->zahlungsKonten()['aufwand'][0]['nummer'], 'geld' => Kontenrahmen::konto(Kontenrahmen::fuerOrgId($pdo, $org), 'bank')];
    }
    return compact('org', 'admin', 'adminId', 'lid', 'er', 'u', 'id', 'uid', 'konten', 'd');
};
$buchungen = fn(int $org): array => array_map(fn($b) => ['brutto_cent' => (int)round((float)$b['brutto'] * 100), 'ust_satz' => (int)$b['ust_satz']],
    $pdo->query("SELECT brutto, ust_satz FROM kbs_euer_buchungen WHERE org_id = $org ORDER BY id")->fetchAll());

extract($aufbau('ub-euer', 'euer'));
$fest = (int)$u->fuerRechnung($id)['betrag_cent'];
pruefe($u->brauchtKonten() === true, 'Mit FIBU werden Konten gebraucht');
pruefe($wirft(fn() => $u->bestaetigen($uid, '2026-12-01', $admin, $konten, '2026-11-30')) !== '', 'Kein Datum in der Zukunft');
pruefe($wirft(fn() => $u->bestaetigen($uid, '2026-11-30', ['id' => 0, 'rolle' => 'benutzer'], $konten, '2026-11-30')) !== '', 'Nur Administratoren bestätigen');
$u->bestaetigen($uid, '2026-11-30', $admin, $konten, '2026-11-30');
$r = $er->nachId($id);
pruefe($r['status'] === 'bezahlt' && (int)$r['bezahlt_cent'] === $fest && $fest === 11662 && $r['bezahlt_am'] === '2026-11-30' && $r['euer_buchung_id'] !== null, 'Festgeschriebener Betrag, gebucht');
pruefe($u->buchen($id, $konten, $admin) === false && $u->markieren($id) === false && count($buchungen($org)) === 1, 'Nur einmal markiert und gebucht');
pruefe($u->ungebuchte() === [] && $u->offene() === [], 'Danach weder offen noch ungebucht');
pruefe($u->kontenVorschlag($lid) === $konten, 'Konten werden beim nächsten Mal vorgeschlagen');
pruefe($wirft(fn() => $u->verwerfen($uid, $admin)) !== '', 'Ausgeführte Überweisung bleibt');
pruefe($wirft(fn() => $u->bestaetigen($uid, '2026-11-30', $admin, $konten, '2026-11-30')) !== '', 'Zweimal bestätigen geht nicht');

// Gelöschte Buchung bei Status „bezahlt“: erscheint nicht erneut
$pdo->exec("DELETE FROM kbs_euer_buchungen WHERE org_id = $org");
pruefe($u->ungebuchte() === [] && $u->buchen($id, $konten, $admin) === false, 'Gelöschte Buchung wird nicht nachgebucht');

// Alter Stand: Rechnung wieder offen
$pdo->exec("UPDATE kbs_einkauf_eingangsrechnungen SET status = 'freigegeben', euer_buchung_id = NULL, bezahlt_am = NULL, bezahlt_cent = NULL WHERE id = $id");
pruefe(array_map('intval', array_column($u->ungebuchte(), 'rechnung_id')) === [$id] && $wirft(fn() => $er->speichern($id, $d)) !== '', 'Alter Stand: gesperrt und wieder buchbar');
pruefe($u->buchen($id, $konten, $admin) === true && $er->nachId($id)['status'] === 'bezahlt' && $u->buchen($id, $konten, $admin) === false && count($buchungen($org)) === 1, 'Erst markiert, dann genau einmal gebucht');

// Fehlende Konten: Meldung, Überweisung bleibt ausgeführt und steht unter ungebucht
extract($aufbau('ub-ohnekonto', 'euer'));
pruefe(str_contains($wirft(fn() => $u->bestaetigen($uid, '2026-11-30', $admin, null, '2026-11-30')), 'Konto'), 'Fehlende Konten: Meldung');
pruefe($u->fuerRechnung($id)['status'] === 'ausgefuehrt' && $er->nachId($id)['status'] === 'bezahlt' && count($u->ungebuchte()) === 1 && $buchungen($org) === [], 'Als bezahlt markiert, aber ungebucht');
pruefe($wirft(fn() => $u->buchen($id, [], $admin)) !== '' && count($u->ungebuchte()) === 1, 'Buchen ohne Konten bleibt ohne Wirkung');
pruefe($u->buchen($id, $konten, $admin) === true && count($buchungen($org)) === 1 && $u->ungebuchte() === [], '„Jetzt buchen“ holt es nach');

// Doppik
extract($aufbau('ub-dp', 'doppik'));
$u->bestaetigen($uid, '2026-11-30', $admin, $konten, '2026-11-30');
pruefe($er->nachId($id)['dp_buchung_id'] !== null && $u->buchen($id, $konten, $admin) === false
    && (int)$pdo->query("SELECT COUNT(*) FROM kbs_dp_buchungen WHERE org_id = $org")->fetchColumn() === 1, 'Doppik: genau eine Buchung');

// Zwei Steuersätze und Kleinunternehmer
extract($aufbau('ub-zwei', 'euer', [], ['netto' => '', 'netto_19' => '100,00', 'netto_7' => '50,00']));
$u->bestaetigen($uid, '2026-11-30', $admin, $konten, '2026-11-30');
pruefe(array_map(fn($b) => (int)$b['ust_satz'], $buchungen($org)) === [19, 7] && array_sum(array_column($buchungen($org), 'brutto_cent')) === 16905, 'Zwei Steuersätze: zwei Teilbuchungen über den Skontobetrag');
extract($aufbau('ub-klein', 'euer', ['kleinunternehmer' => 1]));
$u->bestaetigen($uid, '2026-11-30', $admin, $konten, '2026-11-30');
pruefe(array_map(fn($b) => [(int)$b['brutto_cent'], (int)$b['ust_satz']], $buchungen($org)) === [[11662, 0]], 'Kleinunternehmer: eine Buchung ohne Vorsteuer');

// Ohne FIBU: nur markiert
extract($aufbau('ub-ohne', null));
$u->bestaetigen($uid, '2026-11-30', $admin, null, '2026-11-30');
pruefe($u->brauchtKonten() === false && $er->nachId($id)['status'] === 'bezahlt' && $u->ungebuchte() === [], 'Ohne FIBU nur markiert');

// Zurückspielen: Stand „bezahlt, ungebucht“ sichern, buchen, zurückspielen
extract($aufbau('ub-sich', 'euer'));
$wirft(fn() => $u->bestaetigen($uid, '2026-11-30', $admin, null, '2026-11-30'));
$s = new Datensicherung($pdo, $org);
$stand = $s->sichern('Admin', immer: true);
$u->buchen($id, $konten, $admin);
pruefe($u->ungebuchte() === [], 'Vor dem Zurückspielen gebucht');
$s->zurueckspielen($stand['datei'], 'Admin', $adminId);
Datensicherung::fortsetzen($org);
pruefe(count($u->ungebuchte()) === 1 && $u->buchen($id, $konten, $admin) === true && count($buchungen($org)) === 1, 'Nach dem Zurückspielen wieder unter ungebucht, dann einmal gebucht');
