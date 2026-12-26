<?php
// AGB und AVV mit fremden Betreiberdaten: keine Spur des heutigen Betreibers. Ohne Konstanten wie bisher.
declare(strict_types=1);

require_once __DIR__ . '/konstanten-hilfe.php';

// Unterschriftsbild und unterschriebene Fassung liegen nicht im öffentlichen Repository; beides muss gehen.
$da = is_file(KBS_WURZEL . '/lib/signatur/herrmann-schiffermueller.png');
$r = json_decode(kbsMitKonstanten([], '$u = Avv::unterschrift(); $p = Avv::pdf() . Agb::pdf(); echo json_encode([$u, str_contains($p, "Schifferm")]);'), true);
pruefe(is_array($r) && $r[0]['name'] === 'Herrmann Schiffermüller' && ($da ? is_file($r[0]['bild']) && $r[0]['datum'] === Avv::UNTERSCHRIEBEN_AM : $r[0]['bild'] === '' && $r[0]['datum'] === ''), 'Ohne Konstanten: Unterschrift wie bisher, ohne Bilddatei ohne Bild und Datum');
pruefe(is_array($r) && $r[1] === true, 'Gegenprobe: im heutigen PDF ist der Name lesbar');

$code = '$b = RegistrierungsRechnung::betreiber(); $u = Avv::unterschrift(); $p = Avv::pdf() . Agb::pdf();'
    . 'echo json_encode([$b["iban"], $b["kontoinhaber"], $b["zusatz"], $u["name"], $u["bild"], $u["datum"],'
    . ' substr($p, 0, 4), str_contains($p, "Schifferm"), str_contains($p, "DE0376560060"), str_contains($p, mb_convert_encoding("Jörg Müßig", "Windows-1252", "UTF-8"))]);';
$fremd = ['RECHNUNG_BETREIBER' => ['name' => 'Jörg Müßig', 'strasse' => 'Weg 1', 'plz_ort' => '12345 Ort', 'email' => 'j@example.org', 'iban' => ''],
    'AVV_UNTERSCHRIFT' => '', 'AVV_UNTERSCHRIEBEN_AM' => '1. Januar 2027', 'KBS_EIGENE_ORG' => 'KBS-000000'];
$r = json_decode(kbsMitKonstanten($fremd, $code), true);
pruefe(is_array($r) && $r[0] === '' && $r[1] === '' && $r[2] === 'KI Business Suite', 'Definiert: IBAN und Kontoinhaber bleiben leer');
pruefe(is_array($r) && $r[3] === 'Jörg Müßig' && $r[4] === '' && $r[5] === '', 'Ohne Unterschriftsbild: eigener Name, kein Bild, kein Datum');
pruefe(is_array($r) && $r[6] === '%PDF' && $r[7] === false && $r[8] === false && $r[9] === true, 'PDFs: eigener Name mit Umlauten, keine Spur des heutigen Betreibers');

if ($da) {
    $mitBild = ['AVV_UNTERSCHRIFT' => 'lib/signatur/herrmann-schiffermueller.png'] + $fremd;
    $r = json_decode(kbsMitKonstanten($mitBild, 'echo json_encode([Avv::unterschrift(), substr(Avv::pdf(), 0, 4)]);'), true);
    pruefe(is_array($r) && is_file($r[0]['bild']) && $r[0]['datum'] === '1. Januar 2027' && $r[1] === '%PDF', 'Eigenes Unterschriftsbild mit Datum');
}
