<?php
declare(strict_types=1);

/**
 * Erinnerung per E-Mail an Termine des Suite-Kalenders (Cron, Gruppe „laufend“). Sie geht an den Besitzer, ab einer Stunde
 * bzw. einem Tag vor Beginn (ganztägig: am Vortag um 9 Uhr) und nur bis zum Beginn; je Vorkommen einmal.
 */
final class TerminErinnerung
{
    /**
     * @param ?callable(string,string,array):void $senden nur für Tests
     * @return array{0:int, 1:int} verschickt, gescheitert
     */
    public static function senden(PDO $pdo, ?DateTimeImmutable $jetzt = null, ?callable $senden = null): array
    {
        $jetzt ??= new DateTimeImmutable('now');
        $senden ??= static fn(string $an, string $name, array $mail) => Mail::senden($an, $name, $mail);
        $stmt = $pdo->prepare("SELECT t.*, b.name AS empfaenger, b.email AS adresse FROM kbs_termine t
            JOIN kbs_benutzer b ON b.id = t.benutzer_id AND b.org_id = t.org_id AND b.aktiv = 1
            JOIN kbs_organisationen o ON o.id = t.org_id AND o.freigabe_status = 'freigegeben'
            WHERE t.erinnerung <> '' AND t.uebertragen = 0 AND (t.serie <> '' OR t.start_am > ?) ORDER BY t.org_id, t.id");
        $stmt->execute([$jetzt->format('Y-m-d H:i:s')]);
        $orgs = new Organisationen($pdo);
        $merken = $pdo->prepare('INSERT IGNORE INTO kbs_termin_erinnert (org_id, termin_id, beginn, erinnert_am) VALUES (?, ?, ?, ?)');
        $vergessen = $pdo->prepare('DELETE FROM kbs_termin_erinnert WHERE termin_id = ? AND beginn = ?');
        $erlaubt = [];
        $ok = $fehler = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $orgId = (int)$t['org_id'];
            $adresse = trim((string)$t['adresse']);
            if (!filter_var($adresse, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            // Höchstens ein Tag Vorlauf; zwei Tage decken auch die Zeitumstellung
            foreach (Termine::vorkommen($t, $jetzt, $jetzt->modify('+2 days')) as [$start]) {
                $ab = match (true) {
                    (int)$t['ganztags'] === 1 => $start->modify('-1 day')->setTime(9, 0),
                    $t['erinnerung'] === '1h' => $start->modify('-1 hour'),
                    default => $start->modify('-1 day'),
                };
                if ($start <= $jetzt || $jetzt < $ab) {
                    continue;
                }
                $erlaubt[$orgId] ??= ($org = $orgs->nachId($orgId)) !== null && !Apps::testAbgelaufen($org) && !Datensicherung::pausiert($orgId);
                if (!$erlaubt[$orgId]) {
                    continue;
                }
                $beginn = $start->format('Y-m-d H:i:s');
                // Erst merken, dann senden: Zwei gleichzeitige Läufe verschicken nichts doppelt
                $merken->execute([$orgId, $t['id'], $beginn, $jetzt->format('Y-m-d H:i:s')]);
                if ($merken->rowCount() === 0) {
                    continue;
                }
                try {
                    $senden($adresse, (string)$t['empfaenger'], self::mail($t, $start));
                    $ok++;
                } catch (Throwable $ex) {
                    $vergessen->execute([$t['id'], $beginn]);
                    $fehler++;
                    error_log('[KBS] Terminerinnerung ' . (int)$t['id'] . ': ' . $ex->getMessage());
                }
            }
        }
        return [$ok, $fehler];
    }

    private static function mail(array $t, DateTimeImmutable $start): array
    {
        $wann = Termine::WOCHENTAGE[(int)$start->format('N') - 1] . ', ' . $start->format('d.m.Y') . ((int)$t['ganztags'] === 1 ? ', ganztägig' : ', ' . $start->format('H:i') . ' Uhr');
        $angaben = [['Wann', $wann]];
        if ($t['ort'] !== '') {
            $angaben[] = ['Wo', $t['ort']];
        }
        return [
            'betreff' => 'Erinnerung: ' . $t['titel'],
            'anrede' => 'Guten Tag ' . $t['empfaenger'] . ',',
            'text' => 'an diesen Termin aus Ihrem Kalender in der KI Business Suite möchten wir Sie erinnern: „' . $t['titel'] . '“',
            'angaben' => $angaben,
            'knopf' => ['text' => 'Termin öffnen', 'url' => absoluteUrl('kalender/termin.php', ['id' => (int)$t['id'], 'datum' => $start->format('Y-m-d')])],
            'gruss' => 'Viele Grüße',
            'absender' => 'Ihre KI Business Suite',
            'von' => Mail::noreply(),
        ];
    }
}
