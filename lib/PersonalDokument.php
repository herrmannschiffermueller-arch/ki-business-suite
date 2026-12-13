<?php
declare(strict_types=1);

/**
 * Personaldokumente der App „Personal“ (Verträge, Zeugnisse, Bescheinigungen): PDF, JPG, PNG oder WebP bis 10 MB.
 * Bilder ohne Metadaten (Profilbild::ohneMetadaten()), alles verschlüsselt (Tresor, Schlüssel der Organisation) unter
 * daten/personal/<Zufallsname>.bin; Titel und Angaben in kbs_personal_dokumente. Ausgeliefert über personal/dokument.php
 * (Administratoren; der Mitarbeiter selbst nur bei „sichtbar“).
 */
final class PersonalDokument
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const TYPEN = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
    public const KATEGORIEN = ['vertrag' => 'Vertrag', 'zeugnis' => 'Zeugnis', 'bescheinigung' => 'Bescheinigung', 'sonstiges' => 'Sonstiges'];

    public static function ordner(): string
    {
        return KBS_WURZEL . '/daten/personal';
    }

    /** Prüft einen Eintrag aus $_FILES, speichert ihn verschlüsselt und legt den Datensatz an. Gibt die ID zurück. */
    public static function hochladen(PDO $pdo, int $orgId, int $mitarbeiterId, ?array $datei, array $d, ?int $benutzerId, bool $nurHochgeladen = true): int
    {
        if ((new Personal($pdo, $orgId))->mitarbeiter($mitarbeiterId) === null) {
            throw new EingabeFehler('Mitarbeiter nicht gefunden.');
        }
        $titel = trim((string)($d['titel'] ?? ''));
        if ($titel === '' || mb_strlen($titel) > 150) {
            throw new EingabeFehler('Bitte einen Titel für das Dokument angeben (höchstens 150 Zeichen).');
        }
        $kategorie = (string)($d['kategorie'] ?? 'sonstiges');
        if (!isset(self::KATEGORIEN[$kategorie])) {
            throw new EingabeFehler('Bitte die Kategorie wählen.');
        }
        $gueltig = datumEingabe((string)($d['gueltig_bis'] ?? ''), 'Gültig bis');
        if ($datei === null || ($datei['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new EingabeFehler('Bitte eine Datei auswählen.');
        }
        if (($datei['error'] ?? 0) !== UPLOAD_ERR_OK) {
            throw new EingabeFehler(in_array($datei['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'Die Datei ist zu groß (höchstens 10 MB).' : 'Die Datei konnte nicht hochgeladen werden.');
        }
        $tmp = (string)$datei['tmp_name'];
        if (($nurHochgeladen && !is_uploaded_file($tmp)) || !is_file($tmp)) {
            throw new EingabeFehler('Die Datei konnte nicht hochgeladen werden.');
        }
        $groesse = (int)filesize($tmp);
        if ($groesse > self::MAX_BYTES || $groesse === 0) {
            throw new EingabeFehler('Die Datei ist leer oder zu groß (höchstens 10 MB).');
        }
        $daten = (string)file_get_contents($tmp);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($daten);
        if (!isset(self::TYPEN[$mime]) || ($mime === 'application/pdf' && !str_starts_with($daten, '%PDF-'))
            || ($mime !== 'application/pdf' && @getimagesizefromstring($daten) === false)) {
            throw new EingabeFehler('Erlaubt sind PDF-Dateien und Bilder (JPG, PNG, WebP).');
        }
        if ($mime !== 'application/pdf') {
            $daten = Profilbild::ohneMetadaten($daten, $mime);
        }
        if (!is_dir(self::ordner()) && !mkdir(self::ordner(), 0775, true) && !is_dir(self::ordner())) {
            throw new RuntimeException('Ordner für Personaldokumente lässt sich nicht anlegen.');
        }
        $name = bin2hex(random_bytes(16)) . '.bin';
        if (file_put_contents(self::ordner() . '/' . $name, Tresor::zu($orgId, $daten)) === false) {
            throw new EingabeFehler('Die Datei konnte nicht gespeichert werden.');
        }
        try {
            // Kopie ins zentrale Archiv (wenn gebucht; nur für Administratoren sichtbar)
            Archiv::ablegenFallsAktiv($pdo, $orgId, $daten, $titel . '.' . self::TYPEN[$mime], 'personal', 'personalunterlage', 'mitarbeiter', $mitarbeiterId, null,
                ['schlagwoerter' => self::KATEGORIEN[$kategorie], 'details' => ['kategorie' => $kategorie]]);
            $pdo->prepare('INSERT INTO kbs_personal_dokumente (org_id, mitarbeiter_id, titel, kategorie, datei, mime, groesse, gueltig_bis, sichtbar, hochgeladen_von)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$orgId, $mitarbeiterId, Tresor::zu($orgId, $titel), $kategorie, $name, $mime, strlen($daten), $gueltig, !empty($d['sichtbar']) ? 1 : 0, $benutzerId]);
        } catch (Throwable $ex) {
            @unlink(self::ordner() . '/' . $name);
            throw $ex;
        }
        return (int)$pdo->lastInsertId();
    }

    /** Dokumente eines Mitarbeiters (optional nur die für ihn sichtbaren), neueste zuerst. */
    public static function liste(PDO $pdo, int $orgId, int $mitarbeiterId, bool $nurSichtbare = false): array
    {
        $stmt = $pdo->prepare('SELECT * FROM kbs_personal_dokumente WHERE org_id = ? AND mitarbeiter_id = ?' . ($nurSichtbare ? ' AND sichtbar = 1' : '')
            . ' ORDER BY hochgeladen_am DESC, id DESC');
        $stmt->execute([$orgId, $mitarbeiterId]);
        return $stmt->fetchAll();
    }

    public static function dokument(PDO $pdo, int $orgId, int $id): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM kbs_personal_dokumente WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $orgId]);
        return $stmt->fetch() ?: null;
    }

    /** Entschlüsselter Inhalt: [Inhalt, MIME-Typ, Dateiname für den Download] oder null. */
    public static function laden(PDO $pdo, int $orgId, int $id): ?array
    {
        $dok = self::dokument($pdo, $orgId, $id);
        $pfad = $dok !== null ? self::pfad($dok['datei']) : null;
        if ($pfad === null) {
            return null;
        }
        $daten = (string)Tresor::auf((string)file_get_contents($pfad));
        $name = trim((string)preg_replace('/[^A-Za-z0-9ÄÖÜäöüß._ -]+/u', '', $dok['titel'])) ?: 'Dokument';
        return [$daten, $dok['mime'], mb_substr($name, 0, 100) . '.' . (self::TYPEN[$dok['mime']] ?? 'bin')];
    }

    public static function loeschen(PDO $pdo, int $orgId, int $id): void
    {
        $dok = self::dokument($pdo, $orgId, $id) ?? throw new EingabeFehler('Dokument nicht gefunden.');
        $inhalt = self::laden($pdo, $orgId, $id);
        $pdo->prepare('DELETE FROM kbs_personal_dokumente WHERE id = ? AND org_id = ?')->execute([$id, $orgId]);
        self::dateiLoeschen($dok['datei']);
        // Die Kopie im Archiv bleibt; dort wird nur vermerkt, dass die Personalakte sie nicht mehr führt
        if ($inhalt !== null) {
            Archiv::quelleEntferntFallsAktiv($pdo, $orgId, 'mitarbeiter', (int)$dok['mitarbeiter_id'], hash('sha256', $inhalt[0]), 'Personaldokument gelöscht');
        }
    }

    /** Löscht alle Dokumente eines Mitarbeiters (Dateien und Datensätze). */
    public static function alleLoeschen(PDO $pdo, int $orgId, int $mitarbeiterId): void
    {
        foreach (self::liste($pdo, $orgId, $mitarbeiterId) as $dok) {
            self::loeschen($pdo, $orgId, (int)$dok['id']);
        }
    }

    /** Dateien aller Dokumente einer Organisation (vor dem Löschen der Organisation aufrufen; die Zeilen löscht die Datenbank). */
    public static function dateienDerOrganisationLoeschen(PDO $pdo, int $orgId): void
    {
        $stmt = $pdo->prepare('SELECT datei FROM kbs_personal_dokumente WHERE org_id = ?');
        $stmt->execute([$orgId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $datei) {
            self::dateiLoeschen((string)$datei);
        }
    }

    private static function pfad(?string $name): ?string
    {
        if ($name === null || !preg_match('/^[a-f0-9]{32}\.bin$/', $name)) {
            return null;
        }
        $p = self::ordner() . '/' . $name;
        return is_file($p) ? $p : null;
    }

    /**
     * Löscht die Dateien mit diesen Namen (aus der Datenbank vor dem Löschen der Organisation gemerkt); fehlende und
     * ungültige Namen werden übergangen.
     */
    public static function dateienLoeschen(array $namen): void
    {
        foreach ($namen as $name) {
            self::dateiLoeschen($name === null ? null : (string)$name);
        }
    }

    private static function dateiLoeschen(?string $name): void
    {
        $p = self::pfad($name);
        if ($p !== null) {
            @unlink($p);
        }
    }

    /** Größe als Text, z. B. „1,2 MB“. */
    public static function groesseText(int $bytes): string
    {
        return $bytes >= 1048576 ? number_format($bytes / 1048576, 1, ',', '.') . ' MB' : max(1, (int)round($bytes / 1024)) . ' KB';
    }
}
