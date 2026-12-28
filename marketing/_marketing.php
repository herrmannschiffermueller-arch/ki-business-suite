<?php
declare(strict_types=1);
// Gemeinsamer Rahmen der App Marketing (Kampagnen, Sperrliste, Web-Anfragen, Postfach).
require_once __DIR__ . '/../includes/bootstrap.php';
$ich = anmeldungPflicht();
$app = 'marketing';
$istAdmin = $ich['benutzer']['rolle'] === 'admin';
$m = new Marketing(db(), $ich['org_id']);
$unterNav = [['Kampagnen', 'marketing/index.php', 'kampagnen'], ['Sperrliste', 'marketing/sperrliste.php', 'sperrliste'], ['Web-Anfragen', 'marketing/web-anfragen.php', 'web-anfragen']];
if (Bestandskunden::pilot($ich['org'])) {
    array_splice($unterNav, 1, 0, [['Vorschläge', 'marketing/vorschlaege.php', 'vorschlaege']]);
}
if ($istAdmin) {
    $unterNav[] = ['Postfach', 'marketing/postfach.php', 'postfach'];
}

/** Badge zum Status eines Empfängers. */
function mktStatusBadge(string $status): string
{
    $klasse = match ($status) {
        'gesendet' => 'badge-plus', 'entwurf' => 'badge-akzent', 'fehler', 'gesperrt' => 'badge-minus', 'neu' => 'badge-warn', default => '',
    };
    return '<span class="badge ' . $klasse . '">' . e(Marketing::STATUS[$status] ?? $status) . '</span>';
}
