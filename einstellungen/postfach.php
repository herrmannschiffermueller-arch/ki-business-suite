<?php
declare(strict_types=1);
// Postfach der Organisation für den Rechnungsversand (und Marketing-Mails), auch ohne die App Marketing.
require __DIR__ . '/_einstellungen.php';
$titel = 'Postfach der Organisation';
$unter = 'postfach';
$postfachSeite = 'einstellungen/postfach.php';
require __DIR__ . '/../includes/_postfach.php';
