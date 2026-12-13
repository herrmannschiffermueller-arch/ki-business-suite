<?php
declare(strict_types=1);
// Postfach der Organisation (SMTP) für Marketing-Mails und den Rechnungsversand – nur Administratoren.
// Eingebunden von marketing/postfach.php und einstellungen/postfach.php; erwartet $ich, $titel, $unter und $postfachSeite.
adminPflicht();
$orgId = (int)$ich['org_id'];
$fehler = '';
$w = (MarketingMail::postfach($ich['org']) ?? []) + ['host' => '', 'port' => 587, 'sicherheit' => 'tls', 'user' => '',
    'absender' => (string)$ich['org']['email'], 'absender_name' => (string)$ich['org']['name'], 'imap_host' => ''];
if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['entfernen'])) {
            MarketingMail::postfachEntfernen(db(), $orgId);
            flash('Das Postfach ist entfernt.');
        } elseif (isset($_POST['test'])) {
            // Erst die Angaben im Formular speichern (auch ein neu eingegebenes Passwort), dann damit testen.
            $w = array_merge($w, $_POST);
            MarketingMail::postfachSpeichern(db(), $orgId, $_POST);
            MarketingMail::testSenden((new Organisationen(db()))->nachId($orgId), (string)$ich['benutzer']['email'], (string)$ich['benutzer']['name']);
            flash('Angaben gespeichert, Testnachricht an ' . $ich['benutzer']['email'] . ' gesendet.');
        } else {
            $w = array_merge($w, $_POST);
            MarketingMail::postfachSpeichern(db(), $orgId, $_POST);
            flash('Das Postfach ist gespeichert. Schickt euch zur Probe eine Testnachricht.');
        }
        umleiten($postfachSeite);
    } catch (EingabeFehler | RuntimeException $ex) {
        $fehler = $ex instanceof EingabeFehler ? $ex->getMessage() : 'Versand gescheitert: ' . $ex->getMessage();
    }
}
$eingerichtet = MarketingMail::postfach($ich['org']) !== null;
$ports = array_map('strval', MarketingMail::PORTS);
require __DIR__ . '/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-3xl">
  <?= csrfFeld() ?>
  <div class="karte-kopf"><h2 class="karte-titel">E-Mail-Konto eurer Organisation</h2><?= $eingerichtet ? '<span class="badge badge-plus">eingerichtet</span>' : '<span class="badge badge-warn">nicht eingerichtet</span>' ?></div>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
    <p class="text-sm text-leise sm:col-span-6">Marketing-Mails und Rechnungen gehen über euer eigenes Postfach: Absender ist eure Adresse, Antworten landen bei euch. Die Zugangsdaten stehen verschlüsselt in der Datenbank. Die Angaben zum SMTP-Ausgangsserver findet ihr bei eurem E-Mail-Anbieter.</p>
    <div class="sm:col-span-4"><label class="label" for="f-host">SMTP-Server *</label><input class="input" id="f-host" name="host" value="<?= e((string)$w['host']) ?>" required placeholder="smtp.ihre-domain.de"></div>
    <div class="sm:col-span-2"><label class="label" for="f-port">Port *</label><select class="select" id="f-port" name="port"><?= optionen(array_combine($ports, $ports), (string)$w['port']) ?></select></div>
    <div class="sm:col-span-3"><label class="label" for="f-sich">Verschlüsselung *</label><select class="select" id="f-sich" name="sicherheit"><?= optionen(['tls' => 'STARTTLS (meist Port 587)', 'ssl' => 'SSL/TLS (meist Port 465)'], (string)$w['sicherheit']) ?></select></div>
    <div class="sm:col-span-3"><label class="label" for="f-user">Benutzername *</label><input class="input" id="f-user" name="user" value="<?= e((string)$w['user']) ?>" required autocomplete="off"></div>
    <div class="sm:col-span-6"><label class="label" for="f-pass">Passwort<?= $eingerichtet ? '' : ' *' ?></label><input class="input" type="password" id="f-pass" name="pass" autocomplete="new-password" <?= $eingerichtet ? 'placeholder="leer lassen = unverändert"' : 'required' ?>></div>
    <div class="sm:col-span-6"><label class="label" for="f-imap">IMAP-Server (Eingang)</label><input class="input" id="f-imap" name="imap_host" value="<?= e((string)$w['imap_host']) ?>" placeholder="imap.ihre-domain.de">
      <p class="hilfe">Nur nötig, wenn ihr dieses Postfach unter „Kommunikation“ lesen wollt (Port 993). Administratoren sehen es dann immer, andere Benutzer nach Freigabe unter Einstellungen → Benutzer.</p></div>
    <div class="sm:col-span-3"><label class="label" for="f-abs">Absenderadresse *</label><input class="input" type="email" id="f-abs" name="absender" value="<?= e((string)$w['absender']) ?>" required></div>
    <div class="sm:col-span-3"><label class="label" for="f-absn">Absendername</label><input class="input" id="f-absn" name="absender_name" value="<?= e((string)$w['absender_name']) ?>" maxlength="100"></div>
  </div>
  <div class="flex flex-wrap justify-between gap-2 border-t border-linie px-5 py-3">
    <span class="flex gap-2">
      <?php if ($eingerichtet): ?>
        <button name="entfernen" value="1" class="btn btn-gefahr" formnovalidate data-bestaetigen="Postfach entfernen? Danach können keine Marketing-Mails und keine Rechnungen per E-Mail mehr gesendet werden.">Entfernen</button>
        <button name="test" value="1" class="btn btn-rand" formnovalidate>Testnachricht an mich</button>
      <?php endif; ?>
    </span>
    <button class="btn btn-primaer">Speichern</button>
  </div>
</form>
<?php require __DIR__ . '/fuss.php';
