<?php
declare(strict_types=1);
// App „Fahrtenbuch“ (Administratoren): Kosten je km, Verpflegungspauschalen, Standard der Reisekosten-Abrechnung, EÜR-Konto.
require __DIR__ . '/_fahrtenbuch.php';
adminPflicht();
$e = $fb->einstellungen();
$w = ['km_satz' => Geld::format($e['km_satz']), 'vma_8h' => Geld::format($e['vma_8h']), 'vma_24h' => Geld::format($e['vma_24h']),
    'reisekosten' => $e['reisekosten'], 'euer_konto_id' => (int)$e['euer_konto_id']];
$fehler = '';
if (istPost()) {
    csrfPruefen();
    $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
    try {
        $fb->einstellungenSpeichern($w);
        flash('Gespeichert. Die neuen Werte gelten für Fahrten, die ab jetzt erfasst werden; bereits erfasste Fahrten behalten ihren Kilometersatz.');
        umleiten('fahrtenbuch/einstellungen.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$titel = 'Kosten & Reisekosten';
$unter = 'einstellungen';
require __DIR__ . '/../includes/kopf.php';
$modus = Apps::an((new Organisationen(db()))->nachId($ich['org_id']) ?? [], 'fibu') ? $ich['org']['fibu_modus'] : null;
$rahmen = Kontenrahmen::vonOrg($ich['org']);
$euerKonten = $modus === 'euer' ? [0 => 'Erstes Bankkonto (Standard)'] + array_column((new Euer(db(), $ich['org_id']))->konten(true), 'name', 'id') : [];
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="max-w-3xl space-y-6">
  <?= csrfFeld() ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Fahrtkosten</h2></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-2">
      <div>
        <label class="label" for="km_satz">Kosten je km in €</label>
        <input class="input" id="km_satz" name="km_satz" value="<?= e((string)$w['km_satz']) ?>" inputmode="decimal" required>
        <p class="hilfe">Derzeit 0,38 € je km. Gilt für Dienstfahrten mit Privatfahrzeugen: gefahrene km × Satz werden erstattet und gebucht. Jede Fahrt merkt sich den Satz beim Erfassen.</p>
      </div>
    </div>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Reisekosten (Verpflegungsmehraufwand)</h2><span class="text-xs text-leise">Inland, Sätze nach Finanzamt</span></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-2">
      <div class="sm:col-span-2">
        <label class="label" for="reisekosten">Standard für neue Dienstfahrten</label>
        <select class="select" id="reisekosten" name="reisekosten"><?= optionen(['pauschal' => Fahrtenbuch::REISEKOSTEN['pauschal'], 'einzeln' => Fahrtenbuch::REISEKOSTEN['einzeln']], (string)$w['reisekosten']) ?></select>
        <p class="hilfe">Lässt sich bei jeder Fahrt ändern. Pauschalen werden aus der Dauer der Abwesenheit berechnet und automatisch gebucht; beim Einzelnachweis werden die Belege separat in der FIBU gebucht.</p>
      </div>
      <div>
        <label class="label" for="vma_8h">Mehr als 8 Stunden bzw. An- und Abreisetag in €</label>
        <input class="input" id="vma_8h" name="vma_8h" value="<?= e((string)$w['vma_8h']) ?>" inputmode="decimal" required>
      </div>
      <div>
        <label class="label" for="vma_24h">Volle 24 Stunden in €</label>
        <input class="input" id="vma_24h" name="vma_24h" value="<?= e((string)$w['vma_24h']) ?>" inputmode="decimal" required>
      </div>
      <p class="hilfe sm:col-span-2">Vorgabe: 14,00 € und 28,00 €. Gestellte Mahlzeiten kürzen die Pauschale um 20 % (Frühstück) bzw. 40 % (Mittag- und Abendessen) des Satzes für 24 Stunden. Auslandsreisen haben eigene Länderpauschalen und werden hier nicht berechnet – dafür den Einzelnachweis wählen.</p>
    </div>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Buchung in der FIBU</h2></div>
    <div class="karte-inhalt space-y-3 text-sm text-text">
      <?php if ($modus === null): ?>
        <p>Die FIBU ist für eure Organisation nicht eingerichtet: Das Fahrtenbuch berechnet die Kosten, bucht aber nichts.</p>
      <?php elseif ($modus === 'euer'): ?>
        <p>Einnahmen-Überschuss-Rechnung: Kilometergeld und Pauschalen werden als Ausgabe „Reisekosten“ (ohne Umsatzsteuer) gebucht.</p>
        <div class="max-w-sm"><label class="label" for="euer_konto_id">Erstattung über das Konto</label><select class="select" id="euer_konto_id" name="euer_konto_id"><?= optionen($euerKonten, (int)$w['euer_konto_id']) ?></select></div>
      <?php else: ?>
        <p>Doppelte Buchführung (<?= e(Kontenrahmen::name($rahmen)) ?>):</p>
        <ul class="list-disc space-y-1 pl-5">
          <li>Unternehmer: <?= e(Kontenrahmen::konto($rahmen, 'reise_unternehmer')) ?> Reisekosten Unternehmer an <?= e(Kontenrahmen::konto($rahmen, 'privateinlage')) ?> Privateinlagen</li>
          <li>Arbeitnehmer: <?= e(Kontenrahmen::konto($rahmen, 'reise_arbeitnehmer')) ?> Reisekosten Arbeitnehmer an <?= e(Kontenrahmen::konto($rahmen, 'verb_lohn')) ?> Verbindlichkeiten aus Lohn und Gehalt</li>
        </ul>
      <?php endif; ?>
      <p class="text-xs text-leise">Ändert oder löscht ihr eine gebuchte Fahrt, wird die Buchung storniert und bei Bedarf neu gebucht. Privatfahrten werden nie gebucht.</p>
    </div>
  </section>
  <div class="flex justify-end"><button class="btn btn-primaer">Speichern</button></div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
