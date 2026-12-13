<?php
// Markdown der Wissensdatenbank: maskiert zuerst, erzeugt nur erlaubte Elemente
$h = fn(string $t, array $ids = [], ?callable $link = null, ?callable $bild = null) => Markdown::html($t, $ids, $link, $bild);

// ---------- Maskierung ----------
$x = $h("<script>alert(1)</script>\n\n<img src=x onerror=alert(1)>");
pruefe(!str_contains($x, '<script') && !str_contains($x, '<img') && str_contains($x, '&lt;script&gt;'), 'Rohes HTML erscheint als Text');
pruefe(!str_contains($h('[x](javascript:alert(1))'), '<a'), 'javascript:-Links werden kein Link');
pruefe(!str_contains($h('[x](JaVaScRiPt:alert(1))'), '<a') && !str_contains($h('[x](data:text/html;base64,AAAA)'), '<a'), 'Auch gemischte Schreibweise und data: sind keine Links');
pruefe(!str_contains($h('[x](https://a.de" onmouseover="alert(1))'), 'onmouseover="'), 'Anführungszeichen in der Adresse brechen nicht aus dem Attribut aus');

// ---------- Links ----------
pruefe(str_contains($h('[x](https://a.de)'), '<a href="https://a.de" rel="noopener noreferrer">x</a>'), 'https-Link mit rel');
pruefe(str_contains($h('[x](mailto:a@b.de)'), '<a href="mailto:a@b.de"'), 'mailto-Link');
pruefe(!str_contains($h('[x](/intern/seite.php)'), '<a'), 'Relative Adressen sind keine Links');

// ---------- Blöcke ----------
pruefe(str_contains($h('# Titel'), '<h1>Titel</h1>') && str_contains($h('### Drei'), '<h3>Drei</h3>'), 'Überschriften 1 bis 3');
pruefe(!str_contains($h('#### Vier'), '<h4') && str_contains($h('#### Vier'), '#### Vier'), 'Höhere Ebenen bleiben Text');
pruefe(str_contains($h('**fett** und *kursiv* und `code`'), '<strong>fett</strong>') && str_contains($h('**fett** und *kursiv* und `code`'), '<em>kursiv</em>') && str_contains($h('**fett** und *kursiv* und `code`'), '<code>code</code>'), 'Inline-Formatierung');
$liste = $h("- eins\n- zwei\n\n1. a\n2. b");
pruefe(substr_count($liste, '<ul>') === 1 && substr_count($liste, '<ol>') === 1 && substr_count($liste, '<li>') === 4, 'Listen');
pruefe(str_contains($h('> Zitat'), '<blockquote>'), 'Zitat');
pruefe(str_contains($h("```\n<b>x</b>\n```"), '<pre><code>&lt;b&gt;x&lt;/b&gt;') , 'Codeblock maskiert');
pruefe(str_contains($h("```\nnicht geschlossen <i>"), '<pre><code>nicht geschlossen &lt;i&gt;'), 'Nicht geschlossener Codeblock endet am Textende');
$tab = $h("| A | B |\n|---|---|\n| 1 | <x> |");
pruefe(str_contains($tab, '<table') && str_contains($tab, '<th>A</th>') && str_contains($tab, '<td>1</td>') && str_contains($tab, '&lt;x&gt;'), 'Tabelle');
$zeilen = "| A | B |\n|---|---|\n" . str_repeat("| x | y |\n", 500);
pruefe(substr_count($h($zeilen), '<tr>') === 501, 'Tabelle mit 500 Zeilen');
pruefe(str_contains($h("a\n\n---\n\nb"), '<hr'), 'Trennlinie');
pruefe($h('') === '' && $h("  \n\n ") === '', 'Leerer Text ergibt nichts');
pruefe(str_contains($h("Zeile eins\nZeile zwei"), '<p>Zeile eins') , 'Absatz');

// ---------- Bilder aus Anhängen ----------
$bild = fn(int $id) => 'wissen/datei.php?id=' . $id;
pruefe(str_contains($h('![Ein Bild](anhang:5)', [5], null, $bild), '<img src="wissen/datei.php?id=5" alt="Ein Bild"'), 'Bild aus erlaubtem Anhang');
pruefe(!str_contains($h('![Ein Bild](anhang:6)', [5], null, $bild), '<img'), 'Bild aus fremdem Anhang bleibt Text');
pruefe(!str_contains($h('![a](https://x.de/y.png)', [5], null, $bild), '<img'), 'Externe Bilder bleiben Text');
pruefe(!str_contains($h('![a](anhang:5)', [5], null, null), '<img'), 'Ohne Bild-Funktion kein Bild');

// ---------- Verweise auf Artikel ----------
$link = fn(int $nr) => $nr === 12 ? ['url' => 'wissen/artikel.php?id=3', 'titel' => 'Reklamation <b>'] : null;
$v = $h('Siehe [[W-0012]] und [[W-0013]].', [], $link);
pruefe(str_contains($v, '<a href="wissen/artikel.php?id=3">Reklamation &lt;b&gt;</a>') && str_contains($v, '[[W-0013]]') && !str_contains($v, 'Reklamation <b>'), 'Verweis wird Link mit Titel, unsichtbarer Artikel bleibt Text');
pruefe(Markdown::artikelVerweise('a [[W-0012]] b [[W-0003]] c [[W-0012]] [[w-9]] [[W-]]') === [12, 3], 'Nummern der Verweise, eindeutig');
