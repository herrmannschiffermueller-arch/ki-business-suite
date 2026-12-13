<?php
declare(strict_types=1);
// App „Fahrtenbuch“ (Administratoren): Fahrzeuge anlegen und ändern – Kennzeichen, Bezeichnung, Privatfahrzeug oder Firmenwagen, Anfangs-km.
require __DIR__ . '/_fahrtenbuch.php';
adminPflicht();
$neu = ['kennzeichen' => '', 'bezeichnung' => '', 'halter' => 'privat', 'km_anfang' => ''];
$fehler = '';
if (istPost()) {
    csrfPruefen();
    $id = (int)($_POST['id'] ?? 0);
    $d = array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST);
    try {
        $fb->fahrzeugSpeichern($id > 0 ? $id : null, $d);
        flash($id > 0 ? 'Fahrzeug gespeichert.' : 'Fahrzeug „' . mb_strtoupper((string)$d['kennzeichen']) . '“ angelegt.');
        umleiten('fahrtenbuch/fahrzeuge.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
        if ($id === 0) {
            $neu = array_merge($neu, $d);
        }
    }
}
$titel = 'Fahrzeuge';
$unter = 'fahrzeuge';
require __DIR__ . '/../includes/kopf.php';
$liste = $fb->fahrzeuge();
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
  <section class="karte">
    <?php if ($liste === []): ?>
      <div class="p-5"><div class="leer">Noch keine Fahrzeuge. Legt rechts das erste an.</div></div>
    <?php else: ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Kennzeichen und Bezeichnung</th><th>Art</th><th>km-Stand</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($liste as $f): $fid = (int)$f['id']; ?>
          <tr>
            <td colspan="4" class="p-0">
              <form method="post" class="grid items-end gap-2 px-4 py-3 md:grid-cols-[1fr_1fr_11rem_7rem_auto]"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= $fid ?>">
                <div><label class="sr-only" for="k-<?= $fid ?>">Kennzeichen</label><input class="input font-medium uppercase" id="k-<?= $fid ?>" name="kennzeichen" value="<?= e($f['kennzeichen']) ?>" maxlength="20" required></div>
                <div><label class="sr-only" for="b-<?= $fid ?>">Bezeichnung</label><input class="input" id="b-<?= $fid ?>" name="bezeichnung" value="<?= e($f['bezeichnung']) ?>" maxlength="100" placeholder="Bezeichnung"></div>
                <div><label class="sr-only" for="h-<?= $fid ?>">Art</label><select class="select" id="h-<?= $fid ?>" name="halter"><?= optionen(['privat' => 'Privatfahrzeug', 'betrieb' => 'Firmenwagen'], $f['halter']) ?></select></div>
                <div><label class="sr-only" for="km-<?= $fid ?>">Anfangs-km</label><input class="input tabular-nums" id="km-<?= $fid ?>" name="km_anfang" value="<?= (int)$f['km_anfang'] ?>" inputmode="numeric" title="km-Stand bei Beginn des Fahrtenbuchs"></div>
                <div class="flex items-center gap-2">
                  <label class="flex items-center gap-1.5 text-xs"><input type="checkbox" name="aktiv" value="1" <?= (int)$f['aktiv'] === 1 ? 'checked' : '' ?>> aktiv</label>
                  <button class="btn btn-rand btn-klein">Speichern</button>
                </div>
                <p class="text-xs text-leise md:col-span-5">Aktueller km-Stand: <?= e(number_format($fb->letzterKmStand($fid), 0, ',', '.')) ?> km<?= (int)$f['aktiv'] !== 1 ? ' · inaktiv – nicht mehr für neue Fahrten wählbar' : '' ?></p>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
  <section class="karte self-start">
    <div class="karte-kopf"><h2 class="karte-titel">Fahrzeug anlegen</h2></div>
    <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
      <div><label class="label" for="n-k">Kennzeichen</label><input class="input uppercase" id="n-k" name="kennzeichen" value="<?= e($neu['kennzeichen']) ?>" maxlength="20" required placeholder="AN-KB 123"></div>
      <div><label class="label" for="n-b">Bezeichnung</label><input class="input" id="n-b" name="bezeichnung" value="<?= e($neu['bezeichnung']) ?>" maxlength="100" placeholder="z. B. VW Golf, Transporter"></div>
      <div>
        <label class="label" for="n-h">Art</label>
        <select class="select" id="n-h" name="halter"><?= optionen(Fahrtenbuch::HALTER, $neu['halter']) ?></select>
        <p class="hilfe">Bei Privatfahrzeugen wird je dienstlichem Kilometer der Kilometersatz erstattet und gebucht. Firmenwagen: Kosten laufen über die Belege, gebucht wird nur die Verpflegungspauschale.</p>
      </div>
      <div><label class="label" for="n-km">km-Stand zu Beginn</label><input class="input" id="n-km" name="km_anfang" value="<?= e((string)$neu['km_anfang']) ?>" inputmode="numeric" placeholder="0"></div>
      <button class="btn btn-primaer w-full">Anlegen</button>
    </form>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
