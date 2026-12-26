<?php
// Nach der ersten Anmeldung mit dem Erstpasswort aus der Willkommensmail: eigenes Passwort festlegen (Pflicht).
// anmeldungPflicht() leitet bis dahin jede Seite hierher um.
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/eingang.php';
$ich = anmeldungPflicht();
if ((int)($ich['benutzer']['passwort_wechseln'] ?? 0) !== 1) {
    umleiten('index.php');
}

$fehler = '';
if (istPost()) {
    csrfPruefen();
    try {
        (new Benutzer(db(), $ich['org_id']))->erstesPasswortSetzen($ich['benutzer_id'], (string)($_POST['neu'] ?? ''), (string)($_POST['neu2'] ?? ''));
        session_regenerate_id(true);
        flash('Dein Passwort ist gespeichert. Willkommen in der KI Business Suite, ' . $ich['benutzer']['name'] . '!');
        umleiten((new Einrichtung(db(), $ich['org_id']))->zielNachAnmeldung($ich['benutzer']));
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

eingangKopf('Eigenes Passwort festlegen', 'hanse', 'bg-papier', suiteCss());
?>
<main class="flex min-h-screen items-center justify-center px-4 py-12 sm:px-8">
  <div class="w-full max-w-sm">
    <img src="<?= e(asset('img/kbs-logo.webp')) ?>" width="456" height="327" alt="KI Business Suite" class="mx-auto mb-8 block h-auto w-56 sm:w-64">

    <h1 class="text-[1.9rem] font-semibold">Eigenes Passwort festlegen</h1>
    <p class="mt-2 text-sm leading-relaxed text-leise">
      Willkommen, <?= e($ich['benutzer']['name']) ?>! Du hast dich mit dem Erstpasswort aus der E-Mail angemeldet.
      Bitte lege jetzt ein eigenes Passwort fest – erst danach geht es weiter in die Suite von „<?= e($ich['org']['name']) ?>“.
    </p>

    <?php if ($fehler !== ''): ?>
      <div class="hinweis hinweis-fehler mt-6" role="alert"><?= e($fehler) ?></div>
    <?php endif; ?>

    <form method="post" class="mt-6 space-y-5">
      <?= csrfFeld() ?>
      <input type="text" name="benutzername" value="<?= e($ich['benutzer']['benutzername']) ?>" autocomplete="username" class="hidden" aria-hidden="true" tabindex="-1">
      <div>
        <label class="label" for="neu">Neues Passwort</label>
        <?= passwortFeld('neu', 'neu', 'new-password', 'minlength="' . Benutzer::MIN_PASSWORT . '" required autofocus aria-describedby="neu-hilfe"') ?>
        <p class="hilfe" id="neu-hilfe">Mindestens <?= Benutzer::MIN_PASSWORT ?> Zeichen, mit Ziffer oder Sonderzeichen – nicht das Erstpasswort.</p>
      </div>
      <div>
        <label class="label" for="neu2">Neues Passwort wiederholen</label>
        <?= passwortFeld('neu2', 'neu2', 'new-password', 'required') ?>
      </div>
      <button type="submit" class="btn btn-primaer btn-gross w-full">Passwort speichern und weiter</button>
    </form>

    <form method="post" action="<?= e(url('abmelden.php')) ?>" class="mt-8 border-t border-linie pt-6 text-sm text-leise">
      <?= csrfFeld() ?>Nicht du? <button type="submit" class="font-medium text-akzent-lesbar underline">Abmelden</button>
    </form>
  </div>
</main>
<?php eingangFuss(['js/passwort-auge.js']);
