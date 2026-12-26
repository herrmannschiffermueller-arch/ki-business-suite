<?php
// Schritt „E-Mail“: Postfach der Organisation (wie includes/_postfach.php), auf Wunsch dazu das eigene Postfach.
$postfach = new BenutzerPostfach(db(), $ich['org_id']);
$eigen = istPost() && ($_POST['teil'] ?? '') === 'eigen';
$gespeichert = MarketingMail::postfach($org);
$w = ($gespeichert ?? []) + ['host' => '', 'port' => 587, 'sicherheit' => 'tls', 'user' => '', 'absender' => (string)$org['email'],
    'absender_name' => (string)$org['name'], 'imap_host' => ''];
if (istPost() && !$eigen) {
    $w = array_merge($w, array_filter($_POST, 'is_string'));
}

return [
    'speichern' => static function (array $post) use ($e, $ich): array {
        $post = array_filter($post, 'is_string');
        if (($post['teil'] ?? '') === 'eigen') {
            $hinweis = $e->eigenesPostfach($ich['benutzer_id'], $post);
            return [trim('Dein Postfach ist gespeichert. ' . $hinweis), false];
        }
        MarketingMail::postfachSpeichern(db(), $ich['org_id'], $post);
        if (!isset($post['test'])) {
            return ['Das Postfach der Organisation ist gespeichert.', true];
        }
        try {
            MarketingMail::testSenden((new Organisationen(db()))->nachId($ich['org_id']), (string)$ich['benutzer']['email'], (string)$ich['benutzer']['name'], $ich['benutzer_id']);
        } catch (RuntimeException $ex) {
            throw new EingabeFehler('Gespeichert, aber der Versand ist gescheitert: ' . $ex->getMessage());
        }
        return ['Gespeichert, Testnachricht an ' . $ich['benutzer']['email'] . ' gesendet.', true];
    },
    'zeigen' => static function () use ($w, $gespeichert, $postfach, $ich, $e): void {
        $server = $postfach->server();
        $ports = array_map('strval', MarketingMail::PORTS);
        $verschluesselung = ['tls' => 'STARTTLS (meist Port 587)', 'ssl' => 'SSL/TLS (meist Port 465)'];
        $eingabe = istPost() ? array_filter($_POST, 'is_string') : [];
        $adresse = $eingabe['adresse'] ?? ($postfach->adresse($ich['benutzer_id']) ?: (string)$ich['benutzer']['email']);
        ?>
        <form method="post" class="grid gap-4 sm:grid-cols-6">
          <?= csrfFeld() ?>
          <p class="text-sm text-leise sm:col-span-6">Darüber gehen Rechnungen und Marketing-Mails. Die Angaben zum Mailserver findet ihr bei eurem E-Mail-Anbieter.</p>
          <div class="sm:col-span-4"><label class="label" for="f-host">SMTP-Server *</label><input class="input" id="f-host" name="host" value="<?= e((string)$w['host']) ?>" required placeholder="smtp.ihre-domain.de"></div>
          <div class="sm:col-span-2"><label class="label" for="f-port">Port *</label><select class="select" id="f-port" name="port"><?= optionen(array_combine($ports, $ports), (string)$w['port']) ?></select></div>
          <div class="sm:col-span-3"><label class="label" for="f-sich">Verschlüsselung *</label><select class="select" id="f-sich" name="sicherheit"><?= optionen($verschluesselung, (string)$w['sicherheit']) ?></select></div>
          <div class="sm:col-span-3"><label class="label" for="f-user">Benutzername *</label><input class="input" id="f-user" name="user" value="<?= e((string)$w['user']) ?>" required autocomplete="off"></div>
          <div class="sm:col-span-3"><label class="label" for="f-pass">Passwort<?= $gespeichert === null ? ' *' : '' ?></label><input class="input" type="password" id="f-pass" name="pass" autocomplete="new-password" <?= $gespeichert === null ? 'required' : 'placeholder="leer lassen = unverändert"' ?>></div>
          <div class="sm:col-span-3"><label class="label" for="f-imap">IMAP-Server (Eingang)</label><input class="input" id="f-imap" name="imap_host" value="<?= e((string)$w['imap_host']) ?>" placeholder="imap.ihre-domain.de"></div>
          <div class="sm:col-span-3"><label class="label" for="f-abs">Absenderadresse *</label><input class="input" type="email" id="f-abs" name="absender" value="<?= e((string)$w['absender']) ?>" required></div>
          <div class="sm:col-span-3"><label class="label" for="f-absn">Absendername</label><input class="input" id="f-absn" name="absender_name" value="<?= e((string)$w['absender_name']) ?>" maxlength="100"></div>
          <div class="flex flex-wrap justify-end gap-2 sm:col-span-6">
            <button class="btn btn-rand">Speichern</button>
            <button class="btn btn-primaer" name="test" value="1">Speichern und testen</button>
          </div>
        </form>

        <?php if ($gespeichert !== null || $server !== null): ?>
        <details class="mt-5 border-t border-linie pt-4"<?= isset($eingabe['adresse']) ? ' open' : '' ?>>
          <summary class="cursor-pointer text-sm font-semibold text-tinte">Ich möchte auch unter meiner eigenen Adresse schreiben</summary>
          <form method="post" class="mt-4 grid gap-4 sm:grid-cols-6">
            <?= csrfFeld() ?>
            <input type="hidden" name="teil" value="eigen">
            <?php if ($server === null): ?><p class="text-sm text-leise sm:col-span-6">Die Mailserver gelten danach für alle Adressen eurer Organisation mit derselben Domain (dem Teil nach dem @). Nehmt deshalb eure Firmenadresse, keine private.</p><?php endif; ?>
            <p class="text-sm text-leise sm:col-span-6">Die anderen Benutzer tragen später unter „Mein Profil“ nur noch ihr Passwort ein. Microsoft 365 wird noch nicht unterstützt, weil Microsoft die Anmeldung mit Passwort nicht mehr zulässt.</p>
            <div class="sm:col-span-3"><label class="label" for="f-eadr">Deine E-Mail-Adresse *</label><input class="input" type="email" id="f-eadr" name="adresse" value="<?= e($adresse) ?>" required></div>
            <div class="sm:col-span-3"><label class="label" for="f-epass">Passwort deines Postfachs</label><input class="input" type="password" id="f-epass" name="passwort" autocomplete="new-password"></div>
            <?php if ($server === null): ?>
              <div class="sm:col-span-3"><label class="label" for="f-eimap">IMAP-Server *</label><input class="input" id="f-eimap" name="imap_host" value="<?= e($eingabe['imap_host'] ?? (string)$w['imap_host']) ?>" required></div>
              <div class="sm:col-span-3"><label class="label" for="f-esmtp">SMTP-Server *</label><input class="input" id="f-esmtp" name="smtp_host" value="<?= e($eingabe['smtp_host'] ?? (string)$w['host']) ?>" required></div>
              <div class="sm:col-span-3"><label class="label" for="f-eport">Port *</label><select class="select" id="f-eport" name="smtp_port"><?= optionen(array_combine($ports, $ports), (string)($eingabe['smtp_port'] ?? $w['port'])) ?></select></div>
              <div class="sm:col-span-3"><label class="label" for="f-esich">Verschlüsselung *</label><select class="select" id="f-esich" name="sicherheit"><?= optionen($verschluesselung, (string)($eingabe['sicherheit'] ?? $w['sicherheit'])) ?></select></div>
            <?php else: ?>
              <p class="text-sm text-leise sm:col-span-6">Die Mailserver für @<?= e($server['domain']) ?> sind eingerichtet. Ändern lassen sie sich unter <a href="<?= e(url('einstellungen/postfaecher.php')) ?>">Einstellungen → Benutzer-Postfächer</a>.</p>
            <?php endif; ?>
            <div class="flex justify-end sm:col-span-6"><button class="btn btn-primaer">Eigenes Postfach speichern</button></div>
          </form>
        </details>
        <?php endif; ?>
        <?php if ($gespeichert !== null): ?><p class="mt-4 flex justify-end"><a class="btn btn-rand" href="<?= e(url('einrichtung.php?schritt=' . ($e->offen('email') ?? 'weiter'))) ?>">Weiter</a></p><?php endif; ?>
        <?php
    },
];
