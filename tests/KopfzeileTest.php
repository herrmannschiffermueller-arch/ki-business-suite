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
pruefe(array_column($kopfVerein, 0) === ['start', 'verein', 'wissen', 'controlling', 'werkzeuge', 'kommunikation', 'webagent']
    && array_column($kopfVerein[1][3], 0) === ['Mitglieder', 'FIBU', 'Bilanz', 'GuV', 'Archiv', 'Kontakte', 'Projekte', 'Rechnungen', 'Personal'],
    'Menü mit Paket Vereinsverwaltung: ohne Finanzen, Vertrieb und Arbeit, FIBU mit Bilanz und GuV im Pull-Down');
$kopfPakete = array_column(menueGruppen(['paket' => 'finanzen,vertrieb,arbeit', 'fibu_modus' => 'euer']), 3, 0);
pruefe(array_column($kopfPakete['vertrieb'], 0) === ['CRM', 'Kontakte', 'Marketing'] && array_column($kopfPakete['arbeit'], 0) === ['Projekte', 'Fahrtenbuch', 'Personal']
    && array_column($kopfPakete['finanzen'], 0) === ['FIBU', 'Archiv', 'Rechnungen', 'Einkauf', 'Lieferanten', 'Anfragen', 'Ausschreibungen', 'Bestellungen', 'Eingangsrechnungen', 'Verträge', 'Ausgaben']
    && $kopfPakete['finanzen'][3][1] === null, 'Pull-Downs wie die Pakete: Finanzen mit Abschnitt Einkauf, Vertrieb mit Marketing, Arbeit');
pruefe(array_column(menueGruppen(['paket' => null, 'fibu_modus' => 'euer']), 0) === ['start', 'finanzen', 'vertrieb', 'arbeit', 'wissen', 'controlling', 'werkzeuge', 'workflows', 'kommunikation', 'webagent'],
    'Menü ohne Paket: Finanzen (mit Abschnitt Einkauf), Vertrieb, Arbeit, Workflows, KI-Assistent');
