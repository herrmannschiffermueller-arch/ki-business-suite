<?php
// Menü: Geschäftsbrief zwischen E-Mail und Konnektoren; genau ein Eintrag ist aktiv
$gruppen = array_column(menueGruppen(['paket' => null, 'fibu_modus' => 'euer']), 3, 0);
$eintraege = $gruppen['kommunikation'];
pruefe(array_column($eintraege, 0) === ['E-Mail', 'Geschäftsbrief', 'Konnektoren'], 'Reihenfolge in Kommunikation');
$vorher = $_SERVER['SCRIPT_FILENAME'] ?? '';
$aktiv = function (string $seite) use ($eintraege): array {
    $_SERVER['SCRIPT_FILENAME'] = KBS_WURZEL . '/' . $seite;
    return array_values(array_map(fn($e) => $e[0], array_filter($eintraege, fn($e) => menueAktiv($e, 'kommunikation'))));
};
pruefe($aktiv('kommunikation/briefe.php') === ['Geschäftsbrief'], 'Liste: nur Geschäftsbrief aktiv');
pruefe($aktiv('kommunikation/brief.php') === ['Geschäftsbrief'], 'Editor: nur Geschäftsbrief aktiv');
pruefe($aktiv('kommunikation/index.php') === ['E-Mail'], 'Postfach: nur E-Mail aktiv');
$_SERVER['SCRIPT_FILENAME'] = $vorher;
