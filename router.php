<?php
// Nur für den lokalen PHP-Server: php -S localhost:8010 router.php
// Sperrt dieselben Pfade wie .htaccess. Auf Apache ohne Wirkung.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$pfad = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if (preg_match('#(^|/)(lib|includes|bin|tests|daten|db-sql-exports|src|node_modules|.claude)(/|$)#', $pfad)
    || preg_match('#(^|/)_[^/]*\.php$#', $pfad)
    || preg_match('#(config(\.example|\.server)?\.php|\.sql|\.md|package(-lock)?\.json)$#', $pfad)) {
    http_response_code(403);
    echo 'Gesperrt';
    return true;
}
return false;
