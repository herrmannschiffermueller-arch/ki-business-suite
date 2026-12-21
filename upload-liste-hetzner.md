# Upload-Liste für Hetzner – KI Business Suite

Alle Pfade relativ zu `Kunden/ki-business-suite`. Stand: 2026-12-17.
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
