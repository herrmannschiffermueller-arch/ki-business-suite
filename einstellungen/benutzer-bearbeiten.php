<?php
declare(strict_types=1);
// Administrator: Angaben eines Benutzers ändern (Name, E-Mail, Benutzername, Rolle, aktiv) und die Apps, die er nutzen darf.
// Das Passwort ändert nur die Person selbst (Einstellungen → Mein Profil bzw. „Passwort ändern?“ auf der Anmeldeseite).
require __DIR__ . '/_einstellungen.php';
adminPflicht();
$ben = new Benutzer(db(), $ich['org_id']);
$id = (int)($_GET['id'] ?? 0);
$b = $ben->nachId($id);
if ($b === null) {
    flash('Benutzer nicht gefunden.', 'fehler');
    umleiten('einstellungen/benutzer.php');
}
$orgApps = Apps::freigeschaltet($ich['org']);
$gesperrt = [...Apps::aus($b['apps_gesperrt'] ?? ''), ...array_diff(Apps::NUR_FREIGABE, Apps::aus($b['apps_frei'] ?? ''))];
$w = ['name' => $b['name'], 'email' => $b['email'], 'benutzername' => $b['benutzername'], 'rolle' => $b['rolle'], 'aktiv' => (int)$b['aktiv'] === 1, 'postfach_org' => (int)$b['postfach_org'] === 1,
    'brief_online' => (int)$b['brief_online'] === 1,
    'apps' => array_values(array_diff($orgApps, $gesperrt))];
$fehler = '';

if (istPost() && isset($_POST['loeschen'])) {
    csrfPruefen();
    try {
        $gesendet = $ben->loeschen($id, $ich['benutzer_id'], $ich['org']);
        flash('„' . $b['name'] . '“ wurde aus der KI Business Suite gelöscht.' . ($gesendet
            ? ' Eine Abschiedsmail ist an ' . $b['email'] . ' unterwegs.'
            : ' Die Abschiedsmail an ' . $b['email'] . ' ließ sich nicht senden – bitte der Person selbst Bescheid geben.'), $gesendet ? 'ok' : 'fehler');
        umleiten('einstellungen/benutzer.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
} elseif (istPost()) {
    csrfPruefen();
    $w = [
        'name' => trim((string)($_POST['name'] ?? '')), 'email' => trim((string)($_POST['email'] ?? '')),
        'benutzername' => trim((string)($_POST['benutzername'] ?? '')), 'rolle' => (string)($_POST['rolle'] ?? 'mitglied'),
        'aktiv' => !empty($_POST['aktiv']), 'apps' => array_values(array_filter((array)($_POST['apps'] ?? []), 'is_string')),
        'postfach_org' => !empty($_POST['postfach_org']),
        'brief_online' => !empty($_POST['brief_online']),
    ];
    try {
        $ben->aendern($id, $w, $orgApps);
        $ben->postfachOrgSetzen($id, $w['postfach_org']);
        $ben->briefOnlineSetzen($id, $w['brief_online']);
        $neuerName = Benutzer::normalisiereName($w['benutzername']);
        flash('Die Angaben von „' . $w['name'] . '“ sind gespeichert.'
            . ($neuerName !== $b['benutzername'] ? ' Neuer Benutzername für die Anmeldung: ' . $neuerName . ' – bitte der Person mitteilen.' : ''));
        umleiten('einstellungen/benutzer.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$ichSelbst = (int)$b['id'] === $ich['benutzer_id'];
$titel = 'Benutzer bearbeiten';
$unter = 'benutzer';
$zusatzSkripte = ['js/benutzer-apps.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<p class="mb-4 text-sm"><a class="text-akzent-lesbar underline" href="<?= e(url('einstellungen/benutzer.php')) ?>">← Zurück zu den Benutzern</a></p>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="max-w-3xl space-y-6">
  <?= csrfFeld() ?>
  <section class="karte">
    <div class="karte-kopf">
      <div class="flex items-center gap-3">
        <?= profilbildHtml($b, 'size-10 bg-primaer text-sm text-primaer-text') ?>
        <h2 class="karte-titel"><?= e($b['name']) ?><?= $ichSelbst ? ' <span class="font-normal text-leise">(du)</span>' : '' ?></h2>
      </div>
      <span class="text-xs text-leise">Letzte Anmeldung: <?= $b['letzte_anmeldung'] ? e(date('d.m.Y H:i', strtotime($b['letzte_anmeldung']))) : 'noch nie' ?></span>
    </div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-2">
      <div><label class="label" for="b-name">Name</label><input class="input" id="b-name" name="name" value="<?= e($w['name']) ?>" required maxlength="120"></div>
      <div><label class="label" for="b-email">E-Mail</label><input class="input" id="b-email" name="email" type="email" value="<?= e($w['email']) ?>" required></div>
      <div>
        <label class="label" for="b-bn">Benutzername</label>
        <input class="input" id="b-bn" name="benutzername" value="<?= e($w['benutzername']) ?>" required autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="b-bn-hilfe">
        <p class="hilfe" id="b-bn-hilfe">Wird er geändert, meldet sich die Person mit dem neuen Namen an.</p>
      </div>
      <div>
        <label class="label" for="b-rolle">Rolle</label>
        <select class="select" id="b-rolle" name="rolle" data-rolle><?= optionen(['mitglied' => 'Mitglied', 'admin' => 'Administrator'], $w['rolle']) ?></select>
      </div>
      <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="checkbox" name="aktiv" value="1" class="size-4 accent-[var(--kbs-akzent)]" <?= $w['aktiv'] ? 'checked' : '' ?>> Aktiv – kann sich anmelden</label>
      <?php if (!$ichSelbst): ?>
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-minus/30 bg-minus/5 px-4 py-3 sm:col-span-2">
          <p class="min-w-0 flex-1 text-sm text-tinte">
            <span class="font-medium">Aus der KI Suite löschen</span><br>
            <span class="text-xs text-leise">Entfernt den Zugang endgültig und schickt eine Abschiedsmail. Geschäftsdaten bleiben erhalten; Zuständigkeiten werden geleert. Nur vorübergehend sperren? Dann „Aktiv“ abhaken.</span>
          </p>
          <button type="submit" name="loeschen" value="1" class="btn btn-gefahr btn-klein" formnovalidate
            data-bestaetigen="„<?= e($b['name']) ?>“ endgültig aus der KI Business Suite löschen? Die Person kann sich danach nicht mehr anmelden und bekommt eine Abschiedsmail. Das lässt sich nicht rückgängig machen.">Benutzer löschen</button>
        </div>
      <?php endif; ?>
      <p class="hilfe sm:col-span-2">Das Passwort ändert nur die Person selbst (Einstellungen → Mein Profil). Hat sie es vergessen, fordert sie auf der Anmeldeseite unter „Passwort ändern?“ ein neues per E-Mail an.</p>
    </div>
  </section>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Apps</h2><span class="text-xs text-leise">Übersicht und Einstellungen sind immer verfügbar</span></div>
    <fieldset class="karte-inhalt space-y-3" data-apps>
      <legend class="sr-only">Apps, die die Person nutzen darf</legend>
      <p class="text-sm text-text" data-hinweis-admin <?= $w['rolle'] === 'admin' ? '' : 'hidden' ?>>Administratoren dürfen immer alle Apps eurer Organisation nutzen. Die Auswahl gilt, wenn die Rolle „Mitglied“ ist.</p>
      <?php if ($orgApps === []): ?>
        <p class="text-sm text-leise">Für eure Organisation sind derzeit keine Apps freigeschaltet.</p>
      <?php else: ?>
        <div class="grid gap-2 sm:grid-cols-2">
          <?php foreach ($orgApps as $app): [$appName, $appText] = Apps::SCHALTBAR[$app]; ?>
            <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-linie bg-flaeche p-3 hover:border-akzent/60 has-[:checked]:border-akzent has-[:checked]:bg-akzent-hauch/40">
              <input type="checkbox" name="apps[]" value="<?= e($app) ?>" class="mt-0.5 size-4 shrink-0 accent-[var(--kbs-akzent)]"<?= in_array($app, $w['apps'], true) ? ' checked' : '' ?><?= Apps::braucht($app) !== [] ? ' data-braucht="' . e(implode(' ', Apps::braucht($app))) . '"' : '' ?>>
              <span class="min-w-0">
                <span class="block text-sm font-medium text-tinte"><?= e($appName) ?></span>
                <span class="block text-xs leading-snug text-leise"><?= e($appText) ?></span>
              </span>
            </label>
          <?php endforeach; ?>
        </div>
        <p class="hilfe">Neue Benutzer dürfen alle Apps nutzen – mit Ausnahme der Controlling-Bereiche, die du hier einzeln freigibst. Nicht angehakte Apps verschwinden für die Person aus dem Menü, auch der KI-Assistent greift dann nicht auf ihre Daten zu.</p>
      <?php endif; ?>
    </fieldset>
  </section>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Kommunikation</h2></div>
    <div class="karte-inhalt">
      <label class="flex items-start gap-2 text-sm"><input type="checkbox" name="postfach_org" value="1" class="mt-0.5 size-4 accent-[var(--kbs-akzent)]"<?= $w['postfach_org'] ? ' checked' : '' ?>> Darf das Postfach der Organisation lesen und daraus senden</label>
      <p class="hilfe">Das eigene Firmenpostfach nutzt jede Person immer selbst. Administratoren haben das Postfach der Organisation auch ohne Haken.</p>
      <label class="mt-4 flex items-start gap-2 text-sm"><input type="checkbox" name="brief_online" value="1" class="mt-0.5 size-4 accent-[var(--kbs-akzent)]"<?= $w['brief_online'] ? ' checked' : '' ?>> Darf Geschäftsbriefe über einen Briefdienst verschicken (kostenpflichtig)</label>
      <p class="hilfe">Administratoren dürfen das immer.</p>
    </div>
  </section>

  <div class="flex justify-end gap-2">
    <a class="btn btn-rand" href="<?= e(url('einstellungen/benutzer.php')) ?>">Abbrechen</a>
    <button class="btn btn-primaer">Speichern</button>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
