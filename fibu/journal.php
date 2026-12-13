<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('doppik');

$jahre = new DpJahre(db(), $orgId);
$buchungen = new DpBuchungen(db(), $orgId);
if (istPost()) {
    csrfPruefen();
    try {
        $sid = $buchungen->stornieren((int)($_POST['storno'] ?? 0));
        flash('Storniert. Gegenbuchung ' . $buchungen->buchung($sid)['belegnummer'] . ' angelegt.');
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('fibu/journal.php', ['jahr' => fibuJahr()]);
}
$jahrDs = dpJahr($jahre);
$titel = 'Journal';
$unter = 'journal';
if ($jahrDs !== null) {
    $kopfAktionen = jahrAuswahl(array_column($jahre->liste(), 'jahr'), (int)$jahrDs['jahr'])
        . '<a class="btn btn-rand" href="' . e(url('fibu/export.php', ['jahr' => $jahrDs['jahr']])) . '">CSV-Export</a>';
}
require __DIR__ . '/../includes/kopf.php';
if ($jahrDs === null) {
    echo '<div class="leer">Noch kein Geschäftsjahr angelegt.</div>';
} else {
    $journal = $buchungen->journal((int)$jahrDs['id']);
    $mitStorno = true;
    echo '<section class="karte">';
    if ($journal === []) {
        echo '<div class="p-5"><div class="leer">Keine Buchungen in ' . (int)$jahrDs['jahr'] . '.</div></div>';
    } else {
        require __DIR__ . '/_journal-tabelle.php';
    }
    echo '</section>';
}
require __DIR__ . '/../includes/fuss.php';
