<?php
// GiroCode (EPC069-12): Aufbau des Textes, Byte-Grenze, QR-Bild als SVG und der Weg „QR“ an der Überweisung
$pdo = Db::get();
$iban = 'DE02500105170137075030';

$t = GiroCode::text('Müller & Söhne', $iban, 11662, 'R-1 vom 12.11.2026');
pruefe($t === "BCD\n002\n1\nSCT\n\nMüller & Söhne\nDE02500105170137075030\nEUR116.62\n\n\nR-1 vom 12.11.2026", 'Aufbau nach EPC069-12');
pruefe(substr_count(GiroCode::text("A\nB", $iban, 1, "C\r\nD"), "\n") === 10, 'Zeilenumbrüche in Name und Zweck werden entfernt');
pruefe(str_contains(GiroCode::text('A', $iban, 5, 'z'), "\nEUR0.05\n"), 'Cent-Beträge mit zwei Stellen');
$lang = GiroCode::text(str_repeat('Ü', 90), $iban, 99999999999, str_repeat('ß', 140));
pruefe(strlen($lang) <= 331 && mb_check_encoding($lang, 'UTF-8') && explode("\n", $lang)[5] === str_repeat('Ü', 70), 'Höchstens 331 Byte: erst der Zweck gekürzt, der Name auf 70 Zeichen');
erwarteFehler(fn() => GiroCode::text('A', $iban, 100000000000, 'z'), 'höchstens', 'Betrag über der Grenze des GiroCodes');

// Bild: quadratisch mit vier Modulen Rand; die größte Nutzlast passt in Version 13 (69 Module)
$svg = GiroCode::svg($t);
pruefe(str_starts_with($svg, '<svg') && str_contains($svg, '<path') && !str_contains($svg, 'style='), 'SVG ohne GD und ohne style-Attribute');
$voll = str_repeat('a', 331);
pruefe(str_contains(GiroCode::svg($voll), 'viewBox="0 0 77 77"'), '331 Byte passen in Version 13');
erwarteFehler(fn() => GiroCode::svg($voll . 'a'), 'zu lang', 'Mehr als Version 13 wird abgewiesen');

// An der Überweisung
[$o, $u] = testOrg($pdo, 'giro', 'euer', ['iban' => 'DE89370400440532013000']);
$lid = (new Lieferanten($pdo, $o))->anlegen(['firmenname' => 'Girolieferant', 'iban' => $iban]);
$er = new Eingangsrechnungen($pdo, $o);
$id = $er->speichern(null, ['kontakt_id' => $lid, 'rechnungsnummer' => 'G-1', 'datum' => date('Y-m-d'), 'netto' => '100,00', 'ust_satz' => '19']);
$er->statusSetzen($id, 'geprueft');
$er->statusSetzen($id, 'freigegeben');
$ueb = new Ueberweisungen($pdo, $o);
$admin = (new Benutzer($pdo, $o))->nachId($u);
$uid = $ueb->vorbereiten($id, $admin);
erwarteFehler(fn() => $ueb->qr($uid, ['rolle' => 'mitglied'] + $admin), 'Administrator', 'Nicht-Admin abgewiesen');
pruefe($ueb->fuerRechnung($id)['weg'] === null, 'Abgewiesen: kein Weg gesetzt');
pruefe(str_starts_with($ueb->qr($uid, $admin), '<svg') && $ueb->fuerRechnung($id)['weg'] === 'qr', 'QR-Code angezeigt: Weg „QR“ vermerkt');
$pdo->prepare("UPDATE kbs_einkauf_ueberweisungen SET weg = 'datei' WHERE id = ?")->execute([$uid]);
erwarteFehler(fn() => $ueb->qr($uid, $admin), 'SEPA-Datei', 'Steht in einer SEPA-Datei: kein QR-Code (sonst droht doppelte Zahlung)');
$pdo->prepare("UPDATE kbs_einkauf_ueberweisungen SET weg = NULL, status = 'ausgefuehrt' WHERE id = ?")->execute([$uid]);
erwarteFehler(fn() => $ueb->qr($uid, $admin), 'nicht mehr offen', 'Nur offene Überweisungen');
