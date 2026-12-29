<?php
// Kopfzeile (includes/kopf.php) läuft im Gültigkeitsbereich der Seite: Sie darf keine Variablen der Seite überschreiben.
// Eigene Hilfsvariablen tragen das Präfix „kopf“; erlaubt sind nur die dokumentierten Übergabewerte.
$quelle = (string)file_get_contents(KBS_WURZEL . '/includes/kopf.php');
preg_match_all('/\$([A-Za-z_]\w*)\s*(?:=(?!=|>)|\+=|\.=)/', $quelle, $zuweisungen);
preg_match_all('/\bas\s+(?:\$(\w+)\s*=>\s*)?(?:\[([^\]]*)\]|\$(\w+))/', $quelle, $schleifen, PREG_SET_ORDER);
$namen = $zuweisungen[1];
foreach ($schleifen as $s) {
    foreach ([$s[1] ?? '', $s[3] ?? ''] as $n) {
        if ($n !== '') {
            $namen[] = $n;
        }
    }
    preg_match_all('/\$(\w+)/', $s[2] ?? '', $teile);
    array_push($namen, ...$teile[1]);
}
$erlaubt = ['ich', 'org', 'benutzer', 'app', 'unterNav', 'unter', 'titel', 'kopfAktionen', 'zusatzSkripte'];
$fremd = array_values(array_unique(array_filter($namen, fn($n) => !str_starts_with($n, 'kopf') && !in_array($n, $erlaubt, true))));
pruefe($fremd === [], 'Kopfzeile setzt nur eigene Variablen (Präfix „kopf“)' . ($fremd !== [] ? ': ' . implode(', ', $fremd) : ''));

// Hauptmenü: mit Paket Vereinsverwaltung nur Übersicht, Vereinsverwaltung und KI-Assistent
$kopfVerein = menueGruppen(['paket' => 'verein', 'fibu_modus' => 'doppik']);
pruefe(array_column($kopfVerein, 0) === ['start', 'kontakte', 'verein', 'wissen', 'controlling', 'werkzeuge', 'workflows', 'kommunikation', 'webagent']
    && array_column($kopfVerein[2][3], 0) === ['Mitglieder', 'FIBU', 'Bilanz', 'GuV', 'Kassenbuch', 'Archiv', 'Projekte', 'Rechnungen', 'Personal', 'Reisekosten'],
    'Menü mit Paket Vereinsverwaltung: ohne Finanzen, Vertrieb und Arbeit, mit Workflows, FIBU mit Bilanz und GuV im Pull-Down');
$kopfPakete = array_column(menueGruppen(['paket' => 'komplett', 'fibu_modus' => 'euer']), 3, 0);
pruefe(array_column($kopfPakete['vertrieb'], 0) === ['CRM'] && array_column($kopfPakete['arbeit'], 0) === ['Projekte', 'Fahrtenbuch', 'Reisekosten', 'Personal']
    && array_column($kopfPakete['finanzen'], 0) === ['FIBU', 'Kassenbuch', 'Rechnungen', 'Einkauf', 'Lieferanten', 'Anfragen', 'Ausschreibungen', 'Bestellungen', 'Eingangsrechnungen', 'Überweisungen', 'Verträge', 'Ausgaben']
    && $kopfPakete['finanzen'][3][1] === null, 'Pull-Downs wie die Pakete: Finanzen mit Abschnitt Einkauf, Vertrieb ohne Marketing, Arbeit');
pruefe(array_column(menueGruppen(['paket' => null, 'fibu_modus' => 'euer']), 0) === ['start', 'kontakte', 'finanzen', 'vertrieb', 'marketing', 'arbeit', 'wissen', 'controlling', 'werkzeuge', 'workflows', 'kommunikation', 'webagent'],
    'Menü ohne Paket: Finanzen (mit Abschnitt Einkauf), Vertrieb, Marketing, Arbeit, Workflows, KI-Assistent');

// Kontakte steht eigenständig auf der obersten Ebene, in der Seitenleiste direkt unter der Übersicht
require_once KBS_WURZEL . '/includes/seitenleiste.php';
pruefe((WorkflowDefinitionen::bereichGruppen(['paket' => 'komplett', 'fibu_modus' => 'euer'])['Kontakte'] ?? []) === ['kontakte' => 'Kontakte'],
    'Workflows: „Kontakte“ bleibt als Bereich wählbar');
$kopfLeiste = seitenleisteHtml([['start', 'Übersicht', 'index.php', []], ['kontakte', 'Kontakte', 'kontakte/index.php', []],
    ['vertrieb', 'Vertrieb', null, [['CRM', 'crm/index.php', 'crm', null]]]], 'kontakte');
$kopfOben = strstr($kopfLeiste, '<details', true);
pruefe(str_contains($kopfOben, 'kontakte/index.php') && strpos($kopfOben, 'kontakte/index.php') > strpos($kopfOben, '>Übersicht<')
    && preg_match('/kontakte\/index\.php"[^>]*aria-current="page"/', $kopfOben) === 1, 'Seitenleiste: Kontakte oben, außerhalb der Kategorien, aktiv markiert');

// Marketing ist ein eigener Eintrag zwischen Vertrieb und Arbeit: direkter Link ohne Klappe
$kopfMarketing = fn(string $app) => seitenleisteHtml([['start', 'Übersicht', 'index.php', []],
    ['vertrieb', 'Vertrieb', null, [['CRM', 'crm/index.php', 'crm', null]]], ['marketing', 'Marketing', 'marketing/index.php', []],
    ['arbeit', 'Arbeit', null, [['Projekte', 'projekte/index.php', 'projekte', null]]]], $app);
$kopfLeiste = $kopfMarketing('start');
preg_match('/>Vertrieb<.*?<\/details>(.*?)<details/s', $kopfLeiste, $kopfZwischen);
pruefe(str_contains($kopfZwischen[1] ?? '', 'marketing/index.php') && substr_count($kopfLeiste, 'marketing/index.php') === 1
    && strpos($kopfLeiste, '>Arbeit<') > strpos($kopfLeiste, '>Marketing<'), 'Seitenleiste: Marketing als eigener Eintrag unter Vertrieb, vor Arbeit');
pruefe(preg_match('/marketing\/index\.php"[^>]*aria-current="page"/', $kopfMarketing('marketing')) === 1
    && preg_match('/marketing\/index\.php"[^>]*aria-current/', $kopfLeiste) === 0, 'Seitenleiste: Marketing auf den Marketing-Seiten markiert');
pruefe((WorkflowDefinitionen::bereichGruppen(['paket' => 'komplett', 'fibu_modus' => 'euer'])['Marketing'] ?? []) === ['marketing' => 'Marketing'],
    'Workflows: „Marketing“ bleibt als Bereich wählbar');
