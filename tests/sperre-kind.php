<?php
// Hilfsprozess für EingangsrechnungenSperreTest: hält in einer offenen Transaktion eine Änderung (und damit die Zeilensperre)
// eine Sekunde lang, wie eine zweite, gleichzeitige Anfrage. Aufruf: php sperre-kind.php <Testdatenbank> <SQL>
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

[, $db, $sql] = $argv;
if (!str_contains($db, 'test') || !in_array(DB_HOST, ['127.0.0.1', 'localhost'], true)) {
    exit(2);
}
$pdo = Db::verbinden($db);
$pdo->beginTransaction();
$pdo->exec($sql);
echo "bereit\n";
usleep(1000000);
$pdo->commit();
