<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht('euer');

$euer = new Euer(db(), $orgId);
if (istPost()) {
    csrfPruefen();
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'konto':
                $id = (int)($_POST['id'] ?? 0);
                $euer->kontoSpeichern($id > 0 ? $id : null, (string)$_POST['name'], (string)$_POST['art'], (string)($_POST['anfangsbestand'] ?? ''), !empty($_POST['aktiv']));
                flash('Konto gespeichert.');
                break;
            case 'kategorie':
                $euer->kategorieAnlegen((string)$_POST['name'], (string)$_POST['typ'], (string)($_POST['konto'] ?? ''));
                flash('Kategorie angelegt.');
                break;
            case 'kategorie_aktiv':
                $euer->kategorieAktiv((int)$_POST['id'], !empty($_POST['aktiv']));
                flash(!empty($_POST['aktiv']) ? 'Kategorie wieder aktiv.' : 'Kategorie ausgeblendet.');
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('fibu/stammdaten.php');
}

$titel = 'Konten und Kategorien';
$unter = 'stammdaten';
require __DIR__ . '/../includes/kopf.php';
?>
<div class="grid gap-6 xl:grid-cols-2">
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Bank- und Kassenkonten</h2></div>
    <div class="divide-y divide-linie">
      <?php foreach ($euer->konten() as $k): ?>
        <form method="post" class="grid items-end gap-3 px-5 py-4 sm:grid-cols-[1fr_7rem_8rem_auto]">
          <?= csrfFeld() ?><input type="hidden" name="aktion" value="konto"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>">
          <div><label class="label text-xs">Name</label><input class="input" name="name" value="<?= e($k['name']) ?>" required></div>
          <div><label class="label text-xs">Art</label><select class="select" name="art"><?= optionen(['bank' => 'Bank', 'kasse' => 'Kasse'], $k['art']) ?></select></div>
          <div><label class="label text-xs">Anfangsbestand</label><input class="input zahl" name="anfangsbestand" value="<?= e(Geld::format(Geld::ausDb($k['anfangsbestand']))) ?>"></div>
          <div class="flex items-center gap-3">
            <label class="flex items-center gap-1.5 text-xs text-leise"><input type="checkbox" name="aktiv" value="1" <?= $k['aktiv'] ? 'checked' : '' ?>> aktiv</label>
            <button class="btn btn-rand btn-klein">Speichern</button>
          </div>
          <p class="text-xs text-leise sm:col-span-4">Saldo heute: <span class="font-medium text-tinte"><?= geld($k['saldo_cent']) ?></span></p>
        </form>
      <?php endforeach; ?>
      <form method="post" class="grid items-end gap-3 bg-papier/50 px-5 py-4 sm:grid-cols-[1fr_7rem_8rem_auto]">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="konto"><input type="hidden" name="aktiv" value="1">
        <div><label class="label text-xs" for="neu-konto">Neues Konto</label><input class="input" id="neu-konto" name="name" required placeholder="z. B. Tagesgeld"></div>
        <div><label class="label text-xs">Art</label><select class="select" name="art"><?= optionen(['bank' => 'Bank', 'kasse' => 'Kasse'], 'bank') ?></select></div>
        <div><label class="label text-xs">Anfangsbestand</label><input class="input zahl" name="anfangsbestand" placeholder="0,00"></div>
        <button class="btn btn-primaer btn-klein">Anlegen</button>
      </form>
    </div>
  </section>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Kategorien</h2><span class="text-xs text-leise">Sachkonten nach <?= e(Kontenrahmen::name($kontenrahmen)) ?></span></div>
    <div class="karte-inhalt">
      <form method="post" class="mb-5 flex flex-wrap items-end gap-3">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="kategorie">
        <div class="min-w-48 flex-1"><label class="label text-xs" for="neu-kat">Neue Kategorie</label><input class="input" id="neu-kat" name="name" required></div>
        <div><label class="label text-xs">Art</label><select class="select w-36" name="typ"><?= optionen(['ausgabe' => 'Ausgabe', 'einnahme' => 'Einnahme'], 'ausgabe') ?></select></div>
        <div><label class="label text-xs" for="neu-konto">Sachkonto (optional)</label><input class="input w-28" id="neu-konto" name="konto" inputmode="numeric" pattern="[0-9]{4,5}" maxlength="5" placeholder="<?= e(Kontenrahmen::konto($kontenrahmen, 'erloese19')) ?>"></div>
        <button class="btn btn-primaer btn-klein">Anlegen</button>
      </form>
      <?php foreach (['einnahme' => 'Einnahmen', 'ausgabe' => 'Ausgaben'] as $typ => $name): ?>
        <h3 class="mb-2 mt-4 font-text text-sm font-semibold text-leise"><?= $name ?></h3>
        <ul class="flex flex-wrap gap-2">
          <?php foreach ($euer->kategorien($typ) as $k): ?>
            <li>
              <form method="post" class="inline-flex items-center gap-1 rounded-full border border-linie bg-flaeche py-0.5 pl-3 pr-1 text-sm <?= $k['aktiv'] ? '' : 'opacity-50' ?>">
                <?= csrfFeld() ?><input type="hidden" name="aktion" value="kategorie_aktiv"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><input type="hidden" name="aktiv" value="<?= $k['aktiv'] ? '' : '1' ?>">
                <?php if (!empty($k['konto'])): ?><span class="font-mono text-xs text-leise"><?= e($k['konto']) ?></span><?php endif; ?><?= e($k['name']) ?>
                <button class="grid size-6 cursor-pointer place-items-center rounded-full text-leise hover:bg-papier" title="<?= $k['aktiv'] ? 'Ausblenden' : 'Wieder anzeigen' ?>" aria-label="<?= e(($k['aktiv'] ? 'Ausblenden: ' : 'Wieder anzeigen: ') . $k['name']) ?>"><?= $k['aktiv'] ? '×' : '+' ?></button>
              </form>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endforeach; ?>
    </div>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
