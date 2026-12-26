<?php
declare(strict_types=1);
// Neue E-Mail, Antwort oder Weiterleitung. Vorschau und Versand laufen über api.php, damit bei Fehlern nichts verloren geht.
require __DIR__ . '/_kommunikation.php';

if ($konto === null) {
    umleiten('kommunikation/index.php');
}
$art = (string)($_GET['art'] ?? 'neu');
if (!isset(Kommunikation::ARTEN[$art])) {
    $art = 'neu';
}
$uid = (int)($_GET['uid'] ?? 0);
$original = null;
$w = ['an' => (string)($_GET['an'] ?? ''), 'cc' => '', 'betreff' => ''];
if ($art !== 'neu') {
    try {
        $original = Kommunikation::lesen($konto, $ordner, $uid);
    } catch (RuntimeException | EingabeFehler $ex) {
        flash(postfachMeldung($ex), 'fehler');
        umleiten('kommunikation/index.php', ['konto' => $kontoWahl, 'ordner' => $ordner]);
    }
    $w = Kommunikation::vorbelegung($art, $original, $konto['adresse']);
}
// Aus einer Anfrage (Einkauf): Empfänger, Betreff und gespeicherten Entwurf übernehmen
$text = '';
$sofort = false; // Vorschau gleich öffnen
if ($art === 'neu' && ($anfrageId = (int)($_GET['anfrage'] ?? 0)) > 0 && appAn('anfragen')) {
    $g = (new Anfragen(db(), $ich['org_id']))->angebot($anfrageId);
    if ($g !== null) {
        $lieferant = (new Lieferanten(db(), $ich['org_id']))->lieferant((int)$g['kontakt_id']);
        $w = ['an' => (string)($lieferant['email'] ?? ''), 'cc' => '', 'betreff' => (string)$g['entwurf_betreff']];
        $text = Anfragen::ohneGruss((string)$g['entwurf_text']);
        $sofort = $w['an'] !== '' && $w['betreff'] !== '' && $text !== '';
    }
}
// Aus einer Bestellung (Einkauf): ebenso mit der gespeicherten Bestell- oder Verzugsmail
$bestellung = $art === 'neu' && (int)($_GET['bestellung'] ?? 0) > 0 && appAn('bestellungen')
    ? (new Bestellungen(db(), $ich['org_id']))->nachId((int)$_GET['bestellung']) : null;
if ($bestellung !== null && in_array($bestellung['status'], Bestellungen::MAIL_STATUS, true)) {
    // Auch leere, ältere oder von Hand geänderte Entwürfe gehen nie ohne die bestellten Positionen raus
    $positionen = (new Bestellungen(db(), $ich['org_id']))->positionen((int)$bestellung['id']);
    $mail = Bestellungen::versandMail($bestellung, $positionen, (string)$ich['benutzer']['name']);
    $w = ['an' => (string)$bestellung['email'], 'cc' => '', 'betreff' => $mail['betreff']];
    $text = Anfragen::ohneGruss($mail['text']);
    $sofort = $w['an'] !== '' && $w['betreff'] !== '' && $text !== '';
} else {
    $bestellung = null;
}
$kiAn = Kommunikation::kiVerfuegbar($ich['org']);
$mitKontakten = appAn('kontakte');
$mitMailart = $art === 'neu' && $bestellung === null && appAn('rechnungen');

$titel = Kommunikation::ARTEN[$art];
$zusatzSkripte = ['js/formateditor.js', 'js/kommunikation.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<p class="mb-4 text-sm"><a class="text-akzent-lesbar underline" href="<?= e($bestellung !== null ? url('bestellungen/ansehen.php', ['id' => $bestellung['id']]) : ($original !== null ? url('kommunikation/ansehen.php', ['konto' => $kontoWahl, 'ordner' => $ordner, 'uid' => $uid]) : url('kommunikation/index.php', ['konto' => $kontoWahl]))) ?>">← Zurück</a></p>
<noscript><div class="hinweis hinweis-fehler mb-5 max-w-3xl">Zum Schreiben und Senden muss JavaScript eingeschaltet sein.</div></noscript>
<form id="schreiben" class="max-w-3xl space-y-5" method="post" action="<?= e(url('kommunikation/api.php')) ?>" enctype="multipart/form-data"<?= $sofort ? ' data-vorschau-sofort' : '' ?>>
  <?= csrfFeld() ?>
  <input type="hidden" name="art" value="<?= e($art) ?>"><input type="hidden" name="ordner" value="<?= e($ordner) ?>"><input type="hidden" name="uid" value="<?= $uid ?>">
  <?php if ($bestellung !== null): ?><input type="hidden" name="bestellung" value="<?= (int)$bestellung['id'] ?>"><?php endif; ?>
  <section class="karte">
    <div class="karte-inhalt grid gap-4">
      <div>
        <label class="label" for="k-konto">Von</label>
        <?php if ($art === 'neu' && count($konten) > 1): ?>
          <select class="select" id="k-konto" name="konto"><?= optionen(array_map(static fn(array $k): string => $k['name'] . ' <' . $k['adresse'] . '>', $konten), $kontoWahl) ?></select>
        <?php else: ?>
          <input type="hidden" name="konto" value="<?= e($kontoWahl) ?>">
          <p class="text-sm" id="k-konto"><?= e($konto['name'] . ' <' . $konto['adresse'] . '>') ?></p>
        <?php endif; ?>
      </div>
      <?php if ($mitMailart): ?>
        <div>
          <label class="label" for="k-mailart">Art der E-Mail</label>
          <select class="select" id="k-mailart" name="mailart" aria-describedby="k-mailart-hilfe"><?= optionen(Kommunikation::MAILARTEN, 'geschaeft') ?></select>
          <p class="hilfe" id="k-mailart-hilfe">Nach einer Rechnungsmail öffnet sich die neue Rechnung zum Bestätigen.</p>
        </div>
      <?php endif; ?>
      <?php foreach (['an' => 'An', 'cc' => 'Kopie (CC)'] as $feld => $name): ?>
        <div>
          <label class="label" for="k-<?= $feld ?>"><?= $name ?></label>
          <input class="input" id="k-<?= $feld ?>" name="<?= $feld ?>" value="<?= e($w[$feld]) ?>" maxlength="2000" autocomplete="off" autocapitalize="none" spellcheck="false"<?= $feld === 'an' ? ' required' : '' ?><?= $mitKontakten ? ' data-adressen' : '' ?>>
          <div class="mt-1 flex flex-wrap gap-1.5" data-vorschlaege="k-<?= $feld ?>" aria-live="polite"></div>
        </div>
      <?php endforeach; ?>
      <p class="hilfe -mt-2">Mehrere Adressen mit Komma trennen.</p>
      <div><label class="label" for="k-betreff">Betreff</label><input class="input" id="k-betreff" name="betreff" value="<?= e($w['betreff']) ?>" maxlength="250" required></div>
    </div>
  </section>

  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">KI-Entwurf</h2></div>
    <div class="karte-inhalt">
      <?php if ($kiAn): ?>
        <label class="label" for="k-stichworte">Stichworte: Was soll drinstehen?</label>
        <textarea class="textarea min-h-16" id="k-stichworte" name="stichworte" maxlength="2000"></textarea>
        <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
          <p class="hilfe m-0 max-w-md">Beim Klick gehen <?= $original !== null ? 'die ursprüngliche E-Mail, ' : '' ?>deine Stichworte und dein Text an das KI-Modell eurer Organisation. Gesendet wird dabei nichts.</p>
          <button type="button" class="btn btn-rand" data-entwurf>Entwurf erstellen</button>
        </div>
      <?php else: ?>
        <p class="text-sm text-leise">Für Entwürfe braucht eure Organisation einen KI-Zugang (Einstellungen → KI-Assistent). Schreiben und Senden geht auch ohne.</p>
      <?php endif; ?>
    </div>
  </section>

  <section class="karte">
    <div class="karte-inhalt grid gap-4">
      <div>
        <label class="label" for="k-text">Text</label>
        <textarea class="textarea min-h-64" id="k-text" name="text" data-formatiert<?= $art !== 'weiter' ? ' required' : '' ?>><?= e(Formattext::fuerEditor($text)) ?></textarea>
        <p class="hilfe">Grußformel und Signatur hängt die Suite automatisch an<?= $original !== null ? ', darunter steht die ursprüngliche E-Mail' : '' ?>.</p>
      </div>
      <div>
        <label class="label" for="k-dateien">Anhänge</label>
        <input class="input h-auto py-2" type="file" id="k-dateien" name="dateien[]" multiple>
        <p class="hilfe">Zusammen höchstens 20 MB.</p>
      </div>
      <?php if ($art === 'weiter' && $original['anhaenge'] !== []): ?>
        <fieldset class="grid gap-1.5">
          <legend class="label">Anhänge der ursprünglichen E-Mail</legend>
          <?php foreach ($original['anhaenge'] as $nr => $a): ?>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="original_anhaenge[]" value="<?= $nr ?>" checked class="size-4 accent-[var(--kbs-akzent)]"> <?= e($a['name']) ?></label>
          <?php endforeach; ?>
        </fieldset>
      <?php endif; ?>
    </div>
  </section>

  <div class="hinweis hinweis-fehler hidden" role="alert" data-fehler></div>
  <?php // „Vorschau“ steht zuerst: Die Eingabetaste in einem Feld löst den ersten Knopf aus und darf nie sofort senden. ?>
  <div class="flex flex-wrap justify-end gap-2"><button type="submit" class="btn btn-primaer">Vorschau</button><button type="submit" class="btn btn-rand" data-direkt>Direkt senden</button></div>
</form>

<dialog id="vorschau" class="m-auto w-[min(44rem,95vw)] rounded-xl border border-linie bg-flaeche p-0 backdrop:bg-black/40" aria-labelledby="vorschau-titel">
  <div class="karte-kopf"><h2 class="karte-titel" id="vorschau-titel">Vorschau</h2><button type="button" class="btn btn-geist btn-klein" data-zurueck>Schließen</button></div>
  <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 border-b border-linie px-5 py-3 text-sm" data-kopf></dl>
  <iframe class="block h-[50vh] w-full bg-white" title="Vorschau der E-Mail" sandbox></iframe>
  <div class="hinweis hinweis-fehler mx-5 mt-3 hidden" role="alert" data-sendefehler></div>
  <div class="flex justify-end gap-2 border-t border-linie px-5 py-3">
    <button type="button" class="btn btn-rand" data-zurueck>Weiter bearbeiten</button>
    <button type="button" class="btn btn-primaer" data-senden>Jetzt senden</button>
  </div>
</dialog>
<?php require __DIR__ . '/../includes/fuss.php';
