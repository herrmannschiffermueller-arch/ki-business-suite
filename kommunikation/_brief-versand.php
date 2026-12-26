<?php
// Versand über einen Briefdienst auf kommunikation/brief.php: Bestätigung und Verlauf (außerhalb des Brief-Formulars)
$labels = ['vorbereitet' => 'vorbereitet', 'unklar' => 'Ausgang unklar', 'uebergeben' => 'übergeben', 'versendet' => 'versendet', 'storniert' => 'storniert', 'fehler' => 'fehlgeschlagen'];
$preisText = static fn(array $a): string => $a['preis'] === null ? 'Preis nennt der Dienst nicht vorab' : number_format((float)$a['preis'], 2, ',', '.') . ' ' . $a['waehrung'];
$optionText = static function (array $a): string {
    $o = (array)json_decode((string)$a['optionen'], true);
    $arten = $a['weg'] === 'pingen' ? (new Pingen('', '', true))->versandarten() : (new LetterXpress('', '', true))->versandarten();
    return ($arten[$o['versand'] ?? ''] ?? '') . ', ' . (!empty($o['farbe']) ? 'Farbe' : 'Schwarz-Weiß') . ', ' . (!empty($o['duplex']) ? 'beidseitig' : 'einseitig');
};
$verlauf = array_values(array_filter($auftraege, static fn($a) => $a['status'] !== 'vorbereitet'));
?>
<?php if ($bereit !== null): ?>
  <section class="karte mt-5 max-w-3xl" id="bestaetigen" aria-labelledby="bestaetigen-titel">
    <div class="karte-kopf"><h2 class="karte-titel" id="bestaetigen-titel">Versand prüfen und beauftragen</h2><?= $bereit['test'] ? '<span class="badge">Testmodus</span>' : '' ?></div>
    <div class="karte-inhalt grid gap-4">
      <dl class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-[max-content_1fr]">
        <dt class="text-leise">Dienst</dt><dd><?= e(Briefdienste::DIENSTE[$bereit['weg']] ?? $bereit['weg']) ?></dd>
        <dt class="text-leise">Versand</dt><dd><?= e($optionText($bereit)) ?></dd>
        <dt class="text-leise">Umfang</dt><dd><?= (int)$bereit['seiten'] ?> <?= (int)$bereit['seiten'] === 1 ? 'Seite' : 'Seiten' ?></dd>
        <dt class="text-leise">Preis laut Dienst<?= $bereit['weg'] === 'pingen' ? ' (Inland)' : '' ?></dt><dd class="font-semibold text-tinte"><?= e($preisText($bereit)) ?></dd>
      </dl>
      <p class="hilfe m-0">Sieh dir vorher die Versandfassung an: Sie weicht vom eigenen Ausdruck ab (ohne Kopfband, Absenderzeile und Faltmarken, Briefpapier am Rand und um die Anschrift beschnitten).</p>
      <form method="post" action="<?= e(url('kommunikation/brief.php')) ?>" class="flex flex-wrap justify-end gap-2">
        <?= csrfFeld() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <input type="hidden" name="auftrag" value="<?= (int)$bereit['id'] ?>">
        <a class="btn btn-rand" target="_blank" rel="noopener" href="<?= e(url('kommunikation/brief-pdf.php', ['id' => $id, 'auftrag' => $bereit['id']])) ?>">Versandfassung ansehen</a>
        <button class="btn btn-primaer" name="online" value="senden" data-bestaetigen="Den Brief jetzt <?= $bereit['test'] ? 'im Testmodus' : 'kostenpflichtig' ?> beauftragen?"><?= $bereit['test'] ? 'Testauftrag senden' : 'Kostenpflichtig beauftragen' ?></button>
      </form>
    </div>
  </section>
<?php endif; ?>
<?php if ($verlauf !== []): ?>
  <section class="karte mt-5 max-w-3xl" aria-labelledby="auftraege-titel">
    <div class="karte-kopf"><h2 class="karte-titel" id="auftraege-titel">Aufträge beim Briefdienst</h2></div>
    <ul class="karte-inhalt grid gap-4">
      <?php foreach ($verlauf as $a): ?>
        <li class="grid gap-2 border-b border-linie pb-4 last:border-b-0 last:pb-0">
          <div class="flex flex-wrap items-center gap-2 text-sm">
            <strong class="text-tinte"><?= e(Briefdienste::DIENSTE[$a['weg']] ?? $a['weg']) ?></strong>
            <span class="badge<?= $a['status'] === 'versendet' ? ' badge-plus' : '' ?>"><?= e($labels[$a['status']] ?? $a['status']) ?></span>
            <?php if ($a['test']): ?><span class="badge">Testmodus</span><?php endif; ?>
            <span class="text-leise"><?= e(datumDe($a['versendet_am'])) ?> · <?= e($optionText($a)) ?> · <?= e($preisText($a)) ?></span>
          </div>
          <?php if ((string)$a['extern_status'] !== ''): ?><p class="hilfe m-0">Meldung des Dienstes: <?= e($a['extern_status']) ?></p><?php endif; ?>
          <?php if ((string)$a['sendung'] !== ''): ?><p class="hilfe m-0">Sendungsnummer: <?= e($a['sendung']) ?></p><?php endif; ?>
          <?php if (in_array($a['status'], ['unklar', 'uebergeben', 'versendet'], true)): ?>
            <form method="post" action="<?= e(url('kommunikation/brief.php')) ?>" class="flex flex-wrap gap-2">
              <?= csrfFeld() ?>
              <input type="hidden" name="id" value="<?= $id ?>">
              <input type="hidden" name="auftrag" value="<?= (int)$a['id'] ?>">
              <button class="btn btn-rand btn-klein" name="online" value="aktualisieren">Status aktualisieren</button>
              <?php if ($darfOnline && $a['status'] === 'uebergeben'): ?><button class="btn btn-geist btn-klein text-minus" name="online" value="stornieren" data-bestaetigen="Den Auftrag beim Dienst stornieren?">Stornieren</button><?php endif; ?>
              <?php if ($darfOnline && $a['status'] === 'unklar'): ?><button class="btn btn-geist btn-klein text-minus" name="online" value="nicht_angekommen" data-bestaetigen="Hast du beim Dienst nachgesehen? Nur wenn der Brief dort nicht liegt, darf er erneut beauftragt werden.">Beim Dienst nicht angekommen</button><?php endif; ?>
            </form>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>
