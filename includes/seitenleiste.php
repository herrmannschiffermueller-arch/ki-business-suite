<?php
/**
 * Linke Seitenleiste mit allen freigeschalteten Apps (alle Seiten nach der Anmeldung). Grundlage ist dasselbe Menü wie in der Kopfzeile
 * (menue()); sichtbar ab der Breite „lg“, darunter bleibt der Knopf „Menü“ der Kopfzeile.
 */
declare(strict_types=1);

/**
 * Zähler der Seitenleiste je Pfad: überfällige Rechnungen, wartende Workflows und (für Administratoren) offene Anträge.
 * @return array<string, array{0:int, 1:string}>
 */
function seitenleisteZaehler(array $ich): array
{
    $org = $ich['org'];
    $zaehler = ['workflows/index.php' => [(Workflows::chanceGewonnenAktiv($org) ? (new Workflows(db(), $ich['org_id']))->anzahlOffen() : 0)
        + (new WorkflowEngine(db(), $ich['org_id']))->anzahlOffen($org)
        + (new PosteingangWorkflow(db(), $ich['org_id']))->anzahlOffen((int)$ich['benutzer_id']), 'warn']];
    if (appAn('rechnungen')) {
        $zaehler['rechnungen/index.php'] = [(int)(new Rechnungen(db(), $ich['org_id']))->kennzahlen()['ueberfaellig_anzahl'], 'minus'];
    }
    if (appAn('personal') && $ich['benutzer']['rolle'] === 'admin') {
        $zaehler['personal/index.php'] = [count((new Personal(db(), $ich['org_id']))->abwesenheiten(0, 'beantragt')), 'warn'];
    }
    if (appAn('vertraege') && appAn('archiv') && $ich['benutzer']['rolle'] === 'admin') {
        $zaehler['vertraege/index.php'] = [(new VertragArchiv(db(), $ich['org_id'], (int)$ich['benutzer_id']))->anzahlOffen(), 'warn'];
    }
    if (appAn('reisekosten') && $ich['benutzer']['rolle'] === 'admin') {
        $zaehler['reisekosten/index.php'] = [count((new Reisen(db(), $ich['org_id'], (int)$ich['benutzer_id'], true))->liste(['status' => 'eingereicht'])), 'warn'];
    }
    if (appAn('wissen')) {
        $z = (new Wissen(db(), $ich['org_id'], $ich['benutzer_id']))->zaehler();
        $zaehler['wissen/pruefen.php'] = [$z['freigabe'] + $z['pruefen'], 'warn'];
    }
    // Fällige Erinnerungen aus dem eigenen Notizblock
    $zaehler['notizen/index.php'] = [(new Notizen(db(), $ich['org_id'], $ich['benutzer_id']))->faelligAnzahl(), 'warn'];
    $zaehler['todos/index.php'] = [(new Todos(db(), $ich['org_id'], $ich['benutzer_id'], appAn('projekte')))->faelligAnzahl(), 'warn'];
    return $zaehler;
}

/** Liniensymbol je App-Schlüssel aus menue(). */
function seitenleisteSymbol(string $app): string
{
    $pfade = [
        'start' => 'M4 11 12 4l8 7v9h-5v-6H9v6H4z',
        'kommunikation' => 'M3 4h13v9H9l-4 3v-3H3zM19 9h2v8h-2v3l-4-3h-5v-1',
        'email' => 'M3 6h18v12H3zM3 7l9 7 9-7',
        'brief' => 'M6 3h9l4 4v14H6zM14 3v5h5M9 12h7M9 16h7',
        'konnektoren' => 'M9 3v5M15 3v5M6 8h12v3a6 6 0 0 1-12 0zM12 17v4',
        'webagent' => 'M12 3v3M6 6h12v11H6zM9.5 11h.01M14.5 11h.01M9 21h6',
        'fibu' => 'M5 4h14v16H5zM9 4v16M12 9h4M12 13h4',
        'archiv' => 'M4 5h16v4H4zM6 9v10h12V9M10 13h4',
        'rechnungen' => 'M6 3h12v18l-3-2-3 2-3-2-3 2zM9 8h6M9 12h6',
        'lieferanten' => 'M3 7h11v9H3zM14 10h4l3 3v3h-7M7 19a1.5 1.5 0 1 0 0-3M17 19a1.5 1.5 0 1 0 0-3',
        'anfragen' => 'M4 5h16v11H10l-4 4v-4H4zM9 10h6',
        'ausschreibungen' => 'M4 10v4h4l8 4V6l-8 4zM19 9v6',
        'bestellungen' => 'M3 4h2l2.5 11h10L20 7H6M9 20h.01M17 20h.01',
        'eingangsrechnungen' => 'M4 13v7h16v-7M12 3v11m-4-4 4 4 4-4',
        'vertraege' => 'M6 3h9l4 4v14H6zM14 3v5h5M9 16c2-4 3 2 6-1',
        'ausgaben' => 'M4 20V4m0 16h16M8 16v-4m4 4V8m4 8v-6',
        'crm' => 'M4 5h16l-6 8v6l-4-2v-4z',
        'kontakte' => 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21c1-4 4-6 8-6s7 2 8 6',
        'mitglieder' => 'M12 3l2.5 5 5.5.8-4 3.9.9 5.5L12 15.6 7.1 18.2 8 12.7 4 8.8 9.5 8z',
        'marketing' => 'M4 6h16v12H4zM4 7l8 6 8-6',
        'projekte' => 'M4 5h4v14H4zM10 5h4v9h-4zM16 5h4v11h-4z',
        'fahrtenbuch' => 'M5 16v-5l2-5h10l2 5v5zM5 11h14M7 16v3M17 16v3',
        'reisekosten' => 'M4 8h16v11H4zM9 8V5h6v3M8 8v11M16 8v11',
        'personal' => 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM3 20c.7-3.5 3-5 6-5s5.3 1.5 6 5M16 5a3 3 0 0 1 0 6M17 15c2 .5 3.5 2 4 5',
        'finanzcontrolling' => 'M4 20h16M6 16l4-5 3 3 5-7M18 7h-4M18 7v4',
        'vertriebscontrolling' => 'M4 5h16l-6 7v7l-4-2v-5z',
        'projektcontrolling' => 'M12 3a9 9 0 1 0 9 9h-9zM15 3.5V9h5.5',
        'wissen' => 'M4 5.5C4 4.7 4.7 4 5.5 4H11v15H5.5A1.5 1.5 0 0 1 4 17.5zM20 5.5c0-.8-.7-1.5-1.5-1.5H13v15h5.5a1.5 1.5 0 0 0 1.5-1.5zM7 8h2M7 11h2M15 8h2M15 11h2',
        'notizen' => 'M6 3h9l3 3v15H6zM9 10h6M9 14h6M9 18h3',
        'todos' => 'M4 6l2 2 3-3M4 13l2 2 3-3M4 20h5M13 6h7M13 13h7M13 20h7',
        'tabellen' => 'M4 5h16v14H4zM4 10h16M4 14.5h16M10 5v14',
        'dokumente' => 'M6 3h8l4 4v14H6zM14 3v4h4M9 12h6M9 16h6',
        'kalender' => 'M5 6h14a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1zM4 10h16M8 4v4M16 4v4',
        'taschenrechner' => 'M6 3h12v18H6zM9 7h6M9 12h.01M12 12h.01M15 12h.01M9 16h.01M12 16h.01M15 16h.01',
        'workflows' => 'M5 4h5v5H5zM14 15h5v5h-5zM7.5 9v8.5H14',
        'einstellungen' => 'M4 7h10M18 7h2M4 17h2M10 17h10M16 5v4M8 15v4',
        'support' => 'M5 13v-1a7 7 0 0 1 14 0v1M5 13h3v5H5zM16 13h3v5h-3zM17 18c0 2-2 3-5 3',
    ];
    return '<svg class="size-[18px] shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'
        . ($pfade[$app] ?? 'M5 5h14v14H5z') . '"/></svg>';
}

/**
 * „Konnektoren“ als eigene Klappe (natives <details>) mit der Übersicht und den einzelnen Apps; offen nur auf der Konnektoren-Seite.
 * Die benannte Gruppe „kon“ hält den Pfeil unabhängig von der Klappe „Kommunikation“ darum. Mit $verbunden (Kennungen aus
 * Konnektoren::verbunden()) stehen verbundene Apps fett, die übrigen grau mit grauem Symbol.
 */
function seitenleisteKonnektoren(string $text, string $pfad, string $schluessel, bool $aktiv, ?array $verbunden = null, bool $briefdienste = false): string
{
    $gewaehlt = $aktiv ? Konnektoren::wahl($_GET['app'] ?? null) : null;
    // $verbindung: null = ohne Kennzeichnung (Übersicht), true = verbunden (fett), false = nicht verbunden (grau)
    $zeile = static function (string $name, array $abfrage, string $symbol, bool $an, ?bool $verbindung = null) use ($pfad): string {
        $farbe = match (true) {
            $an => 'bg-primaer font-medium text-primaer-text',
            $verbindung === true => 'font-semibold text-tinte hover:bg-primaer/5',
            $verbindung === false => 'text-leise hover:bg-primaer/5',
            default => 'text-text hover:bg-primaer/5',
        };
        return '<a href="' . e(url($pfad, $abfrage)) . '" class="flex items-center gap-2 rounded-md px-2 py-[7px] text-sm no-underline ' . $farbe . '"'
            . ($an ? ' aria-current="page"' : '') . '>'
            . $symbol . '<span class="min-w-0 leading-tight">' . e($name) . ($verbindung === false ? '<span class="sr-only"> (nicht verbunden)</span>' : '') . '</span></a>';
    };
    $inhalt = $zeile('Alle Konnektoren', [], '<span class="w-[18px] shrink-0" aria-hidden="true"></span>', $aktiv && $gewaehlt === null);
    foreach (Konnektoren::APPS as $kennung => $k) {
        $an = $kennung === $gewaehlt;
        $verbindung = $verbunden === null ? null : in_array($kennung, $verbunden, true);
        $symbol = $an ? '<span class="grid size-[22px] shrink-0 place-items-center rounded bg-white">' . Konnektoren::symbol($kennung, 'size-4') . '</span>'
            : Konnektoren::symbol($kennung, 'size-[18px]' . ($verbindung === false ? ' opacity-60 grayscale' : ''));
        $inhalt .= $zeile($k['name'], ['app' => $kennung], $symbol, $an, $verbindung);
    }
    // Zugänge der Organisation zu den Briefdiensten: Abschnitt unten auf der Übersicht, nur für Administratoren
    if ($briefdienste) {
        $inhalt .= '<a href="' . e(url($pfad)) . '#briefdienste" class="flex items-center gap-2 rounded-md px-2 py-[7px] text-sm text-text no-underline hover:bg-primaer/5">'
            . '<span class="grid w-[18px] shrink-0 place-items-center">' . seitenleisteSymbol('brief') . '</span><span class="min-w-0 leading-tight">Briefdienste</span></a>';
    }
    return '<details class="group/kon" data-bleibt' . ($aktiv ? ' open' : '') . '>'
        . '<summary class="flex cursor-pointer list-none items-center gap-2.5 rounded-md px-2.5 py-[7px] text-sm hover:bg-primaer/5 [&::-webkit-details-marker]:hidden '
        . ($aktiv ? 'font-semibold text-tinte' : 'text-text') . '">' . seitenleisteSymbol($schluessel) . '<span class="truncate">' . e($text) . '</span>'
        . '<svg class="ml-auto size-4 shrink-0 text-leise transition-transform group-open/kon:rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>'
        . '</summary><div class="ml-2 border-l border-linie pl-1">' . $inhalt . '</div></details>';
}

/**
 * @param array $menue Ergebnis von menue()
 * @param array<string, array{0:int, 1:string}> $zaehler je Pfad: [Anzahl, Badge-Art „minus“ oder „warn“]
 * @param list<string>|null $verbunden verbundene Konnektoren des Benutzers (Konnektoren::verbunden()), null ohne Kennzeichnung
 */
function seitenleisteHtml(array $menue, string $app, array $zaehler = [], ?array $verbunden = null, bool $briefdienste = false): string
{
    $eintrag = function (string $text, string $pfad, string $schluessel, bool $aktiv) use ($zaehler): string {
        [$anzahl, $art] = $zaehler[$pfad] ?? [0, ''];
        return '<a href="' . e(url($pfad)) . '" class="flex items-center gap-2.5 rounded-md px-2.5 py-[7px] text-sm no-underline '
            . ($aktiv ? 'bg-primaer font-medium text-primaer-text' : 'text-text hover:bg-primaer/5') . '"' . ($aktiv ? ' aria-current="page"' : '') . '>'
            . ($schluessel === '' ? '<span class="w-[18px] shrink-0" aria-hidden="true"></span>' : seitenleisteSymbol($schluessel)) . '<span class="truncate">' . e($text) . '</span>'
            . ($anzahl > 0 ? '<span class="badge badge-' . e($art) . ' ml-auto' . ($aktiv ? ' bg-flaeche' : '') . '">' . $anzahl . '<span class="sr-only"> offen</span></span>' : '')
            . '</a>';
    };
    // Hauptkategorie: zugeklappt (natives <details>, ohne Skript); offen nur, wenn die aufgerufene Seite darin liegt.
    // Zugeklappt zeigt die Zeile die Summe der Zähler ihrer Apps. Mit $symbol sieht die Zeile wie ein Eintrag oben aus (Kontakte, Kommunikation).
    $kategorie = function (string $text, array $apps, string $symbol = '') use ($eintrag, $zaehler, $verbunden, $briefdienste): string {
        $inhalt = '';
        $summe = 0;
        $art = 'warn';
        $offen = false;
        foreach ($apps as [$name, $pfad, $schluessel, $aktiv]) {
            $inhalt .= $pfad === 'kommunikation/konnektoren.php' ? seitenleisteKonnektoren($name, $pfad, $schluessel, $aktiv, $verbunden, $briefdienste) : $eintrag($name, $pfad, $schluessel, $aktiv);
            [$anzahl, $a] = $zaehler[$pfad] ?? [0, ''];
            $summe += $anzahl;
            $art = $anzahl > 0 && $a === 'minus' ? 'minus' : $art;
            $offen = $offen || $aktiv;
        }
        return '<details class="group' . ($symbol === '' ? ' mt-1' : '') . '" data-bleibt' . ($offen ? ' open' : '') . ' data-zur-uebersicht="' . e(url('index.php')) . '">'
            . '<summary class="flex cursor-pointer list-none items-center rounded-md px-2.5 text-sm hover:bg-primaer/5 [&::-webkit-details-marker]:hidden '
            . ($symbol === '' ? 'gap-2 py-2 font-semibold text-tinte">' : 'gap-2.5 py-[7px] text-text">' . seitenleisteSymbol($symbol))
            . '<span class="truncate">' . e($text) . '</span>'
            . ($summe > 0 ? '<span class="badge badge-' . $art . ' ml-auto group-open:hidden">' . $summe . '<span class="sr-only"> offen</span></span>' : '')
            . '<svg class="size-4 shrink-0 text-leise transition-transform group-open:rotate-90' . ($summe > 0 ? ' group-open:ml-auto' : ' ml-auto') . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>'
            . '</summary><div class="ml-2 border-l border-linie pb-1 pl-2">' . $inhalt . '</div></details>';
    };

    // Direkter Link auf der Ebene der Kategorien (gleiche Schrift, ohne Klappe und Pfeil)
    $direkt = static fn(string $text, string $pfad, bool $aktiv): string => '<a href="' . e(url($pfad))
        . '" class="mt-1 flex items-center rounded-md px-2.5 py-2 text-sm font-semibold no-underline ' . ($aktiv ? 'bg-primaer text-primaer-text' : 'text-tinte hover:bg-primaer/5')
        . '"' . ($aktiv ? ' aria-current="page"' : '') . '><span class="truncate">' . e($text) . '</span></a>';

    // Übersicht, Kontakte, Kommunikation und KI-Assistent stehen oben, danach die Kategorien (die Überschrift „Einkauf“ aus dem Pull-Down Finanzen
    // ist eine eigene), die Workflows unter „Automatisierung“ und die Einstellungen. Marketing steht als direkter Link zwischen den Kategorien.
    $einzeln = [];
    $kategorien = [];
    $kommunikation = [];
    $kontakte = [];
    $symbole = ['kommunikation/index.php' => 'email', 'kommunikation/konnektoren.php' => 'konnektoren', 'kommunikation/briefe.php' => 'brief'];
    foreach ($menue as [$schluessel, $text, $pfad, $eintraege]) {
        if ($schluessel === 'marketing') {
            $kategorien[$text] = $direkt($text, $pfad, $schluessel === $app);
            continue;
        }
        if ($pfad !== null) {
            $einzeln[$schluessel] = [$text, $pfad, $schluessel, $schluessel === $app];
            continue;
        }
        // Kontakte: Klappe oben wie „Kommunikation“, die Listen darin ohne eigenes Symbol
        if ($schluessel === 'kontakte') {
            foreach ($eintraege as $e) {
                $kontakte[] = [$e[0], $e[1], '', menueAktiv($e, $app)];
            }
            continue;
        }
        if ($schluessel === 'kommunikation') {
            foreach ($eintraege as $e) {
                $kommunikation[] = [$e[0], $e[1], $symbole[$e[1]] ?? $e[2], menueAktiv($e, $app)];
            }
            continue;
        }
        $name = $text;
        foreach ($eintraege as $e) {
            if ($e[1] === null) {
                $name = $e[0];
                continue;
            }
            $kategorien[$name][] = [$e[0], $e[1], $e[2], menueAktiv($e, $app)];
        }
    }
    if (isset($einzeln['workflows'])) {
        $kategorien['Automatisierung'][] = $einzeln['workflows'];
    }
    $oben = '';
    foreach (['start', 'kontakte', 'kommunikation', 'webagent'] as $schluessel) {
        if ($schluessel === 'kommunikation') {
            $oben .= $kommunikation === [] ? '' : $kategorie('Kommunikation', $kommunikation, $schluessel);
            continue;
        }
        if ($schluessel === 'kontakte' && $kontakte !== []) {
            $oben .= $kategorie('Kontakte', $kontakte, $schluessel);
            continue;
        }
        $oben .= isset($einzeln[$schluessel]) ? $eintrag(...$einzeln[$schluessel]) : '';
    }
    $gruppen = '';
    foreach ($kategorien as $name => $apps) {
        $gruppen .= is_string($apps) ? $apps : $kategorie((string)$name, $apps);
    }
    return '<nav aria-label="Apps">' . $oben . '<div class="mt-3 border-t border-linie pt-2">' . $gruppen . '</div>'
        . '<div class="mt-4 border-t border-linie pt-3">' . $eintrag('Einstellungen', 'einstellungen/index.php', 'einstellungen', $app === 'einstellungen')
        . $eintrag('Support', 'support.php', 'support', $app === 'support') . '</div></nav>';
}
