<?php
// Benutzerliste für die Anmeldeseite (JSON). Leer, wenn dieses Gerät die Organisation noch nicht kennt.
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$kennung = is_string($_GET['kennung'] ?? null) ? $_GET['kennung'] : '';
$cookie = is_string($_COOKIE[BekannteGeraete::COOKIE] ?? null) ? $_COOKIE[BekannteGeraete::COOKIE] : '';
echo json_encode(['benutzer' => BekannteGeraete::benutzerListe(db(), $kennung, $cookie)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
