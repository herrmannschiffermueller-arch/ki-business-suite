<?php
declare(strict_types=1);
// App „Personal“ (Administratoren): monatlicher Lohnlauf – Werte aus der Lohnabrechnung je Mitarbeiter erfassen (vorbelegt aus
// dem Vormonat bzw. dem Bruttogehalt), Netto wird berechnet; Speichern bucht in die FIBU (Änderung: Storno und Neubuchung).
require __DIR__ . '/_personal.php';
adminPflicht();
$monat = (string)($_GET['monat'] ?? $_POST['monat'] ?? date('Y-m'));
if (!preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $monat)) {
    $monat = date('Y-m');
}
$fehler = '';
$eingabe = null;
if (istPost()) {
    csrfPruefen();
    try {
        if (isset($_POST['loeschen'])) {
            $pers->lohnLoeschen((int)$_POST['loeschen']);
            flash('Lohnwerte gelöscht, die Buchung wurde storniert.');
        } else {
            $eingabe = (array)($_POST['lohn'] ?? []);
            $bisher = array_column($pers->lohnliste($monat), null, 'mitarbeiter_id');
            // Zeilen ohne Werte und ohne gespeicherten Stand überspringen
            $zeilen = array_filter($eingabe, fn($d, $mid) => isset($bisher[$mid])
                || array_filter(array_map(fn($v) => trim((string)$v), (array)$d), fn($v) => $v !== '' && $v !== '0' && $v !== '0,00') !== [], ARRAY_FILTER_USE_BOTH);
            $n = $pers->lohnlaufSpeichern($monat, $zeilen, $ich['benutzer_id']);
            $modus = Apps::an($ich['org'], 'fibu') ? $ich['org']['fibu_modus'] : null;
            flash($n . ($n === 1 ? ' Zeile' : ' Zeilen') . ' gespeichert' . ($modus !== null ? ' und in die FIBU gebucht (geänderte Werte storniert und neu gebucht).' : '.'));
        }
        umleiten('personal/lohn.php', ['monat' => $monat]);
    } catch (EingabeFehler $ex) {
        $fehler = $ex->getMessage();
    }
}
$zeilen = $pers->vorschlag($monat);
$gespeichert = array_filter(array_column($zeilen, 'lohn'));
$monate = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
$j = (int)substr($monat, 0, 4);
$mo = (int)substr($monat, 5, 2);
$vor = sprintf('%04d-%02d', $mo === 1 ? $j - 1 : $j, $mo === 1 ? 12 : $mo - 1);
$nach = sprintf('%04d-%02d', $mo === 12 ? $j + 1 : $j, $mo === 12 ? 1 : $mo + 1);
$modus = Apps::an($ich['org'], 'fibu') ? $ich['org']['fibu_modus'] : null;

$titel = 'Lohnlauf';
$unter = 'lohn';
$zusatzSkripte = ['js/personal.js'];
require __DIR__ . '/../includes/kopf.php';
$wert = function (array $z, string $k) use ($eingabe): string {
    $mid = (int)$z['mitarbeiter']['id'];
    if ($eingabe !== null && isset($eingabe[$mid][$k])) {
        return (string)$eingabe[$mid][$k];
    }
    return $z[$k] > 0 ? Geld::format((int)$z[$k]) : '';
};
?>
<?php if ($fehler !== ''): ?><div class="hinweis hinweis-fehler mb-5" role="alert"><?= e($fehler) ?></div><?php endif; ?>
<div class="mb-4 flex flex-wrap items-center justify-between gap-3">
  <div class="flex items-center gap-2">
    <a class="btn btn-rand btn-icon" href="<?= e(url('personal/lohn.php', ['monat' => $vor])) ?>" aria-label="Vormonat">‹</a>
    <h2 class="min-w-40 text-center font-kopf text-lg font-semibold text-tinte"><?= e($monate[$mo]) ?> <?= $j ?></h2>
    <a class="btn btn-rand btn-icon" href="<?= e(url('personal/lohn.php', ['monat' => $nach])) ?>" aria-label="Folgemonat">›</a>
  </div>
  <p class="max-w-xl text-sm text-leise">Tragt die Werte aus der Lohnabrechnung (Steuerbüro, DATEV) ein. Leere Felder sind aus dem Vormonat bzw. dem Bruttogehalt vorbelegt<?= $gespeichert !== [] ? '; ' . count($gespeichert) . ' von ' . count($zeilen) . ' Zeilen sind gespeichert' : '' ?>.
    <?= $modus === null ? 'Die FIBU ist nicht freigeschaltet – es wird nichts gebucht.' : 'Beim Speichern wird zum Monatsletzten in die FIBU gebucht.' ?></p>
</div>
<?php if ($zeilen === []): ?>
  <section class="karte"><div class="p-5"><div class="leer">In diesem Monat ist niemand beschäftigt. Legt unter „Mitarbeiter“ Mitarbeiter mit Eintrittsdatum an.</div></div></section>
<?php else: ?>
<form method="post" class="karte">
  <?= csrfFeld() ?><input type="hidden" name="monat" value="<?= e($monat) ?>">
  <div class="overflow-x-auto"><table class="tabelle" data-lohnlauf>
    <thead><tr><th>Mitarbeiter</th><th class="text-right">Brutto</th><th class="text-right">Lohnsteuer<span class="block text-[11px] font-normal text-leise">inkl. Soli/KiSt</span></th>
      <th class="text-right">SV Arbeitnehmer</th><th class="text-right">Netto</th><th class="text-right">SV Arbeitgeber</th><th>FIBU</th><th><span class="sr-only">Aktion</span></th></tr></thead>
    <tbody>
    <?php foreach ($zeilen as $z): $mm = $z['mitarbeiter']; $mid = (int)$mm['id']; ?>
      <tr data-zeile>
        <td class="min-w-40"><a class="font-medium text-tinte no-underline hover:underline" href="<?= e(url('personal/mitarbeiter.php', ['id' => $mid])) ?>#lohn"><?= e(Personal::name($mm)) ?></a>
          <span class="block text-xs text-leise"><?= e(Personal::VERTRAGSARTEN[$mm['vertragsart']]) ?><?= $z['lohn'] === null ? ' · Vorschlag' : '' ?></span></td>
        <?php foreach (['brutto' => 'Brutto', 'lohnsteuer' => 'Lohnsteuer', 'sv_an' => 'SV Arbeitnehmer'] as $k => $text): ?>
          <td class="min-w-28"><label class="sr-only" for="l-<?= $mid ?>-<?= $k ?>"><?= e($text . ' ' . Personal::name($mm)) ?></label>
            <input class="input text-right tabular-nums" id="l-<?= $mid ?>-<?= $k ?>" name="lohn[<?= $mid ?>][<?= $k ?>]" value="<?= e($wert($z, $k)) ?>" inputmode="decimal" data-feld="<?= $k ?>" placeholder="0,00"></td>
        <?php endforeach; ?>
        <td class="whitespace-nowrap text-right font-medium tabular-nums text-tinte" data-netto>–</td>
        <td class="min-w-28"><label class="sr-only" for="l-<?= $mid ?>-sv_ag">SV Arbeitgeber <?= e(Personal::name($mm)) ?></label>
          <input class="input text-right tabular-nums" id="l-<?= $mid ?>-sv_ag" name="lohn[<?= $mid ?>][sv_ag]" value="<?= e($wert($z, 'sv_ag')) ?>" inputmode="decimal" data-feld="sv_ag" placeholder="0,00"></td>
        <td class="whitespace-nowrap"><?= $z['lohn'] !== null && $z['lohn']['buchungen'] !== '' ? '<span class="badge badge-plus">gebucht</span>' : ($z['lohn'] !== null ? '<span class="badge">gespeichert</span>' : '<span class="text-leise">–</span>') ?></td>
        <td class="text-right"><?php if ($z['lohn'] !== null): ?><button class="btn btn-geist btn-klein" name="loeschen" value="<?= (int)$z['lohn']['id'] ?>" formnovalidate
          data-bestaetigen="Lohnwerte von <?= e(Personal::name($mm)) ?> für <?= e($monate[$mo] . ' ' . $j) ?> löschen und die Buchung stornieren?">Löschen</button><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="summe"><td>Summe</td><td class="text-right tabular-nums" data-summe="brutto"></td><td class="text-right tabular-nums" data-summe="lohnsteuer"></td>
      <td class="text-right tabular-nums" data-summe="sv_an"></td><td class="text-right tabular-nums" data-summe="netto"></td><td class="text-right tabular-nums" data-summe="sv_ag"></td>
      <td colspan="2" class="text-xs text-leise">Personalkosten <span class="font-medium text-tinte" data-summe="kosten"></span></td></tr></tfoot>
  </table></div>
  <div class="flex flex-wrap items-center gap-3 border-t border-linie px-5 py-4">
    <button class="btn btn-primaer"><?= $modus !== null ? 'Speichern und buchen' : 'Speichern' ?></button>
    <p class="text-xs text-leise">Netto = Brutto − Lohnsteuer − SV-Arbeitnehmeranteil. Personalkosten = Brutto + SV-Arbeitgeberanteil.</p>
  </div>
</form>
<?php endif; ?>
<?php require __DIR__ . '/../includes/fuss.php';
