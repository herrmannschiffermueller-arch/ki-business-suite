<?php
declare(strict_types=1);
// Vorschau, Versand, KI-Entwurf und Adressvorschläge (JSON). Nur POST mit CSRF-Prüfung.
require __DIR__ . '/../includes/bootstrap.php';
anmeldungPflicht();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function antwort(array $daten, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!istPost()) {
    antwort(['fehler' => 'Nur POST.'], 405);
}
// Zu große Uploads verwirft PHP samt aller Felder – das darf nicht wie ein abgelaufenes Formular aussehen
if ($_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    antwort(['fehler' => 'Die Anhänge sind zu groß für den Server. Bitte verschicke weniger oder kleinere Dateien.'], 413);
}
csrfPruefen();
require __DIR__ . '/_kommunikation.php';

/** Hochgeladene Dateien. @return list<array{name:string, inhalt:string, typ:string}> */
function hochgeladen(): array
{
    $f = $_FILES['dateien'] ?? null;
    $liste = [];
    $summe = 0;
    foreach ((array)($f['error'] ?? []) as $i => $fehler) {
        if ($fehler === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $summe += (int)$f['size'][$i];
        if ($fehler !== UPLOAD_ERR_OK || $summe > Kommunikation::MAX_ANHANG_BYTES || !is_uploaded_file($f['tmp_name'][$i])) {
            throw new EingabeFehler('Der Anhang „' . Mime::reinerName((string)$f['name'][$i]) . '“ ist zu groß oder kam nicht vollständig an.');
        }
        $typ = (string)(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name'][$i]);
        $liste[] = ['name' => Mime::reinerName((string)$f['name'][$i]), 'inhalt' => (string)file_get_contents($f['tmp_name'][$i]), 'typ' => $typ ?: 'application/octet-stream'];
    }
    return $liste;
}

try {
    $aktion = (string)($_POST['aktion'] ?? '');
    if ($aktion === 'adressen') {
        session_write_close();
        antwort(['vorschlaege' => appAn('kontakte') ? Kommunikation::vorschlaege(db(), $ich['org_id'], (string)($_POST['suche'] ?? '')) : []]);
    }
    if ($konto === null) {
        throw new EingabeFehler('Es ist kein Postfach eingerichtet.');
    }
    @set_time_limit(120);
    $art = (string)($_POST['art'] ?? 'neu');
    $original = $art === 'neu' ? null : Kommunikation::lesen($konto, $ordner, (int)($_POST['uid'] ?? 0));

    if ($aktion === 'entwurf') {
        if (!Kommunikation::kiVerfuegbar($ich['org'])) {
            throw new EingabeFehler('Für eure Organisation ist kein KI-Zugang eingerichtet.');
        }
        session_write_close();
        $entwurf = Kommunikation::entwurf(db(), $ich['org'], (string)($_POST['stichworte'] ?? ''), (string)($_POST['text'] ?? ''), $original);
        // Neu formulierte Bestellmail: die Positionen dürfen dabei nicht verloren gehen
        if ($art === 'neu' && (int)($_POST['bestellung'] ?? 0) > 0 && appAn('bestellungen')) {
            $best = new Bestellungen(db(), $ich['org_id']);
            $b = $best->nachId((int)$_POST['bestellung']);
            if ($b !== null && in_array($b['status'], Bestellungen::MAIL_STATUS, true)) {
                $entwurf = Bestellungen::versandText($b, $best->positionen((int)$b['id']), $entwurf);
            }
        }
        antwort(['text' => $entwurf]);
    }
    if (!in_array($aktion, ['vorschau', 'senden'], true)) {
        throw new EingabeFehler('Unbekannte Aktion.');
    }
    $eingabe = ['art' => $art] + array_map('strval', array_intersect_key($_POST, array_flip(['an', 'cc', 'betreff', 'text'])));
    $eingabe['anhaenge'] = $aktion === 'senden' ? hochgeladen() : [];
    if ($aktion === 'senden' && $art === 'weiter') {
        foreach (array_unique(array_map('intval', (array)($_POST['original_anhaenge'] ?? []))) as $nr) {
            if (isset($original['anhaenge'][$nr])) {
                $eingabe['anhaenge'][] = $original['anhaenge'][$nr];
            }
        }
        if ($original['unvollstaendig'] && !empty($_POST['original_anhaenge'])) {
            throw new EingabeFehler('Die ursprüngliche E-Mail ist zu groß: Ihre Anhänge lassen sich nicht vollständig weiterleiten. Bitte die Haken entfernen.');
        }
    }
    $nachricht = Kommunikation::nachricht($ich['org'], $ich['benutzer'], $konto, $eingabe, $original, db());
    if ($aktion === 'vorschau') {
        antwort(['html' => Kommunikation::vorschauHtml($nachricht['design']), 'von' => $nachricht['design']['name'] . ' <' . $konto['adresse'] . '>',
            'an' => implode(', ', $nachricht['mail']['an']), 'cc' => implode(', ', $nachricht['mail']['cc']), 'betreff' => $nachricht['mail']['betreff']]);
    }
    Kommunikation::senden($konto, $nachricht);
    flash('Die E-Mail an ' . implode(', ', $nachricht['mail']['an']) . ' ist gesendet.');
    if ($art === 'neu' && ($_POST['mailart'] ?? '') === 'rechnung' && appAn('rechnungen')) {
        // Über die Sitzung statt in der Adresse: Empfänger und Betreff gehören nicht in Verlauf und Serverprotokoll
        $_SESSION['kbs_rechnungsmail'] = ['org_id' => $ich['org_id'], 'an' => $nachricht['mail']['an'], 'betreff' => $nachricht['mail']['betreff']];
        antwort(['ziel' => url('rechnungen/bearbeiten.php', ['aus' => 'mail'])]);
    }
    if ($art === 'neu' && (int)($_POST['bestellung'] ?? 0) > 0 && appAn('bestellungen')) { // zurück zur Bestellung, dort folgt „Als bestellt vermerken“
        antwort(['ziel' => url('bestellungen/ansehen.php', ['id' => (int)$_POST['bestellung']])]);
    }
    antwort(['ziel' => url('kommunikation/index.php', ['konto' => $kontoWahl])]);
} catch (EingabeFehler $ex) {
    antwort(['fehler' => $ex->getMessage()], 422);
} catch (RuntimeException $ex) {
    error_log('[KBS] Kommunikation: ' . $ex->getMessage());
    antwort(['fehler' => str_starts_with($ex->getMessage(), 'Versand') ? 'Die E-Mail wurde nicht gesendet. Bitte prüfe Empfänger und Postfach-Angaben und versuche es noch einmal.' : postfachMeldung($ex)], 502);
}
