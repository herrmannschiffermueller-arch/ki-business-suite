<?php
declare(strict_types=1);
// Vereinsverwaltung: Standardbeiträge je Mitgliedsart (Betrag und Turnus) – Vorschlag bzw. Vorgabe für neue Mitglieder und den CSV-Import.
require __DIR__ . '/_einstellungen.php';
adminPflicht();
if (!appAn('mitglieder')) {
    flash('Die Mitgliedsbeiträge gehören zur App „Mitglieder“ im Paket „Vereinsverwaltung“.', 'fehler');
    umleiten('einstellungen/index.php');
}
$mitglieder = new Mitglieder(db(), (int)$ich['org_id']);
$standard = $mitglieder->standardBeitraege();
$w = [];
foreach (Mitglieder::ARTEN as $art => $_) {
    $w[$art] = isset($standard[$art])
        ? ['beitrag' => Geld::format($standard[$art]['beitrag']), 'turnus' => $standard[$art]['turnus']]
        : ['beitrag' => '', 'turnus' => 'jaehrlich'];
}
$fehler = '';

if (istPost()) {
    csrfPruefen();
    $beitraege = array_map('strval', array_filter((array)($_POST['beitrag'] ?? []), 'is_string'));
    $turnusse = array_map('strval', array_filter((array)($_POST['turnus'] ?? []), 'is_string'));
    foreach ($w as $art => $_) {
        $w[$art] = ['beitrag' => trim($beitraege[$art] ?? ''), 'turnus' => $turnusse[$art] ?? 'jaehrlich'];
    }
    try {
        $mitglieder->standardBeitraegeSpeichern($beitraege, $turnusse);
        flash('Die Mitgliedsbeiträge sind gespeichert. Sie gelten für neu angelegte und importierte Mitglieder; bestehende Mitglieder behalten ihren Beitrag.');
        umleiten('einstellungen/beitraege.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = 'Mitgliedsbeiträge';
$unter = 'beitraege';
require __DIR__ . '/../includes/kopf.php';
$jeArt = $mitglieder->kennzahlen()['je_art'];
$turnusse = array_map(fn($t) => $t[0], Mitglieder::TURNUS);
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <div class="karte-kopf"><h2 class="karte-titel">Standardbeiträge je Mitgliedsart</h2><span class="text-xs text-leise">Betrag je Zahlung</span></div>
  <div class="karte-inhalt space-y-4">
    <p class="text-sm text-text">
      Hier legt ihr fest, welchen Beitrag jede Art der Mitgliedschaft standardmäßig zahlt. Beim Anlegen eines neuen Mitglieds wird der Beitrag
      der gewählten Mitgliedsart vorgeschlagen und lässt sich im Einzelfall ändern (z. B. Ermäßigung). Auch der CSV-Import setzt ihn ein, wenn in der Datei kein Beitrag steht.
      Ein leeres Feld bedeutet: kein Standard. Bestehende Mitglieder behalten ihren Beitrag.
    </p>
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead>
          <tr class="border-b border-linie text-left text-xs uppercase tracking-wide text-leise">
            <th scope="col" class="py-2 pr-3 font-medium">Mitgliedsart</th>
            <th scope="col" class="py-2 pr-3 font-medium">Beitrag in €</th>
            <th scope="col" class="py-2 pr-3 font-medium">Turnus</th>
            <th scope="col" class="py-2 text-right font-medium">Pro Jahr</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach (Mitglieder::ARTEN as $art => $name):
              $jahr = '';
              if ($w[$art]['beitrag'] !== '') {
                  try {
                      $jahr = Geld::format(Mitglieder::jahresbeitrag(['beitrag' => Geld::parse($w[$art]['beitrag']), 'turnus' => $w[$art]['turnus']]), true);
                  } catch (EingabeFehler) {
                      $jahr = '–';
                  }
              }
              ?>
            <tr class="border-b border-linie last:border-0">
              <th scope="row" class="py-2.5 pr-3 text-left font-medium text-tinte">
                <label for="b-<?= e($art) ?>"><?= e($name) ?></label>
                <span class="block text-xs font-normal text-leise"><?= (int)$jeArt[$art] ?> <?= (int)$jeArt[$art] === 1 ? 'Mitglied' : 'Mitglieder' ?></span>
              </th>
              <td class="py-2.5 pr-3"><input class="input max-w-36" id="b-<?= e($art) ?>" name="beitrag[<?= e($art) ?>]" inputmode="decimal" placeholder="kein Standard" value="<?= e($w[$art]['beitrag']) ?>"></td>
              <td class="py-2.5 pr-3"><label class="sr-only" for="t-<?= e($art) ?>">Turnus <?= e($name) ?></label><select class="select max-w-44" id="t-<?= e($art) ?>" name="turnus[<?= e($art) ?>]"><?= optionen($turnusse, $w[$art]['turnus']) ?></select></td>
              <td class="py-2.5 text-right tabular-nums text-leise"><?= e($jahr) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="hilfe">Beispiel: 5,00 € monatlich ergibt 60,00 € pro Jahr. Für beitragsfreie Arten (etwa Ehrenmitglieder) 0,00 eintragen.</p>
  </div>
  <div class="flex justify-end gap-2 border-t border-linie px-5 py-4">
    <a class="btn btn-rand" href="<?= e(url('mitglieder/index.php')) ?>">Zu den Mitgliedern</a>
    <button class="btn btn-primaer">Beiträge speichern</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
