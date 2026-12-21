<?php
// Bilder im KI-Assistenten (Stability über Amazon Bedrock), nur für den erzeugenden Benutzer.
// GET ?id=…[&laden=1]  liefert das Bild.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');

$fehler = static function (int $status, string $meldung): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['ok' => false, 'fehler' => $meldung], JSON_UNESCAPED_UNICODE));
};

$b = (new Auth(db()))->aktuell();
if ($b === null) {
    $fehler(401, 'Du bist nicht mehr angemeldet. Bitte Seite neu laden.');
}
session_write_close();

$orgId = (int)$b['org_id'];
$benutzerId = (int)$b['id'];
$org = (new Agent(db(), $orgId, $benutzerId))->org();
// Ohne Schlüssel lassen sich vorhandene Bilder weiter ansehen
$ablage = static fn(): AgentMedien => new AgentMedien(db(), $org, $benutzerId, new BedrockBild('', KiAnbieter::STABILITY_MODELL_STANDARD));

if (!istPost()) {
    try {
        $d = $ablage()->datei((int)(is_string($_GET['id'] ?? null) ? $_GET['id'] : 0));
    } catch (EingabeFehler $ex) {
        $fehler(404, $ex->getMessage());
    }
    $laenge = strlen($d['inhalt']);
    $bereich = AgentMedien::bereich(isset($_SERVER['HTTP_RANGE']) ? (string)$_SERVER['HTTP_RANGE'] : null, $laenge);
    header('Accept-Ranges: bytes');
    if ($bereich === false) {
        http_response_code(416);
        header("Content-Range: bytes */$laenge");
        exit;
    }
    header('Content-Type: ' . $d['typ']);
    header('Content-Disposition: ' . (isset($_GET['laden']) ? 'attachment' : 'inline') . "; filename=\"{$d['name']}\"");
    if ($bereich !== null) {
        [$von, $bis] = $bereich;
        http_response_code(206);
        header("Content-Range: bytes $von-$bis/$laenge");
        $d['inhalt'] = substr($d['inhalt'], $von, $bis - $von + 1);
    }
    header('Content-Length: ' . strlen($d['inhalt']));
    exit($d['inhalt']);
}

$fehler(405, 'Unbekannte Aktion.');
