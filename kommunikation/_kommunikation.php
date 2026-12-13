<?php
declare(strict_types=1);
// Gemeinsamer Anfang der Seiten unter kommunikation/: Anmeldung, Postfächer des Benutzers, gewähltes Postfach und Ordner.
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$app = 'kommunikation';
$konten = Kommunikation::konten($ich['org'], $ich['benutzer_id'], db());
$kontoNamen = ['eigen' => 'Mein Postfach', 'firma' => 'Organisation'];

// Postfach und Ordner aus der Anfrage; ein Postfach, das diesem Benutzer nicht zusteht, wird nie geöffnet.
$kontoWahl = (string)($_POST['konto'] ?? $_GET['konto'] ?? array_key_first($konten) ?? '');
if ($kontoWahl !== '' && !isset($konten[$kontoWahl])) {
    http_response_code(403);
    exit('Dieses Postfach steht dir nicht zur Verfügung.');
}
$konto = $konten[$kontoWahl] ?? null;
$ordner = (string)($_POST['ordner'] ?? $_GET['ordner'] ?? 'eingang');
if (!isset(Kommunikation::ORDNER[$ordner])) {
    $ordner = 'eingang';
}

/** Verständliche Meldung zu einem Fehler am Mailserver (Einzelheiten nur ins Fehlerprotokoll, nie in die Seite). */
function postfachMeldung(Throwable $ex): string
{
    if ($ex instanceof EingabeFehler) {
        return $ex->getMessage();
    }
    error_log('[KBS] Kommunikation: ' . $ex->getMessage());
    return 'Das Postfach ist gerade nicht erreichbar oder die Anmeldung wurde abgelehnt. Bitte prüfe unter Einstellungen die Angaben zum Postfach und versuche es noch einmal.';
}

/** Formular „Löschen“ (in den Papierkorb), mit Rückfrage über app.js. $zusatz: weitere versteckte Felder (suche, seite). */
function loeschFormular(string $konto, string $ordner, int $uid, string $knopf, array $zusatz = [], string $klasse = ''): string
{
    $felder = '';
    foreach (['konto' => $konto, 'ordner' => $ordner, 'uid' => $uid] + $zusatz as $name => $wert) {
        $felder .= '<input type="hidden" name="' . e($name) . '" value="' . e((string)$wert) . '">';
    }
    return '<form method="post" action="' . e(url('kommunikation/loeschen.php')) . '"' . ($klasse !== '' ? ' class="' . e($klasse) . '"' : '') . '>' . csrfFeld() . $felder . $knopf . '</form>';
}

function mailDatum(string $iso): string
{
    if ($iso === '') {
        return '';
    }
    $zeit = strtotime($iso);
    return date(date('Y-m-d', $zeit) === date('Y-m-d') ? 'H:i' : 'd.m.Y', $zeit);
}
