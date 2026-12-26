<?php
declare(strict_types=1);
// App „Wissensdatenbank“: Vorschau des Markdown-Textes im Editor (POST, nur angemeldet). Markdown::html maskiert allen Text.
require __DIR__ . '/_wissen.php';
if (!istPost()) {
    http_response_code(405);
    exit;
}
csrfPruefen();
$text = mb_substr((string)($_POST['text'] ?? ''), 0, Wissen::MAX_TEXT);
$fassung = (int)($_POST['fassung'] ?? 0);
$anhangIds = [];
if ($fassung > 0) {
    try {
        $anhangIds = array_column($wissen->anhaenge($fassung), 'id');
    } catch (EingabeFehler) {
    }
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo Markdown::html(
    $text,
    $anhangIds,
    function (int $nummer) use ($wissen): ?array {
        $a = $wissen->artikelNachNummer($nummer);
        return $a === null ? null : ['url' => url('wissen/artikel.php', ['id' => $a['id']]), 'titel' => $a['titel']];
    },
    fn(int $id): string => url('wissen/datei.php', ['id' => $id, 'bild' => 1])
);
