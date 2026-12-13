<?php
// Öffentlich: Abmelden von Marketing-Mails einer Organisation über den Link in der Mail (?t=<Token>).
// GET zeigt eine Bestätigung (Link-Prüfer der Mailprogramme melden so niemanden versehentlich ab),
// POST meldet ab – auch als One-Click nach RFC 8058 (Kopf List-Unsubscribe-Post).
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/eingang.php';
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$e = Marketing::nachToken(db(), $token);
$erledigt = false;
if ($e !== null && istPost()) {
    Marketing::abmelden(db(), $token);
    $erledigt = true;
    if (($_POST['List-Unsubscribe'] ?? '') === 'One-Click') {
        http_response_code(200);
        exit('OK');
    }
}
$org = $e !== null ? (new Organisationen(db()))->nachId((int)$e['org_id']) : null;
eingangKopf('Abmelden', 'hanse', 'bg-papier', $org !== null ? Themen::cssFuerOrg($org) : null);
?>
<main class="mx-auto flex min-h-screen max-w-lg items-center px-4">
  <div class="karte w-full">
    <div class="karte-inhalt space-y-4">
      <?php if ($e === null): ?>
        <h1 class="font-kopf text-xl font-semibold text-tinte">Link ungültig</h1>
        <p class="text-sm text-text">Dieser Abmeldelink ist ungültig oder unvollständig. Bitte den Link aus der E-Mail vollständig öffnen.</p>
      <?php elseif ($erledigt): ?>
        <h1 class="font-kopf text-xl font-semibold text-tinte">Sie sind abgemeldet</h1>
        <p class="text-sm text-text"><?= e($e['email']) ?> erhält keine weiteren Marketing-E-Mails von <?= e($e['org_name']) ?>.</p>
      <?php else: ?>
        <h1 class="font-kopf text-xl font-semibold text-tinte">Keine weiteren E-Mails?</h1>
        <p class="text-sm text-text">Möchten Sie keine Marketing-E-Mails mehr von <strong><?= e($e['org_name']) ?></strong> an <?= e($e['email']) ?> erhalten?</p>
        <form method="post">
          <input type="hidden" name="t" value="<?= e($token) ?>">
          <button class="btn btn-primaer w-full">Ja, abmelden</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</main>
<?php eingangFuss();
