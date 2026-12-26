<?php
declare(strict_types=1);
// App „Wissensdatenbank“: Kategorien anlegen, umbenennen, Sichtbarkeit ändern, löschen (nur Administratoren).
require __DIR__ . '/_wissen.php';
adminPflicht();

if (istPost()) {
    csrfPruefen();
    try {
        $aktion = $_POST['aktion'] ?? '';
        if ($aktion === 'speichern') {
            $kid = (int)($_POST['id'] ?? 0);
            $wissen->kategorieSpeichern($kid > 0 ? $kid : null, (string)($_POST['name'] ?? ''), (string)($_POST['sichtbarkeit'] ?? 'alle'), (string)($_POST['sichtbar_app'] ?? ''));
            flash($kid > 0 ? 'Die Kategorie ist gespeichert. Die Sichtbarkeit gilt sofort auch für die Artikel darin.' : 'Die Kategorie ist angelegt.');
        } elseif ($aktion === 'loeschen') {
            $wissen->kategorieLoeschen((int)($_POST['id'] ?? 0));
            flash('Die Kategorie ist gelöscht.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('wissen/kategorien.php');
}
$kategorien = $wissen->kategorien();
$sichtbarkeiten = ['alle' => 'Alle Mitglieder', 'admin' => 'Nur Administratoren', 'app' => 'Nutzer einer App'];
$appListe = ['' => '– App wählen –'];
foreach (Apps::freigeschaltet($ich['org']) as $schluessel) {
    if ($schluessel !== 'wissen') {
        $appListe[$schluessel] = Apps::SCHALTBAR[$schluessel][0];
    }
}

$titel = 'Kategorien';
$unter = 'kategorien';
require __DIR__ . '/../includes/kopf.php';
?>
<div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_360px]">
  <section class="karte self-start">
    <div class="karte-kopf"><h2 class="karte-titel">Kategorien</h2><span class="badge"><?= count($kategorien) ?></span></div>
    <?php if ($kategorien === []): ?>
      <div class="p-5"><div class="leer">Noch keine Kategorie. Lege rechts die erste an, zum Beispiel „Prozesse“ oder „IT-Hilfe“.</div></div>
    <?php else: ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Name</th><th>Sichtbar für</th><th>Artikel</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($kategorien as $k): ?>
          <tr>
            <td colspan="3">
              <form method="post" class="flex flex-wrap items-center gap-3"><?= csrfFeld() ?><input type="hidden" name="aktion" value="speichern"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>">
                <input class="input min-w-40 flex-1" name="name" value="<?= e($k['name']) ?>" maxlength="80" required aria-label="Name">
                <select class="select w-44" name="sichtbarkeit" aria-label="Sichtbar für"><?= optionen($sichtbarkeiten, $k['sichtbarkeit']) ?></select>
                <select class="select w-44" name="sichtbar_app" aria-label="App (bei „Nutzer einer App“)"><?= optionen($appListe, (string)($k['sichtbar_app'] ?? '')) ?></select>
                <span class="w-12 text-right tabular-nums"><?= $k['anzahl'] ?></span>
                <button class="btn btn-rand btn-klein">Speichern</button>
              </form>
            </td>
            <td class="text-right">
              <?php if ($k['anzahl'] === 0): ?>
                <form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="aktion" value="loeschen"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>">
                  <button class="btn btn-gefahr btn-klein" data-bestaetigen="Kategorie löschen?">Löschen</button></form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>

  <section class="karte self-start">
    <div class="karte-kopf"><h2 class="karte-titel">Neue Kategorie</h2></div>
    <form method="post" class="karte-inhalt grid gap-4"><?= csrfFeld() ?><input type="hidden" name="aktion" value="speichern">
      <div><label class="label" for="name">Name</label><input class="input" id="name" name="name" maxlength="80" required></div>
      <div><label class="label" for="sichtbarkeit">Sichtbar für</label>
        <select class="select" id="sichtbarkeit" name="sichtbarkeit"><?= optionen($sichtbarkeiten, 'alle') ?></select>
        <p class="hilfe">Artikel in Kategorien „nur Administratoren“ sehen und finden Mitglieder nie – auch nicht über Suche, Link, Download oder den KI-Assistenten. Bei „Nutzer einer App“ sehen sie nur Mitglieder, die diese App nutzen dürfen (zum Beispiel Personal); der KI-Assistent bekommt auch daraus nichts.</p></div>
      <div><label class="label" for="sichtbar_app">App</label>
        <select class="select" id="sichtbar_app" name="sichtbar_app"><?= optionen($appListe, '') ?></select>
        <p class="hilfe">Nur nötig bei „Nutzer einer App“.</p></div>
      <div><button class="btn btn-primaer">Anlegen</button></div>
    </form>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
