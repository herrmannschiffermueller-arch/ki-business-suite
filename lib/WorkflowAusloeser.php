<?php
declare(strict_types=1);

/**
 * Eigene Workflows: Auslöser. Ereignisse (z. B. „Chance gewonnen“) kommen aus der Oberfläche, Zeitauslöser aus dem Cron-Skript
 * bin/workflow-ausloeser.php. Definitionen stammen immer aus WorkflowDefinitionen::aktiveFuerAusloeser() derselben Organisation,
 * Bezüge aus organisationsgebundenen Abfragen; die Engine legt je (Definition, Bezug, Anlass) höchstens einen Lauf an.
 */
final class WorkflowAusloeser
{
    /**
     * Löst alle aktiven Definitionen eines Ereignis-Auslösers für den Bezug aus.
     * @return int Anzahl neu erzeugter Läufe
     */
    public static function ereignis(PDO $pdo, int $orgId, string $ausloeser, int $bezugId, ?int $benutzerId, string $anlass = ''): int
    {
        $katalog = WorkflowKatalog::AUSLOESER[$ausloeser] ?? null;
        if ($katalog === null || $katalog['art'] !== 'ereignis' || Datensicherung::pausiert($orgId)) {
            return 0;
        }
        $definitionen = (new WorkflowDefinitionen($pdo, $orgId))->aktiveFuerAusloeser($ausloeser);
        if ($definitionen === [] || WorkflowKatalog::bezugDaten($pdo, $orgId, $katalog['bezug'], $bezugId) === null) {
            return 0;
        }
        $engine = new WorkflowEngine($pdo, $orgId);
        $neu = 0;
        foreach ($definitionen as $d) {
            try {
                if ($engine->ausloesen($d, $bezugId, $benutzerId, $anlass) !== null) {
                    $neu++;
                }
            } catch (Throwable $ex) { // eine fehlerhafte Definition darf die anderen nicht stoppen
                error_log('[KBS] Workflow ' . (int)($d['id'] ?? 0) . ' (Auslöser ' . $ausloeser . ') für Organisation ' . $orgId . ' gescheitert: ' . $ex->getMessage());
            }
        }
        return $neu;
    }

    /**
     * Auslöser „Kilometerstand springt“ nach dem Speichern einer Fahrt: Liegt der Start mehr als die eingestellten Kilometer über dem Stand davor,
     * entsteht je Workflow ein Lauf (Bezug Fahrzeug, Anlass „f<Fahrt-ID>“). Gibt die Zahl neuer Läufe zurück.
     */
    public static function fahrtGespeichert(PDO $pdo, int $orgId, int $fahrtId, ?int $benutzerId): int
    {
        $definitionen = Datensicherung::pausiert($orgId) ? [] : (new WorkflowDefinitionen($pdo, $orgId))->aktiveFuerAusloeser('fahrt_km_sprung');
        if ($definitionen === []) {
            return 0;
        }
        $fb = new Fahrtenbuch($pdo, $orgId);
        $fahrt = $fb->fahrt($fahrtId);
        $luecke = $fahrt === null ? null : $fb->kmLuecke($fahrt);
        if ($fahrt === null || $luecke === null) {
            return 0;
        }
        $engine = new WorkflowEngine($pdo, $orgId);
        $neu = 0;
        foreach ($definitionen as $d) {
            if ($luecke[1] <= (int)($d['parameter']['km'] ?? 5)) {
                continue;
            }
            try {
                if ($engine->ausloesen($d, (int)$fahrt['fahrzeug_id'], $benutzerId, 'f' . $fahrtId) !== null) {
                    $neu++;
                }
            } catch (Throwable $ex) {
                error_log('[KBS] Workflow ' . (int)($d['id'] ?? 0) . ' (Auslöser fahrt_km_sprung) für Organisation ' . $orgId . ' gescheitert: ' . $ex->getMessage());
            }
        }
        return $neu;
    }

    /**
     * Auslöser „Integritätsprüfung fehlerhaft“ nach einer Prüfung des Archivs ($ergebnis von Archiv::pruefen()): Bei mindestens einem Fehler oder
     * unterbrochener Kette entsteht je Workflow ein Lauf (Bezug Organisation, Anlass „f<Datum>“, je Tag einer). Gibt die Zahl neuer Läufe zurück.
     */
    public static function archivGeprueft(PDO $pdo, int $orgId, array $ergebnis, ?int $benutzerId): int
    {
        if ((!empty($ergebnis['kette_ok']) && empty($ergebnis['fehler'])) || Datensicherung::pausiert($orgId)) {
            return 0;
        }
        $engine = new WorkflowEngine($pdo, $orgId);
        $neu = 0;
        foreach ((new WorkflowDefinitionen($pdo, $orgId))->aktiveFuerAusloeser('archiv_fehler') as $d) {
            try {
                if ($engine->ausloesen($d, $orgId, $benutzerId, 'f' . date('Y-m-d')) !== null) {
                    $neu++;
                }
            } catch (Throwable $ex) {
                error_log('[KBS] Workflow ' . (int)($d['id'] ?? 0) . ' (Auslöser archiv_fehler) für Organisation ' . $orgId . ' gescheitert: ' . $ex->getMessage());
            }
        }
        return $neu;
    }

    /**
     * Start eines Workflows mit eigenem Auslöser per Knopf: Jeder Start legt einen neuen Lauf an, ausgeführt wird erst nach Prüfung.
     * @return int ID des Laufs
     */
    public static function manuell(PDO $pdo, int $orgId, int $definitionId, array $benutzer): int
    {
        $d = (new WorkflowDefinitionen($pdo, $orgId))->nachId($definitionId) ?? throw new EingabeFehler('Workflow nicht gefunden.');
        if ($d['ausloeser'] !== 'manuell') {
            throw new EingabeFehler('Nur Workflows mit eigenem Auslöser lassen sich per Knopf starten.');
        }
        if (!(int)$d['aktiv']) {
            throw new EingabeFehler('Der Workflow ist ausgeschaltet.');
        }
        $org = (new Organisationen($pdo))->nachId($orgId) ?? throw new EingabeFehler('Organisation nicht gefunden.');
        if (!Apps::an(Apps::mitBenutzer($org, $benutzer), (string)$d['bereich'])) {
            throw new EingabeFehler('Der Bereich dieses Workflows ist nicht freigeschaltet oder für Sie gesperrt.');
        }
        $naechste = $pdo->prepare("SELECT COALESCE(MAX(bezug_id), 0) + 1 FROM kbs_workflow_laeufe WHERE org_id = ? AND workflow = ? AND bezug_typ = 'manuell'");
        $engine = new WorkflowEngine($pdo, $orgId);
        // Bei gleichzeitigen Starts ist die Nummer schon vergeben (eindeutiger Schlüssel) – dann die nächste nehmen
        for ($versuch = 0; $versuch < 5; $versuch++) {
            $naechste->execute([$orgId, 'def_' . $definitionId]);
            $lauf = $engine->ausloesen($d, (int)$naechste->fetchColumn(), isset($benutzer['id']) ? (int)$benutzer['id'] : null);
            if ($lauf !== null) {
                return $lauf;
            }
        }
        throw new EingabeFehler('Der Start hat nicht geklappt. Bitte noch einmal versuchen.');
    }

    /**
     * Zeitauslöser aller freigegebenen Organisationen: sucht die Bezüge je aktiver Definition und löst sie aus.
     * @return array{organisationen:int, laeufe:int, fehler:int} fehler = Definitionen bzw. Auslöser, die gescheitert sind
     */
    public static function zeit(PDO $pdo, ?string $heute = null): array
    {
        $heute ??= date('Y-m-d');
        $organisationen = 0;
        $laeufe = 0;
        $fehler = 0;
        foreach ($pdo->query("SELECT id FROM kbs_organisationen WHERE freigabe_status = 'freigegeben' ORDER BY id")->fetchAll() as $o) {
            $orgId = (int)$o['id'];
            if (Datensicherung::pausiert($orgId)) {
                continue;
            }
            $organisationen++;
            $definitionen = new WorkflowDefinitionen($pdo, $orgId);
            $engine = new WorkflowEngine($pdo, $orgId);
            foreach (WorkflowKatalog::AUSLOESER as $schluessel => $katalog) {
                if ($katalog['art'] !== 'zeit') {
                    continue;
                }
                try {
                    $aktive = $definitionen->aktiveFuerAusloeser($schluessel);
                    if ($aktive === []) {
                        continue;
                    }
                    foreach ($aktive as $d) {
                        try {
                            $vorhanden = $engine->vorhandene((int)$d['id'], $katalog['bezug']);
                            foreach (self::kandidaten($pdo, $orgId, $schluessel, (array)($d['parameter'] ?? []), $heute) as [$bezugId, $anlass]) {
                                if (!isset($vorhanden[$bezugId . '|' . $anlass]) && $engine->ausloesen($d, $bezugId, null, $anlass) !== null) {
                                    $laeufe++;
                                }
                            }
                        } catch (Throwable $ex) { // eine fehlerhafte Definition darf die anderen nicht stoppen
                            $fehler++;
                            error_log('[KBS] Workflow ' . (int)($d['id'] ?? 0) . ' (Auslöser ' . $schluessel . ') für Organisation ' . $orgId . ' gescheitert: ' . $ex->getMessage());
                        }
                    }
                } catch (Throwable $ex) {
                    $fehler++;
                    error_log('[KBS] Workflow-Auslöser ' . $schluessel . ' für Organisation ' . $orgId . ' gescheitert: ' . $ex->getMessage());
                }
            }
        }
        return ['organisationen' => $organisationen, 'laeufe' => $laeufe, 'fehler' => $fehler];
    }

    /**
     * Bezüge der Organisation, die das Kriterium des Zeitauslösers am Stichtag erfüllen.
     * @return list<array{0:int,1:string}> [Bezug-ID, Anlass]; Anlass leer = je Bezug nur ein Lauf
     */
    private static function kandidaten(PDO $pdo, int $orgId, string $ausloeser, array $parameter, string $heute): array
    {
        $ids = [];
        switch ($ausloeser) {
            case 'rechnung_ueberfaellig':
                // liste('offen') enthält keine Gutschriften; offen_betrag ist der Rest nach verrechneten Gutschriften
                foreach ((new Rechnungen($pdo, $orgId))->liste('offen') as $r) {
                    if ((string)$r['faellig_am'] < $heute && $r['offen_betrag'] > 0) {
                        $ids[] = [(int)$r['id'], ''];
                    }
                }
                break;
            case 'vertrag_kuendigungsfrist':
                $tage = (int)($parameter['tage'] ?? 30);
                foreach ((new Vertraege($pdo, $orgId))->liste($heute) as $v) {
                    $rest = $v['fristen']['tage'];
                    if ($rest !== null && $rest >= 0 && $rest <= $tage) {
                        $ids[] = [(int)$v['id'], ''];
                    }
                }
                break;
            case 'bestellung_lieferverzug':
                foreach ((new Bestellungen($pdo, $orgId))->liste('', $heute) as $b) {
                    if ($b['verzug'] > 0) {
                        $ids[] = [(int)$b['id'], ''];
                    }
                }
                break;
            case 'eingangsrechnung_faellig':
                $grenze = date('Y-m-d', strtotime($heute . ' +' . (int)($parameter['tage'] ?? 3) . ' days'));
                foreach ((new Eingangsrechnungen($pdo, $orgId))->liste() as $e) {
                    if ($e['status'] !== 'bezahlt' && $e['faellig'] !== null && (string)$e['faellig'] <= $grenze) {
                        $ids[] = [(int)$e['id'], ''];
                    }
                }
                break;
            case 'abgleich_abweichung':
                $abgleiche = [];
                foreach ((new Eingangsrechnungen($pdo, $orgId))->liste() as $e) {
                    if ($e['status'] === 'bezahlt' || $e['bestellung_id'] === null) {
                        continue;
                    }
                    $abgleiche[$e['bestellung_id']] ??= (new Bestellungen($pdo, $orgId))->abgleich((int)$e['bestellung_id'])['befunde'];
                    foreach ($abgleiche[$e['bestellung_id']] as $befund) {
                        if (isset($befund['art'])) {
                            $ids[] = [(int)$e['id'], $befund['art']]; // Anlass = Art der Warnung: Ändert sie sich, gibt es einen neuen Lauf
                            break;
                        }
                    }
                }
                break;
            case 'skonto_frist':
                $grenze = date('Y-m-d', strtotime($heute . ' +' . (int)($parameter['tage'] ?? 2) . ' days'));
                foreach ((new Eingangsrechnungen($pdo, $orgId))->liste() as $e) {
                    $bis = Eingangsrechnungen::skontoBis($e);
                    if ($e['status'] !== 'bezahlt' && $bis !== null && $bis >= $heute && $bis <= $grenze) {
                        $ids[] = [(int)$e['id'], $bis];
                    }
                }
                break;
            case 'chance_schritt_ueberfaellig':
                return self::mitTermin($pdo, "SELECT id, naechster_schritt_am FROM kbs_crm_chancen
                    WHERE org_id = ? AND phase NOT IN ('gewonnen', 'verloren') AND naechster_schritt_am < ? ORDER BY id", [$orgId, $heute]);
            case 'chance_phase_dauer':
                // Offene Chancen: Wechsel in die jetzige Phase laut Phasenprotokoll, bei Altbestand das Anlegedatum; Anlass „p<Nr der Phase in Crm::OFFEN ab 1>:Datum“ (höchstens 20 Zeichen)
                $grenze = date('Y-m-d', strtotime($heute . ' -' . (int)($parameter['tage'] ?? 30) . ' days')) . ' 23:59:59';
                $stmt = $pdo->prepare("SELECT c.id, c.phase, COALESCE((SELECT MAX(p.zeitpunkt) FROM kbs_crm_phasen p
                        WHERE p.org_id = c.org_id AND p.chance_id = c.id AND p.nach = c.phase), c.erstellt_am) AS seit
                    FROM kbs_crm_chancen c WHERE c.org_id = ? AND c.phase IN ('neu', 'qualifiziert', 'angebot', 'verhandlung', 'bestaetigt') ORDER BY c.id");
                $stmt->execute([$orgId]);
                foreach ($stmt->fetchAll() as $z) {
                    if ((string)$z['seit'] <= $grenze) {
                        $ids[] = [(int)$z['id'], 'p' . (array_search($z['phase'], Crm::OFFEN, true) + 1) . ':' . substr((string)$z['seit'], 0, 10)];
                    }
                }
                break;
            case 'projekt_ende_naht':
                $bis = date('Y-m-d', strtotime($heute . ' +' . (int)($parameter['tage'] ?? 14) . ' days'));
                return self::mitTermin($pdo, "SELECT id, ende FROM kbs_projekte WHERE org_id = ? AND status = 'aktiv' AND ende IS NOT NULL AND ende >= ? AND ende <= ? ORDER BY id", [$orgId, $heute, $bis]);
            case 'agil_sprint_ende':
            case 'agil_sprint_ueberfaellig':
                // Aktiver Sprint: Sprintende liegt in den nächsten X Tagen bzw. mindestens X Tage zurück; Anlass „s<Nr>“
                $tage = (int)($parameter['tage'] ?? ($ausloeser === 'agil_sprint_ende' ? 2 : 1));
                $bis = date('Y-m-d', strtotime($heute . ' +' . $tage . ' days'));
                $seit = date('Y-m-d', strtotime($heute . ' -' . $tage . ' days'));
                foreach ((new AgilProjekte($pdo, $orgId))->fuerWorkflows() as $p) {
                    $sp = AgilProjekte::sprintAus($p['daten']);
                    if ($sp === null || $sp['ende'] === '' || $sp['nr'] < 1) {
                        continue;
                    }
                    if ($ausloeser === 'agil_sprint_ende' ? ($sp['ende'] >= $heute && $sp['ende'] <= $bis) : $sp['ende'] <= $seit) {
                        $ids[] = [$p['id'], 's' . $sp['nr']];
                    }
                }
                break;
            case 'agil_ruht':
                $grenze = date('Y-m-d', strtotime($heute . ' -' . (int)($parameter['tage'] ?? 30) . ' days'));
                foreach ((new AgilProjekte($pdo, $orgId))->fuerWorkflows() as $p) {
                    if (substr($p['geaendert_am'], 0, 10) <= $grenze) {
                        $ids[] = [$p['id'], substr($p['geaendert_am'], 0, 10)];
                    }
                }
                break;
            case 'aufgabe_ueberfaellig':
                return self::mitTermin($pdo, "SELECT a.id, a.faellig_am FROM kbs_aufgaben a JOIN kbs_projekte p ON p.id = a.projekt_id AND p.org_id = a.org_id
                    WHERE a.org_id = ? AND a.status <> 'erledigt' AND a.faellig_am < ? AND p.status IN ('geplant', 'aktiv') ORDER BY a.id", [$orgId, $heute]);
            case 'meilenstein_ueberfaellig':
                return self::mitTermin($pdo, "SELECT m.id, m.plan_datum FROM kbs_ppm_meilensteine m JOIN kbs_projekte p ON p.id = m.projekt_id AND p.org_id = m.org_id
                    WHERE m.org_id = ? AND m.status <> 'erreicht' AND m.plan_datum < ? AND p.status IN ('geplant', 'aktiv') ORDER BY m.id", [$orgId, $heute]);
            case 'marketing_auswertung':
                // Versendet vor mindestens „tage“ Tagen, aber nicht länger als 30 Tage darüber hinaus (keine Auswertung uralter Kampagnen)
                $tage = (int)($parameter['tage'] ?? 7);
                $stmt = $pdo->prepare("SELECT id FROM kbs_mkt_kampagnen WHERE org_id = ? AND status = 'versendet' AND gesendet_am IS NOT NULL
                    AND gesendet_am <= ? AND gesendet_am >= ? ORDER BY id");
                $stmt->execute([$orgId, date('Y-m-d', strtotime($heute . ' -' . $tage . ' days')) . ' 23:59:59', date('Y-m-d', strtotime($heute . ' -' . ($tage + 30) . ' days')) . ' 00:00:00']);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $kid) {
                    $ids[] = [(int)$kid, ''];
                }
                break;
            case 'personal_austritt':
                $grenze = date('Y-m-d', strtotime($heute . ' +' . (int)($parameter['tage'] ?? 14) . ' days'));
                foreach ((new Personal($pdo, $orgId))->mitarbeiterListe('') as $m) {
                    if ($m['austritt'] !== null && $m['austritt'] >= $heute && $m['austritt'] <= $grenze) {
                        $ids[] = [(int)$m['id'], 'aus:' . $m['austritt']];
                    }
                }
                break;
            case 'personal_krank':
                // Je aktivem Mitarbeiter der Eintrag, mit dem die Krankheitstage der zwölf Monate davor die Schwelle erreichen (Anlass „k<Schwelle>:Beginn“)
                $schwelle = max(1, (int)($parameter['tage'] ?? 30));
                $aktiv = [];
                foreach ((new Personal($pdo, $orgId))->mitarbeiterListe('') as $m) {
                    if (Personal::istAktiv($m, $heute)) {
                        $aktiv[(int)$m['id']] = true;
                    }
                }
                $stmt = $pdo->prepare("SELECT mitarbeiter_id, von, tage FROM kbs_abwesenheiten WHERE org_id = ? AND art = 'krank' AND status = 'genehmigt' AND von >= ?
                    ORDER BY mitarbeiter_id, von, id");
                $stmt->execute([$orgId, date('Y-m-d', strtotime($heute . ' -730 days'))]);
                $je = [];
                foreach ($stmt->fetchAll() as $z) {
                    $je[(int)$z['mitarbeiter_id']][] = ['von' => (string)$z['von'], 'tage' => (float)$z['tage']];
                }
                $ab = date('Y-m-d', strtotime($heute . ' -365 days'));
                foreach ($je as $mid => $eintraege) {
                    if (!isset($aktiv[$mid])) {
                        continue;
                    }
                    foreach (Personal::krankUeberschreitungen($eintraege, (float)$schwelle) as $von) {
                        if ($von >= $ab && $von <= $heute) {
                            $ids[] = [$mid, 'k' . $schwelle . ':' . $von];
                        }
                    }
                }
                break;
            case 'personal_antrag_offen':
                $bis = date('Y-m-d', strtotime($heute . ' -' . (int)($parameter['tage'] ?? 3) . ' days'));
                $aktiv = [];
                foreach ((new Personal($pdo, $orgId))->mitarbeiterListe('') as $m) {
                    if (Personal::istAktiv($m, $heute)) {
                        $aktiv[(int)$m['id']] = true;
                    }
                }
                $stmt = $pdo->prepare("SELECT id, mitarbeiter_id FROM kbs_abwesenheiten WHERE org_id = ? AND status = 'beantragt' AND DATE(erstellt_am) <= ? ORDER BY id");
                $stmt->execute([$orgId, $bis]);
                foreach ($stmt->fetchAll() as $z) {
                    if (isset($aktiv[(int)$z['mitarbeiter_id']])) {
                        $ids[] = [(int)$z['mitarbeiter_id'], 'a' . $z['id']];
                    }
                }
                break;
            case 'fahrt_luecke':
                // Aktive Fahrzeuge, deren letzte Fahrt (ohne Fahrt: die Anlage) länger als X Tage zurückliegt; Anlass ist dieses Datum
                $grenze = date('Y-m-d', strtotime($heute . ' -' . (int)($parameter['tage'] ?? 14) . ' days'));
                $fb = new Fahrtenbuch($pdo, $orgId);
                foreach ($fb->fahrzeuge(true) as $fz) {
                    $letzte = $fb->letzteFahrtDatum((int)$fz['id']) ?? substr((string)$fz['erstellt_am'], 0, 10);
                    if ($letzte <= $grenze) {
                        $ids[] = [(int)$fz['id'], $letzte];
                    }
                }
                break;
            case 'fahrt_monat':
                // Ab dem eingestellten Tag des Monats: aktive Fahrzeuge mit mindestens einer Fahrt im Vormonat (Anlass „m<JJJJ-MM>“)
                if ((int)date('j', strtotime($heute)) >= (int)($parameter['tag'] ?? 1)) {
                    $monat = date('Y-m', strtotime(date('Y-m-01', strtotime($heute)) . ' -1 month'));
                    $fb = new Fahrtenbuch($pdo, $orgId);
                    foreach ($fb->fahrzeuge(true) as $fz) {
                        if ($fb->monatsSumme((int)$fz['id'], $monat)['fahrten'] > 0) {
                            $ids[] = [(int)$fz['id'], 'm' . $monat];
                        }
                    }
                }
                break;
            case 'fibu_ustva':
            case 'fibu_monat':
            case 'fibu_jahr':
                $org = (new Organisationen($pdo))->nachId($orgId);
                $modus = (string)($org['fibu_modus'] ?? '');
                if ($org === null || !isset(Fibu::MODI[$modus])) {
                    break;
                }
                if ($ausloeser === 'fibu_ustva') {
                    if ((int)$org['kleinunternehmer'] !== 1) {
                        foreach (Fibu::ustFristen($heute, (int)($parameter['tage'] ?? 5), (int)($parameter['monate'] ?? 3), (int)($parameter['verschiebung'] ?? 0)) as $f) {
                            $ids[] = [$orgId, $f[0]];
                        }
                    }
                } elseif ($ausloeser === 'fibu_monat') {
                    if ((int)date('j', strtotime($heute)) >= (int)($parameter['tag'] ?? 5)) {
                        $monat = date('Y-m', strtotime(date('Y-m-01', strtotime($heute)) . ' -1 month'));
                        if (Fibu::monatsSumme($pdo, $orgId, $modus, $monat)['buchungen'] > 0) {
                            $ids[] = [$orgId, 'm' . $monat];
                        }
                    }
                } elseif ($modus === 'doppik') {
                    $grenze = date('Y-m-d', strtotime($heute . ' -' . (int)($parameter['tage'] ?? 60) . ' days'));
                    foreach ((new DpJahre($pdo, $orgId))->liste() as $j) {
                        if ((int)$j['gesperrt'] === 0 && $j['bis'] <= $grenze) {
                            $ids[] = [$orgId, 'j' . $j['jahr']];
                        }
                    }
                }
                break;
            case 'archiv_frei':
                // Ab dem eingestellten Tag des Monats, wenn Einträge frei zur Vernichtung sind (Anlass „v<JJJJ-MM>“)
                $archiv = Archiv::fuerOrg($pdo, $orgId);
                if ($archiv !== null && (int)date('j', strtotime($heute)) >= (int)($parameter['tag'] ?? 1) && $archiv->freiZurVernichtung($heute)['anzahl'] > 0) {
                    $ids[] = [$orgId, 'v' . date('Y-m', strtotime($heute))];
                }
                break;
            case 'marketing_bestandskunden':
                // Ab dem eingestellten Tag des Monats, wenn es Kunden zum Anschreiben oder Klären gibt (Anlass „b<JJJJ-MM>:<Monate>“)
                $org = (new Organisationen($pdo))->nachId($orgId);
                if ($org !== null && Bestandskunden::pilot($org) && (int)date('j', strtotime($heute)) >= (int)($parameter['tag'] ?? 1)) {
                    $monate = (int)($parameter['monate'] ?? Bestandskunden::MONATE_STANDARD);
                    $t = (new Bestandskunden($pdo, $orgId))->treffer($monate, $heute);
                    if ($t['moeglich'] !== [] || $t['klaeren'] !== []) {
                        $ids[] = [$orgId, 'b' . date('Y-m', strtotime($heute)) . ':' . $monate];
                    }
                }
                break;
            case 'archiv_pruefung':
                // Letzte Prüfung (ohne Prüfung: erster Eintrag) liegt länger als X Tage zurück; Anlass „p<Datum>“
                $archiv = Archiv::fuerOrg($pdo, $orgId);
                if ($archiv !== null) {
                    $letzte = $archiv->letztePruefung();
                    $seit = $letzte !== null ? substr($letzte['zeitpunkt'], 0, 10) : $archiv->ersterEintragDatum();
                    if ($seit !== null && $seit <= date('Y-m-d', strtotime($heute . ' -' . (int)($parameter['tage'] ?? 90) . ' days'))) {
                        $ids[] = [$orgId, 'p' . $seit];
                    }
                }
                break;
            case 'personal_frist':
                $grenze = date('Y-m-d', strtotime($heute . ' +' . (int)($parameter['tage'] ?? 30) . ' days'));
                foreach ((new Personal($pdo, $orgId))->mitarbeiterListe('') as $m) {
                    if (!Personal::istAktiv($m, $heute)) {
                        continue;
                    }
                    foreach (['probe' => $m['probezeit_bis'], 'ende' => $m['vertrag_bis']] as $art => $am) {
                        if ($am !== null && $am >= $heute && $am <= $grenze) {
                            $ids[] = [(int)$m['id'], $art . ':' . $am];
                        }
                    }
                }
                break;
        }
        return $ids;
    }

    /** Abfrage mit zwei Spalten (ID, Termin) als Kandidatenliste; der Termin ist der Anlass. */
    private static function mitTermin(PDO $pdo, string $sql, array $werte): array
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($werte);
        return array_map(fn($z) => [(int)$z[0], (string)$z[1]], $stmt->fetchAll(PDO::FETCH_NUM));
    }
}
