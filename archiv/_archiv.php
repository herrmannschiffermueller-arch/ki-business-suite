<?php
/** Gemeinsamer Anfang der Seiten der App „Archiv“: Anmeldung, Rolle, Archiv der Organisation, Unternavigation, Hilfen. */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$app = 'archiv';
$istAdmin = $ich['benutzer']['rolle'] === 'admin';
$archiv = new Archiv(db(), $ich['org_id'], $ich['benutzer_id']);
// Einträge aus der App „Personal“ (Personalunterlagen) sehen nur Administratoren
$mitPersonal = $istAdmin;
$unterNav = [['Archiv', 'archiv/index.php', 'liste'], ['Hochladen', 'archiv/hochladen.php', 'hochladen']];
if ($istAdmin) {
    $unterNav[] = ['Integrität', 'archiv/pruefung.php', 'pruefung'];
    $unterNav[] = ['Prüfer-Export', 'archiv/export.php', 'export'];
}

/** Bezug eines Eintrags in der Quell-App: ['text' => …, 'url' => …|null] oder null. */
function archivBezug(array $e, bool $istAdmin): ?array
{
    if ($e['bezug_typ'] === null || $e['bezug_id'] === null) {
        return null;
    }
    $id = (int)$e['bezug_id'];
    $text = (Archiv::BEZUG_TYPEN[$e['bezug_typ']] ?? $e['bezug_typ']) . ' #' . $id;
    $link = match ($e['bezug_typ']) {
        'euer_buchung' => appAn('fibu') ? url('fibu/buchungen.php', ['jahr' => substr((string)($e['belegdatum'] ?? $e['angelegt_am']), 0, 4)]) : null,
        'dp_buchung' => appAn('fibu') ? url('fibu/journal.php') : null,
        'rechnung' => appAn('rechnungen') ? url('rechnungen/ansehen.php', ['id' => $id]) : null,
        'chance' => appAn('crm') ? url('crm/ansehen.php', ['id' => $id]) : null,
        'brief' => url('kommunikation/brief.php', ['id' => $id]),
        'tabelle' => url('tabellen/index.php', ['id' => $id]),
        'vertrag' => appAn('vertraege') ? url('vertraege/ansehen.php', ['id' => $id]) : null,
        'reise' => $istAdmin && appAn('reisekosten') ? url('reisekosten/reise.php', ['id' => $id]) : null,
        'mitarbeiter' => $istAdmin && appAn('personal') ? url('personal/mitarbeiter.php', ['id' => $id]) . '#dokumente' : null,
        default => null,
    };
    return ['text' => $text, 'url' => $link];
}

/** [Text, Badge-Klasse] des Status. */
function archivStatus(array $e): array
{
    if ($e['status'] === 'vernichtet') {
        return ['Vernichtet', 'badge-minus'];
    }
    if (Archiv::istFreiZurVernichtung($e)) {
        return ['Frei zur Vernichtung', 'badge-warn'];
    }
    if ($e['quelle_entfernt_am'] !== null) {
        return ['In Quelle entfernt', ''];
    }
    return ['Aktiv', 'badge-plus'];
}

function archivZeit(?string $ts): string
{
    return $ts ? date('d.m.Y H:i', (int)strtotime(substr($ts, 0, 19))) : '–';
}

/** Protokollangaben kurz als „Schlüssel: Wert · …“. */
function archivDetails(string $json): string
{
    $d = json_decode($json, true);
    if (!is_array($d)) {
        return '';
    }
    $teile = [];
    foreach ($d as $k => $v) {
        if ($v === null || $v === '' || in_array($k, ['datei', 'sha256'], true)) {
            continue;
        }
        $teile[] = $k . ': ' . (is_scalar($v) ? (is_bool($v) ? ($v ? 'ja' : 'nein') : (string)$v) : json_encode($v, JSON_UNESCAPED_UNICODE));
    }
    return mb_strimwidth(implode(' · ', $teile), 0, 300, '…');
}
