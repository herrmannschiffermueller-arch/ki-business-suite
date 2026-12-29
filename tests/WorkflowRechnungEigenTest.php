<?php
// „Verkaufschance gewonnen → Rechnung“ als eigene Definition: Vorgabe je Organisation, Entwurf beim Auslösen, Stellen,
// Mailversand mit PDF, keine doppelten Rechnungen, alte Läufe des festen Ablaufs führen weiter.
$pdo = Db::get();
$mails = [];
MarketingMail::$abfangen = function (array $m) use (&$mails): void {
    $mails[] = $m;
};

[$org, $admin] = testOrg($pdo, 'wf-eigen', 'doppik', ['steuernummer' => '203/555/66666', 'iban' => 'DE89370400440532013000']);
WorkflowVorlagen::nachlegen($pdo, $org);
$wd = new WorkflowDefinitionen($pdo, $org);
$def = array_values(array_filter($wd->liste(), fn($d) => $d['name'] === 'Verkaufschance gewonnen → Rechnung'))[0] ?? null;
pruefe($def !== null && (int)$def['aktiv'] === 1 && array_column($def['schritte'], 'typ') === ['rechnung_aus_chance', 'rechnung_stellen', 'rechnung_senden'],
    'Vorgabe steht eingeschaltet unter den Definitionen');
pruefe($def !== null && $def['bereich'] === 'rechnungen', 'Läufe sieht nur, wer die App „Rechnungen“ nutzen darf');

$kontakt = (new Kontakte($pdo, $org))->speichern(null, ['typ' => 'firma', 'firmenname' => 'Eigen AG', 'strasse' => 'Weg 1', 'plz' => '91541', 'ort' => 'Rothenburg', 'kunde' => 1, 'email' => 'info@eigen.test']);
$crm = new Crm($pdo, $org);
$chance = $crm->speichern(null, ['titel' => 'Schulung', 'kontakt_id' => $kontakt, 'phase' => 'gewonnen', 'wert' => '1.000,00']);
WorkflowAusloeser::ereignis($pdo, $org, 'chance_gewonnen', $chance, $admin);
$eng = new WorkflowEngine($pdo, $org);
$rl = $eng->rechnungsLauf($chance);
$lauf = $rl === null ? null : $eng->lauf($rl['id']);
$r = $eng->chancenRechnung($chance);
pruefe($lauf !== null && $lauf['status'] === 'zu_pruefen' && $lauf['schritte'][0]['status'] === 'erledigt' && $lauf['schritte'][1]['status'] === 'geplant'
    && $r !== null && $r['status'] === 'entwurf', 'Auslösen legt den Entwurf an, gestellt ist noch nichts');
pruefe(str_contains($lauf['schritte'][1]['vorschau'], 'unveränderlich') && str_contains($lauf['schritte'][1]['vorschau'], 'Buchung '), 'Vorschau zum Stellen nennt die Buchung');
pruefe($lauf['schritte'][2]['eingabe']['an'] === 'info@eigen.test' && str_contains($lauf['schritte'][2]['eingabe']['betreff'] . $lauf['schritte'][2]['eingabe']['text'], Rechnungen::PLATZHALTER_NUMMER),
    'Mail ist aus der Rechnung vorausgefüllt');

$benutzer = (new Benutzer($pdo, $org))->nachId($admin);
$eng->ausfuehren($rl['id'], $benutzer, 'Admin', ['s3' => $lauf['schritte'][2]['eingabe']]);
$lauf = $eng->lauf($rl['id']);
$r = $eng->chancenRechnung($chance);
pruefe($lauf['status'] === 'erledigt' && $r['status'] === 'offen' && $r['forderung_buchung_id'] !== null && $r['versendet_am'] !== null,
    'Ausführen stellt, bucht und versendet');
pruefe(count($mails) === 1 && str_contains(json_encode(array_column($mails[0]['anhaenge'] ?? [], 'name')), Rechnungen::dateiname($r)), 'Eine Mail mit dem Rechnungs-PDF');
pruefe(WorkflowAusloeser::ereignis($pdo, $org, 'chance_gewonnen', $chance, $admin) === 0, 'Je Chance nur ein Lauf');

$alt = $crm->speichern(null, ['titel' => 'Alt', 'kontakt_id' => $kontakt, 'phase' => 'gewonnen', 'wert' => '500,00']);
(new Workflows($pdo, $org))->ausloesen('chance_gewonnen', $alt, $admin);
WorkflowAusloeser::ereignis($pdo, $org, 'chance_gewonnen', $alt, $admin);
pruefe($eng->rechnungsLauf($alt) === null, 'Ein alter Lauf des festen Ablaufs bekommt keinen zweiten');

$ohne = $crm->speichern(null, ['titel' => 'Ohne Kontakt', 'phase' => 'gewonnen', 'wert' => '100,00']);
WorkflowAusloeser::ereignis($pdo, $org, 'chance_gewonnen', $ohne, $admin);
$f = $eng->rechnungsLauf($ohne);
pruefe($f !== null && $f['status'] === 'fehler' && str_contains((string)$eng->lauf($f['id'])['schritte'][0]['meldung'], 'Kontakt'), 'Fehlender Kontakt steht als Fehler am Lauf');

$def['name'] = 'Geändert';
$wd->speichern((int)$def['id'], $def, $benutzer);
$wd->loeschen((int)$def['id'], $benutzer);
WorkflowVorlagen::nachlegen($pdo, $org);
pruefe(!in_array('Geändert', array_column($wd->liste(), 'name'), true) && !in_array('Verkaufschance gewonnen → Rechnung', array_column($wd->liste(), 'name'), true),
    'Gelöschte Vorgabe kommt nicht wieder');
MarketingMail::$abfangen = null;
