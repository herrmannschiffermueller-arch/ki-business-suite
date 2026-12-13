<?php
declare(strict_types=1);
// App „Personal“: Urlaub beantragen (Mitarbeiter mit verknüpftem Benutzer) bzw. Abwesenheit jeder Art eintragen (Administratoren,
// sofort genehmigt). ?berechnen=1 liefert die Arbeitstage als JSON für die Live-Anzeige (assets/js/personal.js).
require __DIR__ . '/_personal.php';
$eigene = !$istAdmin;
if ($eigene && $ichMa === null) {
    flash('Dein Benutzerkonto ist noch keinem Mitarbeiter zugeordnet.', 'fehler');
    umleiten('personal/index.php');
}
if (isset($_GET['berechnen'])) {
    header('Content-Type: application/json; charset=utf-8');
    $mid = $eigene ? (int)$ichMa['id'] : (int)($_GET['mitarbeiter_id'] ?? 0);
    $mm = $pers->mitarbeiter($mid);
    try {
        $von = datumEingabe((string)($_GET['von'] ?? ''), 'Von', true);
        $bis = datumEingabe((string)($_GET['bis'] ?? ''), 'Bis', true);
        if ($mm === null || $bis < $von || (int)substr($bis, 0, 4) - (int)substr($von, 0, 4) > 1) {
            throw new EingabeFehler('');
        }
        $tage = Personal::arbeitstage($von, $bis, Personal::arbeitstageListe($mm['arbeitstage']), $pers->einstellungen()['bundesland'],
            !empty($_GET['halb_beginn']), !empty($_GET['halb_ende']) && $von !== $bis);
        $konto = $pers->urlaubskonto($mm, (int)substr($von, 0, 4));
        echo json_encode(['tage' => $tage, 'text' => Personal::tageText($tage), 'verfuegbar' => Personal::tageText($konto['verfuegbar'])], JSON_UNESCAPED_UNICODE);
    } catch (EingabeFehler) {
        echo json_encode(['tage' => null]);
    }
    exit;
}
$w = ['mitarbeiter_id' => $eigene ? (int)$ichMa['id'] : (int)($_GET['mitarbeiter'] ?? 0), 'art' => 'urlaub', 'von' => '', 'bis' => '', 'halb_beginn' => '', 'halb_ende' => '', 'bemerkung' => ''];
$fehler = '';
if (istPost()) {
    csrfPruefen();
    $w = array_merge($w, array_map(fn($v) => is_string($v) ? trim($v) : $v, $_POST));
    if ($eigene) {
        $w['mitarbeiter_id'] = (int)$ichMa['id'];
    }
    try {
        if ($eigene) {
            $pers->beantragen($w, $ich['benutzer_id']);
            flash('Antrag gestellt. Die Administratoren wurden per Mail benachrichtigt; du bekommst ihre Antwort ebenfalls per Mail.');
            umleiten('personal/index.php');
        }
        $pers->eintragen($w, $ich['benutzer_id']);
        flash('Abwesenheit eingetragen.');
        umleiten('personal/abwesenheiten.php', ['jahr' => (int)substr((string)$w['von'], 0, 4), 'monat' => (int)substr((string)$w['von'], 5, 2)]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$titel = $eigene ? 'Urlaub beantragen' : 'Abwesenheit eintragen';
$unter = $eigene ? 'mein' : 'abwesenheiten';
$zusatzSkripte = ['js/personal.js'];
require __DIR__ . '/../includes/kopf.php';
$arten = $eigene ? array_intersect_key(Personal::ARTEN, array_flip(Personal::ANTRAGS_ARTEN)) : Personal::ARTEN;
$mitarbeiter = $eigene ? [] : [0 => '– Mitarbeiter wählen –'] + array_column(array_map(fn($mm) => ['id' => $mm['id'], 'n' => Personal::name($mm)], $pers->mitarbeiterListe()), 'n', 'id');
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5 max-w-2xl" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<form method="post" class="karte max-w-2xl" data-abwesenheit data-url="<?= e(url('personal/abwesenheit.php', ['berechnen' => 1])) ?>">
  <?= csrfFeld() ?>
  <div class="karte-inhalt grid gap-4 sm:grid-cols-2">
    <?php if (!$eigene): ?>
      <div class="sm:col-span-2"><label class="label" for="a-ma">Mitarbeiter</label><select class="select" id="a-ma" name="mitarbeiter_id" required><?= optionen($mitarbeiter, (int)$w['mitarbeiter_id']) ?></select></div>
    <?php endif; ?>
    <div class="sm:col-span-2"><label class="label" for="a-art">Art</label><select class="select" id="a-art" name="art"><?= optionen($arten, $w['art']) ?></select>
      <?php if ($eigene): ?><p class="hilfe">Krankmeldungen trägt ein Administrator ein.</p><?php else: ?><p class="hilfe">Von Administratoren eingetragene Abwesenheiten sind sofort genehmigt.</p><?php endif; ?></div>
    <div>
      <label class="label" for="a-von">Von</label><input class="input" id="a-von" name="von" type="date" value="<?= e((string)$w['von']) ?>" required>
      <label class="mt-2 flex items-center gap-2 text-sm"><input type="checkbox" name="halb_beginn" value="1" class="accent-akzent"<?= !empty($w['halb_beginn']) ? ' checked' : '' ?>> erster Tag nur halb</label>
    </div>
    <div>
      <label class="label" for="a-bis">Bis</label><input class="input" id="a-bis" name="bis" type="date" value="<?= e((string)$w['bis']) ?>" required>
      <label class="mt-2 flex items-center gap-2 text-sm"><input type="checkbox" name="halb_ende" value="1" class="accent-akzent"<?= !empty($w['halb_ende']) ? ' checked' : '' ?>> letzter Tag nur halb</label>
    </div>
    <p class="rounded-md bg-papier px-3 py-2 text-sm text-text sm:col-span-2" data-tage aria-live="polite">Wähle den Zeitraum – die Arbeitstage werden ohne Wochenende und Feiertage berechnet.</p>
    <div class="sm:col-span-2"><label class="label" for="a-bem">Bemerkung</label><textarea class="textarea" id="a-bem" name="bemerkung" rows="2" maxlength="1000"><?= e((string)$w['bemerkung']) ?></textarea></div>
  </div>
  <div class="flex gap-2 border-t border-linie px-5 py-4">
    <button class="btn btn-primaer"><?= $eigene ? 'Antrag stellen' : 'Eintragen' ?></button>
    <a class="btn btn-geist" href="<?= e(url($eigene ? 'personal/index.php' : 'personal/abwesenheiten.php')) ?>">Abbrechen</a>
  </div>
</form>
<?php require __DIR__ . '/../includes/fuss.php';
