<?php
declare(strict_types=1);
require __DIR__ . '/_einstellungen.php';

// Eigenes Firmenpostfach: immer das des angemeldeten Benutzers, nie eine ID aus dem Formular.
$bp = new BenutzerPostfach(db(), $ich['org_id']);
$server = $bp->server();
$mitAssistent = AgentBausteine::eingeschaltet($ich['org'], 'mail');

if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['profilbild_hochladen'])) {
            Profilbild::hochladen(db(), $ich['org_id'], $ich['benutzer_id'], $_FILES['profilbild'] ?? null);
            flash('Dein Profilbild wurde gespeichert.');
        } elseif (isset($_POST['profilbild_entfernen'])) {
            Profilbild::entfernen(db(), $ich['org_id'], $ich['benutzer_id']);
            flash('Dein Profilbild wurde entfernt.');
        } elseif (isset($_POST['unterschrift_hochladen'])) {
            Unterschrift::hochladen(db(), $ich['org_id'], $ich['benutzer_id'], $_FILES['unterschrift'] ?? null);
            flash('Deine Unterschrift wurde gespeichert.');
        } elseif (isset($_POST['unterschrift_entfernen'])) {
            Unterschrift::entfernen(db(), $ich['org_id'], $ich['benutzer_id']);
            flash('Deine Unterschrift wurde entfernt.');
        } elseif (isset($_POST['postfach_speichern'])) {
            $hinweis = $bp->speichern($ich['benutzer_id'], $_POST);
            flash(trim('Dein Firmenpostfach ist gespeichert. ' . $hinweis));
        } elseif (isset($_POST['postfach_loeschen'])) {
            $bp->entfernen($ich['benutzer_id']);
            flash('Das Passwort deines Postfachs ist gelöscht.');
        } else {
            (new Benutzer(db(), $ich['org_id']))->passwortAendern($ich['benutzer_id'], (string)($_POST['alt'] ?? ''), (string)($_POST['neu'] ?? ''), (string)($_POST['neu2'] ?? ''));
            session_regenerate_id(true);
            flash('Dein Passwort wurde geändert.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('einstellungen/index.php');
}

$titel = 'Einstellungen';
$unter = 'profil';
require __DIR__ . '/../includes/kopf.php';
$b = $ich['benutzer'];
$postfach = null;
$angaben = $bp->angaben($ich['benutzer_id']);
if ($server !== null) {
    foreach ($bp->uebersicht() as $z) {
        if ($z['id'] === $ich['benutzer_id']) {
            $postfach = $z;
        }
    }
}
?>
<div class="grid max-w-4xl gap-6 md:grid-cols-2">
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Mein Profil</h2><a class="text-sm underline underline-offset-4" href="<?= e(url('einstellungen/mail-design.php')) ?>">Meine E-Mail-Signatur</a></div>
    <form method="post" enctype="multipart/form-data" class="flex flex-wrap items-center gap-4 border-b border-linie px-5 py-4"><?= csrfFeld() ?>
      <input type="hidden" name="MAX_FILE_SIZE" value="<?= Profilbild::MAX_BYTES ?>">
      <?= profilbildHtml($b, 'size-20 bg-primaer text-2xl text-primaer-text ring-4 ring-linie') ?>
      <div class="min-w-0 flex-1 space-y-2">
        <label class="label mb-0" for="profilbild">Profilbild</label>
        <input id="profilbild" name="profilbild" type="file" accept="image/png,image/jpeg,image/webp" required
          class="input">
        <p class="hilfe mt-0">PNG, JPG oder WebP bis 2 MB. Wird rund angezeigt; Standort- und Kameradaten werden entfernt, das Bild wird verschlüsselt gespeichert.</p>
        <div class="flex flex-wrap gap-2">
          <button name="profilbild_hochladen" value="1" class="btn btn-primaer btn-klein">Hochladen</button>
          <?php if (!empty($b['profilbild'])): ?><button name="profilbild_entfernen" value="1" class="btn btn-rand btn-klein" formnovalidate>Entfernen</button><?php endif; ?>
        </div>
      </div>
    </form>
    <?php $unterschrift = Unterschrift::inhalt(db(), $ich['org_id'], $ich['benutzer_id']); ?>
    <form method="post" enctype="multipart/form-data" class="space-y-2 border-b border-linie px-5 py-4"><?= csrfFeld() ?>
      <label class="label mb-0" for="unterschrift">Unterschrift für Geschäftsbriefe</label>
      <?php if ($unterschrift !== null): ?><img class="max-h-20 max-w-full rounded-md border border-linie bg-white p-2" alt="Deine hinterlegte Unterschrift" src="data:image/<?= str_starts_with($unterschrift, "\x89PNG") ? 'png' : 'jpeg' ?>;base64,<?= base64_encode($unterschrift) ?>"><?php endif; ?>
      <input id="unterschrift" name="unterschrift" type="file" accept="image/png,image/jpeg" required class="input h-auto py-2">
      <p class="hilfe mt-0">PNG oder JPG bis 1 MB und 2000 × 800 Pixel. Sie erscheint nur in Briefen, die du selbst erzeugst.</p>
      <div class="flex flex-wrap gap-2">
        <button name="unterschrift_hochladen" value="1" class="btn btn-primaer btn-klein">Hochladen</button>
        <?php if ($unterschrift !== null): ?><button name="unterschrift_entfernen" value="1" class="btn btn-rand btn-klein" formnovalidate>Entfernen</button><?php endif; ?>
      </div>
    </form>
    <dl class="divide-y divide-linie text-sm">
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Name</dt><dd><?= e($b['name']) ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Benutzername</dt><dd><?= e($b['benutzername']) ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">E-Mail</dt><dd><?= e($b['email']) ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Rolle</dt><dd><?= $b['rolle'] === 'admin' ? 'Administrator' : 'Mitglied' ?></dd></div>
      <div class="flex justify-between px-5 py-3"><dt class="text-leise">Organisation</dt><dd><?= e($ich['org']['name']) ?></dd></div>
    </dl>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Passwort ändern</h2></div>
    <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
      <input type="text" name="benutzername" value="<?= e($b['benutzername']) ?>" autocomplete="username" class="hidden" aria-hidden="true" tabindex="-1">
      <div><label class="label" for="alt">Bisheriges Passwort</label><?= passwortFeld('alt', 'alt', 'current-password', 'required') ?></div>
      <div><label class="label" for="neu">Neues Passwort</label><?= passwortFeld('neu', 'neu', 'new-password', 'minlength="' . Benutzer::MIN_PASSWORT . '" required') ?><p class="hilfe">Mindestens <?= Benutzer::MIN_PASSWORT ?> Zeichen, mit Ziffer oder Sonderzeichen.</p></div>
      <div><label class="label" for="neu2">Neues Passwort wiederholen</label><?= passwortFeld('neu2', 'neu2', 'new-password', 'required') ?></div>
      <button class="btn btn-primaer">Passwort ändern</button>
    </form>
  </section>
  <?php if ($postfach !== null): ?>
  <section class="karte md:col-span-2" id="postfach">
    <div class="karte-kopf"><h2 class="karte-titel">Mein Firmenpostfach</h2><?= $postfach['eingerichtet'] ? '<span class="badge badge-plus">eingerichtet</span>' : '<span class="badge badge-warn">nicht eingerichtet</span>' ?></div>
    <?php if ($postfach['adresse'] === '' || $postfach['doppelt']): ?>
      <p class="karte-inhalt text-sm text-leise">Deine Postfachadresse steht noch nicht fest. Bitte deinen Administrator, sie unter Einstellungen → „Benutzer-Postfächer“ einzutragen.</p>
    <?php else: ?>
    <form method="post" class="karte-inhalt grid gap-4 sm:grid-cols-2"><?= csrfFeld() ?>
      <p class="text-sm sm:col-span-2"><span class="text-leise">Adresse:</span> <strong><?= e($postfach['adresse']) ?></strong></p>
      <input type="text" value="<?= e($postfach['adresse']) ?>" autocomplete="username" class="hidden" aria-hidden="true" tabindex="-1" readonly>
      <div class="sm:col-span-2"><label class="label" for="pf-passwort">Passwort deines Postfachs</label><?= passwortFeld('pf-passwort', 'passwort', 'new-password', $postfach['eingerichtet'] ? 'placeholder="leer lassen = unverändert"' : 'required') ?>
        <?php if ($server['imap_host'] === 'imap.gmail.com'): ?><p class="hilfe">Bei Google Workspace braucht ihr hier ein App-Passwort, nicht euer Anmeldepasswort.</p><?php endif; ?></div>
      <div><label class="label" for="pf-funktion">Funktion (für die Signatur)</label><input class="input" id="pf-funktion" name="funktion" value="<?= e($angaben['funktion']) ?>" maxlength="100"></div>
      <div><label class="label" for="pf-telefon">Telefon (für die Signatur)</label><input class="input" id="pf-telefon" name="telefon" value="<?= e($angaben['telefon']) ?>" maxlength="50"></div>
      <p class="text-sm text-leise sm:col-span-2">Mit diesem Postfach liest und schreibst du unter „Kommunikation“.<?php if ($mitAssistent): ?> Auch der KI-Assistent darf darin für dich suchen und lesen. Gelesene Inhalte gehen an das KI-Modell eurer Organisation. Senden und Papierkorb nur nach deiner Freigabe.<?php endif; ?></p>
      <div class="flex flex-wrap justify-between gap-2 sm:col-span-2">
        <button name="postfach_speichern" value="1" class="btn btn-primaer">Speichern und prüfen</button>
        <?php if ($postfach['eingerichtet']): ?><button name="postfach_loeschen" value="1" class="btn btn-gefahr" formnovalidate data-bestaetigen="Passwort des Postfachs löschen? Danach kann die Suite nicht mehr in deinem Namen lesen oder senden.">Angaben löschen</button><?php endif; ?>
      </div>
    </form>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</div>
<?php $zusatzSkripte = ['js/passwort-auge.js']; require __DIR__ . '/../includes/fuss.php';
