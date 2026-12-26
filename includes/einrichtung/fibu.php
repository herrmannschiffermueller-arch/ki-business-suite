<?php
// Schritt „Buchführung“: nur wählbar, solange noch nichts gewählt ist; ändern lässt es sich in der FIBU.
return [
    'speichern' => static function (array $post) use ($ich): array {
        db()->beginTransaction();
        try {
            Fibu::einrichten(db(), $ich['org_id'], (string)($post['modus'] ?? ''), (string)($post['kontenrahmen'] ?? Kontenrahmen::STANDARD));
            db()->commit();
        } catch (Throwable $ex) {
            db()->rollBack();
            throw $ex;
        }
        return ['Die Art der Buchführung ist gespeichert.', false];
    },
    'zeigen' => static function () use ($org): void {
        if ($org['fibu_modus'] !== null) {
            ?>
            <p class="text-sm">Gewählt: <strong class="text-tinte"><?= e(Fibu::modusText($org)) ?></strong></p>
            <p class="mt-2 text-sm text-leise">Solange nichts gebucht ist, lässt sich das <a href="<?= e(url('fibu/modus.php')) ?>">in der FIBU ändern</a>.</p>
            <?php
            return;
        }
        ?>
        <form method="post" class="space-y-5">
          <?= csrfFeld() ?>
          <fieldset>
            <legend class="label">Wie führt ihr eure Bücher?</legend>
            <?php foreach (Fibu::MODI as $wert => $text): ?>
              <label class="flex min-h-11 items-center gap-2 text-sm"><input type="radio" name="modus" value="<?= e($wert) ?>" class="size-4" required <?= $wert === 'euer' ? 'checked' : '' ?>> <?= e($text) ?></label>
            <?php endforeach; ?>
          </fieldset>
          <div class="max-w-xs"><label class="label" for="f-rahmen">Kontenrahmen</label><select class="select" id="f-rahmen" name="kontenrahmen"><?= optionen(Kontenrahmen::NAMEN, Kontenrahmen::STANDARD) ?></select></div>
          <div class="flex justify-end"><button class="btn btn-primaer">Speichern und weiter</button></div>
        </form>
        <?php
    },
];
