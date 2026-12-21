<?php
declare(strict_types=1);
// Workflow „Stichwort im Posteingang“: eigene Regeln anlegen, schalten und löschen, Treffer ansehen und erneut senden.
// Rechte wie am Postfach (lib/PosteingangWorkflow.php).
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$ichId = (int)$ich['benutzer']['id'];
$pw = new PosteingangWorkflow(db(), $ich['org_id']);
$konten = $pw->konten($ichId);
$eingabe = null;
$fehler = '';

if (istPost()) {
    csrfPruefen();
    $id = (int)($_POST['id'] ?? 0);
    try {
        switch ($_POST['aktion'] ?? '') {
            case 'speichern':
                $eingabe = $_POST;
                $neu = $pw->speichern($id ?: null, $_POST, $ichId);
                flash($id ? 'Workflow gespeichert.' : 'Workflow angelegt. Er ist noch ausgeschaltet.');
                umleiten('workflows/posteingang.php', ['id' => $neu]);
            case 'ein':
            case 'aus':
                $pw->schalten($id, $_POST['aktion'] === 'ein', $ichId);
                flash($_POST['aktion'] === 'ein' ? 'Workflow eingeschaltet. Es zählen nur Mails, die ab jetzt ankommen.' : 'Workflow ausgeschaltet.');
                break;
            case 'loeschen':
                $pw->loeschen($id, $ichId);
                flash('Workflow gelöscht.');
                break;
            case 'erneut':
                @set_time_limit(120);
                $pw->erneutSenden($id, $ichId);
                flash('Nachricht gesendet.');
                break;
        }
        umleiten('workflows/posteingang.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
        if ($eingabe === null) {
            flash($fehler, 'fehler');
            umleiten('workflows/posteingang.php');
        }
    }
}

$regeln = $pw->regeln($ichId);
$bearbeiten = isset($_GET['id']) ? $pw->regel((int)$_GET['id'], $ichId) : null;
$werte = $eingabe ?? $bearbeiten ?? [];
if ($eingabe === null && $bearbeiten !== null) {
    $werte['begriffe'] = implode(', ', PosteingangWorkflow::begriffe((string)$bearbeiten['begriffe']));
}
$w = static fn(string $feld, string $leer = ''): string => (string)($werte[$feld] ?? $leer);
$formularId = (int)($werte['id'] ?? 0);
$treffer = $pw->treffer($ichId);
$badge = ['offen' => 'badge-warn', 'gesendet' => 'badge-plus', 'fehler' => 'badge-minus', 'uebersprungen' => ''];

$titel = 'Posteingang-Workflows';
$app = 'workflows';
require __DIR__ . '/../includes/kopf.php';
?>
<nav class="mb-5 flex gap-2" aria-label="Workflows">
  <a class="btn btn-klein btn-rand" href="<?= e(url('workflows/index.php')) ?>">Läufe</a>
  <?php if ($ich['benutzer']['rolle'] === 'admin'): ?><a class="btn btn-klein btn-rand" href="<?= e(url('workflows/definitionen.php')) ?>">Definitionen</a><?php endif; ?>
  <a class="btn btn-klein btn-primaer" href="<?= e(url('workflows/posteingang.php')) ?>" aria-current="page">Posteingang</a>
</nav>
<p class="mb-5 text-justify text-sm text-leise hyphens-auto">Taucht eines der Suchwörter im Betreff oder Text einer neuen Mail auf, geht <strong>ohne weitere Rückfrage</strong> eine Nachricht an die eingetragene Adresse. Geprüft wird alle 10 Minuten (Cron <code>bin/workflow-posteingang.php</code>), höchstens <?= PosteingangWorkflow::JE_TAG ?> Nachrichten je Workflow und Tag. Automatische Antworten werden übergangen.</p>

<?php if ($regeln !== []): ?>
<section class="karte mb-5">
  <div class="karte-kopf"><h2 class="karte-titel">Meine Workflows</h2></div>
  <ul class="divide-y divide-linie">
    <?php foreach ($regeln as $r): ?>
      <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3">
        <span class="min-w-0">
          <span class="block font-medium text-tinte"><?= e($r['name']) ?> <span class="badge <?= $r['aktiv'] ? 'badge-plus' : '' ?>"><?= $r['aktiv'] ? 'eingeschaltet' : 'ausgeschaltet' ?></span></span>
          <span class="block text-xs text-leise"><?= e(PosteingangWorkflow::POSTFAECHER[$r['postfach']]) ?> · sucht <?= e(kurz(implode(', ', PosteingangWorkflow::begriffe((string)$r['begriffe'])), 80)) ?> · an <?= e($r['empfaenger']) ?><?= $r['geprueft_am'] ? ' · zuletzt geprüft ' . e(date('d.m.Y H:i', strtotime($r['geprueft_am']))) : '' ?></span>
          <?php if ($r['aktiv'] && (string)$r['fehler'] !== ''): ?><span class="block text-xs text-minus" role="alert">Hinweis: <?= e($r['fehler']) ?></span><?php endif; ?>
        </span>
        <form method="post" class="flex flex-wrap gap-2">
          <?= csrfFeld() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
          <button class="btn btn-rand btn-klein" name="aktion" value="<?= $r['aktiv'] ? 'aus' : 'ein' ?>"><?= $r['aktiv'] ? 'Ausschalten' : 'Einschalten' ?></button>
          <a class="btn btn-rand btn-klein" href="<?= e(url('workflows/posteingang.php', ['id' => $r['id']])) ?>">Bearbeiten</a>
          <button class="btn btn-gefahr btn-klein" name="aktion" value="loeschen" data-bestaetigen="Workflow „<?= e($r['name']) ?>“ samt Trefferliste löschen?">Löschen</button>
        </form>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<section class="karte mb-5">
  <div class="karte-kopf"><h2 class="karte-titel"><?= $formularId ? 'Workflow bearbeiten' : 'Neuer Workflow' ?></h2></div>
  <?php if ($konten === []): ?>
    <div class="p-5"><div class="leer">Kein Postfach verfügbar. Richtet unter Mein Profil euer Firmenpostfach ein oder lasst einen Administrator das Postfach der Organisation mit IMAP-Server einrichten.</div></div>
  <?php else: ?>
  <form method="post" class="karte-inhalt grid max-w-3xl gap-4">
    <?= csrfFeld() ?><input type="hidden" name="id" value="<?= $formularId ?>">
    <?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler" role="alert"><?= e($fehler) ?></div><?php endif; ?>
    <div><label class="label" for="pe-name">Name</label><input class="input" id="pe-name" name="name" maxlength="100" required value="<?= e($w('name')) ?>"></div>
    <div><label class="label" for="pe-postfach">Postfach</label>
      <select class="input" id="pe-postfach" name="postfach">
        <?php foreach ($konten as $k => $konto): ?><option value="<?= e($k) ?>"<?= $w('postfach') === $k ? ' selected' : '' ?>><?= e(PosteingangWorkflow::POSTFAECHER[$k] . ' (' . $konto['adresse'] . ')') ?></option><?php endforeach; ?>
      </select>
      <p class="hilfe mt-1">Überwacht wird nur der Posteingang. Gesendet wird von demselben Postfach.</p></div>
    <div><label class="label" for="pe-begriffe">Suchwörter</label><input class="input" id="pe-begriffe" name="begriffe" required value="<?= e($w('begriffe')) ?>" placeholder="Kündigung, Reklamation, Mahnung">
      <p class="hilfe mt-1">Mehrere durch Komma trennen, eines genügt. Groß- und Kleinschreibung spielt keine Rolle.</p></div>
    <div><label class="label" for="pe-absender">Nur von Absender (freiwillig)</label><input class="input" id="pe-absender" name="absender" maxlength="150" value="<?= e($w('absender')) ?>" placeholder="@firma.de"></div>
    <div><label class="label" for="pe-empfaenger">Nachricht an</label><input class="input" type="email" id="pe-empfaenger" name="empfaenger" required value="<?= e($w('empfaenger')) ?>"></div>
    <div><label class="label" for="pe-betreff">Betreff</label><input class="input" id="pe-betreff" name="betreff" maxlength="200" required value="<?= e($w('betreff', 'Neue Mail mit „{suchwort}“')) ?>"></div>
    <div><label class="label" for="pe-text">Text</label><textarea class="textarea min-h-40" id="pe-text" name="text" rows="6" maxlength="2000" required><?= e($w('text', "Guten Tag,\n\nam {datum} ist eine Mail von {absender} mit dem Betreff „{betreff}“ eingegangen.")) ?></textarea>
      <p class="hilfe mt-1">Platzhalter: <?php foreach (PosteingangWorkflow::PLATZHALTER as $ph => $was): ?><code><?= e($ph) ?></code> <?= e($was) ?>; <?php endforeach; ?> der Inhalt der gefundenen Mail wird nicht mitgeschickt.</p></div>
    <div class="flex flex-wrap justify-end gap-2">
      <?php if ($formularId): ?><a class="btn btn-rand" href="<?= e(url('workflows/posteingang.php')) ?>">Abbrechen</a><?php endif; ?>
      <button class="btn btn-primaer" name="aktion" value="speichern"><?= $formularId ? 'Speichern' : 'Anlegen' ?></button>
    </div>
  </form>
  <?php endif; ?>
</section>

<section class="karte">
  <div class="karte-kopf"><h2 class="karte-titel">Treffer</h2></div>
  <?php if ($treffer === []): ?>
    <div class="p-5"><div class="leer">Noch keine Treffer.</div></div>
  <?php else: ?>
  <ul class="divide-y divide-linie">
    <?php foreach ($treffer as $t): ?>
      <li class="flex flex-wrap items-start justify-between gap-3 px-5 py-3">
        <span class="min-w-0 break-words">
          <span class="block font-medium text-tinte"><?= e(kurz((string)$t['betreff'], 80)) ?></span>
          <span class="block text-xs text-leise"><?= e($t['absender']) ?></span>
          <span class="block text-xs text-leise"><?= e($t['regel_name']) ?> · Suchwort „<?= e($t['suchwort']) ?>“ · erkannt <?= e(date('d.m.Y H:i', strtotime($t['erstellt_am']))) ?></span>
          <?php if ((string)$t['meldung'] !== ''): ?><span class="mt-1 block text-xs text-leise"><?= e($t['meldung']) ?></span><?php endif; ?>
        </span>
        <span class="flex flex-wrap items-center gap-2">
          <span class="badge <?= $badge[$t['status']] ?>"><?= e(PosteingangWorkflow::STATUS[$t['status']]) ?></span>
          <?php if ($t['status'] === 'fehler'): ?>
            <form method="post"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= (int)$t['id'] ?>"><button class="btn btn-rand btn-klein" name="aktion" value="erneut">Erneut versuchen</button></form>
          <?php endif; ?>
        </span>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
