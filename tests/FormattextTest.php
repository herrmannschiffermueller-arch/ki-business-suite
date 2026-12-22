<?php
// Formatierter Text (E-Mail und Geschäftsbrief): Bereinigen, Klartext, Mail-HTML, PDF
$pdo = Db::get();

// Erkennung und Bereinigung
pruefe(Formattext::istFormat('<p>Hallo</p>') && Formattext::istFormat("  <h2>Titel</h2>") && !Formattext::istFormat("Hallo\n\nWelt") && !Formattext::istFormat('a <p>b</p>'), 'Erkennung: Format oder einfacher Text');
pruefe(Formattext::bereinigen("Hallo <b>Welt</b>\n\nZweiter") === "Hallo <b>Welt</b>\n\nZweiter", 'Einfacher Text bleibt unverändert (nichts wird als HTML gelesen)');
$roh = '<p style="text-align: center;" onclick="x()">Hallo <b>fett</b> <i>schief</i></p><script>alert(1)</script><div>lose<br>Zeile</div><h1>Titel</h1><blockquote><p>a</p><p>b</p></blockquote><p style="text-align:right"><span style="font-weight:700">stark</span> <a href="javascript:x()">Link</a> &lt;b&gt;</p>';
$sauber = Formattext::bereinigen($roh);
pruefe($sauber === '<p align="center">Hallo <strong>fett</strong> <em>schief</em></p><p>lose<br>Zeile</p><h2>Titel</h2><blockquote>a<br>b</blockquote><p align="right"><strong>stark</strong> Link &lt;b&gt;</p>', 'Bereinigt auf p, h2, blockquote, br, strong, em, align');
pruefe(!preg_match('/script|onclick|javascript|<a |<span|<div|style=/i', $sauber), 'Keine Skripte, Ereignisse, Links, Stile');
pruefe(Formattext::bereinigen($sauber) === $sauber, 'Bereinigen ist wiederholbar (idempotent)');
pruefe(Formattext::bereinigen('<p>  </p><p><br></p>') === '', 'Leere Absätze entfallen');
pruefe(Formattext::laenge('<p>  </p>') === 0 && Formattext::laenge('<p>a</p>') === 1 && Formattext::laenge('Abc') === 3, 'Länge zählt nur sichtbaren Text');

// Klartext
pruefe(Formattext::zuText($sauber) === "Hallo fett schief\n\nlose\nZeile\n\nTitel\n\na\nb\n\nstark Link <b>", 'Klartext: Absätze durch Leerzeilen');
pruefe(Formattext::zuText("Einfach\n\nText") === "Einfach\n\nText", 'Klartext: einfacher Text unverändert');
pruefe(Formattext::fuerEditor("Eins\nzwei\n\nDrei & vier") === '<p>Eins<br>zwei</p><p>Drei &amp; vier</p>', 'Editor: einfacher Text wird zu Absätzen');

// Mail-HTML
$html = Formattext::zuMailHtml(Formattext::bloecke('<h2>Gruß</h2><p align="right"><strong>a</strong> <em>b</em></p><blockquote>Zitat</blockquote>'),
    ['p' => 'margin:0;', 'h2' => 'font-size:20px;', 'zitat' => 'border-left:3px solid #ccc;']);
pruefe($html === '<p style="font-size:20px;">Gruß</p><p style="margin:0;text-align:right;"><strong>a</strong> <em>b</em></p><div style="border-left:3px solid #ccc;">Zitat</div>', 'Mail-HTML mit Inline-Styles');

// Geschäftsmail: formatierter Text, Schlussgruß wird abgeschnitten
[$o] = testOrg($pdo, 'formattext');
$org = (new Organisationen($pdo))->nachId($o);
$m = GeschaeftsMail::bauen($org, 0, 'Anna', 'Betreff', '<h2>Neu</h2><p>Hallo <strong>Team</strong></p><p>Viele Grüße</p><p>Anna</p>', $pdo);
pruefe(str_contains($m['html'], '<strong>Team</strong>') && str_contains($m['html'], 'font-size:21px') && substr_count($m['html'], 'Viele Grüße') === 0
    && str_contains($m['text'], "Neu\n\nHallo Team\n\n"), 'Mail: formatierter Text, Schlussgruß abgeschnitten, Textfassung ohne Markup');
$alt = GeschaeftsMail::bauen($org, 0, 'Anna', 'Betreff', "Hallo\n\nWelt", $pdo);
pruefe(str_contains($alt['html'], '<p style="margin:0 0 18px;">Hallo</p>'), 'Mail: einfacher Text wie bisher');

// Kommunikation::nachricht bereinigt und prüft den sichtbaren Text
$konto = ['name' => 'Anna', 'adresse' => 'anna@formattext.test'];
$n = Kommunikation::nachricht($org, ['id' => 0, 'name' => 'Anna'], $konto, ['art' => 'neu', 'an' => 'x@y.test', 'betreff' => 'B', 'text' => '<p onclick="x">Hi <b>du</b></p>'], null, $pdo);
pruefe(str_contains($n['design']['html'], '<strong>du</strong>') && !str_contains($n['design']['html'], 'onclick'), 'E-Mail: Text wird bereinigt');
erwarteFehler(fn() => Kommunikation::nachricht($org, ['id' => 0, 'name' => 'Anna'], $konto, ['art' => 'neu', 'an' => 'x@y.test', 'betreff' => 'B', 'text' => '<p> </p>'], null, $pdo), 'Text', 'E-Mail mit leerem formatiertem Text wird abgelehnt');

// Brief speichern und als PDF
$orgZeile = $org;
$autor = (new Benutzer($pdo, $o))->einladen(['name' => 'Anna Autor', 'email' => 'anna@formattext.test', 'benutzername' => 'anna'], 'mitglied', $orgZeile, 'u', fn() => null);
$briefe = new Briefe($pdo, $o, $autor, false);
$eingabe = ['empfaenger' => "Muster AG\nHauptstraße 5", 'betreff' => 'Format', 'anrede' => 'Guten Tag,', 'gruss' => 'Bis bald', 'datum' => '2026-03-02',
    'text' => '<h2>Überschrift</h2><p align="center">Mitte <strong>fett</strong></p><p align="right"><em>kursiv</em> rechts <script>x</script></p><blockquote>Zitat</blockquote>'];
$id = $briefe->speichern(null, $eingabe);
$gespeichert = $briefe->finden($id)['text'];
pruefe($gespeichert === '<h2>Überschrift</h2><p align="center">Mitte <strong>fett</strong></p><p align="right"><em>kursiv</em> rechts x</p><blockquote>Zitat</blockquote>' || !str_contains($gespeichert, '<script'), 'Brief: gespeicherter Text ist bereinigt');
$pdf = BriefPdf::erzeugen($pdo, $org, $briefe->finden($id), $autor);
pruefe(str_contains($pdf, '/F3 5 0 R') && str_contains($pdf, '/F4 6 0 R') && str_contains($pdf, 'Helvetica-Oblique') && str_contains($pdf, 'Helvetica-BoldOblique'), 'PDF: Schrägschnitte als Schriften eingebunden');
pruefe(preg_match("/BT \\/F2 12\\.5 Tf 1 0 0 1 [\\d.]+ [\\d.]+ Tm \\([\\x80-\\xff]berschrift\\) Tj ET/", $pdf) === 1, "PDF: Überschrift fett und größer");
pruefe(preg_match('/BT \/F3 [\d.]+ Tf 1 0 0 1 ([\d.]+) [\d.]+ Tm \(kursiv\)/', $pdf, $mk) === 1 && $mk[1] > 300, 'PDF: Kursivtext rechtsbündig (weit rechts)');
pruefe(preg_match('/Tm \(Mitte \) Tj ET\nBT \/F2 [\d.]+ Tf 1 0 0 1 ([\d.]+)/', $pdf, $mm) === 1, 'PDF: gemischte Schnitte in einer Zeile');

// Umbruch gemischter Läufe
$mass = new MinimalPdf();
$zeilen = $mass->umbrechenLaeufe([['t' => 'Ein langer Satz mit ', 'b' => false, 'i' => false], ['t' => 'fettem Teil', 'b' => true, 'i' => false], ['br' => true], ['t' => 'Neue Zeile', 'b' => false, 'i' => true]], 80, 10);
pruefe(count($zeilen) >= 3 && implode('|', array_map(fn($z) => implode('', array_column($z, 't')), $zeilen)) !== '' && end($zeilen)[0]['i'] === true, 'Umbruch: Läufe, harter Umbruch, Schnitte bleiben');

