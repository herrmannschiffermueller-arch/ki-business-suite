<?php
// „Passwort ändern?“ von der Anmeldeseite: neues, zufälliges Passwort per E-Mail anfordern (PasswortNeu).
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/eingang.php';

if ((new Auth(db()))->aktuell() !== null) {
    umleiten('einstellungen/index.php');
}

// Von der Download-Seite des Datenexports (export-abholen.php) aus geöffnet: danach hierher statt zur Anmeldung.
$vonDownload = ($_GET['von'] ?? '') === 'download';
$fehler = '';
$benutzername = '';
$kennung = '';
if (istPost()) {
    csrfPruefen();
    $benutzername = trim((string)($_POST['benutzername'] ?? ''));
    $kennung = trim((string)($_POST['kennung'] ?? ''));
    try {
        Captcha::pruefen(db(), $_POST);
        try {
            (new PasswortNeu(db()))->anfordern($kennung, $benutzername, klientIp(), absoluteUrl('anmelden.php'));
        } catch (EingabeFehler $ex) {
            throw $ex;
        } catch (Throwable $ex) {
            // Versandfehler nicht verraten (gleiche Rückmeldung), aber protokollieren.
            error_log('[KBS] Neues Passwort nicht gesendet: ' . $ex->getMessage());
            @file_put_contents(KBS_WURZEL . '/daten/fehler.log', date('c') . ' Neues Passwort nicht gesendet: ' . $ex->getMessage() . "\n", FILE_APPEND);
        }
        if ($vonDownload) {
            flash('Wenn Organisations-ID und Benutzername stimmen, ist ein neues Passwort an die hinterlegte E-Mail-Adresse unterwegs. '
                . 'Gib es auf der Download-Seite ein; dein bisheriges Passwort gilt weiter, bis du damit herunterlädst.');
            umleiten('passwort-neu.php', ['von' => 'download']);
        }
        flash(PasswortNeu::RUECKMELDUNG);
        umleiten('anmelden.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

eingangKopf('Passwort ändern', 'hanse', 'bg-papier', suiteCss());
?>
<main class="flex min-h-screen items-center justify-center px-4 py-12 sm:px-8">
  <div class="w-full max-w-sm">
    <a href="<?= e(url('anmelden.php')) ?>" class="mx-auto mb-8 block w-56 sm:w-64"><img src="<?= e(asset('img/kbs-logo.webp')) ?>" width="456" height="327" alt="KI Business Suite – zur Anmeldung" class="h-auto w-full"></a>

    <h1 class="text-[1.9rem] font-semibold">Passwort ändern</h1>
    <p class="mt-2 text-sm leading-relaxed text-leise">Gib deine Organisations-ID und deinen Benutzernamen ein. Wir schicken dir ein neues Passwort mit <?= PasswortNeu::LAENGE ?> Zeichen an die E-Mail-Adresse, die in deinem Profil hinterlegt ist. Dein bisheriges Passwort gilt weiter, bis du dich mit dem neuen anmeldest.</p>

    <?php foreach ($vonDownload ? flashHolen() : [] as $f): ?>
      <div class="hinweis hinweis-ok mt-6" role="status"><?= e($f['text']) ?></div>
    <?php endforeach; ?>
    <?php if ($fehler !== ''): ?>
      <div class="hinweis hinweis-fehler mt-6" role="alert"><?= e($fehler) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('passwort-neu.php', $vonDownload ? ['von' => 'download'] : [])) ?>" class="mt-6 space-y-5" data-mit-captcha>
      <?= csrfFeld() ?>
      <div>
        <label class="label" for="kennung">Organisations-ID</label>
        <input class="input uppercase placeholder:normal-case" id="kennung" name="kennung" value="<?= e($kennung) ?>" placeholder="KBS-123456" maxlength="14" autocomplete="organization" autocapitalize="characters" spellcheck="false" aria-describedby="kennung-hilfe" required autofocus>
        <p class="hilfe" id="kennung-hilfe">Steht in der E-Mail zur Registrierung, z. B. KBS-123456.</p>
      </div>
      <div>
        <label class="label" for="benutzername">Benutzername</label>
        <input class="input" id="benutzername" name="benutzername" value="<?= e($benutzername) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required>
      </div>
      <?= captchaFeld() ?>
      <button type="submit" class="btn btn-primaer btn-gross w-full">Neues Passwort zusenden</button>
    </form>

    <p class="mt-8 border-t border-linie pt-6 text-sm text-leise">
      <?php if ($vonDownload): ?>
        Zurück zum Download: Die Download-Seite ist im vorigen Fenster noch geöffnet – sonst öffne den Link aus der E-Mail noch einmal.
      <?php else: ?>
        Passwort wieder eingefallen? <a class="font-medium text-akzent-lesbar underline" href="<?= e(url('anmelden.php')) ?>">Zur Anmeldung</a>
      <?php endif; ?>
    </p>
  </div>
</main>
<?php eingangFuss(['js/captcha.js']);
