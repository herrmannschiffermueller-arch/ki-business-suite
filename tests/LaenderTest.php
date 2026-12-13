<?php
// Feld „Land“: Auswahl mit Bundesländern und Kantonen, Anschrift ohne Region
$pdo = Db::get();

pruefe(count(Laender::REGIONEN['Deutschland']) === 16 && count(Laender::REGIONEN['Schweiz']) === 26 && count(Laender::REGIONEN['Österreich']) === 9, '16 Bundesländer, 26 Kantone, 9 Bundesländer');
$alle = Laender::werte();
pruefe(max(array_map('mb_strlen', $alle)) <= 60 && count($alle) === count(array_unique($alle)), 'Alle Werte passen ins Feld und sind eindeutig');
pruefe(Laender::land('Deutschland – Bayern') === 'Deutschland' && Laender::land('Schweiz – Zürich') === 'Schweiz' && Laender::land('Niederlande') === 'Niederlande', 'Land ohne Region');
$html = Laender::auswahl('Deutschland – Hessen');
pruefe(str_contains($html, '<optgroup label="Schweiz">') && str_contains($html, '<option value="Deutschland – Hessen" selected>') && substr_count($html, ' selected') === 1, 'Gespeicherter Wert ist ausgewählt');
pruefe(str_contains(Laender::auswahl(''), '<option value="Deutschland" selected>'), 'Leer: Deutschland vorbelegt');
pruefe(str_contains(Laender::auswahl('Peru <b>'), '<option value="Peru &lt;b&gt;" selected>'), 'Anderer gespeicherter Wert bleibt erhalten');

[$org] = testOrg($pdo, 'laender', 'euer');
$k = new Kontakte($pdo, $org);
$anschrift = fn(string $land) => $k->anschrift($k->nachId($k->speichern(null, ['typ' => 'firma', 'firmenname' => 'X', 'ort' => 'Ort', 'land' => $land])));
pruefe($anschrift('Deutschland – Bayern') === ['X', 'Ort'], 'Inland: keine Länderzeile trotz Bundesland');
pruefe($anschrift('Österreich – Tirol') === ['X', 'Ort', 'Österreich'], 'Ausland: nur das Land in der Anschrift');
