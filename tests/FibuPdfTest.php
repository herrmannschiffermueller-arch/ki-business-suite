<?php
// FIBU-PDF-Export: Umsatzsteuer-Kategorien und Überleitung, Varianten Finanzamt und Steuerberater in EÜR und Doppik,
// Kennzeichnung „Vorläufig“, vollständige Listen, Mandantentrennung und Nachrüsten bestehender EÜR-Organisationen.
$pdo = Db::get();
$orgs = new Organisationen($pdo);
$lade = fn(int $id) => $orgs->nachId($id);
// Sichtbarer Text eines PDFs (Zeichenketten der Textbefehle), für Vergleiche wieder als UTF-8
$text = static function (string $pdf): string {
    preg_match_all('/\((?:\\\\.|[^\\\\)])*\) Tj/s', $pdf, $m);
    $teile = array_map(fn($t) => stripcslashes(substr($t, 1, -4)), $m[0]);
    return (string)iconv('Windows-1252', 'UTF-8//IGNORE', implode("\n", $teile));
};

// ---------- EÜR ----------
[$eId, $eAdmin] = testOrg($pdo, 'pdf-euer', 'euer', ['steuernummer' => '203/123/45678', 'finanzamt' => 'Ansbach', 'steuerberater' => 'Kanzlei Huber']);
$org = $lade($eId);
pruefe($org['finanzamt'] === 'Ansbach' && $org['steuerberater'] === 'Kanzlei Huber', 'Finanzamt und Steuerberater werden gespeichert');
pruefe(str_starts_with((string)$pdo->query("SELECT HEX(finanzamt) FROM kbs_organisationen WHERE id = $eId")->fetchColumn(), strtoupper(bin2hex('kbs1:'))), 'Finanzamt liegt verschlüsselt in der Datenbank');

$euer = new Euer($pdo, $eId);
$kat = fn(string $typ, string $name) => (int)array_column($euer->kategorien($typ), 'id', 'name')[$name];
$konto = (int)$euer->konten()[0]['id'];
$buche = fn(string $datum, string $typ, string $name, int $brutto, int $satz, string $t = 'Test') => $euer->buchen(
    ['datum' => $datum, 'typ' => $typ, 'konto_id' => $konto, 'kategorie_id' => $kat($typ, $name), 'text' => $t, 'brutto' => $brutto, 'ust_satz' => $satz]);

$buche('2025-02-01', 'einnahme', 'Umsatzerlöse', 119000, 19);
$buche('2025-03-01', 'ausgabe', 'Bürobedarf', 23800, 19);
$zahlung = $buche('2025-05-10', 'ausgabe', Fibu::UST_KATEGORIEN['ausgabe'], 10000, 19);
$buche('2025-08-10', 'einnahme', Fibu::UST_KATEGORIEN['einnahme'], 2000, 19);
$euer->stornieren($buche('2025-09-01', 'ausgabe', 'Raumkosten', 50000, 19), '2025-09-02');
pruefe((int)$euer->buchung($zahlung)['ust_satz'] === 0, 'Zahlung ans Finanzamt wird ohne Umsatzsteuer gebucht');

$a = $euer->auswertung(2025);
pruefe($a['summe_einnahmen'] === 100000 && $a['summe_ausgaben'] === 20000 && $a['gewinn'] === 80000, 'Nettoergebnis ohne Zahlung und Erstattung');
pruefe($a['ust_gezahlt'] === 10000 && $a['ust_erstattet'] === 2000, 'Zahlung und Erstattung getrennt ausgewiesen');
$bruttoSumme = 0;
foreach ($euer->liste(2025) as $b) {
    $bruttoSumme += ($b['typ'] === 'einnahme' ? 1 : -1) * Geld::ausDb($b['brutto']);
}
pruefe($a['gewinn_brutto'] === $bruttoSumme && $a['gewinn_brutto'] === 87200, 'Überleitung = alle Einnahmen brutto minus alle Ausgaben brutto');
pruefe(array_sum(array_column($euer->monatsergebnisse(2025), 'ausgaben')) === 20000, 'Monatswerte ohne Zahlung ans Finanzamt');
$ctl = array_column((new ControllingFinanz($pdo, $org))->planbar(), 'name');
pruefe(!in_array(Fibu::UST_KATEGORIEN['ausgabe'], $ctl, true), 'Controlling bietet die Kategorie nicht an');
$ist = array_column((new ControllingFinanz($pdo, $org))->posten(2025), 'name');
pruefe(!array_intersect(array_values(Fibu::UST_KATEGORIEN), $ist), 'Controlling-Posten ohne Zahlung und Erstattung');
pruefe(array_sum(array_column((new ControllingFinanz($pdo, $org))->monatsverlauf(2025), 'ist')) === 20000, 'Controlling-Ist ohne Zahlung ans Finanzamt');

$fp = new FibuPdf($pdo, $org);
pruefe($fp->jahre('2026-12-23') === [2026, 2025], 'Jahre der EÜR, neueste zuerst');
pruefe($fp->vorlaeufig(2025, '2026-12-23') && $fp->vorlaeufig(2026, '2026-12-23'), 'EÜR: vorläufig bis zum Jahresabschluss');
(new Anlagen($pdo, $eId))->festschreiben(2025, '2026-12-23');
pruefe($fp->vorlaeufig(2025), 'EÜR: festgeschriebene AfA allein ist kein Abschluss');
(new Jahresabschluss($pdo, $org, $eAdmin))->abschliessen(2025, '2026-12-23');
pruefe(!$fp->vorlaeufig(2025), 'EÜR: nach dem Abschluss nicht mehr vorläufig');
$amt = $text($fp->pdf(2025, 'finanzamt', '2026-12-23'));
pruefe(str_contains($amt, 'Einnahmen-Überschuss-Rechnung 2025') && str_contains($amt, '203/123/45678') && str_contains($amt, 'Ansbach')
    && str_contains($amt, 'Kanzlei Huber') && str_contains($amt, 'Gewinn nach Überleitung') && str_contains($amt, '872,00'), 'Finanzamt: Deckblatt, EÜR und Überleitung');
pruefe(!str_contains($amt, 'Buchungsliste') && !str_contains($amt, 'Vorläufig'), 'Finanzamt: keine Einzelbuchungen, abgeschlossenes Jahr ohne Kennzeichen');
$stb = $text($fp->pdf(2025, 'steuerberater', '2026-12-23'));
pruefe(str_contains($stb, 'Buchungsliste (6 Buchungen') && str_contains($stb, '-238,00') && str_contains($stb, 'Umsatzsteuer je Quartal'), 'Steuerberater: Liste mit Vorzeichen und Umsatzsteuer');
pruefe($fp->dateiname(2025, 'finanzamt') === 'EUER-2025-Finanzamt.pdf', 'Dateiname');
erwarteFehler(fn() => $fp->pdf(2019, 'finanzamt'), 'keine Buchführung', 'Unbekanntes Jahr wird nicht still ersetzt');
erwarteFehler(fn() => $fp->pdf(2025, 'bank'), 'Finanzamt oder Steuerberater', 'Unbekannte Variante');

// Lange Liste: mehrere Seiten, nichts abgeschnitten, Kopfzeile und „Vorläufig“ auf jeder Seite
$lang = str_repeat('Ausführliche Beschreibung der Leistung ', 6) . 'SCHLUSSWORT';
for ($i = 1; $i <= 520; $i++) {
    $buche('2026-03-01', 'ausgabe', 'Bürobedarf', 100 + $i, 19, $i === 1 ? $lang : "Posten $i");
}
$pdf = $fp->pdf(2026, 'steuerberater', '2026-12-23');
$stb = $text($pdf);
$seiten = preg_match_all('/\/Type \/Page\b/', $pdf);
pruefe($seiten > 5 && substr_count($stb, 'Vorläufig') === $seiten, "„Vorläufig“ auf allen $seiten Seiten");
pruefe(str_contains($stb, 'Posten 520') && str_contains($stb, 'SCHLUSSWORT') && str_contains($stb, 'Buchungsliste (520 Buchungen'), 'Mehr als 500 Buchungen, lange Texte vollständig');
pruefe(substr_count($stb, "\nBrutto €") >= $seiten - 3, 'Kopfzeile der Liste wiederholt sich');

// Zweite Organisation sieht nichts davon
[$fremd] = testOrg($pdo, 'pdf-fremd', 'euer');
$f = $text((new FibuPdf($pdo, $lade($fremd)))->pdf(2026, 'steuerberater', '2026-12-23'));
pruefe(!str_contains($f, 'Posten 520') && !str_contains($f, '203/123'), 'Mandantentrennung');
pruefe(in_array('Die Steuernummer fehlt (Einstellungen → Organisation).', (new FibuPdf($pdo, $lade($fremd)))->hinweise(2026, '2026-12-23'), true), 'Hinweis auf fehlende Steuernummer');

// Nachrüsten: bestehende EÜR ohne die beiden Kategorien bekommt sie samt Sachkonto
$pdo->prepare("DELETE FROM kbs_euer_kategorien WHERE org_id = ? AND name IN (?, ?)")->execute([$fremd, ...array_values(Fibu::UST_KATEGORIEN)]);
Db::nachruesten($pdo);
$konten = array_column((new Euer($pdo, $fremd))->kategorien(), 'konto', 'name');
pruefe(($konten[Fibu::UST_KATEGORIEN['ausgabe']] ?? null) === '3820' && ($konten[Fibu::UST_KATEGORIEN['einnahme']] ?? null) === '3820', 'Nachrüsten legt die Kategorien an');

// ---------- Doppik ----------
[$dId] = testOrg($pdo, 'pdf-dp', 'doppik', ['kontenrahmen' => 'skr04']);
$org = $lade($dId);
$jahre = new DpJahre($pdo, $dId);
$jahr = (int)date('Y');
$bu = new DpBuchungen($pdo, $dId);
$bu->buchen("$jahr-01-02", 'Eröffnung Bank', [['konto' => '1800', 'soll' => 1000000], ['konto' => '9000', 'haben' => 1000000]]);
$bu->buchen("$jahr-01-02", 'Eröffnung Kapital', [['konto' => '9000', 'soll' => 1000000], ['konto' => '2000', 'haben' => 1000000]]);
$bu->buchen("$jahr-02-10", 'Ausgangsrechnung Müller', [['konto' => '1200', 'soll' => 119000], ['konto' => '4400', 'haben' => 119000, 'ust' => 'ust19']]);
(new Anlagen($pdo, $dId))->anlegen(['bezeichnung' => 'Notebook Büro', 'datum' => "$jahr-03-01", 'betrag' => 150000, 'methode' => 'linear', 'nd' => 3, 'anlage_konto' => '0650', 'afa_konto' => '']);
$fp = new FibuPdf($pdo, $org);
pruefe($fp->vorlaeufig($jahr), 'Doppik: offenes Geschäftsjahr ist vorläufig');
$amt = $text($fp->pdf($jahr, 'finanzamt'));
pruefe(str_contains($amt, "Jahresabschluss $jahr") && str_contains($amt, 'Aktiva') && str_contains($amt, 'Gewinn- und Verlustrechnung')
    && str_contains($amt, 'Jahresüberschuss') && !str_contains($amt, 'Journal ('), 'Finanzamt: Bilanz und GuV ohne Journal');
$stb = $text($fp->pdf($jahr, 'steuerberater'));
pruefe(str_contains($stb, 'Summen- und Saldenliste') && str_contains($stb, 'Journal (3 Buchungen)') && str_contains($stb, 'Ausgangsrechnung Müller')
    && str_contains($stb, 'Anlagenspiegel') && str_contains($stb, 'noch nicht gebucht') && str_contains($stb, 'Umsatzsteuer je Quartal'), 'Steuerberater: alle Teile, offene AfA markiert');
pruefe((bool)array_filter($fp->hinweise($jahr), fn($h) => str_contains($h, 'Abschreibung')), 'Hinweis auf nicht gebuchte AfA');
$jahre->setzeSperre((int)$jahre->nachJahr($jahr)['id'], true);
pruefe(!$fp->vorlaeufig($jahr) && !str_contains($text($fp->pdf($jahr, 'finanzamt')), 'Vorläufig'), 'Gesperrtes Jahr ohne Kennzeichen');
erwarteFehler(fn() => $fp->pdf($jahr - 5, 'finanzamt'), 'keine Buchführung', 'Doppik: Jahr ohne Geschäftsjahr abgelehnt');
