<?php
declare(strict_types=1);

/**
 * KI-Texterkennung für Anhänge der Wissensdatenbank ohne auslesbaren Text (Scans, Bilder, PDF ohne Textebene). Opt-in je
 * Organisation (aus, manuell, automatisch), nur mit eingerichtetem KI-Zugang und einem Standardmodell, das Bilder und PDFs
 * liest (KiModelle::liestDokumente). Das Ergebnis geht nur in den Suchindex und wird nirgends gespeichert. Anhänge von
 * Artikeln in Kategorien „nur Administratoren“ gehen nie an die KI (das prüft Wissen).
 */
final class WissenKi
{
    public const MODI = ['aus' => 'Aus', 'manuell' => 'Manuell (per Knopf am Anhang)', 'automatisch' => 'Automatisch beim Hochladen'];
    public const MAX_BYTES = 10 * 1024 * 1024;
    private const BILDER = ['image/png', 'image/jpeg', 'image/webp'];
    private const SYSTEM = 'Du liest den Text aus Scans, Fotos und PDF-Dateien für eine Wissensdatenbank. Gib ausschließlich den gelesenen Text wieder, ohne Einleitung und ohne Kommentar. Tabellen und Listen gibst du zeilenweise wieder. Enthält die Datei keinen lesbaren Text, antworte mit einer leeren Nachricht.';

    public static function modus(PDO $pdo, int $orgId): string
    {
        $stmt = $pdo->prepare('SELECT ki_erkennung FROM kbs_wissen_einstellungen WHERE org_id = ?');
        $stmt->execute([$orgId]);
        $m = $stmt->fetchColumn();
        return is_string($m) && isset(self::MODI[$m]) ? $m : 'aus';
    }

    /** @throws EingabeFehler wenn der Modus ungültig ist oder die Erkennung (noch) nicht möglich ist */
    public static function setzen(PDO $pdo, int $orgId, string $modus): void
    {
        if (!isset(self::MODI[$modus])) {
            throw new EingabeFehler('Der Modus ist ungültig.');
        }
        if ($modus !== 'aus') {
            $m = self::moeglich($pdo, $orgId);
            if (!$m['ok']) {
                throw new EingabeFehler($m['grund']);
            }
        }
        $pdo->prepare('INSERT INTO kbs_wissen_einstellungen (org_id, ki_erkennung) VALUES (?, ?) ON DUPLICATE KEY UPDATE ki_erkennung = VALUES(ki_erkennung)')->execute([$orgId, $modus]);
    }

    /** @return array{ok:bool, grund:string, modell:string} Standardmodell der Organisation, wenn die Erkennung möglich ist */
    public static function moeglich(PDO $pdo, int $orgId): array
    {
        $org = (new Organisationen($pdo))->nachId($orgId);
        $id = $org === null ? '' : KiModelle::standard($org, $pdo);
        if ($id === '') {
            return ['ok' => false, 'modell' => '', 'grund' => 'Es ist noch kein KI-Anbieter mit Schlüssel eingerichtet (Einstellungen → KI-Assistent).'];
        }
        if (!KiModelle::liestDokumente($id)) {
            return ['ok' => false, 'modell' => $id, 'grund' => 'Das Standardmodell des KI-Assistenten liest keine Bilder und PDFs. Bitte ein Claude-Modell (Amazon Bedrock oder Anthropic) als Standardmodell wählen.'];
        }
        return ['ok' => true, 'modell' => $id, 'grund' => ''];
    }

    /**
     * Liest den Text aus einem Bild oder PDF. null bei anderen Formaten, zu großen Dateien, leerer Antwort oder Fehler des
     * Anbieters (nie eine Ausnahme). $modell ersetzt den Client der Organisation (Tests).
     */
    public static function erkennen(PDO $pdo, int $orgId, string $inhalt, string $mime, ?KiModell $modell = null): ?string
    {
        $istPdf = $mime === 'application/pdf';
        if ((!$istPdf && !in_array($mime, self::BILDER, true)) || $inhalt === '' || strlen($inhalt) > self::MAX_BYTES) {
            return null;
        }
        try {
            $id = self::moeglich($pdo, $orgId)['modell'];
            $client = $modell ?? KiModelle::client($orgId, $id, $pdo);
            $quelle = ['type' => 'base64', 'media_type' => $mime, 'data' => base64_encode($inhalt)];
            $antwort = $client->nachricht([
                'model' => KiModelle::zerlegen($id)[1] ?? 'unbekannt',
                'max_tokens' => 8000,
                'system' => self::SYSTEM,
                'tools' => [],
                'messages' => [['role' => 'user', 'content' => [
                    ['type' => $istPdf ? 'document' : 'image', 'source' => $quelle],
                    ['type' => 'text', 'text' => 'Lies den Text aus dieser Datei.'],
                ]]],
            ]);
            $text = '';
            foreach ($antwort['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $text .= (string)$block['text'];
                }
            }
            $text = trim($text);
            return $text === '' ? null : (strlen($text) > WissenText::MAX_TEXT ? mb_strcut($text, 0, WissenText::MAX_TEXT, 'UTF-8') : $text);
        } catch (Throwable) {
            return null;
        }
    }
}
