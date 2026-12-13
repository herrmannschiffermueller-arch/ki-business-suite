<?php
/** Rahmen für die Seiten vor der Anmeldung (Anmelden, Registrieren). */
declare(strict_types=1);

/** Farben und Schrift der Suite selbst (aus dem Logo kbs-logo): Navy, Blau, Violett, Plus Jakarta Sans. */
function suiteCss(): string
{
    return Themen::css('logo', '#0c184b', '#085ec6')
        . ':root{--kbs-font-kopf:"Plus Jakarta Sans",system-ui,sans-serif;--kbs-font-text:"Plus Jakarta Sans",system-ui,sans-serif}';
}

/** Marke der Suite für Kopfzeilen: Sechseck-Zeichen aus dem Logo und „KI Business Suite“. */
function suiteMarke(bool $hell = false): string
{
    return '<img src="' . e(asset('img/kbs-zeichen.webp')) . '" width="228" height="251" alt="" class="h-9 w-auto">'
        . '<span class="text-[17px] font-bold tracking-tight ' . ($hell ? 'text-white' : 'text-[#1c2433]') . '" style="font-family:\'Plus Jakarta Sans\',system-ui,sans-serif">'
        . '<span style="background:linear-gradient(90deg,' . ($hell ? '#3fd4f0,#4f8dff' : '#0fb5d6,#1d4ed8') . ');-webkit-background-clip:text;background-clip:text;color:transparent">KI</span> Business Suite</span>';
}

/** Dünne Linie im Farbverlauf des Logos (Cyan → Blau → Violett). */
function suiteLinie(string $klasse = ''): string
{
    return '<div class="h-[3px] ' . e($klasse) . '" style="background:linear-gradient(90deg,#19c6e8,#2563eb 45%,#8b5cf6)" aria-hidden="true"></div>';
}

function eingangKopf(string $titel, string $thema = 'hanse', string $bodyKlasse = '', ?string $css = null): void
{
    ?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="basis" content="<?= e(basisUrl()) ?>">
<title><?= e($titel) ?> · KI Business Suite</title>
<link rel="icon" href="<?= e(asset('img/favicon.png')) ?>" type="image/png">
<link rel="apple-touch-icon" href="<?= e(asset('img/apple-touch-icon.png')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<style id="thema-css"><?= $css ?? Themen::css($thema) ?></style>
</head>
<body class="min-h-screen <?= e($bodyKlasse) ?>">
<?php
}

function eingangFuss(array $skripte = []): void
{
    foreach ($skripte as $s) {
        echo '<script src="' . e(asset($s)) . '" defer></script>' . "\n";
    }
    echo "</body>\n</html>\n";
}

/** Kopfzeile der Plattform-Verwaltung (Betreiber) mit Support-Link; $aktiv = 'plattform' oder 'support'. */
function plattformKopfzeile(array $admin, string $aktiv = 'plattform'): string
{
    ob_start(); ?>
<header class="border-b border-linie bg-flaeche">
  <div class="mx-auto flex h-16 max-w-6xl items-center gap-3 px-4 sm:px-6">
    <a href="<?= e(url('plattform/index.php')) ?>" class="flex items-center gap-2.5 no-underline"><?= suiteMarke() ?></a>
    <span class="badge badge-akzent ml-1 hidden sm:inline-flex">Plattform-Verwaltung</span>
    <div class="ml-auto flex items-center gap-2">
      <a href="<?= e(url('support.php')) ?>" class="btn btn-geist btn-klein"<?= $aktiv === 'support' ? ' aria-current="page"' : '' ?>><?= supportSymbol() ?> Support</a>
      <span class="hidden max-w-[14rem] truncate text-sm text-leise md:block" title="Angemeldet als <?= e($admin['benutzername']) ?>"><?= e($admin['name']) ?></span>
      <form method="post" action="<?= e(url('abmelden.php')) ?>">
        <?= csrfFeld() ?>
        <button type="submit" class="btn btn-rand btn-klein">Abmelden</button>
      </form>
    </div>
  </div>
  <?= suiteLinie() ?>
</header>
<?php
    return (string)ob_get_clean();
}

/** Das Kästchen „Ich bin kein Roboter“ samt Honigtopf und Startmarke. */
function captchaFeld(): string
{
    ob_start(); ?>
<div class="captcha" data-captcha data-quelle="<?= e(url('captcha.php')) ?>" data-zustand="offen">
  <input type="hidden" name="captcha" value="">
  <input type="hidden" name="formular_start" value="<?= e(Captcha::startMarke()) ?>">
  <div class="absolute -left-[9999px] h-px w-px overflow-hidden" aria-hidden="true">
    <label>Bitte leer lassen <input type="text" name="<?= Captcha::HONIGTOPF ?>" tabindex="-1" autocomplete="off"></label>
  </div>
  <button type="button" class="captcha-knopf flex w-full cursor-pointer items-center gap-3 rounded-lg border border-linie bg-flaeche px-4 py-3 text-left hover:border-akzent/60" aria-describedby="captcha-status">
    <span class="captcha-kasten grid size-6 shrink-0 place-items-center rounded-[5px] border-2 border-leise/50 bg-flaeche"></span>
    <span class="flex-1 text-sm font-medium text-tinte">Ich bin kein Roboter</span>
    <span class="text-[11px] leading-tight text-leise">ohne Tracking<br>ohne Google</span>
  </button>
  <p id="captcha-status" class="mt-1.5 min-h-4 text-xs text-leise" aria-live="polite"></p>
</div>
<?php
    return (string)ob_get_clean();
}

