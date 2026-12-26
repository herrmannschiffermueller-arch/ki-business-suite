<?php
declare(strict_types=1);
// Sätze der Reisekosten (Administratoren): Kilometergeld, Pauschalen, Konto der EÜR.
require __DIR__ . '/_reisekosten.php';
adminPflicht();
$e = $reisen->einstellungen();
$felder = ['km_pkw' => 'Je Kilometer mit dem Pkw', 'km_motor' => 'Je Kilometer mit anderem Motorfahrzeug', 'vma_8h' => 'Mehr als 8 Stunden, An- und Abreisetag',
    'vma_24h' => 'Voller Tag (24 Stunden)', 'uebernachtung' => 'Übernachtung ohne Beleg (nur Arbeitnehmer)'];
$w = ['euer_konto_id' => (int)$e['euer_konto_id']];
foreach (array_keys($felder) as $f) {
    $w[$f] = Geld::format((int)$e[$f]);
}
$fehler = '';
if (istPost()) {
    csrfPruefen();
    $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : '', $_POST));
    try {
        $reisen->einstellungenSpeichern($w);
        flash('Gespeichert. Die neuen Sätze gelten für Posten, die ab jetzt erfasst werden.');
        umleiten('reisekosten/einstellungen.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$org = (new Organisationen(db()))->nachId($orgId) ?? [];
$euerKonten = Apps::an($org, 'fibu') && ($org['fibu_modus'] ?? '') === 'euer' ? [0 => 'Erstes Bankkonto (Standard)'] + array_column((new Euer(db(), $orgId))->konten(true), 'name', 'id') : [];

$titel = 'Sätze';
$unter = 'einstellungen';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-2">
    <?php foreach ($felder as $f => $label): ?>
      <div><label class="label" for="<?= $f ?>"><?= e($label) ?> in €</label><input class="input" id="<?= $f ?>" name="<?= $f ?>" value="<?= e((string)$w[$f]) ?>" inputmode="decimal" required></div>
    <?php endforeach; ?>
    <?php if ($euerKonten !== []): ?>
      <div><label class="label" for="euer_konto_id">Konto für Buchungen in der EÜR</label><select class="select" id="euer_konto_id" name="euer_konto_id"><?= optionen($euerKonten, (int)$w['euer_konto_id']) ?></select></div>
    <?php endif; ?>
    <p class="hilfe sm:col-span-2">Vorgaben nach den steuerlichen Pauschalen für das Inland: 0,30 € je Pkw-Kilometer, 0,20 € für andere Motorfahrzeuge, 14 € und 28 € Verpflegung, 20 € je Übernachtung. Höhere Sätze können steuerpflichtig sein. Das prüft die Suite nicht.</p>
  </div>
  <div class="flex justify-end border-t border-linie px-5 py-4"><button class="btn btn-primaer">Speichern</button></div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
