<?php
// Feld „Branche“: Auswahl mit Gewerken unter „Handwerk“, alte Freitext-Angaben bleiben erhalten
$pdo = Db::get();

$alle = Branchen::werte();
pruefe(count($alle) === 22 && count($alle) === count(array_unique($alle)) && max(array_map('mb_strlen', $alle)) <= 100, '8 Gewerke und 14 weitere Branchen, eindeutig und passend fürs Feld');
pruefe(array_diff(['Handwerk – Maler', 'Unternehmensberater', 'Personal Coaching', 'Heilpraktiker', 'Physiotherapie', 'Sonstige'], $alle) === [], 'Gewerke und neue Branchen sind wählbar');
// Die Reihenfolge, wie sie im Pulldown erscheint: oberste Ebene (Gruppe „Handwerk“ unter H) und die Gewerke darin
preg_match_all('#<optgroup label="([^"]+)">.*?</optgroup>|<option value="[^"]+"[^>]*>([^<]+)</option>#su', Branchen::auswahl(''), $m, PREG_SET_ORDER);
$namen = array_map(fn(array $t): string => $t[1] !== '' ? $t[1] : $t[2], $m);
$sortiert = function (array $liste): bool {
    $schluessel = array_map(fn(string $n): string => strtr(mb_strtolower($n), ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss']), $liste);
    $kopie = $schluessel;
    sort($kopie, SORT_STRING);
    return $kopie === $schluessel;
};
pruefe(count($namen) === 15 && $sortiert($namen) && $sortiert(Branchen::HANDWERK), 'Alle Einträge stehen alphabetisch');

$html = Branchen::auswahl('Handwerk – Maler');
pruefe(str_contains($html, '<optgroup label="Handwerk">') && str_contains($html, '<option value="Handwerk – Maler" selected>Maler</option>') && substr_count($html, ' selected') === 1, 'Gewerk steht unter „Handwerk“ und ist ausgewählt');
pruefe(str_contains(Branchen::auswahl(''), '<option value="" selected>– bitte wählen –</option>') && substr_count(Branchen::auswahl(''), ' selected') === 1, 'Leer: nichts vorbelegt');
pruefe(str_contains(Branchen::auswahl('Beratung <b>'), '<option value="Beratung &lt;b&gt;" selected>Beratung &lt;b&gt;</option>'), 'Alter Freitext bleibt als eigener Eintrag erhalten');

[$org] = testOrg($pdo, 'branche', 'euer', ['branche' => 'Handwerk – Elektro']);
$orgs = new Organisationen($pdo);
pruefe($orgs->nachId($org)['branche'] === 'Handwerk – Elektro', 'Gewählte Branche wird gespeichert');
erwarteFehler(fn() => testOrg($pdo, 'branche-frei', 'euer', ['branche' => 'Raumfahrt']), 'Branche', 'Registrierung: unbekannte Branche abgelehnt');

// Altbestand: Freitext direkt in die Datenbank schreiben
$alt = Tresor::werteZu($org, 'kbs_organisationen', ['branche' => 'Unternehmensberatung']);
$pdo->prepare('UPDATE kbs_organisationen SET branche = ? WHERE id = ?')->execute([$alt['branche'], $org]);
$daten = $orgs->nachId($org);
pruefe($daten['branche'] === 'Unternehmensberatung', 'Alter Freitext wird im Klartext gelesen');
$orgs->aendern($org, array_merge($daten, ['ort' => 'Ansbach']));
$neu = $orgs->nachId($org);
pruefe($neu['branche'] === 'Unternehmensberatung' && $neu['ort'] === 'Ansbach', 'Speichern mit altem Freitext klappt');
erwarteFehler(fn() => $orgs->aendern($org, array_merge($daten, ['branche' => 'Raumfahrt'])), 'Branche', 'Anderer Freitext wird abgelehnt');
$orgs->aendern($org, array_merge($daten, ['branche' => 'Gastronomie']));
pruefe($orgs->nachId($org)['branche'] === 'Gastronomie', 'Wechsel auf eine Branche aus der Liste');
