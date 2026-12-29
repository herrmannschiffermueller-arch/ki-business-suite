<?php
declare(strict_types=1);
// Workflow „Stichwort im Posteingang“: eigene Regeln anlegen, schalten und löschen; Treffer ansehen, freigeben oder verwerfen.
// Rechte wie am Postfach (lib/PosteingangWorkflow.php).
require_once __DIR__ . '/../includes/bootstrap.php';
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
            case 'senden':
                @set_time_limit(120);
                $pw->freigeben($id, $ichId);
                flash('Nachricht gesendet.');
                break;
            case 'verwerfen':
                $pw->verwerfen($id, $ichId);
                flash('Treffer verworfen. Es wird nichts gesendet.');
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
<p class="mb-5 text-justify text-sm text-leise hyphens-auto">Taucht eines der Suchwörter im Betreff oder Text einer neuen Mail auf, entsteht ein Treffer mit der fertigen Nachricht. Gesendet wird sie <strong>erst, wenn ihr sie angesehen und freigegeben habt</strong>. Geprüft wird alle 5 Minuten (Cron <code>bin/cron.php laufend</code>), höchstens <?= PosteingangWorkflow::JE_TAG ?> Nachrichten je Workflow und Tag. Automatische Antworten werden übergangen.</p>

<?php $wartend = array_values(array_filter($treffer, fn($t) => $t['status'] === 'offen')); ?>
<?php if ($wartend !== []): ?>
<section class="karte mb-5 min-w-0">
  <div class="karte-kopf"><h2 class="karte-titel">Wartet auf Freigabe</h2><span class="badge badge-warn"><?= count($wartend) ?></span></div>
  <ul class="divide-y divide-linie">
    <?php foreach ($wartend as $t): $v = $pw->vorschau((int)$t['id'], $ichId); ?>
      <li class="grid gap-3 px-5 py-4 [&>*]:min-w-0 lg:grid-cols-[minmax(0,16rem)_auto_minmax(0,1fr)]">
        <div class="break-words text-sm">
          <p class="text-leise">Eingegangene Mail</p>
          <p class="font-medium text-tinte"><?= e(kurz((string)$t['betreff'], 80)) ?></p>
          <p class="text-leise"><?= e($t['absender']) ?></p>
          <p class="mt-1 text-leise"><?= e($t['regel_name']) ?> · Suchwort „<?= e($t['suchwort']) ?>“ · <?= e(date('d.m.Y H:i', strtotime($t['erstellt_am']))) ?></p>
        </div>
        <svg class="size-5 shrink-0 self-center justify-self-center text-leise rotate-90 lg:rotate-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        <div class="break-words rounded-lg border border-linie bg-papier p-4 text-sm">
          <p class="text-leise">Diese Nachricht wird gesendet an <strong class="text-tinte"><?= e($v['an']) ?></strong></p>
          <p class="mt-2 font-medium text-tinte"><?= e($v['betreff']) ?></p>
          <p class="mt-1 whitespace-pre-line text-tinte"><?= e($v['text']) ?></p>
          <form method="post" class="mt-3 flex flex-wrap justify-end gap-2">
            <?= csrfFeld() ?><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
            <button class="btn btn-geist" name="aktion" value="verwerfen">Verwerfen</button>
            <button class="btn btn-primaer" name="aktion" value="senden">Nachricht senden</button>
          </form>
        </div>
      </li>
    <?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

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
  <?php if (count($treffer) === count($wartend)): ?>
    <div class="p-5"><div class="leer"><?= $wartend === [] ? 'Noch keine Treffer.' : 'Noch nichts gesendet oder verworfen.' ?></div></div>
  <?php else: ?>
  <ul class="divide-y divide-linie">
    <?php foreach (array_filter($treffer, fn($t) => $t['status'] !== 'offen') as $t): ?>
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
