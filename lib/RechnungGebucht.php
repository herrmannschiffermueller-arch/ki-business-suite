<?php
declare(strict_types=1);

/**
 * Verhindert, dass die Zahlung einer Rechnung zweimal in der FIBU steht: einmal über „Als bezahlt markieren“ und einmal als
 * freie Buchung (von Hand oder importiert). Als dieselbe Zahlung gilt eine Buchung, deren Text die RE-Nummer nennt und deren
 * Betrag übereinstimmt; andere Beträge (z. B. Mahngebühr zu RE-…) bleiben erlaubt. Stornierte Buchungen zählen nicht.
 */
final class RechnungGebucht
{
    private const MUSTER = '/\bRE-\d{4,5}-\d{4}\b/';

    /** Meldung, wenn eine freie Einnahme (EÜR) die schon gebuchte Zahlung einer bezahlten Rechnung wiederholt, sonst null. */
    public static function euerDoppelt(PDO $pdo, int $orgId, string $text, int $brutto): ?string
    {
        foreach (self::bezahlte($pdo, $orgId, $text) as $r) {
            $stmt = $pdo->prepare('SELECT b.belegnummer, b.brutto FROM kbs_euer_buchungen b WHERE b.org_id = ? AND b.rechnung_id = ? AND b.storno_von_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM kbs_euer_buchungen s WHERE s.storno_von_id = b.id) ORDER BY b.id');
            $stmt->execute([$orgId, $r['id']]);
            $gebucht = array_map(fn($b) => [$b['belegnummer'], Geld::ausDb($b['brutto'])], $stmt->fetchAll());
            // je Steuersatz eine Buchung: Einzelbetrag oder Summe
            if ($gebucht !== [] && in_array($brutto, [...array_column($gebucht, 1), array_sum(array_column($gebucht, 1))], true)) {
                return self::meldung($r['nummer'], $gebucht[0][0]);
            }
        }
        return null;
    }

    /** Wie euerDoppelt() für einen Buchungssatz der doppelten Buchführung; $zeilen mit konto_id, soll und haben. */
    public static function doppikDoppelt(PDO $pdo, int $orgId, string $text, array $zeilen): ?string
    {
        $betrag = null;
        foreach (self::bezahlte($pdo, $orgId, $text) as $r) {
            $betrag ??= self::zahlung($pdo, $orgId, $zeilen);
            if ($betrag === 0) {
                return null;
            }
            $stmt = $pdo->prepare('SELECT b.id FROM kbs_dp_buchungen b WHERE b.org_id = ? AND b.rechnung_id = ? AND b.id <> ? AND b.storno_von_id IS NULL
                AND NOT EXISTS (SELECT 1 FROM kbs_dp_buchungen s WHERE s.storno_von_id = b.id) ORDER BY b.id');
            $stmt->execute([$orgId, $r['id'], (int)$r['forderung_buchung_id']]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $b = (new DpBuchungen($pdo, $orgId))->buchung((int)$id);
                if (self::zahlung($pdo, $orgId, $b['zeilen']) === $betrag) {
                    return self::meldung($r['nummer'], $b['belegnummer']);
                }
            }
        }
        return null;
    }

    /**
     * Steht die Zahlung einer offenen Rechnung schon als freie Buchung in der FIBU? $betrag: noch offener Bruttobetrag.
     * @throws EingabeFehler
     */
    public static function vorZahlung(PDO $pdo, int $orgId, array $r, int $betrag, string $modus): void
    {
        if ($betrag <= 0) {
            return;
        }
        $tabelle = $modus === 'doppik' ? 'kbs_dp_buchungen' : 'kbs_euer_buchungen';
        // Texte und Beträge sind verschlüsselt, verglichen wird deshalb hier
        $stmt = $pdo->prepare("SELECT b.* FROM $tabelle b WHERE b.org_id = ? AND b.rechnung_id IS NULL AND b.storno_von_id IS NULL AND b.datum >= ?
            AND NOT EXISTS (SELECT 1 FROM $tabelle s WHERE s.storno_von_id = b.id) ORDER BY b.id");
        $stmt->execute([$orgId, $r['datum']]);
        foreach ($stmt->fetchAll() as $b) {
            if (!in_array($r['nummer'], self::nummern((string)$b['text']), true)) {
                continue;
            }
            $gebucht = $modus === 'doppik' ? self::zahlung($pdo, $orgId, (new DpBuchungen($pdo, $orgId))->buchung((int)$b['id'])['zeilen'])
                : ($b['typ'] === 'einnahme' ? Geld::ausDb($b['brutto']) : 0);
            if ($gebucht === $betrag) {
                throw new EingabeFehler('Die Zahlung zu ' . $r['nummer'] . ' steht schon in der FIBU (Beleg ' . $b['belegnummer'] . '). '
                    . 'Damit sie nicht doppelt gebucht wird: Storniere zuerst diese Buchung und markiere die Rechnung danach als bezahlt.');
            }
        }
    }

    /**
     * Betrag, der als Zahlung eingeht: Soll-Summe der übrigen Konten, wenn Forderungen oder ein Erlöskonto im Haben stehen.
     * 0 bei allem anderen (z. B. Rücklastschrift, Umbuchung Kasse an Bank).
     */
    private static function zahlung(PDO $pdo, int $orgId, array $zeilen): int
    {
        $forderungen = Kontenrahmen::konto(Kontenrahmen::fuerOrgId($pdo, $orgId), 'forderungen');
        $konten = new DpKonten($pdo, $orgId);
        $soll = 0;
        $treffer = false;
        foreach ($zeilen as $z) {
            $konto = $konten->nachId((int)$z['konto_id']);
            $istForderung = (string)($konto['nummer'] ?? '') === $forderungen;
            $treffer = $treffer || ($z['haben'] > 0 && ($istForderung || ($konto['art'] ?? '') === 'ertrag'));
            $soll += $istForderung ? 0 : (int)$z['soll'];
        }
        return $treffer ? $soll : 0;
    }

    /** Bezahlte Rechnungen der Organisation, deren Nummer im Text steht. */
    private static function bezahlte(PDO $pdo, int $orgId, string $text): array
    {
        $aus = [];
        $stmt = $pdo->prepare("SELECT id, nummer, forderung_buchung_id FROM kbs_rechnungen WHERE org_id = ? AND nummer = ? AND art = 'rechnung' AND status = 'bezahlt'");
        foreach (self::nummern($text) as $nummer) {
            $stmt->execute([$orgId, $nummer]);
            if ($r = $stmt->fetch()) {
                $aus[] = $r;
            }
        }
        return $aus;
    }

    /** @return list<string> */
    private static function nummern(string $text): array
    {
        return preg_match_all(self::MUSTER, mb_strtoupper($text), $m) ? array_values(array_unique($m[0])) : [];
    }

    private static function meldung(string $nummer, string $beleg): string
    {
        return 'Die Rechnung ' . $nummer . ' ist bezahlt und ihre Zahlung schon gebucht (Beleg ' . $beleg . '). Sie wird nicht noch einmal gebucht.';
    }
}
