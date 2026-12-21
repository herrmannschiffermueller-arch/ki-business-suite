<?php
declare(strict_types=1);
// Empfänger aus den Kontakten wählen (nur Kontakte mit E-Mail-Adresse).
require __DIR__ . '/_marketing.php';
$k = $m->kampagne((int)($_GET['kampagne'] ?? 0));
if ($k === null || $k['status'] !== 'entwurf') {
    flash('Die Kampagne gibt es nicht oder sie wurde schon gesendet.', 'fehler');
    umleiten('marketing/index.php');
}
if (istPost()) {
    csrfPruefen();
    try {
        [$neu, $weg] = $m->kontakteHinzufuegen((int)$k['id'], array_values((array)($_POST['kontakte'] ?? [])));
        flash("$neu Empfänger hinzugefügt" . ($weg > 0 ? ", $weg übersprungen (schon dabei oder ohne gültige Adresse)." : '.'));
        umleiten('marketing/kampagne.php', ['id' => $k['id']]);
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
}
$suche = trim((string)($_GET['suche'] ?? ''));
$rolle = (string)($_GET['rolle'] ?? '');
$schonDabei = array_filter(array_map(fn($x) => (int)$x['kontakt_id'], $m->empfaenger((int)$k['id'])));
$kontakte = array_filter((new Kontakte(db(), $ich['org_id']))->liste($suche, '', $rolle, 2000), fn($x) => trim((string)$x['email']) !== '');
$titel = 'Empfänger wählen';
$unter = 'kampagnen';
$zusatzSkripte = ['js/marketing.js'];
$kopfAktionen = '<a class="btn btn-rand" href="' . e(url('marketing/kampagne.php', ['id' => $k['id']])) . '">Zurück zur Kampagne</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<form method="get" class="mb-4 flex flex-wrap items-end gap-3">
  <input type="hidden" name="kampagne" value="<?= (int)$k['id'] ?>">
  <div class="min-w-64 flex-1"><label class="label" for="suche">Suche</label><input class="input" id="suche" name="suche" value="<?= e($suche) ?>" placeholder="Name, Firma, E-Mail oder Ort"></div>
  <div><label class="label" for="rolle">Rolle</label><select class="select w-36" id="rolle" name="rolle" data-auto-absenden><?= optionen(['' => 'Alle', 'kunde' => 'Kunden', 'lieferant' => 'Lieferanten', 'partner' => 'Partner'], $rolle) ?></select></div>
  <button class="btn btn-rand">Suchen</button>
</form>
<form method="post" class="karte">
  <?= csrfFeld() ?>
  <div class="karte-kopf">
    <h2 class="karte-titel">Kontakte mit E-Mail-Adresse <span class="font-normal text-leise">(<?= count($kontakte) ?>) · Kampagne „<?= e($k['name']) ?>“</span></h2>
    <div class="flex gap-2"><button type="button" class="btn btn-rand btn-klein" data-alle-markieren="kontakte[]">Alle markieren</button><button class="btn btn-primaer btn-klein">Hinzufügen</button></div>
  </div>
  <?php if ($kontakte === []): ?>
    <div class="p-5"><div class="leer">Keine Kontakte mit E-Mail-Adresse gefunden.</div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th class="w-10"><span class="sr-only">Auswahl</span></th><th>Name</th><th>Firma / Position</th><th>E-Mail</th><th>Rolle</th></tr></thead>
      <tbody>
      <?php foreach ($kontakte as $x): $dabei = in_array((int)$x['id'], $schonDabei, true); ?>
        <tr>
          <td><input type="checkbox" name="kontakte[]" value="<?= (int)$x['id'] ?>" class="size-4 accent-akzent" aria-label="<?= e(Kontakte::name($x)) ?> auswählen" <?= $dabei ? 'disabled checked' : '' ?>></td>
          <td class="font-medium text-tinte"><?= e(Kontakte::name($x)) ?><?= $dabei ? ' <span class="badge">schon dabei</span>' : '' ?></td>
          <td class="text-leise"><?= e($x['typ'] === 'person' ? trim(($x['firma_name'] ?? '') . ($x['position'] ? ' · ' . $x['position'] : ''), ' ·') : 'Firma') ?></td>
          <td><?= e($x['email']) ?></td>
          <td class="whitespace-nowrap"><?= $x['kunde'] ? '<span class="badge badge-akzent">Kunde</span> ' : '' ?><?= $x['lieferant'] ? '<span class="badge">Lieferant</span>' : '' ?><?= $x['partner'] ? ' <span class="badge">Partner</span>' : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
