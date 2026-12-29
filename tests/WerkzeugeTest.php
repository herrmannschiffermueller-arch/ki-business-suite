<?php
declare(strict_types=1);
// Kategorie „Werkzeuge“ mit dem Taschenrechner: in jeder Organisation enthalten, weder buchbar noch sperrbar.
require_once KBS_WURZEL . '/includes/seitenleiste.php';

foreach (['komplett', 'verein', ''] as $paket) {
    $gruppen = array_column(menueGruppen(['paket' => $paket, 'fibu_modus' => null]), null, 0);
    pruefe(isset($gruppen['werkzeuge']) && $gruppen['werkzeuge'][1] === 'Werkzeuge'
        && array_column($gruppen['werkzeuge'][3], 1) === ['werkzeuge/taschenrechner.php', 'tabellen/index.php', 'dokumente/index.php', 'notizen/index.php', 'todos/index.php', 'kalender/index.php'], "Kategorie Werkzeuge mit Paket „{$paket}“");
}
pruefe(isset(Apps::IMMER['taschenrechner']) && !isset(Apps::SCHALTBAR['taschenrechner']), 'Taschenrechner ist immer enthalten');
pruefe(Apps::an(['paket' => 'verein', 'apps_aus' => '', 'benutzer_apps_aus' => 'crm,fibu'], 'taschenrechner'), 'Nicht sperrbar');
pruefe(Apps::ausPfad('werkzeuge/taschenrechner.php') === null, 'Seite gehört zu keiner schaltbaren App');
pruefe(str_contains(Apps::verfuegbarText([]), 'Taschenrechner'), 'Mails nennen den Taschenrechner');
pruefe(is_file(KBS_WURZEL . '/werkzeuge/taschenrechner.php'), 'Seite vorhanden');
pruefe(isset(Apps::IMMER['notizen']) && Apps::ausPfad('notizen/index.php') === null && str_contains(Apps::verfuegbarText([]), 'Notizblock') && is_file(KBS_WURZEL . '/notizen/index.php'), 'Notizblock ist ebenso immer enthalten');

$gruppe = array_column(menueGruppen(['paket' => null, 'fibu_modus' => null]), null, 0)['werkzeuge'] ?? null;
$leiste = $gruppe === null ? '' : seitenleisteHtml([$gruppe], 'start');
pruefe(str_contains($leiste, '>Werkzeuge</span>') && str_contains($leiste, 'werkzeuge/taschenrechner.php'), 'Seitenleiste zeigt die Kategorie');
pruefe(seitenleisteSymbol('taschenrechner') !== seitenleisteSymbol('unbekannt'), 'Eigenes Symbol');
