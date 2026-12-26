<?php
declare(strict_types=1);
// Einrichtungsassistent für Administratoren: je Aufruf ein Schritt. Jeder Schritt liegt in includes/einrichtung/<kennung>.php
// und liefert ['zeigen' => Ausgabe mit eigenen Formularen, 'speichern' => fn(array $post): array{0:string,1:bool}
// (Meldung, auf dem Schritt bleiben)]. Gespeichert wird mit denselben Methoden wie in den Einstellungen.
require __DIR__ . '/includes/bootstrap.php';
$ich = adminPflicht();
if (!Einrichtung::bereit($ich['org'])) {
    umleiten('index.php');
}
$e = new Einrichtung(db(), $ich['org_id']);
$org = $ich['org'];

$wunsch = is_string($_GET['schritt'] ?? null) ? $_GET['schritt'] : null;
$schritt = $wunsch === 'weiter' ? null : $e->waehlen($wunsch);
$zumSchritt = static fn(?string $s): string => 'einrichtung.php?schritt=' . ($s ?? 'weiter');
$datei = $schritt === null ? null : __DIR__ . '/includes/einrichtung/' . $schritt . '.php';
$teil = $datei !== null && is_file($datei) ? require $datei : null;
$fehler = '';

// Der Schritt steht immer in der Adresse: Die Formulare senden an sie, und nach dem Speichern wäre sonst der nächste gemeint
if (!istPost() && $wunsch !== 'weiter' && $wunsch !== $schritt) {
    umleiten($zumSchritt($schritt));
}

if (istPost()) {
    csrfPruefen();
    $aktion = (string)($_POST['aktion'] ?? 'speichern');
    try {
        if ($aktion === 'beenden') {
            $e->beenden();
            flash('Der Einrichtungsassistent ist beendet. Du findest ihn weiterhin unter „Einstellungen“.');
            umleiten('index.php');
        }
        if ($e->gueltig($wunsch) === null) {
            umleiten($zumSchritt($schritt));
        }
        if ($schritt !== null && $aktion === 'spaeter') {
            umleiten($zumSchritt($e->offen($schritt)));
        }
        if ($schritt !== null && $aktion === 'ohne') {
            $e->ohne($schritt);
            umleiten($zumSchritt($e->offen($schritt)));
        }
        if ($teil !== null) {
            [$meldung, $bleiben] = ($teil['speichern'])($_POST);
            if ($meldung !== '') {
                flash($meldung);
            }
            umleiten($zumSchritt($bleiben ? $schritt : $e->offen($schritt)));
        }
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}

$schritte = $e->schritte();
if ($schritt === null && $e->offen() === null) {
    $e->beenden();
}

$titel = 'Einrichtungsassistent';
$app = 'einstellungen';
$zusatzSkripte = $teil['skripte'] ?? [];
require __DIR__ . '/includes/kopf.php';
?>
<div class="max-w-3xl">
  <nav aria-label="Schritte der Einrichtung">
    <ol class="mb-5 flex flex-wrap gap-2">
      <?php $nr = 0; foreach ($schritte as $kennung => $s): $nr++; ?>
        <li>
          <a href="<?= e(url($zumSchritt($kennung))) ?>"<?= $kennung === $schritt ? ' aria-current="step"' : '' ?> class="flex min-h-10 items-center gap-2 rounded-md border px-3 text-sm no-underline <?= $kennung === $schritt ? 'border-akzent bg-akzent-hauch font-semibold text-tinte' : 'border-linie bg-flaeche text-text hover:bg-papier' ?>">
            <span class="grid size-6 shrink-0 place-items-center rounded-full text-xs font-semibold <?= $s['erledigt'] ? 'bg-plus text-white' : 'bg-primaer text-primaer-text' ?>" aria-hidden="true"><?= $s['erledigt'] ? '✓' : $nr ?></span>
            <?= e($s['name']) ?><?php if ($s['erledigt']): ?><span class="sr-only">, erledigt</span><?php endif; ?>
          </a>
        </li>
      <?php endforeach; ?>
    </ol>
  </nav>

  <?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>

  <?php if ($schritt === null): ?>
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel">Als Nächstes</h2></div>
      <div class="karte-inhalt">
        <p class="text-sm text-leise">Das lohnt sich, sobald die Grundlagen stehen:</p>
        <ul class="mt-3 grid gap-2">
          <?php
          $links = [];
          if (Apps::an($org, 'rechnungen')) {
              $links[] = ['einstellungen/rechnungsvorlage.php', 'Rechnungsvorlage gestalten'];
          }
          $links[] = ['einstellungen/benutzer.php', 'Benutzer einladen'];
          $links[] = ['kontakte/import.php', 'Kontakte importieren'];
          if (Apps::an($org, 'mitglieder')) {
              $links[] = ['mitglieder/index.php', 'Mitglieder erfassen'];
              $links[] = ['einstellungen/beitraege.php', 'Mitgliedsbeiträge festlegen'];
          }
          foreach ($links as [$pfad, $text]): ?>
            <li><a href="<?= e(url($pfad)) ?>" class="flex min-h-11 items-center rounded-md border border-linie px-3 text-sm no-underline hover:bg-papier"><?= e($text) ?></a></li>
          <?php endforeach; ?>
        </ul>
        <p class="mt-4"><a class="btn btn-primaer" href="<?= e(url('index.php')) ?>">Zur Übersicht</a></p>
      </div>
    </section>
  <?php else: ?>
    <section class="karte">
      <div class="karte-kopf"><h2 class="karte-titel"><?= e($schritte[$schritt]['name']) ?></h2><?= $schritte[$schritt]['erledigt'] ? '<span class="badge badge-plus">erledigt</span>' : '' ?></div>
      <div class="karte-inhalt">
        <?php if ($teil !== null): ($teil['zeigen'])(); endif; ?>
      </div>
    </section>
    <form method="post" class="mt-4 flex flex-wrap items-center gap-2">
      <?= csrfFeld() ?>
      <button name="aktion" value="spaeter" class="btn btn-rand">Später</button>
      <?php if ($schritt !== 'organisation' && !$schritte[$schritt]['erledigt']): ?><button name="aktion" value="ohne" class="btn btn-rand">Brauche ich nicht</button><?php endif; ?>
      <span class="grow"></span>
      <a class="btn btn-rand" href="<?= e(url('index.php')) ?>">Später weitermachen</a>
      <button name="aktion" value="beenden" class="btn btn-rand">Ohne Assistent einrichten</button>
    </form>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/fuss.php'; ?>
