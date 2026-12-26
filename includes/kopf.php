<?php
/**
 * Gemeinsamer Seitenkopf nach der Anmeldung.
 * Erwartet: $titel (string), $app (App-Schlüssel, z. B. „fibu“, für die Hervorhebung im Menü aus menue()), optional $unterNav ([[Text, Pfad, Schlüssel], …];
 * als Aufklappmenü [Text, [[Text, Pfad, Schlüssel], …]]),
 * $unter (aktiver Unterpunkt), $kopfAktionen (HTML rechts neben dem Titel), $zusatzSkripte (Pfade unter assets/).
 * Die Apps stehen in der linken Seitenleiste (includes/seitenleiste.php). Ist $eigeneUeberschrift gesetzt (true), entfällt der
 * Titelbereich; die Seite bringt dann ihre eigene Überschrift mit (Übersicht).
 */
declare(strict_types=1);

$ich = anmeldungPflicht();
$org = $ich['org'];
$kopfBenutzer = $ich['benutzer'];
$app = $app ?? 'start';
$unterNav = $unterNav ?? [];
$unter = $unter ?? '';
$titel = $titel ?? 'KI Business Suite';
$kopfAktionen = $kopfAktionen ?? '';
$zusatzSkripte = $zusatzSkripte ?? [];
$kopfHatLogo = Logo::pfad($org['logo_datei']) !== null;
$kopfMenue = menue();
// Verbundene Konnektoren erscheinen im Menü fett, nicht verbundene grau
$kopfVerbunden = Konnektoren::verbunden(db(), $org, (int)$ich['benutzer_id'], $kopfBenutzer['rolle'] === 'admin');
$kopfOhneTitel = $eigeneUeberschrift ?? false;
require_once __DIR__ . '/seitenleiste.php';
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf" content="<?= e(csrfToken()) ?>">
<meta name="basis" content="<?= e(basisUrl()) ?>">
<title><?= e($titel) ?> · <?= e($org['name']) ?></title>
<link rel="icon" href="<?= e(asset('img/favicon.png')) ?>" type="image/png">
<link rel="apple-touch-icon" href="<?= e(asset('img/apple-touch-icon.png')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<style><?= Themen::cssFuerOrg($org) ?></style>
</head>
<body class="min-h-screen">
<a href="#inhalt" class="sr-only focus:not-sr-only focus:absolute focus:left-4 focus:top-4 focus:z-50 focus:rounded-md focus:bg-flaeche focus:px-3 focus:py-2">Zum Inhalt springen</a>
<header class="app-kopf sticky top-0 z-40">
  <div class="flex h-14 items-stretch gap-2 px-4 sm:px-6">
    <a href="<?= e(url('index.php')) ?>" class="mr-3 flex min-w-0 items-center gap-2.5 text-inherit no-underline">
      <?php if ($kopfHatLogo): ?>
        <span class="grid size-9 shrink-0 place-items-center overflow-hidden rounded-md bg-white p-1"><img src="<?= e(url('logo.php')) ?>" alt="" class="max-h-full max-w-full object-contain"></span>
      <?php else: ?>
        <span class="grid size-9 shrink-0 place-items-center rounded-md bg-akzent font-kopf text-sm font-bold text-akzent-text"><?= e(initialen($org['name'])) ?></span>
      <?php endif; ?>
      <span class="hidden truncate font-kopf text-[15px] font-semibold sm:block sm:max-w-[24rem]"><?= e($org['name']) ?></span>
      <span class="hidden shrink-0 whitespace-nowrap font-kopf text-[15px] font-normal opacity-80 sm:block">(<?= e($org['kennung']) ?>)</span>
    </a>
    <div class="ml-auto hidden items-center gap-1 lg:flex">
      <a href="<?= e(url('support.php')) ?>" class="nav-link flex h-9 items-center gap-1.5 rounded-md px-2.5 text-sm font-medium no-underline"<?= $app === 'support' ? ' aria-current="page"' : '' ?> title="<?= e(Support::telefon() !== '' ? 'Support: Telefon ' . Support::telefon() . ' oder Formular' : 'Support: Formular') ?>" aria-label="Support"><?= supportSymbol() ?><span class="hidden xl:inline">Support</span></a>
      <a href="<?= e(url('einstellungen/index.php')) ?>" class="nav-link flex h-9 items-center gap-2 rounded-md px-2 text-sm no-underline"<?= $app === 'einstellungen' ? ' aria-current="page"' : '' ?> title="Einstellungen und Profil">
        <?= profilbildHtml($kopfBenutzer, 'size-7 bg-white/15 text-xs ring-2 ring-white/25') ?>
        <span class="max-w-[9rem] truncate"><?= e($kopfBenutzer['name']) ?></span>
      </a>
      <form method="post" action="<?= e(url('abmelden.php')) ?>" class="flex items-center">
        <?= csrfFeld() ?>
        <button type="submit" class="nav-link h-9 cursor-pointer rounded-md px-3 text-sm font-medium hover:bg-white/10">Abmelden</button>
      </form>
    </div>
    <details class="relative ml-auto flex items-center lg:hidden">
      <summary class="flex h-9 cursor-pointer list-none items-center gap-2 self-center rounded-md px-3 text-sm font-medium hover:bg-white/10" aria-label="Menü öffnen">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg> Menü
        <?= profilbildHtml($kopfBenutzer, 'ml-1 size-7 bg-white/15 text-xs ring-2 ring-white/25') ?>
      </summary>
      <div class="absolute right-0 top-12 max-h-[calc(100vh-4rem)] w-64 overflow-y-auto rounded-xl bg-flaeche p-2 text-text shadow-xl ring-1 ring-linie">
        <?php foreach ($kopfMenue as [$kopfSchluessel, $kopfText, $kopfPfad, $kopfEintraege]): ?>
          <?php if ($kopfPfad !== null): ?>
            <a href="<?= e(url($kopfPfad)) ?>" class="block rounded-md px-3 py-2 text-sm no-underline hover:bg-papier<?= $kopfSchluessel === $app ? ' bg-papier font-semibold text-tinte' : '' ?>"><?= e($kopfText) ?></a>
          <?php else: ?>
            <p class="mt-2 px-3 pb-1 text-[11px] font-semibold uppercase tracking-wider text-leise"><?= e($kopfText) ?></p>
            <?php foreach ($kopfEintraege as $kopfEintrag): if ($kopfEintrag[1] === null): ?>
              <p class="mt-2 px-3 pb-1 pl-5 text-[11px] font-semibold uppercase tracking-wider text-leise"><?= e($kopfEintrag[0]) ?></p>
              <?php continue; endif; $kopfAn = menueAktiv($kopfEintrag, $app); ?>
              <?php if ($kopfEintrag[1] === 'kommunikation/konnektoren.php'): $kopfWahl = $kopfAn ? Konnektoren::wahl($_GET['app'] ?? null) : null; ?>
                <details class="group/kon" data-bleibt<?= $kopfAn ? ' open' : '' ?>>
                  <summary class="flex cursor-pointer list-none items-center rounded-md py-2 pl-5 pr-3 text-sm hover:bg-papier [&::-webkit-details-marker]:hidden<?= $kopfAn ? ' font-semibold text-tinte' : '' ?>"><?= e($kopfEintrag[0]) ?>
                    <svg class="ml-auto size-4 shrink-0 text-leise transition-transform group-open/kon:rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
                  </summary>
                  <a href="<?= e(url($kopfEintrag[1])) ?>" class="block rounded-md py-2 pl-8 pr-3 text-sm no-underline hover:bg-papier<?= $kopfAn && $kopfWahl === null ? ' bg-papier font-semibold text-tinte" aria-current="page' : '' ?>">Alle Konnektoren</a>
                  <?php foreach (Konnektoren::APPS as $kopfKennung => $kopfKonnektor): ?>
                    <a href="<?= e(url($kopfEintrag[1], ['app' => $kopfKennung])) ?>" class="flex items-center gap-2 rounded-md py-2 pl-8 pr-3 text-sm no-underline hover:bg-papier<?= $kopfKennung === $kopfWahl ? ' bg-papier font-semibold text-tinte" aria-current="page' : (in_array($kopfKennung, $kopfVerbunden, true) ? ' font-semibold text-tinte' : ' text-leise') ?>"><?= Konnektoren::symbol($kopfKennung, 'size-[18px]' . (in_array($kopfKennung, $kopfVerbunden, true) ? '' : ' opacity-60 grayscale')) ?><?= e($kopfKonnektor['name']) ?><?= in_array($kopfKennung, $kopfVerbunden, true) ? '' : '<span class="sr-only"> (nicht verbunden)</span>' ?></a>
                  <?php endforeach; ?>
                  <?php if ($kopfBenutzer['rolle'] === 'admin'): ?>
                    <a href="<?= e(url($kopfEintrag[1])) ?>#briefdienste" class="block rounded-md py-2 pl-8 pr-3 text-sm no-underline hover:bg-papier">Briefdienste</a>
                  <?php endif; ?>
                </details>
              <?php else: ?>
                <a href="<?= e(url($kopfEintrag[1])) ?>" class="block rounded-md py-2 pl-5 pr-3 text-sm no-underline hover:bg-papier<?= $kopfAn ? ' bg-papier font-semibold text-tinte" aria-current="page' : '' ?>"><?= e($kopfEintrag[0]) ?></a>
              <?php endif; ?>
            <?php endforeach; ?>
          <?php endif; ?>
        <?php endforeach; ?>
        <hr class="my-2 border-linie">
        <a href="<?= e(url('einstellungen/index.php')) ?>" class="block rounded-md px-3 py-2 text-sm no-underline hover:bg-papier">Einstellungen</a>
        <a href="<?= e(url('support.php')) ?>" class="flex items-center gap-2 rounded-md px-3 py-2 text-sm no-underline hover:bg-papier<?= $app === 'support' ? ' bg-papier font-semibold text-tinte' : '' ?>"><?= supportSymbol() ?> Support</a>
        <form method="post" action="<?= e(url('abmelden.php')) ?>"><?= csrfFeld() ?><button class="w-full cursor-pointer rounded-md px-3 py-2 text-left text-sm hover:bg-papier">Abmelden</button></form>
      </div>
    </details>
  </div>
</header>

<div class="lg:flex">
<aside class="nicht-drucken sticky top-14 hidden h-[calc(100vh-3.5rem)] w-60 shrink-0 overflow-y-auto border-r border-linie bg-flaeche px-3 py-4 lg:block">
  <?= seitenleisteHtml($kopfMenue, $app, seitenleisteZaehler($ich), $kopfVerbunden, $kopfBenutzer['rolle'] === 'admin') ?>
</aside>
<div class="min-w-0 flex-1">
<?php if (!$kopfOhneTitel): ?>
<div id="seitenkopf" class="border-b border-linie bg-flaeche lg:sticky lg:top-14 lg:z-30">
  <div class="w-full px-4 pt-6 sm:px-6<?= $unterNav === [] ? ' pb-5' : ' pb-3' ?>">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <h1 id="seitentitel" class="text-2xl font-semibold sm:text-[1.75rem]"><?= e($titel) ?></h1>
      <?php if ($kopfAktionen !== ''): ?><div class="flex flex-wrap items-center gap-2"><?= $kopfAktionen ?></div><?php endif; ?>
    </div>
    <?php if ($unterNav !== []): ?>
      <nav class="reiter -mx-1 mt-4" aria-label="Bereiche">
        <?php foreach ($unterNav as $kopfReiter): ?>
          <?php if (is_array($kopfReiter[1])): ?>
            <details class="reiter-klappe">
              <summary<?= in_array($unter, array_column($kopfReiter[1], 2), true) ? ' class="reiter-an"' : '' ?>><?= e($kopfReiter[0]) ?>
                <svg class="size-3.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
              </summary>
              <div>
                <?php foreach ($kopfReiter[1] as [$kopfText, $kopfPfad, $kopfSchluessel]): ?>
                  <a href="<?= e(url($kopfPfad)) ?>"<?= $kopfSchluessel === $unter ? ' aria-current="page"' : '' ?>><?= e($kopfText) ?></a>
                <?php endforeach; ?>
              </div>
            </details>
          <?php else: ?>
            <a href="<?= e(url($kopfReiter[1])) ?>"<?= $kopfReiter[2] === $unter ? ' aria-current="page"' : '' ?>><?= e($kopfReiter[0]) ?></a>
          <?php endif; ?>
        <?php endforeach; ?>
      </nav>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<main id="inhalt" class="w-full px-4 py-6 sm:px-6">
<?php if (Apps::imTestmodus($org)): $kopfTestRest = Apps::testTageRest($org); ?>
  <?php if (Apps::testAbgelaufen($org)): ?>
    <div class="hinweis hinweis-fehler mb-5" role="alert">Der kostenlose Testzeitraum ist am <?= e(Apps::testBisText($org)) ?> abgelaufen. Die Apps sind gesperrt, eure Daten bleiben erhalten. <?= $kopfBenutzer['rolle'] === 'admin' ? 'Wählt jetzt die gewünschten Apps und die Zahlungsweise, dann sind sie sofort wieder freigeschaltet. <a href="' . e(url('einstellungen/kunde-werden.php')) . '" class="font-semibold underline underline-offset-2">Jetzt Kunde werden</a>' : 'Bitte wende dich an den Administrator eurer Organisation, um Kunde zu werden.' ?></div>
  <?php else: ?>
    <div class="mb-5 rounded-lg border border-akzent/40 bg-akzent-hauch/60 px-4 py-2.5 text-sm text-text" role="status"><strong class="font-medium">Kostenloser Testzeitraum:</strong> noch <?= (int)$kopfTestRest ?> <?= $kopfTestRest === 1 ? 'Tag' : 'Tage' ?> (bis <?= e(Apps::testBisText($org)) ?>), <?= e(Apps::testUmfang($org['paket'] ?? null)) ?> freigeschaltet.<?php if ($kopfBenutzer['rolle'] === 'admin'): ?> <a href="<?= e(url('einstellungen/kunde-werden.php')) ?>" class="font-medium text-akzent-lesbar underline underline-offset-2">Schon überzeugt? Jetzt Kunde werden</a><?php endif; ?></div>
  <?php endif; ?>
<?php endif; ?>
<?php foreach (flashHolen() as $kopfFlash): ?>
  <div class="hinweis <?= $kopfFlash['art'] === 'fehler' ? 'hinweis-fehler' : 'hinweis-ok' ?> mb-5" role="<?= $kopfFlash['art'] === 'fehler' ? 'alert' : 'status' ?>"><?= e($kopfFlash['text']) ?></div>
<?php endforeach; ?>
