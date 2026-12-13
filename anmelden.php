<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/eingang.php';
require __DIR__ . '/includes/anmelde-bot.php';

if ((new Auth(db()))->aktuell() !== null) {
    umleiten('index.php');
}
if ((new Auth(db()))->plattformAdmin() !== null) {
    umleiten('plattform/index.php');
}

$fehler = '';
$benutzername = '';
$kennung = '';
if (istPost()) {
    csrfPruefen();
    $benutzername = trim((string)($_POST['benutzername'] ?? ''));
    $kennung = trim((string)($_POST['kennung'] ?? ''));
    try {
        Captcha::pruefen(db(), $_POST);
        $b = (new Auth(db()))->pruefen($benutzername, (string)($_POST['passwort'] ?? ''), klientIp(), null, $kennung);
        Auth::sitzungStarten($b);
        if (empty($b['plattform_admin'])) {
            BekannteGeraete::setzen((int)$b['org_id'], (int)$b['id']); // ab jetzt zeigt dieses Gerät die Benutzerliste
        }
        if (!empty($b['passwort_wechseln']) && empty($b['plattform_admin'])) {
            umleiten('passwort-festlegen.php'); // Erstpasswort aus der Willkommensmail: zuerst ein eigenes Passwort
        }
        flash('Willkommen zurück, ' . $b['name'] . '.' . (!empty($b['mit_neuem_passwort'])
            ? ' Du hast dich mit dem neuen Passwort aus der E-Mail angemeldet – wähle am besten gleich unter Einstellungen → Mein Profil ein eigenes.' : ''));
        // Plattform-Administratoren landen direkt in der Plattform-Verwaltung.
        umleiten(empty($b['plattform_admin']) ? 'index.php' : 'plattform/index.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

eingangKopf('Anmelden', 'hanse', '', suiteCss());
?>
<div class="grid min-h-screen lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
  <section class="relative hidden overflow-hidden text-white lg:flex lg:flex-col lg:justify-between lg:p-14" style="background:linear-gradient(155deg,#081133 0%,#0c184b 52%,#26236f 100%)">
    <!-- Lichtflecken in den Logofarben (Cyan, Blau, Violett) -->
    <div class="pointer-events-none absolute inset-0" aria-hidden="true" style="background:radial-gradient(38rem 26rem at 88% 8%,rgba(76,181,224,.22),transparent 70%),radial-gradient(30rem 24rem at 100% 100%,rgba(131,106,220,.35),transparent 70%),radial-gradient(26rem 20rem at 0% 70%,rgba(8,94,198,.30),transparent 70%)"></div>
    <img src="<?= e(asset('img/kbs-zeichen.webp')) ?>" width="228" height="251" alt="" class="pointer-events-none absolute -right-16 top-1/2 w-[26rem] max-w-none -translate-y-1/2 opacity-[0.09]" aria-hidden="true">

    <div class="relative">
      <div class="flex items-center gap-3">
        <img src="<?= e(asset('img/kbs-zeichen.webp')) ?>" width="228" height="251" alt="" class="h-11 w-auto">
        <span class="text-lg font-bold tracking-tight"><span style="background:linear-gradient(90deg,#3fd4f0,#4f8dff);-webkit-background-clip:text;background-clip:text;color:transparent">KI</span> Business Suite</span>
      </div>
      </div>
    <div class="relative max-w-xl">
      <p class="text-xs font-semibold uppercase tracking-[0.18em] text-[#8fc8ee]">Intelligente und automatisierte Lösungen für Unternehmen</p>
      <p class="mt-4 text-[2.6rem] leading-[1.1] font-bold tracking-tight">Alle wichtigen Anwendungen an einem zentralen Ort.</p>
      <p class="mt-6 max-w-md text-[15px] leading-relaxed text-white/80">Jede Organisation arbeitet in ihrem eigenen, getrennten Bereich, in ihren eigenen Farben und mit einem KI-Assistenten, der die eigenen Zahlen kennt.</p>
      <p class="mt-5 flex max-w-md items-start gap-2.5 text-[14px] leading-relaxed text-white/80">
        <svg class="mt-0.5 size-[18px] shrink-0 text-[#5ab0ff]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/></svg>
        <span>Alle Daten liegen hochgradig verschlüsselt in der Datenbank – mit AES-256 und einem eigenen Schlüssel für jede Organisation.</span>
      </p>
      <p class="mt-3 flex max-w-md items-start gap-2.5 text-[14px] leading-relaxed text-white/80">
        <svg class="mt-0.5 size-[18px] shrink-0 text-[#5ab0ff]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 4.5 6v5.5c0 4.6 3.2 8.4 7.5 9.5 4.3-1.1 7.5-4.9 7.5-9.5V6z"/><path d="m8.8 12.2 2.2 2.2 4.3-4.4"/></svg>
        <span>Datenschutz nach DSGVO: keine Tracking-Cookies, keine Werbung, keine Google-Dienste. Der KI-Assistent ist optional und arbeitet mit Modellen, die in der EU betrieben werden.</span>
      </p>
      <p class="mt-3 flex max-w-md items-start gap-2.5 text-[14px] leading-relaxed text-white/80">
        <svg class="mt-0.5 size-[18px] shrink-0 text-[#5ab0ff]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.5 19H7a4.5 4.5 0 1 1 1.1-8.86A6 6 0 0 1 19.6 11.6 3.75 3.75 0 0 1 17.5 19z"/></svg>
        <span>Software-as-a-Service (SaaS) Konzept, modular aufgebaut, einzeln lizenzierbar, hochgradig skalierbar und Betrieb in einem deutschen Rechenzentrum.</span>
      </p>
      <p class="mt-3 flex max-w-md items-start gap-2.5 text-[14px] leading-relaxed text-white/80">
        <svg class="mt-0.5 size-[18px] shrink-0 text-[#5ab0ff]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M13 3 5 13.5h6L10 21l8-10.5h-6z"/></svg>
        <span>Eigene Workflows für alle Arten von Automatisierungen: häufig anfallende Aufgaben einmal anlegen und so Zeit für Wichtigeres gewinnen.</span>
      </p>
      <p class="mt-3 flex max-w-md items-start gap-2.5 text-[14px] leading-relaxed text-white/80">
        <svg class="mt-0.5 size-[18px] shrink-0 text-[#5ab0ff]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m8 7-5 5 5 5"/><path d="m16 7 5 5-5 5"/></svg>
        <span>Open Source Software und Code und Dokumentation auf GitHub unter <a href="https://github.com/herrmannschiffermueller-arch/ki-business-suite" target="_blank" rel="noopener noreferrer" class="text-[#8fc8ee]" style="text-decoration:underline;overflow-wrap:anywhere">https://github.com/herrmannschiffermueller-arch/ki-business-suite</a> verfügbar. Support und Weiterentwicklung durch den Entwickler der KI Suite.</span>
      </p>
    </div>
    <dl class="relative grid max-w-xl grid-cols-3 gap-6 pt-6 text-sm">
      <div class="absolute inset-x-0 top-0 h-px" style="background:linear-gradient(90deg,#19c6e8,#2563eb 45%,#8b5cf6)"></div>
      <div><dt class="text-white/60">FIBU</dt><dd class="mt-1">Buchführung mit EÜR, Archiv, Bilanz und GuV</dd></div>
      <div><dt class="text-white/60">Vertrieb</dt><dd class="mt-1">Kontakte, CRM, Rechnungen</dd></div>
      <div><dt class="text-white/60">Arbeit</dt><dd class="mt-1">Projekte, Marketing, Personal und KI-Assistent</dd></div>
    </dl>
  </section>

  <section class="flex items-center justify-center px-4 py-12 sm:px-8">
    <div class="w-full max-w-sm">
      <img src="<?= e(asset('img/kbs-logo.webp')) ?>" width="456" height="327" alt="KI Business Suite – Intelligente und automatisierte Lösungen für Unternehmen" class="mx-auto mb-8 h-auto w-56 sm:w-64">

      <h1 class="text-[1.9rem] font-semibold">Anmelden</h1>
      <p class="mt-2 text-sm text-leise">Mit der Organisations-ID aus der Registrierungsmail und deinem Benutzernamen.</p>

      <?php foreach (flashHolen() as $f): ?>
        <div class="hinweis hinweis-ok mt-6" role="status"><?= e($f['text']) ?></div>
      <?php endforeach; ?>
      <?php if ($fehler !== ''): ?>
        <div class="hinweis hinweis-fehler mt-6" role="alert"><?= e($fehler) ?></div>
      <?php endif; ?>

      <form method="post" class="mt-6 space-y-5" data-mit-captcha>
        <?= csrfFeld() ?>
        <div>
          <label class="label" for="kennung">Organisations-ID</label>
          <input class="input uppercase placeholder:normal-case" id="kennung" name="kennung" value="<?= e($kennung) ?>" placeholder="KBS-123456" maxlength="14" autocomplete="organization" autocapitalize="characters" spellcheck="false" aria-describedby="kennung-hilfe" data-benutzer-quelle="<?= e(url('anmelde-benutzer.php')) ?>" autofocus>
          <p class="hilfe" id="kennung-hilfe">Steht in der E-Mail zur Registrierung, z. B. KBS-123456.</p>
        </div>
        <div>
          <label class="label" for="benutzername">Benutzername</label>
          <select class="select hidden" id="benutzer-auswahl" autocomplete="off"></select>
          <input class="input" id="benutzername" name="benutzername" value="<?= e($benutzername) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required>
        </div>
        <div>
          <label class="label" for="passwort">Passwort</label>
          <?= passwortFeld('passwort', 'passwort', 'current-password', 'required') ?>
          <p class="mt-1.5 text-right text-sm"><a class="font-medium text-akzent-lesbar underline-offset-2 hover:underline" href="<?= e(url('passwort-neu.php')) ?>">Passwort ändern?</a></p>
        </div>
        <?= captchaFeld() ?>
        <button type="submit" class="btn btn-primaer btn-gross w-full">Anmelden</button>
      </form>

      <p class="mt-8 border-t border-linie pt-6 text-sm text-leise">
        Noch kein Zugang? <a class="font-medium text-akzent-lesbar underline" href="<?= e(url('registrieren.php')) ?>">Organisation registrieren</a>
      </p>
    </div>
  </section>
</div>
<?= anmeldeBot() ?>
<?php eingangFuss(['js/captcha.js', 'js/passwort-auge.js', 'js/anmelde-benutzer.js', 'js/assistent-wissen.js', 'js/anmelde-bot.js', 'js/werbespot.js']);
