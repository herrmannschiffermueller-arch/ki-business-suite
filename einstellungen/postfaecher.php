<?php
declare(strict_types=1);
// Firmenpostfächer der Benutzer: Server, Schreibstil und Adressen. Passwörter trägt jeder Benutzer selbst unter „Mein Profil“ ein.
require __DIR__ . '/_einstellungen.php';
adminPflicht();
$bp = new BenutzerPostfach(db(), $ich['org_id']);
$fehler = '';
$w = ($bp->server() ?? []) + ['domain' => '', 'imap_host' => '', 'smtp_host' => '', 'smtp_port' => 587, 'sicherheit' => 'tls'];
$stil = $bp->stil();
if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['server_speichern'])) {
            $w = array_merge($w, $_POST);
            $bp->serverSpeichern($_POST);
            flash('Die Mailserver sind gespeichert. Jeder Benutzer kann jetzt unter „Mein Profil“ sein Passwort eintragen.');
        } elseif (isset($_POST['stil_speichern'])) {
            $stil = ['stil' => (string)($_POST['stil'] ?? ''), 'gruss' => (string)($_POST['gruss'] ?? '')];
            $bp->stilSpeichern($stil['stil'], $stil['gruss']);
            flash('Schreibstil und Grußformel sind gespeichert.');
        } elseif (isset($_POST['adresse_speichern'])) {
            $bp->adresseSetzen((int)($_POST['benutzer_id'] ?? 0), (string)($_POST['adresse'] ?? ''));
            flash('Die Adresse ist gespeichert.');
        }
        umleiten('einstellungen/postfaecher.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$server = $bp->server();
$liste = $bp->uebersicht();
$ports = array_map('strval', array_values(array_diff(MarketingMail::PORTS, [AgentBausteine::IMAP_PORT])));
$titel = 'Benutzer-Postfächer';
$unter = 'postfaecher';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<div class="max-w-3xl space-y-6">
  <form method="post" class="karte"><?= csrfFeld() ?>
    <div class="karte-kopf"><h2 class="karte-titel">Mailserver eurer Domain</h2><?= $server !== null ? '<span class="badge badge-plus">eingerichtet</span>' : '<span class="badge badge-warn">nicht eingerichtet</span>' ?></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-6">
      <p class="text-sm text-leise sm:col-span-6">Einmal für alle: Danach trägt jeder Benutzer unter „Mein Profil“ nur noch sein Passwort ein. Microsoft 365 wird noch nicht unterstützt, weil Microsoft die Anmeldung mit Passwort nicht mehr zulässt. Bei Google Workspace braucht jeder Benutzer ein App-Passwort.</p>
      <div class="sm:col-span-6"><label class="label" for="f-domain">Mail-Domain *</label><input class="input" id="f-domain" name="domain" value="<?= e((string)$w['domain']) ?>" required placeholder="ihre-firma.de"></div>
      <div class="sm:col-span-6"><label class="label" for="f-imap">IMAP-Server (Port <?= AgentBausteine::IMAP_PORT ?>) *</label><input class="input" id="f-imap" name="imap_host" value="<?= e((string)$w['imap_host']) ?>" required placeholder="imap.ihre-firma.de"></div>
      <div class="sm:col-span-6"><label class="label" for="f-smtp">SMTP-Server *</label><input class="input" id="f-smtp" name="smtp_host" value="<?= e((string)$w['smtp_host']) ?>" required placeholder="smtp.ihre-firma.de"></div>
      <div class="sm:col-span-3"><label class="label" for="f-port">Port *</label><select class="select" id="f-port" name="smtp_port"><?= optionen(array_combine($ports, $ports), (string)$w['smtp_port']) ?></select></div>
      <div class="sm:col-span-3"><label class="label" for="f-sich">Verschlüsselung *</label><select class="select" id="f-sich" name="sicherheit"><?= optionen(['tls' => 'STARTTLS (meist 587)', 'ssl' => 'SSL/TLS (meist 465)'], (string)$w['sicherheit']) ?></select></div>
    </div>
    <div class="flex justify-end border-t border-linie px-5 py-3">
      <button name="server_speichern" value="1" class="btn btn-primaer"<?= $server !== null ? ' data-bestaetigen="Server speichern? Ändert sich etwas, werden alle gespeicherten Passwörter gelöscht und jeder Benutzer muss seines neu eintragen."' : '' ?>>Speichern</button>
    </div>
  </form>

  <form method="post" class="karte"><?= csrfFeld() ?>
    <div class="karte-kopf"><h2 class="karte-titel">Schreibstil und Grußformel</h2></div>
    <div class="karte-inhalt space-y-4">
      <div><label class="label" for="f-stil">So sollen eure Mails klingen</label><textarea class="input" id="f-stil" name="stil" rows="4" maxlength="<?= BenutzerPostfach::MAX_STIL ?>" placeholder="z. B. Per Sie, kurz und freundlich, ohne Fachjargon."><?= e($stil['stil']) ?></textarea><p class="hilfe">Der KI-Assistent formuliert Mailtexte danach. Höchstens <?= BenutzerPostfach::MAX_STIL ?> Zeichen.</p></div>
      <div><label class="label" for="f-gruss">Grußformel</label><input class="input" id="f-gruss" name="gruss" value="<?= e($stil['gruss']) ?>" maxlength="100"><p class="hilfe">Steht mit Logo und persönlicher Signatur unter jeder Mail, die jemand aus der Suite sendet.</p></div>
    </div>
    <div class="flex justify-end border-t border-linie px-5 py-3"><button name="stil_speichern" value="1" class="btn btn-primaer">Speichern</button></div>
  </form>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Adressen der Benutzer</h2></div>
    <?php if ($server === null): ?>
      <p class="karte-inhalt text-sm text-leise">Tragt zuerst die Mailserver ein, dann schlägt die Suite je Benutzer vorname.nachname@eure-domain vor.</p>
    <?php else: ?>
      <p class="border-b border-linie px-5 py-3 text-sm text-leise">Vorgeschlagen ist vorname.nachname@<?= e($server['domain']) ?>. Eine geänderte Adresse löscht das gespeicherte Passwort dieses Benutzers. Passwörter und Mails seht ihr nicht.</p>
      <ul class="divide-y divide-linie">
        <?php foreach ($liste as $z): ?>
          <li class="px-5 py-3">
            <form method="post" class="flex flex-wrap items-center gap-3"><?= csrfFeld() ?><input type="hidden" name="benutzer_id" value="<?= $z['id'] ?>">
              <label class="w-44 min-w-0 text-sm font-medium" for="a-<?= $z['id'] ?>"><?= e($z['name']) ?><?= $z['aktiv'] ? '' : ' <span class="text-leise">(inaktiv)</span>' ?></label>
              <input class="input min-w-0 flex-1" type="email" id="a-<?= $z['id'] ?>" name="adresse" value="<?= e($z['adresse']) ?>" required>
              <?= $z['eingerichtet'] ? '<span class="badge badge-plus">eingerichtet</span>' : '<span class="badge badge-warn">nicht eingerichtet</span>' ?>
              <button name="adresse_speichern" value="1" class="btn btn-rand btn-klein">Speichern</button>
              <?php if ($z['doppelt']): ?><p class="hilfe mt-0 w-full">Diese Adresse ergibt sich für mehrere Benutzer. Tragt für jeden eine eigene ein.</p>
              <?php elseif ($z['adresse'] === ''): ?><p class="hilfe mt-0 w-full">Aus dem Namen ergibt sich keine Adresse. Bitte eintragen.</p><?php endif; ?>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
