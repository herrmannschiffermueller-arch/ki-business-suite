<?php
declare(strict_types=1);
// Frühere Seite „Kosten & Reisekosten“: Sätze pflegt jetzt die App „Reisekosten“. Bleibt für alte Lesezeichen.
require __DIR__ . '/_fahrtenbuch.php';
if ($istAdmin && appAn('reisekosten')) {
    umleiten('reisekosten/einstellungen.php');
}
flash('Kilometergeld und Pauschalen rechnet jetzt die App „Reisekosten“ ab.');
umleiten('fahrtenbuch/index.php');
