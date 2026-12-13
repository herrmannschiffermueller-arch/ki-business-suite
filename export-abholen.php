<?php
// Öffentliche Download-Seite für den Datenexport nach dem Vertragsende (Kuendigung::abholen): Link aus der Mail
// (Schlüssel ?t=…) plus Benutzername und Passwort eines aktiven Administrators der Organisation.
// Der Schlüssel landet in keinem Protokoll der Suite, nicht im Referer und nicht in einem Zwischenspeicher.
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/eingang.php';

header('Cache-Control: no-store, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$schluessel = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$schluessel = preg_match('/^[0-9a-f]{64}$/', $schluessel) === 1 ? $schluessel : '';
$fehler = '';
$benutzername = '';
if (istPost()) {
    csrfPruefen();
    // Ab hier nur noch lesen ($_SESSION bleibt im Speicher, csrfFeld() funktioniert weiter): keine Sitzungssperre
    // während der Prüfung der Datei, des Mailversands und des Downloads.
    session_write_close();
    $benutzername = trim((string)($_POST['benutzername'] ?? ''));
    try {
        $d = (new Kuendigung(db()))->abholen($schluessel, $benutzername, (string)($_POST['passwort'] ?? ''), klientIp());
        dateiAusliefern($d);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    } catch (RuntimeException $ex) {
        // Beschädigte Exportdatei (protokolliert in Kuendigung::abholen); der Betreiber muss sich darum kümmern.
        $fehler = 'Die Datei lässt sich gerade nicht bereitstellen. Bitte wende dich an ' . Freigabe::empfaenger() . '.';
    }
}

/**
 * Liefert das entschlüsselte ZIP blockweise aus: ohne Ausgabepuffer, ohne Sitzungssperre, mit Content-Length – bricht
 * die Ausgabe ab, erkennt der Browser den Download als unvollständig. Die Datei ist vorher vollständig geprüft.
 */
function dateiAusliefern(array $d): never
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close(); // keine Sitzungssperre während des Downloads
    }
    set_time_limit(0);     // große Exporte über langsame Leitungen; ein Abbruch des Browsers beendet das Skript
    ini_set('zlib.output_compression', '0');
    if (function_exists('apache_setenv')) {
        @apache_setenv('no-gzip', '1');
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $d['name'] . '"');
    header('Content-Length: ' . $d['groesse']);
    header('Content-Transfer-Encoding: binary');
    try {
        ExportAblage::ausgeben($d['datei'], static function (string $block): void {
            echo $block;
            flush();
            if (connection_aborted()) {
                throw new RuntimeException('Download vom Browser abgebrochen.');
            }
        });
    } catch (Throwable $ex) {
        // Nach dem ersten Byte lässt sich nichts mehr melden; die fehlenden Bytes zeigen dem Browser den Abbruch.
        KundeWerden::protokoll('Download des Exports ' . $d['name'] . ' abgebrochen: ' . $ex->getMessage());
    }
    exit;
}

eingangKopf('Daten herunterladen', 'hanse', 'bg-papier', suiteCss());
?>
<main class="flex min-h-screen items-center justify-center px-4 py-12 sm:px-8">
  <div class="w-full max-w-sm">
    <img src="<?= e(asset('img/kbs-logo.webp')) ?>" width="456" height="327" alt="KI Business Suite" class="mx-auto mb-8 h-auto w-56 sm:w-64">

    <h1 class="text-[1.9rem] font-semibold">Daten herunterladen</h1>
    <p class="mt-2 text-sm leading-relaxed text-leise">Der Vertrag deiner Organisation ist beendet. Hier lädst du eure Daten als ZIP-Datei herunter: alle Tabellen als SQL und CSV, die Rechnungen als PDF und alle hochgeladenen Dateien. Melde dich dazu mit deinem Benutzernamen und Passwort als Administrator an.</p>

    <?php if ($fehler !== ''): ?>
      <div class="hinweis hinweis-fehler mt-6" role="alert"><?= e($fehler) ?></div>
    <?php endif; ?>

    <?php if ($schluessel === ''): ?>
      <div class="hinweis hinweis-fehler mt-6" role="alert">Dieser Link ist unvollständig. Bitte öffne den Link aus der E-Mail „Ihre Daten aus der KI Business Suite zum Herunterladen“ noch einmal.</div>
    <?php else: ?>
      <form method="post" action="<?= e(url('export-abholen.php')) ?>" class="mt-6 space-y-5">
        <?= csrfFeld() ?>
        <input type="hidden" name="t" value="<?= e($schluessel) ?>">
        <div>
          <label class="label" for="benutzername">Benutzername</label>
          <input class="input" id="benutzername" name="benutzername" value="<?= e($benutzername) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus>
        </div>
        <div>
          <label class="label" for="passwort">Passwort</label>
          <?= passwortFeld('passwort', 'passwort', 'current-password', 'required') ?>
          <p class="mt-1.5 text-right text-sm"><a class="font-medium text-akzent-lesbar underline-offset-2 hover:underline" href="<?= e(url('passwort-neu.php', ['von' => 'download'])) ?>" target="_blank" rel="noopener noreferrer">Passwort ändern?</a></p>
        </div>
        <button type="submit" class="btn btn-primaer btn-gross w-full">ZIP-Datei herunterladen</button>
      </form>
    <?php endif; ?>

    <p class="mt-8 border-t border-linie pt-6 text-sm text-leise">
      Jeder Download wird protokolliert, und alle Administratoren deiner Organisation bekommen eine E-Mail dazu. Der Link gilt bis zu dem Tag, den die E-Mail nennt; danach werden die Daten gelöscht. Fragen? <a class="font-medium text-akzent-lesbar underline" href="mailto:<?= e(Freigabe::empfaenger()) ?>"><?= e(Freigabe::empfaenger()) ?></a>
    </p>
  </div>
</main>
<?php eingangFuss(['js/passwort-auge.js']);
