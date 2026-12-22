# Upload-Liste für Hetzner – KI Business Suite

Alle Pfade relativ zu `Kunden/ki-business-suite`. Stand: 2026-12-22.
Hochgeladen wird jeweils die Arbeitskopie. Dateien, die in mehreren Abschnitten stehen, nur einmal hochladen.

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
- [ ] Cron einrichten, täglich: `30 5 * * * /usr/bin/php /…/ki-business-suite/bin/dauerbuchungen.php`
- [ ] Facebook-Reste in der Datenbank löschen:
  - `DELETE FROM kbs_konnektor_apps WHERE dienst = 'facebook';`
  - `DELETE FROM kbs_konnektor_verbindungen WHERE dienst = 'facebook';`

## Hinweise

- `lib/Db.php`, `lib/Archiv.php`, `lib/SuiteHilfe.php`, `lib/Agb.php`, `lib/Avv.php`, `lib/Crm.php`, `lib/Kontakte.php`, `lib/Plattform.php` und die Kontakte-Seiten enthalten auch andere unveröffentlichte Änderungen der Arbeitskopie; sie gehen mit dem Hochladen ebenfalls live.
- `lib/Crm.php` enthält in der Arbeitskopie die Lokation-Spalte im CRM-PDF (`Crm::pdf()` ist nicht im Commit).
- Nicht im Browser bzw. mit echtem Zugang getestet: Oberfläche der Dauerbuchungen, KI-Rechnungsleser (nur Attrappe), Spracheingabe (echtes Mikrofon), Cron und Fehlermail.
