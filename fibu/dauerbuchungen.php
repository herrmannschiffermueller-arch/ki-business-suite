<?php
declare(strict_types=1);
require __DIR__ . '/_fibu.php';
fibuModusPflicht();

$dauer = new Dauerbuchungen(db(), $orgId, $ich['benutzer_id']);
if (istPost()) {
    csrfPruefen();
    try {
        $id = (int)($_POST['id'] ?? 0);
        if (isset($_POST['beenden'])) {
            $dauer->beenden($id);
            flash('Die Dauerbuchung ist beendet. Bereits gebuchte Termine bleiben unverändert.');
        } elseif (isset($_POST['loeschen'])) {
            $dauer->loeschen($id);
            flash('Die Dauerbuchung ist gelöscht.');
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('fibu/dauerbuchungen.php');
}

$liste = $dauer->liste();
$titel = 'Dauerbuchungen';
$unter = 'dauer';
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('fibu/dauerbuchung.php')) . '">Neue Dauerbuchung</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<p class="mb-4 max-w-3xl text-sm text-leise">Dauerbuchungen werden einmal angelegt und danach nach dem Intervall automatisch gebucht – zum Fälligkeitsdatum, verpasste Termine werden nachgeholt. Änderungen gelten nur für noch nicht gebuchte Termine.</p>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer">Noch keine Dauerbuchungen. Legen Sie zum Beispiel Miete, Versicherung oder Leasing einmalig an.</div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle min-w-[860px]">
      <thead><tr><th>Bezeichnung</th><th>Buchung</th><th>Intervall</th><th class="zahl">Betrag brutto</th><th>Nächster Termin</th><th>Gebucht</th><th>Status</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($liste as $d): $aktiv = $d['status'] === 'aktiv'; ?>
        <tr class="<?= $aktiv ? '' : 'text-leise' ?>">
          <td><a class="font-medium underline-offset-2 hover:underline" href="<?= e(url('fibu/dauerbuchung.php', ['id' => (int)$d['id']])) ?>"><?= e($d['bezeichnung']) ?></a><br><span class="text-xs text-leise"><?= e($d['buchungstext']) ?></span>
            <?php if ($d['letzter_fehler'] !== null && $d['letzter_fehler'] !== ''): ?><br><span class="text-xs text-minus">Nicht gebucht: <?= e($d['letzter_fehler']) ?></span><?php endif; ?></td>
          <td class="text-sm text-leise"><?= nl2br(e($dauer->kontierung($d)), false) ?>
            <?php if ($aktiv && $d['modus'] !== $modus && (string)$d['letzter_fehler'] === ''): ?><br><span class="text-minus">Noch für die <?= $d['modus'] === 'euer' ? 'EÜR' : 'doppelte Buchführung' ?> angelegt: Bitte bearbeiten, die Konten neu wählen und speichern, sonst wird nicht gebucht.</span><?php endif; ?></td>
          <td><?= e(Dauerbuchungen::INTERVALLE[$d['intervall']][0]) ?></td>
          <td class="zahl"><?= geld(Geld::ausDb($d['brutto']), false) ?></td>
          <td class="whitespace-nowrap"><?= $aktiv ? datumDe($d['naechster_termin']) : '–' ?><?= $d['ende_am'] ? '<br><span class="text-xs text-leise">bis ' . datumDe($d['ende_am']) . '</span>' : '' ?></td>
          <td class="whitespace-nowrap"><?= (int)$d['gebucht'] ?>×<?= $d['letzte_buchung_am'] ? '<br><span class="text-xs text-leise">zuletzt ' . datumDe($d['letzte_buchung_am']) . '</span>' : '' ?></td>
          <td><?= $aktiv ? '<span class="badge badge-akzent">Aktiv</span>' : '<span class="badge">Beendet</span>' ?></td>
          <td class="whitespace-nowrap text-right">
            <a class="btn btn-rand btn-klein" href="<?= e(url('fibu/dauerbuchung.php', ['id' => (int)$d['id']])) ?>">Bearbeiten</a>
            <form method="post" class="inline"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
              <?php if ($aktiv): ?><button class="btn btn-geist btn-klein" name="beenden" value="1" data-bestaetigen="Dauerbuchung „<?= e($d['bezeichnung']) ?>“ beenden? Es wird nichts mehr gebucht.">Beenden</button><?php endif; ?>
              <?php if ((int)$d['gebucht'] === 0): ?><button class="btn btn-geist btn-klein" name="loeschen" value="1" data-bestaetigen="Dauerbuchung „<?= e($d['bezeichnung']) ?>“ löschen?">Löschen</button><?php endif; ?>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot>
      <?php foreach (Dauerbuchungen::summen($liste) as $gruppe => $s): ?>
        <tr class="summe">
          <td colspan="2">Summe <?= e($gruppe) ?> <span class="font-normal text-leise">(<?= (int)$s['anzahl'] ?> aktiv)</span></td>
          <td>je Monat<br><span class="text-xs font-normal text-leise">je Jahr</span></td>
          <td class="zahl"><?= e(Geld::format($s['monat'])) ?><br><span class="text-xs font-normal text-leise"><?= e(Geld::format($s['jahr'])) ?></span></td>
          <td></td>
          <td><?= (int)$s['gebucht'] ?>×</td>
          <td colspan="2"></td>
        </tr>
      <?php endforeach; ?>
      </tfoot>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
