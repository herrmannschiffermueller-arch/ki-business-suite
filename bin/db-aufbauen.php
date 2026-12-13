<?php
// Legt die Datenbank (nur lokal) und alle kbs_-Tabellen an. Wiederholbar.
// Aufruf: php bin/db-aufbauen.php [--ohne-datenbank]   (auf dem Server mit --ohne-datenbank, dort gibt es meine_datenbank schon)
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

if (!in_array('--ohne-datenbank', $argv, true)) {
    Db::server()->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', DB_NAME) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}
Db::schemaAnlegen(Db::get());
echo 'Tabellen in ' . DB_NAME . " angelegt bzw. aktuell.\n";
