<?php
// AGB: PDF im Wurzelverzeichnis, Inhalt aus lib/Agb.php, Pflicht-Checkbox bei der Registrierung

$datei = KBS_WURZEL . '/' . Agb::DATEI;
pruefe(is_file($datei), 'AGB-KBS-2026.pdf liegt im Wurzelverzeichnis');
pruefe(str_starts_with((string)file_get_contents($datei), '%PDF-'), 'AGB-Datei ist ein PDF');

$pdf = Agb::pdf();
pruefe(str_starts_with($pdf, '%PDF-') && str_contains($pdf, '%%EOF'), 'AGB-PDF wird erzeugt');
pruefe(preg_match_all('#/Type\s*/Page[^s]#', $pdf) >= 3, 'AGB-PDF hat mehrere Seiten');

$p = Agb::paragraphen();
pruefe(count($p) >= 15, 'AGB mit allen Paragraphen');
$alles = implode(' ', array_merge(...array_values($p)));
pruefe(str_contains($alles, 'Hetzner Online GmbH') && str_contains($alles, 'Software as a Service'), 'AGB nennen SaaS und Hetzner');
pruefe(str_contains($alles, Apps::TEST_TAGE . ' Tage') && str_contains($alles, RegistrierungsRechnung::ZAHLUNGSZIEL_TAGE . ' Tagen'), 'Testzeitraum und Zahlungsziel aus den Konstanten');
pruefe(str_contains(Agb::anbieterText(), RegistrierungsRechnung::betreiber()['name']), 'Anbieter aus RECHNUNG_BETREIBER');

$reg = (string)file_get_contents(KBS_WURZEL . '/registrieren.php');
pruefe(str_contains($reg, 'name="agb"') && str_contains($reg, "empty(\$_POST['agb'])"), 'Registrierung verlangt die Zustimmung zu den AGB');

// AVV nach Art. 28 DSGVO: PDF, Anlagen mit Unterauftragsverarbeitern, Verweis aus den AGB und Link bei der Registrierung
// Im öffentlichen Repository fehlt das unterschriebene PDF; dort erzeugt es die Installation.
$avvDatei = KBS_WURZEL . '/' . Avv::DATEI;
pruefe(!is_file($avvDatei) || str_starts_with((string)file_get_contents($avvDatei), '%PDF-'), 'AVV-KBS-2026.pdf im Wurzelverzeichnis ist, wenn vorhanden, ein PDF');
$avvPdf = Avv::pdf();
pruefe(str_starts_with($avvPdf, '%PDF-') && preg_match_all('#/Type\s*/Page[^s]#', $avvPdf) >= 3, 'AVV-PDF wird mit mehreren Seiten erzeugt');
$avv = Avv::abschnitte();
pruefe(isset($avv['Anlage 1 – Gegenstand, Zweck, Daten und Betroffene'], $avv['Anlage 2 – Technische und organisatorische Maßnahmen (Art. 32 DSGVO)'], $avv['Anlage 3 – Unterauftragsverarbeiter']), 'AVV mit den Anlagen 1 bis 3');
$anlage3 = implode(' ', $avv['Anlage 3 – Unterauftragsverarbeiter']);
pruefe(str_contains($anlage3, 'Hetzner Online GmbH') && str_contains($anlage3, 'Amazon Bedrock') && !str_contains($anlage3, 'Mistral AI') && str_contains($anlage3, 'eu-west-1'), 'Anlage 3 nennt Hetzner, Amazon Bedrock (EU-Region) und Mistral');
pruefe(str_contains(implode(' ', $avv['§ 5 Unterauftragsverarbeiter']), 'eigenen Zugang'), 'AVV regelt KI-Anbieter mit eigenem Zugang des Kunden');
pruefe(str_contains(implode(' ', $p['§ 13 Datenschutz und Auftragsverarbeitung']), Avv::DATEI), 'AGB § 13 verweist auf die AVV');
pruefe(str_contains($reg, 'url(Avv::DATEI)'), 'Registrierung verlinkt die AVV');

// Abgelaufene Testkonten ohne gebuchte Pakete: Löschung ohne weitere Frist, Export vorher selbst
$agbP = Agb::paragraphen();
$p4 = implode(' ', $agbP['§ 4 Kostenloser Testzeitraum']);
pruefe(str_contains($p4, 'ohne weitere Frist löschen') && str_contains($p4, 'über die Exportfunktion'), 'AGB § 4: Export selbst, Löschung ohne Frist');
pruefe(str_contains(implode(' ', $agbP['§ 12 Daten des Kunden, Export und Löschung']), '§ 4 Abs. 2'), 'AGB § 12 verweist auf die Ausnahme');
pruefe(str_contains(implode(' ', Avv::abschnitte()['§ 10 Rückgabe und Löschung']), 'ohne weitere Frist löschen'), 'AVV § 10 nennt die Ausnahme');
pruefe(Agb::STAND === '25. Dezember 2026' && Avv::STAND === '25. Dezember 2026', 'Stand der Vertragstexte angehoben');

// Verbundene Dienste und Websuche: eigener Zugang des Kunden bzw. Übermittlung auf Weisung, keine Unterauftragsverarbeiter
$p5 = implode(' ', Avv::abschnitte()['§ 5 Unterauftragsverarbeiter']);
foreach (['Google', 'Microsoft 365', 'Slack', 'Zoom', 'LinkedIn', 'ElevenLabs', 'DuckDuckGo'] as $dienst) {
    pruefe(str_contains($p5, $dienst) && str_contains(implode(' ', $agbP['§ 7 KI-Funktionen und Fachinhalte']), $dienst), "AVV § 5 und AGB § 7 nennen $dienst");
}
pruefe(!str_contains($anlage3, 'DuckDuckGo') && !str_contains($anlage3, 'Slack'), 'Verbundene Dienste stehen nicht als Unterauftragsverarbeiter in Anlage 3');
pruefe(str_contains(implode(' ', Avv::abschnitte()['§ 6 Ort der Verarbeitung und Drittländer']), '§ 5 Abs. 5 bis 7'), 'AVV § 6 nimmt die Übermittlungen an diese Dienste aus');

// Übrige Apps: AVV Anlage 1, besondere Kategorien eng zugelassen, KI-Funktionen außerhalb des Assistenten, Pakete in AGB § 2
$anlage1 = implode(' ', Avv::abschnitte()['Anlage 1 – Gegenstand, Zweck, Daten und Betroffene']);
foreach (['Personaldaten', 'Mitgliederdaten', 'Fahrtenbuchdaten', 'Marketingdaten', 'Einkaufsdaten', 'Wissensdatenbank'] as $art) {
    pruefe(str_contains($anlage1, $art), "AVV Anlage 1 nennt $art");
}
$p8avv = implode(' ', Avv::abschnitte()['§ 8 Pflichten des Verantwortlichen']);
pruefe(str_contains($p8avv, 'ohne Angabe einer Diagnose') && str_contains($p8avv, 'Art. 10') && str_contains($p8avv, 'KI-Modell'), 'AVV § 8: Art. 9 nur eng in Personal, nicht an KI');
pruefe(str_contains(implode(' ', Avv::abschnitte()['§ 2 Verantwortlichkeit und Weisungen']), 'Eingangsrechnungen'), 'AVV § 2: Weisung für alle KI-Funktionen');
$p2 = implode(' ', $agbP['§ 2 Vertragsgegenstand']);
foreach (Apps::PAKETE as [$paket]) {
    pruefe(str_contains($p2, $paket), "AGB § 2 nennt das Paket $paket");
}

// Plattform-Abrechnung: erste Rechnung, Jahresrabatt, Nachberechnung, Wechsel und Gutschrift
$p8 = implode(' ', $agbP['§ 8 Preise und Zahlung']);
pruefe(str_contains($p8, AbrechnungPlan::RABATT_PROZENT . ' %') && str_contains($p8, 'am 1.') && !str_contains($p8, 'Registrierungsmail'),
    'AGB § 8: Jahresrabatt, Rechnung am 1., nicht mehr mit der Registrierungsmail');
pruefe(str_contains($p8, 'Vereinsverwaltung') === false && str_contains($p8, 'Laufzeit von zwölf Monaten') && !str_contains($p8, 'Zusatzrechnung'),
    'AGB § 8: Wechsel der Zahlungsweise, keine Nachbuchungen');
$p10 = implode(' ', $agbP['§ 10 Laufzeit und Kündigung']);
pruefe(str_contains($p10, 'Beginn der jährlichen Zahlung') && str_contains($p10, 'Gutschrift'), 'AGB § 10: Laufzeit ab Beginn der jährlichen Zahlung, Gutschrift');
pruefe(str_contains(SuiteHilfe::THEMEN['Abrechnung'][1] ?? '', AbrechnungPlan::RABATT_PROZENT . ' %')
    && !str_contains(SuiteHilfe::THEMEN['Einstellungen'][1], 'die Änderung gilt sofort'), 'Hilfe beschreibt die Abrechnung');

// Firmenpostfächer der Benutzer: AVV Anlage 1 und Hilfe
$anlage1 = implode(' ', Avv::abschnitte()['Anlage 1 – Gegenstand, Zweck, Daten und Betroffene']);
pruefe(str_contains($anlage1, 'Firmenpostfächer') && str_contains($anlage1, 'Zugangsdaten'), 'AVV Anlage 1 nennt Firmenpostfächer und deren Zugangsdaten');
pruefe(str_contains($anlage1, 'gelesene Mailinhalte an das gewählte KI-Modell'), 'AVV Anlage 1: Mailinhalte gehen an das KI-Modell');
$hilfe = SuiteHilfe::suchen('Firmenpostfach einrichten');
pruefe(($hilfe[0]['thema'] ?? '') === 'Firmenpostfach' && str_contains($hilfe[0]['text'], 'Mein Profil') && str_contains($hilfe[0]['text'], 'Benutzer-Postfächer'), 'Hilfe erklärt das Firmenpostfach');

// App „Reisekosten“: in beiden Paketen der AGB und in den Anlagen der AVV
$agbText = implode("\n", array_merge(...array_values(Agb::paragraphen())));
$avvText = implode("\n", array_merge(...array_values(Avv::abschnitte())));
pruefe(substr_count($agbText, 'Reisekosten') === 2, 'AGB nennen die Reisekosten in beiden Paketen');
foreach (['Reisekostendaten:', 'Fahrer, Reisende', 'Fahrtenbuch und Reisekosten', 'nur ihre eigenen Abrechnungen', 'sichtbar; Belege werden verschlüsselt'] as $teil) {
    pruefe(str_contains($avvText, $teil), "AVV enthält: $teil");
}
