<?php
declare(strict_types=1);
// Konnektoren: Apps, die mit der Suite verbunden werden (Liste in lib/Konnektoren.php). Ohne ?app= die Auswahl aller Apps,
// mit ?app= die Einrichtung der gewählten. Gmail nutzt ein App-Passwort, die übrigen Google-Apps teilen sich einen
// OAuth-Zugang. Die Angaben sind die persönlichen Zugänge aus AgentBausteine: Sie sieht und nutzt nur der Administrator,
// dem sie gehören. Slack, Zoom, Notion usw. (Konnektor) verbindet dagegen jeder Benutzer mit seinem eigenen Konto; die App der
// Organisation dazu hinterlegt ein Administrator, der auch die Verbindungen aller sieht und trennen kann.
// Bewusst ohne _kommunikation.php (kein Zugriff aufs Postfach).
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$wahl = Konnektoren::wahl($_GET['app'] ?? null);

// Briefdienste: Zugang der Organisation (Briefdienste prüft die Administratorrolle selbst)
if (istPost() && ($briefDienst = Briefdienste::dienst($_POST['briefdienst'] ?? null)) !== null) {
    csrfPruefen();
    adminPflicht();
    try {
        $was = (string)($_POST['aktion'] ?? '');
        if ($was === 'entfernen') {
            Briefdienste::entfernen(db(), $ich['org_id'], $ich['benutzer_id'], $briefDienst);
            flash('Der Zugang zu ' . Briefdienste::DIENSTE[$briefDienst] . ' ist gelöscht.');
        } else {
            Briefdienste::speichern(db(), $ich['org_id'], $ich['benutzer_id'], $briefDienst, $_POST);
            flash($was === 'pruefen' ? Briefdienste::fuer(db(), $ich['org_id'], $briefDienst)->pruefen() : 'Gespeichert.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    header('Location: ' . url('kommunikation/konnektoren.php', ['dienst' => $briefDienst]) . '#briefdienste', true, 303);
    exit;
}

// Konnektoren mit eigener Verbindung je Benutzer: Trennen darf jeder für sich, alles andere prüft Konnektor (Administrator)
if (istPost() && ($postDienst = Konnektor::dienst($_POST['dienst'] ?? null)) !== null) {
    csrfPruefen();
    try {
        $was = (string)($_POST['aktion'] ?? '');
        if ($was === 'app_speichern') {
            Konnektor::appSpeichern(db(), $ich['org_id'], $ich['benutzer_id'], $postDienst, $_POST);
            flash('Die App der Organisation ist gespeichert. Jetzt kann sich jeder mit „Verbinden“ anmelden.');
        } elseif ($was === 'app_entfernen') {
            Konnektor::appEntfernen(db(), $ich['org_id'], $ich['benutzer_id'], $postDienst);
            flash('Die App ist gelöscht, alle Verbindungen zu ' . Konnektor::name($postDienst) . ' sind getrennt.');
        } elseif ($was === 'trennen') {
            $wen = (int)($_POST['benutzer'] ?? $ich['benutzer_id']);
            Konnektor::trennen(db(), $ich['org_id'], $ich['benutzer_id'], $wen, $postDienst);
            flash($wen === $ich['benutzer_id'] ? 'Deine Verbindung zu ' . Konnektor::name($postDienst) . ' ist getrennt. Den Zugriff kannst du zusätzlich in deinem Konto dort widerrufen.'
                : 'Die Verbindung ist getrennt.');
        } elseif ($was === 'rahmen' || $was === 'teil') {
            // Microsoft 365: ein Teil für die ganze Organisation (Administrator) oder nur für den eigenen KI-Assistenten
            $teil = (string)($_POST['teil'] ?? '');
            $an = ($_POST['an'] ?? '') === '1';
            $was === 'rahmen'
                ? Konnektor::rahmenSetzen(db(), $ich['org_id'], $ich['benutzer_id'], $postDienst, $teil, $an)
                : Konnektor::teilSetzen(db(), $ich['org_id'], $ich['benutzer_id'], $postDienst, $teil, $an);
            $teilName = Konnektor::teile($postDienst)[$teil]['name'] ?? $teil;
            flash($was === 'rahmen'
                ? $teilName . ($an ? ' ist für eure Organisation erlaubt. Wer schon verbunden ist, wählt einmal „Neu verbinden“, damit Microsoft das Recht erteilt.' : ' ist für eure Organisation gesperrt.')
                : $teilName . ($an ? ': für deinen KI-Assistenten freigegeben.' : ': für deinen KI-Assistenten gesperrt.'));
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    $postZiel = Konnektoren::wahl($_POST['app'] ?? null);
    header('Location: ' . url('kommunikation/konnektoren.php', ['app' => $postZiel !== null && Konnektoren::dienst($postZiel) === $postDienst ? $postZiel : $postDienst]), true, 303);
    exit;
}

if (istPost()) {
    csrfPruefen();
    adminPflicht();
    $ziel = isset($_POST['google']) ? 'google' : (isset($_POST['freigabe']) ? 'freigabe' : 'gmail');
    try {
        if ($ziel === 'freigabe') {
            $was = (string)$_POST['freigabe'];
            $an = ($_POST['an'] ?? '') === '1';
            AgentBausteine::googleFreigeben(db(), $ich['org_id'], $ich['benutzer_id'], $was, $an);
            flash(GoogleApi::FREIGABEN[$was] . ($an ? ': für den KI-Assistenten freigegeben.' : ': für den KI-Assistenten gesperrt.'));
        } elseif ($ziel === 'google') {
            $was = (string)$_POST['google'];
            if ($was === 'entfernen') {
                AgentBausteine::googleEntfernen(db(), $ich['org_id'], $ich['benutzer_id']);
                flash('Der Google-Zugang ist gelöscht. Die Freigabe für die Suite kannst du zusätzlich in deinem Google-Konto widerrufen.');
            } elseif ($was === 'testen') {
                if (AgentBausteine::besitzer($ich['org']) !== $ich['benutzer_id']) {
                    throw new EingabeFehler('Nur der Besitzer der Zugänge kann die Verbindung testen.');
                }
                AgentGoogle::testen((new Organisationen(db()))->nachId($ich['org_id']));
                flash('Die Verbindung zu Google steht.');
            } else {
                AgentBausteine::googleSpeichern(db(), $ich['org_id'], $ich['benutzer_id'], $_POST);
                $verbunden = (AgentBausteine::google((new Organisationen(db()))->nachId($ich['org_id']))['refresh_token'] ?? '') !== '';
                flash('Gespeichert.' . ($verbunden ? '' : ' Jetzt unten „Mit Google verbinden“ wählen.'));
            }
        } else {
            $was = (string)($_POST['gmail'] ?? 'speichern');
            if ($was === 'entfernen') {
                AgentBausteine::mailEntfernen(db(), $ich['org_id'], $ich['benutzer_id'], ['gmail']);
                flash('Deine Gmail-Angaben sind gelöscht.');
            } else {
                AgentBausteine::mailSpeichern(db(), $ich['org_id'], $ich['benutzer_id'], array_intersect_key($_POST, ['gmail_adresse' => 1, 'gmail_passwort' => 1]));
                if ($was === 'testen') {
                    $konto = AgentBausteine::konten((new Organisationen(db()))->nachId($ich['org_id']))['gmail']
                        ?? throw new EingabeFehler('Es ist noch kein Gmail-Konto eingetragen.');
                    AgentMail::testen($konto);
                    flash('Gespeichert. ' . $konto['adresse'] . ': Anmeldung gelungen.');
                } else {
                    flash('Gespeichert.');
                }
            }
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    $zurueck = $wahl ?? ($ziel === 'google' ? 'drive' : ($ziel === 'gmail' ? 'gmail' : null));
    header('Location: ' . url('kommunikation/konnektoren.php', $zurueck !== null ? ['app' => $zurueck] : []), true, 303);
    exit;
}

$org = $ich['org'];
$istAdmin = $ich['benutzer']['rolle'] === 'admin';
$besitzer = AgentBausteine::besitzer($org);
$meine = $besitzer === $ich['benutzer_id'];
// Gespeichertes bekommt nur der Besitzer zu sehen
$daten = $meine && $istAdmin ? AgentBausteine::zugaenge($org) : [];

/** Warum es hier kein Formular gibt (HTML), oder null, wenn dieser Benutzer den Zugang einrichten darf. */
$gesperrt = static function () use ($istAdmin, $besitzer, $meine, $ich): ?string {
    if (!$istAdmin) {
        return 'Diesen Zugang richtet ein Administrator eurer Organisation für sich ein; nur er kann ihn nutzen.';
    }
    if ($besitzer !== null && !$meine) {
        $name = (string)((new Benutzer(db(), $ich['org_id']))->nachId($besitzer)['name'] ?? 'einem anderen Benutzer');
        return 'Die persönlichen Zugänge gehören ' . e($name) . '. Übernehmen kannst du sie unter <a class="text-akzent-lesbar underline" href="'
            . e(url('einstellungen/webagent.php')) . '#postfaecher">Einstellungen → KI-Assistent</a>.';
    }
    return null;
};

$gmail = $daten['gmail'] ?? null;
$g = $daten['google'] ?? null;
$verbunden = ($g['refresh_token'] ?? '') !== '';
$sperreGmail = $sperreGoogle = $gesperrt();

$frei = $g !== null ? AgentBausteine::googleApps($org) : [];

/** Statusmarke einer App für die Auswahlliste und den Kartenkopf (HTML). */
$status = static function (string $kennung) use ($gmail, $g, $verbunden, $frei, $ich): string {
    $baustein = Konnektoren::APPS[$kennung]['baustein'];
    if (($dienst = Konnektoren::dienst($kennung)) !== null) {
        $kApp = Konnektor::app(db(), $ich['org_id'], $dienst);
        if ($kApp === null) {
            return '<span class="badge">App fehlt</span>';
        }
        $kV = Konnektor::verbindung(db(), $ich['org_id'], $ich['benutzer_id'], $dienst);
        if (isset(Konnektor::teile($dienst)[$kennung])) {
            $zustand = Konnektor::teilZustand($kApp, $kV, $dienst, $kennung);
            if ($zustand === 'gesperrt') {
                return '<span class="badge">von der Organisation gesperrt</span>';
            }
            if ($kV !== null && $zustand !== 'frei') {
                return $zustand === 'neu' ? '<span class="badge badge-akzent">neu verbinden</span>' : '<span class="badge">gesperrt</span>';
            }
        }
        return $kV !== null ? '<span class="badge badge-plus">verbunden</span>' : '<span class="badge badge-akzent">nicht verbunden</span>';
    }
    if ($baustein === 'mail') {
        return $gmail !== null ? '<span class="badge badge-plus">eingerichtet</span>' : '';
    }
    if ($g === null) {
        return '';
    }
    if (!in_array($kennung, $frei, true)) {
        return '<span class="badge">gesperrt</span>';
    }
    return $verbunden ? '<span class="badge badge-plus">freigegeben</span>' : '<span class="badge badge-akzent">noch nicht verbunden</span>';
};

$app = 'kommunikation';
$titel = $wahl === null ? 'Konnektoren' : Konnektoren::APPS[$wahl]['name'];
if ($wahl !== null) {
    $kopfAktionen = '<a class="btn btn-rand" href="' . e(url('kommunikation/konnektoren.php')) . '">Alle Konnektoren</a>';
}
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($wahl === null): ?>
<p class="mb-6 max-w-[65ch] text-sm text-leise">Wähle eine App, um sie mit der Suite zu verbinden. Weitere Apps mit MCP- oder API-Anbindung kommen dazu.</p>
<ul class="karte max-w-3xl divide-y divide-linie overflow-hidden">
  <?php foreach (Konnektoren::APPS as $kennung => $k): ?>
    <li>
      <a class="flex items-center gap-4 px-4 py-3.5 no-underline hover:bg-papier focus-visible:outline-2 focus-visible:-outline-offset-2 sm:px-5" href="<?= e(url('kommunikation/konnektoren.php', ['app' => $kennung])) ?>">
        <?= Konnektoren::symbol($kennung, 'size-8') ?>
        <span class="min-w-0 flex-1">
          <span class="block font-medium text-tinte"><?= e($k['name']) ?></span>
          <span class="block text-sm text-leise"><?= e($k['text']) ?></span>
          <?php if ($status($kennung) !== ''): ?><span class="mt-1 block sm:hidden"><?= $status($kennung) ?></span><?php endif; ?>
        </span>
        <span class="hidden shrink-0 sm:block"><?= $status($kennung) ?></span>
        <svg class="size-4 shrink-0 text-leise" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
      </a>
    </li>
  <?php endforeach; ?>
</ul>
<?php if ($g !== null && $sperreGoogle === null): $an = in_array('weitere', $frei, true); ?>
<form method="post" class="mt-4 flex max-w-3xl flex-wrap items-center justify-between gap-3"><?= csrfFeld() ?>
  <p class="max-w-[65ch] text-sm text-leise">Der Google-Zugang umfasst auch Aufgaben, Kontakte und Formulare. Für den KI-Assistenten sind sie <strong class="font-medium text-text"><?= $an ? 'freigegeben' : 'gesperrt' ?></strong>.</p>
  <input type="hidden" name="an" value="<?= $an ? '0' : '1' ?>">
  <button class="btn btn-rand" name="freigabe" value="weitere"><?= $an ? 'Sperren' : 'Freigeben' ?><span class="sr-only">: Aufgaben, Kontakte und Formulare</span></button>
</form>
<?php endif; ?>
<?php if ($ich['benutzer']['rolle'] === 'admin') { require __DIR__ . '/_briefdienste.php'; } ?>
<?php elseif ($wahl === 'gmail'): ?>
<section class="karte max-w-3xl">
  <div class="karte-kopf"><h2 class="karte-titel flex items-center gap-3"><?= Konnektoren::symbol('gmail', 'size-7') ?><span>Verbindung <span class="font-normal text-leise">(persönlich)</span></span></h2><?= $status('gmail') ?></div>
  <?php if ($sperreGmail !== null): ?>
    <p class="karte-inhalt text-sm text-text"><?= $sperreGmail ?></p>
  <?php else: ?>
    <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
      <p class="max-w-[65ch] text-sm text-leise">Nur du kannst dieses Postfach im KI-Assistenten nutzen. Er sucht und liest ohne Nachfrage; senden und in den Papierkorb legen nur nach deiner Freigabe. Er nutzt Mails nur mit der Arbeitsweise „Mit KI-Modell“; gelesene Inhalte gehen dann an das gewählte KI-Modell.</p>
      <div class="grid gap-3 sm:grid-cols-2">
        <div>
          <label class="label" for="gmail_adresse">Gmail-Adresse</label>
          <input class="input" id="gmail_adresse" name="gmail_adresse" type="email" required autocomplete="off" spellcheck="false" placeholder="name@gmail.com" value="<?= e((string)($gmail['adresse'] ?? '')) ?>">
        </div>
        <div>
          <label class="label" for="gmail_passwort">App-Passwort</label>
          <input class="input" id="gmail_passwort" name="gmail_passwort" type="password" autocomplete="new-password" spellcheck="false" placeholder="<?= $gmail !== null ? 'gespeichert (leer lassen, um es zu behalten)' : 'App-Passwort aus dem Google-Konto' ?>">
        </div>
      </div>
      <p class="hilfe">Für Gmail: IMAP aktivieren, Bestätigung in zwei Schritten einschalten und unter Google-Konto → Sicherheit ein App-Passwort erzeugen.</p>
      <div class="flex flex-wrap justify-between gap-2">
        <?php if ($gmail !== null): ?><button name="gmail" value="entfernen" class="btn btn-gefahr" formnovalidate data-bestaetigen="Deine Gmail-Angaben löschen?">Angaben löschen</button><?php else: ?><span></span><?php endif; ?>
        <div class="flex flex-wrap gap-2">
          <button name="gmail" value="testen" class="btn btn-rand">Speichern und Verbindung testen</button>
          <button name="gmail" value="speichern" class="btn btn-primaer">Speichern</button>
        </div>
      </div>
    </form>
  <?php endif; ?>
</section>

<?php elseif (($dKey = Konnektoren::dienst($wahl)) !== null):
    $dName = Konnektor::name($dKey);
    $dApp = Konnektor::app(db(), $ich['org_id'], $dKey);
    $dMeine = $dApp !== null ? Konnektor::verbindung(db(), $ich['org_id'], $ich['benutzer_id'], $dKey) : null;
    $dSeit = static fn(string $zeit): string => date('d.m.Y', (int)strtotime($zeit));
    $dTeil = Konnektor::teile($dKey)[$wahl] ?? null; // Microsoft 365: die gewählte App ist ein Teil der Verbindung
?>
<section class="karte max-w-3xl">
  <div class="karte-kopf"><h2 class="karte-titel flex items-center gap-3"><?= Konnektoren::symbol($wahl, 'size-7') ?><span>Verbindung <span class="font-normal text-leise">(dein Konto<?= $dTeil !== null ? ', gilt für Teams, Outlook-Mail, Outlook-Kalender und OneDrive' : '' ?>)</span></span></h2><?= $status($wahl) ?></div>
  <div class="karte-inhalt space-y-4">
    <?php if ($dApp === null): ?>
      <p class="max-w-[65ch] text-sm text-text"><?= $istAdmin ? 'Bitte zuerst unten die App eurer Organisation bei ' . e($dName) . ' hinterlegen. Danach kann sich jeder Benutzer mit seinem eigenen Konto verbinden.' : 'Ein Administrator eurer Organisation muss zuerst die App bei ' . e($dName) . ' hinterlegen. Danach kannst du dich hier mit deinem eigenen Konto verbinden.' ?></p>
    <?php else: ?>
      <p class="max-w-[65ch] text-sm text-leise"><?= e(Konnektoren::APPS[$wahl]['text']) ?>. Der KI-Assistent arbeitet dabei mit deinem eigenen <?= e($dName) ?>-Konto und nur für dich: <?= $dKey === 'linkedin' ? 'Veröffentlicht wird nur' : 'Lesen läuft ohne Nachfrage, alles Weitere erst' ?> nach deiner Freigabe. Er nutzt <?= e($dName) ?> nur mit der Arbeitsweise „Mit KI-Modell“; gelesene Inhalte gehen dann an das gewählte KI-Modell.</p>
      <?php if ($dTeil !== null && $dMeine !== null): $dZustand = Konnektor::teilZustand($dApp, $dMeine, $dKey, $wahl); ?>
        <form method="post" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-linie px-4 py-3"><?= csrfFeld() ?>
          <input type="hidden" name="dienst" value="<?= e($dKey) ?>"><input type="hidden" name="app" value="<?= e($wahl) ?>"><input type="hidden" name="teil" value="<?= e($wahl) ?>">
          <?php if ($dZustand === 'gesperrt'): ?>
            <p class="max-w-[60ch] text-sm text-text">Eure Organisation hat <?= e($dTeil['name']) ?> für den KI-Assistenten gesperrt.</p>
          <?php elseif ($dZustand === 'neu'): ?>
            <p class="max-w-[48ch] text-sm text-text"><?= e($dTeil['name']) ?> ist inzwischen erlaubt. Wähle einmal „Neu verbinden“, damit Microsoft das Recht dazu erteilt.</p>
            <a class="btn btn-primaer" href="<?= e(url('kommunikation/konnektor-anmelden.php', ['dienst' => $dKey, 'app' => $wahl])) ?>">Neu verbinden</a>
          <?php else: $dAn = $dZustand === 'frei'; ?>
            <p class="max-w-[48ch] text-sm text-text">Dein KI-Assistent darf <?= e($dTeil['name']) ?> <strong class="font-semibold"><?= $dAn ? 'nutzen' : 'nicht nutzen' ?></strong>.</p>
            <input type="hidden" name="an" value="<?= $dAn ? '0' : '1' ?>">
            <button class="btn <?= $dAn ? 'btn-rand' : 'btn-primaer' ?>" name="aktion" value="teil"><?= $dAn ? 'Sperren' : 'Freigeben' ?></button>
          <?php endif; ?>
        </form>
      <?php endif; ?>
      <?php if ($dMeine !== null): ?>
        <form method="post" class="flex flex-wrap items-center justify-between gap-3"><?= csrfFeld() ?>
          <input type="hidden" name="dienst" value="<?= e($dKey) ?>"><input type="hidden" name="app" value="<?= e($wahl) ?>">
          <p class="text-sm text-text">Verbunden<?= (string)$dMeine['konto'] !== '' ? ' als <strong class="font-medium">' . e((string)$dMeine['konto']) . '</strong>' : '' ?>.<?php
            // LinkedIn erneuert nicht: Der Zugang gilt 60 Tage, danach „Neu verbinden“
            $dBis = (string)($dMeine['refresh_token'] ?? '') === '' ? (int)($dMeine['ablauf'] ?? 0) : 0;
            if ($dBis > 0): ?> <span class="<?= $dBis < time() + 7 * 86400 ? 'font-medium text-rot' : 'text-leise' ?>"><?= $dBis < time() ? 'Abgelaufen – bitte neu verbinden.' : 'Gültig bis ' . date('d.m.Y', $dBis) . '.' ?></span><?php endif; ?></p>
          <div class="flex flex-wrap gap-2">
            <button name="aktion" value="trennen" class="btn btn-gefahr" data-bestaetigen="Deine Verbindung zu <?= e($dName) ?> trennen?">Trennen</button>
            <a class="btn btn-rand" href="<?= e(url('kommunikation/konnektor-anmelden.php', ['dienst' => $dKey, 'app' => $wahl])) ?>">Neu verbinden</a>
          </div>
        </form>
      <?php else: ?>
        <div class="flex justify-end"><a class="btn btn-primaer" href="<?= e(url('kommunikation/konnektor-anmelden.php', ['dienst' => $dKey, 'app' => $wahl])) ?>">Mit <?= e($dName) ?> verbinden</a></div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</section>

<?php if ($istAdmin): $dListe = Konnektor::verbindungen(db(), $ich['org_id'], $dKey); ?>
<section class="karte mt-6 max-w-3xl">
  <div class="karte-kopf"><h2 class="karte-titel">App der Organisation <span class="font-normal text-leise">(nur Administratoren)</span></h2><?= $dApp !== null ? '<span class="badge badge-plus">hinterlegt</span>' : '' ?></div>
  <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
    <input type="hidden" name="dienst" value="<?= e($dKey) ?>"><input type="hidden" name="app" value="<?= e($wahl) ?>">
    <p class="max-w-[65ch] text-sm text-leise">Eure Organisation legt bei <?= e($dName) ?> eine eigene App an. Über sie verbindet jeder Benutzer sein Konto; die App bleibt intern und braucht keine Prüfung durch <?= e($dName) ?>. Eine neue Client-ID trennt alle bestehenden Verbindungen.</p>
    <details class="rounded-xl border border-linie bg-papier/50 px-4 py-3 text-sm" data-bleibt<?= $dApp === null ? ' open' : '' ?>>
      <summary class="cursor-pointer font-medium text-tinte">So entsteht die App bei <?= e($dName) ?></summary>
      <ol class="mt-2 list-decimal space-y-1 pl-5 text-text">
        <?php foreach (Konnektor::DIENSTE[$dKey]['anleitung'] as $schritt): ?>
          <li><?= str_replace('{rechte}', implode(', ', array_map(fn($r) => '<code class="font-mono text-xs">' . e($r) . '</code>', Konnektor::rechte($dKey))), $schritt) ?></li>
        <?php endforeach; ?>
      </ol>
      <p class="mt-2 text-text">Rücksprungadresse (Redirect URL):<br><code class="break-all font-mono text-xs"><?= e(Konnektor::ruecksprung()) ?></code></p>
    </details>
    <?php if ($dTeil !== null && $dApp !== null): $dErlaubt = in_array($wahl, Konnektor::rahmen($dApp, $dKey), true); ?>
      <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-linie px-4 py-3">
        <p class="max-w-[48ch] text-sm text-text"><?= e($dTeil['name']) ?> ist für eure Organisation <strong class="font-semibold"><?= $dErlaubt ? 'erlaubt' : 'gesperrt' ?></strong>. <span class="text-leise">Gesperrtes fragt die Anmeldung bei Microsoft gar nicht erst an.</span></p>
        <input type="hidden" name="teil" value="<?= e($wahl) ?>">
        <button class="btn <?= $dErlaubt ? 'btn-rand' : 'btn-primaer' ?>" name="aktion" value="rahmen" formnovalidate><?= $dErlaubt ? 'Für alle sperren' : 'Für alle erlauben' ?></button>
        <input type="hidden" name="an" value="<?= $dErlaubt ? '0' : '1' ?>">
      </div>
    <?php endif; ?>
    <div class="grid gap-3 sm:grid-cols-2">
      <?php if (!empty(Konnektor::DIENSTE[$dKey]['tenant'])): ?>
      <div class="sm:col-span-2">
        <label class="label" for="tenant">Verzeichnis-ID (Mandant)</label>
        <input class="input" id="tenant" name="tenant" required autocomplete="off" spellcheck="false" placeholder="0a1b2c3d-… oder eure-firma.onmicrosoft.com" value="<?= e((string)($dApp['tenant'] ?? '')) ?>">
      </div>
      <?php endif; ?>
      <div>
        <label class="label" for="client_id"><?= !empty(Konnektor::DIENSTE[$dKey]['tenant']) ? 'Anwendungs-ID (Client)' : 'Client-ID' ?></label>
        <input class="input" id="client_id" name="client_id" required autocomplete="off" spellcheck="false" value="<?= e((string)($dApp['client_id'] ?? '')) ?>">
      </div>
      <div>
        <label class="label" for="client_secret">Clientschlüssel (Client Secret)</label>
        <input class="input" id="client_secret" name="client_secret" type="password" autocomplete="new-password" spellcheck="false" placeholder="<?= $dApp !== null ? 'gespeichert (leer lassen, um ihn zu behalten)' : '' ?>">
      </div>
    </div>
    <div class="flex flex-wrap justify-between gap-2">
      <?php if ($dApp !== null): ?><button name="aktion" value="app_entfernen" class="btn btn-gefahr" formnovalidate data-bestaetigen="App löschen? Das trennt alle Verbindungen zu <?= e($dName) ?> in eurer Organisation.">App löschen</button><?php else: ?><span></span><?php endif; ?>
      <button name="aktion" value="app_speichern" class="btn btn-primaer">Speichern</button>
    </div>
  </form>
  <?php if ($dApp !== null): ?>
    <div class="border-t border-linie px-5 py-4">
      <h3 class="mb-2 text-sm font-semibold text-tinte">Verbundene Benutzer</h3>
      <?php if ($dListe === []): ?>
        <p class="text-sm text-leise">Noch niemand hat sein Konto verbunden.</p>
      <?php else: ?>
        <ul class="divide-y divide-linie text-sm">
          <?php foreach ($dListe as $v): ?>
            <li class="flex flex-wrap items-center justify-between gap-2 py-2">
              <span class="min-w-0"><span class="font-medium text-tinte"><?= e($v['name']) ?></span><?= $v['konto'] !== '' ? ' <span class="text-leise">· ' . e($v['konto']) . '</span>' : '' ?> <span class="text-leise">· seit <?= e($dSeit($v['verbunden_am'])) ?></span></span>
              <form method="post"><?= csrfFeld() ?>
                <input type="hidden" name="dienst" value="<?= e($dKey) ?>"><input type="hidden" name="app" value="<?= e($wahl) ?>"><input type="hidden" name="benutzer" value="<?= (int)$v['benutzer_id'] ?>">
                <button name="aktion" value="trennen" class="btn btn-rand btn-klein" data-bestaetigen="Verbindung von <?= e($v['name']) ?> zu <?= e($dName) ?> trennen?">Trennen<span class="sr-only">: <?= e($v['name']) ?></span></button>
              </form>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php else: ?>
<section class="karte max-w-3xl">
  <div class="karte-kopf"><h2 class="karte-titel flex items-center gap-3"><?= Konnektoren::symbol($wahl, 'size-7') ?><span>Verbindung <span class="font-normal text-leise">(persönlich)</span></span></h2><?= $status($wahl) ?></div>
  <?php if ($sperreGoogle === null && $g !== null): $an = in_array($wahl, $frei, true); ?>
    <form method="post" class="flex flex-wrap items-center justify-between gap-3 border-b border-linie px-5 py-3"><?= csrfFeld() ?>
      <p class="max-w-[48ch] text-sm text-text">Der KI-Assistent darf <?= e(Konnektoren::APPS[$wahl]['name']) ?> <strong class="font-semibold"><?= $an ? 'nutzen' : 'nicht nutzen' ?></strong>.<?= $wahl === 'drive' ? ' <span class="text-leise">Als Datei exportieren oder anhängen kann er Docs, Präsentationen und Tabellen über Drive nur, wenn diese freigegeben sind. Dateinamen, Suche und Kommentare in Drive sieht er trotzdem.</span>' : '' ?><?= $wahl === 'meet' ? ' <span class="text-leise">Wurde Google vorher schon verbunden, wähle unten einmal „Neu verbinden“, damit Google auch Meet erlaubt.</span>' : '' ?></p>
      <input type="hidden" name="an" value="<?= $an ? '0' : '1' ?>">
      <button class="btn <?= $an ? 'btn-rand' : 'btn-primaer' ?>" name="freigabe" value="<?= e($wahl) ?>"><?= $an ? 'Sperren' : 'Freigeben' ?></button>
    </form>
  <?php endif; ?>
  <?php if ($sperreGoogle !== null): ?>
    <p class="karte-inhalt text-sm text-text"><?= $sperreGoogle ?></p>
  <?php else: ?>
    <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?>
      <p class="max-w-[65ch] text-sm text-leise"><?= e(Konnektoren::APPS[$wahl]['text']) ?>. Drive, Kalender, Meet, Docs, Präsentationen und Tabellen teilen sich einen Google-Zugang: einmal verbinden, dann je App freigeben; Löschen trennt alle sechs. Er umfasst auch Aufgaben, Kontakte und Formulare. Nur du kannst dein Google-Konto im KI-Assistenten nutzen: Lesen läuft ohne Nachfrage, ändern nur nach deiner Freigabe. Er nutzt Google nur mit der Arbeitsweise „Mit KI-Modell“; gelesene Inhalte gehen dann an das gewählte KI-Modell.</p>
      <details class="rounded-xl border border-linie bg-papier/50 px-4 py-3 text-sm" data-bleibt<?= $g === null ? ' open' : '' ?>>
        <summary class="cursor-pointer font-medium text-tinte">So entsteht der OAuth-Client</summary>
        <ol class="mt-2 list-decimal space-y-1 pl-5 text-text">
          <li>In der Google Cloud Console ein Projekt anlegen und die benötigten APIs aktivieren (Drive, Calendar, Google Meet REST, Docs, Sheets, Slides, Tasks, People, Forms).</li>
          <li>Den Zustimmungsbildschirm einrichten: bei Google Workspace „Intern“, sonst „Extern“ und veröffentlicht („In Produktion“) – im Teststatus läuft die Anmeldung nach sieben Tagen ab.</li>
          <li>Anmeldedaten → OAuth-Client-ID → „Webanwendung“, mit dieser autorisierten Weiterleitungs-URI:<br><code class="break-all font-mono text-xs"><?= e(AgentGoogle::ruecksprung()) ?></code></li>
          <li>Client-ID und Clientschlüssel hier eintragen, speichern und „Mit Google verbinden“ wählen.</li>
        </ol>
      </details>
      <div class="grid gap-3 sm:grid-cols-2">
        <div>
          <label class="label" for="google_client_id">Client-ID</label>
          <input class="input" id="google_client_id" name="google_client_id" required autocomplete="off" spellcheck="false" placeholder="…apps.googleusercontent.com" value="<?= e((string)($g['client_id'] ?? '')) ?>">
        </div>
        <div>
          <label class="label" for="google_client_secret">Clientschlüssel</label>
          <input class="input" id="google_client_secret" name="google_client_secret" type="password" autocomplete="new-password" spellcheck="false" placeholder="<?= $g !== null ? 'gespeichert (leer lassen, um ihn zu behalten)' : 'GOCSPX-…' ?>">
        </div>
      </div>
      <div class="flex flex-wrap justify-between gap-2">
        <?php if ($g !== null): ?><button name="google" value="entfernen" class="btn btn-gefahr" formnovalidate data-bestaetigen="Google-Zugang löschen? Das trennt Drive, Kalender, Meet, Docs, Präsentationen und Tabellen.">Zugang löschen</button><?php else: ?><span></span><?php endif; ?>
        <div class="flex flex-wrap gap-2">
          <?php if ($verbunden): ?><button name="google" value="testen" class="btn btn-rand" formnovalidate>Verbindung testen</button><?php endif; ?>
          <button name="google" value="speichern" class="btn <?= $g === null ? 'btn-primaer' : 'btn-rand' ?>">Speichern</button>
          <?php if ($g !== null): ?><a class="btn <?= $verbunden ? 'btn-rand' : 'btn-primaer' ?>" href="<?= e(url('einstellungen/google-anmelden.php', ['app' => $wahl])) ?>"><?= $verbunden ? 'Neu verbinden' : 'Mit Google verbinden' ?></a><?php endif; ?>
        </div>
      </div>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
