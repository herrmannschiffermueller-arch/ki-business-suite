<?php
declare(strict_types=1);
// Erstattungen (Administratoren): was zu überweisen ist, offene Rückzahlungen von Vorschüssen und die letzten Vermerke.
require __DIR__ . '/_reisekosten.php';
adminPflicht();

if (istPost()) {
    csrfPruefen();
    $buchung = new ReiseBuchung(db(), $orgId);
    $id = (int)($_POST['id'] ?? 0);
    $datum = (string)($_POST['datum'] ?? '');
    $konto = (int)($_POST['konto'] ?? 0);
    try {
        switch ((string)($_POST['aktion'] ?? '')) {
            case 'erstatten':
                flash($buchung->erstattung($id, $datum, $konto) ? 'Erstattung vermerkt.' : 'Die Erstattung war schon vermerkt.');
                break;
            case 'erstattung_zurueck':
                $buchung->erstattungZuruecknehmen($id);
                flash('Vermerk zurückgenommen.');
                break;
            case 'rueckzahlung':
                flash($buchung->rueckzahlung($id, $datum, $konto) ? 'Rückzahlung vermerkt.' : 'Die Rückzahlung war schon vermerkt.');
                break;
            case 'rueckzahlung_zurueck':
                $buchung->rueckzahlungZuruecknehmen($id);
                flash('Vermerk zurückgenommen.');
                break;
        }
    } catch (EingabeFehler $ex) {
        flash($ex->getMessage(), 'fehler');
    }
    umleiten('reisekosten/erstattungen.php');
}

$erstattungen = $rueckzahlungen = [];
foreach ($reisen->liste(['status' => 'freigegeben']) as $r) {
    $s = ReiseRechner::summen($reisen->posten((int)$r['id']), (int)$r['vorschuss_cent']);
    if ($s['rueckzahlung'] > 0) {
        $rueckzahlungen[] = [$r, $s['rueckzahlung']];
    } elseif ($s['auszahlung'] > 0) {
        $erstattungen[] = [$r, $s['auszahlung']];
    }
}
$vermerkt = array_values(array_filter($reisen->liste(['status' => 'erledigt']), fn($r) => $r['erstattet_am'] !== null || $r['rueckzahlung_am'] !== null));
$konten = rkKonten($ich);

$titel = 'Erstattungen';
$unter = 'erstattungen';
require __DIR__ . '/../includes/kopf.php';
$vermerk = function (array $r, string $aktion, string $knopf) use ($konten): string {
    $id = (int)$r['id'];
    return '<form method="post" class="flex flex-wrap items-end gap-2">' . csrfFeld() . '<input type="hidden" name="id" value="' . $id . '">'
        . '<div><label class="label" for="d' . $id . '">Datum</label><input class="input w-40" type="date" id="d' . $id . '" name="datum" value="' . date('Y-m-d') . '" required></div>'
        . ($konten !== [] ? '<div><label class="label" for="k' . $id . '">Konto</label><select class="select w-48" id="k' . $id . '" name="konto">' . optionen($konten, 0) . '</select></div>' : '')
        . '<button class="btn btn-primaer" name="aktion" value="' . $aktion . '">' . $knopf . '</button></form>';
};
?>
<section class="karte mb-5">
  <div class="karte-inhalt">
    <h2 class="karte-titel">Zu überweisen</h2>
    <p class="text-sm text-leise">Überweise in deiner Bank und vermerke es dann hier. Die Suite überweist nicht selbst.</p>
    <?php if ($erstattungen === []): ?><div class="leer mt-3">Keine offenen Erstattungen.</div><?php else: ?>
    <ul class="mt-2 divide-y divide-linie">
      <?php foreach ($erstattungen as [$r, $cent]): ?>
        <li class="flex flex-wrap items-end justify-between gap-x-6 gap-y-3 py-4">
          <dl class="grid min-w-0 flex-1 basis-64 grid-cols-[7rem_minmax(0,1fr)] gap-x-3 text-sm">
            <dt class="text-leise">Empfänger</dt><dd class="font-medium text-tinte"><?= e($r['person_name']) ?></dd>
            <dt class="text-leise">IBAN</dt><dd class="break-words text-tinte"><?= $r['iban'] !== '' ? e(trim(chunk_split((string)$r['iban'], 4, ' '))) : '<span class="text-minus">fehlt</span>' ?></dd>
            <dt class="text-leise">Betrag</dt><dd class="font-semibold tabular-nums text-tinte"><?= geld($cent) ?></dd>
            <dt class="text-leise">Verwendung</dt><dd class="text-tinte"><a href="<?= e(url('reisekosten/reise.php', ['id' => $r['id']])) ?>"><?= e((string)$r['nummer']) ?></a></dd>
          </dl>
          <?= $vermerk($r, 'erstatten', 'Als erstattet vermerken') ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </div>
</section>
<?php if ($rueckzahlungen !== []): ?>
<section class="karte mb-5">
  <div class="karte-inhalt">
    <h2 class="karte-titel">Offene Rückzahlungen von Vorschüssen</h2>
    <ul class="mt-2 divide-y divide-linie">
      <?php foreach ($rueckzahlungen as [$r, $cent]): ?>
        <li class="flex flex-wrap items-end justify-between gap-x-6 gap-y-3 py-4">
          <p class="min-w-0 flex-1 basis-64 text-sm"><span class="font-medium text-tinte"><?= e($r['person_name']) ?></span> zahlt <span class="font-semibold tabular-nums text-tinte"><?= geld($cent) ?></span> zurück, Verwendung <a href="<?= e(url('reisekosten/reise.php', ['id' => $r['id']])) ?>"><?= e((string)$r['nummer']) ?></a></p>
          <?= $vermerk($r, 'rueckzahlung', 'Eingang vermerken') ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</section>
<?php endif; ?>
<?php if ($vermerkt !== []): ?>
<section class="karte">
  <div class="karte-inhalt">
    <h2 class="karte-titel">Vermerkte Zahlungen</h2>
    <ul class="mt-2 divide-y divide-linie text-sm">
      <?php foreach (array_slice($vermerkt, 0, 20) as $r): $zurueck = $r['rueckzahlung_am'] !== null; $tag = $zurueck ? $r['rueckzahlung_am'] : $r['erstattet_am']; ?>
        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
          <span><a href="<?= e(url('reisekosten/reise.php', ['id' => $r['id']])) ?>"><?= e((string)$r['nummer']) ?></a>, <?= e($r['person_name']) ?>: <?= $zurueck ? 'Rückzahlung eingegangen' : 'erstattet' ?> am <?= e(date('d.m.Y', strtotime((string)$tag))) ?></span>
          <form method="post"><?= csrfFeld() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-rand btn-klein" name="aktion" value="<?= $zurueck ? 'rueckzahlung_zurueck' : 'erstattung_zurueck' ?>" data-bestaetigen="Vermerk zurücknehmen? Die Buchung wird storniert.">Zurücknehmen</button></form>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
