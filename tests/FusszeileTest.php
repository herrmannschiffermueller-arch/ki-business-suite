<?php
// Umbruch langer Kontaktangaben in der Fußzeile von Rechnung und Geschäftsbrief
$pdf = new MinimalPdf();
$passt = fn(array $zeilen, float $breite): bool => array_filter($zeilen, fn($z) => $pdf->breite($z, 7.5) > $breite) === [];

$web = 'Internet: https://www.neumannmeistermalerbetrieb.de';
$zeilen = $pdf->umbrechenAdresse($web, 155, 7.5);
pruefe(count($zeilen) > 1 && $passt($zeilen, 155), 'Lange Internetadresse bleibt in der Spalte');
pruefe($zeilen[0] === 'Internet:' && str_ends_with((string)end($zeilen), 'betrieb.de'), 'Umbruch vor der Adresse, Endung bleibt am Namen');

$mail = 'E-Mail: buchhaltung@neumann-meister-malerbetrieb.de';
$zeilen = $pdf->umbrechenAdresse($mail, 100, 7.5);
pruefe($passt($zeilen, 100) && str_replace(' ', '', implode('', $zeilen)) === str_replace(' ', '', $mail), 'E-Mail-Adresse bricht ohne Verlust um');
pruefe(array_filter(array_slice($zeilen, 1, -1), fn($z) => !preg_match('/[@-]$/', $z)) === [], 'E-Mail-Adresse bricht nur nach @ oder Bindestrich um');

pruefe($pdf->umbrechenAdresse('Telefon: 0171 5184376', 155, 7.5) === ['Telefon: 0171 5184376'], 'Kurze Angabe bleibt eine Zeile');
