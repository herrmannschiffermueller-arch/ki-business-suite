<?php
// Warnungen vor falschem Bezahlen: IBAN vom Lieferanten, abgelaufenes Skonto, bezahlte Überweisung ohne Rechnung; Zurückspielen bucht nicht doppelt
$pdo = Db::get();
$iban = 'DE02500105170137075030';
$aufbau = function (string $kuerzel) use ($pdo, $iban): array {
    [$org, $adminId] = testOrg($pdo, $kuerzel, 'euer', ['iban' => 'DE89370400440532013000']);
    $lid = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Warn GmbH', 'iban' => $iban]);
    $pdo->exec("UPDATE kbs_workflow_definitionen SET aktiv = 0 WHERE org_id = $org");
    $er = new Eingangsrechnungen($pdo, $org);
    $neu = function (string $nr, array $extra = []) use ($er, $lid): int {
        $id = $er->speichern(null, $extra + ['kontakt_id' => $lid, 'rechnungsnummer' => $nr, 'datum' => '2026-11-12', 'netto' => '100,00', 'ust_satz' => '19']);
        $er->statusSetzen($id, 'geprueft');
        $er->statusSetzen($id, 'freigegeben');
        return $id;
    };
    $u = new Ueberweisungen($pdo, $org);
    $admin = (new Benutzer($pdo, $org))->nachId($adminId);
    $e = new Euer($pdo, $org);
    $konten = ['konto' => (int)$e->konten()[0]['id'], 'kategorie' => (int)$e->kategorien('ausgabe')[0]['id']];
    return compact('org', 'admin', 'adminId', 'lid', 'er', 'neu', 'u', 'konten');
};
$zeile = fn(Ueberweisungen $u, int $rid): array => array_values(array_filter($u->offene(), fn($z) => (int)$z['rechnung_id'] === $rid))[0];

// IBAN vom Lieferanten, später geändert
extract($aufbau('warn-iban'));
$a = $neu('W-1');
$u->vorbereiten($a, $admin, '2026-11-20');
$h = implode(' ', $u->hinweise($zeile($u, $a), '2026-11-20'));
pruefe(str_contains($h, 'vom Lieferanten') && !str_contains($h, 'geändert'), 'Offene Überweisung nennt die Herkunft der IBAN');
$pdo->prepare('UPDATE kbs_kontakte SET iban = ? WHERE id = ?')->execute([Tresor::werteZu($org, 'kbs_kontakte', ['iban' => 'DE02120300000000202051'])['iban'], $lid]);
pruefe(str_contains(implode(' ', $u->hinweise($zeile($u, $a), '2026-11-20')), 'seit dem Vorbereiten geändert'), 'Geänderte Lieferanten-IBAN fällt auf');
$b = $neu('W-2', ['iban' => $iban]);
$u->vorbereiten($b, $admin, '2026-11-20');
pruefe($u->hinweise($zeile($u, $b), '2026-11-20') === [], 'IBAN laut Rechnung, ohne Skonto: kein Hinweis');

// Mit Skonto vorbereitet, nach der Frist noch offen
$c = $neu('W-3', ['iban' => $iban, 'skonto_prozent' => '2', 'skonto_tage' => '14']);
$u->vorbereiten($c, $admin, '2026-11-20');
pruefe($u->hinweise($zeile($u, $c), '2026-11-26') === [], 'Am letzten Tag der Frist kein Hinweis');
pruefe(str_contains(implode(' ', $u->hinweise($zeile($u, $c), '2026-11-27')), 'Skontofrist'), 'Nach der Frist: Hinweis, neu vorzubereiten');
$d = $neu('W-4', ['iban' => $iban, 'skonto_prozent' => '2', 'skonto_tage' => '14']);
$u->vorbereiten($d, $admin, '2026-11-30');
pruefe($u->hinweise($zeile($u, $d), '2026-11-30') === [], 'Schon mit vollem Betrag vorbereitet: kein Skonto-Hinweis');

// Bezahlt, dann fehlt die Rechnung (Stand von davor zurückgespielt)
extract($aufbau('warn-waise'));
$a = $neu('W-5');
$uid = $u->vorbereiten($a, $admin);
pruefe($u->verwaisteBezahlte() === [], 'Ohne Waise leer');
$u->bestaetigen($uid, date('Y-m-d'), $admin, $konten);
$pdo->exec("DELETE FROM kbs_einkauf_eingangsrechnungen WHERE id = $a");
pruefe(count($u->verwaisteBezahlte()) === 1, 'Bezahlte Überweisung ohne Rechnung bleibt sichtbar');
$b = $neu('W-5');
erwarteFehler(fn() => $u->vorbereiten($b, $admin), 'schon bezahlt', 'Meldung nennt, dass schon bezahlt wurde, und was zu tun ist');
$c = $neu('W-5/neu');
$v = $u->vorschau($c);
pruefe($v['schon_bezahlt'] === date('Y-m-d'), 'Andere Schreibweise der Nummer: Warnung bei gleicher IBAN und gleichem Betrag');
pruefe($u->vorschau($neu('W-6', ['netto' => '7,00']))['schon_bezahlt'] === null, 'Anderer Betrag: keine Warnung');

// Zurückspielen darf von Hand gelöschte Buchungen nicht wieder als offen zeigen
extract($aufbau('warn-sich'));
$a = $neu('W-7');
$u->bestaetigen($u->vorbereiten($a, $admin), date('Y-m-d'), $admin, $konten);
$pdo->exec("DELETE FROM kbs_euer_buchungen WHERE org_id = $org");
pruefe($u->ungebuchte() === [], 'Gelöschte Buchung: nicht wieder offen');
$s = new Datensicherung($pdo, $org);
$stand = $s->sichern('Admin', immer: true);
$s->zurueckspielen($stand['datei'], 'Admin', $adminId);
Datensicherung::fortsetzen($org);
pruefe($u->ungebuchte() === [], 'Auch nach dem Zurückspielen nicht');
