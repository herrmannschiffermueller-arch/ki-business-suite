<?php
declare(strict_types=1);

/**
 * Verhindert, dass eine Zahlung zu einer Reise (Vorschuss, Erstattung, Rückzahlung) zweimal in der FIBU steht. Wie bei
 * RechnungGebucht gilt eine freie Buchung oder Importzeile als dieselbe Zahlung, wenn ihr Text die RK-Nummer nennt und
 * der Betrag übereinstimmt – bei Einnahmen und Ausgaben. Ohne Nummer im Text erkennt die Suite das nicht.
 */
final class ReiseGebucht
{
    private const MUSTER = '/\bRK-\d{5}-\d{4}\b/';

    /** Meldung, wenn eine freie Buchung eine in den Reisekosten vermerkte Zahlung wiederholt, sonst null. */
    public static function doppelt(PDO $pdo, int $orgId, string $text, int $betrag): ?string
    {
        foreach (self::nummern($text) as $nummer) {
            $stmt = $pdo->prepare('SELECT id, vorschuss_cent, erstattet_am, rueckzahlung_am, status, stand FROM kbs_reisen WHERE org_id = ? AND nummer = ?');
            $stmt->execute([$orgId, $nummer]);
            if (!($r = $stmt->fetch())) {
                continue;
            }
            $zahlungen = (int)$r['vorschuss_cent'] > 0 ? [(int)$r['vorschuss_cent']] : [];
            if ($r['erstattet_am'] !== null || $r['rueckzahlung_am'] !== null) {
                $p = $pdo->prepare('SELECT betrag_cent, gekuerzt_cent, firma_bezahlt FROM kbs_reise_posten WHERE reise_id = ? AND org_id = ?');
                $p->execute([$r['id'], $orgId]);
                $summen = ReiseRechner::summen($p->fetchAll(), (int)$r['vorschuss_cent']);
                $zahlungen[] = $r['erstattet_am'] !== null ? $summen['auszahlung'] : $summen['rueckzahlung'];
            }
            if ($betrag > 0 && in_array($betrag, $zahlungen, true)) {
                return 'Diese Zahlung zu ' . $nummer . ' ist in den Reisekosten schon erfasst. Sie wird nicht noch einmal gebucht.';
            }
        }
        return null;
    }

    /**
     * Vor Vorschuss, Erstattung und Rückzahlung: Steht die Zahlung schon als freie Buchung in der FIBU (z. B. weil zuerst
     * der Kontoauszug eingelesen wurde)? @throws EingabeFehler
     */
    public static function vorZahlung(PDO $pdo, int $orgId, string $nummer, int $betrag, string $modus): void
    {
        $tabelle = $modus === 'doppik' ? 'kbs_dp_buchungen' : 'kbs_euer_buchungen';
        // Buchungen der App selbst zählen nicht
        $stmt = $pdo->prepare('SELECT buchungen FROM kbs_reisen WHERE org_id = ? AND buchung_art = ?');
        $stmt->execute([$orgId, $modus]);
        $eigene = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $liste) {
            foreach (array_filter(explode(',', (string)$liste)) as $eintrag) {
                $eigene[(int)substr($eintrag, strpos($eintrag, ':') + 1)] = true;
            }
        }
        // Texte und Beträge sind verschlüsselt, verglichen wird deshalb hier
        $stmt = $pdo->prepare("SELECT b.* FROM $tabelle b WHERE b.org_id = ? AND b.storno_von_id IS NULL
            AND NOT EXISTS (SELECT 1 FROM $tabelle s WHERE s.storno_von_id = b.id) ORDER BY b.id");
        $stmt->execute([$orgId]);
        foreach ($stmt->fetchAll() as $b) {
            if (isset($eigene[(int)$b['id']]) || !in_array($nummer, self::nummern((string)$b['text']), true)) {
                continue;
            }
            $gebucht = $modus === 'doppik'
                ? array_sum(array_column((new DpBuchungen($pdo, $orgId))->buchung((int)$b['id'])['zeilen'], 'soll'))
                : Geld::ausDb($b['brutto']);
            if ((int)$gebucht === $betrag) {
                throw new EingabeFehler('Die Zahlung zu ' . $nummer . ' steht schon in der FIBU (Beleg ' . $b['belegnummer'] . '). '
                    . 'Damit sie nicht doppelt gebucht wird: Storniere zuerst diese Buchung und vermerke die Zahlung dann hier.');
            }
        }
    }

    /** @return list<string> */
    private static function nummern(string $text): array
    {
        return preg_match_all(self::MUSTER, mb_strtoupper($text), $m) ? array_values(array_unique($m[0])) : [];
    }
}
