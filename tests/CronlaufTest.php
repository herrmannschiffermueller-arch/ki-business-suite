<?php
// Sammelaufrufe der Cronjobs (lib/Cronlauf.php, bin/cron.php)
declare(strict_types=1);

$alle = array_merge(...array_values(Cronlauf::GRUPPEN));
pruefe(count(Cronlauf::GRUPPEN) === 4 && count($alle) === 10 && count(array_unique($alle)) === 10, 'Vier Gruppen, zehn Aufgaben, jede genau einmal');
$skripte = array_map(fn(string $d): string => basename($d, '.php'), array_diff(glob(KBS_WURZEL . '/bin/*.php') ?: [], [KBS_WURZEL . '/bin/cron.php']));
pruefe(array_diff($alle, $skripte) === [], 'Zu jeder Aufgabe gibt es das Einzelskript in bin/');
pruefe(array_keys(Cronlauf::aufgaben()) === $alle, 'Zu jeder Aufgabe gibt es eine Funktion, in Gruppenreihenfolge');

$gelaufen = [];
$attrappen = [
    'dauerbuchungen' => function (PDO $p) use (&$gelaufen): int {
        $gelaufen[] = 'dauerbuchungen';
        $p->beginTransaction();
        throw new RuntimeException('absichtlich');
    },
    'plattform-abrechnung' => function (PDO $p) use (&$gelaufen): int {
        $gelaufen[] = $p->inTransaction() ? 'offen' : 'plattform-abrechnung';
        return 0;
    },
    'workflow-ausloeser' => function () use (&$gelaufen): int {
        $gelaufen[] = 'workflow-ausloeser';
        return 0;
    },
];
$protokoll = ini_set('error_log', sys_get_temp_dir() . '/kbs-cron-test.log');
ob_start();
$code = Cronlauf::gruppe('buchhaltung', $pdo, $attrappen);
$ausgabe = (string)ob_get_clean();
ini_set('error_log', (string)$protokoll);
pruefe($gelaufen === ['dauerbuchungen', 'plattform-abrechnung', 'workflow-ausloeser'], 'Nach einer gescheiterten Aufgabe laufen die übrigen, ohne offene Transaktion');
pruefe($code === 1 && str_contains($ausgabe, 'dauerbuchungen: abgebrochen'), 'Gescheiterte Aufgabe: Exit 1 und Meldung');

$aus = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(KBS_WURZEL . '/bin/cron.php') . ' quatsch 2>&1', $aus, $code);
pruefe($code === 2 && str_contains(implode("\n", $aus), 'laufend'), 'Unbekannte Gruppe: Hinweis und Exit 2');

// Echte Aufgaben nur gegen eine leere Testdatenbank (run.php Cronlauf): Mit Daten anderer Tests würden Postfächer abgerufen.
if ((int)$pdo->query('SELECT COUNT(*) FROM kbs_organisationen')->fetchColumn() === 0) {
    foreach (array_keys(Cronlauf::GRUPPEN) as $gruppe) {
        ob_start();
        $code = Cronlauf::gruppe($gruppe, $pdo);
        $ausgabe = (string)ob_get_clean();
        pruefe($code === 0 && !str_contains($ausgabe, 'abgebrochen'), "Gruppe $gruppe läuft mit den echten Aufgaben durch");
    }
}
