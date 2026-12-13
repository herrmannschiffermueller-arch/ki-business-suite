<?php
declare(strict_types=1);

/** Gemeinsame Bausteine der Controlling-Seiten (Reiter, Jahres- und Monatswahl, Kennzahlkacheln, CSV). */

const CTL_REITER = [
    'finanzcontrolling' => [['Übersicht', 'index', 'uebersicht'], ['Budget', 'budget', 'budget'], ['Liquidität', 'liquiditaet', 'liquiditaet'],
        ['Kennzahlen', 'kennzahlen', 'kennzahlen'], ['Offene Posten', 'offene-posten', 'posten'], ['Simulation', 'simulation', 'simulation'], ['Bericht', 'bericht', 'bericht']],
    'vertriebscontrolling' => [['Übersicht', 'index', 'uebersicht'], ['Umsatzziele', 'ziele', 'ziele'], ['Prognose', 'prognose', 'prognose'],
        ['Trichter', 'trichter', 'trichter'], ['Kunden (ABC)', 'kunden', 'kunden'], ['Simulation', 'simulation', 'simulation'], ['Bericht', 'bericht', 'bericht']],
    'projektcontrolling' => [['Übersicht', 'index', 'uebersicht'], ['Nachkalkulation', 'nachkalkulation', 'nachkalkulation'], ['Prognose', 'prognose', 'prognose'],
        ['Offene Leistungen', 'offene-leistungen', 'leistungen'], ['Auslastung', 'auslastung', 'auslastung'], ['Simulation', 'simulation', 'simulation'], ['Bericht', 'bericht', 'bericht']],
];

/** Reiter eines Bereichs für $unterNav. */
function ctlReiter(string $bereich, bool $admin): array
{
    $reiter = CTL_REITER[$bereich];
    if ($bereich === 'projektcontrolling' && $admin) {
        $reiter[] = ['Kostensätze', 'kostensaetze', 'kostensaetze'];
    }
    return array_map(fn($r) => [$r[0], "{$bereich}/{$r[1]}.php", $r[2]], $reiter);
}

function ctlJahr(): int
{
    $j = (int)($_GET['jahr'] ?? $_POST['jahr'] ?? date('Y'));
    return $j >= 2000 && $j <= 2100 ? $j : (int)date('Y');
}

function ctlMonat(int $jahr): int
{
    $m = (int)($_GET['bis'] ?? 0);
    return $m >= 1 && $m <= 12 ? $m : ControllingFinanz::standardMonat($jahr);
}

/** Kopfzeile: Jahr (und Monat „bis“) wählen, Auswertung als CSV laden. */
function ctlWahl(?int $jahr, ?int $monat = null, bool $csv = false, string $extra = ''): string
{
    $html = '<div class="flex flex-wrap items-center gap-2"><form method="get" class="flex flex-wrap items-center gap-2">';
    if ($jahr !== null) {
        $heute = (int)date('Y');
        $jahre = range(max($heute + 1, $jahr), min($heute - 5, $jahr));
        $html .= '<label class="text-sm text-leise" for="ctl-jahr">Jahr</label><select id="ctl-jahr" name="jahr" class="select h-9 w-24" data-auto-absenden>'
            . implode('', array_map(fn($j) => '<option' . ($j === $jahr ? ' selected' : '') . '>' . $j . '</option>', $jahre)) . '</select>';
    }
    if ($monat !== null) {
        $html .= '<label class="text-sm text-leise" for="ctl-bis">bis</label><select id="ctl-bis" name="bis" class="select h-9 w-36" data-auto-absenden>'
            . optionen(Ausgaben::MONAT, $monat) . '</select>';
    }
    $html .= $extra . '</form>';
    if ($csv) {
        $q = array_filter(['jahr' => $jahr, 'bis' => $monat], fn($w) => $w !== null) + array_map('strval', $_GET);
        $html .= '<a class="btn btn-rand btn-klein" href="?' . e(http_build_query(['csv' => 1] + $q)) . '">CSV</a>';
    }
    return $html . '</div>';
}

/** Regler der Simulation (GET-Formular): Läufe, Unsicherheit, Startwert, optional die Schwelle in Euro; „Neu würfeln“ setzt einen anderen Startwert. */
function ctlSimulationRegler(array $opt, string $schwelleName, ?int $schwelleStandard, bool $mitSchwelle): string
{
    $namen = ['niedriger' => 'Niedriger (0,5×)', 'normal' => 'Wie geschätzt (1×)', 'hoeher' => 'Höher (1,5×)'];
    $html = '<form method="get" class="mb-5 flex flex-wrap items-end gap-3"><input type="hidden" name="jahr" value="' . ctlJahr() . '">'
        . '<input type="hidden" name="start" value="' . (int)$opt['start'] . '">'
        . '<div><label class="label" for="sim-laeufe">Läufe</label><select id="sim-laeufe" name="laeufe" class="select h-9 w-28">';
    foreach (Simulation::LAEUFE as $n) {
        $html .= '<option value="' . $n . '"' . ($n === (int)$opt['laeufe'] ? ' selected' : '') . '>' . number_format($n, 0, ',', '.') . '</option>';
    }
    $html .= '</select></div><div><label class="label" for="sim-faktor">Unsicherheit</label><select id="sim-faktor" name="faktor" class="select h-9 w-48">';
    foreach ($namen as $schluessel => $name) {
        $html .= '<option value="' . $schluessel . '"' . ($schluessel === $opt['faktor_name'] ? ' selected' : '') . '>' . e($name) . '</option>';
    }
    $html .= '</select></div>';
    if ($mitSchwelle) {
        $wert = $opt['schwelle'] ?? $schwelleStandard;
        $html .= '<div><label class="label" for="sim-schwelle">' . e($schwelleName) . ' (€)</label><input id="sim-schwelle" name="schwelle" inputmode="decimal" class="input h-9 w-36" value="'
            . e($wert === null ? '' : Geld::format($wert)) . '"></div>';
    }
    $neu = '?' . http_build_query(['start' => random_int(1, 2147483647)] + array_map('strval', array_filter($_GET, 'is_scalar')));
    return $html . '<button class="btn btn-primaer btn-klein">Simulation starten</button><a class="btn btn-rand btn-klein" href="' . e($neu) . '">Neu würfeln</a></form>';
}

function ctlSimulationHinweis(): string
{
    return '<p class="hilfe mt-3">Die Aussage ist so gut wie die Daten und Annahmen. Es ist keine Garantie.</p>';
}

/** Annahmen der Simulation: [['name' => …, 'wert' => …, 'aus_daten' => bool], …]. */
function ctlSimulationAnnahmen(array $annahmen): string
{
    if ($annahmen === []) {
        return '';
    }
    $zeilen = '';
    foreach ($annahmen as $a) {
        $zeilen .= '<tr><td>' . e((string)$a['name']) . '</td><td class="zahl">' . e((string)$a['wert']) . '</td><td>'
            . ($a['aus_daten'] ? '<span class="badge badge-plus">aus Ihren Daten</span>' : '<span class="badge badge-warn">Standardannahme</span>') . '</td></tr>';
    }
    return '<section class="karte mt-5"><div class="karte-kopf"><h2 class="karte-titel">Annahmen der Simulation</h2></div><div class="overflow-x-auto"><table class="tabelle">'
        . '<thead><tr><th>Annahme</th><th class="zahl">Wert</th><th>Herkunft</th></tr></thead><tbody>' . $zeilen . '</tbody></table></div></section>';
}

/** Wahrscheinlichkeit in ganzen Prozent; Randwerte werden nie zu 0 oder 100 gerundet. */
function ctlWahrscheinlichkeit(?float $p): string
{
    return Simulation::prozentText($p);
}

/** Kennzahlkachel; $zusatz ist bereits sicheres HTML. */
function ctlKachel(string $titel, string $wert, string $zusatz = ''): string
{
    return '<div class="karte"><div class="karte-inhalt"><p class="text-sm text-leise">' . e($titel) . '</p><p class="text-2xl font-semibold tabular-nums text-tinte">'
        . e($wert) . '</p>' . ($zusatz !== '' ? '<p class="mt-1 text-sm text-leise">' . $zusatz . '</p>' : '') . '</div></div>';
}

function ctlEuro(int $cent): string
{
    return Geld::format($cent, true);
}

function ctlProzent(?float $wert, bool $vorzeichen = false): string
{
    return $wert === null ? '–' : ($vorzeichen && $wert > 0 ? '+' : '') . number_format($wert, 1, ',', '.') . ' %';
}

/** Abweichung mit Vorzeichen als Plakette: gut grün, schlecht rot. */
function ctlAbweichung(int $cent, bool $gut, ?float $prozent = null): string
{
    $text = ($cent > 0 ? '+' : '') . ctlEuro($cent) . ($prozent !== null ? ' (' . ctlProzent($prozent, true) . ')' : '');
    return '<span class="badge ' . ($cent === 0 ? '' : ($gut ? 'badge-plus' : 'badge-minus')) . '">' . e($text) . '</span>';
}

function ctlCsv(string $name, array $kopf, array $zeilen): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '-', $name) . '.csv"');
    echo ControllingCsv::text($kopf, $zeilen);
    exit;
}

/** Berichtsseite eines Bereichs („finanz“, „vertrieb“, „projekt“): Vorschau, Kommentar, PDF und Ablage im Archiv. */
function ctlBericht(string $bereich): void
{
    $ich = anmeldungPflicht();
    $admin = $ich['benutzer']['rolle'] === 'admin';
    $b = new ControllingBericht(db(), $ich['org']);
    $jahr = ctlJahr();
    $bis = ctlMonat($jahr);
    $d = $b->daten($bereich, $jahr, $bis);
    $app = ControllingBericht::BEREICHE[$bereich][0];
    $mitArchiv = $admin && appAn('archiv');
    $kommentar = '';

    if (istPost()) {
        csrfPruefen();
        $kommentar = mb_substr(trim(str_replace("
", "
", (string)($_POST['kommentar'] ?? ''))), 0, 3000);
        $aktion = (string)($_POST['aktion'] ?? 'pdf');
        try {
            if ($aktion === 'erklaeren') {
                $kommentar = $b->kommentar($d);
            } elseif ($aktion === 'archiv') {
                if (!$mitArchiv) {
                    throw new EingabeFehler('Berichte legen nur Administratoren im Archiv ab.');
                }
                $b->archivieren($d, $kommentar, $ich['benutzer_id']);
                flash('Bericht im Archiv abgelegt (dort nur für Administratoren sichtbar).');
                umleiten("{$app}/bericht.php?jahr={$jahr}&bis={$bis}");
            } else {
                header('Content-Type: application/pdf');
                header('Content-Disposition: attachment; filename="' . $b->dateiname($d) . '"');
                echo $b->pdf($d, $kommentar);
                exit;
            }
        } catch (EingabeFehler $ex) {
            flash($ex->getMessage(), 'fehler');
        }
    }

    $kiDa = EinkaufAgent::verfuegbar($ich['org']);
    $titel = 'Bericht';
    $unterNav = ctlReiter($app, $admin);
    $unter = 'bericht';
    $kopfAktionen = ctlWahl($jahr, $bis);
    require __DIR__ . '/kopf.php';
    require __DIR__ . '/controlling-bericht.php';
    require __DIR__ . '/fuss.php';
}

/** Liegt ein POST vor, den nur Administratoren ausführen dürfen? Prüft CSRF und Rolle. */
function ctlAdminPost(): bool
{
    if (!istPost()) {
        return false;
    }
    csrfPruefen();
    adminPflicht();
    return true;
}
