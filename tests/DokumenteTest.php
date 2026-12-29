<?php
// Dokumente (Werkzeuge): privat je Benutzer, verschlüsselt, Freigabe lesend, Versionen, Download als TXT, DOCX und ODT
$pdo = Db::get();

[$org, $admin] = testOrg($pdo, 'dokument', 'euer');
[$fremdOrg, $fremdAdmin] = testOrg($pdo, 'dokument-fremd', 'euer');
$mia = (new Benutzer($pdo, $org))->anlegen(['name' => 'Mia Dokument', 'email' => 'mia@dokument.test', 'benutzername' => 'mia-dokument',
    'passwort' => 'Geheim-Wort-1', 'passwort2' => 'Geheim-Wort-1'], 'mitglied');
$n = new Dokumente($pdo, $org, $mia);
$a = new Dokumente($pdo, $org, $admin);
$f = new Dokumente($pdo, $fremdOrg, $fremdAdmin);
$abgelehnt = static function (callable $tun, string $teil): bool {
    try {
        $tun();
    } catch (EingabeFehler $e) {
        return str_contains($e->getMessage(), $teil);
    }
    return false;
};

// ---------- Anlegen, Speichern, Bereinigen ----------
$id = $n->anlegen('  Protokoll  ');
$x = $n->laden($id);
pruefe($x['name'] === 'Protokoll' && $x['inhalt'] === '' && $x['version'] === 1 && $x['eigene'] && !$x['freigegeben'], 'Neues Dokument: leer, Version 1, privat');
// So liefert es der Editor: erste Zeile ohne Absatz, fremde Elemente dabei
$html = 'Erste Zeile<h2>Über Größe</h2><p align="center">Ein <strong>fetter</strong> und <em>kursiver</em> Satz &amp; &lt;mehr&gt;<br>neue Zeile</p><blockquote>Zitat</blockquote><script>alert(1)</script>';
$v = $n->speichern($id, $html, 'Protokoll', 1);
$inhalt = $n->laden($id)['inhalt'];
pruefe($v === 2 && str_starts_with($inhalt, '<p>Erste Zeile</p><h2>Über Größe</h2>') && !str_contains($inhalt, 'script') && !str_contains($inhalt, 'alert'),
    'Gespeichert und bereinigt, auch ohne führenden Absatz');
pruefe($n->speichern($id, $inhalt, 'Protokoll', 2) === 2, 'Unverändert gespeichert: Version bleibt');
$roh = $pdo->query("SELECT CONCAT('#', `name`), CONCAT('#', inhalt) FROM kbs_dokumente WHERE id = $id")->fetch(PDO::FETCH_NUM);
pruefe(str_starts_with($roh[0], '#' . Tresor::PRAEFIX) && str_starts_with($roh[1], '#' . Tresor::PRAEFIX) && !str_contains($roh[1], 'Zitat'), 'Name und Inhalt verschlüsselt');
pruefe($abgelehnt(fn() => $n->speichern($id, '<p>alt</p>', 'Protokoll', 1), 'inzwischen'), 'Veraltete Version wird abgelehnt');
pruefe($abgelehnt(fn() => $n->speichern($id, '<p>' . str_repeat('a', Dokumente::MAX_ZEICHEN) . '</p>', 'x', 2), 'zu lang'), 'Zu lange Texte werden abgelehnt, nicht gekürzt');
pruefe($abgelehnt(fn() => $n->anlegen('   '), 'Namen'), 'Name ist Pflicht');

// Nach einem Speicherfehler zeigt die Seite den eingegebenen Text erneut: nie als sichtbaren Quelltext
pruefe(Dokumente::fuerEditor('Erste Zeile<h2>Titel</h2>') === '<p>Erste Zeile</p><h2>Titel</h2>' && Dokumente::fuerEditor('') === '', 'Text ohne führenden Absatz bleibt formatiert');
pruefe($abgelehnt(fn() => $n->speichern($id, str_repeat('"', Dokumente::MAX_ZEICHEN), 'x', 2), 'zu lang'), 'Auch durch Maskieren zu lang gewordene Texte werden abgelehnt');

// ---------- Zugriff ----------
pruefe($abgelehnt(fn() => $a->laden($id), 'nicht') && $abgelehnt(fn() => $f->laden($id), 'nicht') && $a->freigegebene() === [], 'Privat: andere sehen nichts');
$n->freigeben($id, true);
pruefe($a->laden($id)['eigene'] === false && count($a->freigegebene()) === 1 && $abgelehnt(fn() => $a->speichern($id, '<p>x</p>', 'x', 2), 'nicht')
    && $abgelehnt(fn() => $a->loeschen($id), 'nicht') && $abgelehnt(fn() => $f->laden($id), 'nicht'), 'Freigegeben: Organisation liest nur, fremde Organisation nichts');

// ---------- Export ----------
$txt = DokumentExport::erzeugen('txt', $inhalt);
pruefe($txt === "Erste Zeile\r\n\r\nÜber Größe\r\n\r\nEin fetter und kursiver Satz & <mehr>\r\nneue Zeile\r\n\r\nZitat\r\n", 'TXT: Absätze mit Leerzeile, Windows-Zeilenenden');
$eintrag = static function (string $zip, string $name): string {
    $d = tempnam(sys_get_temp_dir(), 'dok');
    file_put_contents($d, $zip);
    try {
        ZipSchreiber::eintraege($d);
        return (string)(WissenText::zipLesen($zip, [$name])[$name] ?? '');
    } finally {
        unlink($d);
    }
};
$xmlGueltig = static function (string $xml): bool {
    $alt = libxml_use_internal_errors(true);
    $ok = (new DOMDocument())->loadXML($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($alt);
    return $ok;
};
$mitSteuerzeichen = $inhalt . "<p>Glocke\x07Ende</p>";
$docx = DokumentExport::erzeugen('docx', $mitSteuerzeichen);
$xml = $eintrag($docx, 'word/document.xml');
pruefe($xmlGueltig($xml) && $xmlGueltig($eintrag($docx, 'word/styles.xml')) && $xmlGueltig($eintrag($docx, '[Content_Types].xml')) && $xmlGueltig($eintrag($docx, '_rels/.rels'))
    && str_contains($xml, '<w:pStyle w:val="Heading1"/>') && str_contains($xml, '<w:jc w:val="center"/>') && str_contains($xml, '<w:b/>') && str_contains($xml, '<w:i/>')
    && str_contains($xml, 'xml:space="preserve"') && str_contains($xml, '&amp; &lt;mehr&gt;') && str_contains($xml, 'GlockeEnde'), 'DOCX: gültiges XML mit Überschrift, Ausrichtung, fett, kursiv');
$odt = DokumentExport::erzeugen('odt', $mitSteuerzeichen);
$xml = $eintrag($odt, 'content.xml');
pruefe(substr($odt, 8, 2) === "\0\0" && substr($odt, 30, 47) === 'mimetypeapplication/vnd.oasis.opendocument.text', 'ODT: mimetype steht ungepackt am Anfang');
pruefe($xmlGueltig($xml) && $xmlGueltig($eintrag($odt, 'styles.xml')) && $xmlGueltig($eintrag($odt, 'META-INF/manifest.xml'))
    && str_contains($xml, '<text:h ') && str_contains($xml, 'text:style-name="Fett"') && str_contains($xml, 'text:style-name="Kursiv"') && str_contains($xml, '<text:line-break/>') && str_contains($xml, 'GlockeEnde'), 'ODT: gültiges XML mit Überschrift und Umbruch');
foreach (['txt', 'docx', 'odt'] as $format) {
    pruefe(DokumentExport::erzeugen($format, '') !== null, "Leeres Dokument als $format");
}
pruefe($abgelehnt(fn() => DokumentExport::erzeugen('pdf', ''), 'Format'), 'Unbekanntes Format wird abgelehnt');
pruefe(DokumentExport::dateiname('Über/uns: "neu"', 'odt') === 'Über-uns- -neu-.odt' && DokumentExport::dateiname('..', 'txt') === 'Dokument.txt', 'Dateiname ohne verbotene Zeichen');

// ---------- Löschen ----------
$n->loeschen($id);
pruefe($n->liste() === [], 'Gelöscht');
$n->anlegen('Rest');
(new Benutzer($pdo, $org))->loeschen($mia, $admin, (new Organisationen($pdo))->nachId($org), fn() => null);
pruefe((int)$pdo->query("SELECT COUNT(*) FROM kbs_dokumente WHERE org_id = $org")->fetchColumn() === 0, 'Beim Löschen des Benutzers weg');
