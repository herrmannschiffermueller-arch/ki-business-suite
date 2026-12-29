<?php
// Dateiname der Rechnung: RE-00001-Kundenname-2026.pdf; die Rechnungsnummer selbst bleibt RE-00001-2026
$r = ['id' => 7, 'nummer' => 'RE-00012-2026', 'empfaenger' => "Müller & Söhne Bau GmbH\nWeg 1\n91541 Rothenburg"];
pruefe(Rechnungen::dateiname($r) === 'RE-00012-Mueller-Soehne-Bau-GmbH-2026.pdf', 'Kundenname zwischen Nummer und Jahr, Umlaute umschrieben');
pruefe(Rechnungen::dateiname($r, 'xml') === 'RE-00012-Mueller-Soehne-Bau-GmbH-2026.xml', 'Die XRechnung heißt genauso');
pruefe(Rechnungen::dateiname(['empfaenger' => "../Ärger / \"Straße\"\r\nx"] + $r) === 'RE-00012-Aerger-Strasse-2026.pdf', 'Keine Pfad- und Sonderzeichen');
pruefe(mb_strlen(Rechnungen::dateiname(['empfaenger' => str_repeat('Lang ', 60)] + $r)) <= 80, 'Langer Name wird gekürzt');
pruefe(Rechnungen::dateiname(['empfaenger' => '***'] + $r) === 'RE-00012-2026.pdf', 'Ohne brauchbaren Namen bleibt die Nummer');
pruefe(Rechnungen::dateiname(['nummer' => null, 'empfaenger' => 'X'] + $r) === 'Entwurf-7.pdf', 'Entwurf ohne Nummer');
pruefe(Rechnungen::dateiname(['empfaenger' => "Herr Max Müller\nWeg 1"] + $r) === 'RE-00012-Max-Mueller-2026.pdf', 'Anrede gehört nicht zum Kundennamen');
pruefe(Rechnungen::dateiname(['empfaenger' => "Frau Dr. Erika Groß\nWeg 1"] + $r) === 'RE-00012-Dr-Erika-Gross-2026.pdf', 'Anrede Frau entfällt, Titel bleibt');
