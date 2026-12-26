<?php
declare(strict_types=1);
// Support: Telefonnummer und Formular für alle angemeldeten Benutzer und die Plattform-Administratoren (Support).
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/eingang.php';

$auth = new Auth(db());
$benutzer = $auth->aktuell();
$plattformAdmin = $benutzer === null ? $auth->plattformAdmin() : null;
if ($benutzer === null && $plattformAdmin === null) {
    umleiten('anmelden.php');
}
if ($benutzer !== null) {
    $ich = anmeldungPflicht();
    $absender = ['name' => (string)$ich['benutzer']['name'], 'email' => (string)$ich['benutzer']['email'],
        'rolle' => $ich['benutzer']['rolle'] === 'admin' ? 'Administrator' : 'Mitglied',
        'organisation' => (string)$ich['org']['name'], 'kennung' => (string)$ich['org']['kennung']];
} else {
    $absender = ['name' => (string)$plattformAdmin['name'], 'email' => '', 'rolle' => 'Plattform-Administrator', 'organisation' => '', 'kennung' => ''];
}

$w = ['thema' => 'frage', 'betreff' => '', 'nachricht' => '', 'rueckruf' => '', 'telefon' => '', 'email' => $absender['email']];
$fehler = '';
if (istPost()) {
    csrfPruefen();
    foreach ($w as $k => $_) {
        $w[$k] = trim((string)($_POST[$k] ?? ''));
    }
    try {
        if (!filter_var($w['email'], FILTER_VALIDATE_EMAIL)) {
            throw new EingabeFehler('Bitte eine gültige E-Mail-Adresse für die Antwort angeben.');
        }
        if (!Support::erlaubt($_SESSION)) {
            throw new EingabeFehler('Du hast in der letzten Stunde schon mehrere Anfragen gesendet. Bitte warte etwas' . (Support::telefon() !== '' ? ' oder ruf uns an: ' . Support::telefon() : '') . '.');
        }
        $nummer = Support::senden(['email' => $w['email']] + $absender, $w);
        Support::erlaubt($_SESSION, true);
        flash('Danke! Deine Anfrage ' . $nummer . ' ist beim Support eingegangen. Eine Bestätigung ist per E-Mail an ' . $w['email'] . ' unterwegs.');
        umleiten('support.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    } catch (Throwable $ex) {
        error_log('[KBS] Support-Anfrage nicht verschickt: ' . $ex->getMessage());
        $fehler = 'Die Anfrage konnte gerade nicht verschickt werden. Bitte ' . (Support::telefon() !== '' ? 'ruf uns an (' . Support::telefon() . ') oder ' : '') . 'schreibe an ' . Support::empfaenger() . '.';
    }
}

$inhalt = function () use ($w, $fehler, $absender): void { ?>
  <?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-5xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
  <div class="grid max-w-5xl gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
    <div class="space-y-6">
      <?php if (Support::telefon() !== ''): ?>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">Anrufen</h2></div>
        <div class="karte-inhalt">
          <a href="tel:<?= e(Support::telefonLink()) ?>" class="flex items-center gap-3 rounded-xl border border-linie bg-flaeche p-4 no-underline hover:border-akzent">
            <span class="grid size-11 shrink-0 place-items-center rounded-full bg-akzent-hauch text-akzent-lesbar" aria-hidden="true">
              <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.5c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>
            </span>
            <span><span class="block text-xs text-leise">Support-Telefon</span><span class="block font-kopf text-xl font-semibold tabular-nums text-tinte"><?= e(Support::telefon()) ?></span></span>
          </a>
          <?php if ($absender['kennung'] !== ''): ?><p class="hilfe mt-3">Bitte halte deine Organisations-ID (<strong class="font-mono"><?= e($absender['kennung']) ?></strong>) bereit.</p><?php endif; ?>
        </div>
      </section>
      <?php endif; ?>
      <section class="karte">
        <div class="karte-kopf"><h2 class="karte-titel">E-Mail</h2></div>
        <div class="karte-inhalt text-sm">
          <a href="mailto:<?= e(Support::empfaenger()) ?>" class="font-medium text-akzent-lesbar underline underline-offset-2"><?= e(Support::empfaenger()) ?></a>
          <p class="hilfe mt-2">Oder einfach das Formular nutzen – dann sind <?= $absender['organisation'] !== '' ? 'Organisation und ' : '' ?>Absender gleich dabei, und du bekommst eine Vorgangsnummer.</p>
        </div>
      </section>
    </div>

    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Nachricht an den Support</h2></div>
      <form method="post" class="karte-inhalt grid gap-4 sm:grid-cols-2">
        <?= csrfFeld() ?>
        <div><label class="label" for="f-thema">Thema</label><select class="select" id="f-thema" name="thema"><?= optionen(Support::THEMEN, $w['thema']) ?></select></div>
        <div><label class="label" for="f-email">Antwort an</label><input class="input" type="email" id="f-email" name="email" value="<?= e($w['email']) ?>" maxlength="190" autocomplete="email" required></div>
        <div class="sm:col-span-2"><label class="label" for="f-betreff">Betreff</label><input class="input" id="f-betreff" name="betreff" value="<?= e($w['betreff']) ?>" maxlength="150" required></div>
        <div class="sm:col-span-2"><label class="label" for="f-nachricht">Dein Anliegen</label>
          <textarea class="textarea min-h-40" id="f-nachricht" name="nachricht" minlength="10" maxlength="5000" required placeholder="Was möchtest du tun, was ist passiert? Bei Fehlern hilft die Seite und die genaue Meldung."><?= e($w['nachricht']) ?></textarea></div>
        <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="checkbox" name="rueckruf" value="1" class="size-4 accent-akzent" data-rueckruf<?= $w['rueckruf'] !== '' ? ' checked' : '' ?>> Bitte ruft mich zurück</label>
        <div class="sm:col-span-2" data-rueckruf-feld<?= $w['rueckruf'] !== '' ? '' : ' hidden' ?>><label class="label" for="f-telefon">Telefon für den Rückruf</label><input class="input max-w-xs" type="tel" id="f-telefon" name="telefon" value="<?= e($w['telefon']) ?>" maxlength="30" autocomplete="tel"></div>
        <p class="hilfe sm:col-span-2">Mitgeschickt werden <?= e($absender['name']) ?> (<?= e($absender['rolle']) ?>)<?= $absender['organisation'] !== '' ? ', ' . e($absender['organisation']) . ' (' . e($absender['kennung']) . '). Fachdaten deiner Organisation werden nicht übertragen.' : '.' ?></p>
        <div class="flex justify-end sm:col-span-2"><button class="btn btn-primaer">Anfrage senden</button></div>
      </form>
    </section>
  </div>
<?php };

if ($benutzer !== null) {
    $titel = 'Support';
    $app = 'support';
    $zusatzSkripte = ['js/support.js'];
    require __DIR__ . '/includes/kopf.php';
    $inhalt();
    require __DIR__ . '/includes/fuss.php';
    return;
}

eingangKopf('Support', 'hanse', 'bg-papier', suiteCss());
echo plattformKopfzeile($plattformAdmin, 'support');
?>
<main class="mx-auto max-w-6xl px-4 pb-20 pt-8 sm:px-6">
  <p class="text-xs font-semibold uppercase tracking-[0.18em] text-[#085ec6]">Hilfe</p>
  <h1 class="mb-6 mt-2 text-[1.9rem] font-bold leading-tight tracking-tight">Support</h1>
  <?php foreach (flashHolen() as $f): ?>
    <div class="hinweis <?= ($f['art'] ?? 'ok') === 'fehler' ? 'hinweis-fehler' : 'hinweis-ok' ?> mb-5 max-w-5xl" role="status"><?= e($f['text']) ?></div>
  <?php endforeach; ?>
  <?php $inhalt(); ?>
</main>
<?php eingangFuss(['js/app.js', 'js/support.js']);
