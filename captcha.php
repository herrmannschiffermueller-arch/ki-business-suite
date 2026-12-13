<?php
// Liefert eine neue Rechenaufgabe für „Ich bin kein Roboter“ (JSON).
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
echo json_encode(Captcha::aufgabe(), JSON_UNESCAPED_SLASHES);
