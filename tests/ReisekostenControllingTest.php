<?php
// Reisekosten in der Nachkalkulation: netto, auch von der Firma bezahlt, nur freigegeben, vom Deckungsbeitrag abgezogen
declare(strict_types=1);
$pdo = Db::get();
[$org, $admin] = testOrg($pdo, 'rkctl', 'euer', ['steuernummer' => '203/111/44444']);
$belegOrdner = sys_get_temp_dir() . '/kbs-rkctl-' . bin2hex(random_bytes(4));
ReiseBelege::setzeBasis($belegOrdner);
$p = (new Projekte($pdo, $org))->speichern(null, ['name' => 'Montage', 'projektart' => 'intern', 'stundensatz' => '0', 'status' => 'aktiv']);
$r = new Reisen($pdo, $org, $admin, true);
$abl = new ReiseAblauf($pdo, $org, $admin, true);
$anlegen = function (int $projekt) use ($r) {
    $id = $r->speichern(null, ['anlass' => 'Montage', 'ziel' => 'Ulm', 'beginn' => '2026-03-02T07:00', 'ende' => '2026-03-02T12:00', 'personenart' => 'arbeitnehmer',
        'person_name' => 'Admin rkctl', 'projekt_id' => (string)$projekt, 'ohne_auszahlung' => '']);
    $bahn = $r->postenSpeichern($id, null, ['art' => 'bahn', 'datum' => '2026-03-02', 'betrag' => '119,00', 'steuer' => [19 => '119,00']]);
    $r->postenSpeichern($id, null, ['art' => 'uebernachtung', 'datum' => '2026-03-02', 'betrag' => '107,00', 'steuer' => [7 => '107,00'], 'firma_bezahlt' => '1']);
    return [$id, $bahn];
};
[$frei, $bahn] = $anlegen($p);
$abl->einreichen($frei);
$abl->kuerzen($frei, $bahn, '59,50', 'Nur 2. Klasse');
$abl->freigeben($frei, $abl->stand($frei));
[$offen] = $anlegen($p);
$abl->einreichen($offen);
$cp = new ControllingProjekt($pdo, $org);
$n = $cp->nachkalkulation();
$z = array_column($n['zeilen'], null, 'id')[$p];
pruefe($z['reisekosten'] === 15000, 'Netto der freigegebenen Reise, gekürzt und samt Firmenzahlung');
pruefe($z['db'] === -15000 && $n['summe']['reisekosten'] === 15000, 'Vom Deckungsbeitrag abgezogen und summiert');
ReiseBelege::dateienDerOrganisationLoeschen($org);
@rmdir($belegOrdner);
ReiseBelege::setzeBasis(null);
