<?php
// Auf dem Server überschreibt die .htaccess der Hauptseite hsc-sa.de die Sicherheitsköpfe aus PHP. Die .htaccess der
// Suite muss sie deshalb selbst setzen – mit denselben Werten wie sicherheitsKoepfe() und Kommunikation::rahmenCsp().
$htaccess = (string)file_get_contents(KBS_WURZEL . '/.htaccess');
preg_match('/header\("Content-Security-Policy: ([^"]+)"\)/', (string)file_get_contents(KBS_WURZEL . '/includes/funktionen.php'), $csp);

pruefe(isset($csp[1]) && str_contains($htaccess, 'Header always set Content-Security-Policy "' . $csp[1] . '"'), '.htaccess: CSP der Suite wie in sicherheitsKoepfe()');
pruefe(str_contains($htaccess, 'Header always set X-Frame-Options "DENY"'), '.htaccess: Seiten nie im Rahmen');
pruefe(str_contains($htaccess, 'Header always set Content-Security-Policy "' . Kommunikation::rahmenCsp(false) . '"'), '.htaccess: strenge CSP für den Mail-Rahmen');
pruefe(str_contains($htaccess, 'Header always set Content-Security-Policy "' . Kommunikation::rahmenCsp(true) . '"'), '.htaccess: Mail-Rahmen mit Bildern auf Wunsch');
pruefe(str_contains($htaccess, 'Header always set X-Frame-Options "SAMEORIGIN"'), '.htaccess: Mail-Rahmen nur auf der eigenen Seite');

// Das Git-Verzeichnis enthält die ganze Historie und darf auch bei versehentlichem Hochladen nie abrufbar sein
preg_match_all('/^RewriteRule (\S+) - \[F,L\]/m', $htaccess, $regeln);
$gesperrt = fn(string $pfad): bool => array_filter($regeln[1], fn($r) => preg_match('#' . $r . '#', $pfad) === 1) !== [];
pruefe($gesperrt('.git/config') && $gesperrt('.git') && $gesperrt('assets/.git/HEAD'), '.htaccess: .git gesperrt, auch in Unterordnern');
pruefe(!$gesperrt('assets/css/app.css') && !$gesperrt('index.php'), '.htaccess: normale Dateien bleiben erreichbar');
pruefe(str_contains((string)file_get_contents(KBS_WURZEL . '/router.php'), '|\.claude|\.git)(/|$)'), 'router.php sperrt .git wie .htaccess');
