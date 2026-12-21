<?php
declare(strict_types=1);
// Datensicherung: Stände vom Abmelden ansehen und mit dem eigenen Passwort zurückspielen (Datensicherung) und alle Daten
// der eigenen Organisation als ZIP herunterladen (Selbst-Export nach AGB § 12 Abs. 2, OrgExport).
// Die Organisation kommt aus der Anmeldung, nie aus dem Formular.
require __DIR__ . '/_einstellungen.php';
adminPflicht();
$orgId = (int)$ich['org_id'];
$sicherung = new Datensicherung(db(), $orgId);
$fehler = '';
$gewaehlt = is_string($_REQUEST['datei'] ?? null) ? $_REQUEST['datei'] : '';

if (istPost()) {
    csrfPruefen();
    if (($_POST['aktion'] ?? '') === 'fortsetzen') {
        Datensicherung::fortsetzen($orgId);
        flash('Die Automatisierungen laufen wieder.');
        umleiten('einstellungen/datensicherung.php');
    }
    if (($_POST['aktion'] ?? '') === 'export') {
        try {
            @set_time_limit(300);
            ignore_user_abort(true); // bricht der Browser ab, läuft das Aufräumen trotzdem
            $export = OrgExport::fuerAdministrator(db(), $orgId, (int)$ich['benutzer']['id'], (string)($_POST['passwort'] ?? ''));
            try {
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="' . $export['name'] . '"');
                header('Content-Length: ' . filesize($export['pfad']));
                header('Cache-Control: no-store');
                readfile($export['pfad']);
            } finally {
                @unlink($export['pfad']);
            }
            exit;
        } catch (EingabeFehler $ex) {
            $fehler = $ex->getMessage();
        }
    } else {
        try {
            $stmt = db()->prepare('SELECT passwort_hash FROM kbs_benutzer WHERE id = ? AND org_id = ?');
            $stmt->execute([$ich['benutzer_id'], $orgId]);
            if (!password_verify((string)($_POST['passwort'] ?? ''), (string)$stmt->fetchColumn())) {
                throw new EingabeFehler('Das Passwort ist falsch.');
            }
            @set_time_limit(300);
            ignore_user_abort(true);
            $fehlend = $sicherung->zurueckspielen($gewaehlt, (string)$ich['benutzer']['name'], (int)$ich['benutzer_id']);
            flash('Der frühere Stand ist wiederhergestellt. Die Automatisierungen sind angehalten.');
            if ($fehlend !== []) {
                flash('Diese Dateien fehlen auf dem Server: ' . implode(', ', $fehlend), 'fehler');
            }
            umleiten('einstellungen/datensicherung.php');
        } catch (EingabeFehler $ex) {
            $fehler = $ex->getMessage();
        } catch (Throwable $ex) {
            error_log('Datensicherung zurückspielen, Organisation ' . $orgId . ': ' . $ex->getMessage());
            $fehler = 'Das Zurückspielen ist fehlgeschlagen. Am Datenbestand wurde nichts geändert.';
        }
    }
}

$liste = $sicherung->liste();
$eintrag = null;
foreach ($liste as $e) {
    if ($e['datei'] === $gewaehlt) {
        $eintrag = $e;
    }
}
$vorschau = [];
if ($eintrag !== null) {
    try {
        $vorschau = $sicherung->vorschau($gewaehlt);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
        $eintrag = null;
    }
}
$zeitpunkt = fn(array $e): string => date('d.m.Y, H:i', (int)$e['zeit']) . ' Uhr';
$anlass = fn(array $e): string => ($e['art'] === 'abmeldung' ? 'Abmeldung von ' : 'Vor einem Zurückspielen durch ') . $e['wer'];

$titel = 'Datensicherung';
$unter = 'datensicherung';
$zusatzSkripte = ['js/passwort-auge.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<div class="max-w-4xl space-y-5">
  <?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler" role="alert"><?= e($fehler) ?></div><?php endif; ?>
  <?php if (Datensicherung::pausiert($orgId)): ?>
    <section class="karte" aria-labelledby="pause-titel">
      <div class="karte-kopf"><h2 class="karte-titel" id="pause-titel">Automatisierungen sind angehalten</h2></div>
      <div class="karte-inhalt space-y-3 text-sm text-text">
        <p>Nach dem Zurückspielen laufen Workflows, Dauerbuchungen, Posteingangsregeln, Kampagnenversand, Nachfassmails und Fristerinnerungen nicht.
          Prüft zuerst, ob etwas davon schon erledigt ist und sonst ein zweites Mal ausgeführt würde.</p>
        <form method="post"><?= csrfFeld() ?><input type="hidden" name="aktion" value="fortsetzen"><button type="submit" class="btn btn-primaer">Wieder einschalten</button></form>
      </div>
    </section>
  <?php endif; ?>

  <?php if ($eintrag !== null): ?>
    <section class="karte" aria-labelledby="zurueck-titel">
      <div class="karte-kopf"><h2 class="karte-titel" id="zurueck-titel">Stand vom <?= e($zeitpunkt($eintrag)) ?> zurückspielen</h2></div>
      <div class="karte-inhalt space-y-4 text-sm text-text">
        <?php if ($vorschau === []): ?>
          <p>Dieser Stand entspricht den heutigen Daten. Es würde sich nichts ändern.</p>
        <?php else: ?>
          <ul class="divide-y divide-linie border-y border-linie">
            <?php foreach ($vorschau as $bereich => $z): ?>
              <li class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-2">
                <span class="font-semibold text-tinte"><?= e($bereich) ?></span>
                <span><?= e(implode(' · ', array_filter([
                    $z['neu'] > 0 ? $z['neu'] . ($z['neu'] === 1 ? ' geht verloren' : ' gehen verloren') : '',
                    $z['geaendert'] > 0 ? $z['geaendert'] . ($z['geaendert'] === 1 ? ' wird zurückgesetzt' : ' werden zurückgesetzt') : '',
                    $z['geloescht'] > 0 ? $z['geloescht'] . ($z['geloescht'] === 1 ? ' kommt wieder' : ' kommen wieder') : '',
                ]))) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
          <p>Gezählt werden Einträge. Verloren geht, was nach diesem Stand angelegt wurde.</p>
        <?php endif; ?>
        <p>Unverändert bleiben Archiv, Benutzerkonten, Organisationseinstellungen und Vertrag, verbundene Dienste, die Marketing-Sperrliste und die
          Nummernzähler. Hochgeladene Dateien sind nicht Teil der Sicherung. Bereits verschickte Mails bleiben als verschickt vermerkt. Der heutige Stand wird vorher gesichert.</p>
        <form method="post" class="grid max-w-md gap-4 border-t border-linie pt-4">
          <?= csrfFeld() ?>
          <input type="hidden" name="datei" value="<?= e($eintrag['datei']) ?>">
          <div><label class="label" for="passwort">Dein Passwort</label><?= passwortFeld('passwort', 'passwort', 'current-password', 'required') ?></div>
          <div class="flex flex-wrap gap-2">
            <button type="submit" class="btn btn-primaer">Jetzt zurückspielen</button>
            <a class="btn btn-rand" href="<?= e(url('einstellungen/datensicherung.php')) ?>">Abbrechen</a>
          </div>
        </form>
      </div>
    </section>
  <?php endif; ?>

  <section class="karte" aria-labelledby="liste-titel">
    <div class="karte-kopf"><h2 class="karte-titel" id="liste-titel">Gesicherte Stände</h2></div>
    <?php if ($liste === []): ?>
      <p class="karte-inhalt text-sm text-leise">Noch keine Sicherung. Sie entsteht beim nächsten Abmelden, wenn Daten vorhanden sind.</p>
    <?php else: ?>
      <ul class="divide-y divide-linie">
        <?php foreach ($liste as $e): ?>
          <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3 text-sm">
            <span class="min-w-0">
              <span class="block font-medium text-tinte"><?= e($zeitpunkt($e)) ?></span>
              <span class="block text-xs text-leise"><?= e($anlass($e)) ?><?= $e['bereiche'] !== [] ? ' · geändert: ' . e(implode(', ', $e['bereiche'])) : '' ?></span>
            </span>
            <a class="btn btn-rand btn-klein shrink-0" href="<?= e(url('einstellungen/datensicherung.php', ['datei' => $e['datei']])) ?>" aria-label="Stand vom <?= e($zeitpunkt($e)) ?> zurückspielen">Zurückspielen</a>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <p class="border-t border-linie px-5 py-3 text-xs text-leise">Gesichert wird beim Abmelden, wenn sich etwas geändert hat. Aufbewahrt werden die 10 neuesten Stände, davor einer je Tag, höchstens 30 Tage.</p>
  </section>

  <section class="karte" aria-labelledby="export-titel">
    <div class="karte-kopf"><h2 class="karte-titel" id="export-titel">Alle Daten herunterladen (ZIP)</h2></div>
    <div class="karte-inhalt space-y-4 text-sm text-text">
      <p>Die ZIP-Datei enthält alle Daten eurer Organisation: jede Tabelle als SQL und CSV (für Excel), die gestellten Rechnungen als PDF
        und alle hochgeladenen Dateien. Passwörter und interne Schlüssel sind nicht enthalten.
        Vom KI-Assistenten ist nur dein eigener Verlauf dabei, nicht die der anderen Benutzer.
        Der Export nach einer Kündigung enthält keine Verläufe – sichert euren vorher hier.</p>
      <p>Die Daten liegen darin <strong class="font-semibold text-tinte">unverschlüsselt</strong>, auch Personal- und Finanzdaten. Bewahrt die Datei sicher auf.</p>
      <form method="post" class="grid max-w-md gap-4 border-t border-linie pt-4">
        <?= csrfFeld() ?><input type="hidden" name="aktion" value="export">
        <div><label class="label" for="export-passwort">Dein Passwort</label><?= passwortFeld('export-passwort', 'passwort', 'current-password', 'required') ?></div>
        <div><button type="submit" class="btn btn-primaer">Herunterladen</button></div>
        <p class="text-xs text-leise">Bei vielen Daten dauert das Erstellen einen Moment.</p>
      </form>
    </div>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
