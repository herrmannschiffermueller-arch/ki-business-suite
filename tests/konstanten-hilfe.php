<?php
// Testhilfe: Code in einem Unterprozess mit eigenen Konstanten ausführen.
declare(strict_types=1);

/** Führt $code in einem eigenen PHP-Prozess mit den Konstanten $konstanten aus und gibt dessen Ausgabe zurück. */
function kbsMitKonstanten(array $konstanten, string $code): string
{
    $datei = tempnam(sys_get_temp_dir(), 'kbsk');
    $kopf = "<?php\ndeclare(strict_types=1);\nspl_autoload_register(function (\$k) { \$d = " . var_export(KBS_WURZEL . '/lib/', true) . " . \$k . '.php'; if (is_file(\$d)) require \$d; });\n"
        . 'define(\'KBS_WURZEL\', ' . var_export(KBS_WURZEL, true) . ");\nrequire KBS_WURZEL . '/includes/funktionen.php';\n";
    foreach ($konstanten as $name => $wert) {
        $kopf .= 'define(' . var_export($name, true) . ', ' . var_export($wert, true) . ");\n";
    }
    file_put_contents($datei, $kopf . $code);
    $ausgabe = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($datei) . ' 2>&1');
    unlink($datei);
    return $ausgabe;
}
