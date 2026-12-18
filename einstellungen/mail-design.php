<?php
declare(strict_types=1);
require __DIR__ . '/_einstellungen.php';

// E-Mail-Design: Vorschau und Testmail der eigenen Mail, eigene Signatur, für Administratoren die Angaben der Organisation.
$org = $ich['org'];
$orgId = (int)$org['id'];
$ichId = (int)$ich['benutzer_id'];
$b = $ich['benutzer'];
$beispiel = "Guten Tag Frau Muster,\n\nso sehen Ihre E-Mails bei den Empfängern aus. Der Text in diesem Kasten ist der, den Sie schreiben.\n\nLogo, Farben, Signatur, Termin und Hinweis hängt die Suite selbst an.";
$fehler = '';
$eingabe = [];

if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['testmail'])) {
            MarketingMail::geschaeftlichSenden($org, (string)$b['name'], (string)$b['email'], (string)$b['name'], 'Testmail: meine E-Mail-Vorlage', $beispiel, [], $ichId);
            flash('Testmail an ' . $b['email'] . ' gesendet.');
        } elseif (isset($_POST['signatur_speichern'])) {
            $eingabe = $_POST;
            (new Benutzer(db(), $orgId))->signaturSpeichern($ichId, $_POST);
            flash('Deine Signatur ist gespeichert.');
        } elseif (isset($_POST['org_speichern'])) {
            adminPflicht();
            $eingabe = $_POST;
            (new Organisationen(db()))->mailDesignSpeichern($orgId, $_POST);
            flash('Die Angaben für die E-Mails der Organisation sind gespeichert.');
        }
        umleiten('einstellungen/mail-design.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    } catch (RuntimeException $ex) {
        error_log('[KBS] Testmail nicht gesendet: ' . $ex->getMessage());
        $fehler = 'Die Testmail konnte nicht gesendet werden. Bitte die Angaben zum Postfach prüfen.';
    }
}

// Nach einem Fehler bleiben die Eingaben des jeweiligen Formulars stehen (beide haben ein Feld „termin_url“).
$meine = isset($eingabe['signatur_speichern']) ? $eingabe : [];
$orgEingabe = isset($eingabe['org_speichern']) ? $eingabe : [];
$signatur = (new Benutzer(db(), $orgId))->signatur($ichId);
$mein = static fn(string $feld): string => (string)($meine[$feld] ?? $signatur[$feld]);
$von = static fn(string $feld, ?string $sonst = null): string => (string)($orgEingabe[$feld] ?? $org[$feld] ?? $sonst ?? '');
$absender = MarketingMail::absenderFuer($org, $ichId);
$mail = GeschaeftsMail::bauen($org, $ichId, (string)$b['name'], 'Beispielmail', $beispiel, db(), $absender !== null && $absender['eigen'] ? $absender['adresse'] : '');
$vorschau = $mail['html'];
foreach ($mail['bilder'] as $cid => $pfad) {
    $vorschau = str_replace('cid:' . $cid, 'data:' . (getimagesize($pfad)['mime'] ?? 'image/png') . ';base64,' . base64_encode((string)file_get_contents($pfad)), $vorschau);
}
// Links in der Vorschau sollen nirgendwohin führen.
$vorschau = (string)preg_replace('/(<a\b[^>]*?)\shref="[^"]*"/', '$1', $vorschau);

$fehlt = [];
if (!isset($mail['bilder']['org-logo'])) {
    $fehlt[] = 'Logo der Organisation' . ($istAdmin ? ' (unter „Organisation“ hochladen)' : ' (macht ein Administrator)');
}
if (trim((string)$org['mail_unterzeile']) === '') {
    $fehlt[] = 'Unterzeile im Kopfband (freiwillig)';
}
if (trim((string)$org['datenschutz_url']) === '') {
    $fehlt[] = 'Datenschutz-Adresse – ohne sie entfällt der Satz mit dem Link';
}
if ($signatur['termin_url'] === '' && trim((string)$org['termin_url']) === '') {
    $fehlt[] = 'Terminlink – ohne ihn entfällt der Terminkasten';
}
if ($signatur['funktion'] === '') {
    $fehlt[] = 'deine Funktion';
}
if ($signatur['telefon'] === '' && trim((string)$org['telefon']) === '') {
    $fehlt[] = 'eine Telefonnummer';
}
if (!isset($mail['bilder']['absender-bild'])) {
    $fehlt[] = match (true) {
        empty($b['profilbild']) => 'dein Profilbild (freiwillig, unter „Mein Profil“ hochladen)',
        $signatur['bild_in_mail'] !== 1 => 'dein Profilbild in den E-Mails (freiwillig, unten einschalten)',
        default => 'dein Profilbild: Es ist eingeschaltet, ließ sich aber nicht laden – bitte unter „Mein Profil“ neu hochladen',
    };
}

$titel = 'E-Mail-Design';
$unter = 'mail-design';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<div class="grid items-start gap-6 xl:grid-cols-[minmax(0,24rem)_minmax(0,1fr)]">
  <div class="space-y-6">
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Meine Signatur</h2></div>
      <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
        <div><label class="label" for="s-funktion">Funktion</label><input class="input" id="s-funktion" name="funktion" maxlength="100" value="<?= e($mein('funktion')) ?>"></div>
        <div><label class="label" for="s-telefon">Telefon</label><input class="input" id="s-telefon" name="telefon" type="tel" maxlength="50" value="<?= e($mein('telefon')) ?>"><p class="hilfe">Leer = Telefon der Organisation.</p></div>
        <div><label class="label" for="s-termin">Mein Terminlink</label><input class="input" id="s-termin" name="termin_url" inputmode="url" maxlength="255" value="<?= e($mein('termin_url')) ?>" placeholder="https://…"><p class="hilfe">Leer = Terminlink der Organisation.</p></div>
        <label class="flex items-start gap-3 text-sm"><input type="checkbox" name="bild_in_mail" value="1" class="mt-0.5 size-4 accent-akzent" <?= ($meine !== [] ? !empty($meine['bild_in_mail']) : $signatur['bild_in_mail'] === 1) ? 'checked' : '' ?>><span>Mein Profilbild in meinen E-Mails zeigen. Die Empfänger sehen dann dein Foto.</span></label>
        <button name="signatur_speichern" value="1" class="btn btn-primaer">Signatur speichern</button>
      </form>
    </section>
    <?php if ($istAdmin): ?>
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Für alle in der Organisation</h2></div>
      <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
        <p class="text-sm text-leise">Name, Anschrift, Website, Logo und Farben kommen aus <a class="underline underline-offset-4" href="<?= e(url('einstellungen/organisation.php')) ?>">Organisation</a>, die Grußformel aus <a class="underline underline-offset-4" href="<?= e(url('einstellungen/postfaecher.php')) ?>">Benutzer-Postfächer</a>.</p>
        <div><label class="label" for="o-unterzeile">Unterzeile im Kopfband</label><input class="input" id="o-unterzeile" name="mail_unterzeile" maxlength="120" value="<?= e($von('mail_unterzeile')) ?>" placeholder="z. B. Seminare · Trainings · Beratung"></div>
        <div><label class="label" for="o-datenschutz">Datenschutz-Adresse</label><input class="input" id="o-datenschutz" name="datenschutz_url" inputmode="url" maxlength="255" value="<?= e($von('datenschutz_url')) ?>" placeholder="https://…"></div>
        <div><label class="label" for="o-termin">Terminlink der Organisation</label><input class="input" id="o-termin" name="termin_url" inputmode="url" maxlength="255" value="<?= e($von('termin_url')) ?>" placeholder="https://…"></div>
        <div><label class="label" for="o-web-zusatz">Web-Adresse in der Signatur</label><input class="input" id="o-web-zusatz" name="mail_web_zusatz" inputmode="url" maxlength="255" value="<?= e($von('mail_web_zusatz')) ?>" placeholder="https://…"><p class="hilfe">Ersetzt unter „Web“ in der Signatur die Website der Organisation, z. B. durch die Seite eines Produkts. Leer = Website der Organisation.</p></div>
        <div><label class="label" for="o-hinweis">Vertraulichkeitshinweis</label><textarea class="textarea min-h-56" id="o-hinweis" name="mail_hinweis" maxlength="4000"><?= e($von('mail_hinweis', GeschaeftsMail::HINWEIS_STANDARD)) ?></textarea><p class="hilfe">Wörter in {geschweiften Klammern} werden zum Link auf die Datenschutz-Adresse. Leer = kein Hinweis.</p></div>
        <button name="org_speichern" value="1" class="btn btn-primaer">Für die Organisation speichern</button>
      </form>
    </section>
    <?php endif; ?>
  </div>
  <section class="karte min-w-0">
    <div class="karte-kopf flex-wrap gap-2"><h2 class="karte-titel">So sehen deine E-Mails aus</h2>
      <form method="post"><?= csrfFeld() ?><button name="testmail" value="1" class="btn btn-rand"<?= $absender === null ? ' disabled' : '' ?>>Testmail an mich senden</button></form>
    </div>
    <div class="karte-inhalt space-y-4">
      <?php if ($absender === null): ?><p class="text-sm text-leise">Zum Senden fehlt noch ein Postfach: dein Firmenpostfach unter „Mein Profil“ oder das Postfach der Organisation unter „Postfach“.</p>
      <?php else: ?><p class="text-sm text-leise">Die Testmail geht an <?= e((string)$b['email']) ?>, Absender ist <?= e($absender['adresse']) ?>.</p><?php endif; ?>
      <?php if ($fehlt !== []): ?>
        <div class="hinweis hinweis-info"><p class="font-medium">Noch nicht in deinen E-Mails:</p>
          <ul class="mt-1 list-disc pl-5"><?php foreach ($fehlt as $f): ?><li><?= e($f) ?></li><?php endforeach; ?></ul></div>
      <?php endif; ?>
      <iframe class="h-[60rem] w-full rounded-lg border border-linie bg-white" title="Vorschau deiner E-Mail" sandbox="" srcdoc="<?= e($vorschau) ?>"></iframe>
    </div>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
