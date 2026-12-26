<?php
// Abschnitt „Briefdienste“ auf kommunikation/konnektoren.php (nur Administratoren; $ich kommt von dort)
$zugaenge = [];
foreach (Briefdienste::DIENSTE as $kennung => $name) {
    $zugaenge[$kennung] = Briefdienste::zugang(db(), $ich['org_id'], $kennung);
}
$hilfen = [
    'letterxpress' => 'Konto bei LetterXpress anlegen, Guthaben aufladen und im Konto unter „API“ den API-Key erzeugen.',
    'pingen' => 'Konto bei Pingen anlegen und unter „Integrationen“ einen API-Zugang (Client Credentials) erstellen. Der Testmodus braucht ein eigenes Konto in der Testumgebung (Staging). Pingen ist ein Unternehmen in der Schweiz.',
];
?>
<section class="mt-10 max-w-3xl scroll-mt-20" id="briefdienste" aria-labelledby="briefdienste-titel">
  <h2 class="mb-1 text-lg font-semibold text-tinte" id="briefdienste-titel">Briefdienste</h2>
  <p class="mb-4 text-sm text-leise">Ein Briefdienst druckt deinen Geschäftsbrief und verschickt ihn per Post. Eure Organisation nutzt ihr eigenes Konto und bezahlt direkt beim Dienst. Wer senden darf, legst du unter Einstellungen → Benutzer fest.</p>
  <?php foreach (Briefdienste::DIENSTE as $kennung => $name): $z = $zugaenge[$kennung]; ?>
    <details class="karte mb-3"<?= ($_GET['dienst'] ?? '') === $kennung ? ' open' : '' ?>>
      <summary class="karte-kopf cursor-pointer"><span class="karte-titel"><?= e($name) ?></span>
        <?php if ($z !== null): ?><span class="badge badge-plus"><?= !empty($z['test']) ? 'Testmodus' : 'eingerichtet' ?></span><?php else: ?><span class="badge">nicht eingerichtet</span><?php endif; ?>
      </summary>
      <form method="post" action="<?= e(url('kommunikation/konnektoren.php')) ?>" class="karte-inhalt grid gap-4">
        <?= csrfFeld() ?>
        <input type="hidden" name="briefdienst" value="<?= e($kennung) ?>">
        <p class="hilfe m-0"><?= e($hilfen[$kennung]) ?></p>
        <div class="grid gap-3 sm:grid-cols-2">
          <?php foreach (Briefdienste::FELDER[$kennung] as $feld => [$titel, $geheim, $pflicht]): $fid = "bd-$kennung-$feld"; ?>
            <div>
              <label class="label" for="<?= e($fid) ?>"><?= e($titel) ?></label>
              <input class="input" id="<?= e($fid) ?>" name="<?= e($feld) ?>" maxlength="300" spellcheck="false"
                <?php if ($geheim): ?>type="password" autocomplete="new-password" placeholder="<?= $z !== null ? 'gespeichert (leer lassen, um ihn zu behalten)' : '' ?>"<?= $z === null ? ' required' : '' ?>
                <?php else: ?>autocomplete="off" value="<?= e((string)($z[$feld] ?? '')) ?>"<?= $pflicht ? ' required' : '' ?><?php endif; ?>>
            </div>
          <?php endforeach; ?>
        </div>
        <label class="flex items-start gap-2 text-sm text-tinte"><input type="checkbox" name="test" value="1" class="mt-0.5 size-4 accent-[var(--kbs-akzent)]"<?= $z === null || !empty($z['test']) ? ' checked' : '' ?>> Testmodus: Aufträge werden nicht gedruckt und nicht verschickt</label>
        <div class="flex flex-wrap justify-between gap-2">
          <?php if ($z !== null): ?><button class="btn btn-gefahr" name="aktion" value="entfernen" formnovalidate data-bestaetigen="Den Zugang zu <?= e($name) ?> löschen?">Zugang löschen</button><?php else: ?><span></span><?php endif; ?>
          <div class="flex flex-wrap gap-2">
            <button class="btn btn-primaer" name="aktion" value="speichern">Speichern</button>
            <button class="btn btn-rand" name="aktion" value="pruefen">Speichern und Verbindung prüfen</button>
          </div>
        </div>
      </form>
    </details>
  <?php endforeach; ?>
</section>
