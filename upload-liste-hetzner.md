# Upload-Liste für Hetzner – KI Business Suite

Alle Pfade relativ zum Ordner der Suite (`ki-business-suite`). Stand: 2026-12-28.
Hochgeladen wird jeweils die Arbeitskopie. Dateien, die in mehreren Abschnitten stehen, nur einmal hochladen.

## KI-Assistent: „Neues Gespräch“ immer verfügbar (2026-12-30)

- [ ] `assets/js/webagent.js`
- [ ] `webagent/index.php`

## Werkzeuge → Dokumente (2026-12-29)

Neue Tabelle `kbs_dokumente`. **Vorher die `kbs_`-Tabellen sichern.** Braucht außerdem `lib/Formattext.php`, `lib/ZipSchreiber.php` und `assets/js/formateditor.js`: mit hochladen, falls sie noch nicht auf dem Server sind.

**1. Klassen**

- [ ] `lib/Dokumente.php` (neu)
- [ ] `lib/DokumentExport.php` (neu)
- [ ] `lib/Apps.php`
- [ ] `lib/Benutzer.php`
- [ ] `lib/Datensicherung.php`
- [ ] `lib/OrgExport.php`
- [ ] `lib/SuiteHilfe.php`

**2. Datenbank** (erst `schema.sql`, dann `lib/Db.php`)

- [ ] `schema.sql`
- [ ] `lib/Db.php`

**3. Oberfläche**

- [ ] `dokumente/index.php` (neu)
- [ ] `dokumente/datei.php` (neu)
- [ ] `assets/js/dokumente.js` (neu)
- [ ] `assets/css/app.css`
- [ ] `includes/funktionen.php`
- [ ] `includes/seitenleiste.php`
- [ ] `includes/paket-auswahl.php`
- [ ] `plattform/index.php`

## Kontakte: Debitoren, Kreditoren und Bewertung (2026-12-29)

Neue Tabelle `kbs_debitoren_bewertungen`; die Bemerkungen in `kbs_lieferanten_bewertungen` werden beim ersten Aufruf verschlüsselt. **Vorher die `kbs_`-Tabellen sichern.** In dieser Reihenfolge hochladen. Die App „Lieferanten“ heißt danach „Kreditoren“.

**1. Klassen**

- [ ] `lib/Debitoren.php` (neu)
- [ ] `lib/EinkaufAgent.php`
- [ ] `lib/Kontakte.php`
- [ ] `lib/KontakteImport.php`
- [ ] `lib/Lieferanten.php`
- [ ] `lib/Apps.php`
- [ ] `lib/Datensicherung.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `lib/Tresor.php`
- [ ] `lib/WorkflowDefinitionen.php`

**2. Datenbank** (erst `schema.sql`, dann `lib/Db.php`)

- [ ] `schema.sql`
- [ ] `lib/Db.php`

**3. Oberfläche**

- [ ] `includes/bewertung.php` (neu)
- [ ] `includes/funktionen.php`
- [ ] `includes/seitenleiste.php`
- [ ] `assets/css/app.css`
- [ ] `assets/js/kontakt.js`
- [ ] `assets/js/assistent-wissen.js`
- [ ] `kontakte/index.php`
- [ ] `kontakte/ansehen.php`
- [ ] `kontakte/bearbeiten.php`
- [ ] `kontakte/import.php`
- [ ] `lieferanten/index.php`
- [ ] `lieferanten/ansehen.php`
- [ ] `lieferanten/bearbeiten.php`
- [ ] `crm/bearbeiten.php`
- [ ] `eingangsrechnungen/bearbeiten.php`
- [ ] `workflows/rechnung-hochladen.php`

## Seitenleiste: Marketing als eigener Eintrag (2026-12-28)

Keine Änderung an der Datenbank. Beide Dateien aus `includes/` gemeinsam hochladen, sonst fehlt Marketing kurz in der Seitenleiste.

- [ ] `includes/seitenleiste.php`
- [ ] `includes/funktionen.php`
- [ ] `lib/SuiteHilfe.php`

## Marketing: Bestandskunden ansprechen, im Piloten (2026-12-27)

Neue Tabellen `kbs_mkt_werbestatus` und `kbs_mkt_vorschlaege`, neue Spalten in `kbs_organisationen`, `kbs_kontakte`, `kbs_mkt_kampagnen` und `kbs_mkt_empfaenger`. **Vorher die `kbs_`-Tabellen sichern.** In dieser Reihenfolge hochladen. Für andere Organisationen kommt nur das Feld „Letzter Auftrag am“ hinzu (Kontakt und Import). Zwischen Schritt 1 und 3 lassen sich Kontakte kurz nicht speichern, deshalb zügig hochladen.

**1. Klassen**

- [ ] `lib/Agent.php`
- [ ] `lib/Bestandskunden.php` (neu)
- [ ] `lib/Datensicherung.php`
- [ ] `lib/Kontakte.php`
- [ ] `lib/KontakteImport.php`
- [ ] `lib/KontakteKi.php`
- [ ] `lib/Marketing.php`
- [ ] `lib/MarketingAgent.php`
- [ ] `lib/MarketingAnlaesse.php` (neu)
- [ ] `lib/OrgExport.php`
- [ ] `lib/Plattform.php`
- [ ] `lib/Rechnungen.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `lib/Tresor.php`
- [ ] `lib/Werbestatus.php` (neu)
- [ ] `lib/WorkflowAusloeser.php`
- [ ] `lib/WorkflowKatalog.php`
- [ ] `lib/WorkflowVorlagen.php`

**2. Schema**

- [ ] `schema.sql`

**3. Datenbank-Umstellung, danach die Suite einmal öffnen**

- [ ] `lib/Db.php`

**4. Seiten**

- [ ] `assets/css/app.css`
- [ ] `includes/funktionen.php`
- [ ] `index.php`
- [ ] `kontakte/ansehen.php`
- [ ] `kontakte/bearbeiten.php`
- [ ] `kontakte/import.php`
- [ ] `kontakte/werbestatus.php` (neu)
- [ ] `marketing/_marketing.php`
- [ ] `marketing/anrufliste.php` (neu)
- [ ] `marketing/kampagne.php`
- [ ] `marketing/vorschlaege.php` (neu)
- [ ] `plattform/index.php`

**Danach**

- [ ] Cronjob `bin/cron.php` läuft (Monatsprüfung)
- [ ] Zwölf Texte in `lib/MarketingAnlaesse.php` fachlich freigeben, Werbestatus und Texte anwaltlich prüfen lassen
- [ ] Erst dann in der Plattform-Verwaltung den Piloten für einzelne Betriebe einschalten

## Betreiberangaben konfigurierbar, Neuinstallation (2026-12-26)

Für die Installationsseite `installiere_kbs_neu.php`. Auf hsc-sa.de ändert sich ohne neue Einträge in `config.server.php` nichts. Keine Datenbankänderung.

- `lib/Support.php`, `lib/RegistrierungsRechnung.php`, `lib/Avv.php`, `lib/RechtsPdf.php`, `lib/SuiteHilfe.php`
- `includes/funktionen.php`, `includes/anmelde-bot.php`
- `lib/Freigabe.php`, `lib/KundeWerden.php`, `lib/PlattformAbrechnung.php`
- `includes/kopf.php`, `includes/bootstrap.php`

**Abweichend von der üblichen Reihenfolge `includes/funktionen.php` zuerst hochladen**, vor `includes/bootstrap.php` und vor `lib/Freigabe.php`, `lib/KundeWerden.php` und `lib/PlattformAbrechnung.php`: Sie rufen neue Funktionen daraus auf.

- `assets/js/assistent-wissen.js`, `support.php`, `anmelden.php`, `bin/agb-pdf.php`

Nicht hochladen: `installiere_kbs_neu.php`, `bin/stimme-paket.php`, `daten/stimme.zip`.

## FIBU: Jahresabschluss (2026-12-26)

Neue Seite FIBU → Abschluss → Jahresabschluss, Anfangsbestände, Sperre für EÜR-Jahre, liquide Mittel ohne Doppelzählung. Neue Tabelle `kbs_fibu_abschluesse`, neue Spalte `kbs_dp_jahre.ergebnis_konto`. **Vorher die `kbs_`-Tabellen sichern.** In dieser Reihenfolge hochladen, zügig hintereinander: Zwischen Schritt 1 und 3 ist noch nichts Neues zu sehen. Sind ältere Abschnitte noch offen, deren `lib/`-Dateien vor `Db.php` hochladen.

Der Abschnitt „Aufklappmenüs“ darunter muss vorher oder gleichzeitig hochgeladen sein (`includes/kopf.php`).

**1. Klassen**

- [ ] `lib/Kontenrahmen.php`
- [ ] `lib/Tresor.php`
- [ ] `lib/DpVortrag.php` (neu)
- [ ] `lib/Jahresabschluss.php` (neu)

**2. Schema**

- [ ] `schema.sql`

**3. Datenbank-Umstellung, danach die Suite einmal öffnen**

- [ ] `lib/Db.php`

**4. Buchen, Sperren, Seiten**

- [ ] `lib/Datensicherung.php`
- [ ] `lib/OrgExport.php`
- [ ] `lib/DpAuswertung.php`
- [ ] `lib/DpJahre.php`
- [ ] `lib/DpBuchungen.php`
- [ ] `lib/Euer.php`
- [ ] `lib/EuerImport.php`
- [ ] `lib/Anlagen.php`
- [ ] `lib/FibuPdf.php`
- [ ] `lib/ReiseBuchung.php`
- [ ] `lib/WorkflowKatalog.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `assets/css/app.css`
- [ ] `fibu/abschluss.php` (neu)
- [ ] `fibu/_fibu.php`
- [ ] `fibu/anlagen.php`
- [ ] `fibu/bilanz.php`
- [ ] `fibu/index.php`
- [ ] `fibu/jahre.php`
- [ ] `fibu/kassenbuch.php`

Danach prüfen: FIBU → Abschluss → Jahresabschluss öffnet sich und zeigt die Prüfliste. Ein Jahr erst abschließen, wenn es wirklich fertig ist.

## FIBU: Aufklappmenüs „Buchen“ und „Auswertungen“ (2026-12-26)

Neue Buchung, Kassenbuch und Dauerbuchungen stehen in den FIBU-Reitern gemeinsam unter „Buchen“, bei doppelter Buchführung Kontoblatt, Summen und Salden, GuV, Bilanz und UStVA unter „Auswertungen“. Keine Datenbankänderung. `includes/kopf.php` und `fibu/_fibu.php` direkt nacheinander hochladen: Mit dem alten `kopf.php` zeigt die FIBU einen Fehler.

- [ ] `assets/css/app.css`
- [ ] `assets/js/app.js`
- [ ] `includes/kopf.php`
- [ ] `fibu/_fibu.php`
- [ ] `fibu/pdf.php` (Reiter heißt jetzt „Steuer-Export“)
- [ ] `lib/SuiteHilfe.php`

## Registerfeld je nach Rechtsform (2026-12-26)

Bei „e. V.“ heißt das Feld „Vereinsregister“, sonst „Handelsregister“ (Registrierung und Einstellungen → Organisation). Keine Datenbankänderung. `lib/Organisationen.php` zuerst hochladen.

- [ ] `lib/Organisationen.php`
- [ ] `assets/js/registrierung.js`
- [ ] `registrieren.php`
- [ ] `einstellungen/organisation.php`

## App „Reisekosten“, Fahrtenbuch ohne Abrechnung (2026-12-25)

Neue Tabellen und Spalten. **Vorher die `kbs_`-Tabellen sichern.** Alle Dateien gemeinsam und in dieser Reihenfolge hochladen; die Ordner `reisekosten/` entstehen neu. AGB und AVV sind ergänzt (Stand 25. Dezember 2026); **Vor dem Hochladen klären:** Die neuen AGB sind damit sofort online; die Mitteilung an Bestandskunden muss nach AGB § 16 mindestens sechs Wochen vor dem Wirksamwerden rausgehen.

Danach prüfen: Arbeit → Reisekosten öffnet sich, eine Testreise lässt sich anlegen, das Fahrtenbuch zeigt die Liste.

Die Reihenfolge weicht von der üblichen ab: Die neuen Stände von `Fahrtenbuch.php` und `ControllingProjekt.php` fragen die neuen Tabellen ab, deshalb zuerst die Tabellen anlegen. Zwischen Schritt 3 und 4 kann das Fahrtenbuch kurz eine Fehlerseite zeigen, also zügig weiterladen.

**1. Neue Klassen, Verschlüsselung, Schema** (`Apps.php` und `Kontenrahmen.php` braucht die Datenbank-Umstellung in `Db.php`)

Sind ältere Abschnitte noch offen: deren `lib/`-Dateien ebenfalls vor `Db.php` hochladen, denn `Db.php` löst auch ihre Umstellungen aus.

- [ ] `lib/Tresor.php`
- [ ] `lib/ReiseAblage.php`
- [ ] `lib/ReiseAblauf.php`
- [ ] `lib/ReiseBelege.php`
- [ ] `lib/ReiseBuchung.php`
- [ ] `lib/ReiseGebucht.php`
- [ ] `lib/ReiseKi.php`
- [ ] `lib/ReiseRechner.php`
- [ ] `lib/Reisen.php`
- [ ] `lib/Apps.php`
- [ ] `lib/Kontenrahmen.php`
- [ ] `schema.sql`
- [ ] `lib/Db.php`

**2. Danach eine Seite der Suite aufrufen** (legt die Tabellen an).

**3. Übrige Bibliotheken**

- [ ] `lib/Agent.php`
- [ ] `lib/Archiv.php`
- [ ] `lib/Benutzer.php`
- [ ] `lib/ControllingBericht.php`
- [ ] `lib/ControllingProjekt.php`
- [ ] `lib/Datensicherung.php`
- [ ] `lib/DpBuchungen.php`
- [ ] `lib/Euer.php`
- [ ] `lib/EuerImport.php`
- [ ] `lib/Fahrtenbuch.php`
- [ ] `lib/OrgExport.php`
- [ ] `lib/Plattform.php`
- [ ] `lib/SuiteHilfe.php`

**4. Sofort danach Fahrtenbuch, dann alles Weitere**

- [ ] `assets/js/fahrtenbuch.js`
- [ ] `fahrtenbuch/_fahrtenbuch.php`
- [ ] `fahrtenbuch/einstellungen.php`
- [ ] `fahrtenbuch/fahrt.php`
- [ ] `fahrtenbuch/fahrzeuge.php`
- [ ] `fahrtenbuch/index.php`
- [ ] `includes/funktionen.php`
- [ ] `includes/seitenleiste.php`
- [ ] `lib/Agb.php`
- [ ] `lib/Avv.php`
- [ ] `AGB-KBS-2026.pdf`
- [ ] `AVV-KBS-2026.pdf`
- [ ] `assets/css/app.css`
- [ ] `assets/js/reise-beleg.js`
- [ ] `archiv/_archiv.php`
- [ ] `archiv/hochladen.php`
- [ ] `index.php`
- [ ] `projektcontrolling/nachkalkulation.php`
- [ ] `reisekosten/_reisekosten.php`
- [ ] `reisekosten/auslesen.php`
- [ ] `reisekosten/beleg.php`
- [ ] `reisekosten/einstellungen.php`
- [ ] `reisekosten/erstattungen.php`
- [ ] `reisekosten/export.php`
- [ ] `reisekosten/freigabe.php`
- [ ] `reisekosten/index.php`
- [ ] `reisekosten/pdf.php`
- [ ] `reisekosten/posten.php`
- [ ] `reisekosten/reise.php`

## `.git` auf dem Server sperren (2026-12-25)

Danach `https://hsc-sa.de/ki-business-suite/.git/config` aufrufen: Es muss „403“ (oder „404“) kommen.

- [ ] `.htaccess`

## Verträge mit Freigabe ins Archiv (2026-12-25)

Neue Spalten. Vorher die `kbs_`-Tabellen sichern. Reihenfolge wie unten: die Seitenleiste fragt die neuen Spalten ab.

- [ ] `lib/VertragArchiv.php`
- [ ] `lib/Archiv.php`
- [ ] `lib/Vertraege.php`
- [ ] `lib/VertragDateien.php`
- [ ] `lib/Kontakte.php`
- [ ] `lib/Organisationen.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `schema.sql`
- [ ] `lib/Db.php`
- [ ] `vertraege/_archivieren.php`
- [ ] `vertraege/freigabe.php`
- [ ] `vertraege/ansehen.php`
- [ ] `vertraege/index.php`
- [ ] `archiv/_archiv.php`
- [ ] `archiv/eintrag.php`
- [ ] `archiv/hochladen.php`
- [ ] `einstellungen/organisation.php`
- [ ] `includes/seitenleiste.php`

## Vertrag mit KI auslesen (2026-12-25)

`lib/` zuerst (`Bestellungen.php` vor `EinkaufAgent.php`), `vertraege/bearbeiten.php` zuletzt.

- [ ] `lib/Bestellungen.php`
- [ ] `lib/EinkaufAgent.php`
- [ ] `vertraege/auslesen.php`
- [ ] `assets/js/vertrag-lesen.js`
- [ ] `vertraege/bearbeiten.php`

## Bestellmail aus dem eigenen Postfach senden (2026-12-25)

`lib/Bestellungen.php` zuerst hochladen. Keine Änderung an der Datenbank.

- [ ] `lib/Bestellungen.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `kommunikation/schreiben.php`
- [ ] `kommunikation/api.php`
- [ ] `bestellungen/ansehen.php`
- [ ] `assets/js/kommunikation.js`

## Bestellungen: Spracheingabe in „Neue Bestellung“ und Bestellmail (2026-12-25)

- [ ] `bestellungen/ansehen.php`
- [ ] `bestellungen/bearbeiten.php`
- [ ] `assets/css/app.css`
- [ ] `assets/js/spracheingabe.js` (falls noch nicht mit „Neue Rechnung“ hochgeladen)

## Bezahlte Rechnungen: keine E-Mail mehr, keine zweite Buchung (2026-12-25)

`lib/RechnungGebucht.php` ist neu und muss zuerst hoch. Keine Änderung an der Datenbank.

- [ ] `lib/RechnungGebucht.php`
- [ ] `lib/Rechnungen.php`
- [ ] `lib/Euer.php`
- [ ] `lib/DpBuchungen.php`
- [ ] `lib/EuerImport.php`
- [ ] `lib/PlattformAbrechnung.php`
- [ ] `lib/WorkflowEngine.php`
- [ ] `lib/Workflows.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `rechnungen/ansehen.php`
- [ ] `workflows/lauf.php`

## Briefpapier: PDF und Word (DOCX) für Rechnungs- und Briefvorlage (2026-12-25)

Der Browser wandelt die erste Seite in ein JPG um. Den ganzen Ordner `assets/js/vendor/pdfjs/` (3 MB) und `assets/js/vendor/docx/`
zuerst hochladen. Keine Änderung an der Datenbank.

- [ ] `assets/js/vendor/pdfjs/` (ganzer Ordner mit Unterordnern)
- [ ] `assets/js/vendor/docx/` (ganzer Ordner)
- [ ] `assets/js/briefpapier.js`
- [ ] `lib/RechnungBriefpapier.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `einstellungen/rechnungsvorlage.php`
- [ ] `einstellungen/briefvorlage.php`
- [ ] `rechnungen/_vorlage.php`
- [ ] `rechnungen/bearbeiten.php`

## Rechnungen: Spracheingabe in „Neue Rechnung“ (2026-12-25)

- [ ] `rechnungen/bearbeiten.php`
- [ ] `assets/js/rechnung.js`
- [ ] `assets/js/spracheingabe.js`

## Eingangsrechnungen: eigene Nummern ER-00001-Jahr, Belege mit RE- und ER-Nummer (2026-12-25)

Zusammen mit den offenen Abschnitten darunter hochladen, `lib/Db.php` ganz zuletzt (Schema-Stand `2026-12-25-er-nummern`, schließt
alle früheren Stände ein). Die erste Anfrage danach ergänzt `er_nummer` und nummeriert vorhandene Eingangsrechnungen; von Hand
eingetragene Nummern im Format `ER-00001-2026` werden übernommen. Neue Kundenrechnungen heißen `RE-00001-Jahr`, der Zähler läuft
weiter. Schon gestellte Rechnungen und vorhandene Buchungen behalten ihre Nummern.

- [ ] `schema.sql`
- [ ] `lib/Zaehler.php`
- [ ] `lib/Euer.php`
- [ ] `lib/DpBuchungen.php`
- [ ] `lib/Rechnungen.php`
- [ ] `lib/Eingangsrechnungen.php`
- [ ] `lib/Datensicherung.php`
- [ ] `lib/ControllingFinanz.php`
- [ ] `lib/WorkflowKatalog.php`
- [ ] `lib/WorkflowRechnungHochladen.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `eingangsrechnungen/index.php`
- [ ] `eingangsrechnungen/ansehen.php`
- [ ] `eingangsrechnungen/bearbeiten.php`
- [ ] `workflows/rechnung-hochladen.php`
- [ ] `lib/Db.php`

## Projekte: Beginn, Ende und Phase „Abnahme“, Statusauswahl, Spracheingabe in Aufgabe und Zeiterfassung (2026-12-25)

Zusammen mit den offenen Abschnitten darunter hochladen, `lib/Db.php` ganz zuletzt (Schema-Stand siehe oben).
Die erste Anfrage danach ergänzt `kbs_aufgaben`.

- [ ] `schema.sql`
- [ ] `lib/Projekte.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `projekte/ansehen.php`
- [ ] `assets/js/spracheingabe.js`
- [ ] `assets/css/app.css`
- [ ] `lib/Db.php`

## Claude, GPT und Mistral mit eigenem Schlüssel (2026-12-25)

Nicht allein hochladen: Die Dateien enthalten auch Kalender, Einrichtungsassistent und die früheren Änderungen. Deshalb alle noch
offenen Abschnitte dieser Liste zusammen hochladen, `lib/Db.php` nur einmal und ganz zuletzt (Schema-Stand
siehe oben). Die erste Anfrage danach legt `bestaetigt_am` und `bestaetigt_von` in `kbs_agent_zugaenge` an; erst dann KI-Zugänge
speichern. Der neue AVV sollte vorher rechtlich geprüft werden. Mistral-Zugänge aus der Zeit vor dem 21.12. werden wieder aktiv.

- [ ] `schema.sql`
- [ ] `lib/KiAnbieter.php`
- [ ] `lib/KiClient.php`
- [ ] `lib/AnthropicClaude.php`
- [ ] `lib/KiModelle.php`
- [ ] `lib/Agent.php`
- [ ] `lib/Einrichtung.php`
- [ ] `lib/OrgExport.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `lib/Avv.php`
- [ ] `AVV-KBS-2026.pdf`
- [ ] `includes/einrichtung/ki.php`
- [ ] `einstellungen/webagent.php`
- [ ] `assets/js/assistent-wissen.js`
- [ ] `lib/Db.php`

Webseite (Ordner `ki-business-suite-website`): `index.html` und `llms.txt`.

## Einrichtungsassistent, Branchen und Vorlagen (2026-12-24)

Übrige seit dem 24.12. geänderte Dateien, die nicht schon in den beiden Nachbarabschnitten stehen. Reihenfolge: erst `lib/`,
dann `includes/` und `assets/`, dann die Seiten (`anmelden.php` braucht `lib/Einrichtung.php`).

- [ ] `lib/BedrockClaude.php`
- [ ] `lib/BedrockConverse.php`
- [ ] `lib/BedrockWahl.php`
- [ ] `lib/Branchen.php`
- [ ] `lib/BriefPdf.php`
- [ ] `lib/MinimalPdf.php`
- [ ] `lib/Organisationen.php`
- [ ] `lib/Rechnungen.php`
- [ ] `assets/js/branche.js`
- [ ] `includes/einrichtung/design.php`
- [ ] `includes/einrichtung/email.php`
- [ ] `includes/einrichtung/fibu.php`
- [ ] `includes/einrichtung/organisation.php`
- [ ] `anmelden.php`
- [ ] `einrichtung.php`
- [ ] `einstellungen/_einstellungen.php`
- [ ] `einstellungen/briefvorlage.php`
- [ ] `einstellungen/google-anmelden.php`
- [ ] `einstellungen/google-callback.php`
- [ ] `einstellungen/organisation.php`
- [ ] `einstellungen/rechnungsvorlage.php`
- [ ] `index.php`
- [ ] `kommunikation/konnektor-anmelden.php`
- [ ] `kommunikation/konnektor-callback.php`
- [ ] `passwort-festlegen.php`
- [ ] `registrieren.php`

## Kalender (2026-12-24)

Alle Dateien gemeinsam hochladen, `lib/Db.php` zuletzt (Schema-Stand `2026-12-24-kalender`). Danach legt die erste Anfrage
die Tabellen an. Für die Erinnerungen muss der Cronjob `bin/cron.php laufend --server` eingerichtet sein.

- [ ] `schema.sql`
- [ ] `lib/Termine.php`
- [ ] `lib/TerminErinnerung.php`
- [ ] `lib/IcalSchreiber.php`
- [ ] `lib/AgentTermine.php`
- [ ] `lib/Agent.php`
- [ ] `lib/Apps.php`
- [ ] `lib/Benutzer.php`
- [ ] `lib/Cronlauf.php`
- [ ] `lib/Datensicherung.php`
- [ ] `lib/Einrichtung.php`
- [ ] `lib/Kalender.php`
- [ ] `lib/OrgExport.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `lib/Tresor.php`
- [ ] `includes/funktionen.php`
- [ ] `includes/seitenleiste.php`
- [ ] `includes/einrichtung/kalender.php`
- [ ] `kalender/index.php`
- [ ] `kalender/_monat.php`
- [ ] `kalender/_raster.php`
- [ ] `kalender/termin.php`
- [ ] `kalender/export.php`
- [ ] `kalender/woche.php`
- [ ] `kontakte/ansehen.php`
- [ ] `bin/termin-erinnerungen.php`
- [ ] `assets/js/kalender.js`
- [ ] `assets/css/app.css`
- [ ] `lib/Db.php`

## Anlagenverzeichnis in der EÜR (2026-12-23)

Alle Dateien gemeinsam hochladen, `lib/Db.php` zuletzt (Schema-Stand `2026-12-23-euer-anlagen`).

- [ ] `schema.sql`
- [ ] `lib/Anlagen.php`
- [ ] `lib/Euer.php`
- [ ] `lib/Fibu.php`
- [ ] `lib/FibuPdf.php`
- [ ] `lib/Kontenrahmen.php`
- [ ] `lib/ControllingFinanz.php`
- [ ] `lib/OrgExport.php`
- [ ] `lib/Datensicherung.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `fibu/_fibu.php`
- [ ] `fibu/anlagen.php`
- [ ] `fibu/anlage.php`
- [ ] `fibu/euer.php`
- [ ] `fibu/pdf.php`
- [ ] `assets/css/app.css`
- [ ] `lib/Db.php`

## 1. Dauerbuchungen (FIBU)

Neu:
- [ ] `lib/Dauerbuchungen.php`
- [ ] `lib/DauerbuchungKi.php`
- [ ] `fibu/dauerbuchungen.php`
- [ ] `fibu/dauerbuchung.php`
- [ ] `bin/dauerbuchungen.php`

Geändert:
- [ ] `fibu/_fibu.php`
- [ ] `fibu/buchungen.php`
- [ ] `fibu/_journal-tabelle.php`
- [ ] `lib/Db.php` (Schema-Stand 2026-12-16-dauerbuchungen, deckt auch `foto` und `lokation` ab)
- [ ] `lib/Tresor.php`
- [ ] `lib/OrgExport.php`
- [ ] `lib/Archiv.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `schema.sql`
- [ ] `assets/js/spracheingabe.js`

## 2. Facebook-Konnektor entfernt

Geändert:
- [ ] `lib/Agent.php`
- [ ] `lib/AgentBausteine.php`
- [ ] `lib/Konnektor.php`
- [ ] `lib/Konnektoren.php`
- [ ] `kommunikation/konnektoren.php`
- [ ] `lib/Agb.php`
- [ ] `lib/Avv.php`
- [ ] `AGB-KBS-2026.pdf`
- [ ] `AVV-KBS-2026.pdf`

Auf dem Server löschen:
- [ ] `lib/AgentFacebook.php`
- [ ] `assets/img/konnektoren/facebook.png`

## 3. Kontakt-Fotos und Firmenlogos

Neu:
- [ ] `kontakte/foto.php`
- [ ] `lib/KontaktFoto.php`

Geändert:
- [ ] `kontakte/bearbeiten.php`
- [ ] `kontakte/ansehen.php`
- [ ] `kontakte/index.php`
- [ ] `lib/Kontakte.php`
- [ ] `lib/Plattform.php`
- [ ] `lib/Db.php` (siehe Abschnitt 1)
- [ ] `schema.sql` (siehe Abschnitt 1)
- [ ] `lib/SuiteHilfe.php` (siehe Abschnitt 1)
- [ ] `.gitignore` (nur falls `daten/kontaktfotos/` ausgeschlossen werden soll)

## 4. Kontakte: Importdateien nicht mehr im Archiv

- [ ] `kontakte/import.php`
- [ ] `lib/Archiv.php` (siehe Abschnitt 1)

## 5. CRM: Spracheingabe und Feld „Lokation“

- [ ] `crm/bearbeiten.php`
- [ ] `crm/ansehen.php`
- [ ] `lib/Crm.php`
- [ ] `assets/js/spracheingabe.js` (siehe Abschnitt 1)

## 6. Dokumentensuche (Wissensdatenbank)

Neu:
- [ ] `lib/WissenDokumente.php`
- [ ] `lib/WissenFragen.php`
- [ ] `wissen/dokumente.php`
- [ ] `wissen/dokumente-verarbeiten.php`
- [ ] `wissen/fragen.php`
- [ ] `assets/js/wissen-dokumente.js`

Geändert:
- [ ] `lib/Wissen.php`
- [ ] `lib/WissenIndex.php`
- [ ] `lib/WissenText.php`
- [ ] `lib/WissenPdf.php`
- [ ] `lib/Archiv.php` (siehe Abschnitt 1; jetzt auch ODT und MD, wählbare Größengrenze)
- [ ] `lib/Tresor.php` (siehe Abschnitt 1)
- [ ] `lib/OrgExport.php` (siehe Abschnitt 1)
- [ ] `lib/Db.php` (Schema-Stand 2026-12-18-mail-web, deckt auch die Dokumentensuche und die Spalte mail_web_zusatz ab)
- [ ] `schema.sql` (siehe Abschnitt 1)
- [ ] `lib/SuiteHilfe.php` (siehe Abschnitt 1)
- [ ] `wissen/_wissen.php`
- [ ] `wissen/kategorien.php`
- [ ] `wissen/einstellungen.php`
- [ ] `archiv/eintrag.php`
- [ ] `plattform/index.php` (Karte „Dokumentensuche“ mit den Grenzen)
- [ ] `README.md`

Nicht hochladen: `tests/` (der Ordner ist auf dem Server gesperrt).

Nach dem Hochladen auf dem Server:
- [ ] Eine beliebige Seite aufrufen: Die App legt `kbs_wissen_dokumente`, `kbs_wissen_abschnitte`, `kbs_wissen_abschnitt_index` sowie die Spalten `kbs_wissen_kategorien.sichtbar_app` und `kbs_wissen_einstellungen.ki_antwort` selbst an.
- [ ] Im Plattform-Admin die Grenzen der Dokumentensuche prüfen (Standard 25 MB je Datei, 500 MB je Organisation).
- [ ] `upload_max_filesize` und `post_max_size` des Servers mindestens auf 25 MB stellen.
- [ ] Der Ordner `daten/archiv/` muss beschreibbar sein (wie bisher).
- [ ] Wissen → Dokumente als Administrator öffnen: Bereits veröffentlichte Artikel werden beim Öffnen des Reiters nachträglich für die Fragen vorbereitet.
- [ ] Rechtlich zu prüfen (nicht eigenmächtig geändert): AVV/Datenschutz, weil bei eingeschalteter KI-Antwort Fragen und Textstellen an den KI-Anbieter der Organisation gehen (`lib/Avv.php`, Anlage 1).

Nicht im Browser bzw. mit echtem Zugang getestet: KI-Antwort mit echtem Modell, Plattform-Admin-Karte, Archiv-Knopf mit vielen Einträgen.

## E-Rechnung (XRechnung): Versand und Empfang

**Reihenfolge (wie in der README, für beide Teile zusammen):**
1. Die `kbs_`-Tabellen der Server-Datenbank sichern.
2. `schema.sql` und alle übrigen Dateien beider Teile hochladen.
3. `lib/Db.php` **zuletzt** hochladen (Schema-Stand `2026-12-22-e-rechnung`).
4. Eine beliebige Seite der Suite aufrufen: Die neuen Spalten werden von selbst angelegt.

Nur als Ersatzweg: `KBS_KONFIG=server php bin/db-aufbauen.php --ohne-datenbank`.

**Kontakte im Menü (eigene Änderung vom selben Tag):** Falls noch nicht auf dem Server, auch `includes/seitenleiste.php`, `includes/funktionen.php` und `lib/WorkflowDefinitionen.php` mitnehmen.

**Zwei ältere Fehler, behoben (Doppelbuchung beim Bezahlen, „kbs1:“ in Eingaben):** `lib/Eingangsrechnungen.php`, `lib/Tresor.php`, `lib/Datensicherung.php`, `lib/TresorStatement.php`. Reihenfolge einhalten: `lib/TresorStatement.php` erst **nach** `lib/Tresor.php` hochladen, sonst schlägt jede Datenbankabfrage mit Parametern fehl.

### Versand

**Voraussetzung:** Diese Liste nennt nur die Dateien der E-Rechnung. Sie bauen auf früheren Änderungen auf (u. a. Rechnungsvorlage mit Briefpapier, Rechnungsanhänge, Rechnung mit KI), die nicht in dieser Liste stehen. Sind noch nicht alle davon auf dem Server, den **gesamten Stand gemeinsam** hochladen (siehe README „Auf den Server bringen“), `lib/Db.php` zuletzt – sonst drohen Fehler wie „Class not found“ in Rechnungen und Plattform-Abrechnung.

**Vor dem Hochladen:** In jeder Organisation, die E-Rechnungen verschickt – zuerst in der Betreiber-Organisation –, **Telefon** und **IBAN** unter Einstellungen → Organisation eintragen. Sonst wartet die Plattform-Abrechnung bei **allen** Kunden (auch die bestehenden erhalten durch das Hochladen E-Rechnungen), mit je einer Mail an den Betreiber.

Neu:
- [ ] `lib/ERechnung.php`
- [ ] `lib/ERechnungDaten.php`
- [ ] `lib/ERechnungFehlt.php`
- [ ] `lib/ERechnungXml.php`
- [ ] `lib/Leistungszeitraum.php`
- [ ] `rechnungen/xml.php`

Geändert:
- [ ] `assets/css/app.css`
- [ ] `assets/js/rechnung.js`
- [ ] `assets/js/rechnung-ki.js`
- [ ] `kontakte/bearbeiten.php`
- [ ] `lib/Archiv.php`
- [ ] `lib/Kontakte.php`
- [ ] `lib/Laender.php`
- [ ] `lib/OrgExport.php`
- [ ] `lib/PlattformAbrechnung.php`
- [ ] `lib/Rechnungen.php`
- [ ] `lib/Tresor.php`
- [ ] `lib/WorkflowEngine.php`
- [ ] `lib/Workflows.php`
- [ ] `rechnungen/ansehen.php`
- [ ] `rechnungen/bearbeiten.php`
- [ ] `schema.sql`
- [ ] `lib/Db.php` (**zuletzt** hochladen, siehe Reihenfolge oben)

### Empfang

Neu:
- [ ] `eingangsrechnungen/aus-mail.php`
- [ ] `lib/ERechnungAbgelehnt.php`
- [ ] `lib/ERechnungLeser.php`
- [ ] `lib/ERechnungUebernahme.php`

Geändert:
- [ ] `assets/css/app.css`
- [ ] `bin/db-aufbauen.php` (nur Kopfkommentar geändert)
- [ ] `eingangsrechnungen/ansehen.php`
- [ ] `eingangsrechnungen/bearbeiten.php`
- [ ] `eingangsrechnungen/hochladen.php`
- [ ] `kommunikation/ansehen.php`
- [ ] `workflows/rechnung-hochladen.php`
- [ ] `lib/Archiv.php`
- [ ] `lib/EingangsrechnungDateien.php`
- [ ] `lib/Eingangsrechnungen.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `lib/WissenText.php`
- [ ] `lib/WorkflowRechnungHochladen.php`
- [ ] `schema.sql`
- [ ] `README.md`
- [ ] `lib/Db.php` (**zuletzt** hochladen, siehe Reihenfolge oben)

Danach:
- [ ] Eine E-Rechnung unter Eingangsrechnungen → „Rechnung hochladen“ wählen und das ausgefüllte Formular prüfen.
- [ ] Eine beliebige Seite aufrufen, dann eine Rechnung mit Kontakt „Erhält E-Rechnungen“ stellen und die XML-Datei herunterladen.

## Danach auf dem Server

- [ ] Eine beliebige Seite der Suite aufrufen: Die App legt die Tabellen `kbs_dauerbuchungen` und `kbs_dauerbuchungen_laeufe` sowie die Spalten `kbs_kontakte.foto` und `kbs_crm_chancen.lokation` selbst an.
- [ ] Ordner `daten/kontaktfotos/` muss beschreibbar sein.
- [ ] Cronjob: siehe Abschnitt 8 (`lib/Cronlauf.php` vor `bin/dauerbuchungen.php` hochladen)
- [ ] Facebook-Reste in der Datenbank löschen:
  - `DELETE FROM kbs_konnektor_apps WHERE dienst = 'facebook';`
  - `DELETE FROM kbs_konnektor_verbindungen WHERE dienst = 'facebook';`

## Hinweise

- `lib/Db.php`, `lib/Archiv.php`, `lib/SuiteHilfe.php`, `lib/Agb.php`, `lib/Avv.php`, `lib/Crm.php`, `lib/Kontakte.php`, `lib/Plattform.php` und die Kontakte-Seiten enthalten auch andere unveröffentlichte Änderungen der Arbeitskopie; sie gehen mit dem Hochladen ebenfalls live.
- `lib/Crm.php` enthält in der Arbeitskopie die Lokation-Spalte im CRM-PDF (`Crm::pdf()` ist nicht im Commit).
- Nicht im Browser bzw. mit echtem Zugang getestet: Oberfläche der Dauerbuchungen, KI-Rechnungsleser (nur Attrappe), Spracheingabe (echtes Mikrofon), Cron und Fehlermail.

## 7. Web-Anfragen (Marketing)

Reihenfolge: erst alle übrigen Dateien, `lib/Db.php` zuletzt.

Neu:
- [ ] `lib/WebAnfragen.php`
- [ ] `lib/WebAnfrageKi.php`
- [ ] `marketing/web-anfragen.php`
- [ ] `bin/web-anfragen.php`

Geändert:
- [ ] `marketing/_marketing.php`
- [ ] `lib/Tresor.php`
- [ ] `lib/Datensicherung.php`
- [ ] `lib/OrgExport.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `schema.sql`
- [ ] `assets/css/app.css`
- [ ] `lib/Avv.php`
- [ ] `AVV-KBS-2026.pdf`
- [ ] `lib/Db.php` (Schema-Stand 2026-12-23-web-anfragen)

Danach:
- [ ] Cronjob: siehe Abschnitt 8 (`lib/Cronlauf.php` vor `bin/web-anfragen.php` hochladen)
- [ ] Unter Marketing → Web-Anfragen Webseite anlegen, „Testen“, dann einschalten
- [ ] AVV (Stand 23. Dezember 2026) rechtlich prüfen und bestehende Kunden über die Ergänzung informieren

## 8. Vier Sammel-Cronjobs statt neun

Neu:
- [ ] `lib/Cronlauf.php` (zuerst)
- [ ] `bin/cron.php`

Geändert (erst nach `lib/Cronlauf.php`):
- [ ] die neun Einzelskripte in `bin/`: `web-anfragen`, `workflow-posteingang`, `kuendigungen`, `dauerbuchungen`, `plattform-abrechnung`, `workflow-ausloeser`, `personal-fristen`, `test-erinnerung`, `marketing-followups` (je `.php`)
- [ ] `workflows/posteingang.php`

In konsoleH (ersetzt die Cron-Angaben in den Abschnitten oben):
- [ ] Zuerst alle bisherigen KBS-Cronjobs löschen, sonst laufen Aufgaben doppelt
- [ ] `*/5 * * * *` → `bin/cron.php laufend --server`
- [ ] `0 5 * * *` → `bin/cron.php export --server`
- [ ] `30 5 * * *` → `bin/cron.php buchhaltung --server`
- [ ] `0 9 * * *` → `bin/cron.php mails --server`
- [ ] PHP-Version 8.1 oder neuer; `--server` entfällt nur, wenn auf dem Server eine `config.php` mit den Serverwerten liegt
- [ ] Jeden Cronjob einmal mit „Ausführen“ starten und die Ausgabe ansehen (die Aufgaben laufen dabei echt)

## 9. FIBU: PDF-Export für Finanzamt und Steuerberater

Alle Dateien gemeinsam hochladen, `lib/Db.php` zuletzt (Schema-Stand 2026-12-23-fibu-pdf).

Neu:
- [ ] `lib/FibuPdf.php`
- [ ] `fibu/pdf.php`

Geändert:
- [ ] `schema.sql`
- [ ] `lib/Euer.php`
- [ ] `lib/Fibu.php`
- [ ] `lib/Kontenrahmen.php`
- [ ] `lib/EuerImport.php`
- [ ] `lib/ControllingFinanz.php`
- [ ] `lib/Organisationen.php`
- [ ] `lib/Tresor.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `fibu/_fibu.php`
- [ ] `fibu/euer.php`
- [ ] `eingangsrechnungen/ansehen.php`
- [ ] `einstellungen/organisation.php`
- [ ] `assets/css/app.css`
- [ ] `lib/Db.php` (zuletzt)

## FIBU: Kassenbuch

Keine Datenbankänderung.

Neu:
- [ ] `lib/Kassenbuch.php`
- [ ] `fibu/kassenbuch.php`

Geändert:
- [ ] `lib/Kontenrahmen.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `includes/funktionen.php`
- [ ] `fibu/_fibu.php`
- [ ] `assets/css/app.css`

## FIBU: Umbuchung Bank ↔ Kasse (EÜR)

Zusammen mit den Abschnitten PDF-Export, Anlagenverzeichnis und Kassenbuch hochladen (gemeinsame Dateien), `lib/Db.php` zuletzt (Schema-Stand 2026-12-23-euer-umbuchung).

Neu:
- [ ] `fibu/umbuchen.php`

Geändert:
- [ ] `schema.sql`
- [ ] `lib/Euer.php`
- [ ] `lib/Fibu.php`
- [ ] `lib/FibuPdf.php`
- [ ] `lib/ControllingFinanz.php`
- [ ] `lib/EuerImport.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `fibu/buchen.php`
- [ ] `fibu/buchungen.php`
- [ ] `fibu/kassenbuch.php`
- [ ] `lib/Db.php` (zuletzt)

## Einkauf: Überweisungen vorbereiten

Mit Datenbankänderung (Schema-Stand 2026-12-29-ueberweisungen-3). Vorher die `kbs_`-Tabellen auf dem Server sichern.
Reihenfolge: `lib/` ohne `Db.php` → `schema.sql` → `lib/Db.php` → `includes/`, `assets/` und Seiten.

Neu:
- [ ] `lib/Ueberweisungen.php`
- [ ] `lib/AgentUeberweisung.php`
- [ ] `lib/GiroCode.php`
- [ ] `lib/QrCode.php`
- [ ] `lib/QrCode-LICENSE.txt`
- [ ] `lib/SepaDatei.php`

Geändert:
- [ ] `lib/Tresor.php`
- [ ] `lib/Agent.php`
- [ ] `lib/Datensicherung.php`
- [ ] `lib/ERechnungLeser.php`
- [ ] `lib/ERechnungUebernahme.php`
- [ ] `lib/Eingangsrechnungen.php`
- [ ] `lib/EinkaufAgent.php`
- [ ] `lib/Kontakte.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `lib/WorkflowEngine.php`
- [ ] `lib/WorkflowKatalog.php`
- [ ] `lib/WorkflowRechnungHochladen.php`
- [ ] `lib/WorkflowVorlagen.php`
- [ ] `schema.sql`
- [ ] `lib/Db.php`

Danach Seiten und Oberfläche:
- [ ] `includes/funktionen.php`
- [ ] `assets/css/app.css`
- [ ] `eingangsrechnungen/ueberweisungen.php`
- [ ] `eingangsrechnungen/ansehen.php`
- [ ] `eingangsrechnungen/bearbeiten.php`
- [ ] `eingangsrechnungen/index.php`
- [ ] `kontakte/bearbeiten.php`
- [ ] `lieferanten/ansehen.php`
- [ ] `lieferanten/bearbeiten.php`
- [ ] `workflows/eigener-lauf.php`
- [ ] `workflows/rechnung-hochladen.php`

## Eingangsrechnungen: Datei-Upload direkt bei „Rechnung erfassen“ (2026-12-29)

Keine Änderung an der Datenbank. Alle drei Dateien gemeinsam hochladen.

- [ ] `eingangsrechnungen/_upload.php` (neu)
- [ ] `eingangsrechnungen/hochladen.php`
- [ ] `eingangsrechnungen/bearbeiten.php`

## Workflow „Rechnung hochladen“: unbekannten Lieferanten per Klick anlegen (2026-12-29)

Keine Änderung an der Datenbank. Gemeinsam hochladen.

- [ ] `lib/WorkflowRechnungHochladen.php`
- [ ] `lib/SuiteHilfe.php`
- [ ] `assets/css/app.css`
- [ ] `workflows/rechnung-hochladen.php`

## „Rechnung erfassen“: E-Rechnung beachtet die gesperrte App „Lieferanten“ (2026-12-29)

Keine Änderung an der Datenbank. Zusammen mit den beiden Abschnitten davor hochladen.

- [ ] `eingangsrechnungen/bearbeiten.php`

## Posteingang-Workflow: erst nach Freigabe senden (2026-12-29)

Keine Änderung an der Datenbank. Alle gemeinsam hochladen (`lib/` zuerst). Wartende Treffer sendet ab dann nur noch ein Klick.

- [ ] `lib/PosteingangWorkflow.php`
- [ ] `lib/Cronlauf.php`
- [ ] `bin/workflow-posteingang.php`
- [ ] `includes/seitenleiste.php`
- [ ] `index.php`
- [ ] `assets/css/app.css`
- [ ] `workflows/posteingang.php`

## Dateiname der Rechnung mit Kundenname (2026-12-29)

Keine Änderung an der Datenbank. Alle gemeinsam hochladen. Die Rechnungsnummer bleibt `RE-00001-2026`; nur PDF und XRechnung heißen `RE-00001-Kundenname-2026`.

- [ ] `lib/Rechnungen.php`
- [ ] `lib/ERechnung.php`
- [ ] `lib/PlattformAbrechnung.php`
- [ ] `lib/Archiv.php`
- [ ] `lib/OrgExport.php`
- [ ] `lib/Workflows.php`
- [ ] `rechnungen/pdf.php`
- [ ] `rechnungen/ansehen.php`
