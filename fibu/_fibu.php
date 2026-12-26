<?php
/** Gemeinsamer Anfang aller FIBU-Seiten: Anmeldung, Modus, Navigation, Jahr. */
declare(strict_types=1);
require_once __DIR__ . '/../includes/bootstrap.php';

$ich = anmeldungPflicht();
$orgId = $ich['org_id'];
$modus = $ich['org']['fibu_modus'];
$kontenrahmen = Kontenrahmen::vonOrg($ich['org']);
$app = 'fibu';
$kleinunternehmer = (int)$ich['org']['kleinunternehmer'] === 1;
// Belege liegen im zentralen Archiv (App „Archiv“); ohne die App gibt es kein Beleg-Feld
$fibuArchiv = appAn('archiv') ? new Archiv(db(), $orgId, $ich['benutzer_id']) : null;

// Dauerbuchungen: Fälliges beim Öffnen der FIBU nachholen (derselbe Lauf wie der tägliche Cron bin/dauerbuchungen.php)
if ($modus !== null) {
    try {
        $dauer = new Dauerbuchungen(db(), $orgId, $ich['benutzer_id']);
        if ($dauer->faelligAnzahl() > 0) {
            $dauerErgebnis = $dauer->nachholen();
            if ($dauerErgebnis['gebucht'] > 0) {
                flash($dauerErgebnis['gebucht'] . ($dauerErgebnis['gebucht'] === 1 ? ' Dauerbuchung' : ' Dauerbuchungen') . ' gebucht – zu sehen unter „Dauerbuchungen“.');
            }
            Dauerbuchungen::fehlerMelden(db(), $ich['org'], $dauerErgebnis['fehler']);
        }
    } catch (Throwable $ex) {
        error_log('[KBS] Dauerbuchungen beim Öffnen der FIBU: ' . $ex->getMessage());
    }
}

/** Liest einen optional hochgeladenen Beleg (Feld „beleg“) vor dem Buchen: [Inhalt, Name] oder null. Wirft EingabeFehler. */
function fibuBelegLesen(?Archiv $archiv): ?array
{
    $datei = $_FILES['beleg'] ?? null;
    if ($archiv === null || !is_array($datei) || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    return Archiv::uploadLesen($datei);
}

/** Legt den gelesenen Beleg zur Buchung im Archiv ab; gibt einen Zusatz für die Erfolgsmeldung zurück. */
function fibuBelegAblegen(?Archiv $archiv, ?array $beleg, string $bezugTyp, int $buchungId, string $datum, string $belegnummer): string
{
    if ($archiv === null || $beleg === null) {
        return '';
    }
    try {
        $id = $archiv->ablegen($beleg[0], $beleg[1], 'fibu', 'buchungsbeleg', $bezugTyp, $buchungId, $datum, null, ['schlagwoerter' => $belegnummer]);
        return ' Beleg archiviert als ' . $archiv->finden($id)['archivnummer'] . '.';
    } catch (RuntimeException $ex) {
        return ' Der Beleg konnte nicht archiviert werden (' . $ex->getMessage() . ') – bitte über „+ Beleg“ in der Liste nachreichen.';
    }
}

/** Hinweis in Buchungslisten: Link auf die archivierten Belege bzw. „+ Beleg“ zum Nachreichen. */
function fibuBelegLink(?Archiv $archiv, array $anzahl, string $bezugTyp, int $buchungId): string
{
    if ($archiv === null) {
        return '';
    }
    $n = $anzahl[$buchungId] ?? 0;
    return $n > 0
        ? ' <a class="badge badge-akzent no-underline" href="' . e(url('archiv/index.php', ['bezug' => $bezugTyp . '-' . $buchungId])) . '" title="Belege im Archiv">Beleg' . ($n > 1 ? ' ' . $n : '') . '</a>'
        : ' <a class="text-xs text-leise" href="' . e(url('archiv/hochladen.php', ['bezug_typ' => $bezugTyp, 'bezug_id' => $buchungId])) . '" title="Beleg ins Archiv hochladen">+ Beleg</a>';
}

/** Seite verlangt einen bestimmten Modus; ohne Modus geht es zur Auswahl. */
function fibuModusPflicht(?string $erwartet = null): void
{
    global $modus;
    if ($modus === null) {
        umleiten('fibu/index.php');
    }
    if ($erwartet !== null && $modus !== $erwartet) {
        umleiten('fibu/index.php');
    }
}

$unterNav = match ($modus) {
    'euer' => [
        ['Überblick', 'fibu/index.php', 'start'],
        ['Buchungen', 'fibu/buchungen.php', 'buchungen'],
        ['Buchen', [
            ['Neue Buchung', 'fibu/buchen.php', 'buchen'],
            ['Kassenbuch', 'fibu/kassenbuch.php', 'kassenbuch'],
            ['Dauerbuchungen', 'fibu/dauerbuchungen.php', 'dauer'],
        ]],
        ['Anlagen', 'fibu/anlagen.php', 'anlagen'],
        ['EÜR-Auswertung', 'fibu/euer.php', 'euer'],
        ['Konten und Kategorien', 'fibu/stammdaten.php', 'stammdaten'],
        ['Abschluss', [
            ['Jahresabschluss', 'fibu/abschluss.php', 'abschluss'],
            ['Steuer-Export', 'fibu/pdf.php', 'pdf'],
        ]],
        ['Einstellungen', 'fibu/modus.php', 'modus'],
    ],
    'doppik' => [
        ['Überblick', 'fibu/index.php', 'start'],
        ['Journal', 'fibu/journal.php', 'journal'],
        ['Buchen', [
            ['Neue Buchung', 'fibu/dp-buchen.php', 'buchen'],
            ['Kassenbuch', 'fibu/kassenbuch.php', 'kassenbuch'],
            ['Dauerbuchungen', 'fibu/dauerbuchungen.php', 'dauer'],
        ]],
        ['Anlagen', 'fibu/anlagen.php', 'anlagen'],
        ['Auswertungen', [
            ['Kontoblatt', 'fibu/kontoblatt.php', 'kontoblatt'],
            ['Summen und Salden', 'fibu/susa.php', 'susa'],
            ['GuV', 'fibu/guv.php', 'guv'],
            ['Bilanz', 'fibu/bilanz.php', 'bilanz'],
            ['UStVA', 'fibu/ustva.php', 'ustva'],
        ]],
        ['Kontenplan', 'fibu/kontenplan.php', 'kontenplan'],
        ['Abschluss', [
            ['Jahresabschluss', 'fibu/abschluss.php', 'abschluss'],
            ['Geschäftsjahre', 'fibu/jahre.php', 'jahre'],
            ['Steuer-Export', 'fibu/pdf.php', 'pdf'],
        ]],
        ['Einstellungen', 'fibu/modus.php', 'modus'],
    ],
    default => [],
};

/** Gewähltes Jahr (EÜR: Kalenderjahr; Doppik: Geschäftsjahr-Datensatz). */
function fibuJahr(): int
{
    $j = (int)($_GET['jahr'] ?? date('Y'));
    return ($j >= 1990 && $j <= 2100) ? $j : (int)date('Y');
}

/** Für Doppik: das gewählte Geschäftsjahr oder das neueste. */
function dpJahr(DpJahre $jahre): ?array
{
    $liste = $jahre->liste();
    if ($liste === []) {
        return null;
    }
    $gesucht = (int)($_GET['jahr'] ?? date('Y'));
    foreach ($liste as $j) {
        if ((int)$j['jahr'] === $gesucht) {
            return $j;
        }
    }
    return $liste[0];
}

/** Auswahlfeld für das Jahr als GET-Formular. */
function jahrAuswahl(array $jahre, int $aktuell, array $weitere = []): string
{
    $html = '<form method="get" class="flex items-center gap-2">';
    foreach ($weitere as $k => $v) {
        $html .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    }
    $html .= '<label class="text-sm text-leise" for="jahr-wahl">Jahr</label><select id="jahr-wahl" name="jahr" class="select h-9 w-28" data-auto-absenden>';
    foreach ($jahre as $j) {
        $html .= '<option' . ((int)$j === $aktuell ? ' selected' : '') . '>' . (int)$j . '</option>';
    }
    return $html . '</select><noscript><button class="btn btn-rand btn-klein">Zeigen</button></noscript></form>';
}

function euerJahre(int $orgId): array
{
    $stmt = db()->prepare('SELECT DISTINCT YEAR(datum) FROM kbs_euer_buchungen WHERE org_id = ? ORDER BY 1 DESC');
    $stmt->execute([$orgId]);
    $jahre = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $jetzt = (int)date('Y');
    $jahre = array_values(array_unique([...$jahre, $jetzt, ...(new Anlagen(db(), $orgId))->euerJahre($jetzt)]));
    rsort($jahre);
    return $jahre;
}

/** Doppik: Was bei einer Bilanzdifferenz meist zu tun ist, mit Link zur Übernahme, wenn es ein Vorjahr gibt. */
function anfangsbestaendeHinweis(int $jahr): string
{
    global $orgId;
    return 'Meist fehlen Anfangsbestände: ' . ((new DpJahre(db(), $orgId))->nachJahr($jahr - 1) !== null
        ? '<a class="underline" href="' . e(url('fibu/abschluss.php', ['jahr' => $jahr - 1])) . '">aus dem Vorjahr übernehmen</a> oder gegen Konto 9000 buchen.' : 'gegen Konto 9000 buchen.');
}

/** Ein Kennzahl-Block. */
function kennzahl(string $titel, string $wert, string $zusatz = '', string $ton = ''): string
{
    $farbe = ['plus' => 'text-plus', 'minus' => 'text-minus'][$ton] ?? 'text-tinte';
    return '<div class="karte p-5"><p class="text-sm text-leise">' . e($titel) . '</p><p class="mt-1 font-kopf text-2xl font-semibold ' . $farbe . ' zahl text-left">' . e($wert) . '</p>'
        . ($zusatz !== '' ? '<p class="mt-1 text-xs text-leise">' . e($zusatz) . '</p>' : '') . '</div>';
}
