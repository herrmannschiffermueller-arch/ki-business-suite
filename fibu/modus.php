<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';

if (istPost()) {
    csrfPruefen();
    if ($ich['benutzer']['rolle'] !== 'admin') {
        flash('Nur Administratoren können Art der Buchführung und Kontenrahmen festlegen.', 'fehler');
        umleiten('fibu/index.php');
    }
    try {
        db()->beginTransaction();
        $neuerModus = (string)($_POST['modus'] ?? $modus ?? '');
        Fibu::einrichten(db(), $orgId, $neuerModus, isset($_POST['kontenrahmen']) ? (string)$_POST['kontenrahmen'] : null);
        db()->commit();
        flash('Die FIBU arbeitet jetzt mit: ' . Fibu::modusText((new Organisationen(db()))->nachId($orgId) ?? []) . '.');
        umleiten('fibu/index.php');
    } catch (EingabeFehler $ex) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        flash($ex->getMessage(), 'fehler');
        umleiten('fibu/modus.php');
    }
}

fibuModusPflicht();
$titel = 'FIBU-Einstellungen';
$unter = 'modus';
$anzahl = Fibu::anzahlBuchungen(db(), $orgId);
require __DIR__ . '/../includes/kopf.php';
?>
<section class="karte max-w-2xl">
  <div class="karte-kopf"><h2 class="karte-titel">Art der Buchführung</h2></div>
  <div class="karte-inhalt space-y-4 text-sm">
    <p>Aktuell: <strong class="text-tinte"><?= e(Fibu::MODI[$modus]) ?></strong> mit dem Kontenrahmen <strong class="text-tinte"><?= e(Kontenrahmen::name($kontenrahmen)) ?></strong></p>
    <?php if ($anzahl > 0): ?>
      <p class="text-leise">Es gibt bereits <?= $anzahl ?> Buchungen. Art der Buchführung und Kontenrahmen lassen sich nicht mehr wechseln, damit keine Buchungen verloren gehen.</p>
    <?php elseif ($ich['benutzer']['rolle'] !== 'admin'): ?>
      <p class="text-leise">Nur Administratoren können Art der Buchführung und Kontenrahmen ändern.</p>
    <?php else: ?>
      <p class="text-leise">Noch ist nichts gebucht – du kannst wechseln.<?= $modus === 'doppik' ? ' Ein anderer Kontenrahmen ersetzt den Kontenplan (auch selbst angelegte Konten).' : '' ?></p>
      <form method="post" class="flex flex-wrap gap-2"><?= csrfFeld() ?>
        <?php foreach (Fibu::MODI as $wert => $name): if ($wert === $modus) continue; ?>
          <button name="modus" value="<?= e($wert) ?>" class="btn btn-rand">Zu „<?= e($name) ?>“ wechseln</button>
        <?php endforeach; ?>
        <?php foreach (Kontenrahmen::NAMEN as $wert => $name): if ($wert === $kontenrahmen) continue; ?>
          <button name="kontenrahmen" value="<?= e($wert) ?>" class="btn btn-rand" data-bestaetigen="Kontenrahmen auf <?= e($name) ?> umstellen?">Kontenrahmen <?= e($name) ?> verwenden</button>
        <?php endforeach; ?>
      </form>
    <?php endif; ?>
    <?php if ($kleinunternehmer): ?>
      <p class="rounded-md bg-papier p-3 text-leise">Deine Organisation ist als Kleinunternehmer (§ 19 UStG) eingetragen: Buchungen und Rechnungen laufen ohne Umsatzsteuer. Ändern unter <a class="underline" href="<?= e(url('einstellungen/organisation.php')) ?>">Einstellungen → Organisation</a>.</p>
    <?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
