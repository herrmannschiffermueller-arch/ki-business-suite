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
