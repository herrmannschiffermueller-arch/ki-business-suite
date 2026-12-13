<?php
declare(strict_types=1);
require __DIR__ . '/_marketing.php';
$kampagnen = $m->kampagnen();
$kiAn = MarketingAgent::verfuegbar($ich['org']);
$postfach = MarketingMail::postfach($ich['org']) !== null;

$titel = 'Marketing';
$unter = 'kampagnen';
$kopfAktionen = '<a class="btn btn-primaer" href="' . e(url('marketing/kampagne.php')) . '">Neue Kampagne</a>';
require __DIR__ . '/../includes/kopf.php';
?>
<div class="mb-5 grid gap-3 md:grid-cols-2">
  <div class="rounded-lg border border-linie bg-flaeche px-4 py-3 text-sm">
    <strong class="font-medium text-tinte">KI-Agent:</strong>
    <?= $kiAn ? 'eingeschaltet – der KI-Assistent schreibt für jeden Empfänger einen persönlichen Entwurf.'
        : 'lokaler Modus – die Entwürfe entstehen aus eurer Vorlage mit Platzhaltern.' . ($istAdmin && appAn('webagent') ? ' <a href="' . e(url('einstellungen/webagent.php')) . '">KI-Modell einschalten</a>' : '') ?>
  </div>
  <div class="rounded-lg border <?= $postfach || MarketingMail::dateiModus() ? 'border-linie bg-flaeche' : 'border-warn/40 bg-warn/10' ?> px-4 py-3 text-sm">
    <strong class="font-medium text-tinte">Postfach:</strong>
    <?= $postfach ? 'eingerichtet – Mails gehen über euer eigenes E-Mail-Konto.' : (MarketingMail::dateiModus() ? 'nicht eingerichtet (Testbetrieb: Mails landen als Datei in daten/test-mails).' : 'noch nicht eingerichtet – ohne Postfach kann nichts gesendet werden.')
        . (!$postfach && $istAdmin ? ' <a href="' . e(url('marketing/postfach.php')) . '">Postfach einrichten</a>' : '') ?>
  </div>
</div>
<section class="karte">
  <?php if ($kampagnen === []): ?>
    <div class="p-5"><div class="leer">Noch keine Kampagne. Lege die erste an: Briefing schreiben, Empfänger aus den Kontakten wählen oder per CSV importieren, Entwürfe prüfen, senden.</div></div>
  <?php else: ?>
    <div class="overflow-x-auto"><table class="tabelle">
      <thead><tr><th>Kampagne</th><th>Status</th><th class="text-right">Empfänger</th><th class="text-right">Gesendet</th><th class="text-right">Geöffnet</th><th class="text-right">Antworten</th><th>Angelegt</th></tr></thead>
      <tbody>
      <?php foreach ($kampagnen as $k): ?>
        <tr data-href="<?= e(url('marketing/kampagne.php', ['id' => $k['id']])) ?>" class="cursor-pointer">
          <td class="font-medium text-tinte"><a class="no-underline hover:underline" href="<?= e(url('marketing/kampagne.php', ['id' => $k['id']])) ?>"><?= e($k['name']) ?></a><?= $k['followup_tage'] ? ' <span class="text-xs text-leise">· Follow-up nach ' . (int)$k['followup_tage'] . ' Tagen</span>' : '' ?></td>
          <td><span class="badge <?= $k['status'] === 'versendet' ? 'badge-plus' : ($k['status'] === 'versand' ? 'badge-warn' : '') ?>"><?= e(Marketing::KAMPAGNEN_STATUS[$k['status']]) ?></span></td>
          <td class="text-right tabular-nums"><?= (int)$k['empfaenger'] ?></td>
          <td class="text-right tabular-nums"><?= (int)$k['gesendet'] ?></td>
          <td class="text-right tabular-nums"><?= $k['tracking'] ? (int)$k['geoeffnet'] : '–' ?></td>
          <td class="text-right tabular-nums"><?= (int)$k['geantwortet'] ?></td>
          <td class="whitespace-nowrap text-leise"><?= e(datumDe(substr((string)$k['erstellt_am'], 0, 10))) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../includes/fuss.php';
