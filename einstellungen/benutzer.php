<?php
declare(strict_types=1);
require __DIR__ . '/_einstellungen.php';
adminPflicht();
$ben = new Benutzer(db(), $ich['org_id']);
$neu = ['name' => '', 'email' => '', 'benutzername' => '', 'rolle' => 'mitglied'];
$fehler = '';

if (istPost()) {
    csrfPruefen();
    try {
        if (($_POST['aktion'] ?? '') === 'neu') {
            $neu = array_merge($neu, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
            unset($neu['passwort'], $neu['passwort2']);
            try {
                $ben->einladen($neu, (string)$neu['rolle'], $ich['org'], absoluteUrl('anmelden.php'));
            } catch (EingabeFehler $ex) {
                throw $ex;
            } catch (Throwable $ex) {
                error_log('[KBS] Willkommensmail nicht gesendet: ' . $ex->getMessage());
                @file_put_contents(KBS_WURZEL . '/daten/fehler.log', date('c') . ' Willkommensmail nicht gesendet: ' . $ex->getMessage() . "
", FILE_APPEND);
                throw new EingabeFehler('Die E-Mail mit den Zugangsdaten ließ sich nicht senden – der Benutzer wurde deshalb nicht angelegt. Bitte später noch einmal versuchen.');
            }
            flash('Benutzer „' . Benutzer::normalisiereName($neu['benutzername']) . '“ angelegt. Die Zugangsdaten mit einem Erstpasswort sind per E-Mail an ' . $neu['email'] . ' unterwegs.');
            umleiten('einstellungen/benutzer.php');
        }
        $ben->setzeRolleUndStatus((int)$_POST['id'], (string)$_POST['rolle'], !empty($_POST['aktiv']));
        flash('Benutzer gespeichert.');
        umleiten('einstellungen/benutzer.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$titel = 'Benutzer';
$unter = 'benutzer';
require __DIR__ . '/../includes/kopf.php';
$liste = $ben->liste();
$orgApps = Apps::freigeschaltet($ich['org']);
$aktiv = $ben->anzahlAktiv();
$max = $ben->maxBenutzer();
$voll = $aktiv >= $max;
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
  <section class="karte">
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Name</th><th>Benutzername</th><th>Letzte Anmeldung</th><th>Rolle und Status</th></tr></thead>
      <tbody>
      <?php foreach ($liste as $b): ?>
        <tr>
          <td><div class="flex items-center gap-3"><?= profilbildHtml($b, 'size-9 bg-primaer text-xs text-primaer-text') ?><div><a class="font-medium text-tinte underline-offset-2 hover:text-akzent-lesbar hover:underline" href="<?= e(url('einstellungen/benutzer-bearbeiten.php', ['id' => (int)$b['id']])) ?>" title="Angaben und Apps bearbeiten"><?= e($b['name']) ?></a><br><span class="text-xs text-leise"><?= e($b['email']) ?></span><?= (int)($b['passwort_wechseln'] ?? 0) === 1 ? ' <span class="badge badge-warn ml-1">Erstpasswort</span>' : '' ?><?php $ohne = array_intersect(Apps::aus($b['apps_gesperrt'] ?? ''), $orgApps); if ($b['rolle'] !== 'admin' && $ohne !== []): ?> <span class="badge ml-1" title="Ohne: <?= e(implode(', ', Apps::namen(array_values($ohne)))) ?>">eingeschränkt</span><?php endif; ?></div></div></td>
          <td><?= e($b['benutzername']) ?></td>
          <td class="text-leise"><?= $b['letzte_anmeldung'] ? e(date('d.m.Y H:i', strtotime($b['letzte_anmeldung']))) : 'noch nie' ?></td>
          <td>
            <form method="post" class="flex flex-wrap items-center gap-2"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
              <select class="select h-8 w-36" name="rolle" aria-label="Rolle"><?= optionen(['admin' => 'Administrator', 'mitglied' => 'Mitglied'], $b['rolle']) ?></select>
              <label class="flex items-center gap-1.5 text-xs"><input type="checkbox" name="aktiv" value="1" <?= $b['aktiv'] ? 'checked' : '' ?>> aktiv</label>
              <button class="btn btn-rand btn-klein">Speichern</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </section>
  <section class="karte self-start">
    <div class="karte-kopf"><h2 class="karte-titel">Benutzer anlegen</h2><span class="badge <?= $voll ? 'badge-warn' : 'badge-akzent' ?>"><?= $aktiv ?> von <?= $max ?> aktiv</span></div>
    <?php if ($voll): ?>
      <p class="karte-inhalt text-sm text-text">Eure Organisation hat die Höchstzahl von <?= $max ?> aktiven Benutzern erreicht. Um jemanden neu anzulegen, setzt zuerst einen Benutzer, der nicht mehr gebraucht wird, auf „inaktiv“ – oder fragt beim Betreiber der Suite nach mehr Benutzern.</p>
    <?php else: ?>
    <form method="post" class="karte-inhalt space-y-4"><?= csrfFeld() ?><input type="hidden" name="aktion" value="neu">
      <div><label class="label" for="n-name">Name</label><input class="input" id="n-name" name="name" value="<?= e($neu['name']) ?>" required maxlength="120"></div>
      <div><label class="label" for="n-email">E-Mail</label><input class="input" id="n-email" name="email" type="email" value="<?= e($neu['email']) ?>" required></div>
      <div><label class="label" for="n-bn">Benutzername</label><input class="input" id="n-bn" name="benutzername" value="<?= e($neu['benutzername']) ?>" required autocomplete="off" autocapitalize="none"></div>
      <div><label class="label" for="n-rolle">Rolle</label><select class="select" id="n-rolle" name="rolle"><?= optionen(['mitglied' => 'Mitglied', 'admin' => 'Administrator'], $neu['rolle']) ?></select></div>
      <p class="hilfe">Die Person bekommt eine E-Mail mit Organisations-ID, Benutzername und einem zufälligen Erstpasswort. Nach der ersten Anmeldung muss sie ein eigenes Passwort festlegen.</p>
      <button class="btn btn-primaer w-full">Anlegen und Zugangsdaten senden</button>
    </form>
    <?php endif; ?>
  </section>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
