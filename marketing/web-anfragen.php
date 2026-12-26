<?php
declare(strict_types=1);
// Web-Anfragen: überwachte Webseiten einrichten (Administratoren), erkannte Anfragen prüfen und übernehmen (lib/WebAnfragen.php).
require __DIR__ . '/_marketing.php';
$ichId = (int)$ich['benutzer']['id'];
$wa = new WebAnfragen(db(), $ich['org_id']);
$fehler = '';
$eingabe = null;
$probe = null;
$probeDomain = '';
$offen = 0;

if (istPost()) {
    csrfPruefen();
    $id = (int)($_POST['id'] ?? 0);
    $aktion = (string)($_POST['aktion'] ?? '');
    try {
        switch ($aktion) {
            case 'speichern':
                $eingabe = $_POST;
                $neu = $wa->speichern($id ?: null, $_POST, $ichId);
                flash($id ? 'Webseite gespeichert.' : 'Webseite angelegt. Sie ist noch ausgeschaltet: erst testen, dann einschalten.');
                umleiten('marketing/web-anfragen.php', ['id' => $neu]);
            case 'ein':
            case 'aus':
                @set_time_limit(120);
                $wa->schalten($id, $aktion === 'ein', $ichId);
                flash($aktion === 'ein' ? 'Eingeschaltet. Es zählen nur Mails, die ab jetzt ankommen.' : 'Ausgeschaltet.');
                break;
            case 'loeschen':
                $wa->loeschen($id, $ichId);
                flash('Webseite samt Anfrageliste gelöscht. Die Einträge im CRM bleiben.');
                break;
            case 'testen':
                @set_time_limit(120);
                $probe = $wa->testen($id, $ichId);
                $probeDomain = (string)$wa->webseite($id)['domain'];
                break;
            case 'uebernehmen':
                $offen = $id;
                @set_time_limit(120);
                $wa->uebernehmen($id, $_POST, $ichId);
                flash('Ins CRM übernommen.');
                break;
            case 'verwerfen':
                $wa->verwerfen($id, $ichId);
                flash('Anfrage verworfen.');
                break;
            case 'erneut':
                @set_time_limit(120);
                $wa->erneutSenden($id, $ichId);
                flash('Bestätigung gesendet.');
                break;
        }
        if ($aktion !== 'testen') {
            umleiten('marketing/web-anfragen.php');
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$seiten = $wa->webseiten($ichId);
$konten = $istAdmin ? $wa->konten($ichId) : [];
$personen = [];
if ($istAdmin) {
    foreach ((new Benutzer(db(), $ich['org_id']))->liste() as $b) {
        if ((int)$b['aktiv'] === 1) {
            $personen[(int)$b['id']] = (string)$b['name'];
        }
    }
}
$bearbeiten = $istAdmin && isset($_GET['id']) ? $wa->webseite((int)$_GET['id']) : null;
$werte = $eingabe ?? $bearbeiten ?? [];
if ($eingabe === null && $bearbeiten !== null) {
    $werte['begriffe'] = implode(', ', PosteingangWorkflow::begriffe((string)$bearbeiten['begriffe']));
}
$w = static fn(string $feld, string $leer = ''): string => (string)($werte[$feld] ?? $leer);
$formularId = (int)($werte['id'] ?? 0);
$anfragen = $wa->anfragen($ichId);
$badge = ['neu' => '', 'pruefen' => 'badge-warn', 'uebernommen' => 'badge-plus', 'verworfen' => ''];

$titel = 'Web-Anfragen';
$unter = 'web-anfragen';
require __DIR__ . '/../includes/kopf.php';
?>
<div class="max-w-4xl space-y-5">
  <p class="max-w-prose text-sm text-leise">Anfragen aus dem Kontaktformular eurer Webseite kommen als E-Mail an. KBS erkennt sie im Postfach, lässt die KI prüfen, ob jemand etwas kaufen möchte, und trägt sie als Verkaufschance mit 10 % ins CRM ein. Der Anfragende erhält eine Eingangsbestätigung. Geprüft wird alle 5 Minuten.</p>
  <?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler" role="alert"><?= e($fehler) ?></div><?php endif; ?>

  <?php if ($probe !== null): ?>
  <section class="karte" aria-live="polite">
    <div class="karte-kopf"><h2 class="karte-titel">Test für <?= e($probeDomain) ?></h2></div>
    <?php if ($probe === []): ?>
      <div class="p-5"><div class="leer">Unter den letzten 50 Mails im Posteingang passt keine. Prüft, ob die Formular-Mail die Domain und eines der Stichwörter enthält.</div></div>
    <?php else: ?>
      <p class="px-5 pt-4 text-sm text-leise">Diese Mails würde KBS an die KI geben. Es wurde nichts eingetragen und nichts gesendet.</p>
      <ul class="divide-y divide-linie">
        <?php foreach ($probe as $p): ?>
          <li class="px-5 py-3 break-words"><span class="block font-medium text-tinte"><?= e(kurz($p['betreff'], 80)) ?></span><span class="block text-xs text-leise"><?= e($p['absender']) ?> · Stichwort „<?= e($p['stichwort']) ?>“</span></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($anfragen !== [] || !$istAdmin): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Anfragen</h2></div>
    <?php if ($anfragen === []): ?>
      <div class="p-5"><div class="leer"><?= $seiten === [] ? 'Euch ist keine Webseite zugeordnet. Ein Administrator richtet das ein.' : 'Noch keine Anfragen.' ?></div></div>
    <?php else: ?>
    <ul class="divide-y divide-linie">
      <?php foreach ($anfragen as $z): $zid = (int)$z['id']; $name = trim($z['vorname'] . ' ' . $z['nachname']); $eigen = $offen === $zid && $fehler !== ''; ?>
        <li class="px-5 py-3 break-words">
          <div class="flex flex-wrap items-start justify-between gap-3">
            <span class="min-w-0">
              <span class="block font-medium text-tinte"><?= e($name !== '' ? $name : kurz((string)$z['betreff'], 80)) ?></span>
              <span class="block text-xs text-leise"><?= e((string)($z['email'] ?: $z['absender'])) ?> · <?= e($z['domain']) ?> · <?= e(date('d.m.Y H:i', strtotime((string)$z['erstellt_am']))) ?></span>
              <?php if ((string)$z['anliegen'] !== ''): ?><span class="mt-1 block text-sm"><?= e($z['anliegen']) ?></span><?php endif; ?>
              <?php if ((string)$z['meldung'] !== ''): ?><span class="mt-1 block text-xs text-leise"><?= e($z['meldung']) ?></span><?php endif; ?>
            </span>
            <span class="flex flex-wrap items-center gap-2">
              <span class="badge <?= $badge[$z['status']] ?>"><?= e(WebAnfragen::STATUS[$z['status']]) ?></span>
              <?php if ($z['status'] === 'uebernommen' && $z['chance_id']): ?><a class="btn btn-rand btn-klein" href="<?= e(url('crm/ansehen.php', ['id' => (int)$z['chance_id']])) ?>">Zur Chance</a><?php endif; ?>
              <?php if ($z['status'] === 'uebernommen' && $z['bestaetigung'] === 'fehler'): ?>
                <form method="post"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= $zid ?>"><button class="btn btn-rand btn-klein" name="aktion" value="erneut">Bestätigung erneut senden</button></form>
              <?php endif; ?>
              <?php if ($z['status'] === 'pruefen'): ?>
                <form method="post"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= $zid ?>"><button class="btn btn-geist btn-klein" name="aktion" value="verwerfen">Verwerfen</button></form>
              <?php endif; ?>
            </span>
          </div>
          <?php if ($z['status'] === 'pruefen' || ($z['status'] === 'verworfen' && (string)$z['auszug'] !== '')): ?>
          <details class="mt-2"<?= $eigen ? ' open' : '' ?>>
            <summary class="cursor-pointer text-sm font-medium text-tinte">Mail ansehen und übernehmen</summary>
            <pre class="mt-2 max-h-64 overflow-auto whitespace-pre-wrap break-words rounded-lg border border-linie p-3 font-sans text-sm"><?= e((string)$z['auszug']) ?></pre>
            <form method="post" class="mt-3 grid gap-3 sm:grid-cols-2">
              <?= csrfFeld() ?><input type="hidden" name="id" value="<?= $zid ?>">
              <div><label class="label" for="v-<?= $zid ?>">Vorname</label><input class="input" id="v-<?= $zid ?>" name="vorname" maxlength="100" value="<?= e($eigen ? (string)($_POST['vorname'] ?? '') : (string)$z['vorname']) ?>"></div>
              <div><label class="label" for="n-<?= $zid ?>">Nachname</label><input class="input" id="n-<?= $zid ?>" name="nachname" maxlength="100" required value="<?= e($eigen ? (string)($_POST['nachname'] ?? '') : (string)$z['nachname']) ?>"></div>
              <div><label class="label" for="f-<?= $zid ?>">Firma</label><input class="input" id="f-<?= $zid ?>" name="firma" maxlength="150" value="<?= e($eigen ? (string)($_POST['firma'] ?? '') : (string)$z['firma']) ?>"></div>
              <div><label class="label" for="e-<?= $zid ?>">E-Mail</label><input class="input" type="email" id="e-<?= $zid ?>" name="email" maxlength="200" required value="<?= e($eigen ? (string)($_POST['email'] ?? '') : (string)$z['email']) ?>"></div>
              <label class="flex min-h-11 items-center gap-2 text-sm sm:col-span-2"><input type="checkbox" name="bestaetigen" value="1"<?= !$eigen || !empty($_POST['bestaetigen']) ? ' checked' : '' ?>> Eingangsbestätigung an diese Adresse senden</label>
              <div class="sm:col-span-2"><button class="btn btn-primaer" name="aktion" value="uebernehmen">Ins CRM übernehmen</button></div>
            </form>
          </details>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if ($istAdmin): ?>
  <?php if ($seiten !== []): ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Webseiten</h2></div>
    <ul class="divide-y divide-linie">
      <?php foreach ($seiten as $s): ?>
        <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3">
          <span class="min-w-0 break-words">
            <span class="block font-medium text-tinte"><?= e($s['domain']) ?> <span class="badge <?= $s['aktiv'] ? 'badge-plus' : '' ?>"><?= $s['aktiv'] ? 'eingeschaltet' : 'ausgeschaltet' ?></span></span>
            <span class="block text-xs text-leise"><?= e(PosteingangWorkflow::POSTFAECHER[$s['postfach']]) ?> · zuständig: <?= e($personen[(int)$s['verantwortlich_id']] ?? 'niemand') ?><?= $s['geprueft_am'] ? ' · zuletzt geprüft ' . e(date('d.m.Y H:i', strtotime((string)$s['geprueft_am']))) : '' ?></span>
            <?php if ($s['aktiv'] && (string)$s['fehler'] !== ''): ?><span class="block text-xs text-minus" role="alert">Hinweis: <?= e($s['fehler']) ?></span><?php endif; ?>
          </span>
          <form method="post" class="flex flex-wrap gap-2">
            <?= csrfFeld() ?><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
            <button class="btn btn-rand btn-klein" name="aktion" value="testen">Testen</button>
            <button class="btn btn-rand btn-klein" name="aktion" value="<?= $s['aktiv'] ? 'aus' : 'ein' ?>"><?= $s['aktiv'] ? 'Ausschalten' : 'Einschalten' ?></button>
            <a class="btn btn-rand btn-klein" href="<?= e(url('marketing/web-anfragen.php', ['id' => $s['id']])) ?>#webseite">Bearbeiten</a>
            <button class="btn btn-gefahr btn-klein" name="aktion" value="loeschen" data-bestaetigen="<?= e($s['domain']) ?> samt Anfrageliste löschen? Die Einträge im CRM bleiben.">Löschen</button>
          </form>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>

  <section class="karte" id="webseite">
    <div class="karte-kopf"><h2 class="karte-titel"><?= $formularId ? 'Webseite bearbeiten' : 'Neue Webseite' ?></h2></div>
    <?php if ($konten === []): ?>
      <div class="p-5"><div class="leer">Kein Postfach verfügbar. Richtet unter Marketing → Postfach einen Eingangsserver (IMAP) ein oder unter Mein Profil euer Firmenpostfach.</div></div>
    <?php else: ?>
    <form method="post" class="karte-inhalt grid max-w-3xl gap-4">
      <?= csrfFeld() ?><input type="hidden" name="id" value="<?= $formularId ?>">
      <div><label class="label" for="wa-url">Adresse der Webseite</label><input class="input" id="wa-url" name="url" maxlength="200" required value="<?= e($w('url')) ?>" placeholder="www.muster.de">
        <p class="hilfe mt-1">Geprüft werden nur Mails, in denen diese Domain vorkommt.</p></div>
      <div><label class="label" for="wa-postfach">Postfach, in dem die Formular-Mails ankommen</label>
        <select class="input" id="wa-postfach" name="postfach">
          <?php foreach ($konten as $k => $konto): ?><option value="<?= e($k) ?>"<?= $w('postfach') === $k ? ' selected' : '' ?>><?= e(PosteingangWorkflow::POSTFAECHER[$k] . ' (' . $konto['adresse'] . ')') ?></option><?php endforeach; ?>
        </select></div>
      <div><label class="label" for="wa-person">Zuständige Person</label>
        <select class="input" id="wa-person" name="verantwortlich_id" required>
          <?php foreach ($personen as $pid => $pname): ?><option value="<?= $pid ?>"<?= (int)$w('verantwortlich_id', (string)$ichId) === $pid ? ' selected' : '' ?>><?= e($pname) ?></option><?php endforeach; ?>
        </select>
        <p class="hilfe mt-1">Steht an der Verkaufschance, sieht die Anfragen und wird per E-Mail benachrichtigt.</p></div>
      <div><label class="label" for="wa-begriffe">Stichwörter</label><input class="input" id="wa-begriffe" name="begriffe" required value="<?= e($w('begriffe', implode(', ', WebAnfragen::BEGRIFFE))) ?>">
        <p class="hilfe mt-1">Mehrere durch Komma trennen, eines genügt.</p></div>
      <div><label class="label" for="wa-betreff">Betreff der Bestätigung</label><input class="input" id="wa-betreff" name="betreff" maxlength="200" required value="<?= e($w('betreff', WebAnfragen::BETREFF)) ?>"></div>
      <div><label class="label" for="wa-text">Text der Bestätigung</label><textarea class="textarea min-h-40" id="wa-text" name="text" rows="7" maxlength="2000" required><?= e($w('text', WebAnfragen::TEXT)) ?></textarea>
        <p class="hilfe mt-1">Platzhalter: <?php foreach (WebAnfragen::PLATZHALTER as $ph => $was): ?><code><?= e($ph) ?></code> <?= e($was) ?>; <?php endforeach; ?>die Signatur der zuständigen Person wird angehängt.</p></div>
      <div class="flex flex-wrap justify-end gap-2">
        <?php if ($formularId): ?><a class="btn btn-rand" href="<?= e(url('marketing/web-anfragen.php')) ?>">Abbrechen</a><?php endif; ?>
        <button class="btn btn-primaer" name="aktion" value="speichern"><?= $formularId ? 'Speichern' : 'Anlegen' ?></button>
      </div>
    </form>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
