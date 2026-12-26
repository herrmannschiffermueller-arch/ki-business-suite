<?php
// Schritt „Organisation“: nur, was für Rechnungen und Briefe fehlt. Eingebunden von einrichtung.php ($e, $ich, $org).
$w = istPost() ? array_merge($org, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST)) : $org;

return [
    'speichern' => static function (array $post) use ($e): array {
        $e->stammdaten('organisation', array_map(fn($v) => is_string($v) ? trim($v) : $v, $post));
        return ['Die Angaben der Organisation sind gespeichert.', false];
    },
    'zeigen' => static function () use ($w): void {
        $feld = static function (string $name, string $breite) use ($w): void {
            [$label, $max, $pflicht] = Organisationen::FELDER[$name];
            echo '<div class="' . $breite . '"><label class="label" for="f-' . $name . '">' . e($label) . ($pflicht ? ' *' : '') . '</label><input class="input" id="f-' . $name . '" name="' . $name
                . '" value="' . e((string)$w[$name]) . '" maxlength="' . $max . '"' . ($pflicht ? ' required' : '') . '></div>';
        };
        ?>
        <form method="post" class="grid gap-4 sm:grid-cols-6">
          <?= csrfFeld() ?>
          <p class="text-sm text-leise sm:col-span-6">Diese Angaben stehen auf Rechnungen und Briefen. Für Rechnungen braucht es die Steuernummer oder die USt-IdNr. und die IBAN.</p>
          <?php
          $feld('strasse', 'sm:col-span-6');
          $feld('plz', 'sm:col-span-2');
          $feld('ort', 'sm:col-span-4');
          $feld('steuernummer', 'sm:col-span-3');
          $feld('ust_id', 'sm:col-span-3');
          $feld('iban', 'sm:col-span-6');
          ?>
          <div class="flex justify-end sm:col-span-6"><button class="btn btn-primaer">Speichern und weiter</button></div>
        </form>
        <?php
    },
];
