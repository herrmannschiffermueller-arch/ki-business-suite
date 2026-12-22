<?php
declare(strict_types=1);

/** KI-Entwurf für Geschäftsbriefe: Betreff und Brieftext aus Stichworten; Anrede und Gruß stehen in eigenen Feldern. */
final class BriefKi
{
    /** @return array{betreff:string, text:string} @throws EingabeFehler */
    public static function entwurf(PDO $pdo, array $org, string $stichworte, string $betreff, string $text, ?KiModell $modell = null): array
    {
        $stichworte = mb_substr(trim($stichworte), 0, 2000);
        $betreff = mb_substr(trim($betreff), 0, 190);
        $text = mb_substr(trim(Formattext::zuText($text)), 0, 6000);
        if ($stichworte === '' && $betreff === '' && $text === '') {
            throw new EingabeFehler('Bitte nenne Stichworte, was im Brief stehen soll.');
        }
        $orgId = (int)$org['id'];
        $stil = (new BenutzerPostfach($pdo, $orgId))->stil();
        $system = 'Du formulierst einen deutschen Geschäftsbrief für ' . $org['name'] . '. Antworte mit der ersten Zeile „Betreff: …“, dann einer Leerzeile, '
            . 'dann dem Brieftext in Absätzen: ohne Anrede, ohne Grußformel, ohne Unterschrift, ohne Erklärungen und ohne Markdown. '
            . 'Erfinde keine Zusagen, Preise, Termine oder Fakten. Anrede der Empfänger mit „Sie“.'
            . ($stil['stil'] !== '' ? ' Schreibstil der Organisation: ' . $stil['stil'] . '.' : '');
        $auftrag = ($betreff !== '' ? "Bisheriger Betreff: $betreff\n\n" : '')
            . ($text !== '' ? "Mein bisheriger Text, bitte überarbeiten:\n$text\n\n" : '')
            . ($stichworte !== '' ? "Meine Stichworte:\n$stichworte" : '');
        try {
            $id = KiModelle::standard($org, $pdo);
            $client = $modell ?? KiModelle::client($orgId, $id, $pdo);
            $antwort = $client->nachricht(['model' => KiModelle::modellName($id), 'max_tokens' => KiClient::MAX_TOKENS, 'system' => $system, 'tools' => [],
                'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => trim($auftrag)]]]]]);
        } catch (Throwable $ex) {
            error_log('[KBS] Geschäftsbrief, KI-Entwurf: ' . $ex->getMessage());
            throw new EingabeFehler('Das KI-Modell hat nicht geantwortet. Bitte versuche es noch einmal.');
        }
        $ergebnis = '';
        foreach ($antwort['content'] ?? [] as $block) {
            if (($block['type'] ?? '') === 'text') {
                $ergebnis .= (string)$block['text'];
            }
        }
        $ergebnis = trim(str_replace("\r\n", "\n", $ergebnis));
        if (preg_match('/^\**Betreff:\**[ \t]*([^\n]*)\n?/iu', $ergebnis, $m)) {
            $betreff = mb_substr(trim($m[1], " \t*"), 0, 190);
            $ergebnis = trim(substr($ergebnis, strlen($m[0])));
        }
        $ergebnis = trim(GeschaeftsMail::ohneSchlussgruss($ergebnis, $stil['gruss']));
        return $ergebnis !== '' ? ['betreff' => $betreff, 'text' => $ergebnis]
            : throw new EingabeFehler('Das KI-Modell hat keinen Text geliefert. Bitte versuche es noch einmal.');
    }
}
