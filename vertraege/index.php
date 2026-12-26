<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$vertraege = new Vertraege(db(), $ich['org_id']);
$liste = $vertraege->liste();
$stufen = ['kritisch' => ['Kündigung fällig', ' badge-akzent'], 'bald' => ['Bald', ''], 'ok' => ['Läuft', ''], 'abgelaufen' => ['Abgelaufen', ''], 'unbefristet' => ['Unbefristet', '']];
$kritisch = count(array_filter($liste, fn($v) => $v['fristen']['stufe'] === 'kritisch'));
$ablage = new VertragArchiv(db(), $ich['org_id'], (int)$ich['benutzer_id']);
$archivDa = $ablage->aktiv();
$offen = $archivDa && $ich['benutzer']['rolle'] === 'admin' ? $ablage->anzahlOffen() : 0;

$titel = 'Verträge';
$app = 'vertraege';
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('vertraege/bearbeiten.php')) . '">Neuer Vertrag</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($kritisch > 0): ?><div class="hinweis hinweis-fehler mb-4" role="alert"><?= $kritisch ?> Vertrag<?= $kritisch === 1 ? '' : 'e' ?> mit Kündigungsfrist in den nächsten 30 Tagen. Jetzt entscheiden, ob gekündigt oder verhandelt wird.</div><?php endif; ?>
<?php if ($offen > 0): ?><div class="hinweis mb-4" role="status"><?= $offen === 1 ? 'Ein Vertrag wartet' : $offen . ' Verträge warten' ?> auf die Freigabe fürs Archiv. <a class="font-medium underline" href="<?= e(url('vertraege/freigabe.php')) ?>">Anfragen ansehen</a></div><?php endif; ?>
<section class="karte">
  <?php if ($liste === []): ?>
    <div class="p-5"><div class="leer">Noch keine Verträge. Erfasse den ersten Liefervertrag, damit die Kündigungsfristen überwacht werden und die KI ihn prüfen kann.</div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Vertrag</th><th>Lieferant</th><th>Laufzeit bis</th><th>Kündigen bis</th><th class="text-right">Tage</th><th class="text-right">Volumen p. a.</th><th>Stand</th></tr></thead>
      <tbody>
      <?php foreach ($liste as $v): $f = $v['fristen']; ?>
        <tr data-href="<?= e(url('vertraege/ansehen.php', ['id' => $v['id']])) ?>" class="cursor-pointer">
          <td class="font-medium text-tinte"><a class="no-underline hover:underline" href="<?= e(url('vertraege/ansehen.php', ['id' => $v['id']])) ?>"><?= e($v['titel']) ?></a></td>
          <td class="text-leise"><?= e($v['firmenname']) ?></td>
          <td class="whitespace-nowrap"><?= $f['ende'] ? e(date('d.m.Y', strtotime($f['ende']))) . ((int)$v['verlaengerung_monate'] > 0 ? ' <span class="text-leise" title="verlängert sich automatisch">↻</span>' : '') : '–' ?></td>
          <td class="whitespace-nowrap"><?= $f['kuendigen_bis'] ? e(date('d.m.Y', strtotime($f['kuendigen_bis']))) : '–' ?></td>
          <td class="text-right tabular-nums"><?= $f['tage'] !== null ? (int)$f['tage'] : '–' ?></td>
          <td class="text-right tabular-nums"><?= $v['volumen_cent'] !== null ? e(Geld::format((int)$v['volumen_cent'])) . ' €' : '–' ?></td>
          <td><span class="badge<?= $stufen[$f['stufe']][1] ?>"><?= e($stufen[$f['stufe']][0]) ?></span>
            <?php if ($archivDa && $v['archiv_angefragt_am'] !== null): ?> <span class="badge badge-warn">wartet auf Freigabe</span><?php elseif ($archivDa && $ablage->deckblattAktiv($v)): ?> <span class="badge badge-plus">archiviert</span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
