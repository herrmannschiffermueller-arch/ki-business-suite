<?php
declare(strict_types=1);

/**
 * Verschlüsselung der Daten aller Organisationen auf Feldebene (Envelope Encryption).
 *
 * - Verfahren: AES-256-GCM (authentifiziert: jede Veränderung am Geheimtext fällt beim Entschlüsseln auf),
 *   zufälliger 96-Bit-IV je Wert.
 * - Jede Organisation hat einen eigenen, zufälligen 256-Bit-Datenschlüssel. Er liegt in
 *   kbs_organisationen.daten_schluessel – selbst verschlüsselt mit dem Hauptschlüssel.
 * - Der Hauptschlüssel wird per HKDF-SHA256 aus DATEN_SCHLUESSEL in config.php abgeleitet und steht nie in der Datenbank. Wer nur die Datenbank hat, kann nichts lesen. Geht der Schlüssel in der config verloren,
 *   sind die Daten verloren – er gehört in die Datensicherung (getrennt von der Datenbank).
 * - Gelöschte Organisationen: Mit der Zeile verschwindet ihr Datenschlüssel, Reste in Sicherungen sind unlesbar.
 *
 * Format eines verschlüsselten Werts: „kbs1:<org_id>:<base64(iv · tag · geheimtext)>“. Leere Texte bleiben leer.
 * Gelesen wird automatisch: TresorStatement entschlüsselt beim Abholen jeder Zeile alle Werte mit diesem Präfix.
 * Als Geheimtext gilt nur, was diese Form hat (Präfix, Nummer der Organisation, mindestens 40 Zeichen); „kbs1:x“ ist Text.
 * Eingaben, die die Form haben, aber nicht echt sind, werden beim Schreiben entschärft („kbs1;…“), sonst ließe sich die
 * ganze Liste nicht mehr lesen (zu() und TresorStatement::execute()).
 * Geschrieben wird mit Tresor::werteZu() bzw. Tresor::zu(). Suchen, Sortieren und Summieren über verschlüsselte
 * Spalten geschieht deshalb in PHP, nicht in SQL.
 */
final class Tresor
{
    public const PRAEFIX = 'kbs1:';
    private const KEK_PRAEFIX = 'kek1:';
    private const FORM = '/^kbs1:\d+:.{40}/s';

    /** Verschlüsselte Spalten je Tabelle (für Schreiben, Migration und Dokumentation). */
    public const SPALTEN = [
        'kbs_organisationen' => ['name', 'rechtsform', 'branche', 'strasse', 'plz', 'ort', 'land', 'telefon', 'email', 'website', 'ust_id',
            'steuernummer', 'handelsregister', 'geschaeftsfuehrung', 'bank', 'iban', 'bic', 'finanzamt', 'steuerberater'],
        'kbs_benutzer' => ['name', 'email', 'mail_adresse', 'funktion', 'telefon', 'termin_url'],
        'kbs_kontakte' => ['anrede', 'vorname', 'nachname', 'firmenname', 'position', 'email', 'rechnungsmail', 'telefon', 'mobil', 'fax', 'strasse', 'plz', 'ort', 'land',
            'website', 'ust_id', 'notiz', 'kontaktperson', 'leitweg_id', 'iban'],
        'kbs_crm_chancen' => ['titel', 'wert', 'naechster_schritt', 'notiz'],
        'kbs_dauerbuchungen' => ['bezeichnung', 'buchungstext', 'brutto', 'letzter_fehler'],
        'kbs_dp_anlagen' => ['bezeichnung', 'betrag'],
        'kbs_dp_anlagen_buchungen' => ['betrag'],
        'kbs_fibu_abschluesse' => ['grund'],
        'kbs_crm_aktivitaeten' => ['text'],
        'kbs_crm_historie' => ['text'],
        'kbs_ctl_budget_werte' => ['betrag'],
        'kbs_ctl_ziele' => ['betrag'],
        'kbs_ctl_kostensaetze' => ['satz'],
        'kbs_ctl_einstellungen' => ['mindestbestand'],
        'kbs_ctl_projektplaene' => ['planerloes', 'planstunden', 'plansachkosten'],
        'kbs_projekte' => ['name', 'foerdergeber', 'budget', 'kosten_ist', 'stundensatz', 'beschreibung'],
        'kbs_ppm_bereiche' => ['name'],
        'kbs_kalender' => ['adresse', 'zwischenspeicher'],
        'kbs_termine' => ['titel', 'ort', 'notiz'],
        'kbs_ppm_meilensteine' => ['titel'],
        'kbs_ppm_risiken' => ['titel', 'massnahme'],
        'kbs_aufgaben' => ['titel', 'beschreibung'],
        'kbs_zeiten' => ['stunden', 'text'],
        'kbs_agil_projekte' => ['name', 'daten'],
        'kbs_rechnungen' => ['empfaenger', 'leistungsdatum', 'betreff', 'einleitung', 'schluss', 'netto', 'ust', 'brutto', 'versendet_an', 'vorlage', 'e_stand', 'e_xml', 'referenz'],
        'kbs_rechnung_vorlagen' => ['vorlage'],
        'kbs_rechnung_positionen' => ['text', 'menge', 'einheit', 'einzelpreis'],
        'kbs_rechnung_anhaenge' => ['name'],
        'kbs_euer_konten' => ['anfangsbestand'],
        'kbs_euer_buchungen' => ['text', 'brutto', 'netto', 'ust'],
        'kbs_dp_buchungen' => ['text'],
        'kbs_dp_zeilen' => ['soll', 'haben'],
        'kbs_agent_nachrichten' => ['inhalt'],
        'kbs_agent_freigaben' => ['parameter'],
        'kbs_agent_uploads' => ['name'],
        'kbs_agent_medien' => ['daten'],
        'kbs_mkt_kampagnen' => ['name', 'briefing', 'betreff_vorlage', 'text_vorlage', 'followup_betreff', 'followup_text'],
        'kbs_mkt_empfaenger' => ['email', 'name', 'betreff', 'text', 'fehler'],
        'kbs_mkt_sperrliste' => ['email'],
        'kbs_mkt_werbestatus' => ['adresse', 'quelle', 'begruendung'],
        'kbs_fahrzeuge' => ['kennzeichen', 'bezeichnung'],
        'kbs_fahrer' => ['name'],
        'kbs_fahrten' => ['start_ort', 'ziel', 'zweck', 'partner'],
        'kbs_mitarbeiter' => ['vorname', 'nachname', 'email', 'telefon', 'strasse', 'plz', 'ort', 'iban', 'position', 'abteilung', 'gehalt', 'notiz'],
        'kbs_abwesenheiten' => ['bemerkung', 'antwort'],
        'kbs_lohnlaeufe' => ['brutto', 'lohnsteuer', 'sv_an', 'sv_ag', 'netto'],
        'kbs_personal_dokumente' => ['titel'],
        'kbs_archiv' => ['dateiname', 'schlagwoerter', 'beschreibung'],
        'kbs_archiv_protokoll' => ['details'],
        'kbs_wissen_kategorien' => ['name'],
        'kbs_wissen_fassungen' => ['titel', 'text', 'schlagwoerter', 'notiz', 'rueckgabegrund'],
        'kbs_wissen_abschnitte' => ['text'],
        'kbs_wissen_dokumente' => ['meldung'],
        'kbs_workflow_laeufe' => ['definition_name', 'definition_json'],
        'kbs_workflow_schritte' => ['meldung', 'eingabe'],
        'kbs_workflow_definitionen' => ['name', 'parameter', 'schritte'],
        'kbs_posteingang_regeln' => ['name', 'begriffe', 'absender', 'empfaenger', 'betreff', 'text', 'fehler'],
        'kbs_posteingang_treffer' => ['absender', 'betreff', 'suchwort', 'meldung'],
        'kbs_mkt_webseiten' => ['url', 'domain', 'begriffe', 'betreff', 'text', 'fehler'],
        'kbs_mkt_webanfragen' => ['absender', 'betreff', 'auszug', 'vorname', 'nachname', 'firma', 'email', 'anliegen', 'meldung'],
        'kbs_einkauf_anfragen' => ['titel', 'bedarf'],
        'kbs_einkauf_angebote' => ['entwurf_betreff', 'entwurf_text', 'notiz'],
        'kbs_einkauf_vertraege' => ['titel', 'text', 'analyse'],
        'kbs_einkauf_eingangsrechnungen' => ['rechnungsnummer', 'rohtext', 'notiz', 'iban'],
        'kbs_einkauf_ueberweisungen' => ['iban', 'empfaenger', 'zweck'],
        'kbs_einkauf_ueberweisungsdateien' => ['inhalt'],
        'kbs_einkauf_er_dateien' => ['name'],
        'kbs_debitoren_bewertungen' => ['bemerkung'],
        'kbs_lieferanten_bewertungen' => ['bemerkung'],
        'kbs_einkauf_bestellungen' => ['bemerkung', 'mail_betreff', 'mail_text'],
        'kbs_einkauf_bestellpositionen' => ['bezeichnung'],
        'kbs_einkauf_wareneingaenge' => ['notiz'],
        'kbs_einkauf_ausschreibungen' => ['titel', 'beschreibung', 'unterlagen', 'begruendung'],
        'kbs_reisen' => ['person_name', 'iban', 'anlass', 'ziel', 'grund', 'freigegeben_name'],
        'kbs_reise_posten' => ['text', 'kuerzung_grund'],
        'kbs_reise_belege' => ['name'],
        'kbs_einkauf_bieter' => ['notiz'],
        'kbs_einkauf_aus_dateien' => ['name'],
        'kbs_einkauf_anf_dateien' => ['name'],
        'kbs_einkauf_best_dateien' => ['name'],
        'kbs_einkauf_vertrag_dateien' => ['name'],
        'kbs_mitglieder' => ['anrede', 'vorname', 'nachname', 'geburtsdatum', 'email', 'telefon', 'strasse', 'plz', 'ort', 'beitrag', 'iban', 'mandat', 'notiz'],
    ];

    /** Tabellen ohne eigene org_id: [Elterntabelle, Fremdschlüssel]. */
    public const ELTERN = [
        'kbs_rechnung_positionen' => ['kbs_rechnungen', 'rechnung_id'],
        'kbs_dp_zeilen' => ['kbs_dp_buchungen', 'buchung_id'],
    ];

    /** @var array<int, string> entpackte Datenschlüssel je Organisation (nur für diese Anfrage) */
    private static array $schluessel = [];

    private static function hauptschluessel(): string
    {
        // Bewusst kein Rückgriff auf APP_SCHLUESSEL: Fehlt der Datenschlüssel, darf nichts mit einem anderen Schlüssel
        // verschlüsselt werden – sonst wären die Daten nach dem Nachtragen von DATEN_SCHLUESSEL unlesbar.
        $geheim = defined('DATEN_SCHLUESSEL') ? (string)DATEN_SCHLUESSEL : '';
        if (strlen($geheim) < 32) {
            throw new RuntimeException('DATEN_SCHLUESSEL fehlt in der config oder ist zu kurz (mindestens 32 Zeichen, siehe config.example.php).');
        }
        return hash_hkdf('sha256', $geheim, 32, 'kbs-tresor-hauptschluessel');
    }

    private static function aesZu(string $klartext, string $schluessel, string $aad): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $geheim = openssl_encrypt($klartext, 'aes-256-gcm', $schluessel, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($geheim === false) {
            throw new RuntimeException('Verschlüsselung fehlgeschlagen.');
        }
        return base64_encode($iv . $tag . $geheim);
    }

    private static function aesAuf(string $b64, string $schluessel, string $aad): string
    {
        $roh = base64_decode($b64, true);
        $klar = ($roh === false || strlen($roh) < 28) ? false
            : openssl_decrypt(substr($roh, 28), 'aes-256-gcm', $schluessel, OPENSSL_RAW_DATA, substr($roh, 0, 12), substr($roh, 12, 16), $aad);
        if ($klar === false) {
            throw new RuntimeException('Ein verschlüsselter Wert ist beschädigt oder passt nicht zum Schlüssel.');
        }
        return $klar;
    }

    /** Der Datenschlüssel einer Organisation; wird beim ersten Bedarf erzeugt. */
    public static function schluesselFuer(int $orgId): string
    {
        if (isset(self::$schluessel[$orgId])) {
            return self::$schluessel[$orgId];
        }
        $pdo = Db::get();
        $stmt = $pdo->prepare('SELECT daten_schluessel FROM kbs_organisationen WHERE id = ?');
        $stmt->execute([$orgId]);
        $gepackt = $stmt->fetchColumn();
        if ($gepackt === false) {
            throw new RuntimeException("Organisation $orgId gibt es nicht.");
        }
        if ($gepackt === null || $gepackt === '') {
            $neu = self::KEK_PRAEFIX . self::aesZu(random_bytes(32), self::hauptschluessel(), "kbs-org:$orgId");
            // Nur setzen, wenn noch keiner da ist (gleichzeitige Anfragen), danach den gültigen lesen.
            $pdo->prepare('UPDATE kbs_organisationen SET daten_schluessel = ? WHERE id = ? AND (daten_schluessel IS NULL OR daten_schluessel = \'\')')->execute([$neu, $orgId]);
            $stmt->execute([$orgId]);
            $gepackt = (string)$stmt->fetchColumn();
        }
        if (!str_starts_with($gepackt, self::KEK_PRAEFIX)) {
            throw new RuntimeException("Der Datenschlüssel der Organisation $orgId ist ungültig.");
        }
        return self::$schluessel[$orgId] = self::aesAuf(substr($gepackt, strlen(self::KEK_PRAEFIX)), self::hauptschluessel(), "kbs-org:$orgId");
    }

    /** Für Tests und nach dem Löschen einer Organisation. */
    public static function vergessen(): void
    {
        self::$schluessel = [];
    }

    public static function istVerschluesselt(mixed $wert): bool
    {
        return is_string($wert) && str_starts_with($wert, self::PRAEFIX) && preg_match(self::FORM, $wert) === 1;
    }

    /** Lässt sich der Wert wirklich entschlüsseln, auf Wunsch nur mit dem Schlüssel dieser Organisation? */
    private static function echt(string $wert, ?int $orgId = null): bool
    {
        if ($orgId !== null && !str_starts_with($wert, self::PRAEFIX . $orgId . ':')) {
            return false;
        }
        try {
            self::auf($wert);
            return true;
        } catch (PDOException $e) {
            throw $e; // eine gestörte Datenbank macht echten Geheimtext nicht unecht
        } catch (RuntimeException) {
            return false;
        }
    }

    /** Macht aus nachgebildetem Geheimtext gewöhnlichen Text; alles andere bleibt, wie es ist. */
    public static function entschaerfen(mixed $wert): mixed
    {
        return self::istVerschluesselt($wert) && !self::echt($wert) ? 'kbs1;' . substr($wert, strlen(self::PRAEFIX)) : $wert;
    }

    /** Verschlüsselt einen Wert für die Organisation. null und '' bleiben, ihr eigener echter Geheimtext auch. */
    public static function zu(int $orgId, mixed $wert): ?string
    {
        if ($wert === null) {
            return null;
        }
        $text = (string)$wert;
        if ($text === '') {
            return $text;
        }
        if (self::istVerschluesselt($text)) {
            if (self::echt($text, $orgId)) {
                return $text;
            }
            $text = 'kbs1;' . substr($text, strlen(self::PRAEFIX));
        }
        return self::PRAEFIX . $orgId . ':' . self::aesZu($text, self::schluesselFuer($orgId), "kbs-org:$orgId");
    }

    /** Entschlüsselt einen Wert; was kein Geheimtext ist, kommt unverändert zurück. */
    public static function auf(mixed $wert): mixed
    {
        if (!self::istVerschluesselt($wert)) {
            return $wert;
        }
        $teile = explode(':', $wert, 3);
        $orgId = (int)$teile[1];
        return self::aesAuf($teile[2], self::schluesselFuer($orgId), "kbs-org:$orgId");
    }

    /** Entschlüsselt alle Werte einer Zeile bzw. Liste (rekursiv). */
    public static function aufAlles(mixed $daten): mixed
    {
        if (is_array($daten)) {
            foreach ($daten as $k => $v) {
                $daten[$k] = self::aufAlles($v);
            }
            return $daten;
        }
        return self::auf($daten);
    }

    /** Verschlüsselt in $werte (Spalte => Wert) die Spalten, die für $tabelle verschlüsselt werden. */
    public static function werteZu(int $orgId, string $tabelle, array $werte): array
    {
        foreach (self::SPALTEN[$tabelle] ?? [] as $spalte) {
            if (array_key_exists($spalte, $werte)) {
                $werte[$spalte] = self::zu($orgId, $werte[$spalte]);
            }
        }
        return $werte;
    }

    // ---------- Suchen und Sortieren in PHP ----------

    /** Kleinbuchstaben ohne Akzente, für Vergleiche und Sortierung („Ärzte“ → „arzte“, „ß“ → „ss“). */
    public static function normal(?string $text): string
    {
        $t = mb_strtolower(trim((string)$text));
        return strtr($t, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a', 'ç' => 'c']);
    }

    /** Enthält einer der Texte den Suchbegriff (ohne Groß-/Kleinschreibung)? Leerer Begriff passt immer. */
    public static function passt(string $suche, ?string ...$texte): bool
    {
        $s = self::normal($suche);
        if ($s === '') {
            return true;
        }
        foreach ($texte as $t) {
            if ($t !== null && str_contains(self::normal($t), $s)) {
                return true;
            }
        }
        return false;
    }

    /** Sortiert Zeilen stabil nach einem Text-Schlüssel (natürliche Reihenfolge, ohne Groß-/Kleinschreibung). */
    public static function sortieren(array $zeilen, callable $schluessel): array
    {
        $i = 0;
        $mit = array_map(function ($z) use ($schluessel, &$i) {
            return [self::normal((string)$schluessel($z)), $i++, $z];
        }, $zeilen);
        usort($mit, fn($a, $b) => strnatcmp($a[0], $b[0]) ?: $a[1] <=> $b[1]);
        return array_column($mit, 2);
    }

    // ---------- Migration bestehender Daten ----------

    /**
     * Verschlüsselt alle noch unverschlüsselten Werte (wiederholbar). Gibt die Zahl der geänderten Zeilen zurück.
     * Erwartet, dass die Spalten bereits als TEXT angelegt sind (Db::nachruesten()).
     */
    public static function migrieren(PDO $pdo): int
    {
        $geaendert = 0;
        foreach (self::SPALTEN as $tabelle => $spalten) {
            $pk = match ($tabelle) {
                'kbs_agent_freigaben' => 'token',
                'kbs_rechnung_vorlagen' => 'org_id',
                default => 'id',
            };
            $liste = implode(', ', array_map(fn($s) => "t.`$s`", $spalten));
            $bedingung = implode(' OR ', array_map(fn($s) => "(t.`$s` <> '' AND t.`$s` NOT LIKE 'kbs1:%')", $spalten));
            if (isset(self::ELTERN[$tabelle])) {
                [$eltern, $fk] = self::ELTERN[$tabelle];
                $sql = "SELECT t.`$pk` AS pk, e.org_id, $liste FROM `$tabelle` t JOIN `$eltern` e ON e.id = t.`$fk` WHERE $bedingung";
            } elseif ($tabelle === 'kbs_organisationen') {
                $sql = "SELECT t.id AS pk, t.id AS org_id, $liste FROM `$tabelle` t WHERE $bedingung";
            } else {
                $sql = "SELECT t.`$pk` AS pk, t.org_id, $liste FROM `$tabelle` t WHERE $bedingung";
            }
            // Teilweise verschlüsselte Zeilen kommen entschlüsselt an und werden vollständig neu verschlüsselt.
            $zeilen = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            $setze = implode(', ', array_map(fn($s) => "`$s` = ?", $spalten));
            $upd = $pdo->prepare("UPDATE `$tabelle` SET $setze WHERE `$pk` = ?");
            foreach ($zeilen as $z) {
                $org = (int)$z['org_id'];
                $upd->execute([...array_map(fn($s) => self::zu($org, $z[$s]), $spalten), $z['pk']]);
                $geaendert++;
            }
        }
        return $geaendert;
    }
}
