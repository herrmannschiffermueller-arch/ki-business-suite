<?php
declare(strict_types=1);

/**
 * Anmeldung mit Sperre nach Fehlversuchen. Die Sitzung hält nur benutzer_id und org_id – bzw. bei
 * Plattform-Administratoren (kbs_plattform_admins, ohne Organisation) nur plattform_admin_id.
 */
final class Auth
{
    public const MAX_VERSUCHE_NAME = 5;
    public const MAX_VERSUCHE_IP = 20;
    public const SPERRE_MINUTEN = 15;
    public const LEERLAUF_SEKUNDEN = 7200;

    /** Einheitliche Meldung der Download-Seite für alles, was nicht stimmt (verrät nicht, was falsch war). */
    public const DOWNLOAD_FEHLER = 'Link, Benutzername oder Passwort ist falsch oder der Link ist abgelaufen.';

    public const DOWNLOAD_GESPERRT = 'Zu viele Fehlversuche. Der Download ist für ' . self::SPERRE_MINUTEN . ' Minuten gesperrt.';

    public function __construct(private PDO $pdo)
    {
    }

    /** Hat die IP-Adresse in den letzten SPERRE_MINUTEN zu viele Fehlversuche (Anmeldung und Download zählen gemeinsam)? */
    public function ipGesperrt(string $ip, int $jetzt): bool
    {
        return $this->fehlversuche('ip:' . $ip, $jetzt) >= self::MAX_VERSUCHE_IP;
    }

    /** Merkt einen Fehlversuch der IP-Adresse (z. B. ein unbekannter Download-Link). */
    public function ipFehlversuch(string $ip, int $jetzt): void
    {
        $this->merken('ip:' . $ip, $jetzt);
    }

    /**
     * Prüft Benutzername und Passwort für den Download des Datenexports einer beendeten Organisation (Kuendigung::abholen).
     * Erfolgreich nur für einen aktiven Administrator genau dieser Organisation, deren Status „beendet“ ist. Gilt auch
     * das per „Passwort ändern?“ angeforderte Passwort (wird damit zum eigentlichen, wie bei der Anmeldung).
     *
     * Sperre wie bei der Anmeldung (MAX_VERSUCHE_NAME je Benutzer, MAX_VERSUCHE_IP je IP-Adresse; der IP-Zähler ist
     * gemeinsam mit der Anmeldung). Statt eines Zählers je Benutzer gibt es einen eigenen Zähler des Links (dl:<link>,
     * alle Benutzernamen zusammen, damit wechselnde Namen die Sperre nicht umgehen) – nicht der Zähler der Anmeldung.
     * Der Aufrufer hat den Link vorher geprüft: Wer ihn nicht hat, kommt nicht hierher und kann
     * den Download deshalb nicht sperren, auch nicht über Fehlanmeldungen.
     *
     * @return array Benutzer (ohne Passwort-Hashes) @throws EingabeFehler DOWNLOAD_FEHLER bzw. DOWNLOAD_GESPERRT
     */
    public function downloadPruefen(int $orgId, string $benutzername, string $passwort, string $ip, int $jetzt, string $link): array
    {
        $bn = Benutzer::normalisiereName($benutzername);
        // Eigener Zähler, den nur erreicht, wer den Link hat – bewusst nicht der Zähler der Anmeldung (u:…): Organisations-ID
        // und Benutzername sind nicht geheim, sonst könnte jeder den Download über Fehlanmeldungen sperren.
        $schluessel = ['dl:' . $link];
        foreach ($schluessel as $s) {
            if ($this->fehlversuche($s, $jetzt) >= self::MAX_VERSUCHE_NAME) {
                throw new EingabeFehler(self::DOWNLOAD_GESPERRT);
            }
        }
        if ($this->ipGesperrt($ip, $jetzt)) {
            throw new EingabeFehler(self::DOWNLOAD_GESPERRT);
        }
        $stmt = $this->pdo->prepare('SELECT b.*, o.freigabe_status FROM kbs_benutzer b JOIN kbs_organisationen o ON o.id = b.org_id WHERE b.org_id = ? AND b.benutzername = ?');
        $stmt->execute([$orgId, $bn]);
        $b = $bn !== '' ? $stmt->fetch() : false;
        // Auch ohne Benutzer einen Hash prüfen, damit die Antwortzeit nichts verrät.
        static $attrappe = null;
        $hash = $b['passwort_hash'] ?? ($attrappe ??= Benutzer::hash(bin2hex(random_bytes(8))));
        $ok = password_verify($passwort, $hash);
        $mitNeuem = false;
        if (!$ok && $b && !empty($b['neues_passwort_hash']) && strtotime((string)$b['neues_passwort_bis']) >= $jetzt) {
            $ok = $mitNeuem = password_verify($passwort, (string)$b['neues_passwort_hash']);
        }
        if (!$b || !$ok || (int)$b['aktiv'] !== 1 || $b['rolle'] !== 'admin' || (int)$b['org_id'] !== $orgId || $b['freigabe_status'] !== 'beendet') {
            foreach ($schluessel as $s) {
                $this->merken($s, $jetzt);
            }
            $this->ipFehlversuch($ip, $jetzt);
            throw new EingabeFehler(self::DOWNLOAD_FEHLER);
        }
        $loeschen = $this->pdo->prepare('DELETE FROM kbs_anmeldeversuche WHERE schluessel = ?');
        foreach ($schluessel as $s) {
            $loeschen->execute([$s]);
        }
        if ($mitNeuem) {
            $this->pdo->prepare('UPDATE kbs_benutzer SET passwort_hash = neues_passwort_hash, neues_passwort_hash = NULL, neues_passwort_bis = NULL WHERE id = ?')
                ->execute([$b['id']]);
        } elseif (!empty($b['neues_passwort_hash'])) {
            $this->pdo->prepare('UPDATE kbs_benutzer SET neues_passwort_hash = NULL, neues_passwort_bis = NULL WHERE id = ?')->execute([$b['id']]);
        }
        unset($b['passwort_hash'], $b['neues_passwort_hash'], $b['neues_passwort_bis']);
        $b['mit_neuem_passwort'] = $mitNeuem;
        return $b;
    }

    private function fehlversuche(string $schluessel, int $jetzt): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM kbs_anmeldeversuche WHERE schluessel = ? AND zeit > ?');
        $stmt->execute([$schluessel, date('Y-m-d H:i:s', $jetzt - self::SPERRE_MINUTEN * 60)]);
        return (int)$stmt->fetchColumn();
    }

    private function merken(string $schluessel, int $jetzt): void
    {
        $this->pdo->prepare('INSERT INTO kbs_anmeldeversuche (schluessel, zeit) VALUES (?, ?)')->execute([$schluessel, date('Y-m-d H:i:s', $jetzt)]);
    }

    /**
     * Prüft Organisations-ID, Benutzername und Passwort. Gibt den Benutzer (mit org_id) zurück oder wirft EingabeFehler.
     * Benutzer einer Organisation brauchen deren ID („KBS-123456“); Plattform-Administratoren geben ihren Benutzernamen ein oder lassen sie leer.
     * Eine falsche ID zählt als Fehlversuch und ergibt dieselbe Meldung wie ein falsches Passwort.
     * Für einen Plattform-Administrator enthält das Ergebnis 'plattform_admin' => true und keine org_id.
     * Schreibt nicht in die Sitzung (siehe sitzungStarten()).
     */
    public function pruefen(string $benutzername, string $passwort, string $ip, ?int $jetzt = null, string $kennung = ''): array
    {
        $jetzt ??= time();
        $bn = Benutzer::normalisiereName($benutzername);
        $eingabeKennung = Organisationen::kennungNormalisieren($kennung);
        // Benutzernamen sind nur je Organisation eindeutig: Sperre je Organisations-ID und Name.
        $kName = 'u:' . ($eingabeKennung !== '' ? $eingabeKennung . ':' : '') . $bn;
        $kIp = 'ip:' . $ip;
        if ($this->fehlversuche($kName, $jetzt) >= self::MAX_VERSUCHE_NAME || $this->fehlversuche($kIp, $jetzt) >= self::MAX_VERSUCHE_IP) {
            throw new EingabeFehler('Zu viele Fehlversuche. Die Anmeldung ist für ' . self::SPERRE_MINUTEN . ' Minuten gesperrt.');
        }
        $stmt = $this->pdo->prepare('SELECT b.*, o.name AS org_name, o.freigabe_status, o.kennung AS org_kennung FROM kbs_benutzer b JOIN kbs_organisationen o ON o.id = b.org_id WHERE o.kennung = ? AND b.benutzername = ?');
        $stmt->execute([$eingabeKennung, $bn]);
        $b = $eingabeKennung !== '' ? $stmt->fetch() : false;
        if (!$b && $eingabeKennung === '') {
            $p = $this->pdo->prepare('SELECT id, benutzername, name, passwort_hash, aktiv FROM kbs_plattform_admins WHERE benutzername = ?');
            $p->execute([$bn]);
            if ($b = $p->fetch()) {
                $b['plattform_admin'] = true;
                $b['freigabe_status'] = 'freigegeben';
            }
        }
        // Auch ohne Benutzer einen Hash prüfen, damit die Antwortzeit nichts verrät.
        static $attrappe = null;
        $hash = $b['passwort_hash'] ?? ($attrappe ??= Benutzer::hash(bin2hex(random_bytes(8))));
        $ok = password_verify($passwort, $hash);
        // Per Mail angefordertes neues Passwort („Passwort ändern?“, PasswortNeu) – gilt neben dem bisherigen, bis es verfällt.
        $mitNeuem = false;
        if (!$ok && $b && empty($b['plattform_admin']) && !empty($b['neues_passwort_hash'])
            && strtotime((string)$b['neues_passwort_bis']) >= $jetzt) {
            $ok = $mitNeuem = password_verify($passwort, (string)$b['neues_passwort_hash']);
        }
        // Plattform-Administratoren geben als Organisations-ID ihren Benutzernamen ein (z. B. „admin.kbs“) oder lassen sie leer.
        $kennungOk = $b && (!empty($b['plattform_admin'])
            ? in_array(Benutzer::normalisiereName($kennung), ['', (string)$b['benutzername']], true)
            : $eingabeKennung !== '' && hash_equals((string)$b['org_kennung'], $eingabeKennung));
        if (!$b || !$ok || !$kennungOk || (int)$b['aktiv'] !== 1) {
            $this->merken($kName, $jetzt);
            $this->merken($kIp, $jetzt);
            throw new EingabeFehler('Organisations-ID, Benutzername oder Passwort ist falsch.');
        }
        // Erst nach richtigem Passwort verraten, dass die Organisation noch wartet.
        if ($b['freigabe_status'] === 'gesperrt') {
            throw new EingabeFehler('Deine Organisation ist gesperrt. Bitte wende dich an ' . Freigabe::empfaenger() . '.');
        }
        if ($b['freigabe_status'] === 'beendet') {
            throw new EingabeFehler('Der Vertrag deiner Organisation ist beendet, die Anmeldung ist deshalb gesperrt. Den Link zum Herunterladen '
                . 'eurer Daten haben die Administratoren per E-Mail bekommen. Bei Fragen wende dich an ' . Freigabe::empfaenger() . '.');
        }
        if ($b['freigabe_status'] !== 'freigegeben') {
            throw new EingabeFehler('Deine Organisation ist registriert, aber noch nicht freigeschaltet. Du bekommst eine E-Mail, sobald sie freigegeben ist.');
        }
        $tabelle = empty($b['plattform_admin']) ? 'kbs_benutzer' : 'kbs_plattform_admins';
        $this->pdo->prepare('DELETE FROM kbs_anmeldeversuche WHERE schluessel = ?')->execute([$kName]);
        $this->pdo->prepare('DELETE FROM kbs_anmeldeversuche WHERE zeit < ?')->execute([date('Y-m-d H:i:s', $jetzt - 86400)]);
        if ($mitNeuem) {
            // Erste Anmeldung mit dem neuen Passwort: es wird zum eigentlichen Passwort.
            $this->pdo->prepare('UPDATE kbs_benutzer SET passwort_hash = neues_passwort_hash, neues_passwort_hash = NULL, neues_passwort_bis = NULL WHERE id = ?')
                ->execute([$b['id']]);
        } else {
            if (!empty($b['neues_passwort_hash'])) {
                // Mit dem bisherigen Passwort angemeldet: ein angefordertes neues Passwort wird nicht mehr gebraucht.
                $this->pdo->prepare('UPDATE kbs_benutzer SET neues_passwort_hash = NULL, neues_passwort_bis = NULL WHERE id = ?')->execute([$b['id']]);
            }
            if (password_needs_rehash($hash, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT)) {
                $this->pdo->prepare("UPDATE $tabelle SET passwort_hash = ? WHERE id = ?")->execute([Benutzer::hash($passwort), $b['id']]);
            }
        }
        unset($b['passwort_hash'], $b['neues_passwort_hash'], $b['neues_passwort_bis']);
        $b['mit_neuem_passwort'] = $mitNeuem;
        $this->pdo->prepare("UPDATE $tabelle SET letzte_anmeldung = ? WHERE id = ?")->execute([date('Y-m-d H:i:s', $jetzt), $b['id']]);
        return $b;
    }

    public static function sitzungStarten(array $benutzer): void
    {
        session_regenerate_id(true);
        if (!empty($benutzer['plattform_admin'])) {
            $_SESSION = [
                'plattform_admin_id' => (int)$benutzer['id'],
                'zuletzt' => time(),
                'csrf' => bin2hex(random_bytes(32)),
            ];
            return;
        }
        $_SESSION = [
            'benutzer_id' => (int)$benutzer['id'],
            'org_id' => (int)$benutzer['org_id'],
            'zuletzt' => time(),
            'csrf' => bin2hex(random_bytes(32)),
        ];
    }

    public static function abmelden(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
            session_destroy();
        }
    }

    /** Der angemeldete Plattform-Administrator oder null (prüft Leerlauf und Aktiv-Status). */
    public function plattformAdmin(): ?array
    {
        if (empty($_SESSION['plattform_admin_id'])) {
            return null;
        }
        if (time() - (int)($_SESSION['zuletzt'] ?? 0) > self::LEERLAUF_SEKUNDEN) {
            self::abmelden();
            return null;
        }
        $a = (new Plattform($this->pdo))->adminNachId((int)$_SESSION['plattform_admin_id']);
        if ($a === null || (int)$a['aktiv'] !== 1) {
            self::abmelden();
            return null;
        }
        $_SESSION['zuletzt'] = time();
        return $a;
    }

    /** Der angemeldete Benutzer samt Organisation oder null (prüft Leerlauf und Aktiv-Status). */
    public function aktuell(): ?array
    {
        if (empty($_SESSION['benutzer_id']) || empty($_SESSION['org_id'])) {
            return null;
        }
        if (time() - (int)($_SESSION['zuletzt'] ?? 0) > self::LEERLAUF_SEKUNDEN) {
            [$orgId, $benutzerId] = [(int)$_SESSION['org_id'], (int)$_SESSION['benutzer_id']];
            self::abmelden();
            Datensicherung::nachAbmeldung($orgId, $benutzerId);
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT b.id, b.org_id, b.benutzername, b.name, b.email, b.rolle, b.aktiv, b.profilbild, b.passwort_wechseln, b.apps_gesperrt, b.apps_frei, o.apps_aus, o.testzeitraum, o.freigegeben_am, o.paket FROM kbs_benutzer b JOIN kbs_organisationen o ON o.id = b.org_id WHERE b.id = ? AND b.org_id = ? AND o.freigabe_status = 'freigegeben'");
        $stmt->execute([$_SESSION['benutzer_id'], $_SESSION['org_id']]);
        $b = $stmt->fetch();
        if (!$b || (int)$b['aktiv'] !== 1) {
            self::abmelden();
            return null;
        }
        $_SESSION['zuletzt'] = time();
        return $b;
    }
}
