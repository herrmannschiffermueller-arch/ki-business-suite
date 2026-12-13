<?php
// Plattform-Verwaltung: Organisationen freigeben, sperren und löschen, Kündigungen erfassen, anstehende Löschungen
// (verlängern, stoppen, endgültig löschen), Plattform-Abrechnung (Liste, erneut versuchen) und Löschprotokoll. Nur für Plattform-Administratoren (kbs_plattform_admins);
// erscheint direkt nach deren Anmeldung.
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/eingang.php';

$admin = plattformAdminPflicht();
$plattform = new Plattform(db());

/** Schickt die Mail an den ersten Administrator der Organisation; gibt den Satz für die Rückmeldung zurück. */
$benachrichtigen = static function (array $org, array $mail): string {
    $an = $org['admin'];
    if (trim((string)$an['email']) === '') {
        return ' Kein Administrator mit E-Mail-Adresse gefunden – bitte selbst Bescheid geben.';
    }
    try {
        Mail::senden((string)$an['email'], (string)$an['name'], $mail);
        return ' ' . $an['name'] . ' wurde per E-Mail an ' . $an['email'] . ' benachrichtigt.';
    } catch (Throwable $ex) {
        error_log('[KBS] Plattform-Mail für Organisation ' . $org['id'] . ' nicht gesendet: ' . $ex->getMessage());
        return ' Die E-Mail an ' . $an['email'] . ' ließ sich nicht senden – bitte selbst Bescheid geben.';
    }
};

$kuendigungen = new Kuendigung(db());
$abrechnung = new PlattformAbrechnung(db());
$passwortFehler = '';
// Formular „Kündigung erfassen“: bleibt bei „Ende berechnen“ und bei Fehlern mit den Eingaben stehen.
$erfassung = null;
if (istPost()) {
    csrfPruefen();
    $aktion = (string)($_POST['aktion'] ?? '');
    $orgId = (int)($_POST['org'] ?? 0);
    $filter = (string)($_POST['filter'] ?? '');
    $zurueck = $filter !== '' && isset(Plattform::STATUS[$filter]) ? ['status' => $filter] : [];

    if ($aktion === 'exportieren') {
        // Alle Daten der Organisation als ZIP (SQL je Tabelle, Dateien im Originalformat) direkt zum Herunterladen.
        $org = $plattform->organisation($orgId);
        if ($org !== null) {
            @set_time_limit(300);
            $tmp = OrgExport::tempDatei();
            try {
                (new OrgExport(db(), $orgId))->zipSchreiben($tmp);
                $name = OrgExport::dateiname((string)$org['name']);
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="' . $name . '"');
                header('Content-Length: ' . filesize($tmp));
                header('Cache-Control: no-store');
                readfile($tmp);
            } finally {
                @unlink($tmp);
            }
            exit;
        }
        flash('Die Organisation existiert nicht mehr.', 'fehler');
    } elseif ($aktion === 'freigeben') {
        if ($org = $plattform->freigeben($orgId)) {
            $mail = $org['vorher'] === 'wartend'
                ? Freigabe::bestaetigungMail($org, $org['admin'], absoluteUrl('anmelden.php'))
                : Plattform::entsperrtMail($org, $org['admin'], absoluteUrl('anmelden.php'));
            flash('„' . $org['name'] . '“ ist ' . ($org['vorher'] === 'wartend' ? 'freigegeben.' : 'wieder freigeschaltet.') . $benachrichtigen($org, $mail));
            PlattformAbrechnung::vertragsstart(db(), $orgId); // Vertragsstart bzw. Fälliges nachholen; wirft nie
        } else {
            flash('Freigeben lässt sich nur eine wartende oder gesperrte Organisation; einen beendeten Vertrag gibt „Löschung stoppen und wieder freischalten“ unter „Anstehende Löschungen“ frei.', 'fehler');
        }
    } elseif ($aktion === 'sperren') {
        if ($org = $plattform->sperren($orgId)) {
            flash('„' . $org['name'] . '“ ist gesperrt; angemeldete Benutzer werden bei der nächsten Aktion abgemeldet.' . $benachrichtigen($org, Plattform::gesperrtMail($org, $org['admin'])));
        } else {
            flash('Nur freigegebene Organisationen lassen sich sperren.', 'fehler');
        }
    } elseif ($aktion === 'loeschen') {
        $org = $plattform->organisation($orgId);
        if ($org === null) {
            flash('Die Organisation existiert nicht mehr.', 'fehler');
        } else {
            // sofortLoeschen prüft Bestätigung und Regeln, protokolliert und benachrichtigt den Betreiber. Die Mail an den
            // Kunden wird vorher vorbereitet und erst nach erfolgreichem Löschen gesendet.
            $mail = Plattform::geloeschtMail($org, $org['admin']);
            try {
                if ($plattform->sofortLoeschen($orgId, (string)($_POST['bestaetigung'] ?? ''), (string)$admin['benutzername']) === null) {
                    flash('Die Organisation existiert nicht mehr.', 'fehler');
                } else {
                    flash('„' . $org['name'] . '“ ist mit allen Benutzern und Daten gelöscht.' . $benachrichtigen($org, $mail));
                }
            } catch (EingabeFehler $ex) {
                flash('„' . $org['name'] . '“ – ' . $ex->getMessage(), 'fehler');
            } catch (Throwable $ex) {
                KundeWerden::protokoll('Plattform-Verwaltung: Löschen von Organisation ' . $orgId . ' gescheitert: ' . $ex->getMessage());
                flash('„' . $org['name'] . '“ – Das Löschen ist gescheitert; es wurde nichts gelöscht (Details in daten/fehler.log).', 'fehler');
            }
        }
    } elseif ($aktion === 'apps') {
        // Gebuchte Pakete und Zusatz der Organisation (daraus ergeben sich die freigeschalteten Apps) und eigene Preise
        $org = $plattform->organisation($orgId);
        if ($org === null) {
            flash('Die Organisation existiert nicht mehr.', 'fehler');
        } else {
            $preisliste = Apps::preise(db());
            try {
                // Zuerst prüfen: bei ungültiger Auswahl oder ungültigem Betrag bleibt alles unverändert.
                [$pakete, $zusatz] = Apps::auswahlPruefen(array_filter((array)($_POST['pakete'] ?? []), 'is_string'), array_filter((array)($_POST['zusatz'] ?? []), 'is_string'));
                // In einer Transaktion mit gesperrter Organisation; bei laufender Kündigung abgelehnt (nichts gespeichert)
                // Laufender Vertrag: Neues sofort, Abbestelltes zum Ende vorgemerkt (PaketWechsel, wie beim Kunden); die
                // Zahlungsweise bleibt die geplante (ein vorgemerkter Wechsel des Kunden bleibt bestehen)
                ['kostenVorher' => $kostenVorher, 'preiseNachher' => $preiseNachher, 'warTest' => $warTest, 'vorher' => $vorher, 'nachher' => $nachher,
                    'wechsel' => $wechsel, 'wegApps' => $wegApps, 'kommendApps' => $kommendApps, 'zurueckApps' => $zurueckApps, 'preiseGeaendert' => $preiseGeaendert]
                    = $plattform->ohneLaufendeKuendigung($orgId, static function () use ($plattform, $orgId, $preisliste, $pakete, $zusatz): array {
                        $org = $plattform->organisation($orgId);
                        $geplant = PaketWechsel::geplant($org);
                        $kostenVorher = Apps::kostenFuerOrg($preisliste, $geplant);
                        [$preiseVorher, $preiseNachher] = Apps::orgPreiseSpeichern(db(), $orgId, (array)($_POST['preis'] ?? []));
                        $preiseGeaendert = $preiseVorher != $preiseNachher;
                        $warTest = Apps::imTestmodus($org);
                        $vorher = Apps::freigeschaltet($org); // im Testzeitraum: alle bzw. nach Ablauf keine
                        $wechsel = null;
                        if ($warTest) {
                            Apps::testBeenden(db(), $orgId); // Speichern legt die Pakete fest und beendet den Testzeitraum
                            [, $nachher] = Apps::paketeSpeichern(db(), $orgId, $pakete, $zusatz);
                        } else {
                            $wechsel = PaketWechsel::aendern(db(), $orgId, $pakete, $zusatz, Apps::zahlungsweise($geplant['zahlungsweise'] ?? null));
                            $nachher = Apps::freigeschaltet($plattform->organisation($orgId));
                        }
                        $geplantNachher = Apps::freigeschaltet(PaketWechsel::geplant($plattform->organisation($orgId)));
                        $wegApps = array_values(array_diff($nachher, $geplantNachher));
                        $kommendApps = $zurueckApps = [];
                        if (!$warTest) {
                            $kommendApps = array_values(array_diff($geplantNachher, $nachher));
                            // Zurückgenommen: Vorgemerktes von vorher (Abbestellung bzw. künftige App), das jetzt nicht mehr ansteht
                            $geplantVorher = Apps::freigeschaltet($geplant);
                            $zurueckApps = array_values(array_merge(
                                array_intersect(array_diff($vorher, $geplantVorher), $geplantNachher, $nachher),
                                array_diff($geplantVorher, $vorher, $geplantNachher, $nachher)
                            ));
                        }
                        return compact('kostenVorher', 'preiseNachher', 'warTest', 'vorher', 'nachher', 'wechsel', 'wegApps', 'kommendApps', 'zurueckApps', 'preiseGeaendert');
                    });
                if ($wechsel !== null && $wechsel['neu'] !== []) {
                    PlattformAbrechnung::nachholen(db(), $orgId); // Zusatzrechnung eines Jahreskunden, nach dem Commit; wirft nie
                }
                $kostenNachher = Apps::kosten(array_replace($preisliste, $preiseNachher), $pakete, $zusatz);
                if (!$warTest && $vorher === $nachher && $kostenVorher['apps'] === $kostenNachher['apps']) {
                    flash('Die Pakete und Preise von „' . $org['name'] . '“ sind unverändert.');
                } else {
                    $mail = Plattform::appsMail($org, $org['admin'], $vorher, $nachher, absoluteUrl('anmelden.php'), $kostenNachher,
                        $wegApps !== [] || $kommendApps !== [] ? ($wechsel['ab'] ?? null) : null, $wegApps, $zurueckApps, $kommendApps, $preiseGeaendert);
                    $wechselSatz = $wechsel !== null ? KundeWerden::wechselText($wechsel) : '';
                    flash('Die Pakete und Preise von „' . $org['name'] . '“ sind gespeichert.' . ($warTest ? ' Der Testzeitraum ist damit beendet.' : '')
                        . ($wechselSatz !== '' ? ' ' . $wechselSatz : '') . $benachrichtigen($org, $mail));
                }
                if ($warTest) {
                    // Testzeitraum beendet = Vertragsstart; erst nach dem Commit (außerhalb von ohneLaufendeKuendigung), wirft nie
                    PlattformAbrechnung::vertragsstart(db(), $orgId);
                }
            } catch (EingabeFehler $ex) {
                flash('„' . $org['name'] . '“ – ' . $ex->getMessage() . ' Es wurde nichts gespeichert.', 'fehler');
            }
        }
    } elseif ($aktion === 'agent_bausteine') {
        $org = $plattform->organisation($orgId);
        if ($org !== null) {
            try {
                AgentBausteine::setzen(db(), $orgId, array_filter((array)($_POST['bausteine'] ?? []), 'is_string'));
                flash('Die KI-Assistent-Bausteine von „' . $org['name'] . '“ sind gespeichert.');
            } catch (EingabeFehler $ex) {
                flash('„' . $org['name'] . '“ – ' . $ex->getMessage(), 'fehler');
            }
        }
    } elseif ($aktion === 'max_benutzer') {
        // Höchstzahl aktiver Benutzer einer Organisation (Standard 20)
        $org = $plattform->organisation($orgId);
        if ($org !== null) {
            try {
                $max = Benutzer::maxBenutzerSetzen(db(), $orgId, (string)($_POST['max_benutzer'] ?? ''));
                $aktiv = (new Benutzer(db(), $orgId))->anzahlAktiv();
                flash('„' . $org['name'] . '“ darf jetzt höchstens ' . $max . ' aktive Benutzer haben.'
                    . ($aktiv > $max ? ' Derzeit sind es ' . $aktiv . ' – bestehende bleiben aktiv, neue lassen sich erst wieder anlegen, wenn weniger als ' . $max . ' aktiv sind.' : ''));
            } catch (EingabeFehler $ex) {
                flash('„' . $org['name'] . '“ – ' . $ex->getMessage(), 'fehler');
            }
        }
    } elseif ($aktion === 'kuendigung_berechnen' || $aktion === 'kuendigung_erfassen') {
        $org = $plattform->organisation($orgId);
        if ($org === null) {
            flash('Die Organisation existiert nicht mehr.', 'fehler');
        } elseif (($grund = $kuendigungen->moeglich($org, true)) !== null) {
            // Dann gibt es das Formular nicht mehr (z. B. inzwischen gekündigt) – die Meldung erscheint oben.
            flash('„' . $org['name'] . '“ – ' . $grund, 'fehler');
        } else {
            $erfassung = ['org' => $orgId, 'eingang' => trim((string)($_POST['eingang'] ?? '')), 'ende' => trim((string)($_POST['ende'] ?? '')),
                'begruendung' => (string)($_POST['begruendung'] ?? ''), 'fehler' => '', 'vergangen' => null];
            try {
                $eingang = (string)datumEingabe($erfassung['eingang'], 'Eingangsdatum', true);
                if ($aktion === 'kuendigung_erfassen') {
                    // Das Vertragsende berechnet erfassen() bei jedem Absenden neu aus dem Eingang; liegt es vor heute, zählt nur
                    // die Bestätigung genau dieses Datums (Kontrollkästchen, das nach der ersten Ablehnung erscheint).
                    $bestaetigt = is_string($_POST['ende_vergangen'] ?? null) ? $_POST['ende_vergangen'] : null;
                    $neu = $kuendigungen->erfassen($orgId, $eingang, datumEingabe($erfassung['ende'], 'Abweichendes Vertragsende'), $erfassung['begruendung'], null, $bestaetigt);
                    flash('Die Kündigung von „' . $org['name'] . '“ ist erfasst: Der Vertrag endet am ' . Kuendigung::datumText($neu['vertragsende'])
                        . '.' . ($neu['admin_email'] !== '' ? ' Der Administrator und der Betreiber werden per E-Mail benachrichtigt.' : ' Kein Administrator mit E-Mail-Adresse gefunden – bitte selbst Bescheid geben.'));
                    $erfassung = null;
                } elseif ($eingang > date('Y-m-d')) {
                    throw new EingabeFehler('Das Eingangsdatum darf nicht in der Zukunft liegen.');
                }
            } catch (EingabeFehler $ex) {
                $erfassung['fehler'] = $ex->getMessage();
                if (str_starts_with($ex->getMessage(), Kuendigung::ENDE_VERGANGEN) && preg_match('/(\d{2})\.(\d{2})\.(\d{4})/', $ex->getMessage(), $m) === 1) {
                    $erfassung['vergangen'] = "$m[3]-$m[2]-$m[1]";
                }
            }
        }
    } elseif ($aktion === 'kuendigung_zuruecknehmen') {
        $org = $plattform->organisation($orgId);
        if ($org === null) {
            flash('Die Organisation existiert nicht mehr.', 'fehler');
        } else {
            try {
                $vorher = $kuendigungen->laufende($orgId);
                $gutschrift = $kuendigungen->zuruecknehmen($orgId, null);
                $wechsel = $vorher !== null ? KuendigungMail::wechselEntfallen($vorher) : '';
                flash('Die Kündigung von „' . $org['name'] . '“ ist zurückgenommen; der Vertrag läuft weiter.' . ($wechsel !== '' ? ' ' . $wechsel : ''));
                if ($gutschrift !== '') {
                    flash('„' . $org['name'] . '“ – ' . $gutschrift, 'fehler');
                }
            } catch (EingabeFehler $ex) {
                flash('„' . $org['name'] . '“ – ' . $ex->getMessage(), 'fehler');
            }
        }
    } elseif (in_array($aktion, ['loeschung_verlaengern', 'loeschung_stoppen', 'loeschung_endgueltig'], true)) {
        // Anstehende Löschungen (Kündigung im Status „beendet“): Link verlängern, Löschung stoppen, endgültig löschen
        $kid = (int)($_POST['kuendigung'] ?? 0);
        $kz = $kuendigungen->nachId($kid);
        if ($kz === null) {
            flash('Diese Kündigung gibt es nicht mehr.', 'fehler');
        } else {
            $name = '„' . $kz['org_name'] . '“';
            try {
                if ($aktion === 'loeschung_verlaengern') {
                    $zustellung = $kuendigungen->verlaengern($kid);
                    $neu = $kuendigungen->nachId($kid);
                    flash($neu['link_gesendet_am'] !== null
                        ? 'Der Download-Link für ' . $name . ' gilt jetzt bis ' . date('d.m.Y, H:i', strtotime((string)$neu['link_bis'])) . ' Uhr. ' . $zustellung
                        : 'Der Download-Link für ' . $name . ' wird verlängert. ' . $zustellung, $neu['link_gesendet_am'] !== null ? 'ok' : 'fehler');
                } elseif ($aktion === 'loeschung_stoppen') {
                    $gutschrift = $kuendigungen->stoppen($kid);
                    PlattformAbrechnung::vertragsstart(db(), (int)$kz['organisation_id']); // Vertrag läuft weiter: Fälliges nachholen; wirft nie
                    flash('Die Löschung von ' . $name . ' ist gestoppt: Die Organisation ' . ((int)($kz['vorher_gesperrt'] ?? 0) === 1 ? 'bleibt gesperrt' : 'ist wieder freigeschaltet') . ', der Vertrag läuft weiter; '
                        . 'Export und Download-Link sind gelöscht. Der Administrator und der Betreiber werden per E-Mail benachrichtigt.'
                        . (($wechsel = KuendigungMail::wechselEntfallen($kz)) !== '' ? ' ' . $wechsel : ''));
                    if ($gutschrift !== '') {
                        flash($name . ' – ' . $gutschrift, 'fehler');
                    }
                } else {
                    $kuendigungen->loeschen($kid, (string)($_POST['kennung'] ?? ''), null, array_values(array_filter((array)($_POST['bestaetigt'] ?? []), 'is_string')));
                    flash($name . ' ist mit allen Benutzern, Daten, Dateien und dem Datenexport gelöscht. Die Bestätigungen an den Kunden '
                        . 'und den Betreiber sind verschickt; der Eintrag bleibt ' . Kuendigung::PROTOKOLL_JAHRE . ' Jahre im Löschprotokoll.');
                }
            } catch (EingabeFehler $ex) {
                flash($name . ' – ' . $ex->getMessage(), 'fehler');
            } catch (Throwable $ex) {
                KundeWerden::protokoll('Plattform-Verwaltung: ' . $aktion . ' für Kündigung ' . $kid . ' gescheitert: ' . $ex->getMessage());
                $orgDa = $plattform->organisation((int)$kz['organisation_id']) !== null;
                flash($name . ' – ' . ($aktion === 'loeschung_endgueltig' && !$orgDa
                    ? 'Die Daten sind gelöscht, der Eintrag im Löschprotokoll ist aber noch offen. Bitte „Endgültig löschen“ erneut wählen – das schließt ihn ab, entfernt das ZIP und verschickt die Bestätigungen.'
                    : 'Das ist gescheitert; es wurde nichts geändert, Daten, Dateien und Export sind noch da (Details in daten/fehler.log).'), 'fehler');
            }
        }
    } elseif ($aktion === 'abrechnung_erneut') {
        // Plattform-Abrechnung: eine Zeile per Hand erneut ausführen (dieselbe Rechnung, keine neue Nummer)
        $zid = (int)($_POST['zeile'] ?? 0);
        $vorher = $abrechnung->eintrag($zid);
        if ($vorher === null) {
            flash('Diese Abrechnung gibt es nicht mehr.', 'fehler');
        } else {
            $was = '„' . $vorher['org_name'] . '“, ' . Kuendigung::datumText((string)$vorher['zeitraum_von']) . ' – ' . Kuendigung::datumText((string)$vorher['zeitraum_bis']);
            try {
                if (in_array($vorher['status'], ['versendet', 'entfaellt'], true)) {
                    flash('Die Abrechnung ' . $was . ', ist ' . ($vorher['status'] === 'versendet' ? 'bereits versendet' : 'entfallen (0,00 €)') . ' – es wurde nichts geändert.');
                } elseif (($ok = $abrechnung->ausfuehren($zid, true)) === null) {
                    flash('Die Gutschrift ' . $was . ', ist entfernt: Die Kündigung ist zurückgenommen bzw. die Löschung gestoppt; es wurde nichts verschickt.');
                } elseif ($ok) {
                    flash('Die Abrechnung ' . $was . ', ist erstellt und versendet.');
                } else {
                    flash($was . ' – erneut gescheitert: ' . ($abrechnung->eintrag($zid)['fehlermeldung'] ?? 'unbekannter Fehler'), 'fehler');
                }
            } catch (EingabeFehler $ex) {
                flash($was . ' – ' . $ex->getMessage(), 'fehler');
            } catch (Throwable $ex) {
                KundeWerden::protokoll('Plattform-Verwaltung: Abrechnung ' . $zid . ' erneut versuchen gescheitert: ' . $ex->getMessage());
                flash($was . ' – Das ist gescheitert (Details in daten/fehler.log).', 'fehler');
            }
        }
    } elseif ($aktion === 'abrechnung_ein' || $aktion === 'abrechnung_aus') {
        try {
            if ($aktion === 'abrechnung_ein') {
                $abrechnung->einschalten();
                flash('Die automatische Abrechnung ist ab heute eingeschaltet. Rechnungen entstehen beim Freischalten und beim täglichen Lauf.');
            } else {
                $abrechnung->ausschalten();
                flash('Die automatische Abrechnung ist wieder ausgeschaltet.');
            }
        } catch (EingabeFehler $ex) {
            flash($ex->getMessage(), 'fehler');
        }
    } elseif ($aktion === 'abrechnung_alle') {
        // Alle Zeilen mit Fehler je einmal erneut ausführen (z. B. nachdem die Angaben der Betreiber-Organisation ergänzt sind)
        @set_time_limit(300);
        try {
            $erg = $abrechnung->alleErneut();
            if ($erg['versendet'] + $erg['fehler'] === 0) {
                flash('Es gibt keine Abrechnung mit Fehler.');
            } else {
                flash('Erneut versucht: ' . $erg['versendet'] . ' erstellt und versendet, ' . $erg['fehler'] . ' weiterhin mit Fehler.', $erg['fehler'] > 0 ? 'fehler' : 'ok');
            }
        } catch (EingabeFehler $ex) {
            flash($ex->getMessage(), 'fehler');
        } catch (Throwable $ex) {
            KundeWerden::protokoll('Plattform-Verwaltung: Alle Abrechnungen erneut versuchen gescheitert: ' . $ex->getMessage());
            flash('Das erneute Ausführen ist gescheitert (Details in daten/fehler.log).', 'fehler');
        }
    } elseif ($aktion === 'preise') {
        // Preisliste der Apps (monatlich netto, gilt für alle Organisationen und die Registrierung)
        try {
            Apps::preiseSpeichern(db(), (array)($_POST['preis'] ?? []));
            flash('Die Preise der Pakete sind gespeichert. Sie gelten ab sofort für neue Registrierungen und die Kostenangaben in den E-Mails.');
        } catch (EingabeFehler $ex) {
            flash($ex->getMessage(), 'fehler');
        }
    } elseif ($aktion === 'passwort') {
        try {
            $plattform->adminPasswortAendern((int)$admin['id'], (string)($_POST['alt'] ?? ''), (string)($_POST['neu'] ?? ''), (string)($_POST['neu2'] ?? ''));
            flash('Dein Passwort ist geändert.');
        } catch (EingabeFehler $ex) {
            $passwortFehler = $ex->getMessage();
        }
    }
    if ($passwortFehler === '' && $erfassung === null) {
        umleiten('plattform/index.php', $zurueck);
    }
}

$filter = (string)($_GET['status'] ?? '');
if (!isset(Plattform::STATUS[$filter])) {
    $filter = '';
}
$anzahl = $plattform->zaehlen();
$alle = $plattform->organisationen();
$preise = Apps::preise(db());
$liste = $filter === '' ? $alle : array_values(array_filter($alle, fn($o) => $o['freigabe_status'] === $filter));
$reiter = ['' => ['Alle', array_sum($anzahl)]];
foreach (Plattform::STATUS as $k => $t) {
    $reiter[$k] = [$t, $anzahl[$k]];
}
$badge = ['wartend' => 'badge-warn', 'freigegeben' => 'badge-plus', 'gesperrt' => 'badge-minus', 'beendet' => 'badge-minus'];
$statusText = Plattform::STATUS;
$anstehende = $kuendigungen->anstehende();
$protokoll = $kuendigungen->protokoll();
$sofortProtokoll = (new Loeschprotokoll(db()))->liste();
$protokollStatus = ['gekuendigt' => ['gekündigt', ''], 'beendet' => ['beendet', 'badge-warn'], 'geloescht' => ['gelöscht', 'badge-minus'], 'zurueckgenommen' => ['zurückgenommen', 'badge-plus']];
$downloadsVon = static function (array $k): array {
    $d = json_decode((string)$k['downloads'], true);
    return is_array($d) ? $d : [];
};
$zeit = static fn(?string $t): string => $t ? date('d.m.Y, H:i', strtotime($t)) . ' Uhr' : '–';
// Plattform-Abrechnung: Hinweise (nicht eingeschaltet, fehlende Voraussetzungen) und Liste (Fehler zuerst, höchstens 100)
$abrechnungHinweise = $abrechnung->aktiv() ? [] : ['Die automatische Abrechnung ist nicht eingeschaltet.'];
$abrechnungHinweise = array_merge($abrechnungHinweise, $abrechnung->voraussetzungen());
$abrechnungen = $abrechnung->liste();
$abrechnungFehler = $abrechnung->anzahlFehler();
$abrechnungArt = ['monat' => 'Monat', 'jahr' => 'Jahr', 'zusatz' => 'Zusatzbuchung', 'gutschrift' => 'Gutschrift'];
$abrechnungStatus = ['offen' => ['offen', ''], 'erstellt' => ['erstellt, nicht versendet', 'badge-warn'], 'versendet' => ['versendet', 'badge-plus'],
    'fehler' => ['Fehler', 'badge-minus'], 'entfaellt' => ['entfällt', '']];
$zahlBadge = ['ueberfaellig' => 'badge-minus', 'offen' => 'badge-warn', 'auszuzahlen' => 'badge-warn', 'bezahlt' => 'badge-plus', 'ausgezahlt' => 'badge-plus', 'verrechnet' => 'badge-plus'];

eingangKopf('Plattform-Verwaltung', 'hanse', 'bg-papier', suiteCss());
?>
<?= plattformKopfzeile($admin) ?>

<main class="mx-auto max-w-6xl px-4 pb-20 pt-8 sm:px-6">
  <p class="text-xs font-semibold uppercase tracking-[0.18em] text-[#085ec6]">Betreiber</p>
  <h1 class="mt-2 text-[1.9rem] font-bold leading-tight tracking-tight">Organisationen verwalten</h1>
  <p class="mt-2 text-justify text-[15px] leading-relaxed text-leise hyphens-auto">Neue Organisationen freigeben oder sperren (sofort löschbar sind nur Registrierungen, abgelaufene Testkonten und Konten ohne Pakete; Vertragskunden werden über die Kündigung gelöscht) und festlegen, welche Pakete jede Organisation gebucht hat. Der Administrator der Organisation bekommt bei jeder Änderung eine E-Mail. Fachdaten der Organisationen sind hier nicht sichtbar; „Daten exportieren“ liefert sie vollständig als ZIP zur Übergabe an die Organisation. Nach einer Kündigung erscheinen beendete Verträge unter „Anstehende Löschungen“; das Löschprotokoll steht unten.</p>

  <?php foreach (flashHolen() as $f): ?>
    <div class="hinweis <?= ($f['art'] ?? 'ok') === 'fehler' ? 'hinweis-fehler' : 'hinweis-ok' ?> mt-6" role="<?= ($f['art'] ?? 'ok') === 'fehler' ? 'alert' : 'status' ?>"><?= e($f['text']) ?></div>
  <?php endforeach; ?>

  <?php if ($abrechnungHinweise !== []): ?>
    <div class="hinweis hinweis-fehler mt-6" role="status">
      <?php foreach ($abrechnungHinweise as $i => $satz): ?><?= $i > 0 ? '<br>' : '' ?><?= e($satz) ?><?php endforeach; ?>
      <a class="underline" href="#abrechnung">Zur Abrechnung</a>
    </div>
  <?php endif; ?>

  <?php if ($anstehende !== []): $ueberfaellig = count(array_filter($anstehende, fn($a) => $a['ueberfaellig'])); ?>
    <section class="karte mt-8<?= $ueberfaellig > 0 ? ' border-minus/30' : '' ?>" id="loeschungen" aria-labelledby="loeschungen-titel">
      <div class="karte-kopf">
        <h2 id="loeschungen-titel" class="karte-titel">Anstehende Löschungen <span class="font-normal text-leise">· <?= count($anstehende) ?> beendete<?= count($anstehende) === 1 ? 'r Vertrag' : ' Verträge' ?><?= $ueberfaellig > 0 ? ', ' . $ueberfaellig . ' überfällig' : '' ?></span></h2>
        <span class="text-xs text-leise">löschbar ab <?= Kuendigung::LOESCH_TAGE ?> Tagen nach Vertragsende und Ablauf des Links</span>
      </div>
      <?php foreach ($anstehende as $a):
          $aid = (int)$a['id'];
          $linkBis = $a['link_bis'] !== null ? date('d.m.Y, H:i', strtotime((string)$a['link_bis'])) . ' Uhr' : '–';
          $dl = $downloadsVon($a); ?>
        <div class="border-t border-linie px-5 py-4" id="loeschung-<?= $aid ?>">
          <div class="flex flex-wrap items-center gap-2">
            <h3 class="font-semibold text-tinte"><?= e($a['org_name']) ?></h3>
            <span class="badge font-mono" title="Organisations-ID"><?= e((string)$a['kennung']) ?></span>
            <?php if ($a['ueberfaellig']): ?>
              <span class="badge badge-minus">überfällig</span>
            <?php elseif ($a['export_datei'] === null): ?>
              <span class="badge badge-minus">Export fehlt</span>
            <?php else: ?>
              <span class="badge badge-warn">löschbar frühestens <?= e(Kuendigung::datumText($a['loesch_ab'])) ?></span>
            <?php endif; ?>
          </div>
          <dl class="mt-3 grid gap-x-6 gap-y-1.5 text-sm sm:grid-cols-2">
            <div class="flex gap-2"><dt class="w-32 shrink-0 text-leise">Vertragsende</dt><dd><?= e(Kuendigung::datumText($a['vertragsende'])) ?></dd></div>
            <div class="flex gap-2"><dt class="w-32 shrink-0 text-leise">Export</dt><dd class="min-w-0 break-words"><?= $a['export_datei'] !== null
                ? e(date('d.m.Y, H:i', strtotime((string)$a['export_am'])) . ' Uhr, geprüft')
                : '<span class="text-minus">' . e((string)($a['export_fehler'] ?? 'noch nicht erzeugt')) . '</span>' ?></dd></div>
            <div class="flex gap-2"><dt class="w-32 shrink-0 text-leise">Download-Link</dt><dd class="min-w-0 break-words"><?= $a['export_datei'] === null ? '–'
                : ($a['link_gesendet_am'] === null ? '<span class="text-minus">nie zugestellt</span> <span class="text-leise">· der tägliche Lauf versucht es weiter</span>'
                    : e((strtotime((string)$a['link_bis']) < time() ? 'abgelaufen am ' : 'gültig bis ') . $linkBis)
                      . ($a['link_verlaengert_am'] !== null ? ' <span class="text-minus">· Verlängerung noch nicht zugestellt</span> <span class="text-leise">· der tägliche Lauf versucht es weiter</span>' : '')) ?></dd></div>
            <div class="flex gap-2"><dt class="w-32 shrink-0 text-leise">Downloads</dt><dd><?= $dl === [] ? 'keine' : count($dl) . ' · zuletzt ' . e(date('d.m.Y, H:i', strtotime((string)end($dl))) . ' Uhr') ?></dd></div>
            <?php if (str_starts_with((string)$a['export_fehler'], Kuendigung::FEHLENDE_DATEIEN)): ?>
              <div class="flex gap-2 sm:col-span-2"><dt class="w-32 shrink-0 text-leise">Fehlende Dateien</dt><dd class="min-w-0 break-words text-minus"><?= e(substr((string)$a['export_fehler'], strlen(Kuendigung::FEHLENDE_DATEIEN))) ?></dd></div>
            <?php endif; ?>
            <?php if ($a['grund'] !== null): ?>
              <div class="flex gap-2 sm:col-span-2"><dt class="w-32 shrink-0 text-leise">Noch nicht löschbar</dt><dd class="min-w-0 break-words"><?= e($a['grund']) ?></dd></div>
            <?php endif; ?>
          </dl>
          <div class="mt-3 flex flex-wrap items-start gap-2">
            <?php if ($a['export_datei'] !== null && $a['link_hash'] !== null): ?>
              <form method="post" action="#loeschung-<?= $aid ?>">
                <?= csrfFeld() ?><input type="hidden" name="kuendigung" value="<?= $aid ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
                <button type="submit" name="aktion" value="loeschung_verlaengern" class="btn btn-rand btn-klein" data-bestaetigen="Download-Link für „<?= e($a['org_name']) ?>“ um <?= Kuendigung::LINK_TAGE ?> Tage ab heute verlängern? Die Administratoren bekommen ihn erneut per E-Mail.">Link verlängern (<?= Kuendigung::LINK_TAGE ?> Tage)</button>
              </form>
            <?php endif; ?>
            <form method="post" action="#loeschung-<?= $aid ?>">
              <?= csrfFeld() ?><input type="hidden" name="kuendigung" value="<?= $aid ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
              <?php $bleibtGesperrt = (int)$a['vorher_gesperrt'] === 1; ?>
              <button type="submit" name="aktion" value="loeschung_stoppen" class="btn btn-rand btn-klein" data-bestaetigen="Löschung von „<?= e($a['org_name']) ?>“ stoppen<?= $bleibtGesperrt ? '? Die Organisation bleibt gesperrt.' : ' und die Organisation wieder freischalten?' ?> Der Vertrag läuft dann weiter, Export und Download-Link werden gelöscht; der Administrator bekommt eine E-Mail."><?= $bleibtGesperrt ? 'Löschung stoppen (bleibt gesperrt)' : 'Löschung stoppen und wieder freischalten' ?></button>
            </form>
            <?php if ($a['grund'] === null): ?>
              <details class="w-full" data-bleibt>
                <summary class="btn btn-gefahr btn-klein list-none">Endgültig löschen …</summary>
                <form method="post" action="#loeschungen" class="mt-2 max-w-md rounded-lg border border-minus/30 bg-minus/5 p-3">
                  <?= csrfFeld() ?><input type="hidden" name="kuendigung" value="<?= $aid ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
                  <p class="text-xs leading-relaxed text-tinte">Löscht die Organisation mit allen Benutzern, Daten und Dateien und den Datenexport <strong>endgültig</strong>. Der Kunde und der Betreiber bekommen eine Bestätigung; der Eintrag bleibt <?= Kuendigung::PROTOKOLL_JAHRE ?> Jahre im Löschprotokoll.</p>
                  <?php foreach ($a['bestaetigungen'] as $bSchluessel => $bText): ?>
                    <label class="mt-2 flex cursor-pointer items-start gap-2 text-xs text-tinte">
                      <input type="checkbox" class="mt-0.5 size-4 shrink-0 accent-akzent" name="bestaetigt[]" value="<?= e($bSchluessel) ?>" required>
                      <span><?= e($bText) ?></span>
                    </label>
                  <?php endforeach; ?>
                  <label class="label mt-2" for="kennung-<?= $aid ?>">Zur Bestätigung die Organisations-ID <span class="font-mono"><?= e((string)$a['kennung']) ?></span> eingeben</label>
                  <input class="input font-mono" id="kennung-<?= $aid ?>" name="kennung" autocomplete="off" spellcheck="false" required>
                  <button type="submit" name="aktion" value="loeschung_endgueltig" class="btn btn-gefahr mt-2 w-full" data-bestaetigen="„<?= e($a['org_name']) ?>“ endgültig löschen? Das lässt sich nicht rückgängig machen.">Endgültig löschen</button>
                </form>
              </details>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>

  <section class="karte mt-8<?= $abrechnungFehler > 0 ? ' border-minus/30' : '' ?>" id="abrechnung" aria-labelledby="abrechnung-titel">
    <div class="karte-kopf">
      <h2 id="abrechnung-titel" class="karte-titel">Abrechnung <span class="font-normal text-leise">· <?= $abrechnungFehler > 0 ? $abrechnungFehler . ' mit Fehler' : 'Rechnungen und Gutschriften an die Organisationen' ?></span></h2>
      <?php if ($abrechnungFehler > 0): ?>
        <form method="post" action="#abrechnung">
          <?= csrfFeld() ?><input type="hidden" name="filter" value="<?= e($filter) ?>">
          <button type="submit" name="aktion" value="abrechnung_alle" class="btn btn-rand btn-klein" data-bestaetigen="Alle <?= $abrechnungFehler ?> Abrechnungen mit Fehler erneut versuchen? Gelingt es, werden die Rechnungen bzw. Gutschriften sofort per E-Mail verschickt.">Alle erneut versuchen</button>
        </form>
      <?php else: ?>
        <span class="text-xs text-leise">neueste zuerst, höchstens 100 · 0-€-Zeiträume ausgeblendet</span>
      <?php endif; ?>
    </div>
    <form method="post" action="#abrechnung" class="karte-inhalt flex flex-wrap items-center justify-between gap-3">
      <?= csrfFeld() ?><input type="hidden" name="filter" value="<?= e($filter) ?>">
      <?php if ($abrechnung->aktiv()): ?>
        <p class="text-sm"><span class="badge badge-plus">eingeschaltet</span> Abgerechnet wird seit dem <?= e(Kuendigung::datumText($abrechnung->start())) ?><?= PlattformAbrechnung::startAusConfig() !== '' ? ' (festgelegt in der config.php)' : '' ?>.</p>
        <?php if ($abrechnung->ausschaltbar()): ?>
          <button type="submit" name="aktion" value="abrechnung_aus" class="btn btn-rand btn-klein" data-bestaetigen="Automatische Abrechnung wieder ausschalten?">Wieder ausschalten</button>
        <?php endif; ?>
      <?php elseif (($fehlt = $abrechnung->voraussetzungen()) !== []): ?>
        <p class="text-sm text-leise">Einschalten geht erst, wenn die Angaben der Betreiber-Organisation vollständig sind: <?= e(implode(' ', $fehlt)) ?></p>
      <?php else: ?>
        <p class="max-w-2xl text-sm text-leise">Am Tag des Uploads einschalten: Wer sich zwischen Upload und Einschalten registriert, zahlt den ersten Zeitraum nicht. Vorher alle wartenden Registrierungen freigeben oder ablehnen und den täglichen Cron (<code>bin/plattform-abrechnung.php</code>) einrichten.</p>
        <button type="submit" name="aktion" value="abrechnung_ein" class="btn btn-primaer btn-klein" data-bestaetigen="Automatische Abrechnung ab heute einschalten? Ab jetzt werden Rechnungen an die Organisationen erstellt und per E-Mail verschickt. Sobald eine Abrechnung entstanden ist, lässt sie sich nicht mehr ausschalten.">Abrechnung ab heute einschalten</button>
      <?php endif; ?>
    </form>
    <?php if ($abrechnungen === []): ?>
      <p class="karte-inhalt border-t border-linie text-sm text-leise">Noch keine Abrechnungen.</p>
    <?php else: ?>
      <div class="overflow-x-auto">
        <table class="tabelle min-w-[820px]">
          <thead><tr><th>Organisation</th><th>Art</th><th>Zeitraum</th><th class="text-right">Brutto</th><th>Lauf</th><th>Rechnung</th><th>Fehler</th></tr></thead>
          <tbody>
            <?php foreach ($abrechnungen as $z): [$lText, $lBadge] = $abrechnungStatus[$z['status']] ?? [$z['status'], '']; ?>
              <tr class="align-top" id="abrechnung-<?= (int)$z['id'] ?>">
                <td><span class="font-medium text-tinte"><?= e($z['org_name']) ?></span><br><span class="font-mono text-xs text-leise"><?= e((string)$z['org_kennung']) ?></span></td>
                <td><?= e($abrechnungArt[$z['art']] ?? $z['art']) ?></td>
                <td class="whitespace-nowrap text-xs"><?= e(Kuendigung::datumText((string)$z['zeitraum_von'])) ?> –<br><?= e(Kuendigung::datumText((string)$z['zeitraum_bis'])) ?></td>
                <td class="whitespace-nowrap text-right tabular-nums"><?= $z['brutto'] !== null ? e(Apps::preisText((int)$z['brutto']))
                    : '<span class="text-xs text-leise">' . e(Apps::preisText(((int)$z['netto_cent']) * ($z['art'] === 'gutschrift' ? -1 : 1))) . ' netto</span>' ?></td>
                <td><span class="badge <?= $lBadge ?>"><?= e($lText) ?></span><?php if ((int)$z['versuche'] > 0): ?><br><span class="text-xs text-leise"><?= (int)$z['versuche'] ?> <?= (int)$z['versuche'] === 1 ? 'Versuch' : 'Versuche' ?></span><?php endif; ?></td>
                <td class="whitespace-nowrap"><?php if ($z['nummer'] !== null): ?><span class="font-mono text-xs"><?= e((string)$z['nummer']) ?></span><br><span class="badge <?= $zahlBadge[$z['zahlstatus']] ?? '' ?> mt-1"><?= e(PlattformAbrechnung::ZAHLSTATUS[$z['zahlstatus']] ?? $z['zahlstatus']) ?></span><?php else: ?>–<?php endif; ?></td>
                <td class="max-w-xs break-words text-xs">
                  <?php if ((string)$z['fehlermeldung'] !== ''): ?><span class="text-minus"><?= e((string)$z['fehlermeldung']) ?></span><?php endif; ?>
                  <?php if ($z['status'] === 'fehler'): ?>
                    <form method="post" action="#abrechnung" class="mt-2">
                      <?= csrfFeld() ?><input type="hidden" name="zeile" value="<?= (int)$z['id'] ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
                      <button type="submit" name="aktion" value="abrechnung_erneut" class="btn btn-rand btn-klein">Erneut versuchen</button>
                    </form>
                  <?php elseif ((string)$z['fehlermeldung'] === ''): ?>–<?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <?php $preislisteLeer = array_sum($preise) === 0; ?>
  <details class="karte mt-8<?= $preislisteLeer ? ' border-warn/60' : '' ?>" data-bleibt<?= $preislisteLeer ? ' open' : '' ?>>
    <summary class="karte-kopf cursor-pointer list-none">
      <span class="karte-titel">Preise der Pakete <span class="font-normal text-leise">· gilt für die Registrierung</span></span>
      <span class="text-xs text-leise">monatlich, netto zzgl. <?= Apps::UST_SATZ ?> % USt · KI-Assistent immer enthalten</span>
    </summary>
    <form method="post" class="karte-inhalt">
      <?= csrfFeld() ?><input type="hidden" name="filter" value="<?= e($filter) ?>">
      <?php if ($preislisteLeer): ?><div class="hinweis hinweis-fehler mb-4" role="status">Die Preisliste ist noch leer: Bei einer Neuregistrierung kosten alle Pakete 0,00 €. Bitte hier die Monatspreise eintragen und speichern. Eigene Preise einzelner Organisationen (Preisfelder unter „Gebuchte Pakete“) gelten nicht für die Registrierung.</div><?php endif; ?>
      <p class="text-sm text-leise">Gilt für alle Organisationen ohne eigenen Preis. Die Registrierung zeigt diese Preise bei der Auswahl der Pakete; die Gesamtkosten stehen in den E-Mails an dich und an die Organisation. Leer = 0,00 €.</p>
      <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <?php foreach (Apps::preisPositionen() as $ps => $psName): $paketSchluessel = str_starts_with($ps, 'paket_') ? substr($ps, 6) : null; ?>
          <div>
            <label class="label" for="preis-<?= e($ps) ?>"><?= e($psName) ?></label>
            <div class="relative">
              <input class="input pr-8 text-right tabular-nums" id="preis-<?= e($ps) ?>" name="preis[<?= e($ps) ?>]" inputmode="decimal" autocomplete="off"
                     value="<?= e(Geld::format($preise[$ps])) ?>" placeholder="0,00" maxlength="12">
              <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-sm text-leise" aria-hidden="true">€</span>
            </div>
            <p class="hilfe mt-1"><?= $paketSchluessel !== null ? e(implode(', ', Apps::namen(Apps::PAKETE[$paketSchluessel][2]))) . (in_array($paketSchluessel, Apps::ALLEIN, true) ? ' · abschließend' : '') : 'nur zusammen mit dem Paket buchbar' ?></p>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="mt-4 flex justify-end"><button type="submit" name="aktion" value="preise" class="btn btn-primaer btn-klein">Preise speichern</button></div>
    </form>
  </details>

  <nav class="mt-8 flex flex-wrap gap-2" aria-label="Nach Status filtern">
    <?php foreach ($reiter as $schluessel => [$text, $n]): $aktiv = $schluessel === $filter; ?>
      <a href="<?= e(url('plattform/index.php', $schluessel === '' ? [] : ['status' => $schluessel])) ?>"
         class="inline-flex h-9 items-center gap-2 rounded-full border px-4 text-sm font-medium no-underline <?= $aktiv ? 'border-primaer bg-primaer text-primaer-text' : 'border-linie bg-flaeche text-tinte hover:border-akzent/60' ?>"<?= $aktiv ? ' aria-current="page"' : '' ?>>
        <?= e($text) ?>
        <span class="rounded-full px-1.5 text-xs <?= $aktiv ? 'bg-white/20' : ($schluessel === 'wartend' && $n > 0 ? 'bg-warn/15 text-warn' : 'bg-papier text-leise') ?>"><?= (int)$n ?></span>
      </a>
    <?php endforeach; ?>
  </nav>

  <?php if ($liste === []): ?>
    <div class="karte mt-6 px-5 py-10 text-center text-sm text-leise">Keine Organisationen<?= $filter !== '' ? ' mit diesem Status' : '' ?>.</div>
  <?php endif; ?>

  <div class="mt-6 grid gap-4">
    <?php foreach ($liste as $o):
        $st = (string)$o['freigabe_status'];
        $ort = trim($o['plz'] . ' ' . $o['ort']);
        $kdg = $kuendigungen->laufende((int)$o['id']); ?>
      <article class="karte overflow-hidden" aria-labelledby="org-<?= (int)$o['id'] ?>">
        <div class="flex flex-col gap-4 p-5 lg:flex-row lg:items-start">
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
              <h2 id="org-<?= (int)$o['id'] ?>" class="font-kopf text-lg font-semibold text-tinte"><?= e($o['name']) ?><?= $o['rechtsform'] !== '' ? ' <span class="font-normal text-leise">(' . e($o['rechtsform']) . ')</span>' : '' ?></h2>
              <span class="badge <?= $badge[$st] ?? '' ?>"><?= e($statusText[$st] ?? $st) ?></span>
              <?php if ($kdg !== null): ?>
                <span class="badge badge-warn">gekündigt zum <?= e(Kuendigung::datumText($kdg['vertragsende'])) ?></span>
              <?php endif; ?>
              <span class="badge font-mono" title="Organisations-ID"><?= e((string)$o['kennung']) ?></span>
              <?php if (!Apps::imTestmodus($o)): ?>
                <span class="badge" title="Zahlungsweise"><?= ($o['zahlungsweise'] ?? 'monatlich') === 'jaehrlich' ? 'jährliche Zahlung' : 'monatliche Zahlung' ?></span>
              <?php endif; ?>
              <?php if (Apps::imTestmodus($o)): ?>
                <span class="badge <?= Apps::testAbgelaufen($o) ? 'badge-minus' : 'badge-warn' ?>"><?= Apps::testBis($o) === null ? 'Testzeitraum (startet mit der Freigabe)' : (Apps::testAbgelaufen($o) ? 'Testzeitraum abgelaufen am ' . e(Apps::testBisText($o)) : 'Testzeitraum bis ' . e(Apps::testBisText($o))) ?></span>
              <?php endif; ?>
            </div>
            <dl class="mt-3 grid gap-x-6 gap-y-1.5 text-sm sm:grid-cols-2">
              <div class="flex gap-2"><dt class="w-32 shrink-0 text-leise">Administrator</dt><dd class="min-w-0 break-words"><?= $o['admin']['name'] !== '' ? e($o['admin']['name']) . ' <span class="text-leise">· ' . e($o['admin']['benutzername']) . '</span>' : '–' ?></dd></div>
              <div class="flex gap-2"><dt class="w-32 shrink-0 text-leise">E-Mail</dt><dd class="min-w-0 break-all"><?= $o['admin']['email'] !== '' ? '<a class="text-akzent-lesbar underline" href="mailto:' . e($o['admin']['email']) . '">' . e($o['admin']['email']) . '</a>' : '–' ?></dd></div>
              <div class="flex gap-2"><dt class="w-32 shrink-0 text-leise">Ort</dt><dd class="min-w-0"><?= e($ort !== '' ? $ort : '–') ?><?= $o['branche'] !== '' ? ' <span class="text-leise">· ' . e($o['branche']) . '</span>' : '' ?></dd></div>
              <div class="flex gap-2"><dt class="w-32 shrink-0 text-leise">Benutzer</dt><dd><?= (int)$o['benutzer_aktiv'] ?> aktiv von höchstens <?= (int)$o['max_benutzer'] ?><?= (int)$o['benutzer_anzahl'] > (int)$o['benutzer_aktiv'] ? ' <span class="text-leise">· ' . ((int)$o['benutzer_anzahl'] - (int)$o['benutzer_aktiv']) . ' inaktiv</span>' : '' ?></dd></div>
              <div class="flex gap-2"><dt class="w-32 shrink-0 text-leise">Registriert</dt><dd><?= e($zeit($o['erstellt_am'])) ?></dd></div>
              <div class="flex gap-2"><dt class="w-32 shrink-0 text-leise">Zuletzt aktiv</dt><dd><?= e($zeit($o['letzte_anmeldung'])) ?></dd></div>
            </dl>
          </div>

          <div class="flex shrink-0 flex-wrap items-start gap-2 lg:w-64 lg:flex-col lg:items-stretch">
            <?php if ($st === 'beendet'): // kein „Sperre aufheben“: der Vertrag ist beendet ?>
            <?php elseif ($st !== 'freigegeben'): ?>
              <form method="post">
                <?= csrfFeld() ?><input type="hidden" name="org" value="<?= (int)$o['id'] ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
                <button type="submit" name="aktion" value="freigeben" class="btn btn-akzent w-full"><?= $st === 'wartend' ? 'Freigeben' : 'Sperre aufheben' ?></button>
              </form>
            <?php else: ?>
              <form method="post">
                <?= csrfFeld() ?><input type="hidden" name="org" value="<?= (int)$o['id'] ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
                <button type="submit" name="aktion" value="sperren" class="btn btn-rand w-full" data-bestaetigen="„<?= e($o['name']) ?>“ sperren? Niemand aus der Organisation kann sich dann anmelden; die Daten bleiben erhalten.">Sperren</button>
              </form>
            <?php endif; ?>
            <form method="post">
              <?= csrfFeld() ?><input type="hidden" name="org" value="<?= (int)$o['id'] ?>">
              <button type="submit" name="aktion" value="exportieren" class="btn btn-rand w-full" title="SQL- und CSV-Dateien aller Tabellen, Rechnungs-PDFs und hochgeladene Dateien als ZIP">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 4v11"/><path d="m7 10 5 5 5-5"/><path d="M5 20h14"/></svg>
                Daten exportieren (ZIP)
              </button>
            </form>
            <form method="post" class="flex items-end gap-2 lg:w-full">
              <?= csrfFeld() ?><input type="hidden" name="org" value="<?= (int)$o['id'] ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
              <div class="min-w-0 flex-1">
                <label class="label" for="maxb-<?= (int)$o['id'] ?>">Höchstzahl Benutzer</label>
                <input class="input" id="maxb-<?= (int)$o['id'] ?>" name="max_benutzer" type="number" min="1" max="<?= Benutzer::GRENZE_MAX ?>" step="1" required value="<?= (int)$o['max_benutzer'] ?>" title="Aktive Benutzer, die die Organisation höchstens haben darf (Standard <?= Benutzer::STANDARD_MAX ?>)">
              </div>
              <button type="submit" name="aktion" value="max_benutzer" class="btn btn-rand">Speichern</button>
            </form>
            <?php ['art' => $loeschArt, 'grund' => $loeschGrund] = Plattform::sofortLoeschbar($o, $kdg); ?>
            <?php if ($loeschArt !== null): ?>
              <details class="group lg:w-full">
                <summary class="btn btn-gefahr w-full list-none">Löschen …</summary>
                <form method="post" class="mt-2 rounded-lg border border-minus/30 bg-minus/5 p-3">
                  <?= csrfFeld() ?><input type="hidden" name="org" value="<?= (int)$o['id'] ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
                  <p class="text-xs leading-relaxed text-tinte">Löscht die Organisation mit allen Benutzern, Buchungen, Rechnungen und Projekten <strong>endgültig</strong>. <?= $loeschArt === 'registrierung'
                      ? 'Die Registrierung ist noch nicht freigegeben; sie erscheint nicht im Löschprotokoll.'
                      : 'Es gibt keine Datenübergabe. Kunde und Betreiber bekommen eine E-Mail, der Eintrag bleibt ' . Kuendigung::PROTOKOLL_JAHRE . ' Jahre im Löschprotokoll.' ?></p>
                  <label class="label mt-2" for="best-<?= (int)$o['id'] ?>">Zur Bestätigung LÖSCHEN eingeben</label>
                  <input class="input" id="best-<?= (int)$o['id'] ?>" name="bestaetigung" autocomplete="off" spellcheck="false" required pattern="LÖSCHEN">
                  <button type="submit" name="aktion" value="loeschen" class="btn btn-gefahr mt-2 w-full" data-bestaetigen="„<?= e($o['name']) ?>“ endgültig löschen? Das lässt sich nicht rückgängig machen.">Endgültig löschen</button>
                </form>
              </details>
            <?php else: ?>
              <p class="text-xs leading-relaxed text-leise lg:w-full" role="note"><?= e((string)$loeschGrund) ?>
                <?php if ($kdg !== null): ?><a class="text-akzent-lesbar underline" href="<?= $kdg['status'] === 'beendet' ? '#loeschung-' . (int)$kdg['id'] : '#kuendigung-' . (int)$o['id'] ?>">Zur Kündigung</a><?php endif; ?></p>
            <?php endif; ?>
          </div>
        </div>
        <?php $freigeschaltet = Apps::freigeschaltet($o); $oPakete = Apps::pakete($o['paket'] ?? null); $oZusatz = Apps::gebuchterZusatz($o);
              $eigene = Apps::orgPreise($o); $kosten = Apps::kosten(Apps::preiseFuer($preise, $o), $oPakete, $oZusatz);
              // Vorauswahl = geplanter Stand samt Vormerkungen (sonst nähme Speichern eine vorgemerkte Abbestellung zurück)
              $oGeplant = PaketWechsel::geplant($o); $gPakete = Apps::pakete($oGeplant['paket'] ?? null); $gZusatz = Apps::gebuchterZusatz($oGeplant); ?>
        <form method="post" class="border-t border-linie bg-papier/50 px-5 py-4" aria-labelledby="apps-<?= (int)$o['id'] ?>">
          <?= csrfFeld() ?><input type="hidden" name="org" value="<?= (int)$o['id'] ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
          <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h3 id="apps-<?= (int)$o['id'] ?>" class="text-sm font-semibold text-tinte">Gebuchte Pakete <span class="font-normal text-leise">· <?= $oPakete === [] ? 'keine' : e(Apps::paketNamen($oPakete)) ?> · <?= count($freigeschaltet) ?> Apps · <?= e(Apps::preisText($kosten['netto'])) ?> / Monat netto</span></h3>
            <p class="text-xs text-leise">Übersicht, Einstellungen, KI-Assistent, Taschenrechner und Notizblock sind immer verfügbar. Die Vereinsverwaltung ist abschließend. Preis leer = Preisliste.</p>
          </div>
          <?php if (!empty($o['pakete_ab']) || !empty($o['zahlungsweise_ab'])): ?>
            <p class="mt-2 rounded-md border border-warn/40 bg-warn/10 px-3 py-2 text-xs text-tinte" role="note">Vorgemerkt:
              <?= !empty($o['pakete_ab']) ? 'ab ' . e(Kuendigung::datumText((string)$o['pakete_ab'])) . ' gebucht: ' . e(Apps::paketNamen($gPakete) . ($gZusatz !== [] ? ' + ' . implode(', ', Apps::namen($gZusatz)) : '')) . '. ' : '' ?>
              <?= !empty($o['zahlungsweise_ab']) ? e(Apps::ZAHLUNGSWEISEN[Apps::zahlungsweise($o['zahlungsweise_neu'] ?? null)]) . ' ab ' . e(Kuendigung::datumText((string)$o['zahlungsweise_ab'])) . '. ' : '' ?>
              Angehakt ist der geplante Stand; neu Angehaktes gilt sofort, Abgewähltes zum Ende des Zeitraums.</p>
          <?php endif; ?>
          <?php if (Apps::imTestmodus($o)): ?>
            <p class="mt-2 rounded-md border border-warn/40 bg-warn/10 px-3 py-2 text-xs text-tinte">Im kostenlosen Testzeitraum sind <?= e(Apps::testUmfang($oPakete)) ?> freigeschaltet<?= Apps::testAbgelaufen($o) ? ' – er ist abgelaufen, die Apps sind gesperrt' : '' ?>. „Pakete und Preise speichern“ beendet den Testzeitraum und schaltet nur die angehakten Pakete frei.</p>
          <?php endif; ?>
          <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
            <?php foreach (Apps::preisPositionen() as $ps => $psName):
                $paketSchluessel = str_starts_with($ps, 'paket_') ? substr($ps, 6) : null;
                $fid = 'paket-' . (int)$o['id'] . '-' . $ps;
                $angehakt = $paketSchluessel !== null ? in_array($paketSchluessel, $gPakete, true) : in_array($ps, $gZusatz, true); ?>
              <div class="app-wahl flex items-start gap-2.5 rounded-lg border border-linie bg-flaeche px-3 py-2.5 text-sm hover:border-akzent/60 has-[:checked]:border-akzent/70">
                <input type="checkbox" class="mt-0.5 size-4 shrink-0 cursor-pointer accent-akzent" id="<?= e($fid) ?>"
                       name="<?= $paketSchluessel !== null ? 'pakete[]' : 'zusatz[]' ?>" value="<?= e($paketSchluessel ?? $ps) ?>"<?= $angehakt ? ' checked' : '' ?>>
                <div class="min-w-0 flex-1">
                  <label for="<?= e($fid) ?>" class="block cursor-pointer"><span class="font-medium text-tinte"><?= e($psName) ?></span>
                    <span class="block text-xs leading-snug text-leise"><?= $paketSchluessel !== null ? e(implode(', ', Apps::namen(Apps::PAKETE[$paketSchluessel][2]))) : 'nur zusammen mit der Vereinsverwaltung' ?></span></label>
                  <div class="mt-2 flex items-center gap-2">
                    <label class="sr-only" for="<?= e($fid) ?>-preis">Preis <?= e($psName) ?> pro Monat netto</label>
                    <div class="relative w-28">
                      <input class="input h-8 pr-7 text-right text-xs tabular-nums" id="<?= e($fid) ?>-preis" name="preis[<?= e($ps) ?>]" inputmode="decimal" autocomplete="off" maxlength="12"
                             value="<?= isset($eigene[$ps]) ? e(Geld::format($eigene[$ps])) : '' ?>" placeholder="<?= e(Geld::format($preise[$ps])) ?>">
                      <span class="pointer-events-none absolute inset-y-0 right-2.5 flex items-center text-xs text-leise" aria-hidden="true">€</span>
                    </div>
                    <span class="text-xs text-leise"><?= isset($eigene[$ps]) ? 'eigener Preis' : 'Preisliste' ?></span>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
          <div class="mt-3 flex justify-end">
            <button type="submit" name="aktion" value="apps" class="btn btn-primaer btn-klein">Pakete und Preise speichern</button>
          </div>
        </form>
        <form method="post" class="flex flex-wrap items-center gap-x-5 gap-y-2 border-t border-linie bg-papier/50 px-5 py-3" aria-labelledby="bausteine-<?= (int)$o['id'] ?>">
          <?= csrfFeld() ?><input type="hidden" name="org" value="<?= (int)$o['id'] ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
          <h3 id="bausteine-<?= (int)$o['id'] ?>" class="text-sm font-semibold text-tinte">KI-Assistent-Bausteine</h3>
          <?php foreach (AgentBausteine::LISTE as $kennung => [$bName, $bText]): ?>
            <label class="inline-flex cursor-pointer items-center gap-2 text-sm text-text" title="<?= e($bText) ?>">
              <input type="checkbox" class="size-4 accent-akzent" name="bausteine[]" value="<?= e($kennung) ?>"<?= in_array($kennung, AgentBausteine::aktiv($o), true) ? ' checked' : '' ?>>
              <span><?= e($bName) ?></span>
            </label>
          <?php endforeach; ?>
          <button type="submit" name="aktion" value="agent_bausteine" class="btn btn-rand btn-klein ml-auto">Bausteine speichern</button>
        </form>
        <?php if ($kdg !== null): ?>
          <div class="flex flex-wrap items-center gap-x-5 gap-y-2 border-t border-linie px-5 py-3 text-sm" id="kuendigung-<?= (int)$o['id'] ?>">
            <h3 class="text-sm font-semibold text-tinte">Kündigung</h3>
            <p class="min-w-0 break-words text-text">Eingang <?= e(Kuendigung::datumText($kdg['eingang'])) ?> · Vertragsende <?= e(Kuendigung::datumText($kdg['vertragsende'])) ?> · <?= $kdg['erfasst_durch'] === 'betreiber' ? 'vom Betreiber erfasst' : 'in der Suite gekündigt' ?><?= (string)$kdg['begruendung'] !== '' ? ' · Begründung: ' . e($kdg['begruendung']) : '' ?></p>
            <?php if ($kdg['status'] === 'beendet'): ?>
              <a class="ml-auto text-akzent-lesbar underline" href="#loeschung-<?= (int)$kdg['id'] ?>">Zur anstehenden Löschung</a>
            <?php endif; ?>
            <?php if ($kdg['status'] === 'gekuendigt'): ?>
              <form method="post" class="ml-auto">
                <?= csrfFeld() ?><input type="hidden" name="org" value="<?= (int)$o['id'] ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
                <button type="submit" name="aktion" value="kuendigung_zuruecknehmen" class="btn btn-rand btn-klein" data-bestaetigen="Kündigung von „<?= e($o['name']) ?>“ zurücknehmen? Der Vertrag läuft dann weiter; der Administrator bekommt eine E-Mail.">Kündigung zurücknehmen</button>
              </form>
            <?php endif; ?>
          </div>
        <?php elseif ($kuendigungen->moeglich($o, true) === null):
            $ef = $erfassung !== null && $erfassung['org'] === (int)$o['id'] ? $erfassung : null;
            $eingangWert = $ef['eingang'] ?? date('Y-m-d');
            try {
                $berechnet = Kuendigung::datumText(Kuendigung::vertragsende(Apps::zahlungsweise($o['zahlungsweise'] ?? null), $eingangWert, Kuendigung::laufzeitBeginn($o)));
            } catch (EingabeFehler) {
                $berechnet = null; // ungültiges Eingangsdatum – die Meldung steht im Formular
            } ?>
          <details class="border-t border-linie px-5 py-3" id="kuendigung-<?= (int)$o['id'] ?>" data-bleibt<?= $ef !== null ? ' open' : '' ?>>
            <summary class="cursor-pointer text-sm font-semibold text-tinte">Kündigung erfassen …</summary>
            <form method="post" action="#kuendigung-<?= (int)$o['id'] ?>" class="mt-3 grid gap-3 sm:grid-cols-2">
              <?= csrfFeld() ?><input type="hidden" name="org" value="<?= (int)$o['id'] ?>"><input type="hidden" name="filter" value="<?= e($filter) ?>">
              <?php if ($ef !== null && $ef['fehler'] !== ''): ?><div class="hinweis hinweis-fehler sm:col-span-2" role="alert"><?= e($ef['fehler']) ?></div><?php endif; ?>
              <div>
                <label class="label" for="eingang-<?= (int)$o['id'] ?>">Eingang der Kündigung</label>
                <input class="input" id="eingang-<?= (int)$o['id'] ?>" name="eingang" type="date" required max="<?= date('Y-m-d') ?>" value="<?= e($eingangWert) ?>">
              </div>
              <div>
                <label class="label" for="ende-<?= (int)$o['id'] ?>">Abweichendes Vertragsende</label>
                <input class="input" id="ende-<?= (int)$o['id'] ?>" name="ende" type="date" value="<?= e($ef['ende'] ?? '') ?>">
                <p class="hilfe">Leer lassen, dann gilt das berechnete Ende.</p>
              </div>
              <p class="text-sm text-text sm:col-span-2" role="status"><?= $berechnet !== null
                  ? 'Berechnetes Vertragsende bei Eingang am ' . e(Kuendigung::datumText($eingangWert)) . ': <strong class="font-semibold text-tinte">' . e($berechnet) . '</strong>'
                  : 'Für das Vertragsende fehlt ein gültiges Eingangsdatum.' ?></p>
              <?php if (($ef['vergangen'] ?? null) !== null): ?>
                <label class="flex items-start gap-2 rounded-lg border border-minus/30 bg-minus/5 p-3 text-sm text-tinte sm:col-span-2">
                  <input type="checkbox" class="mt-0.5 size-4 accent-akzent" name="ende_vergangen" value="<?= e($ef['vergangen']) ?>" required>
                  <span>Vertragsende <?= e(Kuendigung::datumText($ef['vergangen'])) ?> liegt in der Vergangenheit: Der nächste tägliche Lauf sperrt die Organisation sofort und startet Export und Löschfrist. Trotzdem erfassen.</span>
                </label>
              <?php endif; ?>
              <div class="sm:col-span-2">
                <label class="label" for="begruendung-<?= (int)$o['id'] ?>">Begründung <span class="font-normal text-leise">(Pflicht bei abweichendem Ende)</span></label>
                <textarea class="textarea" id="begruendung-<?= (int)$o['id'] ?>" name="begruendung" maxlength="1000"><?= e($ef['begruendung'] ?? '') ?></textarea>
              </div>
              <div class="flex flex-wrap justify-end gap-2 sm:col-span-2">
                <button type="submit" name="aktion" value="kuendigung_berechnen" class="btn btn-rand btn-klein" formnovalidate>Ende berechnen</button>
                <button type="submit" name="aktion" value="kuendigung_erfassen" class="btn btn-gefahr btn-klein" data-bestaetigen="Kündigung für „<?= e($o['name']) ?>“ erfassen? Der Administrator bekommt eine E-Mail mit dem Vertragsende.">Kündigung erfassen</button>
              </div>
            </form>
          </details>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>

  <details class="karte mt-10" id="protokoll" data-bleibt>
    <summary class="karte-kopf cursor-pointer list-none"><span class="karte-titel">Löschprotokoll <span class="font-normal text-leise">· <?= count($protokoll) + count($sofortProtokoll) ?> Einträge</span></span><span class="text-xs text-leise">Kündigungen, Rücknahmen und alle Löschungen freigeschalteter Organisationen; Einträge verschwinden <?= Kuendigung::PROTOKOLL_JAHRE ?> Jahre nach Löschung bzw. Rücknahme</span></summary>
    <?php if ($protokoll === [] && $sofortProtokoll === []): ?>
      <p class="karte-inhalt text-sm text-leise">Noch keine Einträge.</p>
    <?php endif; ?>
    <?php if ($protokoll !== []): ?>
      <div class="overflow-x-auto border-t border-linie">
        <table class="tabelle min-w-[820px]">
          <thead><tr><th>Organisation</th><th>Administrator</th><th>Vertrag</th><th>Zeitpunkte</th><th>Export</th></tr></thead>
          <tbody>
            <?php foreach ($protokoll as $p): [$pText, $pBadge] = $protokollStatus[$p['status']] ?? [$p['status'], ''];
                $pdl = $downloadsVon($p); ?>
              <tr class="align-top">
                <td><span class="font-medium text-tinte"><?= e($p['org_name']) ?></span><br><span class="font-mono text-xs text-leise"><?= e((string)$p['kennung']) ?></span><br><span class="badge <?= $pBadge ?> mt-1"><?= e($pText) ?></span></td>
                <td class="break-words"><?= $p['admin_email'] !== '' ? e($p['admin_name']) . '<br><span class="text-xs text-leise">' . e($p['admin_email']) . '</span>' : '–' ?><br><span class="text-xs text-leise"><?= $p['erfasst_durch'] === 'betreiber' ? 'vom Betreiber erfasst' : 'in der Suite gekündigt' ?></span></td>
                <td><?= e(implode(', ', array_map(Apps::paketText(...), Apps::pakete($p['pakete'])))) ?: '–' ?><br><span class="text-xs text-leise"><?= e(Apps::preisText((int)$p['preis_cent'])) ?> netto / Monat · <?= e(Apps::ZAHLUNGSWEISEN[$p['zahlungsweise']] ?? $p['zahlungsweise']) ?></span>
                  <?php if ((string)$p['begruendung'] !== ''): ?><br><span class="text-xs">Begründung zum Vertragsende: <?= e($p['begruendung']) ?></span><?php endif; ?></td>
                <td class="text-xs leading-relaxed">
                  Kündigung <?= e($zeit($p['gekuendigt_am'])) ?> (Eingang <?= e(Kuendigung::datumText($p['eingang'])) ?>)<br>
                  Vertragsende <?= e(Kuendigung::datumText($p['vertragsende'])) ?>
                  <?php if ($p['export_am'] !== null): ?><br>Export <?= e($zeit($p['export_am'])) ?><?php endif; ?>
                  <?php if ($pdl !== []): ?><br>Downloads <?= e(implode(', ', array_map(fn($d) => date('d.m.Y, H:i', strtotime((string)$d)), $pdl))) ?><?php endif; ?>
                  <?php if ($p['zurueckgenommen_am'] !== null): ?><br>Zurückgenommen <?= e($zeit($p['zurueckgenommen_am'])) ?><?php endif; ?>
                  <?php if ($p['freigegeben_am'] !== null): ?><br>Freigabe <?= e($zeit($p['freigegeben_am'])) ?><?php endif; ?>
                  <?php if ($p['geloescht_am'] !== null): ?><br>Gelöscht <?= e($zeit($p['geloescht_am'])) ?><?php endif; ?>
                </td>
                <td class="text-xs"><?= $p['export_sha256'] !== null ? '<span class="font-mono break-all" title="Prüfsumme (SHA-256) des ZIPs">' . e($p['export_sha256']) . '</span>' : '–' ?>
                  <?php if ((string)$p['export_fehler'] !== ''): ?><br><span class="text-minus"><?= e($p['export_fehler']) ?></span><?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    <?php if ($sofortProtokoll !== []): ?>
      <h3 class="border-t border-linie px-5 pb-2 pt-4 text-sm font-semibold text-tinte">Sofort gelöscht: Testkonten und Konten ohne Pakete</h3>
      <div class="overflow-x-auto">
        <table class="tabelle min-w-[820px]">
          <thead><tr><th>Organisation</th><th>Art</th><th>Testende</th><th>Gelöscht am</th><th>Gelöscht durch</th></tr></thead>
          <tbody>
            <?php foreach ($sofortProtokoll as $p): ?>
              <tr class="align-top">
                <td><span class="font-medium text-tinte"><?= e($p['org_name']) ?></span><br><span class="font-mono text-xs text-leise"><?= e($p['kennung']) ?></span></td>
                <td><?= e(Loeschprotokoll::ARTEN[$p['art']] ?? $p['art']) ?></td>
                <td class="text-xs"><?= e($zeit($p['test_bis'])) ?></td>
                <td class="text-xs"><?= e($zeit($p['geloescht_am'])) ?></td>
                <td class="text-xs"><?= e($p['geloescht_durch']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </details>

  <details class="karte mt-10"<?= $passwortFehler !== '' ? ' open' : '' ?>>
    <summary class="karte-kopf cursor-pointer list-none"><span class="karte-titel">Mein Passwort ändern</span><span class="text-xs text-leise">angemeldet als <?= e($admin['benutzername']) ?></span></summary>
    <form method="post" class="karte-inhalt grid max-w-md gap-4">
      <?= csrfFeld() ?>
      <?php if ($passwortFehler !== ''): ?><div class="hinweis hinweis-fehler" role="alert"><?= e($passwortFehler) ?></div><?php endif; ?>
      <div><label class="label" for="alt">Bisheriges Passwort</label><?= passwortFeld('alt', 'alt', 'current-password', 'required') ?></div>
      <div><label class="label" for="neu">Neues Passwort</label><?= passwortFeld('neu', 'neu', 'new-password', 'required minlength="' . Benutzer::MIN_PASSWORT . '"') ?>
        <p class="mt-1 text-xs text-leise">Mindestens <?= Benutzer::MIN_PASSWORT ?> Zeichen mit Buchstaben und Ziffer oder Sonderzeichen.</p></div>
      <div><label class="label" for="neu2">Neues Passwort wiederholen</label><?= passwortFeld('neu2', 'neu2', 'new-password', 'required') ?></div>
      <div><button type="submit" name="aktion" value="passwort" class="btn btn-primaer">Passwort ändern</button></div>
    </form>
  </details>
</main>
<?php eingangFuss(['js/app.js', 'js/passwort-auge.js']);
