<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$anfragen = new Anfragen(db(), $ich['org_id']);
$w = ['titel' => '', 'bedarf' => '', 'menge' => '', 'frist' => ''];
$fehler = '';

if (istPost()) {
    // Ist die Anfrage größer als post_max_size, kommt sie leer an – sonst sähe das wie ein Sicherheitsfehler aus.
    $zuGross = $_POST === [] && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
    if (!$zuGross) {
        csrfPruefen();
    }
    $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : '', $_POST));
    try {
        if ($zuGross) {
            throw new EingabeFehler(AnfrageDateien::zuGross());
        }
        // Erst alle Dateien prüfen, damit eine abgelehnte keine halbe Anfrage hinterlässt
        $neueDateien = AnfrageDateien::uploadsLesen($_FILES['dateien'] ?? null);
        if (count($neueDateien) > AnfrageDateien::MAX_ANZAHL) {
            throw new EingabeFehler('Je Vorgang sind höchstens ' . AnfrageDateien::MAX_ANZAHL . ' Dateien möglich.');
        }
        $id = $anfragen->anlegen($w);
        $dateien = new AnfrageDateien(db(), $ich['org_id']);
        foreach ($neueDateien as [$inhalt, $name]) {
            $dateien->speichern($id, (int)$ich['benutzer_id'], $inhalt, $name);
        }
        flash('Anfrage angelegt. Wähle jetzt die Lieferanten aus.');
        umleiten('anfragen/ansehen.php', ['id' => $id]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$liste = $anfragen->liste();
$status = ['offen' => 'Offen', 'vergeben' => 'Vergeben', 'abgebrochen' => 'Abgebrochen'];
$titel = 'Anfragen';
$app = 'anfragen';
$zusatzSkripte = ['js/spracheingabe.js'];
require __DIR__ . '/../includes/kopf.php';
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<div class="grid gap-5 lg:grid-cols-3">
  <section class="karte lg:col-span-2">
    <?php if ($liste === []): ?>
      <div class="p-5"><div class="leer">Noch keine Anfragen. Beschreibe rechts einen Bedarf; die KI schreibt dir die Anfrage-Mails an die Lieferanten.</div></div>
    <?php else: ?>
      <div class="overflow-x-auto"><table class="tabelle">
        <thead><tr><th>Bedarf</th><th>Menge</th><th>Frist</th><th class="text-right">Lieferanten</th><th class="text-right">Angebote</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($liste as $a): ?>
          <tr data-href="<?= e(url('anfragen/ansehen.php', ['id' => $a['id']])) ?>" class="cursor-pointer">
            <td class="font-medium text-tinte"><a class="no-underline hover:underline" href="<?= e(url('anfragen/ansehen.php', ['id' => $a['id']])) ?>"><?= e($a['titel']) ?></a></td>
            <td class="text-leise"><?= e($a['menge']) ?></td>
            <td class="whitespace-nowrap text-leise"><?= $a['frist'] ? e(date('d.m.Y', strtotime($a['frist']))) : '–' ?></td>
            <td class="text-right tabular-nums"><?= (int)$a['lieferanten'] ?></td>
            <td class="text-right tabular-nums"><?= (int)$a['angebote'] ?></td>
            <td><span class="badge<?= $a['status'] === 'offen' ? ' badge-akzent' : '' ?>"><?= e($status[$a['status']]) ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </section>
  <form method="post" enctype="multipart/form-data" class="karte">
    <?= csrfFeld() ?>
    <div class="karte-inhalt grid gap-4">
      <h2 class="text-base font-semibold text-tinte">Neuer Bedarf</h2>
      <div><label class="label" for="f-titel">Was wird gebraucht? *</label><input class="input" id="f-titel" name="titel" data-sprache="text" value="<?= e($w['titel']) ?>" maxlength="150" required placeholder="z. B. Edelstahlband 1.4301, 1,5 mm"></div>
      <div><label class="label" for="f-bedarf">Beschreibung</label><textarea class="input" id="f-bedarf" name="bedarf" data-sprache="text" rows="4" maxlength="5000" placeholder="Spezifikation, Lieferort, Besonderheiten"><?= e($w['bedarf']) ?></textarea></div>
      <div>
        <label class="label" for="f-dateien">Dateien zum Bedarf</label>
        <input class="input" id="f-dateien" type="file" name="dateien[]" multiple accept="<?= e(AnfrageDateien::endungen()) ?>" aria-describedby="f-dateien-hilfe">
        <p class="hilfe mt-1" id="f-dateien-hilfe">PDF, Word, Excel, PowerPoint, OpenDocument, Bilder, TXT oder CSV; höchstens <?= AnfrageDateien::MAX_ANZAHL ?> Dateien mit je <?= AnfrageDateien::MAX_BYTES / 1048576 ?> MB.</p>
      </div>
      <div><label class="label" for="f-menge">Menge</label><input class="input" id="f-menge" name="menge" value="<?= e($w['menge']) ?>" maxlength="60" placeholder="z. B. 12 t pro Quartal"></div>
      <div><label class="label" for="f-frist">Angebotsfrist</label><input class="input" id="f-frist" type="date" name="frist" value="<?= e($w['frist']) ?>"></div>
      <button class="btn btn-primaer">Anfrage anlegen</button>
    </div>
  </form>
</div>
<?php require __DIR__ . '/../includes/fuss.php';
