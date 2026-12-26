<?php
// Schritt „Erscheinungsbild“: Logo und Farbschema, gespeichert wie unter Einstellungen → Organisation.
$w = istPost() ? array_merge($org, array_filter($_POST, 'is_string')) : $org;

return [
    'skripte' => ['js/registrierung.js'],
    'speichern' => static function (array $post) use ($e, $ich, $org): array {
        $orgs = new Organisationen(db());
        $neuesLogo = null;
        try {
            $neuesLogo = Logo::speichern($_FILES['logo'] ?? null);
            if (($post['thema'] ?? '') === 'logo' && $neuesLogo === null && Logo::pfad($org['logo_datei']) === null) {
                throw new EingabeFehler('Für das Thema „Aus dem Logo“ bitte ein Logo hochladen.');
            }
            $e->stammdaten('design', array_filter($post, 'is_string'));
        } catch (EingabeFehler $ex) {
            Logo::loeschen($neuesLogo);
            throw $ex;
        }
        if ($neuesLogo !== null) {
            Logo::loeschen($org['logo_datei']);
            $orgs->setzeLogo($ich['org_id'], $neuesLogo);
        }
        $e->merken('design');
        return ['Das Erscheinungsbild ist gespeichert.', false];
    },
    'zeigen' => static function () use ($w, $org): void {
        $themaGewaehlt = $w['thema'];
        $themaPrimaer = $w['thema_primaer'];
        $themaAkzent = $w['thema_akzent'];
        $logoUrl = Logo::pfad($org['logo_datei']) ? url('logo.php') . '?v=' . e((string)$org['logo_datei']) : null;
        ?>
        <form method="post" enctype="multipart/form-data">
          <?= csrfFeld() ?>
          <input type="hidden" name="MAX_FILE_SIZE" value="<?= Logo::MAX_BYTES ?>">
          <?php require __DIR__ . '/../themen-karten.php'; ?>
          <div class="mt-5 flex justify-end"><button class="btn btn-primaer">Speichern und weiter</button></div>
        </form>
        <?php
    },
];
