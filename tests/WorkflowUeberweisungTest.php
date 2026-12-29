<?php
// Workflow „Eingangsrechnung überwiesen“: markiert sofort, bucht erst nach „Workflow ausführen“, abschaltbar und erweiterbar
$pdo = Db::get();
$wirft = function (callable $f): string {
    try {
        $f();
        return '';
    } catch (EingabeFehler $e) {
        return $e->getMessage();
    }
};
$aufbau = function (string $kuerzel) use ($pdo): array {
    [$org, $adminId] = testOrg($pdo, $kuerzel, 'euer', ['iban' => 'DE89370400440532013000']);
    WorkflowVorlagen::nachlegen($pdo, $org);
    $lid = (new Lieferanten($pdo, $org))->anlegen(['firmenname' => 'Ablauf GmbH', 'iban' => 'DE02500105170137075030']);
    $er = new Eingangsrechnungen($pdo, $org);
    $id = $er->speichern(null, ['kontakt_id' => $lid, 'rechnungsnummer' => 'W-1', 'datum' => '2026-11-12', 'netto' => '100,00', 'ust_satz' => '19']);
    $er->statusSetzen($id, 'geprueft');
    $er->statusSetzen($id, 'freigegeben');
    $u = new Ueberweisungen($pdo, $org);
    $admin = (new Benutzer($pdo, $org))->nachId($adminId);
    $uid = $u->vorbereiten($id, $admin, '2026-11-20');
    $e = new Euer($pdo, $org);
    $konten = ['konto' => (string)$e->konten()[0]['id'], 'kategorie' => (string)$e->kategorien('ausgabe')[0]['id']];
    $defs = new WorkflowDefinitionen($pdo, $org);
    $def = array_values(array_filter($defs->liste(), fn($d) => $d['ausloeser'] === 'eingangsrechnung_ueberwiesen'))[0] ?? null;
    return compact('org', 'admin', 'adminId', 'er', 'u', 'id', 'uid', 'konten', 'defs', 'def');
};
$laeufe = fn(int $org): array => array_map('intval', $pdo->query("SELECT id FROM kbs_workflow_laeufe WHERE org_id = $org AND bezug_typ = 'eingangsrechnung' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
$anzahlBuchungen = fn(int $org): int => (int)$pdo->query("SELECT COUNT(*) FROM kbs_euer_buchungen WHERE org_id = $org")->fetchColumn();

extract($aufbau('wue-vorlage'));
pruefe($def !== null && (int)$def['aktiv'] === 1 && array_column($def['schritte'], 'typ') === ['er_bezahlt', 'er_buchen'] && $def['name'] === 'Überwiesene Eingangsrechnung bezahlen und buchen', 'Vorlage liegt aktiv vor');
pruefe($u->brauchtKonten() === false, 'Mit aktivem Workflow fragt „ausgeführt“ keine Konten ab');
$u->bestaetigen($uid, '2026-11-30', $admin, null, '2026-11-30');
$eng = new WorkflowEngine($pdo, $org);
$lauf = $eng->lauf($laeufe($org)[0] ?? 0);
pruefe($lauf !== null && $lauf['status'] === 'zu_pruefen' && $lauf['schritte'][0]['status'] === 'erledigt' && $lauf['schritte'][1]['status'] === 'geplant', 'Lauf wartet, erster Schritt erledigt');
pruefe($er->nachId($id)['status'] === 'bezahlt' && $anzahlBuchungen($org) === 0, 'Bezahlt markiert, noch nicht gebucht');
pruefe($lauf['schritte'][1]['eingabe'] === ['konto' => '', 'kategorie' => '', 'aufwand' => '', 'geld' => ''] && count($u->ungebuchte()) === 1, 'Ohne Vorschlag leere Auswahl, Rechnung noch ungebucht');
$orgZeile = (new Organisationen($pdo))->nachId($org);
pruefe($eng->sichtbar($lauf, Apps::mitBenutzer($orgZeile, $admin)) && !$eng->sichtbar($lauf, Apps::mitBenutzer($orgZeile, ['rolle' => 'benutzer'] + $admin)), 'Nur Administratoren sehen den Lauf');
$eng->ausfuehren((int)$lauf['id'], $admin, 'Admin');
pruefe($eng->lauf((int)$lauf['id'])['status'] === 'fehler' && $anzahlBuchungen($org) === 0, 'Ohne Konten bleibt der Lauf mit Fehler offen');
$eng->ausfuehren((int)$lauf['id'], $admin, 'Admin', ['s2' => $konten]);
pruefe($eng->lauf((int)$lauf['id'])['status'] === 'erledigt' && $anzahlBuchungen($org) === 1 && $u->ungebuchte() === [], 'Nach „Workflow ausführen“ gebucht');
pruefe($u->kontenVorschlag((int)$er->nachId($id)['kontakt_id'])['konto'] == $konten['konto'], 'Konten werden gemerkt');

// Zwei aktive Definitionen: beide laufen, gebucht wird einmal
extract($aufbau('wue-zwei'));
$zweite = $defs->speichern(null, ['name' => 'Zweiter', 'bereich' => 'eingangsrechnungen', 'ausloeser' => 'eingangsrechnung_ueberwiesen', 'schritte' => [['typ' => 'er_buchen']]], $admin);
$defs->aktivSetzen($zweite, true, $admin);
$u->bestaetigen($uid, '2026-11-30', $admin, null, '2026-11-30');
$eng = new WorkflowEngine($pdo, $org);
foreach ($laeufe($org) as $l) {
    $schritte = array_column($eng->lauf($l)['schritte'], 'typ');
    $eng->ausfuehren($l, $admin, 'Admin', ['s' . (array_search('er_buchen', $schritte, true) + 1) => $konten]);
}
pruefe(count($laeufe($org)) === 2 && array_unique(array_map(fn($l) => $eng->lauf($l)['status'], $laeufe($org))) === ['erledigt'] && $anzahlBuchungen($org) === 1, 'Zwei Läufe, eine Buchung');

// Schritt „bezahlt markieren“ scheitert (App für die Organisation inzwischen ausgeschaltet): bestaetigen() holt das Markieren nach
extract($aufbau('wue-gesperrt'));
$pdo->prepare('UPDATE kbs_organisationen SET apps_aus = ? WHERE id = ?')->execute(['eingangsrechnungen', $org]);
$u->bestaetigen($uid, '2026-11-30', $admin, null, '2026-11-30');
$eng = new WorkflowEngine($pdo, $org);
pruefe($eng->lauf($laeufe($org)[0])['schritte'][0]['status'] === 'fehler' && $er->nachId($id)['status'] === 'bezahlt', 'Rechnung trotzdem als bezahlt markiert');

// Definition aus: Die Seite fragt Konten ab und bucht selbst
extract($aufbau('wue-aus'));
$defs->aktivSetzen((int)$def['id'], false, $admin);
pruefe($u->brauchtKonten() === true, 'Ohne Workflow werden Konten abgefragt');
$u->bestaetigen($uid, '2026-11-30', $admin, $konten, '2026-11-30');
pruefe($laeufe($org) === [] && $er->nachId($id)['status'] === 'bezahlt' && $anzahlBuchungen($org) === 1, 'Klick bucht selbst');

// Nur „buchen“: Klick markiert, der Lauf bucht
extract($aufbau('wue-nurbuchen'));
$defs->speichern((int)$def['id'], ['name' => 'Nur buchen', 'bereich' => 'eingangsrechnungen', 'ausloeser' => 'eingangsrechnung_ueberwiesen', 'schritte' => [['typ' => 'er_buchen']]], $admin);
$u->bestaetigen($uid, '2026-11-30', $admin, null, '2026-11-30');
$eng = new WorkflowEngine($pdo, $org);
pruefe($er->nachId($id)['status'] === 'bezahlt' && $anzahlBuchungen($org) === 0, 'Klick markiert');
$eng->ausfuehren($laeufe($org)[0], $admin, 'Admin', ['s1' => $konten]);
pruefe($anzahlBuchungen($org) === 1, 'Der Lauf bucht');

// Lauf verworfen: Rechnung bleibt unter „Noch nicht gebucht“
extract($aufbau('wue-verworfen'));
$u->bestaetigen($uid, '2026-11-30', $admin, null, '2026-11-30');
(new WorkflowEngine($pdo, $org))->verwerfen($laeufe($org)[0]);
pruefe(count($u->ungebuchte()) === 1 && $anzahlBuchungen($org) === 0, 'Verworfener Lauf: ungebucht');

pruefe(str_contains($wirft(fn() => $defs->speichern(null, ['name' => 'Falsch', 'bereich' => 'eingangsrechnungen', 'ausloeser' => 'eingangsrechnung_faellig', 'parameter' => ['tage' => 3],
    'schritte' => [['typ' => 'er_buchen']]], $admin)), 'passt nicht'), '„In FIBU buchen“ passt nur zum Auslöser „überwiesen“');
