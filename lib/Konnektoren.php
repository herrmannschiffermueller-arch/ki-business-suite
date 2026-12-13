<?php
declare(strict_types=1);

/**
 * Die einzeln wählbaren Apps unter Kommunikation → Konnektoren. Die Symbole sind die Originale von Google
 * (gstatic.com/images/branding/product), lokal unter assets/img/konnektoren/ abgelegt: kein Abruf bei Google.
 * Gmail hat einen eigenen Zugang (App-Passwort, Baustein „mail“), die Google-Apps teilen sich einen Google-Zugang
 * (OAuth, Baustein „google“) – beide gehören dem Besitzer der persönlichen Zugänge. Slack, Zoom, Microsoft 365,
 * LinkedIn und Facebook verbindet jeder Benutzer selbst mit der App der Organisation (Konnektor, ein Baustein je Dienst).
 * Die Symbole sind die Originale von den Servern der Anbieter (Slack: a.slack-edge.com, Zoom: App-Symbol von zoom.us,
 * Microsoft: Fluent-Produktsymbole von res-1.cdn.office.net – Outlook-Kalender mit dem Outlook-Symbol, LinkedIn: [in]-Logo
 * aus dem Markenpaket von brand.linkedin.com, Facebook: „f“-Logo von facebook.com), lokal abgelegt. Die vier Microsoft-Apps teilen sich eine Verbindung je
 * Benutzer (Baustein „microsoft“); ihre Kennungen sind die Teile in Konnektor::DIENSTE['microsoft']['teile'].
 */
final class Konnektoren
{
    /** @var array<string, array{name:string, baustein:string, text:string}> Kennung => Angaben, in Anzeigereihenfolge */
    public const APPS = [
        'gmail' => ['name' => 'Gmail', 'baustein' => 'mail', 'text' => 'E-Mails suchen, lesen und nach Freigabe senden'],
        'drive' => ['name' => 'Google Drive', 'baustein' => 'google', 'text' => 'Dateien suchen und lesen'],
        'calendar' => ['name' => 'Google Kalender', 'baustein' => 'google', 'text' => 'Termine ansehen und nach Freigabe eintragen'],
        'meet' => ['name' => 'Google Meet', 'baustein' => 'google', 'text' => 'Besprechungen und Transkripte lesen, Meetings nach Freigabe anlegen'],
        'docs' => ['name' => 'Google Docs', 'baustein' => 'google', 'text' => 'Dokumente lesen und nach Freigabe ändern'],
        'slides' => ['name' => 'Google Präsentationen', 'baustein' => 'google', 'text' => 'Präsentationen lesen und nach Freigabe ändern'],
        'sheets' => ['name' => 'Google Tabellen', 'baustein' => 'google', 'text' => 'Tabellen lesen und nach Freigabe ändern'],
        'slack' => ['name' => 'Slack', 'baustein' => 'slack', 'text' => 'Kanäle, Direktnachrichten und Threads lesen, Nachrichten nach Freigabe senden'],
        'zoom' => ['name' => 'Zoom', 'baustein' => 'zoom', 'text' => 'Meetings, Aufzeichnungen und Transkripte lesen, Meetings nach Freigabe anlegen'],
        'teams' => ['name' => 'Microsoft Teams', 'baustein' => 'microsoft', 'text' => 'Chats, Kanäle, Besprechungen und Transkripte lesen, Nachrichten und Besprechungen nach Freigabe'],
        'outlook' => ['name' => 'Outlook-Mail', 'baustein' => 'microsoft', 'text' => 'E-Mails suchen und lesen, nach Freigabe senden und beantworten'],
        'outlookkalender' => ['name' => 'Outlook-Kalender', 'baustein' => 'microsoft', 'text' => 'Termine ansehen, nach Freigabe eintragen, ändern und löschen'],
        'onedrive' => ['name' => 'OneDrive', 'baustein' => 'microsoft', 'text' => 'Dateien suchen und als Text lesen, nach Freigabe ordnen und in den Papierkorb legen'],
        'linkedin' => ['name' => 'LinkedIn', 'baustein' => 'linkedin', 'text' => 'Beiträge im eigenen Profil nach Freigabe veröffentlichen, optional mit Bild'],
        'facebook' => ['name' => 'Facebook', 'baustein' => 'facebook', 'text' => 'Beiträge und Kommentare der eigenen Seiten lesen, nach Freigabe posten und antworten'],
    ];

    /** Der Konnektor mit eigener Verbindung je Benutzer, zu dem die App gehört (Slack, Zoom, Microsoft 365, LinkedIn, Facebook), sonst null. */
    public static function dienst(?string $kennung): ?string
    {
        return $kennung !== null && isset(self::APPS[$kennung]) ? Konnektor::dienst(self::APPS[$kennung]['baustein']) : null;
    }

    /** Die gewählte App aus einer Anfrage oder Sitzung; null, wenn es sie nicht gibt. */
    public static function wahl(mixed $kennung): ?string
    {
        return is_string($kennung) && isset(self::APPS[$kennung]) ? $kennung : null;
    }

    /**
     * Die Apps, die dieser Benutzer gerade verbunden hat und die sein KI-Assistent nutzen kann (für die Darstellung im Menü:
     * verbunden fett, sonst grau). Gleiche Regeln wie die Statusmarken der Konnektoren-Seite: Gmail und die Google-Apps nur
     * für den Administrator, dem die persönlichen Zugänge gehören (Google-Apps nur mit Anmeldung und Freigabe), die übrigen
     * mit eigener Verbindung zur App der Organisation; bei Microsoft 365 nur die Teile, die frei sind.
     *
     * @return list<string> Kennungen aus APPS
     */
    public static function verbunden(PDO $pdo, array $org, int $benutzerId, bool $istAdmin): array
    {
        $aktiv = AgentBausteine::aktiv($org);
        if ($aktiv === []) {
            return [];
        }
        $daten = $istAdmin && array_intersect(['mail', 'google'], $aktiv) !== [] && AgentBausteine::besitzer($org, $pdo) === $benutzerId
            ? AgentBausteine::zugaenge($org, $pdo) : [];
        $google = ($daten['google']['refresh_token'] ?? '') !== '' ? AgentBausteine::googleApps($org, $pdo) : [];
        $verbindungen = [];
        $ergebnis = [];
        foreach (self::APPS as $kennung => $k) {
            if (!in_array($k['baustein'], $aktiv, true)) {
                continue;
            }
            if (($dienst = self::dienst($kennung)) !== null) {
                $verbindungen[$dienst] ??= (static function () use ($pdo, $org, $benutzerId, $dienst): array {
                    $app = Konnektor::app($pdo, (int)$org['id'], $dienst);
                    return [$app, $app !== null ? Konnektor::verbindung($pdo, (int)$org['id'], $benutzerId, $dienst) : null];
                })();
                [$app, $v] = $verbindungen[$dienst];
                $an = $v !== null && (!isset(Konnektor::teile($dienst)[$kennung]) || Konnektor::teilZustand($app, $v, $dienst, $kennung) === 'frei');
            } else {
                $an = $k['baustein'] === 'mail' ? isset($daten['gmail']) : in_array($kennung, $google, true);
            }
            if ($an) {
                $ergebnis[] = $kennung;
            }
        }
        return $ergebnis;
    }

    /** Symbol der App als Bild (schmückend: Der Name steht immer daneben). */
    public static function symbol(string $kennung, string $klasse = 'size-[18px]'): string
    {
        return '<img src="' . e(asset('img/konnektoren/' . self::datei($kennung))) . '" alt="" width="96" height="96" class="' . $klasse . ' shrink-0 object-contain">';
    }

    /** Apps, deren Originalsymbol der Anbieter als SVG liefert (Microsoft); alle übrigen sind PNG. */
    private const SVG = ['teams', 'outlook', 'outlookkalender', 'onedrive'];

    /**
     * Dateiname des Symbols. Fest vorgegeben statt nach vorhandenen Dateien gewählt: So bleiben ältere neutrale Symbole
     * (zoom.svg, linkedin.svg, facebook.svg), die nach einem Upload noch auf dem Server liegen, wirkungslos.
     */
    public static function datei(string $kennung): string
    {
        return $kennung . (in_array($kennung, self::SVG, true) ? '.svg' : '.png');
    }
}
