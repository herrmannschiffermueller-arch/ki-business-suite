<?php
declare(strict_types=1);
// App „Personal“ (Administratoren): Bundesland (Feiertage), Standard-Urlaubstage, EÜR-Konto der Lohnzahlung, Vorlauf für Fristen.
require __DIR__ . '/_personal.php';
adminPflicht();
$e = $pers->einstellungen();
$w = ['bundesland' => $e['bundesland'], 'urlaubstage' => (string)$e['urlaubstage'], 'euer_konto_id' => (int)$e['euer_konto_id'], 'frist_tage' => (string)$e['frist_tage']];
$fehler = '';
if (istPost()) {
    csrfPruefen();
    $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
    try {
        $pers->einstellungenSpeichern($w);
        flash('Einstellungen gespeichert. Bereits erfasste Abwesenheiten behalten ihre berechneten Arbeitstage.');
        umleiten('personal/einstellungen.php');
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$titel = 'Einstellungen Personal';
$unter = 'einstellungen';
require __DIR__ . '/../includes/kopf.php';
$modus = Apps::an($ich['org'], 'fibu') ? $ich['org']['fibu_modus'] : null;
$euerKonten = $modus === 'euer' ? [0 => 'Erstes Bankkonto (Standard)'] + array_column((new Euer(db(), $ich['org_id']))->konten(true), 'name', 'id') : [];
$rahmen = Kontenrahmen::vonOrg($ich['org']);
$k = fn(string $zweck) => Kontenrahmen::konto($rahmen, $zweck);
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-3xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="max-w-3xl space-y-6">
  <?= csrfFeld() ?>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Urlaub und Feiertage</h2></div>
    <div class="karte-inhalt grid gap-4 sm:grid-cols-2">
      <div>
        <label class="label" for="bundesland">Bundesland</label>
        <select class="select" id="bundesland" name="bundesland"><?= optionen(Personal::BUNDESLAENDER, $w['bundesland']) ?></select>
        <p class="hilfe">Bestimmt die gesetzlichen Feiertage, die bei Urlaub und Abwesenheiten nicht als Arbeitstag zählen.</p>
      </div>
      <div>
        <label class="label" for="urlaubstage">Urlaubstage im Jahr (Vorschlag)</label>
        <input class="input" id="urlaubstage" name="urlaubstage" value="<?= e((string)$w['urlaubstage']) ?>" inputmode="numeric" required>
        <p class="hilfe">Vorbelegung für neue Mitarbeiter; je Mitarbeiter änderbar. Gesetzlich mindestens 20 Tage bei fünf Arbeitstagen pro Woche.</p>
      </div>
    </div>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Fristen</h2></div>
    <div class="karte-inhalt">
      <label class="label" for="frist_tage">Vorlauf in Tagen</label>
      <input class="input max-w-40" id="frist_tage" name="frist_tage" value="<?= e((string)$w['frist_tage']) ?>" inputmode="numeric" required>
      <p class="hilfe">So viele Tage vorher erscheinen Probezeitende, Vertragsende, Geburtstage, Dienstjubiläen und ablaufende Dokumente in der Übersicht. Administratoren bekommen dazu einmal täglich eine Sammelmail mit neuen Fristen.</p>
    </div>
  </section>
  <section class="karte">
    <div class="karte-kopf"><h2 class="karte-titel">Lohnbuchung in die FIBU</h2></div>
    <div class="karte-inhalt space-y-3 text-sm text-text">
      <?php if ($modus === 'euer'): ?>
        <p>Je Mitarbeiter und Monat wird zum Monatsletzten eine Ausgabe „Personalkosten“ über Brutto + Arbeitgeberanteil zur Sozialversicherung gebucht (ohne Umsatzsteuer).</p>
        <div>
          <label class="label" for="euer_konto_id">Konto der Lohnzahlung</label>
          <select class="select" id="euer_konto_id" name="euer_konto_id"><?= optionen($euerKonten, (int)$w['euer_konto_id']) ?></select>
        </div>
      <?php elseif ($modus === 'doppik'): ?>
        <p>Je Mitarbeiter und Monat wird zum Monatsletzten gebucht (<?= e(strtoupper($rahmen)) ?>):</p>
        <ul class="list-disc space-y-1 pl-5">
          <li>Soll <?= e($k('gehaelter')) ?> Gehälter (Brutto) und <?= e($k('soziale_abgaben')) ?> Gesetzliche soziale Aufwendungen (SV-Arbeitgeberanteil)</li>
          <li>Haben <?= e($k('verb_lohnsteuer')) ?> Verbindlichkeiten Lohn- und Kirchensteuer, <?= e($k('verb_sv')) ?> Verbindlichkeiten soziale Sicherheit (SV gesamt) und <?= e($k('verb_lohn')) ?> Verbindlichkeiten Lohn und Gehalt (Netto)</li>
        </ul>
        <p class="text-leise">Die Zahlungen an Mitarbeiter, Finanzamt und Krankenkassen bucht ihr wie gewohnt gegen diese Verbindlichkeiten.</p>
      <?php else: ?>
        <p class="text-leise">Die FIBU ist nicht freigeschaltet bzw. noch nicht eingerichtet – Lohnwerte werden gespeichert, aber nicht gebucht.</p>
      <?php endif; ?>
    </div>
  </section>
  <button class="btn btn-primaer">Speichern</button>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
