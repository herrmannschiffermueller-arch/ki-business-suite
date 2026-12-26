<?php
/** Gemeinsamer Anfang der Seiten der App „Wissensdatenbank“: Anmeldung, Rolle, Wissen, Unternavigation, Hilfen. */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$app = 'wissen';
$istAdmin = $ich['benutzer']['rolle'] === 'admin';
$wissen = new Wissen(db(), $ich['org_id'], $ich['benutzer_id']);
$unterNav = [['Artikel & Suche', 'wissen/index.php', 'suche'], ['Fragen', 'wissen/fragen.php', 'fragen'], ['Dokumente', 'wissen/dokumente.php', 'dokumente'], ['Zu prüfen', 'wissen/pruefen.php', 'pruefen']];
if ($istAdmin) {
    $unterNav[] = ['Kategorien', 'wissen/kategorien.php', 'kategorien'];
    $unterNav[] = ['Einstellungen', 'wissen/einstellungen.php', 'einstellungen'];
}

/** [Text, Badge-Klasse] des Artikelstatus. */
function wissenStatus(string $status): array
{
    return match ($status) {
        'veroeffentlicht' => ['Veröffentlicht', 'badge-plus'],
        'ueberholt' => ['Überholt', 'badge-warn'],
        default => ['Entwurf', ''],
    };
}

/** [Text, Badge-Klasse] des Zustands einer Fassung. */
function wissenZustand(string $zustand): array
{
    return match ($zustand) {
        'veroeffentlicht' => ['Veröffentlicht', 'badge-plus'],
        'vorgelegt' => ['Zur Freigabe vorgelegt', 'badge-warn'],
        'ersetzt' => ['Ersetzt', ''],
        'verworfen' => ['Verworfen', 'badge-minus'],
        default => ['Entwurf', ''],
    };
}

function wissenZeit(?string $ts): string
{
    return $ts ? date('d.m.Y H:i', (int)strtotime(substr($ts, 0, 19))) : '–';
}

/** Markdown einer Fassung als sicheres HTML: Bilder aus den Anhängen der Fassung, Verweise nur auf sichtbare Artikel. */
function wissenHtml(Wissen $wissen, array $fassung): string
{
    $ids = array_column($wissen->anhaenge((int)$fassung['id']), 'id');
    return Markdown::html(
        (string)$fassung['text'],
        $ids,
        function (int $nummer) use ($wissen): ?array {
            $a = $wissen->artikelNachNummer($nummer);
            return $a === null ? null : ['url' => url('wissen/artikel.php', ['id' => $a['id']]), 'titel' => $a['titel']];
        },
        fn(int $id): string => url('wissen/datei.php', ['id' => $id, 'bild' => 1])
    );
}
