<?php
declare(strict_types=1);

// Gibt die Daten des Suite-Assistenten als JSON aus (ohne Datenbank, ohne Preise) – für bin/assistent-stimme.js.
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/anmelde-bot.php';

echo json_encode(anmeldeBotDaten(false), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
