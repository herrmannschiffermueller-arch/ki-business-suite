# KI Business Suite

Mandantenfähige Web-App für kleine Unternehmen, Büros und Vereine – auf dem Server unter
**https://hsc-sa.de/ki-business-suite/**. Organisationen registrieren sich selbst, arbeiten in einem vollständig
getrennten Datenbestand und im eigenen Erscheinungsbild (fünf Farb- und Schriftthemen oder Farben aus dem Logo).

Entwurf: `docs/superpowers/specs/2026-11-18-ki-business-suite-design.md`

## Lizenzierung in Paketen

Es gibt zwei Pakete, **je Organisation genau eines**, bestimmt durch die Rechtsform (`Apps::paketFuer()`); einzelne Apps
lassen sich weder dazubuchen noch abbestellen (`lib/Apps.php`, `Apps::PAKETE`, Preise je Paket in `kbs_app_preise` unter
`paket_<schlüssel>`; die Preise trägt der Betreiber in der Plattform-Verwaltung ein):

| Paket | Rechtsform | Apps |
|---|---|---|
| **Komplettes Paket** (`komplett`) | alle außer „e. V.“ | alle Apps außer Mitglieder: FIBU, Archiv, Rechnungen, Einkauf (Lieferanten, Anfragen, Ausschreibungen, Bestellungen, Eingangsrechnungen, Verträge, Ausgaben), CRM, Kontakte, Marketing, Projekte (mit agilen Projekten), Fahrtenbuch, Reisekosten, Personal, Finanz-, Vertriebs- und Projektcontrolling, Wissen |
| **Vereinsverwaltung** (`verein`) | „e. V.“ | Mitglieder, FIBU, Archiv, Kontakte, Projekte, Rechnungen, Reisekosten, Personal, Finanz- und Projektcontrolling, Wissen |

**Übersicht, Einstellungen, der KI-Assistent, Taschenrechner, Tabellenkalkulation, Notizblock, To-Do-Liste und Kalender sind immer freigeschaltet**
(`Apps::IMMER`, nicht schaltbar, nicht berechnet). Gespeichert wird das Paket in `kbs_organisationen.paket`;
`Apps::paketeSpeichern()` leitet daraus die abgeschalteten Apps in `apps_aus` ab, an denen Menü, Seitensperre und
KI-Assistent hängen. Die Controlling-Bereiche geben Administratoren zusätzlich je Benutzer frei. Anzeige und Auswahl der
Zahlungsweise (Registrierung, „Kunde werden“, „Apps & Kosten“) bauen `includes/paket-auswahl.php` und
`assets/js/app-auswahl.js`.

**Neustart mit diesem Stand:** Es gibt keine Umstellung früherer Paketbuchungen. Beim Hochladen die `kbs_`-Tabellen
sichern und löschen (DROP, nicht nur leeren – sonst bleiben alte Spalten stehen; fremde Tabellen nicht anfassen), die alten
Dateien unter `daten/` entfernen (die neuen Organisationen bekommen wieder dieselben IDs; `.htaccess` behalten), dann
`KBS_KONFIG=server php bin/db-aufbauen.php --ohne-datenbank`. Die neue Betreiber-Organisation hat eine neue Kennung: sie als
`KBS_EIGENE_ORG` in der Konfiguration eintragen, den Plattform-Administrator mit `bin/plattform-admin.php` anlegen und in
der Plattform-Verwaltung die beiden Monatspreise eintragen (sonst kosten die Pakete 0,00 €).

## Apps

| App | Inhalt |
|---|---|
| **Übersicht** | Dashboard: Ergebnis und Liquidität (FIBU), offene/überfällige Rechnungen, gewichtete Pipeline, Projekte, nächste Vertriebsschritte, eigene Aufgaben, erste Schritte für neue Organisationen |
| **FIBU** | Wahl **EÜR** (Konten, Kategorien, Buchungen mit USt 0/7/19 %, Storno, EÜR-Auswertung, CSV) oder **Doppelte Buchführung** (Kontenplan nach SKR03 oder SKR04, Soll/Haben mit Steuerschlüssel, Journal, Kontoblatt, SuSa, GuV, Bilanz, UStVA, Geschäftsjahre). Kontenrahmen **SKR03 oder SKR04** wählbar beim Start der FIBU bzw. bei der Registrierung (`lib/Kontenrahmen.php`: Kontenpläne `lib/skr03.php`/`lib/skr04.php`, GuV- und Bilanzgliederung, liquide Mittel, Konten der Rechnungsbuchung, Sachkonten der EÜR-Kategorien). Umstellbar, solange nichts gebucht ist. **Kassenbuch** (`fibu/kassenbuch.php`, `lib/Kassenbuch.php`, Test `tests/KassenbuchTest.php`): eigener Menüpunkt unter Finanzen, nur lesend; EÜR aus den Konten der Art Kasse, Doppik aus den Kassenkonten des Kontenrahmens je Geschäftsjahr. **Umbuchen** (`fibu/umbuchen.php`, `Euer::umbuchen()`, Test `tests/UmbuchungTest.php`): EÜR, Abgang und Zugang gekoppelt über `kbs_euer_buchungen.umbuchung_id`; Auswertungen lassen diese Zeilen aus. **Steuer-Export** (PDF, `fibu/pdf.php`, `lib/FibuPdf.php`, Test `tests/FibuPdfTest.php`): je Jahr eine Ausfertigung für Finanzamt oder Steuerberater in EÜR und Doppik, Vermerk „Vorläufig“ bis zum Jahresabschluss, optional ins Archiv (Dokumentart Jahresabschluss); Deckblatt mit den Feldern `finanzamt` und `steuerberater` der Organisation. Die EÜR-Kategorien `Fibu::UST_KATEGORIEN` (Umsatzsteuer-Zahlung ans Finanzamt, Umsatzsteuer-Erstattung) zählen nicht zum Nettoergebnis, nur zur Überleitung. **Jahresabschluss** (`fibu/abschluss.php`, `lib/Jahresabschluss.php`, `lib/DpVortrag.php`, Tests `tests/JahresabschlussTest.php` und `tests/DpVortragTest.php`): Prüfliste, Abschließen und Wiederöffnen (nur Admin, mit Grund), Protokoll in `kbs_fibu_abschluesse` (letzter Eintrag je Jahr gilt, sperrt EÜR-Jahre in `Euer::schreiben()`; Doppik sperrt weiter `kbs_dp_jahre.gesperrt`), PDFs ins Archiv. Anfangsbestände der Doppik als Differenz gegen Konto 9000, beliebig oft wiederholbar; im alten Jahr wird nie ein Ergebnis umgebucht. Nicht enthalten: E-Bilanz/ELSTER, Rückstellungen, Abgrenzungen, abweichende Wirtschaftsjahre. **Anlagenverzeichnis auch in der EÜR** (§ 4 Abs. 3 EStG, `lib/Anlagen.php`, `fibu/anlagen.php`, Test `tests/EuerAnlagenTest.php`): Käufe auf die Kategorie „Anschaffung Anlagevermögen“ (netto keine Ausgabe, Vorsteuer zählt), die AfA wird gerechnet und nicht gebucht, Restbuchwerte und Erlöse beim Abgang, Festschreiben je abgelaufenem Jahr (`kbs_euer_anlagen_jahre`), Anlagenspiegel im PDF. Nicht abgebildet: Grund und Boden, Beteiligungen, § 7g. **Import** in die EÜR (`fibu/import.php`, `lib/EuerImport.php`) für den Umstieg: DATEV-Buchungsstapel (Konto/Gegenkonto, eines davon Kasse oder Bank, BU-Schlüssel 2/3/8/9) oder CSV mit Datum, Text, Betrag und optional Beleg, Art, USt-Satz, Sachkonto, Kategorie, Konto (auch der eigene CSV-Export); Vorschau mit Kategorie über das Sachkonto (neue Kategorien werden angelegt), Steuersatz aus BU-Schlüssel bzw. Kontobezeichnung, Dubletten werden übersprungen; **Dauerbuchungen** (`fibu/dauerbuchungen.php`, `fibu/dauerbuchung.php`, `lib/Dauerbuchungen.php`, Tabellen `kbs_dauerbuchungen` und `kbs_dauerbuchungen_laeufe`; monatlich, vierteljährlich, jährlich, EÜR und Doppik mit einfachem Buchungssatz aus zwei Konten; gebucht wird zum Fälligkeitsdatum, Nachholen beim Öffnen der FIBU und täglich per Cron `bin/dauerbuchungen.php`; je Vorlage und Termin höchstens ein Lauf, Fehler stoppen nur die betroffene Vorlage und gehen per Mail an die Administratoren; Marke „Dauerbuchung“ in Buchungsliste und Journal); **Anlagen und Abschreibungen** (nur Doppik: `fibu/anlagen.php`, `fibu/anlage.php`, `lib/Anlagen.php`, Tabellen `kbs_dp_anlagen` und `kbs_dp_anlagen_buchungen`; linear monatsgenau, degressiv für Anschaffungen 01.07.2025–31.12.2027, GWG, Sammelposten; AfA je Geschäftsjahr mit Vorschau zum 31.12. buchen, Anlagenspiegel mit CSV-Export, Abgang mit Restbuchwert und Verkaufserlös) |
| **Lieferanten** | Erste App der Kategorie **Einkauf** (`lieferanten/`, `lib/Lieferanten.php`, Tabelle `kbs_lieferanten_bewertungen`; Teil des **Kompletten Pakets**, Abschnitt **Einkauf** im Pull-Down Finanzen). Stammdaten sind Firmen aus den Kontakten mit Rolle Lieferant (`kbs_kontakte.lieferant`), anlegbar ohne die App Kontakte. Bewertung nach Qualität (40 %), Liefertreue (35 %) und Preis (25 %) mit Noten 1 bis 5, Einstufung A/B/C und regelbasiertem Hinweis (schwächstes Kriterium, Entwicklung, veraltete Bewertung) – kein Sprachmodell. Geplant für Einkauf: Bestellwesen, Eingangsrechnungen mit 3-Wege-Abgleich, Verträge, Ausschreibung, Ausgabenanalyse Beim Anlegen lassen sich die Stammdaten aus einer hochgeladenen Rechnung auslesen (`EinkaufAgent::lieferantDateiAuslesen()`, nur Claude-Modelle); die Datei kann danach als Eingangsrechnung eingetragen werden. |
| **Anfragen** | Zweite App der Kategorie **Einkauf** (`anfragen/`, `lib/Anfragen.php`, `lib/EinkaufAgent.php`; Tabellen `kbs_einkauf_anfragen`, `kbs_einkauf_angebote`, Titel/Bedarf/Entwurf/Notiz verschlüsselt; **Komplettes Paket**). Ein Bedarf wird bei mehreren Lieferanten angefragt: je Lieferant ein **Mailentwurf mit KI** (`EinkaufAgent::anfrageEntwurf()` über das KI-Modell der Organisation, Werkzeug `entwurf_speichern`; ohne KI-Modell aus fester Vorlage) – gesendet wird nichts, der Einkäufer prüft den Text und sendet aus seinem Mailprogramm (Link „In Mailprogramm öffnen“). Eingehende Angebote (Preis, Lieferzeit, Zahlungsziel) werden erfasst; der **Angebotsvergleich** ist eine Nutzwertanalyse (Preis 40 %, Lieferzeit 20 %, Zahlungsziel 15 %, Lieferantenbewertung 25 %) mit Rangliste und Empfehlung samt Begründung. In **Lieferanten** liefert die KI zusätzlich eine **Einschätzung** (Stärken, Risiken, Empfehlung) aus den Bewertungen (`EinkaufAgent::lieferantenEinschaetzung()`). Die KI hat in beiden Fällen nur ein Ergebniswerkzeug und keinen Zugriff auf Daten; Daten im Auftrag gelten als Daten, nicht als Anweisungen |
| **Ausschreibungen** | Strategischer Einkauf (`ausschreibungen/`, `lib/Ausschreibungen.php`, Tabellen `kbs_einkauf_ausschreibungen`, `kbs_einkauf_bieter`; Titel, Bedarf, Unterlagen, Vergabevermerk und Notizen verschlüsselt; **Komplettes Paket**). Anders als die einfache Anfrage: **frei gewichtbare Zuschlagskriterien** (Preis, Qualität, Lieferzeit, Nachhaltigkeit, zusammen 100 %), die nach der Veröffentlichung nicht mehr änderbar sind (faire Vergabe). **KI-Unterlagen** (`EinkaufAgent::ausschreibungsunterlagen()`: Leistungsbeschreibung, Anforderungen, Kriterien, Ablauf) oder Vorlage; mindestens zwei Bieter nötig. Angebote mit Preis, Lieferzeit und Noten 1 bis 5 für Qualität und Nachhaltigkeit (Qualität ohne Note aus der **Lieferantenbewertung**, sonst neutral 3,0). **Bewertungsmatrix:** Preis und Lieferzeit als bester Wert durch Wert des Bieters, Noten linear auf 0 bis 100, gewichtete Gesamtpunkte, **Stabilitätsprüfung** über fünf Gewichtungsprofile (`Ausschreibungen::PROFILE`) und Empfehlung mit Verhandlungshinweis. Ablauf Entwurf → Veröffentlicht → Ausgewertet → Vergeben (oder Abgebrochen mit Begründung). **Zuschlag** mit **Vergabevermerk** (KI-Entwurf aus Zahlen und Namen, ohne Notizen, `EinkaufAgent::vergabevermerk()`); weicht der Zuschlag vom ersten Rang ab, ist die Begründung Pflicht. Aus dem Zuschlag entsteht der **Bestellentwurf** (Bestellungen). Gilt für private Ausschreibungen, nicht für Vergaben nach Vergaberecht |
| **Bestellungen** | Operativer Einkauf (`bestellungen/`, `lib/Bestellungen.php`, Tabellen `kbs_einkauf_bestellungen`, `kbs_einkauf_bestellpositionen`, `kbs_einkauf_wareneingaenge`; Bezeichnungen, Bemerkung, Mail und Notizen verschlüsselt; **Komplettes Paket**). Bestellung mit Positionen (Menge, Einheit, Netto-Einzelpreis) an einen Lieferanten, Nummer `BE-0001-<Jahr>` (`kbs_zaehler`, Bereich `bestellung`), auch **aus einem erhaltenen Angebot** der Anfragen. **Freigabe nach Wertgrenze** (`Bestellungen::FREIGABEGRENZE_CENT`, 5.000 € netto): darunter direkt freigegeben, darüber **Vier-Augen-Prinzip** – eine andere Person gibt frei (bei nur einem Benutzer in der Organisation darf er selbst). **Bestellmail** mit KI (`EinkaufAgent::bestellMail()`, auch als Erinnerung bei **Lieferverzug**) oder aus Vorlage; „Vorschau und senden“ öffnet sie im Mailfenster der Kommunikation (`kommunikation/schreiben.php?bestellung=…`) mit dem Postfach des Benutzers und der Mail-Vorlage der Organisation, ohne Postfach bleibt der Link ins Mailprogramm. **Wareneingang** je Position mit Teillieferungen (höchstens die offene Menge), Stand Teilgeliefert/Geliefert, Lieferverzug in Tagen. **3-Wege-Abgleich** Bestellung – Wareneingang – Eingangsrechnung (Rechnung ordnet man beim Erfassen der Bestellung zu, `kbs_einkauf_eingangsrechnungen.bestellung_id`): Warnungen bei Rechnung ohne Ware, Berechnung über gelieferter Ware oder über Bestellwert (Toleranz 2 %); das Ergebnis erscheint auch in der Rechnungsprüfung. Stornieren nur ohne Wareneingang |
| **Eingangsrechnungen** | Operativer Einkauf (`eingangsrechnungen/`, `lib/Eingangsrechnungen.php`, Tabelle `kbs_einkauf_eingangsrechnungen`, Nummer/Rechnungstext/Notiz verschlüsselt; **Komplettes Paket**). **Auslesen** des eingefügten Rechnungstexts mit KI (`EinkaufAgent::rechnungAuslesen()`, Werkzeug `rechnung_speichern`) oder ohne KI-Modell per Textmuster (`Eingangsrechnungen::auslesen()`); die Werte landen im Formular und werden geprüft, nichts wird ungeprüft gespeichert. **Prüfung:** Dublette (gleiche Nummer beim Lieferanten, sperrt die Freigabe), möglicherweise doppelt (gleicher Betrag und Datum), **Abweichung vom Angebot** aus Anfragen (Toleranz 2 %), ungewöhnlich hoher Betrag (über dem Doppelten des Durchschnitts, ab drei früheren Rechnungen), überfällig, **Skonto** möglich. Ablauf Erfasst → Geprüft → Freigegeben → Bezahlt (Änderung setzt auf Erfasst zurück, bezahlte sind gesperrt); Zahlbetrag abzüglich Skonto innerhalb der Skontofrist; beim Bezahlen Buchung in die FIBU: **EÜR** als Ausgabe (Konto und Kategorie wählbar, je Steuersatz eine Buchung), **Doppik** Aufwand mit Vorsteuer je Satz an Bank bzw. Kasse; ohne App FIBU nur Vermerk. Die Übersicht zeigt offene Summe, Überfällige und mögliches Skonto. Ein 3-Wege-Abgleich mit Wareneingang folgt mit dem Bestellwesen **Rechnung hochladen** (`eingangsrechnungen/hochladen.php`, `lib/EingangsrechnungDateien.php`, Tabelle `kbs_einkauf_er_dateien`): E-Rechnung (XML, ZUGFeRD-PDF; siehe **E-Rechnung**), PDF oder Foto/Scan (JPG, PNG, WebP), höchstens 10 MB, wird mit dem Datenschlüssel der Organisation verschlüsselt unter `daten/eingangsrechnung-dateien/<Organisation>/` abgelegt (Dateiname verschlüsselt; ohne Rechnung nach einem Tag gelöscht, außer ein offener Workflow-Lauf wartet noch darauf). E-Rechnungen öffnen direkt das ausgefüllte Formular; sonst folgt die Frage „Vom KI-Assistenten auslesen und eintragen?“: **Ja** startet den festen Workflow „Rechnung hochladen“ (siehe **Workflows**), **Nein** öffnet das Erfassungsformular mit der Datei (`?datei=`), die beim Speichern der Rechnung zugeordnet wird. Ohne KI-Modell entfällt die Frage. Die Datei steht an der Rechnung zum Herunterladen (`eingangsrechnungen/datei.php`, immer als Download), kommt beim Löschen der Rechnung mit weg und liegt im Datenexport unter `dateien/eingangsrechnungen/`. Das Auslesen aus einer Datei (`EinkaufAgent::rechnungDateiAuslesen()`) geht nur an Claude-Modelle (Anthropic, Amazon Bedrock: PDF als Dokument-, Bild als Bildblock); die übrigen Anbieter würden die Datei still weglassen, dort gibt es eine klare Meldung |
| **Verträge** | Strategischer Einkauf (`vertraege/`, `lib/Vertraege.php`, Tabelle `kbs_einkauf_vertraege`, Titel/Vertragstext/Analyse verschlüsselt; **Komplettes Paket**). Lieferverträge mit Laufzeit, Kündigungsfrist und automatischer Verlängerung; **Fristenüberwachung** (bei Verlängerung wird das nächste Laufzeitende fortgeschrieben; Stufen kritisch bis 30 Tage, bald bis 90, abgelaufen, unbefristet) mit Warnung in der Liste. **Prüfkatalog** (regelbasierte Schlagwortsuche mit Fundstelle: Kündigung, Verlängerung, Preisanpassung, Haftung, Gewährleistung, Zahlung, Vertragsstrafe, Exklusivität, Geheimhaltung, Gerichtsstand; fehlende wichtige Klauseln und Hinweise). **KI-Analyse** (`EinkaufAgent::vertragsAnalyse()`: Zusammenfassung, Risiken, Verhandlungspunkte; Werkzeug `analyse_speichern`), keine Rechtsberatung |
| **Ausgaben** | Strategischer Einkauf (`ausgaben/`, `lib/Ausgaben.php`; setzt die FIBU voraus, `Apps::BRAUCHT`; **Komplettes Paket**). **Ausgabenanalyse** aus den FIBU-Buchungen (EÜR: Ausgaben netto je Kategorie, Doppik: Aufwandskonten der GuV): Posten mit Anteil und **ABC-Klasse** (Start unter 80 % kumuliert = A, unter 95 % = B), **Vorjahresvergleich**, Monatsverlauf mit Auffälligkeiten (über 150 % des Monatsdurchschnitts) und regelbasierte Hinweise (Abhängigkeit, Preisanstieg, kleine Posten bündeln). **KI-Empfehlung** (`EinkaufAgent::ausgabenKommentar()`) nur aus den Summen, ohne einzelne Buchungen. Neue Seiten bräuchten `npm run build` (Tailwind) |
| **Archiv** | Zentrales, revisionssicheres Archiv nach den GoBD (`archiv/`, `lib/Archiv.php`, Vorbild: Archiv der hsc-fbd-apps; Tabellen `kbs_archiv`, `kbs_archiv_protokoll`, `kbs_archiv_kette`; Menü **Finanzen** nach FIBU bzw. Bilanz und GuV; Teil **beider Pakete**). **Automatische Ablage**, sobald die App für die Organisation freigeschaltet ist (`Archiv::fuerOrg()`, `Archiv::ablegenFallsAktiv()`): Belege beim Buchen in EÜR und Doppik (Feld „Beleg“, Bezug `euer_buchung`/`dp_buchung`; in Buchungsliste und Journal Marke „Beleg“ bzw. „+ Beleg“ zum Nachreichen), **Unterlagen aus dem CRM** (Bezug `chance`, ohne Dubletten), das PDF jeder **gestellten Rechnung** (in derselben Transaktion – scheitert die Ablage, wird nicht gestellt; „Im Archiv“ an der Rechnung), **Personaldokumente** (Bezug `mitarbeiter`, nur für Administratoren sichtbar; Löschen in Personal vermerkt nur „in Quelle entfernt“) und die hochgeladenen **Importdateien** (FIBU-Import, Mitglieder-CSV, Marketing-CSV). Logos und Profilbilder sind keine Geschäftsunterlagen und bleiben außen vor. **Eigene Uploads** (Archiv → Hochladen: PDF, JPG, PNG, WebP, Word, Excel, Text, CSV bis 20 MB) mit Dokumentart, Belegdatum, Schlagwörtern, Beschreibung; neue Versionen über `vorgaenger_id`. **Ablage:** Archivnummer `AR-000001-<Jahr>` je Organisation (`kbs_zaehler`, Bereich `archiv`), Datei mit dem Datenschlüssel der Organisation verschlüsselt und schreibgeschützt unter `daten/archiv/<org>/JJJJ/MM/<zufall>.bin`, SHA-256 des Originals; Dateiname, Schlagwörter, Beschreibung und Protokollangaben verschlüsselt (Suche daher in PHP). **Fristen** nach Dokumentart (Buchungsbeleg 8 Jahre, Jahresabschluss und Bücher 10, Geschäftsbrief, Vertrag, Personalunterlage, Importdatei 6, Sonstiges 10; bis 31.12. des Belegjahres plus Jahre); **Vernichten** nur nach Fristablauf durch Administratoren mit Begründung – die Datei verschwindet, Eintrag und Protokoll bleiben. **Protokoll** jeder Aktion (Ablegen, Ansehen, Herunterladen, Angaben ändern, Quelle entfernt, Vernichten, Prüfung, Export), je Organisation per SHA-256 über den Klartext verkettet, Kettenkopf in `kbs_archiv_kette` (Zeitpunkt als Text `CHAR(26)`, damit er exakt so gehasht wird). Administratoren: **Integritätsprüfung** (Kette, Kettenkopf, unveränderliche Angaben, jede Datei entschlüsselt gegen ihre Prüfsumme), **Bestand übernehmen** (Personaldokumente und PDFs gestellter Rechnungen von vor dem Archiv, wiederholbar), **Prüfer-Export** als ZIP (Dateien, `index.csv`, `protokoll.csv`, `LIESMICH.txt`). Archivdateien nie von Hand ändern oder löschen **Vorzeitige Vernichtung** (`Archiv::vernichten(…, vorzeitig: true)`, Eintragsseite, nur Administratoren): für Testbelege und Irrtümer, Begründung ab 10 Zeichen und Eingabe der Archivnummer Pflicht; Datei weg, Eintrag, Prüfsumme und Protokoll („vorzeitig: ja“) bleiben, die Kette bleibt gültig. Test: `tests/ArchivVorzeitigTest.php`. **KI-Vorschlag beim Hochladen** (`lib/ArchivKi.php`, `archiv/ki-api.php`, `assets/js/archiv-ki.js`): nach dem Auswählen der Datei füllt die KI leere Felder Schlagwörter und Beschreibung (PDF und Bilder direkt ans Modell, DOCX, XLSX, ODT, Text und CSV als ausgelesener Text, höchstens 8 MB; die Datei wird nicht gespeichert); gewählt wird immer ein Modell, das Bilder und Dokumente liest (`KiModelle::liestDokumente`), das Standardmodell zuerst, sonst erscheint ein Hinweis; AVV § 2 Abs. 3 nennt das Beschriften. Test: `tests/ArchivKiTest.php`. |
| **Kontakte** | Firmen und Personen (Person gehört zu Firma; Art im Formular umschaltbar, `assets/js/kontakt.js`; Personen einer Firma haben keine eigene Anschrift und Website, beides kommt aus der Firma – `Kontakte::VON_FIRMA`), Kunde/Lieferant, Partner (Personen mit Firma übernehmen die drei Schalter von ihr, `Kontakte::BEZIEHUNGEN`), Rolle nur bei Personen (`kbs_kontakte.kontakt_rolle`, `Kontakte::ROLLEN`), **Rechnungsmail** beim Rechnungskontakt (Rechnungen und Gutschriften gehen dorthin, auch wenn sie an die Firma oder eine Kollegin gerichtet sind, `Rechnungen::mailVorgabe()`), Verlauf mit Notizen, Übersicht über Chancen, Rechnungen, Projekte; Spracheingabe an jedem Textfeld des Formulars (`assets/js/spracheingabe.js`, nur Erkennung auf dem Gerät, `data-sprache` am Feld); CSV-Import (`kontakte/import.php`, `lib/KontakteImport.php`, Vorschau mit Dubletten- und Fehlerprüfung, Personen werden Firmen über den Firmennamen zugeordnet, Importdateien kommen nicht ins Archiv); Foto bzw. Logo je Kontakt (`lib/KontaktFoto.php`, `kontakte/foto.php`, Spalte `kbs_kontakte.foto`; PNG/JPG/WebP bis 2 MB, Metadaten entfernt, verschlüsselt unter `daten/kontaktfotos/` – bei Kontakt, Organisation und Export-/Löschläufen beachten). Feld **Letzter Auftrag am** (`kbs_kontakte.letzter_auftrag_am`) für Aufträge außerhalb der Suite, auch im Import (mehrere Zeilen je Kunde: jüngstes Datum) |
| **CRM** | Verkaufschancen mit Phasen (Board mit Ziehen und Ablegen, Liste), mit Jahresauswahl nach dem Start des Projekts (`jahr`, auch „ohne“; wirkt auf Board, Liste, Summen, CSV und PDF), überall nach Startdatum (`projektstart_am`) aufsteigend und mit Startdatum angezeigt, Export der Liste als CSV und PDF (`crm/export.php`, `Crm::pdf()`, Dateiname mit Organisations-ID), Firma (`kontakt_id`) und Ansprechpartner aus dieser Firma (`ansprechpartner_id`, Auswahl gefiltert per `assets/js/crm-chance.js`; beim Nachrüsten wird eine bisher direkt zugeordnete Person zum Ansprechpartner und ihre Firma zum Kontakt), Wert und Wahrscheinlichkeit, nächster Schritt, Vorbereitung (Angebot erstellt, Unterlagen erstellt, Reise gebucht: nein/Bahn/Auto/Flugzeug, Unterkunft gebucht), Aktivitäten; **Historie** (`kbs_crm_historie`, Text verschlüsselt, `Crm::historie()`): ändert sich beim Speichern „Nächster Schritt“/„Fällig am“ oder die Notiz, bleibt die bisherige Eingabe mit Zeitpunkt und Benutzer erhalten und steht im Bearbeiten-Formular aufklappbar unter dem Feld („Frühere Schritte“, „Frühere Notizen“); „Rechnung erstellen“ legt einen Entwurf an. Wird eine Chance neu auf „Gewonnen“ gesetzt (Phasenleiste, Board, Bearbeiten), startet der Workflow „Verkaufschance gewonnen → Rechnung“ (siehe **Workflows**). **Unterlagen** (Karte an der Chance, `Crm::unterlageHochladen()`): Angebot, Vertrag, Korrespondenz usw. landen beim Hochladen sofort im Archiv (Quelle `crm`, Bezug `chance`, Dokumentart Geschäftsbrief, Vertrag, Buchungsbeleg oder Sonstiges, Vermerk im Verlauf); liegt derselbe Inhalt schon im Archiv (SHA-256, `Archiv::ablegenEinmal()`), wird er nicht noch einmal abgelegt. Auch im Formular **Anlegen/Bearbeiten** lassen sich mehrere Dateien auf einmal mit einer Dokumentart hochladen (`Crm::speichernMitUnterlagen()`, `Crm::dateienAusUpload()`); beim Bearbeiten stehen dort die schon archivierten Unterlagen. Dateien und Dokumentart werden vor dem Speichern geprüft (bei Fehler wird nichts gespeichert), danach liegen die Dateien im Archiv. Braucht die App „Archiv“ |
| **Rechnungen** | Entwurf → gestellt (RE-00001-Jahr, unveränderlich) → bezahlt (bucht automatisch in die FIBU) oder storniert; Positionen mit gemischten Steuersätzen, Kleinunternehmer ohne USt; PDF im Thema der Organisation mit Logo (PNG/JPG). **Buchung:** Bei der **doppelten Buchführung** bucht schon das Stellen die Forderung zum Rechnungsdatum (Forderungen aLuL SKR04 1200 / SKR03 1400 an Erlöse mit Umsatzsteuer, `kbs_rechnungen.forderung_buchung_id`), der Zahlungseingang dann Bank an Forderungen, das Stornieren storniert die Forderung; ältere Rechnungen ohne Forderungsbuchung buchen beim Zahlungseingang wie bisher Bank an Erlöse. Bei der **EÜR** wird erst der Zahlungseingang gebucht (Zuflussprinzip). **Nach der Zahlung:** Eine bezahlte Rechnung geht nicht mehr per E-Mail raus (`Rechnungen::versendbar()`, auch in Workflows und Plattform-Abrechnung; Gutschriften, Stornorechnungen und der eigens eingerichtete Dank beim Auslöser „Rechnung bezahlt“ schon). Ihre Zahlung wird nur einmal gebucht: `lib/RechnungGebucht.php` lehnt freie Buchungen mit derselben RE-Nummer im Text und demselben Betrag ab (Import: Zeile gilt als doppelt) und umgekehrt „Als bezahlt markieren“, wenn die Zahlung schon von Hand gebucht ist. **Versand per E-Mail** („Per E-Mail senden“ an der Rechnung, `Rechnungen::perMailSenden()`): über das Postfach der Organisation (Einstellungen → Postfach oder Marketing → Postfach, `MarketingMail::geschaeftlichSenden()`, ohne Abmeldelink), PDF als Anhang, Empfänger-Vorschlag = E-Mail des Ansprechpartners der Verkaufschance bzw. des Kontakts (`Rechnungen::mailVorgabe()`), vermerkt in `versendet_am`/`versendet_an` (verschlüsselt) und im CRM-Verlauf. **Dateianhänge** (`lib/RechnungAnhaenge.php`, `rechnungen/anhang.php`, Tabelle `kbs_rechnung_anhaenge`): höchstens 10 je Rechnung, je 5 MB, jedes Format; Dateien mit dem Datenschlüssel der Organisation verschlüsselt unter `daten/rechnung-anhaenge/<org>/`, Download immer als Datei. Jede Datei wird einzeln hochgeladen (der Server braucht `upload_max_filesize` ≥ 5 MB); bei neuen Rechnungen hängen sie bis zum Speichern an einem Formular-Schlüssel (sonst nach 24 Stunden gelöscht). Im Entwurf frei änderbar, nach dem Stellen nur noch ergänzen. Beim Versand gehen sie mit dem PDF raus (einzeln abwählbar, zusammen höchstens 20 MB; der Workflow sendet alle). Sie liegen nicht im Archiv **Rechnungsvorlage** (Einstellungen → „Rechnungsvorlage“, nur Administratoren mit der App, `einstellungen/rechnungsvorlage.php`, `lib/RechnungVorlage.php`, `lib/RechnungBriefpapier.php`, Tabellen `kbs_rechnung_vorlagen` und `kbs_rechnung_briefpapier`): Texte mit Platzhaltern, Aufbau (Kopfband, Logo, Absenderzeile, Fußzeile, Spalten, Schriftgröße) und eigenes Briefpapier (nur JPG, A4 hoch, höchstens 3 MB je Datei und 20 neue Dateien je Organisation innerhalb von 24 Stunden, abgeschnittene Bilder werden abgelehnt, Ablage `daten/briefpapier/`, Dateien werden nicht gelöscht; große Bilder machen PDF und Mail groß), Vorschau als PDF und Zurücksetzen. Beim Stellen wird der Stand an der Rechnung festgehalten; die Plattform-Abrechnung nutzt immer den Standard. |
| **Workflows** | Auslöser mit **Kontrollansicht** (`workflows/`, `lib/Workflows.php`, Tabellen `kbs_workflow_laeufe` und `kbs_workflow_schritte`, Meldungen verschlüsselt; Menü **Vertrieb → Workflows**, Hinweis auf der Übersicht; braucht CRM und Rechnungen). Zwei feste, für alle Organisationen gleiche Workflows: **„Verkaufschance gewonnen → Rechnung“** (`lib/Workflows.php`) und **„Rechnung hochladen → Eingangsrechnung“** (`lib/WorkflowRechnungHochladen.php`, Kontrollansicht `workflows/rechnung-hochladen.php`, Bezug `er_datei` = Datei-ID, Schritte Datei gespeichert, von der KI ausgelesen, Lieferant zugeordnet, Eingangsrechnung eingetragen, im Archiv abgelegt; App Eingangsrechnungen; die KI liest Eckdaten und Lieferantennamen aus der Datei, der Lieferant wird nur vorgeschlagen und nie automatisch angelegt, alle Werte sind bearbeitbar; scheitert das Auslesen, bleibt der Lauf offen und die Felder lassen sich von Hand füllen; erst „Workflow ausführen“ legt die Rechnung mit Status „Erfasst“ an, ordnet die Datei zu und legt sie im Archiv ab – Quelle „Eingangsrechnungen“, Bezug „Eingangsrechnung“, Dokumentart Buchungsbeleg). Zuerst zu „Verkaufschance gewonnen“: Der Ablauf ist eine eigene Definition (Vorlage `chance_gewonnen_rechnung`, je Organisation einmal eingeschaltet angelegt, unter **Definitionen** änderbar) mit den Schritten `rechnung_aus_chance` (läuft schon beim Auslösen), `rechnung_stellen` (bucht und archiviert mit) und `rechnung_senden` (PDF im Anhang), angezeigt in `workflows/eigener-lauf.php`. Die folgende Beschreibung mit `Workflows`/`lauf.php` gilt nur noch für Läufe, die vor der Umstellung entstanden sind. Sobald eine Chance neu auf „Gewonnen“ (100 %) gesetzt wird, entsteht je Chance genau ein Lauf, der Rechnungsentwurf wird gleich angelegt und die Kontrollansicht geöffnet. Sie zeigt die Schritte **Entwurf** (bearbeiten, PDF-Vorschau), **Rechnung stellen**, **in der FIBU buchen** (Vorschau der Forderungsbuchung bei doppelter Buchführung, bei EÜR übersprungen), **per E-Mail senden** (Empfänger, Betreff und Text bearbeitbar, Platzhalter `[Rechnungsnummer]`, abwählbar) und **im Archiv ablegen** (nur das Rechnungs-PDF, genau einmal beim Stellen; im CRM hochgeladene Unterlagen der Chance liegen schon im Archiv und werden als „bereits im Archiv“ angezeigt, nicht erneut abgelegt), dazu Prüfpunkte, die sperren (fehlende Angaben der Organisation, gesperrtes Geschäftsjahr). Erst „Workflow ausführen“ stellt, bucht, archiviert und versendet; danach steht je Schritt das Ergebnis mit Verweis auf Rechnung, Journal bzw. Archiv-Eintrag. Scheitert ein Schritt, bleibt der Lauf auf „Fehler“ und „Erneut versuchen“ setzt dort fort (alle Schritte wiederholbar); „Verwerfen“ lässt den Entwurf stehen. Weitere Workflows: Eintrag in `Workflows::DEFINITIONEN` und Schrittlogik in `ausfuehren()`/`pruefen()`. **Eigene Workflows** (Editor `workflows/definition.php`): Der **Bereich** (wer die Läufe sieht) ist jede freigeschaltete App, nach Menü-Kategorien gruppiert. Neben den eingebauten Auslösern lassen sich **eigene Auslöser** benennen (`ausloeser = manuell`, Name verschlüsselt in `parameter`); sie starten per „Jetzt starten“ (Definitionen bzw. „Von Hand starten“ unter Läufe, `WorkflowAusloeser::manuell()`), jeder Start ist ein neuer Lauf; Platzhalter `{ausloeser}`, `{datum}`, `{lauf}`, ohne Schritt „Notiz am Kontakt“. Der KI-Assistent schlägt nur eingebaute Auslöser vor |
| **Projekte** | **Projekt- und Portfoliomanagement**, übernommen aus hsc-ppm (zuletzt `hsc-fbd-apps/ppm`), ohne Beispieldaten: **Portfolio-Dashboard** (`projekte/index.php`, Umfang laufend/alle) mit Kennzahlen, Ampel-Matrix, Budget Plan/Ist, Portfolio-Matrix (Risiko × strategische Bedeutung, Blase = Budget), Budget nach Geschäftsfeld, Projekte nach Projektart, Roadmap mit Meilensteinen und Heute-Linie, anstehenden Meilensteinen, Top-5-Risiken und Ressourcenauslastung je Quartal mit Überlastungen; **Projektliste** (`liste.php`) mit Filtern (Status, Geschäftsfeld, Phase, Ampel), Suche und Sortierung; **Portfoliobericht** (`bericht.php`, PDF über den Druckdialog, Logo der Organisation, Projektsteckbriefe); **Geschäftsfelder** (`bereiche.php`) mit Kapazität in FTE. Projekte haben Kürzel (je Organisation eindeutig, leer = `P-001` …), Projektart (Kunde/intern/gefördert), Kunde, Fördergeber, Geschäftsfeld, Projektleitung (Benutzer), Priorität, Status, Phase, Laufzeit, Budget, Stundensatz, Sach- und Fremdkosten, Fortschritt, Bedeutung und Risiko (1–5) und vier Ampeln. **Ist-Kosten = Stunden × Stundensatz + Sach- und Fremdkosten.** Die Projektseite pflegt Meilensteine, Risiken (Score = W × A), Ressourcen (FTE je Geschäftsfeld und Quartal), dazu Aufgaben-Board (Offen, In Arbeit, Abnahme, Erledigt; Beginn `beginn_am`, Ende und Frist `faellig_am`) und Zeiterfassung; offene Zeiten als Rechnung abrechnen. Diagramme mit Chart.js lokal (`assets/js/vendor/`, MIT-Lizenz, `assets/js/portfolio.js`). Technik: `lib/Projekte.php`, `lib/ProjektPlanung.php` (Geschäftsfelder, Meilensteine, Risiken, Ressourcen), `lib/Portfolio.php` (Kennzahlen, rechnet in PHP, weil Namen und Beträge verschlüsselt sind), `includes/ppm.php`, `includes/portfolio-inhalt.php`; Tabellen `kbs_ppm_bereiche`, `kbs_ppm_meilensteine`, `kbs_ppm_risiken`, `kbs_ppm_ressourcen` und neue Spalten in `kbs_projekte` (Nachrüstung automatisch, Altprojekte bekommen das Kürzel `P-<id>`). Daneben **agile Projekte** („Neues agiles Projekt“, `projekte/agil/`) nach **Scrum**, **Scrum mit Nexus** oder **Kanban**, übernommen aus PM-Agile der hsc-fbd-apps: Vision und Ziel, Definition of Done, Team mit Rollen (Namensvorschläge aus den Benutzern der Organisation), Epics, Product Backlog mit Planning Poker, Sprint Planning, Sprint-Board mit Burndown und Daily Scrum, Review & Retro mit Velocity, Nexus-Integration bzw. Kanban-Board mit WIP-Limits; Archiv, Sichern/Importieren als JSON. Die Projektliste zeigt beide Arten (agile: laufend = nicht archiviert, abgeschlossen = archiviert), das Dashboard listet die laufenden agilen Projekte. Technik: Tabelle `kbs_agil_projekte` (ganzer Projektstand als JSON in `daten`, Name und Daten verschlüsselt, optimistisches Sperren über `version`, Konflikt → 409 mit aktuellem Stand), `lib/AgilProjekte.php`, JSON-Schnittstelle `projekte/agil/api.php`, Oberfläche `assets/js/agil/` (Regeln in `modell.js`, Tests `npm run test:agil`) |
| **KI-Assistent** | Assistent je Organisation. **Standard: lokaler Modus ohne KI-Modell** (`kbs_organisationen.agent_modus = 'lokal'`, `lib/AgentLokal.php`): Stichwortsuche in den Daten der Organisation (`lib/Suche.php`) und in der Hilfe (`lib/SuiteHilfe.php`), Paragraphen aus AGB und AVV im Wortlaut (`lib/Rechtstexte.php` aus `Agb::paragraphen()`/`Avv::abschnitte()`, mit KI-Modell als Werkzeug `rechtstexte`) sowie Übersichten zu offenen/überfälligen Rechnungen, Vertriebspipeline, FIBU-Kennzahlen und laufenden Projekten – nutzt dieselben lesenden Werkzeuge wie der Agent mit Modell, ändert nichts, nichts verlässt den Server. Umschalten unter Einstellungen → KI-Assistent → Arbeitsweise; „Mit KI-Modell“ ist immer wählbar; ohne eingerichteten Anbieter wird es vorgemerkt (Sitzung, `kbs_ki_einschalten`), die Seite springt zu „KI-Anbieter“ und schaltet nach dem Speichern von Anbieter, Schlüssel und Modell automatisch ein (Schlüssel entfernen schaltet zurück auf lokal; beim Nachrüsten behalten Organisationen mit eingerichtetem Anbieter das KI-Modell). **Mit KI-Modell** – Betrieb in der EU, eigener Server oder – auf bestätigte eigene Verantwortung – Claude direkt bei Anthropic und GPT direkt bei OpenAI (USA); Mistral siehe **Mistral direkt (EU-Endpunkt)**: **Modelle über Amazon Bedrock** (Claude und offene Modelle) (EU-Regionen `eu-central-1` Frankfurt, `eu-west-1` Irland, `eu-north-1` Stockholm; Anmeldung mit Bedrock-API-Schlüssel als Bearer-Token; Auswahl des Clients je Modell in `lib/BedrockWahl.php`: **Claude** über die Messages-API auf `bedrock-runtime` (`…/anthropic/v1/messages`) mit dem **EU-Inferenzprofil** `eu.anthropic.claude-…` – laut AWS-Modellkarten läuft Claude 5.5 in diesen Regionen nicht mit der einfachen ID, und `bedrock-mantle` gibt es für Claude in der EU nicht; das Profil verteilt innerhalb der EU auf Frankfurt, Stockholm, Mailand, Spanien, Irland und Paris; `lib/BedrockClaude.php`; sperrt die AWS-Organisation Bearer-Schlüssel für bedrock-runtime, trägt der Administrator optional einen **IAM-Zugang** (Zugangskennung und Geheimschlüssel, Spalte `aws_zugang`, verschlüsselt) ein: Claude geht dann per InvokeModel mit Signatur SigV4 (`lib/AwsSigV4.php`, gegen den AWS-Testfall get-vanilla geprüft), ebenso die Stability-Bilder (`lib/BedrockBild.php`); **offene Modelle** (`KiAnbieter::BEDROCK_OFFEN`: gpt-oss-20b, Qwen3 235B A22B 2507, Nemotron 3 Super/Nano, DeepSeek V3.2) über den Chat-Completions-Endpunkt von `bedrock-mantle` in der gewählten Region, je Modell nur in den Regionen, die AWS dafür nennt) oder ein eigener Server (Ollama/vLLM, nur https, keine internen Adressen). **Mehrere Anbieter gleichzeitig** (wie der mywebagent in hsc-fbd-apps): je Anbieter eigener API-Schlüssel (verschlüsselt), Region bzw. Adresse und die freigegebenen Modelle in `kbs_agent_zugaenge` (Einstellungen → KI-Assistent, je Anbieter ein aufklappbarer Block; Bedrock und Anthropic aus dem Katalog, sonst Modellliste live vom Anbieter (`/models`) oder von Hand). Modell-IDs tragen den Anbieter als Präfix (`bedrock:anthropic.claude-opus-5-5`, `mistral:mistral-large-latest`). Der Admin legt das **Standardmodell** fest (`kbs_organisationen.agent_modell`, gilt auch für den Marketing-Agenten); **jeder Benutzer wählt im Chat** unter „Modell“ (gemerkt in `kbs_benutzer.agent_modell`); zur Wahl stehen nur die angekreuzten Modelle der Anbieter, deren Schlüssel hinterlegt ist und nicht abgelehnt wird. **Schlüsselprüfung** (`lib/KiPruefung.php`): beim Speichern sowie beim Öffnen von KI-Assistenten und Einstellungen, ohne Kosten (Modellliste; bei Bedrock und Stability eine leere Anfrage). 401 oder 403 sperrt den Anbieter und zeigt in den Einstellungen „Schlüssel abgelehnt“; Netz- und Serverfehler ändern nichts. Ein gültiges Ergebnis gilt 12 Stunden, sonst wird nach 5 Minuten erneut geprüft. Beim Nachrüsten wandert der frühere Einzelzugang (`agent_anbieter/url/schluessel`) in die neue Tabelle. Im Export fehlen die Schlüssel. Technik: `lib/KiModelle.php` (Zugänge, Auswahl, Client je Modell-ID), `lib/KiAnbieter.php` (Katalog), `lib/KiClient.php` (OpenAI-kompatible Chat-Completions mit Werkzeugaufrufen, übersetzt das interne Nachrichtenformat), `lib/KiModell.php` (Schnittstelle). Arbeitet **nur im lokalen Umfeld**: Volltextsuche in den Daten der eigenen Organisation (`lib/Suche.php`), Kontakte, CRM, Rechnungen, Projekte, FIBU-Kennzahlen und die eingebaute Hilfe zur Suite (`lib/SuiteHilfe.php`); keine Websuche, Server-Werkzeuge der API werden nie mitgeschickt, Fragen ohne Bezug lehnt er ab (Ausnahmen: Baustein „Websuche“ sowie Claude direkt für die Organisation des Betreibers, siehe **KI-Assistent-Bausteine**). Legt Aufgaben und Notizen **nur nach Freigabe im Browser** an. **Sprachausgabe:** Lautsprecher-Knopf an jeder Antwort und Schalter „Antworten automatisch vorlesen“. Standard ist die **Open-Source-Stimme „Thorsten medium“ mit Piper im Browser** (`assets/js/piper-stimme.js`): Lautwandler piper-phonemize/espeak-ng und ONNX Runtime Web als WebAssembly, Stimme und alle Bausteine nur vom eigenen Server unter `assets/stimme/` (rund 88 MB, beim ersten Vorlesen mit Fortschrittsanzeige geladen und im Cache Storage des Browsers gespeichert; Abschnitte werden nacheinander berechnet, der nächste schon während der aktuelle läuft; kein Text verlässt das Gerät). Bereitstellen nach `npm install` mit `PIPER_STIMME=…/de_DE-thorsten-medium.onnx npm run stimme`; die großen Dateien stehen nicht im Git, den Ordner `assets/stimme/` mit hochladen (Lizenzen in `LIZENZEN.txt`, espeak-ng unter GPL-3.0). CSP erlaubt dafür `'wasm-unsafe-eval'`. Alternativ wählt jeder Benutzer unter dem Eingabefeld eine Stimme des Geräts (Web Speech API, nur `localService`; gemerkt im Browser). **Spracheingabe:** Mikrofon-Knopf neben „Senden“ – nur mit Spracherkennung auf dem Gerät (`SpeechRecognition` mit `processLocally`, deutsches Sprachpaket wird beim ersten Mal per `SpeechRecognition.install()` geladen, z. B. im aktuellen Chrome); Browser, die nur über einen Online-Dienst erkennen, bekommen keinen Knopf bzw. einen Hinweis. Das Erkannte wird nach dem Sprechen automatisch gesendet |
| **Marketing** | E-Mail-Reachouts per KI-Agent (`marketing/`, nur zusammen mit Kontakte – `Apps::BRAUCHT`). **Kampagne** mit Name, Briefing für den Agenten, optional Vorlage mit Platzhaltern (`{anrede}`, `{vorname}`, `{nachname}`, `{name}`, `{firma}`, `{position}`, `{organisation}`), Follow-up nach 1–60 Tagen und Öffnungs-Tracking (nur mit Einwilligung). **Empfänger** aus den Kontakten (mit E-Mail) oder per **CSV-Import** (`lib/MarketingCsv.php`: Semikolon/Komma/Tab, UTF-8 oder Windows-1252, Spalten über die Kopfzeile, Pflicht „E-Mail“; neue Adressen werden Kontakte samt Firma, vorhandene genutzt; höchstens 500 Empfänger je Kampagne). **Entwürfe:** Mit „Mit KI-Modell“ schreibt der **KI-Assistent im Marketing-Wrapper** (`lib/MarketingAgent.php`) je Empfänger einen persönlichen Entwurf – derselbe Agent mit Anbieter, Schlüssel und Modell aus Einstellungen → KI-Assistent und seinen lesenden Werkzeugen (`kontakte_suchen`, `organisation_durchsuchen`, `crm_uebersicht`, `suite_hilfe` über `Agent::ausfuehren()`), dazu eine Marketing-Rolle und das Werkzeug `entwurf_speichern`; schreibende Werkzeuge sind gesperrt, gesendet wird nichts. Auch Vorlagen für Erstmail und Follow-up kann er schreiben. Im lokalen Modus entstehen die Entwürfe aus der Vorlage. Entwürfe einzeln prüfen, bearbeiten oder auslassen (Vorschau, dann Kampagne). **Versand** erst nach Bestätigung der Einwilligung (§ 7 UWG) in Schritten zu 10 über das **Postfach der Organisation** (Marketing → Postfach, nur Admins; SMTP mit STARTTLS/SSL, Ports 587/465/993/25/2525; „Testnachricht an mich“ speichert vorher die Angaben im Formular; sperrt der Webspace ausgehende SMTP-Verbindungen und steht `MAIL_MODUS` auf `mail` oder `auto`, geht die Mail über `mail()` des Webspace mit der Absenderadresse der Organisation, keine internen Adressen, Zugang mit `Krypto` verschlüsselt in `kbs_organisationen.mkt_smtp`; `lib/MarketingMail.php` mit PHPMailer aus `lib/PHPMailer`, Mail-Vorlage der Organisation (`GeschaeftsMail`) mit Signatur dessen, der die Kampagne angelegt hat, und Abmeldelink; im `MAIL_MODUS` `datei` landen die Mails in `daten/test-mails/`). **Danach:** Eintrag „E-Mail“ im CRM-Verlauf des Kontakts; **Abmeldelink** (`mkt-abmelden.php`, Bestätigung per Knopf, One-Click nach RFC 8058 über `List-Unsubscribe`/`List-Unsubscribe-Post`) setzt die Adresse auf die **Sperrliste** der Organisation (`kbs_mkt_sperrliste`, Abgleich über HMAC); Zählpixel `mkt-pixel.php` nur bei Tracking; je Empfänger „Antwort erhalten“ (beendet das Follow-up, CRM-Verlauf) und „Verkaufschance“ (CRM). **Follow-ups** verschickt `php bin/marketing-followups.php` (**täglich per Cron**) an alle ohne Antwort und ohne Abmeldung, genau einmal. Tabellen `kbs_mkt_kampagnen`, `kbs_mkt_empfaenger`, `kbs_mkt_sperrliste` (Texte und Adressen verschlüsselt), Logik in `lib/Marketing.php`, JSON-Schnittstelle `marketing/api.php`, Oberfläche `assets/js/marketing.js` **Bestandskunden ansprechen** (nur Pilotorganisationen, siehe eigener Abschnitt unten) |
| **Mitglieder** | Mitgliederverwaltung für Vereine (`mitglieder/`, `lib/Mitglieder.php`, Tabelle `kbs_mitglieder`, **nur im Paket „Vereinsverwaltung“** – nicht einzeln wählbar, ohne eigenen Preis, freigeschaltet genau dann, wenn das Paket gebucht ist, `Apps::NUR_IM_PAKET`): Mitgliedsnummer (eindeutig je Organisation, leer = nächste freie Zahl), Anrede, Name, Geburtsdatum, Kontakt, Anschrift, Mitgliedsart (aktiv, passiv, Jugend, Ehren, Förder), Eintritt und Austritt (Ausgetretene bleiben gespeichert, Filter „Status“), Beitrag mit Turnus (monatlich bis jährlich) und Zahlart (Überweisung, SEPA-Lastschrift mit Pflicht zu IBAN und Mandatsreferenz, bar). **Standardbeiträge** je Mitgliedsart (Betrag und Turnus) pflegt ein Administrator unter Einstellungen → „Mitgliedsbeiträge“ (`einstellungen/beitraege.php`, Tabelle `kbs_mitglieder_beitraege`, nicht verschlüsselt): beim neuen Mitglied per `assets/js/mitglied-beitrag.js` vorgeschlagen, serverseitig und im CSV-Import eingesetzt, wenn kein Beitrag angegeben ist (`Mitglieder::mitStandardbeitrag()`); bestehende Mitglieder bleiben unverändert. Kennzahlen: Mitglieder je Art, Beiträge pro Jahr, Lastschriften, Ausgetretene; CSV-Export der gefilterten Liste (Semikolon, UTF-8 mit BOM, Schutz vor Formel-Einschleusung). **CSV-Import** (`mitglieder/import.php`, `lib/MitgliederImport.php`): Semikolon/Komma/Tab, UTF-8 oder Windows-1252, Spalten über die Kopfzeile (Pflicht Nachname oder „Name“, der in Vor- und Nachname geteilt wird), freie Bezeichnungen für Mitgliedsart, Turnus und Zahlart werden übersetzt; Vorschau mit Status je Zeile (wird angelegt / schon vorhanden über die Mitgliedsnummer / Fehler mit Grund), angelegt wird erst nach Bestätigung, ohne Nummer die nächste freie Zahl; die Vorschau liegt verschlüsselt in der Sitzung; Vorlage zum Herunterladen, der eigene Export lässt sich wieder einlesen. Personenbezogene Felder, IBAN, Mandat und Beitrag verschlüsselt (Tresor), im Organisations-Export enthalten **Import** (`mitglieder/import.php`, `lib/MitgliederImport.php`, `lib/MitgliederDateien.php`, `lib/MitgliederKi.php`): CSV, XLSX, DOCX, PDF, PNG, JPG → Vorschau → Bestätigung, höchstens 3000 Mitglieder und 10 MB je Datei (CSV 2 MB). CSV sowie XLSX-/DOCX-Tabellen mit Kopfzeile „Nachname“ oder „Name“ liest die Suite selbst (XLSX und DOCX ohne Composer und ZipArchive). PDF, Bilder und Office-Dateien ohne solche Tabelle liest ein KI-Modell: alle eingerichteten außer reinen Chat-Anbietern (Bildmodelle), Administratoren wählen vor dem Import, sonst Standardmodell; Scans und Bilder nur Claude (Bedrock, Anthropic); ohne KI-Modell Meldung. Zeilen mit falscher IBAN-Prüfziffer aus der KI werden nicht übernommen. |
| **Fahrtenbuch** | Fahrzeuge, Fahrer und Fahrten (`fahrtenbuch/`, `lib/Fahrtenbuch.php`, Tabellen `kbs_fahrzeuge`, `kbs_fahrer`, `kbs_fahrten`; Teil des **Kompletten Pakets**, **nicht in der Vereinsverwaltung**). Admins pflegen Fahrzeuge (Privatfahrzeug oder Firmenwagen, km-Stand zu Beginn) und Fahrer (Unternehmer oder Arbeitnehmer, optional mit Benutzer verknüpft). Fahrten mit Datum, km Beginn/Ende, Start, Ziel, Zweck, Geschäftspartner, Dienst- oder Privatfahrt. Das Fahrtenbuch **rechnet und bucht nichts**; Kilometergeld läuft über die App Reisekosten, abgerechnete Fahrten sind gesperrt. Beträge früherer Fahrten (samt Buchungen in `kbs_fahrten.buchungen`) bleiben erhalten. Filter, Kennzahlen je Jahr/Monat, CSV-Export. Angaben verschlüsselt (Tresor), im Organisations-Export enthalten |
| **Reisekosten** | Abrechnung mit Belegen und Freigabe (`reisekosten/`, `lib/Reisen.php`, `ReiseRechner`, `ReiseAblauf`, `ReiseBuchung`, `ReiseAblage`, `ReiseBelege`, `ReiseKi`; Tabellen `kbs_reise*`; in **beiden Paketen**). Mitglieder sehen nur eigene Reisen; Admins auch fremde, erfassen für Personen ohne Anmeldung und geben frei (auch die eigene, im PDF vermerkt). Posten: Belegkosten, Kilometergeld, Verpflegungs- und Übernachtungspauschale, Übernahme aus dem Fahrtenbuch. Freigabe bucht (EÜR erst bei Zahlung) und legt PDF samt Belegen ins Archiv; Aufheben storniert. Erstattung nur als Vermerk mit IBAN und Verwendungszweck, keine Überweisung. Belege verschlüsselt in `daten/reise-belege`. KI-Auslesen mit dem Modell der Organisation; der Assistent hat kein Werkzeug auf Reisedaten |
| **Personal** | Mitarbeiter, Urlaub und Abwesenheiten, Lohn, Dokumente und Fristen (`personal/`, `lib/Personal.php`, `lib/PersonalDokument.php`, Tabellen `kbs_personal_einstellungen`, `kbs_mitarbeiter`, `kbs_abwesenheiten`, `kbs_lohnlaeufe`, `kbs_personal_dokumente`, `kbs_personal_erinnert`; Teil **beider Pakete**). **Mitarbeiter** (Administratoren): Stammdaten verschlüsselt (Name, Anschrift, IBAN, Position, Abteilung, Bruttogehalt, Notiz), Personalnummer (leer = nächste freie), Vertragsart, Wochenstunden, **Arbeitstage der Woche**, Jahresurlaub, Eintritt, Probezeit, Befristung, Austritt; Löschen nur ohne Lohnwerte (sonst Austritt). Verknüpfung mit einem Benutzer = **Selbstbedienung**: „Mein Bereich“ mit Urlaubskonto, eigenen Abwesenheiten (Storno vor Beginn) und freigegebenen Dokumenten. **Abwesenheiten**: Urlaub, Krankheit, Kind krank, Sonderurlaub, Fortbildung, unbezahlt, Überstundenabbau, von–bis mit halben Tagen; gezählt werden Arbeitstage ohne **gesetzliche Feiertage des Bundeslands** (`Personal::feiertage()`, Ostern nach Meeus, Bayern mit Mariä Himmelfahrt); Mitarbeiter beantragen (Urlaub nur bis zum verfügbaren Rest), Administratoren genehmigen/lehnen ab (Mail an Admins bzw. Mitarbeiter im Stil der Organisation) und tragen alles direkt ein; Überschneidungen werden abgelehnt; Monatsraster Mitarbeiter × Tage. **Urlaubskonto**: Anspruch anteilig nach vollen Monaten (§ 5 BUrlG, ab 0,5 aufgerundet), kein automatischer Übertrag. **Lohnlauf** (`personal/lohn.php`): Werte aus der externen Lohnabrechnung (Brutto, Lohnsteuer inkl. Soli/KiSt, SV-AN, SV-AG; verschlüsselt), Netto berechnet, Vorschlag aus Vormonat bzw. Gehalt; Buchung zum Monatsletzten bei freigeschalteter FIBU – EÜR Ausgabe „Personalkosten“ (Brutto + SV-AG), Doppik Gehälter 4120/6020 + gesetzl. soziale Aufwendungen 4130/6110 an Verb. Lohn-/Kirchensteuer 1741/3730, Verb. soziale Sicherheit 1742/3740 und Verb. Lohn und Gehalt 1740/3720 (`Kontenrahmen::KONTEN`); Änderung storniert und bucht neu, Löschen storniert. **Dokumente**: PDF/JPG/PNG/WebP bis 10 MB, Bilder ohne Metadaten, verschlüsselt unter `daten/personal/`, optional „gültig bis“ und für den Mitarbeiter sichtbar; im Organisations-Export enthalten, beim Löschen der Organisation entfernt. **Fristen** (Vorlauf einstellbar): Probezeit- und Vertragsende, Geburtstage, Dienstjubiläen (5, 10, …), ablaufende Dokumente – in der App, auf der Übersicht (Karte „Personal: Anträge und Fristen“) und als tägliche Sammelmail (`bin/personal-fristen.php`, jede Frist einmal). Export der Mitarbeiterliste als CSV und PDF ohne Gehalt und IBAN (`personal/export.php`, `Personal::pdf()`, berücksichtigt Status und Abteilung der Liste, Dateiname mit Organisations-ID). Kein KI-Assistent-Werkzeug für Personaldaten (nur Hilfe) **Import** (`personal/import.php`, nur Administratoren): Mitarbeiterliste aus CSV, XLSX, DOCX, PDF, PNG oder JPG (`lib/PersonalDateien.php`, `lib/PersonalImport.php`, `lib/PersonalKi.php`; Excel-, Word- und Bildleser teilt sie mit dem Mitglieder-Import): Tabellen mit Kopfzeile ohne KI, alles andere liest ein KI-Modell; Vorschau mit Status je Zeile, Prüfung mit den Regeln des Formulars (`Personal::mitarbeiterPruefen`), Workflows „Mitarbeiter angelegt“ laufen beim Import nicht. |
| **Einstellungen** | Profil mit Profilbild (rund in der Menüleiste und in der Benutzerliste; PNG/JPG/WebP bis 2 MB, EXIF/XMP/Textblöcke entfernt, mit GD auf 256 × 256 zugeschnitten, verschlüsselt in `daten/profilbilder/`, ausgeliefert nur an die eigene Organisation über `profilbild.php`) und Passwort; für Admins: Stammdaten, Thema und Logo, Benutzer und Rollen, KI-Assistent-Zugang. **Neue Benutzer** (`einstellungen/benutzer.php`, `Benutzer::einladen()`): der Admin gibt nur Name, E-Mail, Benutzername und Rolle an; die Suite erzeugt ein zufälliges Erstpasswort (16 Zeichen, `PasswortNeu::erzeugen()`), speichert es nur als Hash mit `kbs_benutzer.passwort_wechseln = 1` und schickt eine Willkommensmail im Design der Suite (`MailVorlage`, von noreply) mit Organisations-ID, Benutzername und Erstpasswort; scheitert der Versand, wird der Benutzer nicht angelegt. Nach der Anmeldung mit dem Erstpasswort leitet `anmeldungPflicht()` jede Seite auf `passwort-festlegen.php` um, bis ein eigenes Passwort (nicht das Erstpasswort) gespeichert ist. **Höchstzahl aktiver Benutzer je Organisation** (`kbs_organisationen.max_benutzer`, Standard 20 = `Benutzer::STANDARD_MAX`, geprüft beim Anlegen und beim Wieder-Aktivieren; inaktive zählen nicht); der Plattform-Administrator ändert sie je Organisation in der Plattform-Verwaltung (Feld „Höchstzahl Benutzer“, 1 bis 999, `Benutzer::maxBenutzerSetzen()`; Senken unter die aktuelle Zahl lässt bestehende Benutzer aktiv, sperrt aber neue). **Benutzer bearbeiten** (`einstellungen/benutzer-bearbeiten.php`, Klick auf den Namen in der Liste, `Benutzer::aendern()`): Name, E-Mail, Benutzername (eindeutig), Rolle und Status, **nicht das Passwort**; dazu die **Apps je Benutzer**: angehakt sind standardmäßig alle für die Organisation freigeschalteten Apps, nicht angehakte stehen in `kbs_benutzer.apps_gesperrt`. Die Sperre gilt nur für die Rolle „Mitglied“ (Administratoren dürfen immer alles) und wirkt über `Apps::mitBenutzer()` überall, wo `Apps::an()` fragt: Menü und Übersicht (`anmeldungPflicht()` liefert die Organisation aus Sicht des Benutzers), zentrale Seitensperre `appSperrePruefen()` (eigene Meldung „für dich nicht freigegeben“, JSON 403) und KI-Assistent (`Agent::org()`: Werkzeuge, Suche, Hilfe); Apps mit Voraussetzung (Agile Projekte → Projekte, Marketing → Kontakte) fallen mit ihr weg. In der Liste zeigt das Abzeichen „eingeschränkt“ die gesperrten Apps. **Benutzer löschen** (Knopf unter „Aktiv“, mit Rückfrage, `Benutzer::loeschen()`): nicht sich selbst und nicht den letzten aktiven Administrator; leert Verweise in Fachdaten (CRM-Verantwortliche und -Aktivitäten, Aufgaben, Zeiten, Projektleitung, agile Projekte, Marketing-Kampagnen), löscht KI-Assistent-Verlauf, offene Freigaben und Profilbild, danach Abschiedsmail im Design der Suite (`Benutzer::abschiedsMail()`, von noreply); scheitert nur der Versand, bleibt der Benutzer gelöscht und die Meldung sagt es |
| **Hauptmenü** | Seitenleiste (`includes/seitenleiste.php`, Aufbau in `menue()` in `includes/funktionen.php`): **Übersicht**, Gruppen nach Fachbereich: **Finanzen** (FIBU, Bilanz und GuV bei doppelter Buchführung, Archiv, Rechnungen; die EÜR-Auswertung erreicht man in der FIBU über „EÜR“; darunter der Abschnitt **Einkauf** mit Lieferanten, Anfragen, Ausschreibungen, Bestellungen, Eingangsrechnungen, Verträgen und Ausgaben – in der Seitenleiste eine eigene Kategorie, Menüeintrag mit Pfad `null`), **Vertrieb** (CRM), **Marketing** (eigener Eintrag ohne Klappe), **Arbeit** (Projekte, Fahrtenbuch, Reisekosten, Personal; agile Projekte unter Projekte), **Werkzeuge** (Taschenrechner, Tabellenkalkulation, Notizblock, To-Do-Liste und Kalender, in jeder Organisation, auch bei Vereinen), **Workflows** (Kategorie Automatisierung: mit CRM und Rechnungen, für Administratoren immer, sonst mit einer App, zu der eigene Workflows gehören können – `workflowsMenueSichtbar()`) und **KI-Assistent** (immer). Bei gebuchter Vereinsverwaltung stattdessen nur Übersicht, Kategorie **Vereinsverwaltung** (Mitglieder, FIBU mit Bilanz/GuV bzw. EÜR-Auswertung, Archiv – falls dazugebucht –, Kontakte, Projekte, Rechnungen, Personal), **Workflows** und KI-Assistent – Finanzen, Vertrieb und Arbeit entfallen. Bei den Workflows gibt es im Verein nur die Auslöser der Apps des Pakets (`WorkflowKatalog::imPaket()`), also keine zu CRM, Marketing, Einkauf, Fahrtenbuch und agilen Projekten. Nur Apps, die der Benutzer nutzen darf; leere Gruppen entfallen. Die Kategorie der geöffneten Seite ist aufgeklappt (`menueAktiv()`); mobil dieselben Gruppen mit Überschriften im „Menü“ der Kopfzeile |
| **Support** | Link „Support“ in der Kopfzeile für alle Benutzer und in der Plattform-Verwaltung (`support.php`, `lib/Support.php`): Telefon 0171 9467240, E-Mail kbs-support@hsc-sa.de und Formular (Thema, Betreff, Anliegen, optional Rückruf). Die Anfrage geht im Design der Suite an kbs-support@hsc-sa.de (Reply-To = Absender, Vorgangsnummer `SUP-JJJJMMTT-XXXX`, mit Organisation und Rolle, ohne Fachdaten); der Absender bekommt eine Bestätigung. Höchstens 5 Anfragen je Sitzung und Stunde. Empfänger für Tests überschreibbar mit `SUPPORT_AN` |

## E-Rechnung

Ausgangsrechnungen gehen auf Wunsch zusätzlich als **XRechnung 3.0.2** (CII-XML) neben dem PDF raus (`lib/ERechnungXml.php` erzeugt die Datei, `lib/ERechnungDaten.php` prüft die Pflichtangaben und hält den Stammdatenstand, `lib/ERechnung.php` verbindet beides mit der Rechnung). Versendet wird kein ZUGFeRD; empfangen werden XRechnung und ZUGFeRD (siehe unten).

- **Wer:** Häkchen „Erhält E-Rechnungen“ am Kontakt (bei Behörden zusätzlich die Leitweg-ID); beim Senden änderbar. Neue Kunden der Plattform-Abrechnung haben es von selbst.
- **Wann:** Das XML entsteht beim Stellen und liegt verschlüsselt an der Rechnung und im Archiv. Fehlen Angaben, nennt die Meldung sie samt Ort, und nichts wird gestellt bzw. gesendet. Eine früher gestellte Rechnung lässt sich nach Bestätigen der Angaben nachträglich versehen, wenn die Anschrift noch übereinstimmt.
- **Pflichtangaben der Organisation:** Anschrift, Steuernummer oder USt-IdNr., **Telefon**, E-Mail und **IBAN**.
- **Storno:** Wurde die E-Rechnung schon versendet oder heruntergeladen, entsteht eine Stornorechnung mit eigener Nummer.
- **Plattform-Abrechnung:** Fehlen Angaben, wartet die betroffene Rechnung ohne Fehlversuch, und der Betreiber erhält eine Mail.
- **Empfang:** zwei Wege, beide ohne KI – Eingangsrechnungen → „Rechnung hochladen“ (XML in den Schreibweisen CII und UBL oder PDF mit eingebettetem CII-XML, also ZUGFeRD/Factur-X) und am PDF- oder E-Rechnungs-XML-Anhang in Kommunikation der Knopf „Als Eingangsrechnung übernehmen“ (`eingangsrechnungen/aus-mail.php`; nur bei freigeschalteter App und vollständig geladener Mail). Das Postfach wird nicht automatisch abgerufen. `lib/ERechnungLeser.php` liest die Datei, `lib/ERechnungUebernahme.php` füllt „Rechnung erfassen“; gespeichert wird erst nach Prüfen. Ohne Lieferantentreffer (USt-ID, sonst Name) wird der Lieferant auf Wunsch beim Speichern angelegt. Jede hochgeladene Rechnungsdatei (auch PDF ohne XML und Bild) liegt an der Rechnung und wird bei aktiver App „Archiv“ beim Eintragen dort abgelegt, derselbe Inhalt nur einmal. Nur mit der App „Eingangsrechnungen“ (Komplettes Paket).
- **Mehrere Steuersätze:** 19, 7 und 0 % je Rechnung (Spalte `kbs_einkauf_eingangsrechnungen.steuer`, auch von Hand über „Mehrere Steuersätze“); beim Bezahlen wird die Vorsteuer je Satz gebucht.
- **Nicht übernommen:** unter anderem Gutschriften, negative Beträge, andere Währungen als Euro, andere Steuersätze als 0/7/19 %, Anzahlungen und Summen oder Steuerbeträge, die um mehr als 2 Cent nicht passen. Das Formular nennt den Grund, die Datei bleibt erhalten. Ein PDF ohne XML oder ohne Steueraufschlüsselung (z. B. ZUGFeRD MINIMUM) wird wie ein normales PDF behandelt.
- **Hochladen auf den Server (Reihenfolge für Versand und Empfang, Dateien in `upload-liste-hetzner.md`):**
  1. Die `kbs_`-Tabellen der Server-Datenbank sichern.
  2. `schema.sql` und alle übrigen neuen und geänderten Dateien hochladen.
  3. `lib/Db.php` **zuletzt** hochladen.
  4. Eine beliebige Seite der Suite aufrufen: Bei neuem `SCHEMA_STAND` legt `Db::aktualisieren()` die neuen Spalten von selbst an.

  Nur als Ersatzweg (mit Kommandozeile auf dem Server): `KBS_KONFIG=server php bin/db-aufbauen.php --ohne-datenbank`.
- **Prüfen:** `php tests/xrechnung-beispiele.php <Ordner>` schreibt Beispieldateien (CII; die handgeschriebenen UBL-Dateien liegen in `tests/daten/`) für den [KoSIT-Validator](https://github.com/itplr-kosit/validator) (braucht Java 11 oder neuer) mit der [Prüfkonfiguration XRechnung](https://github.com/itplr-kosit/validator-configuration-xrechnung). Zuletzt geprüft am 22.12.2026 (Validator 1.6.3, Konfiguration vom 31.08.2026): alle Dateien „acceptable“. Nach einer neuen XRechnung-Fassung wiederholen. Unter Windows braucht der Validator eine Eingabe aus einer Datei (`< leer.txt`).

## Wissensdatenbank

Firmenwissen als Artikel (`wissen/`, `lib/Wissen.php`, `WissenIndex.php`, `WissenText.php`, `WissenPdf.php`, `WissenDiff.php`, `WissenKi.php`; Teil **beider Pakete**; Menügruppe **Wissen**). Tabellen `kbs_wissen_kategorien`, `_artikel`, `_fassungen`, `_anhaenge`, `_verweise`, `_index`, `_protokoll`, `_einstellungen`.

- **Artikel** mit Nummer `W-0001` je Organisation, in **Kategorien** (sichtbar für alle oder nur für Administratoren). Titel, Schlagwörter und Text (Markdown, wird beim Anzeigen maskiert; Vorschau im Editor) sind mit dem Datenschlüssel der Organisation verschlüsselt. Verweise auf andere Artikel schreibt man `[[W-0012]]`.
- **Fassungen:** jede Änderung ist eine neue Fassung (Entwurf → vorgelegt → veröffentlicht → ersetzt/verworfen). **Nur Administratoren veröffentlichen**; sie geben eine vorgelegte Fassung auch mit Begründung zurück. Zwei gleichzeitige Bearbeitungen erkennt der Zähler `stand`. Die Historie zeigt alle Fassungen mit Zeilenvergleich; Administratoren stellen eine ältere Fassung wieder her.
- **Prüf-Rhythmus** je Artikel (aus, 3, 6, 12, 24 Monate) mit prüfender Person; fällige Artikel und offene Freigaben stehen unter Wissen → Prüfen, in der Seitenleiste und auf der Übersicht. Ein Artikel lässt sich als „überholt“ kennzeichnen; er bleibt über den Filter auffindbar.
- **Anhänge** liegen im **Archiv** (Quelle `wissen`, Dokumentart „Wissensunterlage“, keine Aufbewahrungsfrist; Anhang-ID = Archiv-ID, höchstens 20 je Fassung, Download über `wissen/datei.php`). Ihr Text (TXT, CSV, DOCX, XLSX, PDF – ohne ZipArchive und ohne Composer selbst ausgelesen) fließt in die Suche. **KI-Texterkennung** für Scans und Bilder ist Opt-in (Wissen → Einstellungen: aus, manuell, automatisch; nur mit Claude über Bedrock oder Anthropic, nie für Kategorien „nur Administratoren“; im Protokoll steht nie der Inhalt).
- **Suche:** Token-Index mit HMAC-Hashes statt Klartext (`kbs_wissen_index`; Wörter, Wortanfänge ab 3 Zeichen, Umlaute normalisiert), UND-Verknüpfung, Rangfolge Titel > Schlagwort > Text > Anhang, Filter nach Kategorie, Schlagwort und Zustand, markierter Auszug. Rechte wie in der Oberfläche: Mitglieder sehen weder „nur Administratoren“ noch fremde Entwürfe.
- **KI-Assistent:** lesendes Werkzeug `wissen_suchen(begriff, kategorie)` (nur mit App „Wissensdatenbank“ und für den Benutzer freigegeben): liefert veröffentlichte, nicht überholte Artikel mit Nummer, Titel, Kategorie, Auszug und Link, nie aus Kategorien „nur Administratoren“ (auch nicht für Administratoren, weil die Antwort an das KI-Modell geht); im lokalen Modus erscheinen die Treffer als Abschnitt „Wissensdatenbank“. Hilfethema „Wissensdatenbank“ in `SuiteHilfe`.
- **Bereiche:** Die Kategorien sind zugleich die Bereiche der Dokumentensuche. Sichtbarkeit `alle`, `admin` oder **„Nutzer einer App“** (`sichtbar_app`: sichtbar für Benutzer, die die gewählte App der Organisation nutzen dürfen). `Wissen::sichtbareKategorien()` ist die einzige Prüfstelle; jede Suche filtert damit schon in SQL.
- **Dokumentensuche** (Reiter **Dokumente** und **Fragen**; `lib/WissenDokumente.php`, `lib/WissenFragen.php`, `wissen/dokumente.php`, `wissen/fragen.php`, `wissen/dokumente-verarbeiten.php`, `assets/js/wissen-dokumente.js`; Tabellen `kbs_wissen_dokumente`, `_abschnitte`, `_abschnitt_index`; Entwurf `docs/superpowers/specs/2026-12-17-kbs-dokumentensuche-design.md`):
  - **Aufnehmen** (nur Administratoren): Upload (TXT, MD, CSV, DOCX, ODT, XLSX, Text-PDF; Scans nur mit KI-Texterkennung) oder „In die Dokumentensuche aufnehmen“ an einem Archiveintrag bzw. im Reiter Dokumente (Verweis, keine Kopie; Personal-, Controlling- und Wissensdateien nie). Hochgeladene Dateien liegen im Archiv (Quelle `wissen`, Wissensunterlage). Beim Laden der Liste wird mit dem Archiv abgeglichen: ein vernichteter Eintrag macht das Dokument nicht mehr durchsuchbar.
  - **Lesen ohne Cronjob:** Neue Dokumente haben Status `wartet`; der **offene** Reiter „Dokumente“ ruft `dokumente-verarbeiten.php` in Runden auf (je Dokument eine Transaktion, Abbruch hinterlässt nichts Halbes, „wird gelesen“ nach 2 Minuten gilt als abgebrochen). Bleibt der Reiter zu, bleibt das Dokument in der Warteschlange.
  - **Abschnitte:** 800–1.200 Zeichen mit 120 Zeichen Überlappung, höchstens 2.500 je Dokument, mit Seitenangabe bei PDF; Text mit dem Datenschlüssel verschlüsselt, Index wie bei den Artikeln gehasht (HMAC je Organisation, Wörter und Präfixe ab 3 Zeichen). Veröffentlichte Artikel (Titel, Text, lesbare Anhänge) werden beim Veröffentlichen ebenfalls geschnitten; ältere Artikel holt `Wissen::abschnitteNachholen()` beim Verarbeiten nach.
  - **Suche** (`WissenDokumente::abschnitteSuchen`): ein Wort genügt (ODER), Rang = beste Gewichte plus Bonus je getroffenem Wort. Grenzen: keine Wortstämme (nur Wortanfänge ab 3 Zeichen), keine Synonyme, Scans nur mit KI-Texterkennung.
  - **Fragen** (alle mit Wissen-App): ohne KI-Antwort eine Trefferliste mit Fundstelle und markiertem Auszug (die Frage verlässt das System nicht). Mit **KI-Antwort** (Einstellungen, Standard aus; nur mit eingerichtetem Modell) formuliert das Standardmodell der Organisation die Frage zu Suchwörtern um (bekommt nur die Frage) und antwortet aus den Treffern mit Quellen [1], [2]; **nur Abschnitte aus Kategorien „für alle“ gehen ans Modell**, die Textstellen stehen als Daten in der Nutzernachricht. Ohne Treffer gibt es keinen Aufruf. Das Protokoll (`frage`, `dokument_*`) hält nur Zahlen und IDs, nie Fragetext oder Antwort.
  - **Grenzen:** je Datei 25 MB und je Organisation 500 MB (Dateien, Abschnittstext, Index), im Plattform-Admin einstellbar (`kbs_plattform_einstellungen`: `wissen_max_mb_datei`, `wissen_max_mb_org`); der Server braucht `upload_max_filesize` und `post_max_size` in der Höhe der Dateigröße.
  - **Export und Löschen:** Der Datenexport enthält Dokumente (Tabelle und Archivdatei), nicht Abschnitte und Index. Nach dem Einspielen eines Exports müssten die Dokumente auf `wartet` gesetzt werden, damit sie neu gelesen werden (eine Wiederherstellung gibt es bisher nicht). Löschen der Organisation, Kündigung und Sofort-Löschung entfernen Dokumente, Abschnitte, Index und Archivdateien.
- Tests: `php tests/run.php Wissen` und `php tests/run.php AgentWissen`; Beispieldateien in `tests/dateien/wissen/` (`erzeugen.php`).

## Controlling

Menü **Controlling** mit drei Bereichen (`finanzcontrolling/`, `vertriebscontrolling/`, `projektcontrolling/`,
Logik in `lib/Controlling*.php`, gemeinsame Bausteine in `includes/controlling.php`). Entwurf:
`docs/superpowers/specs/2026-12-04-kbs-controlling-design.md`.

- **Rechte:** Anfangs nur Administratoren (`Apps::NUR_FREIGABE`, Freigabe je Benutzer in `kbs_benutzer.apps_frei`).
  Planwerte, Annahmen und interne Kostensätze ändern nur Administratoren. Ohne Zugriff auf die Quell-App (FIBU, CRM,
  Projekte …) gibt es den Bereich nicht.
- **Finanzen:** Budget je Jahr, Konto/Kategorie und Monat mit Freigabe, Soll-Ist, Liquiditätsvorschau 13 Wochen,
  Kennzahlen, offene Posten. **Vertrieb:** Umsatzziele, Prognose, Trichter (Phasenprotokoll `kbs_crm_phasen`, erst ab
  Einführung gefüllt), ABC-Kunden. **Projekte:** Nachkalkulation, Endkostenprognose, nicht abgerechnete Leistungen,
  Auslastung.
- **Ausgaben:** CSV je Auswertung; je Bereich `bericht.php` (`lib/ControllingBericht.php`): PDF mit Ampeln, Diagrammen
  und änderbarem Kommentar, Ablage im Archiv (Quelle „Controlling“, dort nur für Administratoren sichtbar).
- **KI:** „Abweichungen erklären“ schickt nur die fertigen Summen ans Modell – ohne Personentabellen, Kunden- und
  Projektnamen als Platzhalter. Ohne KI-Modell entsteht der Kommentar aus Regeln. Der KI-Assistent liest mit
  `controlling_auskunft` (nur lesend, je Bereich nach Rechten; mit Namen wie seine anderen Werkzeuge); der lokale Modus
  verweist auf die Seiten.
- **Daten:** Tabellen `kbs_ctl_*`; Planwerte, Ziele und Kostensätze sind verschlüsselt und im Datenexport enthalten.

### Controlling – Simulation

Reiter **Simulation** in jedem Bereich (`*/simulation.php`; Rechenkern `lib/Simulation.php`, Modelle
`lib/ControllingSimulation.php`, Diagramme als serverseitiges SVG in `lib/Diagramm.php`). Entwurf:
`docs/superpowers/specs/2026-12-06-kbs-controlling-simulation-design.md`.

- **Modelle:** Finanz – Liquidität der nächsten 13 Wochen (Zahlungsausfall, Zahlungsverzug, Betragsstreuung) mit
  Tiefststand und Wahrscheinlichkeit unter dem Mindestbestand. Vertrieb – Jahresumsatz aus bisherigem Umsatz und
  Chancen (Abschluss je Wahrscheinlichkeit, Wert- und Terminstreuung) gegen das Jahresziel. Projekt – Endkosten und
  Endtermin je Projekt aus Kostenindex und Fortschritt, mit Ampelübersicht.
- **Streuungen** werden aus den eigenen Daten geschätzt (mindestens 5 Vergleichswerte), sonst gilt eine gekennzeichnete
  Standardannahme; die Annahmen stehen unter den Diagrammen.
- **Regler:** Läufe (1.000/5.000/10.000, Standard 5.000), Unsicherheit (0,5/1/1,5), Schwelle (Umsatzziel bzw.
  Mindestbestand), Startwert; „Neu würfeln“ ändert den Startwert. Mit festem Startwert ist jedes Ergebnis
  reproduzierbar (eigener Zufall `xorshift32`, nur Ganzzahl-Rechnung). Der Tornado-Vergleich der Treiber nutzt höchstens
  1.000 Läufe; Läufe × Eingänge sind auf 2 Mio. Modellrechnungen begrenzt (Hinweis in den Annahmen).
- **Ausgaben:** CSV je Reiter; im Bericht der Abschnitt „Simulation“ mit den Standardeinstellungen; der KI-Kommentar
  bekommt Wahrscheinlichkeiten und Treiber (Namen nur als Platzhalter).
- **Grenzen:** Nichts wird gespeichert, keine eigenen Rechte oder Tabellen. Die Aussage ist so gut wie die Daten und
  Annahmen. Es ist keine Garantie.

## Eigene Workflows

Neben dem festen Workflow „Chance gewonnen → Rechnung“ (`lib/Workflows.php`) gibt es frei definierbare Workflows aus einem festen Katalog (`lib/WorkflowKatalog.php`; Definitionen `lib/WorkflowDefinitionen.php`, Ausführung `lib/WorkflowEngine.php`, Auslöser `lib/WorkflowAusloeser.php`, Oberfläche unter `workflows/`). Entwürfe: `docs/superpowers/specs/2026-11-29-eigene-workflows-design.md`, `docs/superpowers/specs/2026-12-05-workflow-ausloeser-paket1-design.md` (weitere Auslöser) und `docs/superpowers/specs/2026-12-05-workflow-schritte-paket2-design.md` (weitere Schritte).

- **Auslöser:** Verkaufschance gewonnen (Ereignis, Bereich `crm`), Rechnung überfällig (`rechnungen`), Kündigungsfrist eines Vertrags rückt näher (`vertraege`, Parameter `tage`, Standard 30), Bestellung im Lieferverzug (`bestellungen`), Eingangsrechnung wird fällig (`eingangsrechnungen`, Parameter `tage`, Standard 3), Rechnung bezahlt (Ereignis beim Verbuchen der Zahlung, `rechnungen`), Skontofrist läuft ab (unbezahlt, `eingangsrechnungen`, `tage`, Standard 2), Nächster Schritt einer Chance überfällig (Chance weder gewonnen noch verloren, `crm`), Aufgabe überfällig und Meilenstein überfällig (nur geplante oder aktive Projekte, `projekte`), Probezeit oder Vertragsende rückt näher (`personal`, `tage`, Standard 30).
- **Anlass:** Zeitauslöser legen je Definition, Bezug und Anlass höchstens einen Lauf an (Spalte `anlass`). Bei Skonto, nächstem Schritt, Aufgabe, Meilenstein und Personalfrist ist der Anlass der Termin – ein neuer Termin ergibt einen neuen Lauf, ein noch offener alter bleibt stehen und lässt sich verwerfen; bei den übrigen ist er leer (ein Lauf je Datensatz). Beim Einschalten entstehen Läufe für alle schon zutreffenden Datensätze.
- **Personaldaten:** Läufe zu „Probezeit oder Vertragsende“ sehen, führen aus und verwerfen nur Administratoren; der Bereich ist fest `personal`, „Notiz am Kontakt“ gibt es dort nicht. Der Schritt „Aufgabe anlegen“ macht den Namen für alle sichtbar, die das Projekt sehen.
- **Schritte** (höchstens 10 je Definition; welche zu welchem Auslöser passen, steht im Katalog, der Editor bietet nur diese an). Nichts davon geschieht ohne „Workflow ausführen“; der Cron legt nur Läufe an und versendet nie etwas – gesendet wird nur beim Ausführen eines geprüften Laufs.
  - **Hinweis**, **Notiz am Kontakt** (App Kontakte), **E-Mail-Entwurf** (wird nicht gesendet, der Text steht als Meldung am Schritt).
  - **Aufgabe anlegen** (App Projekte): Projekt und Titel, freiwillig „fällig in Tagen“ (0–365, ab Ausführung), zuständige Person und Priorität. Ohne Angaben: ohne Fälligkeit, zuständig ist, wer ausführt, Priorität „normal“.
  - **E-Mail senden**: Betreff und Text aus der Vorlage; im Lauf sind Empfänger (vorgeschlagen aus dem Bezug), Betreff und Text änderbar, ohne das Häkchen „Diese Mail senden“ wird der Schritt übersprungen. Genau eine Adresse, ohne Anhänge, über das Postfach der Organisation; Verlaufseintrag an Chance oder Kontakt. Die Eingaben werden vor der Ausführung verschlüsselt in `kbs_workflow_schritte.eingabe` gespeichert und stehen nach einem Fehler wieder in den Feldern; erledigte Schritte werden nicht wiederholt, eine Mail geht also nicht zweimal raus.
  - **Interne Benachrichtigung**: Systemmail der Suite an einen aktiven Benutzer mit Link zum Lauf; bei Personaldaten nur an Administratoren (beim Speichern und beim Ausführen geprüft).
  - **Nächsten Schritt an der Chance setzen** (App CRM, Auslöser mit Verkaufschance): Text und „fällig in Tagen“, der bisherige Stand kommt in den Verlauf. Einschränkung: Bei gewonnenen oder verlorenen Chancen erscheint der Schritt nicht in den offenen Listen, und der Auslöser „Nächster Schritt überfällig“ greift dort nicht.
  - **Rechnungsentwurf anlegen** (App Rechnungen; Verkaufschance, Rechnung, Aufgabe, Meilenstein): eine Position, Empfänger ist der Kontakt des Bezugs, Betrag bei Chancen freiwillig (leer = Wert der Chance). Hat die Chance schon eine Rechnung, entsteht keine zweite. Gestellt wird von Hand.
- **Platzhalter** je Bezug: Chance `{titel} {firma} {wert}`, Rechnung `{nummer} {empfaenger} {betrag} {faellig}`, Vertrag `{titel} {lieferant} {kuendigen_bis}`, Bestellung `{nummer} {lieferant} {liefertermin} {verzug_tage}`, Eingangsrechnung `{nummer} {lieferant} {betrag} {faellig} {skonto_bis} {skonto}`, Aufgabe `{titel} {projekt} {faellig} {zustaendig}`, Meilenstein `{titel} {projekt} {termin}`, Mitarbeiter `{name} {frist} {termin}`; Chance zusätzlich `{naechster_schritt} {termin}`, Rechnung zusätzlich `{bezahlt_am}`. Andere Platzhalter lehnt `WorkflowDefinitionen::pruefen()` ab; Werte werden genau einmal eingesetzt.
- **Rechte:** Definitionen anlegen, ändern, ein- und ausschalten und löschen dürfen nur Administratoren (neue Definitionen sind inaktiv). Läufe prüfen und ausführen darf, wer die App des Bereichs nutzen darf (Ausnahme „Probezeit oder Vertragsende“: nur Administratoren). Wer den Lauf sehen darf, darf ihn ausführen und damit auch die Mails und Benachrichtigungen senden; die App, die ein Schritt braucht, muss für ihn freigeschaltet sein.
- **KI-Assistent:** Administratoren können im KI-Assistenten (nur mit KI-Modell) einen Workflow beschreiben; das schreibende Werkzeug `workflow_vorschlagen` legt nichts selbst an, sondern erzeugt eine Freigabe (`kbs_agent_freigaben`) mit Name, Auslöser, Bereich und Schrittliste samt Festlegungen. Er kennt alle Schritte außer der internen Benachrichtigung (er hat keine Liste der Teammitglieder) und wählt keine zuständige Person. Erst nach Bestätigung im Browser entsteht die Definition – inaktiv, mit der vollen Prüfung von `pruefen()`; die Rolle wird bei der Ausführung erneut geprüft. Eingeschaltet wird sie unter Workflows → Definitionen. Der Marketing-Agent kennt das Werkzeug nicht.
- **Vorlagen:** `lib/WorkflowVorlagen.php` legt für jede Organisation von achtunddreißig Vorlagen je eine eigene, **inaktive** Kopie an (Zahlungserinnerung bei überfälliger Rechnung, Dank für die Zahlung, Nachfassen bei überfälligem nächstem Schritt, Kündigungsfrist eines Vertrags, Eingangsrechnung wird fällig, Skontofrist nutzen, Nachfrage bei Lieferverzug, Projekt anlegen bei gewonnener Chance, Abschlussmail bei abgeschlossenem Kundenprojekt, Bestellmail bei Freigabe, Rückfrage bei Abweichung im 3-Wege-Abgleich, Onboarding bei neuem Mitarbeiter, Probezeit oder Vertragsende vorbereiten, Antwort auf Kampagne mit Chance, Kampagnen-Auswertung, Abmeldung dokumentieren, verlorene Chance festhalten, Chance stockt in der Phase, Dankesmail bei gewonnener Chance, Projektabschluss vorbereiten, Projektampel rot, überfällige Aufgabe, überfälliger Meilenstein, Sprintende vorbereiten, überfälligen Sprint abschließen, ruhendes agiles Projekt klären, Offboarding bei Austritt, Lange Krankheit: BEM prüfen, unentschiedenen Antrag klären, Fahrtenbuch nachtragen, Fahrtenbuch-Monatsabschluss, Lücke im Kilometerstand klären, USt-Voranmeldung vorbereiten, Monatsabschluss Buchhaltung, Geschäftsjahr abschließen, Aufbewahrungsfrist abgelaufen prüfen, Integritätsprüfung durchführen, Fehler in der Integritätsprüfung klären). Die Texte stehen in Sie-Form; drei Vorlagen verwenden „E-Mail senden“ (gesendet wird nur beim Ausführen mit gesetztem Häkchen), die übrigen nur Hinweise und „Nächsten Schritt setzen“. Die Vorlagen kommen ohne Empfänger, Projekt oder Kontakt aus, weil die für alle Organisationen gleich sein müssen. Angelegt wird, sobald die zugehörige App freigeschaltet ist: beim Nachrüsten der Datenbank (`Db::nachruesten()`), beim Start und Ende des Testzeitraums und beim Speichern des Pakets (`Apps::paketeSpeichern()`). Jede Vorlage wird je Organisation **genau einmal** vergeben (Tabelle `kbs_workflow_vorlagen_vergeben`); eine gelöschte Vorlage kommt nie wieder, bestehende Kopien werden nie überschrieben. Neue Vorlage: Eintrag in `WorkflowVorlagen::VORLAGEN` und Schema-Stand anheben. Nach dem Einschalten einer Zeitauslöser-Vorlage entstehen sofort Läufe für alle schon zutreffenden Datensätze.
- **Projekte:** Schritt **Projekt anlegen** (nur Auslöser mit Verkaufschance, App Projekte; keine Felder in der Definition): Im Lauf stehen Projektname, Budget, Start und Projektleitung zum Ändern bereit, vorbelegt aus Titel, Wert und Projektstart der Chance (Leitung leer = wer ausführt). Kontakt der Chance wird Auftraggeber; Art „Kunde“, Status „geplant“, Phase „Initiierung“, Priorität „mittel“, Stundensatz 0. Hat die Chance schon ein Projekt aus einem Workflow, entsteht kein zweites. Auslöser **Kundenprojekt abgeschlossen** (Ereignis, Bereich `projekte`, Platzhalter `{name} {kontakt} {ende}`): feuert, wenn ein Projekt der Art „Kunde“ mit Kontakt in der Projektbearbeitung neu auf „abgeschlossen“ gesetzt wird (`workflowNachProjektabschluss()`), je Projekt höchstens ein Lauf.
- **Einkauf:** Auslöser **Bestellung freigegeben** (Ereignis, Bereich `bestellungen`; feuert bei Direktfreigabe bis zur Wertgrenze und bei der Freigabe durch die zweite Person, `workflowNachBestellfreigabe()` in `bestellungen/ansehen.php`; je Bestellung ein Lauf) mit den Platzhaltern `{positionen}` (nummerierte Liste, wie in der Standard-Bestellmail, `Bestellungen::positionenText()`) und `{summe}`. Schritt **Als bestellt vermerken** (nur Bestellung, App Bestellungen, keine Felder): setzt „bestellt“ nur, wenn in demselben Lauf eine Mail tatsächlich gesendet wurde und die Bestellung noch „freigegeben“ ist, sonst übersprungen. Auslöser **Abweichung beim 3-Wege-Abgleich** (Zeit, Bereich `eingangsrechnungen`, Cron): unbezahlte Eingangsrechnungen mit Bestellung und einer Abgleichswarnung (`ohne_ware`, `mehr_berechnet`, `ueber_bestellwert`, Feld `art` an den Befunden von `Bestellungen::abgleich()`); Anlass = Art der Warnung, eine neue Art ergibt einen neuen Lauf; Platzhalter `{abweichung}` bei Eingangsrechnungen.
- **Personal:** Auslöser **Mitarbeiter angelegt** (Ereignis, wie „Probezeit oder Vertragsende“ nur für Administratoren, Bereich fest `personal`, ohne Kontakt; feuert beim Neuanlegen in `personal/mitarbeiter.php` über `workflowNachMitarbeiter()`, je Mitarbeiter ein Lauf; Platzhalter `{name}` und `{eintritt}`, `{frist}` und `{termin}` sind leer). Beide Personal-Vorlagen bestehen nur aus einem Hinweis (Onboarding-Checkliste, Vorbereitung von Probezeit oder Vertragsende); „Probezeit oder Vertragsende“ ist ein gemeinsamer Auslöser, eine Vorlage kann nicht nur auf eine der beiden Fristen reagieren.
- **Marketing:** Auslöser **Antwort auf eine Kampagne erhalten** (Ereignis, nur beim ersten „Antwort erhalten“ in `marketing/kampagne.php`, nicht über „Verkaufschance anlegen“; Bezug Empfänger, Platzhalter `{name}` und `{kampagne}`), **Kampagne wurde vor einigen Tagen versendet** (Zeit über den Cron, Parameter „Tage nach Versand“, Standard 7, 1 bis 90; je Kampagne ein Lauf, nur bis 30 Tage nach Ablauf der Frist; Platzhalter `{name}`, `{gesendet_am}`, `{auswertung}` = Zahlen zu gesendet, Antworten, Abmeldungen, Versandfehlern, Öffnungen nur bei Tracking) und **Abmeldung von Marketing-Mails** (Ereignis aus `Marketing::abmelden`, öffentlich ohne Benutzer, nur bei der ersten Abmeldung). Neuer Schritt **Verkaufschance anlegen** (Bezug Empfänger, App CRM; Titel, Wert und Verantwortliche im Lauf änderbar, Phase „Neu“; keine zweite Chance zum selben Empfänger, ohne Kontakt Fehler mit Hinweis). Nur in Pilotorganisationen: Auslöser **Bestandskunden vorschlagen** (`marketing_bestandskunden`, monatliche Prüfung über den Cron). Er wird mit dem Pilotschalter angelegt bzw. umgeschaltet; der KI-Assistent schlägt ihn nicht vor.
- **Vertrieb (CRM):** Auslöser **Verkaufschance verloren** (Ereignis, beim ersten Setzen der Phase „Verloren“ auf Chance-Seite, Board und Bearbeiten; je Chance ein Lauf) und **Chance steht lange in derselben Phase** (Zeit über den Cron, Parameter „Tage in der Phase“, Standard 30, 1 bis 365; nur offene Chancen; Zeitpunkt des Phasenwechsels aus `kbs_crm_phasen`, bei Altbestand das Anlegedatum; Anlass `p<Nr>:JJJJ-MM-TT`, also je Chance und Phasenwechsel ein Lauf). Neue Platzhalter `{phase}` und `{tage}` (nur beim zweiten Auslöser gefüllt). Eine Wiedervorlage über „Nächster Schritt“ taugt bei verlorenen Chancen nicht: Der Schritt erscheint dort nicht in den offenen Listen.
- **Projekte (Auslöser):** **Projektende rückt näher** (Zeit über den Cron, Parameter „Tage vorher“, Standard 14, 1 bis 365; nur Projekte mit Status „Aktiv“ und Enddatum, Anlass = Enddatum, ein verschobenes Ende gibt also einen neuen Lauf) und **Projektampel auf Rot** (Ereignis aus `projekte/bearbeiten.php`, je Ampel Gesamt, Termine, Kosten oder Qualität, die neu auf Rot steht, ein Lauf; Anlass `<g|t|k|q>:Datum`, Platzhalter `{ampel}`). Zu den schon vorhandenen Auslösern „Aufgabe überfällig“ und „Meilenstein überfällig“ gibt es jetzt Vorlagen. Beim Einschalten entsteht sofort ein Lauf für jede schon überfällige Aufgabe bzw. jeden überfälligen Meilenstein.
- **Agile Projekte:** Bezug „agiles Projekt“ (Bereich `agil`, ohne Kontakt; Läufe sehen alle mit der App). Das Projekt ist ein JSON-Dokument, die Sprints stehen darin: **Sprintende rückt näher** (Zeit, „Tage vorher“, Standard 2, 0 bis 30), **Sprint überfällig** (Zeit, „Tage nach Sprintende“, Standard 1, 0 bis 30) und **Agiles Projekt ruht** (Zeit, „Tage ohne Änderung“, Standard 30, 1 bis 365; nur nicht archivierte Projekte; Anlass = Datum der letzten Änderung). Das Sprintende ist der Arbeitstag „Start + Dauer“ (`AgilProjekte::sprintEnde()`, nur Wochenenden zählen nicht, wie im Browser), Anlass der Sprint-Auslöser `s<Nr>`. Platzhalter `{projekt}`, `{sprint}`, `{ziel}`, `{ende}`, `{offen}` (Stories im Sprint ohne Abnahme), `{tage}`, `{letzte_aenderung}`. Kanban-Projekte haben keine Sprints und lösen nur „ruht“ aus. Beim Einschalten entsteht sofort ein Lauf für jeden schon überfälligen Sprint bzw. jedes schon ruhende Projekt.
- **Personal-Auslöser:** Bezug „Mitarbeiter“ (Bereich fest „Personal“, ohne Kontakt, Läufe nur für Administratoren). „Austritt rückt näher“ (Standard 14 Tage vorher, Anlass `aus:<Datum>`), „Lange Krankheit“ (Standard 30 Arbeitstage Krankheit in den gleitenden zwölf Monaten, ‚Kind krank‘ zählt nicht; ein Lauf an dem Eintrag, der die Schwelle erreicht, Anlass `k<Schwelle>:<Datum>`; Hinweis auf die Prüfung des BEM-Angebots, keine Rechtsberatung) und „Antrag liegt unentschieden“ (Standard 3 Tage seit Antrag, ein Lauf je Antrag, Anlass `a<ID>`).
- **Fahrtenbuch-Auslöser:** Bezug „Fahrzeug“ (Bereich fest „Fahrtenbuch“, ohne Kontakt). „Fahrtenbuch lückenhaft“ (Standard 14 Tage ohne Fahrt, aktive Fahrzeuge; Anlass = Datum der letzten Fahrt), „Monatsabschluss Fahrtenbuch“ (ab Tag 1 des Monats, nur Fahrzeuge mit Fahrt im Vormonat; Anlass `m<JJJJ-MM>`; Platzhalter `{fahrten}`, `{km}`, `{privat_anteil}`) und „Kilometerstand springt“ (Ereignis beim Speichern einer Fahrt, Start mehr als 5 km über dem Stand davor; Anlass `f<ID>`; Platzhalter `{luecke}`, `{von}`, `{bis}`, `{datum}`; `Fahrtenbuch::kmLuecke()`).
- **FIBU-Auslöser:** Bezug „Organisation“ (Bereich fest „FIBU“, ohne Kontakt). „USt-Voranmeldung rückt näher“ (Standard 5 Tage vor der Frist, Zeitraum 1 = monatlich oder 3 = vierteljährlich, Fristverschiebung 0 oder 1 für die Dauerfrist; Frist = 10. des Folgemonats, ohne Berücksichtigung von Wochenenden und Feiertagen; Kleinunternehmer ausgenommen; Anlass `uq<Jahr>-<Quartal>`/`um<Jahr>-<MM>`, bei Dauerfrist mit `v1`; Zahllast in der Doppik aus der Voranmeldung, in der EÜR aus den Umsatzsteuerbeträgen der Buchungen), „Monatsabschluss Buchhaltung“ (Standard ab Tag 5, nur bei mindestens einer Buchung im Vormonat, ohne Stornos, Summen netto; Anlass `m<JJJJ-MM>`) und „Geschäftsjahr abschließen“ (nur Doppik, Standard 60 Tage nach Jahresende, solange das Jahr nicht gesperrt ist; Anlass `j<Jahr>`).
- **Archiv-Auslöser:** Bezug „Organisation“ (Bereich fest „Archiv“, ohne Kontakt; die Hinweise nennen nur Zahlen, nie Dateinamen). „Aufbewahrungsfrist abgelaufen“ (Standard ab Tag 1 des Monats, ein Lauf je Monat bei mindestens einem aktiven Eintrag nach Fristablauf, alle Bereiche gezählt; Anlass `v<JJJJ-MM>`), „Integritätsprüfung überfällig“ (Standard 90 Tage seit der letzten Prüfung, ohne Prüfung seit dem ersten Eintrag; Anlass `p<Datum>`) und „Integritätsprüfung fehlerhaft“ (Ereignis nach einer Prüfung auf `archiv/pruefung.php` mit Fehlern oder unterbrochener Kette, je Tag ein Lauf, Anlass `f<Datum>`). Einen automatischen Prüflauf per Cron gibt es nicht.
- **Cron:** Zeitauslöser werden täglich geprüft (`bin/cron.php buchhaltung`, siehe „Cronjobs“). Ohne Cron keine Zeit-Läufe (Ereignisse wie „Chance gewonnen“ starten sofort).

### Stichwort im Posteingang

Seite **Workflows → Posteingang** (`workflows/posteingang.php`, Logik in `lib/PosteingangWorkflow.php`). Kommt in einem Postfach eine neue Mail an, deren Betreff oder Text eines der gewählten Suchwörter enthält (optional nur von einem bestimmten Absender), geht **ohne Rückfrage** eine Nachricht mit eigenem Betreff und Text an eine feste Adresse, gesendet vom selben Postfach. Überwacht wird der Posteingang des Organisationspostfachs (Administratoren und freigegebene Benutzer) oder des eigenen Firmenpostfachs (nur der Besitzer sieht den Workflow und seine Treffer). Es zählen nur Mails ab dem Einschalten, der Gelesen-Status bleibt unverändert; höchstens 20 Nachrichten je Workflow und Tag; automatische Antworten und Mails vom Postfach selbst werden übergangen. Treffer stehen auch unter „Läufe“, fehlgeschlagene Nachrichten lassen sich erneut senden. Entwurf: `docs/superpowers/specs/2026-12-12-kbs-posteingang-workflow-design.md`.

- **Cron:** alle 5 Minuten über `bin/cron.php laufend` (siehe „Cronjobs“). Ohne Cron passiert nichts.

## Cronjobs

Vier Cronjobs genügen für alle zehn Aufgaben (`bin/cron.php`, Logik in `lib/Cronlauf.php`):

| Aufruf | Zeitplan | Aufgaben |
|---|---|---|
| `bin/cron.php laufend --server` | `*/5 * * * *` | Web-Anfragen, Workflow „Stichwort im Posteingang“, Terminerinnerungen |
| `bin/cron.php export --server` | `0 5 * * *` | Kündigungen mit Datenexport |
| `bin/cron.php buchhaltung --server` | `30 5 * * *` | Dauerbuchungen, Plattform-Abrechnung, Workflow-Zeitauslöser |
| `bin/cron.php mails --server` | `0 9 * * *` | Personalfristen, Test-Erinnerung, Marketing-Follow-ups |

- Aufruf mit absolutem Pfad, z. B. `/usr/bin/php /usr/www/users/…/ki-business-suite/bin/cron.php laufend --server`. In konsoleH muss die eingestellte PHP-Version 8.1 oder neuer sein.
- Die Kommandozeile liest ohne Zusatz `config.php`; `--server` nimmt `config.server.php`. Nur wenn auf dem Server eine `config.php` mit den Serverwerten liegt, entfällt der Zusatz.
- Scheitert eine Aufgabe mit einem abfangbaren Fehler, laufen die übrigen der Gruppe weiter (Exit 1). Bricht PHP selbst ab (Zeit, Speicher), endet der ganze Aufruf; deshalb steht der Export allein.
- Die Einzelskripte (`bin/web-anfragen.php` usw.) bleiben für Handaufrufe. Nicht zusätzlich als Cronjob einrichten.

## Bestandskunden ansprechen (Marketing, im Piloten)

Seite **Marketing → Vorschläge** (`marketing/vorschlaege.php`, Logik in `lib/Bestandskunden.php`, Entwurf unter `docs/superpowers/specs/2026-12-27-kbs-bestandskunden-kampagne-design.md`). Sichtbar nur, wenn die Organisation in der Plattform-Verwaltung als Pilot eingeschaltet ist (`kbs_organisationen.mkt_pilot`).

- **Vorschlag:** Kunden ohne Auftrag seit 12 Monaten (3 bis 36 einstellbar), monatlich über den Cron oder per Knopf. Als Auftrag zählen gestellte Rechnung, gewonnene Verkaufschance und das Feld „Letzter Auftrag am“. Wer eine offene Chance oder ein laufendes Projekt hat, fehlt in der Liste. Wer übersprungen wurde oder eine Mail bekommen hat, pausiert sechs Monate; wer aus der Kampagne entfernt oder ausgelassen wurde, kommt nach dem Versand wieder in die Liste.
- **Werbestatus** (`kontakte/werbestatus.php`, `lib/Werbestatus.php`, Tabelle `kbs_mkt_werbestatus`): je Mailadresse und Telefonnummer mit Quelle und Datum, wird nur ergänzt, nie überschrieben. Nach einem Widerspruch zum Telefon zählt nur eine Einwilligung, die danach erteilt wurde. Ein Widerspruch zur Mail kommt auf die Sperrliste und übersteht das Zurückspielen einer Datensicherung.
- **Anlässe:** zwölf feste Texte für fünf Gewerke, dazu ein neutraler (`lib/MarketingAnlaesse.php`). Die KI arbeitet erst nach der Annahme und schreibt bei diesen Kampagnen keine neue Vorlage.
- **Versand:** Der Werbestatus wird unmittelbar vor jeder Mail noch einmal geprüft. Keine zweite Mail, keine Öffnungsmessung.
- **Anrufliste** (`marketing/anrufliste.php`): sieben Tage nach dem Versand, erst nach der Frage „Wer hat sich schon gemeldet?“ und nur mit Telefonnummern, für die eine Erlaubnis eingetragen ist.

## Web-Anfragen (Marketing)

Seite **Marketing → Web-Anfragen** (`marketing/web-anfragen.php`, Logik in `lib/WebAnfragen.php` und `lib/WebAnfrageKi.php`, Entwurf unter `docs/superpowers/specs/2026-12-23-kbs-web-anfragen-design.md`). Anfragen aus dem Kontaktformular einer Webseite kommen als Formular-Mail an; KBS liest sie per IMAP, prüft Domain und Stichwort vor, lässt die KI entscheiden und trägt Kontakt und Verkaufschance (Phase „Neu“, 10 %) ins CRM ein, bestätigt dem Anfragenden den Eingang und benachrichtigt die zuständige Person. Unsichere Fälle stehen zum Übernehmen in der Liste.

- **Cron:** alle 5 Minuten über `bin/cron.php laufend` (siehe „Cronjobs“). Ohne Cron passiert nichts.
- **Voraussetzungen:** Eingangsserver (IMAP) am Postfach und ein eingerichtetes KI-Modell; ohne Modell landet alles in der Prüfliste.
- Tabellen `kbs_mkt_webseiten` und `kbs_mkt_webanfragen`; Test `php tests/run.php WebAnfragen`.

## Werkzeuge

Eigene Menükategorie für kleine Hilfsmittel, in jeder Organisation enthalten (`Apps::IMMER`, nicht buchbar, nicht sperrbar).

**Kalender** (`kalender/index.php`, `termin.php`, `export.php`): Termine je Benutzer mit Monats-, Wochen- und Tagesansicht,
Serien (mit Ausfalltagen), Kontakt, Freigabe für die Organisation, Erinnerung per E-Mail und `.ics`-Export. Alle Regeln zu
Rechten und Serien stehen in `lib/Termine.php`; `lib/TerminErinnerung.php` (Cron), `lib/IcalSchreiber.php` und
`lib/AgentTermine.php` (KI-Assistent, nur „Mit KI-Modell“) nutzen sie. Die Termine erscheinen auch unter „Meine Woche“.
Tabellen `kbs_termine` und `kbs_termin_erinnert`; Tests `php tests/run.php Termin`, `IcalSchreiber` und `node --test tests/kalender-js.test.mjs`. Entwurf:
`docs/superpowers/specs/2026-12-24-kbs-kalender-werkzeug-design.md`. Erinnerungen gibt es nur mit dem Cronjob
`bin/cron.php laufend`.

**Taschenrechner** (`werkzeuge/taschenrechner.php`): Grundrechenarten mit Punkt vor Strich, Prozent, Vorzeichen, Speicher,
MwSt 19 % und 7 % aufschlagen oder herausrechnen (in Cent, kaufmännisch gerundet), Tastaturbedienung und Verlauf der
letzten 20 Rechnungen. Gerechnet wird im Browser (`assets/js/taschenrechner/modell.js` ohne DOM, `ansicht.js`); Speicher
und Verlauf liegen nur im `sessionStorage` des Tabs, es gibt keine Tabelle. Tests: `npm run test:rechner` und
`php tests/run.php Werkzeuge`.

**Tabellenkalkulation** (`tabellen/`, `lib/Tabellen.php`): Tabellen mit einem Blatt (bis 52 Spalten × 1.000 Zeilen, Standard 26 × 200), je Benutzer Der Knopf „Stand ins Archiv“ legt den aktuellen Stand einer eigenen Tabelle als CSV-Datei (Werte wie angezeigt, ohne Formeln; Quelle „Tabellenkalkulation“, Dokumentart „Sonstiges“, Bezug `tabelle`) ins Archiv, jede Änderung als neue Version, ein unveränderter Stand wird abgelehnt; die CSV baut der Browser, weil nur dort gerechnet wird. Ins Wissen (RAG) gelangen Tabellen nicht.
privat, auf Wunsch für die Organisation freigegeben (nur lesend; kein gleichzeitiges Bearbeiten). Formeln deutsch: `+ − * / ^ & %`, Vergleiche,
Zellbezüge (`A1`, `$A$1`) und Bereiche (`A1:B5`), Funktionen `SUMME`, `MITTELWERT`, `MIN`, `MAX`, `ANZAHL`, `WENN`, `RUNDEN`, Fehler
`#DIV/0!`, `#WERT!`, `#NAME?`, `#BEZUG!`, `#ZIRKEL!`, `#SYNTAX!`. Der Parser (`assets/js/tabellen/modell.js`, DOM-frei, ohne `eval`) rechnet im Browser;
gespeichert werden nur die Rohwerte als JSON (`kbs_tabellen`, Name und Inhalt verschlüsselt, Versionsnummer gegen Überschreiben, Automatisches
Speichern über `tabellen/api.php`, höchstens 2 MB und 200 Tabellen je Benutzer). Bedienung in `ansicht.js`: Auswahl, Tastatur, Kopieren und
Einfügen (Formeln werden verschoben), Rückgängig (100 Schritte), Format, Spaltenbreite, Zeilen und Spalten einfügen/löschen (Bezüge wandern mit).
CSV-Import (Semikolon, Komma oder Tabulator, UTF-8 oder ANSI; Text mit „=“ am Anfang bleibt Text) und -Export (Semikolon, UTF-8 mit BOM, Text wie
„=…“ mit Apostroph gegen Formel-Einschleusung). Export, Löschen eines Benutzers und Datensicherung wie beim Notizblock (`OrgExport::PRIVAT`).
Der KI-Assistent hat keinen Zugriff. Nicht enthalten: mehrere Blätter, Diagramme, Sortieren/Filtern, Farben/Rahmen, `.xlsx`-Export. Tests:
`php tests/run.php Tabellen` (ruft `node --test tests/tabellen/` mit auf).

**Notizblock** (`notizen/`, `lib/Notizen.php`): private Notizen je Benutzer – auch Administratoren sehen fremde Notizen nicht.
Titel und reiner Text mit automatischem Speichern (`assets/js/notizen.js`, Versionsnummer gegen gleichzeitiges Überschreiben),
Schlagwörter, Suche, Anheften, Papierkorb (30 Tage, geleert beim nächsten Öffnen), Erinnerung mit Datum (Zahl in der
Seitenleiste und „Heute wichtig“, keine E-Mail), Anhänge (10 je Notiz, je 5 MB, verschlüsselt unter `daten/notiz-anhaenge/`),
PDF je Notiz und ZIP aller eigenen Notizen. Der KI-Assistent durchsucht die eigenen Notizen (`notizen_suchen`, ohne Anhänge);
je Notiz ausnehmbar. Export wie beim KI-Verlauf: Betreiber alles, Selbst-Export nur eigene, Kündigungs-Export keine.
Entwurf: `docs/superpowers/specs/2026-12-13-kbs-notizblock-design.md`.

## Kommunikation (E-Mails)

Immer freigeschaltet, für jeden Benutzer, nicht berechnet (`Apps::IMMER`): E-Mails lesen, schreiben und beantworten (`kommunikation/`, `lib/Kommunikation.php`; Entwurf `docs/superpowers/specs/2026-12-07-kbs-kommunikation-design.md`).

- **Postfächer:** das eigene Firmenpostfach (ohne Schalter) und das Postfach der Organisation, sobald unter Einstellungen → Postfach ein IMAP-Server steht (`imap_host` im verschlüsselten `mkt_smtp`) – für Administratoren und Benutzer mit Freigabe (`kbs_benutzer.postfach_org`).
- **Lesen:** live per IMAP, nichts wird gespeichert; Öffnen setzt `\Seen`. HTML-Mails laufen in einem `sandbox`-Rahmen mit eigener CSP (`inhalt.php`), externe Bilder erst auf Wunsch.
- **Senden:** mit „Vorschau“ oder ohne Umweg über „Direkt senden“ (die Eingabetaste öffnet immer nur die Vorschau); Mail-Vorlage der Organisation (`GeschaeftsMail`, siehe „Mail-Vorlage“). Höchstens 20 Empfänger und 20 MB Anhänge; der Server braucht passende `upload_max_filesize`/`post_max_size`.
- **Löschen:** Symbol in der Liste oder Knopf in der geöffneten E-Mail, mit Rückfrage; `kommunikation/loeschen.php` verschiebt in den Papierkorb des Postfachs (nie endgültig). Ohne Papierkorb-Ordner bleibt die E-Mail liegen.
- **KI-Entwurf** nur auf Klick mit dem Standardmodell der Organisation; Adressvorschläge aus Kontakte.
- **Art der E-Mail** (nur neue E-Mail, mit App Rechnungen): „Eine Geschäftsmail“ (Standard) oder „Mail für eine Rechnung“. Nach dem Senden einer Rechnungsmail öffnet sich „Neue Rechnung“ mit dem Kontakt zur ersten passenden An-Adresse und dem Mailbetreff; die Vorbelegung liegt in der Sitzung. Erst „Speichern und stellen“ (bzw. „Als Entwurf speichern“) legt die Rechnung an, gebucht wird wie bei jeder Rechnung; bei „Abbrechen“ entsteht nichts. Das Rechnungs-PDF geht nicht mit dieser E-Mail raus.

### Geschäftsbrief

Kommunikation → „Geschäftsbrief“ (`kommunikation/briefe.php`, `brief.php`, `lib/Briefe.php`; Entwurf `docs/superpowers/specs/2026-12-20-kbs-geschaeftsbrief-design.md`), in beiden Paketen für jeden Benutzer. Jeder sieht eigene Briefe, Administratoren alle der Organisation. **Spracheingabe** (`assets/js/spracheingabe.js`, nur auf dem Gerät) an Anschrift, Stichworten, Betreff, Anrede und Text: In Anschrift und Text setzt „neue Zeile“ einen Umbruch, im Text „neuer Absatz“ eine Leerzeile. Test: `node --test tests/spracheingabe/aufbereiten.test.js`.

- **Editor:** Anschrift frei oder aus den Kontakten (höchstens 6 Zeilen, jede höchstens 8 cm breit), Betreff, Anrede, Text, Grußformel, Angaben neben der Anschrift; optional KI-Entwurf aus Stichworten (`BriefKi`, Standardmodell der Organisation). Jeder Knopf speichert zuerst.
- **Formatierter Text:** Brieftext und E-Mail-Text haben einen Editor mit Formatierleiste (`assets/js/formateditor.js`: Rückgängig, Wiederholen, Fett, Kursiv, Ausrichtung, Absatzart Standard/Überschrift/Zitat; eingefügter Text immer als reiner Text). Gespeichert und gesendet wird ein bereinigter HTML-Ausschnitt (`lib/Formattext.php`: nur `p`, `h2`, `blockquote`, `br`, `strong`, `em`, `align`; der Server bereinigt immer neu). Mail: Inline-Styles in `GeschaeftsMail`, Textfassung ohne Markup; Brief-PDF: `MinimalPdf` kennt Helvetica-Oblique und -BoldOblique sowie Umbruch und Ausrichtung gemischter Schnitte. Texte ohne Blöcke am Anfang (ältere Briefe, KI-Entwürfe) gelten als einfacher Text; die KI bekommt und liefert Klartext. Tests: `tests/FormattextTest.php`.
- **PDF:** DIN 5008 Form B für das Fensterkuvert (`BriefPdf`), mehrseitig; Vorschau und Download. Zeichen außerhalb von WinAnsi werden ersetzt.
- **Versand und Ablage:** „Als versendet markieren“ speichert die versendete Fassung verschlüsselt unter `daten/briefe/<org>/` (`kbs_brief_versand`); spätere Änderungen lassen sie unberührt. „Ins Archiv legen“ legt die versendete Fassung ab (sonst den aktuellen Stand), ein neuer Versand wird eine neue Version. Versendete Briefe lassen sich nicht löschen.
- **Briefvorlage** (Einstellungen → „Briefvorlage“, nur Administratoren): Grußformel, Kopfband, Logo, Absender- und Fußzeile, Bankverbindung, Schriftgröße, eigenes Briefpapier (`daten/brief-papier/`; JPG, PDF oder DOCX – `assets/js/briefpapier.js` wandelt PDF und DOCX hier und bei der Rechnungsvorlage im Browser in ein JPG um, Bibliotheken unter `assets/js/vendor/pdfjs` und `docx`, abgelegt mit `npm run papier`), Vorschau als PDF.
- **Unterschrift** (Einstellungen → Mein Profil): PNG/JPG bis 1 MB, verschlüsselt unter `daten/unterschriften/`; nur der Verfasser selbst bekommt sie ins PDF.
- **Briefdienste** (LetterXpress API v3, Pingen API v2; `lib/Briefdienst.php`, `LetterXpress.php`, `Pingen.php`, `Briefdienste.php`, `BriefOnline.php`): Zugang je Organisation unter Kommunikation → Konnektoren → „Briefdienste“ (verschlüsselt in `kbs_konnektor_apps`, mit Testmodus). Ablauf: Versandfassung erzeugen und Preis holen (`vorbereitet`, eine Stunde gültig), ansehen, bestätigen; vor dem Aufruf wird die Zeile atomar auf `unklar` gesetzt, ein unklarer Ausgang wird nie automatisch wiederholt. Status beim Öffnen von Liste und Brief (höchstens alle 15 Minuten) und per Knopf, kein Cronjob. Senden: Administratoren und Benutzer mit `brief_online`. **Versandfassung** (`BriefPdf::erzeugen(…, versand: true)`): eingebettete Liberation Sans (`assets/fonts/pdf/`), Sperrzonen der Dienste frei (ohne Kopfband, Absenderzeile, Faltmarken; Briefpapier beschnitten). Test: `tests/BriefdienstTest.php`, `tests/BriefVersandPdfTest.php`. Mit echten Konten noch nicht erprobt.
- **Noch nicht enthalten:** PDF-Anlagen und DOCX.

## KI-Assistent-Bausteine und persönliche Postfächer

Alle Bausteine des KI-Assistenten stehen jeder Organisation zur Verfügung; der Betreiber schaltet nichts frei. Nutzbar werden sie, sobald ein Administrator der Organisation sie einmal einrichtet: Zugänge bzw. App hinterlegen oder – bei **Websuche** und **Firmenpostfächern**, wo es nichts zu hinterlegen gibt – unter Einstellungen → KI-Assistent → „Websuche und Postfächer“ einschalten (`AgentBausteine::SCHALTER`, gespeichert in `kbs_organisationen.agent_bausteine`, Standard: aus). Erster Baustein war **Postfächer** (`lib/AgentBausteine.php`, `lib/AgentMail.php`, `lib/Postfachzugriff.php`, `lib/Imap.php`, `lib/Mime.php`; aus MyVoiceAgent bzw. `hsc-fbd-apps/mywebagent` übertragen). Plan der weiteren Etappen: `docs/superpowers/plans/2026-12-03-kbs-webagent-etappe-1.md`.

- **Besitzer:** Die Zugänge gehören genau einem Administrator der Organisation (wer sie zuerst speichert) und liegen verschlüsselt in `kbs_agent_persoenlich`. Nur er nutzt und sieht sie; das Postfach der Organisation nur, solange er Administrator ist. Übernimmt ein anderer Administrator, werden sie gelöscht; mit dem Benutzer verschwinden sie ebenfalls. Der Organisations-Export enthält sie nicht.
- **Einrichtung** (Einstellungen → KI-Assistent → Postfächer): Gmail mit App-Passwort und/oder das Postfach der Organisation (Einstellungen → Postfach) mit zusätzlich genanntem IMAP-Server (Port 993, nur öffentlich erreichbare Server). „Speichern und Verbindung testen“ meldet sich an jedem Postfach an.
- **Werkzeuge** (nur mit Arbeitsweise „Mit KI-Modell“): `mails_suchen` (ohne Stichwort die neuesten Mails der letzten 7 Tage) und `mail_lesen` ohne Nachfrage; `mail_senden` und `mail_papierkorb` nur nach Freigabe im Browser, beim Senden mit Absender, Empfänger, Betreff und dem ganzen Text. Mailinhalte gelten für das Modell als Daten Dritter, nicht als Anweisungen. Gelesene Inhalte gehen an das gewählte KI-Modell.
- **Anhänge empfangen:** `mail_lesen` nennt Name, Größe und Referenz; unter der Antwort lädt der Besitzer die Datei herunter (`webagent/anhang.php`, immer als Download). Der Inhalt geht **nicht** an das KI-Modell.
- **Anhänge senden** (`lib/AgentAnhaenge.php`, höchstens 5, zusammen 20 MB): im KI-Assistenten hochgeladene Dateien (Büroklammer, `lib/AgentUpload.php`: verschlüsselt unter `daten/agent-uploads/`, Tabelle `kbs_agent_uploads`, gelöscht nach dem Versand, spätestens nach einem Tag), Einträge im Archiv (nur mit App „Archiv“, ohne Personalunterlagen, Entnahme wird protokolliert), Anhänge vorhandener Mails und Dateien aus Google Drive (Google-Dokumente als PDF). Das Modell nennt nur Referenzen; die Freigabe listet Name, Größe und Herkunft, die der Server ermittelt.
- **Mail-Vorlage:** Alles, was im Namen einer Organisation nach außen geht (Kommunikation, KI-Assistent, Workflows, Rechnungen, Kampagnen), baut `GeschaeftsMail::bauen()`: Kopfband mit Logo und Unterzeile, Textblock, Signatur der sendenden Person, Terminkasten (Link der Person, sonst der Organisation; ohne Link keiner), Vertraulichkeitshinweis. Fehlendes entfällt; das Profilbild nur, wenn die Person es einschaltet (`kbs_benutzer.bild_in_mail`). Vorschau, Testmail und Angaben unter Einstellungen → „E-Mail-Design“ (`einstellungen/mail-design.php`). Systemmails der Suite bleiben bei `MailVorlage`/`Mail`.
- **Versand** über PHPMailer aus `lib/PHPMailer`; mit `MAIL_MODUS = 'datei'` landet die Mail als `.eml` in `daten/test-mails/`.
- **Rechtlich zu prüfen:** AVV prüfen (Postfachzugriff und Weitergabe der Inhalte an das KI-Modell).

### Firmenpostfach je Benutzer

**Jeder Benutzer** (auch Mitglieder) kann sein eigenes Firmenpostfach verbinden; der KI-Assistent nutzt es nur, wenn ein Administrator „Firmenpostfächer im KI-Assistenten“ eingeschaltet hat (`lib/BenutzerPostfach.php`, `lib/GeschaeftsMail.php`; Entwurf `docs/superpowers/specs/2026-12-07-kbs-benutzer-postfaecher-design.md`).

- **Administrator** (Einstellungen → Benutzer-Postfächer): Mail-Domain, IMAP (Port 993) und SMTP einmal für alle (`kbs_organisationen.mail_server`), Schreibstil und Grußformel (`mail_stil`, `mail_gruss`), je Benutzer die Adresse (Vorschlag `vorname.nachname@domain`). Microsoft 365 wird abgelehnt (keine Anmeldung mit Passwort mehr).
- **Benutzer** (Einstellungen → Mein Profil → „Mein Firmenpostfach“): Passwort, Funktion, Telefon. Das Passwort wird nur nach gelungener Anmeldung gespeichert (`kbs_mail_zugaenge`, mit `Krypto` verschlüsselt), steht in keinem Export und geht nie an das KI-Modell. Gelöscht wird es beim Deaktivieren oder Löschen des Benutzers, bei Änderung von Benutzername, Profil-E-Mail, Postfachadresse, Domain oder Servern. Ist der Schalter aus, bleibt es für „Kommunikation“, Rechnungen und Workflows nutzbar, nicht für den Assistenten.
- **Nutzung:** KI-Assistent wie oben (nur das eigene Postfach). Rechnungen, Workflow-Mails und Mails des Assistenten gehen vom Postfach des Auslösenden, sonst vom Postfach der Organisation, mit Logo, Grußformel und persönlicher Signatur. Scheitert das eigene Postfach, wird nicht auf ein anderes ausgewichen. Marketing bleibt unverändert.
- **Webspace ohne SMTP:** Mit `MAIL_MODUS` `mail` oder `auto` sendet der Webspace mit der Adresse des Benutzers; der SPF-Eintrag der Kundendomain muss ihn erlauben.

### Baustein Google

`lib/GoogleApi.php` (REST-Zugriff, aus MyVoiceAgent bzw. mywebagent) und `lib/AgentGoogle.php` (Anmeldung und Werkzeuge). Derselbe Besitzer wie bei den Postfächern.

- **Einrichtung** (Einstellungen → KI-Assistent → Google): Jede Organisation legt in der Google Cloud Console einen eigenen OAuth-Client „Webanwendung“ mit der Weiterleitungs-URI `…/einstellungen/google-callback.php` an (die genaue Adresse zeigt die Seite; sie folgt `OEFFENTLICHE_URL`). Client-ID und Clientschlüssel speichern, dann „Mit Google verbinden“. Zustimmungsbildschirm im Teststatus: Die Anmeldung läuft nach sieben Tagen ab.
- **Anmeldung:** OAuth-Code mit PKCE; State und Schlüssel liegen in der Sitzung des Benutzers (einmalig, 10 Minuten). Der Erneuerungs-Token liegt verschlüsselt in `kbs_agent_persoenlich`.
- **Werkzeuge** (nur „Mit KI-Modell“): `google_lesen` (GET) ohne Nachfrage; `google_aendern` (POST/PUT/PATCH, DELETE nur für Termine und Aufgaben) nur nach Freigabe mit Methode, ganzer Adresse und ganzem Inhalt. Nur Google-API-Server, keine Weiterleitungen, kein Gmail, keine Pfade mit `..`.
- **Rechtlich zu prüfen:** AVV prüfen.

### Bausteine Slack und Zoom (Konnektoren mit Verbindung je Benutzer)

`lib/Konnektor.php` (App der Organisation, OAuth je Benutzer, Token-Erneuerung, Adressprüfung), `lib/AgentSlack.php`, `lib/AgentZoom.php`. Entwurf: `docs/superpowers/specs/2026-12-08-kbs-konnektoren-runde2-design.md`. Anders als bei Google verbindet **jeder Benutzer** (auch Mitglieder) sein eigenes Konto.

- **Einrichtung** (Kommunikation → Konnektoren → Slack bzw. Zoom): Ein Administrator legt beim Anbieter eine eigene, interne App der Organisation an (Anleitung samt Rechten auf der Seite) und trägt Client-ID und Clientschlüssel ein (`kbs_konnektor_apps`, mit `Krypto` verschlüsselt). Rücksprungadresse für alle Dienste: `…/kommunikation/konnektor-callback.php`. Eine neue Client-ID oder „App löschen“ trennt alle Verbindungen des Dienstes.
- **Verbinden:** Jeder Benutzer per „Mit … verbinden“ (State in der Sitzung, an Organisation, Benutzer und Dienst gebunden, einmalig, 10 Minuten). Token liegen mit dem Schlüssel der Organisation verschlüsselt in `kbs_konnektor_verbindungen` und verschwinden mit dem Benutzer. Zoom tauscht bei jeder Erneuerung den Erneuerungs-Token aus; der neue wird sofort gespeichert. Administratoren sehen „Verbundene Benutzer“ und können trennen.
- **Werkzeuge** (nur „Mit KI-Modell“): `slack_lesen` (feste Liste lesender Methoden), `slack_senden` (chat.postMessage, Freigabe); `zoom_lesen` (GET nur `users/me…`, `meetings/…`, `past_meetings/…`), `zoom_transkript` (Download-Adresse, Weiterleitungen nur innerhalb von zoom.us), `zoom_aendern` (Meeting anlegen/ändern/absagen, Freigabe).
- **Grenzen:** Eine nicht veröffentlichte Zoom-App gilt nur für Benutzer desselben Zoom-Kontos. Symbol: das App-Symbol von zoom.us (`assets/img/konnektoren/zoom.png`). Laut Zoom-Markenrichtlinien braucht die Verwendung eine Genehmigung (brand@zoom.us).
- **Rechtlich zu prüfen:** AVV und AGB prüfen (Übermittlung an Slack und Zoom, USA).

### Baustein Microsoft 365 (Teams, Outlook-Mail, Outlook-Kalender, OneDrive)

`lib/AgentMicrosoft.php` auf Grundlage von `lib/Konnektor.php` (Dienst `microsoft`, Microsoft Graph v1.0). Ein Baustein `microsoft`, vier Apps unter Konnektoren, **eine** Verbindung je Benutzer.

- **Einrichtung:** Ein Administrator registriert in Microsoft Entra eine eigene App mit einem Mandanten (Single-Tenant, delegierte Rechte, Anleitung auf der Seite) und trägt Verzeichnis-ID (GUID oder `…onmicrosoft.com`), Anwendungs-ID und Clientschlüssel ein. `ChannelMessage.Read.All` und `OnlineMeetingTranscript.Read.All` (Teams) brauchen die Administratorzustimmung in Entra. Neue Anwendungs-ID oder neuer Mandant trennt alle Verbindungen.
- **Rahmen und Auswahl:** Der Administrator erlaubt oder sperrt jede der vier Apps für die ganze Organisation (Rahmen); gesperrte Apps werden bei der Anmeldung gar nicht erst angefragt. Jeder Benutzer kann innerhalb des Rahmens einzelne Apps für seinen KI-Assistenten sperren. Wird eine App nachträglich erlaubt, muss der Benutzer einmal „Neu verbinden“.
- **Werkzeuge** (nur „Mit KI-Modell“, nur freie Apps): `ms_lesen` (GET auf feste Pfade je App), `ms_datei` (OneDrive-Datei als Text, höchstens 10 MB, Office-Dateien über die PDF-Umwandlung von Graph, Download-Weiterleitung nur zu SharePoint/OneDrive ohne Token), `ms_aendern` (Freigabe: Teams-Nachricht, Besprechung, Mail senden/antworten/weiterleiten, Termin anlegen/ändern/löschen, OneDrive-Ordner anlegen, umbenennen/verschieben, in den Papierkorb).
- **Grenzen:** Symbole sind Microsofts Fluent-Produktsymbole von res-1.cdn.office.net (`teams.svg`, `outlook.svg`, `onedrive.svg`; Outlook-Kalender mit dem Outlook-Symbol). Das Firmenpostfach (E-Mail-App) bleibt unabhängig von Microsoft 365.
- **Rechtlich zu prüfen:** AVV prüfen (Inhalte gehen an das gewählte KI-Modell).

### Baustein LinkedIn

`lib/AgentLinkedIn.php` auf Grundlage von `lib/Konnektor.php`. Je ein Baustein, jeder Benutzer verbindet sein eigenes Konto. Beide Anbieter erneuern Zugänge nicht: Sie gelten 60 Tage, die Konnektor-Seite zeigt „Gültig bis …“ (in der letzten Woche rot), danach „Neu verbinden“.

- **LinkedIn** (Produkte „Sign In with LinkedIn using OpenID Connect“ und „Share on LinkedIn“, Rechte `openid profile email w_member_social`): nur `linkedin_posten` – ein öffentlicher Beitrag im eigenen Profil, erst nach Freigabe. Optional ein Bild aus der Bildablage des KI-Assistenten (zuletzt erzeugtes Bild, PNG/JPEG, wo Bildmodelle eingerichtet sind); die Werkzeugbeschreibung nennt seine Nummer, die Freigabe zeigt sie, gepostet wird genau dieses Bild (Upload nur zu linkedin.com). Sonderzeichen werden für LinkedIns „little text“ geschützt – Hashtags erscheinen deshalb als einfacher Text. API-Version `AgentLinkedIn::VERSION` (JJJJMM, jede gilt etwa ein Jahr; bei „version“-Fehlern anheben).
- **Symbol:** Original – das [in]-Logo aus dem Markenpaket von brand.linkedin.com (`linkedin.png`). LinkedIn erlaubt das [in]-Logo ohne Genehmigung nur als Teilen-Knopf oder Folgen-Widget – vor dem Einsatz bei Kunden klären.
- **Rechtlich zu prüfen:** AVV prüfen (Übermittlung an LinkedIn, USA).

### Baustein Notion

`lib/AgentNotion.php` auf Grundlage von `lib/Konnektor.php` (API-Stand 2026-03-11). Ein Administrator legt unter
app.notion.com/developers/connections eine OAuth-Verbindung der Organisation an (Rechte Read, Update und Insert
content); jeder Benutzer verbindet sein Konto und wählt dabei die Seiten, die der Assistent sehen darf. `notion_lesen`:
Suche, Seiten (auch als Markdown), Blöcke, Datenbanken, Abfragen – ohne Nachfrage. `notion_aendern` (Freigabe im
Browser): Seite oder Datenbank-Eintrag anlegen, Text anhängen, Eigenschaften setzen; kein Löschen, Archivieren oder
Überschreiben. Notion nennt keine Laufzeit der Token: Erneuert wird bei 401. Symbol: das Original-Logo
von www.notion.so (`notion.png`, auf Wunsch wie bei den anderen Diensten; Markenrichtlinien nicht geprüft). **Rechtlich zu prüfen:** AVV (Übermittlung an Notion, USA).

### Baustein Supabase

`lib/AgentSupabase.php` auf Grundlage von `lib/Konnektor.php` (Management API, OAuth mit PKCE). Ein Administrator legt
in der Supabase-Organisation unter „OAuth Apps“ eine App an (Organizations und Projects „Read“, Database „Read“ und
„Write“); jeder Benutzer verbindet sein Konto. `supabase_lesen` (ohne Nachfrage): Projekte, Tabellen, eine einzelne
lesende Abfrage – nur über den Endpunkt `database/query/read-only`, den Supabase als `supabase_read_only_user` ausführt.
`supabase_aendern`: beliebiges SQL erst nach Freigabe im Browser, mit Warnung bei `drop`, `truncate`, `delete`. Die
Endpunkte sind bei Supabase als Beta gekennzeichnet. Symbol: `supabase.png` von supabase.com (Markenrichtlinien nicht
geprüft). **Rechtlich zu prüfen:** AVV (Datenbankinhalte gehen an das KI-Modell; Übermittlung an Supabase).

### Baustein Websuche

`lib/AgentWeb.php`. Von einem Administrator eingeschaltet, gilt sie für **alle Benutzer** der Organisation, nur mit Arbeitsweise „Mit KI-Modell“.

- **Werkzeuge:** `websuche` (DuckDuckGo, ohne Schlüssel) und `seite_lesen` (Text einer öffentlichen Webseite). Mit Claude direkt bei Anthropic sucht Anthropics eigene Websuche; `seite_lesen` bleibt das eigene Werkzeug.
- **Freigabe:** Adressen, die weder aus einer Suche noch aus einer Frage des Benutzers stammen, öffnet der KI-Assistent erst nach Freigabe im Browser (volle Adresse sichtbar) – so lassen sich keine Daten unbemerkt über Adressen abfließen.
- **Schutz:** nur `http`/`https` auf Standard-Ports, nur öffentliche Adressen (jede aufgelöste IP geprüft und für den Abruf festgelegt), Weiterleitungen einzeln geprüft, höchstens 1 MB. Inhalte aus dem Internet gelten für das Modell als Daten Dritter, nicht als Anweisungen.
- **Rechtlich zu prüfen:** AVV prüfen (Suchbegriffe gehen an DuckDuckGo).

### Baustein ElevenLabs-Stimmen

`lib/AgentStimme.php`, `webagent/stimme.php`. Persönlicher Zugang desselben Besitzers wie bei den Postfächern, nur mit Arbeitsweise „Mit KI-Modell“.

- **Einrichtung** (Einstellungen → KI-Assistent → ElevenLabs-Stimmen): API-Schlüssel mit den Rechten „Text to Speech“ und „Voices: Read“; verschlüsselt in `kbs_agent_persoenlich`, er verlässt den Server nur Richtung ElevenLabs.
- **Nutzung:** Die Stimmen erscheinen unter „Stimme“; Standard bleibt „Thorsten“. Mit einer ElevenLabs-Stimme geht der vorgelesene Text an ElevenLabs und verbraucht Guthaben. Fällt der Dienst aus, liest Thorsten weiter und der Grund wird angezeigt.
- **Rechtlich zu prüfen:** AVV prüfen (Antworttexte gehen an ElevenLabs, USA).

### Mistral direkt (EU-Endpunkt)

Für alle Organisationen mit eigenem Schlüssel wählbar (`KiAnbieter::LISTE['mistral']`, `KiClient`, Basis `https://api.eu.mistral.ai/v1`; der allgemeine Endpunkt sagt laut Mistral keinen Verarbeitungsort zu, der EU-Endpunkt kostet 10 % Aufpreis, Stand der Dokumentation 25.12.2026). Vorschläge: `KiAnbieter::MISTRAL_MODELLE` (Large, Small); weitere über „Verfügbare Modelle laden“, gefiltert auf Chat mit Werkzeugaufrufen. **Labs-Modelle** (`labs-…`) sind gesperrt, weil Mistral deren Eingaben zum Training verwenden darf. Vertrag und Auftragsverarbeitung schließt die Organisation selbst mit Mistral (AVV § 5 Abs. 5), Mistral ist kein Unterauftragsverarbeiter.

### Eigene Verantwortung (Anthropic, OpenAI)

Für `KiAnbieter::EIGENE_VERANTWORTUNG` verlangt `KiModelle::zugangSpeichern()` beim ersten Speichern die Bestätigung eines Administrators (`KiAnbieter::BESTAETIGUNG`); Zeitpunkt und Benutzer stehen in `kbs_agent_zugaenge.bestaetigt_am`/`bestaetigt_von`. Spätere Änderungen lassen sie unverändert, „Zugang entfernen“ löscht sie mit. Zugänge aus der Zeit davor laufen weiter und verlangen sie beim nächsten Speichern.

### Claude direkt bei Anthropic (USA)

Für alle Organisationen wählbar (`KiAnbieter::LISTE`, `lib/AnthropicClaude.php`, Messages-API), mit eigenem API-Schlüssel und voller Funktionsumfang des KI-Assistenten. Modelle: `KiAnbieter::ANTHROPIC_MODELLE` (Opus 5.5, Sonnet 5.5, Haiku 5.5, Fable 5.2). Die Daten werden in den USA verarbeitet; Vertrag und Auftragsverarbeitung schließt die Organisation selbst mit Anthropic. Mit dem Baustein „Websuche“ sucht Claude mit der Websuche von Anthropic. **Rechtlich zu prüfen:** AVV § 6 und § 5 Abs. 7.

### GPT direkt bei OpenAI (USA)

Für alle Organisationen wählbar, **optional und auf eigene Verantwortung der Organisation beim Datenschutz** (`KiAnbieter::LISTE['openai']`, Text im Formular unter Einstellungen → KI-Assistent). Eigener API-Schlüssel (platform.openai.com), Kosten über das Konto der Organisation. Der Anbieter läuft über `KiClient` (Chat Completions mit Werkzeugaufrufen, Basis `https://api.openai.com/v1`); für ihn sendet der Client `max_completion_tokens` (`KiClient::MAX_TOKENS_OPENAI`, 16384, weil Denkschritte mitzählen) statt `max_tokens`. Modelle: `KiAnbieter::OPENAI_MODELLE` (GPT-6.3 Astra, GPT-6.2 Sol, GPT-6.1 Terra, GPT-6 Luna; Stand der Modellseite von OpenAI am 21.12.2026 – bei neuen Modellen die Liste ergänzen). Die Schlüsselprüfung ruft `GET /models`. Die Websuche läuft über das eigene Werkzeug; Fotos und gescannte PDFs liest weiterhin nur ein Claude-Modell (`KiModelle::liestDokumente`). Die Daten werden in den USA verarbeitet; Vertrag und Auftragsverarbeitung schließt die Organisation selbst mit OpenAI (AVV § 5 Abs. 5). **Rechtlich zu prüfen:** AVV § 5 Abs. 5.

### Bilder über Stability AI (Amazon Bedrock)

Venice gibt es nicht mehr (entfernt 2026-12-21, ebenso OpenRouter, IONOS, STACKIT, Scaleway und OVHcloud). Bilder erzeugen die Bildmodelle von Stability AI über Amazon Bedrock (`KiAnbieter::STABILITY_MODELLE`: Stable Image Core, Stable Image Ultra, Stable Diffusion 3.5 Large; werden beim Anbieter „Modelle über Amazon Bedrock“ neben den Claude-Modellen angekreuzt und nutzen dessen API-Schlüssel – Modell-ID z. B. `bedrock:stability.stable-image-core-v1:1`; `lib/BedrockBild.php`, InvokeModel auf `bedrock-runtime` in us-west-2, Bearer-Token). AWS bietet diese Modelle nur in **Oregon (us-west-2, USA)** an; es geht ausschließlich die Bildbeschreibung dorthin. Videos gibt es nicht mehr (Amazons Nova Reel ist seit 30.09.2026 abgekündigt, Luma Ray läuft nur in den USA und bräuchte S3).

- **Nur Chat, eigener Kreis:** Die Bildmodelle sind reine Chat-Modelle (`KiAnbieter::nurChat($anbieter, $modell)`): keine Daten der Organisation, keine Postfächer, kein Google; sie führen einen **eigenen Gesprächskreis** (`kbs_agent_nachrichten.kreis`, Kreis `medien`) und sind **nie Standardmodell**. Sie werden nie von selbst gewählt, und „Mit KI-Modell“ setzt zusätzlich ein Sprachmodell voraus (`KiModelle::bereit()`), damit keine Chatfrage ein bezahltes Bild erzeugt.
- **Bild erzeugen** (`lib/AgentMedien.php`, `webagent/medien.php`): Die Eingabe ist die Beschreibung, das Ergebnis ein PNG (1:1). Kein bezahlter Aufruf wird selbsttätig wiederholt. Ergebnisse liegen verschlüsselt unter `daten/agent-medien/` (Tabelle `kbs_agent_medien`), sind nur für den erzeugenden Benutzer abrufbar und werden nach einem Tag gelöscht. Das zuletzt erzeugte Bild kann der LinkedIn-Baustein anhängen.
- **Kosten:** Jedes Bild kostet einige Cent auf der AWS-Rechnung der Organisation.

## Seitenaufbau und Übersicht

Alle Seiten nach der Anmeldung zeigen links die Seitenleiste mit den freigeschalteten Apps (`includes/seitenleiste.php`,
Grundlage `menue()`, Zähler aus `seitenleisteZaehler()`): Übersicht, KI-Assistent, Einstellungen und Support sind immer
sichtbar; Finanzen, Einkauf, Vertrieb, Arbeit, Werkzeuge und Automatisierung sind zugeklappt (die Kategorie der aufgerufenen Seite
ist offen) und zeigen zugeklappt die Summe ihrer Zähler. Unter der Breite „lg“ gilt der Knopf „Menü“ der Kopfzeile.
Die Übersicht (`index.php`, `$eigeneUeberschrift = true`) hat statt des Titelbereichs den Hero-Bereich: Begrüßung, Zahl
der offenen Punkte, „Heute wichtig“, Schnellaktionen und ein Fragefeld. Es sendet per POST an `webagent/index.php`; der
KI-Assistent stellt die Frage sofort (bei Bild- und Videomodellen steht sie nur im Eingabefeld).

Darunter steht „Meine Woche“ (Montag bis Sonntag; per Umschalter „Woche | Monat“ auch als **Monatsansicht**: Raster Montag bis Sonntag über 4 bis 6 Wochen, `Kalender::monat()`, Kalender wird je Monat frisch gelesen, Ausschnitt `kalender/woche.php?ansicht=monat`): Termine aus dem Kalender, den der Benutzer wählt, dazu seine offenen
To-Dos und Projektaufgaben dieser Woche. Zur Wahl stehen die Kalender-Adresse im iCal-Format (Google, Outlook, iCloud,
Nextcloud; `lib/IcalLeser.php` löst Serien, Ausnahmen und Zeitzonen auf) und, wenn verbunden, Google- oder
Outlook-Kalender (jeweils der Hauptkalender). Alles wird nur gelesen; die Adresse und der 15 Minuten gehaltene
Zwischenspeicher liegen verschlüsselt in `kbs_kalender` und fehlen im Datenexport. Die Karte lädt nach dem
Seitenaufbau (`kalender/woche.php`, `assets/js/woche.js`). Mit den Pfeilen blättert man wochenweise vor und zurück,
„Diese Woche“ führt zurück; zwischengespeichert wird nur die laufende Woche.

## Datensicherung beim Abmelden

`lib/Datensicherung.php`, Seite **Einstellungen → Datensicherung** (nur Administratoren der Organisation). Auf derselben Seite steht der Selbst-Export „Alle Daten herunterladen (ZIP)“ (`OrgExport`); `einstellungen/daten.php` leitet nur noch dorthin um.

- **Wann:** beim Abmelden (Knopf oder Leerlauf, sobald die Suite ihn bemerkt), nach der Antwort an den Browser. Kein Cron. Nur wenn sich etwas geändert hat, dann der vollständige Stand der Organisation.
- **Wo:** `db-sql-exports/<org_id>/`, mit `APP_SCHLUESSEL` verschlüsselt, per Web gesperrt, nicht in Git. Kein Download. Trotz des Ordnernamens sind es keine SQL-Dateien, sondern Rohzeilen für das Zurückspielen.
- **Aufbewahrung:** die 10 neuesten Stände, davor einer je Tag, höchstens 30 Tage; der neueste bleibt immer. Aufgeräumt wird bei der nächsten Sicherung. Beim Löschen einer Organisation verschwindet der Ordner.
- **Zurückspielen:** mit Übersicht der Verluste und Passwort. Vorher wird der heutige Stand gesichert, das Einspielen läuft in einer Transaktion, andere Benutzer sind so lange gesperrt. Danach sind Workflows, Dauerbuchungen, Posteingangsregeln, Kampagnenversand, Nachfassmails und Fristerinnerungen angehalten, bis ein Administrator sie wieder einschaltet.
- **Bleibt unverändert:** Organisation samt Vertrag und Einstellungen, Benutzerkonten, Archiv, Nummernzähler (Rechnungs- und Archivnummern werden nie doppelt vergeben, dafür entstehen Lücken), verbundene Dienste, Marketing-Sperrliste, KI-Vormerkungen. Inzwischen verschickte Marketing-Mails und Fristerinnerungen bleiben als verschickt vermerkt.
- **Nicht enthalten:** hochgeladene Dateien; nach dem Zurückspielen werden fehlende genannt.
- **Neue Tabellen:** jede `kbs_`-Tabelle gehört in `Datensicherung::SICHERN` oder `GESCHUETZT`, sonst bricht die Sicherung ab (`php tests/run.php Datensicherung` prüft das).
- **Server:** `db-sql-exports/` samt `.htaccess` hochladen; der Ordner muss für PHP beschreibbar sein.

## Technik

- Reines PHP 8.1+ ohne Framework und Composer, PDO/MySQL. Tailwind CSS v4 per CLI; das gebaute
  `assets/css/app.css` wird mitcommittet (`npm install`, dann `npm run build`). Schriften (SIL OFL) liegen in
  `assets/fonts/` samt Lizenzen (`npm run schriften` kopiert sie aus Fontsource).
- Tabellen mit Präfix **`kbs_`** (`schema.sql`); jede fachliche Tabelle hat `org_id`. Alle Fachklassen in `lib/`
  bekommen die `org_id` im Konstruktor und filtern jede Abfrage danach; die `org_id` stammt nur aus der Sitzung.
  Verknüpfte Datensätze (Kontakt, Projekt, Benutzer …) werden vor dem Speichern gegen die eigene Organisation geprüft.
- Themen: `lib/Themen.php` erzeugt CSS-Variablen (`--kbs-…`), Tailwind verweist per `@theme inline` darauf. Die
  Registrierung färbt die Seite live um (`assets/js/registrierung.js`, gleiche Farbrechnung wie in PHP); beim Thema
  „Aus dem Logo“ werden Primär- und Akzentfarbe im Browser aus dem Bild gewonnen und serverseitig geprüft
  (zu helle Primärfarben werden für lesbare weiße Schrift abgedunkelt).

## Werbespot auf der Anmeldeseite

Unter „Noch kein Zugang?“ zeigt `anmelden.php` ein Vorschaubild (`assets/img/werbespot-vorschau.webp`). Ein Klick ersetzt
es durch den Videoplayer und startet den 45-Sekunden-Spot (`assets/video/kbs-werbespot.mp4`, 720p, mit Ton) samt deutschen
Untertiteln (`assets/video/kbs-werbespot.de.vtt`, in `.htaccess` als `text/vtt` ausgeliefert); Logik in
`assets/js/werbespot.js`. Ohne JavaScript öffnet der Link die Videodatei. Das Video wird erst nach dem Klick geladen.
Ausgangsmaterial, Referenzbilder und Prompt des Spots liegen im Hauptordner unter `werbevideo/`.

## Suite-Assistent (Hilfe-Chatbot) auf der Anmeldeseite

Unten rechts auf `anmelden.php` öffnet der Knopf „Fragen zur Suite“ (Navy mit KBS-Zeichen) den Suite-Assistenten
(`includes/anmelde-bot.php` mit `anmeldeBotDaten()`, Wissensbasis `assets/js/assistent-wissen.js`, Logik
`assets/js/anmelde-bot.js`, Gestaltung `.assistent-*` in `src/input.css`). Er beantwortet Fragen zur Suite (Anmeldung,
Organisations-ID, Passwort, Fehlversuche, Registrierung, Freigabe, Testzeitraum, Preise, Zahlungsweise, Apps, Paket Vereinsverwaltung, Mitglieder, Datenschutz,
Rechenzentrum, Support …) **ganz im Browser** per Stichwortsuche – keine Anfrage an den Server, kein KI-Modell. Vom Server
kommen beim Seitenaufbau nur App-Namen, Preise (`Apps::preise()`, auch der Paketpreis), `Apps::TEST_TAGE`, die Support-Kontakte und die Liste
der vorhandenen Aufnahmen.

- **Vorlesen mit Open-Source-Stimme:** Jede Antwort liegt vorab gesprochen als `assets/audio/assistent/<id>.mp3`
  (Piper mit **„de_DE-thorsten-medium“**, Thorsten-Voice, CC0 – kommerziell nutzbar; Lizenz in `LIZENZ.txt` daneben;
  bewusst nicht „thorsten-high“, das aus der englischen lessac-Stimme mit eigener Lizenz weitertrainiert ist). Abgespielt
  wird vom eigenen Server, kein Text geht an einen Dienst. Fehlt eine Aufnahme, liest ersatzweise eine Stimme auf dem
  Gerät (`localService`). Schalter „Antworten vorlesen“ gemerkt in `kbs-assistent-vorlesen`.
- **Antworten ändern:** Eintrag in `WISSEN` in `assets/js/assistent-wissen.js` (feste `id` = Dateiname, Stichwörter,
  Antwort; dynamische Antworten wie die Preise brauchen eine feste Sprechfassung `sprich`), danach die Aufnahmen neu
  erzeugen – nur geänderte werden neu gesprochen (Vergleich mit `texte.json`), verwaiste gelöscht:
  `PIPER_PYTHON=…/piper-venv/Scripts/python PIPER_STIMME=…/de_DE-thorsten-medium.onnx node bin/assistent-stimme.js`
  (Einrichtung von Piper und der Stimme im Kopf des Skripts; braucht `ffmpeg` im PATH). Die Aussprache von Abkürzungen,
  Telefonnummer und E-Mail regelt `sprechtext()` im Skript. Den Ordner `assets/audio/assistent/` mit hochladen.
- **Spracheingabe** nur mit Erkennung auf dem Gerät (`processLocally`, sonst kein Mikrofon-Knopf), wie im KI-Assistenten.
- **Chat leeren:** Papierkorb im Kopf des Fensters beendet Vorlesen und Zuhören, löscht den Verlauf und zeigt Begrüßung und Vorschläge wieder.

## Registrierung und Freigabe

- **Paket bei der Registrierung:** Abschnitt 4 zeigt das zur Rechtsform passende Paket mit Preis, Apps und Summe
  netto/brutto (`includes/paket-auswahl.php`, `assets/js/app-auswahl.js`); gewählt werden Testzeitraum oder Direktbuchung
  und die Zahlungsweise. Der Abschnitt Buchführung erscheint nur mit FIBU. Das gebuchte Paket mit Preis und die
  **monatlichen Gesamtkosten** (netto, USt, brutto) stehen auf der Erfolgsseite, in der Mail an den Betreiber
  (`Freigabe::anfrageMail`) und in der Registrierungsmail an den neuen Administrator (`Freigabe::eingangMail`).
- **Kostenloser Testzeitraum:** Statt direkt zu buchen kann die Organisation „Kostenloser Testzeitraum“ ankreuzen
  Gespeichert als `kbs_organisationen.testzeitraum = 1` mit den Apps des Pakets (`Apps::testStarten()`);
  der Zeitraum läuft **30 Tage ab der Freigabe** (`freigegeben_am`, `Apps::testBis()`, `Apps::TEST_TAGE`). Solange zeigt die
  Suite oben „noch X Tage“; danach sind alle Apps gesperrt (Übersicht und Einstellungen bleiben, Daten bleiben erhalten),
  mit Hinweis, sich an den Betreiber zu wenden (`Apps::an()`, `appSperrePruefen()`). Die Plattform-Verwaltung zeigt
  „Testzeitraum bis …“ bzw. „abgelaufen“; „Paket und Preise speichern“ beendet den Testzeitraum (`Apps::testBeenden()`)
  und schaltet das gewählte Paket frei (Mail an den Administrator). Betreiber-, Eingangs- und Freischalt-Mail nennen
  den Testzeitraum statt der Kosten.
- **Kunde werden nach dem Testzeitraum:** 31 Tage nach der Freigabe (`KundeWerden::ERINNERUNG_NACH_TAGEN`) fragt eine
  Mail im Design der Suite den Administrator, ob die Organisation Kunde werden möchte (Knopf auf
  `einstellungen/kunde-werden.php`). Verschickt wird sie von **`php bin/test-erinnerung.php`, das täglich per Cron laufen
  muss** (z. B. `15 8 * * * php …/ki-business-suite/bin/test-erinnerung.php`); jede Organisation bekommt sie einmal
  (`kbs_organisationen.test_erinnert_am`), ein gescheiterter Versand wird in `daten/fehler.log` protokolliert und beim
  nächsten Lauf wiederholt. Auf der Seite „Kunde werden“ (Einstellungen, nur Administratoren, solange der Testzeitraum
  läuft oder abgelaufen ist; verlinkt im Hinweis oben in der Suite) sieht der Administrator das Paket (mit dem für die
  Organisation geltenden Preis), wählt die Zahlungsweise und bestätigt AGB/AVV. `KundeWerden::abschliessen()` beendet den
  Testzeitraum, schaltet die Apps frei, speichert die Zahlungsweise und schickt dem Administrator die Willkommensmail
  (ohne Anhang; die Rechnung kommt aus der Plattform-Abrechnung, siehe unten); der Betreiber bekommt die Mail „Neuer
  Kunde nach dem Testzeitraum“.
- **Apps & Kosten (Kunden):** Nach dem Testzeitraum ersetzt die Seite „Apps & Kosten“ (`einstellungen/apps.php`, nur
  Administratoren) den Punkt „Kunde werden“. Sie zeigt das gebuchte Paket mit dem für die Organisation geltenden Preis;
  geändert werden kann die Zahlungsweise, außerdem lässt sich der Vertrag kündigen. `KundeWerden::zahlungsweiseAendern()`
  merkt den Wechsel zum Ende des Zeitraums vor (`PaketWechsel`) und schickt dem Betreiber die Mail „Die Zahlungsweise in
  der KI Business Suite wurde geändert: <Name des Administrators> – <Name der Organisation>“ **im Erscheinungsbild der
  Organisation** (`MailVorlage::stilFuerOrg()`: Zeichen der Suite (44 × 44 px, feste Maße) mit „KI Business Suite“ statt
  Logo und Name der Organisation im Kopf, Themenfarben für Farbband, Angaben und Fuß; im Fuß „KI Business Suite“, kein
  Knopf zur Plattform-Verwaltung). Empfänger `kbs-admin@hsc-sa.de` (überschreibbar mit `AENDERUNG_AN`), Absender
  `noreply@hsc-sa.de` (Feld `von` in `Mail::senden()`, änderbar über `MAIL_ABSENDER_NOREPLY`), in Kopie (Feld `cc`) der
  Administrator, der die Änderung vorgenommen hat, Gruß „Administrator - KI Business Suite“.
- **Rechnungen an die Kunden:** Die Registrierung und „Kunde werden“ verschicken keine Rechnung; ihre Mails nennen, wann
  die erste kommt. Alle Rechnungen erstellt die Plattform-Abrechnung (nächster Punkt). Rechnungssteller für AGB und
  AVV ist `RECHNUNG_BETREIBER` in `config.php` (Vorlage in `config.example.php`), das Zahlungsziel
  `RegistrierungsRechnung::ZAHLUNGSZIEL_TAGE` (14 Tage).
- **Plattform-Abrechnung** (`lib/PlattformAbrechnung.php`, `lib/AbrechnungPlan.php`, `lib/PaketWechsel.php`, Tabelle
  `kbs_plattform_abrechnungen`, Cron `bin/plattform-abrechnung.php`): Die Rechnungen sind normale Rechnungen der App
  „Rechnungen“ der Betreiber-Organisation (`KBS_EIGENE_ORG`; Nummern, PDF, Archiv, FIBU-Buchung; „bezahlt“ wird dort
  abgehakt, kein Mahnwesen). Versand mit PDF von `noreply@hsc-sa.de` an den ersten aktiven Administrator der
  Kunden-Organisation, Kopie an den Betreiber. Monatlich: am 1. für den Kalendermonat, ein angebrochener Startmonat ist
  gratis. Jährlich: 12 Monate im Voraus bei Vertragsstart und an jedem Jahrestag, auf jede
  Jahresrechnung 5 % Rabatt (`AbrechnungPlan::RABATT_PROZENT`). Ein Wechsel der Zahlungsweise gilt
  zum Ende des Zeitraums. Nach der Kündigung
  eines Jahresvertrags entsteht am Tag nach dem Vertragsende eine Gutschrift über die vollen Restmonate (mit offener
  Rechnung verrechnet, sonst überweist sie der Betreiber selbst). Ein vorgemerkter Wechsel der Zahlungsweise entfällt
  mit der Kündigung; Kündigungsbestätigung und Rücknahme sagen das (`kbs_kuendigungen.wechsel_entfallen`). Wer vor
  dem Start der Abrechnung ohne Testzeitraum registriert und erst danach freigeschaltet wurde, hat den ersten Zeitraum mit der
  alten Erstrechnung bezahlt: jährlich berechnet erst der erste Jahrestag, monatlich der erste 1. ab Vertragsbeginn
  + 1 Monat. Nicht berechnet werden Testzeitraum,
  Betreiber-Organisation, 0,00 €, „wartend“ und Zeiten nach dem Vertragsende; gesperrte Organisationen werden
  berechnet. Jede Zeile wird höchstens dreimal automatisch versucht, danach Mail an den Betreiber. Der Cron wendet
  außerdem fällige vorgemerkte Wechsel an (auch bei ausgeschalteter Abrechnung); Jahreskunden bekommen die erste Rechnung schon
  beim Vertragsstart (Freischaltung, „Kunde werden“).
- **Zahlungsweise:** Bei der Registrierung (ohne Testzeitraum) „Monatliche Zahlungsweise“ (Standard) oder „Jährliche
  Zahlungsweise“ (12 Monate im Voraus, mit 5 % Jahresrabatt auf den Nettobetrag); die Summe zeigt bei jährlich zusätzlich
  den Jahresbetrag brutto nach Rabatt.
  Gespeichert in `kbs_organisationen.zahlungsweise` (`Apps::zahlungsweiseSpeichern()`, Nachrüstung über
  `Db::nachruesten`). `Apps::abrechnung()` liefert Monate, netto, USt und brutto je Zahlungsweise; danach richten sich
  Registrierungs- und Betreiber-Mail (Angabe „Zahlungsweise“, Jahresbetrag) und die Erfolgsseite. Die
  Plattform-Verwaltung zeigt „monatliche“ bzw. „jährliche Zahlung“ an jeder Organisation.
- **AGB und AVV:** Die Registrierung verlangt die Pflicht-Checkbox „agb“ mit Links auf `AGB-KBS-2026.pdf` und
  `AVV-KBS-2026.pdf` (Wurzelverzeichnis, öffentlich abrufbar); ohne Zustimmung wird serverseitig abgelehnt. Die
  Auftragsverarbeitungsvereinbarung nach Art. 28 DSGVO ist laut § 13 AGB Vertragsbestandteil und hat Anlagen zu Daten
  und Betroffenen, TOMs und Unterauftragsverarbeitern (Hetzner; Amazon Bedrock in der EU-Region nur, wenn
  der Betreiber den KI-Zugang stellt – mit eigenem Schlüssel des Kunden ist es dessen Auftragsverarbeiter, § 5 Abs. 5).
  Texte in `lib/Agb.php` und `lib/Avv.php`, gemeinsamer Satz in `lib/RechtsPdf.php`; beide PDFs werden mit
  `php bin/agb-pdf.php` neu erzeugt (Anbieterangaben aus `RECHNUNG_BETREIBER` in `config.php`, Testzeitraum,
  Zahlungsziel und Bedrock-Regionen aus den Konstanten) und mitcommittet.
- **Organisations-ID:** Jede Organisation bekommt bei der Registrierung eine zufällige, eindeutige ID im Format
  `KBS-123456` (`kbs_organisationen.kennung`, eindeutiger Index; `Organisationen::kennungErzeugen()`). Sie steht auf der
  Erfolgsseite der Registrierung, in der **Registrierungsmail an den Administrator** (`Freigabe::eingangMail`, sofort nach
  dem Absenden), in der Freischalt-Mail, unter Einstellungen → Organisation und in der Plattform-Verwaltung. **Bei der
  Anmeldung ist sie Pflicht** (Feld „Organisations-ID“; Eingabe auch klein oder ohne „KBS-“). Eine falsche oder fehlende ID
  zählt als Fehlversuch und ergibt dieselbe Meldung wie ein falsches Passwort. Plattform-Administratoren geben ihren
  Benutzernamen als Organisations-ID ein (z. B. `admin.kbs`) oder lassen das Feld leer. Bestehende Organisationen bekommen ihre ID beim Nachrüsten (`Db::aktualisieren()`); ihre Benutzer brauchen sie
  danach für die Anmeldung – die Plattform-Verwaltung zeigt sie.
- Selbst registrierte Organisationen warten auf Freigabe (`kbs_organisationen.freigabe_status = 'wartend'`, außerdem
  `'gesperrt'`, siehe Plattform-Verwaltung); bis
  dahin lehnt die Anmeldung ab (Hinweis erst nach richtigem Passwort). Organisationen, die vor dieser Regel
  angelegt wurden, gelten als freigegeben.
- Nach dem Absenden geht eine Mail im Design der Suite an `FREIGABE_AN` (kbs-admin@hsc-sa.de) mit den Angaben und einem Link
  auf `freigabe.php?org=…&s=…` (64 Hex-Zeichen; in der Datenbank steht nur der SHA-256-Hash). Dort **Genehmigen**
  (schaltet frei und mailt dem Administrator) oder **Ablehnen und löschen** (entfernt Organisation, Benutzer und
  Logo). Der Link gilt nur einmal. Scheitert der Versand, bleibt die Registrierung gespeichert; der Grund steht in
  `daten/fehler.log`.
- Mails, die die Suite selbst versendet, haben ein eigenes Design passend zum Logo: `lib/MailVorlage.php`
  (`html()`/`text()`; weißer Kopf mit `assets/img/mail-logo.jpg` per CID, Farbband Blau → Violett, Angaben-Tabelle,
  Knopf, dunkler Fuß; Tabellen-Layout mit Inline-Styles für Outlook). Nicht das HSC-SA-Design. `lib/Mail.php`
  verschickt sie über `Mailversand` (PHPMailer), beides in `lib/`,. `MAIL_MODUS = 'datei'` (lokal) sendet nichts, sondern legt die Mail als HTML in
  `daten/test-mails/` ab; auf dem Server `'mail'` (PHP `mail()` des Webspace, Absender `SMTP_ABSENDER`).
  Links in Mails bauen auf `OEFFENTLICHE_URL` auf, nie auf dem Host-Kopf der Anfrage.

## Einrichtungsassistent

Nach der Anmeldung führt `einrichtung.php` Administratoren durch die Grundeinrichtung: Organisation, Erscheinungsbild, Buchführung, E-Mail, Kalender, KI-Zugang (Amazon Bedrock, Mistral, Claude oder GPT, `Einrichtung::KI_ANBIETER`). Er erscheint, solange ein Schritt offen ist, auch für bestehende Organisationen, sperrt aber nichts. „Später weitermachen“ verlässt ihn bis zur nächsten Anmeldung, „Ohne Assistent einrichten“ beendet ihn für die Organisation. Erneut aufrufen: Einstellungen → Einrichtungsassistent.

- Ob ein Schritt erledigt ist, ergibt sich aus den gespeicherten Daten (`lib/Einrichtung.php`). Nur Beenden und „Brauche ich nicht“ stehen in `kbs_organisationen` (`assistent_beendet_am`, `assistent_ohne`).
- Gespeichert wird mit denselben Methoden wie in den Einstellungen. Die Schritte liegen unter `includes/einrichtung/`.
- Vorausgewählte Bedrock-Modelle: `Einrichtung::KI_VORAUSWAHL` (zurzeit leer). Beim Speichern wird der Schlüssel geprüft und jedes angekreuzte Sprachmodell einmal aufgerufen (je höchstens 20 s, zusammen rund 90 s). Ein schon genutztes Standardmodell bleibt, solange es nicht scheitert.
- Plattform-Administratoren und abgelaufene Testzugänge sehen den Assistenten nach der Anmeldung nicht.

## Plattform-Verwaltung (Betreiber)

- **Plattform-Administratoren** (Tabelle `kbs_plattform_admins`, `lib/Plattform.php`) gehören zu keiner Organisation.
  Sie melden sich auf der normalen Anmeldeseite an und landen direkt auf **`plattform/index.php`**: Liste aller
  Organisationen (wartende zuerst) mit Status, erstem Administrator, Zahl der Benutzer und letzter Aktivität, Filter nach
  Status. Aktionen: **Freigeben** (wartend → freigegeben), **Sperren** (Anmeldung nicht mehr möglich, laufende Sitzungen
  enden bei der nächsten Anfrage, Daten bleiben erhalten), **Sperre aufheben** und **Löschen** (endgültig, mit
  Eingabe „LÖSCHEN“; entfernt alle Daten, Logo und Profilbilder) sowie **Höchstzahl Benutzer** je Organisation
  (aktive Benutzer, Standard 20, 1 bis 999; die Liste zeigt „x aktiv von höchstens y“). Fachdaten der Organisationen sieht der
  Plattform-Admin nicht. Dazu „Mein Passwort ändern“.
- **Gebuchtes Paket** je Organisation: Unter jeder Organisation die beiden Pakete zur Auswahl mit je einem eigenen
  Preisfeld; Übersicht, Einstellungen, KI-Assistent, Taschenrechner, Tabellenkalkulation und Notizblock sind immer da. „Paket und Preise speichern“ prüft die Auswahl
  (`Apps::auswahlPruefen()`), speichert Paket und abgeleitete `apps_aus` (`Apps::paketeSpeichern()`) – ein Paketwechsel gilt
  sofort – und beendet einen laufenden Testzeitraum. Apps außerhalb des Pakets verschwinden aus dem Menü, aus der Übersicht (Kacheln, Listen, erste
  Schritte) und aus den Einstellungen; Querverweise anderer Apps entfallen (z. B. „Rechnung erstellen“ im CRM, „Offene
  Zeiten abrechnen“, Links auf Kontakte). Eine Rechnung wird ohne FIBU nur als bezahlt markiert, ohne Buchung. Der
  KI-Assistent bekommt keine Werkzeuge, keine Suchbereiche und keine Hilfethemen abgeschalteter Apps. Direkte Aufrufe sperrt
  `appSperrePruefen()` zentral aus `includes/bootstrap.php` (Seiten → Übersicht mit Hinweis, JSON-Schnittstellen → 403);
  neue Ordner einer App brauchen einen Eintrag in `Apps::SCHALTBAR` bzw. `Apps::ausPfad()` und eine Zuordnung zu einem
  Paket. Bei jeder Änderung bekommt der Administrator der Organisation eine Mail (`Plattform::appsMail`) mit den
  verfügbaren, neu freigeschalteten und weggefallenen Apps und den neuen Kosten; die Daten abgeschalteter Apps bleiben erhalten.
- **Preise der Pakete** (aufklappbarer Bereich oben auf der Plattform-Seite): eine Preisliste für die ganze Plattform,
  je Paket ein Betrag pro Monat **netto zzgl. 19 % USt** (Tabelle `kbs_app_preise`, Cent; leer = 0;
  `Apps::preisPositionen()`, `Apps::preise()`, `Apps::preiseSpeichern()`, `Apps::kosten()`).
- **Eigener Preis je Organisation:** jedes Paket hat ein Preisfeld (Platzhalter = Preis der Preisliste,
  leer = Preisliste, 0 erlaubt), gespeichert in `kbs_organisationen.app_preise` (JSON `{preis-schlüssel: Cent}`;
  `Apps::orgPreise()`, `Apps::preiseFuer()`, `Apps::orgPreiseSpeichern()`). Summe und Mail nutzen die geltenden Preise;
  ändern sich nur Preise, nennt die Mail „die monatlichen Preise Ihrer Apps“. Ein ungültiger Betrag speichert nichts.
- Daten exportieren: `kbs_app_preise` und das Laufprotokoll `kbs_plattform_abrechnungen` gehören zu keiner Organisation
  (`OrgExport::GLOBAL`).
- **Abrechnung** (Abschnitt der Plattform-Verwaltung): alle Rechnungen und Gutschriften mit Organisation, Art, Zeitraum,
  Betrag, Lauf-Status, Zahlstatus (offen, überfällig, bezahlt, auszuzahlen …) und Fehlermeldung; Fehler zuerst, höchstens
  100, 0-€-Zeiträume ausgeblendet. **„Erneut versuchen“** führt dieselbe Zeile noch einmal aus (keine neue Nummer),
  **„Alle erneut versuchen“** alle Zeilen mit Fehler. Oben stehen Hinweise, wenn die Abrechnung nicht eingeschaltet ist
  oder Angaben der Betreiber-Organisation fehlen. Eine in der App „Rechnungen“ stornierte Plattform-Rechnung wird
  **nicht** erneut berechnet (die Zeile bleibt „versendet“) – eine Ersatzrechnung dort von Hand erstellen. Eine
  stornierte Gutschrift dagegen gibt die Rechnungszeile wieder frei: Eine spätere Kündigung bekommt ihre Gutschrift
  (Schlüssel `gutschrift:<Zeile>:k<Kündigung>`; nie zwei gültige Gutschriften je Zeile).
- **Daten exportieren (ZIP)** je Organisation (`lib/OrgExport.php`, ZIP ohne die PHP-Erweiterung zip über
  `lib/ZipSchreiber.php`): `sql/NN_<tabelle>.sql` je Tabelle mit `CREATE TABLE IF NOT EXISTS` und den Zeilen der
  Organisation – **entschlüsselt**, in Import-Reihenfolge nummeriert, in eine leere MySQL/MariaDB einspielbar;
  `csv/NN_<tabelle>.csv` mit denselben Zeilen für Excel (UTF-8 mit BOM, Semikolon, Formeln entschärft);
  `rechnungen-pdf/<nummer>.pdf` für alle gestellten und stornierten Rechnungen (stornierte als
  `<nummer>_storniert.pdf`; beim Export erzeugt; scheitert ein PDF, bricht der Export ab). Ohne ZIP64: über 65.534
  Einträge oder 4 GiB bricht der Export ab. Auf dem Server fehlende Dateien stehen in `LIESMICH.txt` und in der Übersicht (`fehlend`);
  `dateien/logo.<endung>` und `dateien/profilbilder/<benutzername>.<endung>` im Originalformat, Personaldokumente und die
  aktiven Dateien des Archivs (`dateien/archiv/<archivnummer>_<name>`, entschlüsselt); `LIESMICH.txt`.
  Ohne Passwort-Hashes, Datenschlüssel, Freigabe- und KI-Schlüssel. Verläufe des KI-Assistenten sind privat: im
  Selbst-Export nur die eigenen, im Kündigungs-Export keine (`OrgExport::NIEMAND`), im Export des Betreibers alle. Eine neue `kbs_`-Tabelle braucht `org_id` oder
  einen Eintrag in `OrgExport::UEBER_ELTERN` bzw. `GLOBAL`, sonst bricht der Export ab (statt Daten wegzulassen).
- Bei jeder Aktion bekommt der Administrator der Organisation eine Mail im Design der Suite (`MailVorlage`):
  Freischaltung (`Freigabe::bestaetigungMail`), Sperre, Aufhebung der Sperre, Löschung bzw. „Registrierung nicht
  freigegeben“ (`Plattform::…Mail`). Der Freigabe-Link aus der Betreiber-Mail funktioniert weiterhin.
- **Manuelles Löschen** (`Plattform::sofortLoeschen()`): Jede Organisation außer der eigenen lässt sich in der
  Plattform-Verwaltung endgültig löschen. Der Kunde exportiert seine Daten vorher selbst (Einstellungen → Datensicherung).
  Registrierungen, abgelaufene Testkonten und Konten ohne Pakete verlangen „LÖSCHEN“, alle anderen die Organisations-ID
  und den Haken zum Export – und dass die eigene Organisation als `KBS_EIGENE_ORG` eingetragen ist. Eine laufende
  Kündigung wird abgeschlossen, noch nicht gestellte Abrechnungen entfallen (die Rückmeldung nennt sie);
  Erstattungen für vorausbezahlte Jahresrechnungen legt der Betreiber selbst an.
- **Kündigung, Löschung und Löschprotokoll** (`lib/Kuendigung.php`, Tabelle `kbs_kuendigungen`, Cron `bin/kuendigungen.php`):
  Nach dem Vertragsende ist die Organisation „beendet“ (eigener Filter; „Freigeben“, „Sperren“ und „Paket und Preise
  speichern“ lehnen das ab, Letzteres schon ab der Kündigung). Beendete Verträge stehen oben unter **„Anstehende
  Löschungen“** mit Export, Link, Downloads und – sobald gelöscht werden darf – der Markierung **„überfällig“**.
  Gelöscht werden darf frühestens 30 Tage nach dem Vertragsende, nach Ablauf des Download-Links und nur mit geprüftem
  Export; ab dann erinnert der Cron den Betreiber **wöchentlich** per Mail. Aktionen: **Link verlängern** (derselbe
  Link per Mail an die Administratoren, gilt 30 Tage ab der Zustellung; scheitert die Mail, gilt der bisherige Link
  unverändert weiter und der nächste Lauf stellt die Verlängerung zu), **Löschung stoppen und wieder freischalten** (Organisation wieder „freigegeben“, Export und Link
  vernichtet, Mail an Kunde und Betreiber) und **Endgültig löschen** (Organisations-ID eintippen; fehlen Dateien im
  Export oder wurde der Link nie zugestellt, zusätzlich ausdrücklich bestätigen; vorher wird das abgelegte ZIP gegen
  seine Prüfsumme geprüft). Gelöscht werden alle Zeilen und Dateien der Organisation und das ZIP, danach Bestätigung an
  Kunde und Betreiber. Der bisherige Löschknopf jeder Organisation übergeht bei laufender Kündigung Frist, Link und
  Exportprüfung – er warnt dann und verlangt statt „LÖSCHEN“ die Organisations-ID; er schließt die Kündigung ebenso ab
  und entfernt das ZIP. Liegt das Vertragsende beim Erfassen einer Kündigung vor heute, verlangt die Verwaltung eine
  ausdrückliche Bestätigung dieses Datums. Alle
  diese Schritte, Download und Cron laufen unter derselben Sperre je Kündigung (`GET_LOCK`); ist sie belegt, bitte kurz
  warten. Das **Löschprotokoll** (aufklappbar unten, nur Plattform-Administratoren) zeigt Organisation, Administrator,
  Pakete, Preis, Zahlungsweise, Zeitpunkte, Prüfsumme und Begründung; Namen, Adressen und Begründung liegen mit dem
  App-Schlüssel verschlüsselt. 3 Jahre nach Löschung bzw. Rücknahme entfernt der Cron den Eintrag.
- Benutzernamen sind **je Organisation** eindeutig (`uq_kbs_benutzer_org_name`): Verschiedene Organisationen dürfen
  denselben Namen vergeben, die Anmeldung findet den Benutzer über Organisations-ID und Benutzername. Plattform-
  Administratoren sind unter sich eindeutig und melden sich ohne Organisations-ID an.
- Anlegen oder Passwort neu setzen (wiederholbar): `KBS_PASSWORT='…' php bin/plattform-admin.php admin.kbs "KBS-Administrator"`;
  gegen die Server-Datenbank mit `KBS_KONFIG=server` davor (nutzt `config.server.php`). Ein vorgegebenes Passwort darf
  kürzer als die Passwortregel sein (mindestens 8 Zeichen, mit Warnung) – danach auf der Plattform-Seite ändern.

## Sicherheit

- Passwörter mit `password_hash` (Argon2id, sonst bcrypt), mindestens 10 Zeichen mit Ziffer/Sonderzeichen.
- Benutzerliste bei der Anmeldung nur auf bekannten Geräten (`lib/BekannteGeraete.php`, `anmelde-benutzer.php`): Nach einer erfolgreichen Anmeldung merkt sich der Browser die Organisation 180 Tage lang im signierten Cookie `kbs_geraet`; dort ersetzt nach Eingabe der Organisations-ID eine Auswahl (Name und Benutzername der aktiven Benutzer) das Feld. Auf anderen Geräten oder wenn der gemerkte Benutzer deaktiviert ist, bleibt es beim Eingabefeld.
- Anmeldesperre: 5 Fehlversuche je Organisations-ID und Benutzername bzw. 20 je IP in 15 Minuten; gleiche Meldung bei unbekanntem Namen.
- **„Passwort ändern?“** unter dem Passwortfeld der Anmeldung (`passwort-neu.php`, `lib/PasswortNeu.php`): Mit
  Organisations-ID, Benutzername und Roboterprüfung wird ein zufälliges Passwort mit 10 Zeichen (Groß-/Kleinbuchstaben,
  Ziffer, Sonderzeichen, ohne verwechselbare Zeichen) per Mail im Design der Suite an die Adresse im Profil geschickt.
  Damit niemand fremde Zugänge sperren kann, **gilt das bisherige Passwort weiter**: Das neue steht nur als Hash in
  `kbs_benutzer.neues_passwort_hash`, gilt 24 Stunden und wird bei der ersten Anmeldung damit zum eigentlichen Passwort
  (danach Hinweis, ein eigenes zu wählen); eine Anmeldung mit dem bisherigen Passwort oder eine Passwortänderung verwirft
  es. Die Rückmeldung ist immer gleich (verrät nicht, ob es den Benutzer gibt); höchstens 3 Anforderungen je
  Benutzername und 10 je IP pro Stunde. Gesperrte Organisationen, inaktive Benutzer und Plattform-Administratoren
  bekommen keine Mail.
- „Ich bin kein Roboter“ ohne Google: Rechenaufgabe im Browser (SHA-256-Proof-of-Work, HMAC-signiert, einmalig,
  10 Minuten gültig) plus Honigtopf-Feld und Mindestausfüllzeit (`lib/Captcha.php`, `assets/js/captcha.js`).
  Läuft im Browser nur über HTTPS oder localhost (Web Crypto).
- Sitzung: neue ID beim Anmelden, `HttpOnly`, `SameSite=Lax`, `Secure` unter HTTPS, 2 Stunden Leerlauf.
  CSRF-Token in allen Formularen und JSON-Aufrufen (`X-CSRF-Token`), Abmelden nur per POST.
- Content-Security-Policy ohne Inline-Skripte; Logos nur PNG/JPG/WebP bis 2 MB mit Zufallsnamen, Auslieferung nur
  angemeldet über `logo.php`. `.htaccess` sperrt `config.php`, `lib/`, `includes/`, `bin/`, `tests/`, `daten/`,
  `src/`, `node_modules/`, SQL- und Markdown-Dateien sowie Teilvorlagen `_*.php`.
- KI-Schlüssel AES-256-GCM-verschlüsselt (`lib/Krypto.php`, Schlüssel `APP_SCHLUESSEL` in `config.php` – nach dem
  Einsatz nicht mehr ändern, sonst sind gespeicherte Schlüssel unlesbar).

## Verschlüsselung der Daten

Alle persönlichen, Finanz- und Projektdaten der Organisationen stehen verschlüsselt in der Datenbank (`lib/Tresor.php`).
Wer nur die Datenbank (oder eine Sicherung davon) hat, kann sie nicht lesen – wichtig, weil `meine_datenbank` mit fremden
Anwendungen geteilt wird.

- **Verfahren:** AES-256-GCM (authentifiziert – jede Veränderung am Geheimtext fällt auf), zufälliger IV je Wert,
  die Organisation als zusätzliche Prüfangabe (AAD). SHA-256 allein wäre ungeeignet: Ein Hash lässt sich nicht
  zurückrechnen, die Daten wären nicht mehr lesbar.
- **Schlüssel (Envelope Encryption):** Jede Organisation hat einen eigenen zufälligen 256-Bit-Datenschlüssel in
  `kbs_organisationen.daten_schluessel`, verpackt mit dem Hauptschlüssel. Der Hauptschlüssel wird per HKDF-SHA256
  aus `DATEN_SCHLUESSEL` in der config abgeleitet und steht nie in der Datenbank. Wird eine Organisation gelöscht,
  verschwindet ihr Schlüssel – Reste in Sicherungen sind unlesbar.
- **`DATEN_SCHLUESSEL` sichern und nie ändern.** Ohne ihn sind alle Daten verloren. Getrennt von der Datenbank
  aufbewahren (z. B. Passwortmanager). Fehlt er in der config, bricht die App mit einer Meldung ab, statt mit einem
  anderen Schlüssel zu verschlüsseln.
- **Verschlüsselt** (`Tresor::SPALTEN`): Stammdaten der Organisation inkl. Steuernummer und Bankverbindung; Name und
  E-Mail der Benutzer; alle Kontaktdaten und Notizen; Verkaufschancen (Titel, Wert, nächster Schritt, Notiz) und
  CRM-Verlauf; Projekte (Name, Fördergeber, Budget, Sach- und Fremdkosten, Stundensatz, Beschreibung), Geschäftsfelder (Name), Meilensteine (Titel), Projektrisiken (Titel, Maßnahme), Aufgaben und Zeiten (Stunden, Text); Rechnungen
  (Empfänger, Texte, Beträge) und Positionen; Buchungstexte und alle Beträge der FIBU (EÜR und Doppik,
  Anfangsbestände); Gesprächsverlauf und Freigaben des KI-Assistenten; im Archiv Dateiname, Schlagwörter, Beschreibung,
  Protokollangaben und die Dateien selbst.
- **Lesbar bleiben**, weil die Datenbank damit filtert, sortiert oder verknüpft: Kennungen und Verknüpfungen,
  Datumsangaben, Status, Phasen, Steuersätze, Beleg- und Rechnungsnummern, Benutzernamen (Anmeldung), die Namen der
  EÜR-Konten und -Kategorien sowie der Kontenplan (SKR03/SKR04), Thema/Logo-Einstellungen.
- **Technik:** Gelesen wird automatisch – `TresorStatement` (als `PDO::ATTR_STATEMENT_CLASS`) entschlüsselt beim
  Abholen jede Zeile. Geschrieben wird mit `Tresor::werteZu()`/`Tresor::zu()`. Suchen, Sortieren und Summieren über
  verschlüsselte Spalten geschieht in PHP (`Tresor::passt()`, `Tresor::sortieren()`, Summen in den Klassen), nicht
  in SQL. Neue verschlüsselte Spalten: in `Tresor::SPALTEN` eintragen, als `TEXT` anlegen, beim Schreiben verschlüsseln.
- **Bestehende Datenbanken** stellt die erste Anfrage nach dem Hochladen selbst um (`Db::aktualisieren()`): fehlende
  Spalten, `TEXT` statt `DECIMAL`/`VARCHAR`, Prüfregel auf Soll/Haben entfernt, vorhandene Daten verschlüsselt.
  Der erreichte Stand steht in `daten/schema-stand-<Datenbank>.txt` (je Datenbank, nicht versioniert).

## Lokal starten und testen

1. XAMPP-MariaDB starten: `C:\xampp\mysql\bin\mysqld.exe --standalone`
2. `config.example.php` nach `config.php` kopieren, `APP_SCHLUESSEL` setzen (`php -r "echo bin2hex(random_bytes(32));"`).
3. `php bin/db-aufbauen.php` (legt `ki_business_suite` und die Tabellen an)
4. `php -S localhost:8010 router.php` (der Router sperrt dieselben Pfade wie `.htaccess`) → http://localhost:8010/registrieren.php
5. Tests: `php tests/run.php [Filter]` – jeder Lauf legt eine eigene Datenbank `ki_business_suite_test_<Prozessnummer>` an und löscht sie am Ende wieder; mehrere Läufe können gleichzeitig laufen (nur gegen lokale Datenbank).
   Der KI-Assistent wird mit einer Attrappe statt eines echten KI-Anbieters getestet.
   Die Tests erwarten eine `config.php` ohne Betreiberangaben: aus der Vorlage `AENDERUNG_AN`, `SUPPORT_AN`,
   `SUPPORT_TELEFON`, `WEBSEITE_URL`, `AVV_UNTERSCHRIFT`, `AVV_UNTERSCHRIEBEN_AM`, `MAIL_ABSENDER_NOREPLY` und
   `RECHNUNG_BETREIBER` entfernen und `FREIGABE_AN = 'kbs-admin@hsc-sa.de'` setzen.

## Neu installieren (anderer Webspace, andere Domain)

`installiere_kbs_neu.php` richtet eine leere Umgebung ein. Benötigt werden ein Webspace mit Apache (`.htaccess`),
PHP 8.1+ (`pdo_mysql`, `mbstring`, `openssl`, `curl`, `dom`, `xmlwriter`, `zip`, `fileinfo`, `iconv`, `zlib`),
eine MariaDB ohne `kbs_`-Tabellen, HTTPS und vier Cronjobs.

1. Auf GitHub das ZIP des Repositorys herunterladen (*Code → Download ZIP*).
2. Das ZIP und die darin enthaltene `installiere_kbs_neu.php` per FTP in den leeren Zielordner hochladen.
3. `https://deine-domain/ordner/installiere_kbs_neu.php` aufrufen und den Schritten folgen. Der Installationscode
   steht in `kbs-installationscode.php` im selben Ordner.
4. Am Ende die angezeigten Cronjobs beim Anbieter eintragen und AGB sowie AVV prüfen.

Den `DATEN_SCHLUESSEL`, den die Seite anzeigt, getrennt von der Datenbank aufbewahren: ohne ihn sind die Daten verloren.
Die Seite löscht sich beim Abschluss selbst und arbeitet in einem eingerichteten Ordner nicht mehr.

### Eine so eingerichtete Umgebung aktualisieren

Vorher Datenbank und Ordner sichern und die Cronjobs anhalten. Dann die Dateien des neuen Stands in dieser Reihenfolge
hochladen: `lib/` ohne `Db.php` (darin `Tresor.php` vor `TresorStatement.php`) → `schema.sql` → `lib/Db.php` → `includes/`,
`assets/` und Seiten. Kommt `Db.php` vor `schema.sql`, gilt der Datenbankstand als erledigt, obwohl Tabellen fehlen.
**Nicht** hochladen: `config.server.php`, `daten/`, `AGB-KBS-2026.pdf`, `AVV-KBS-2026.pdf` und `installiere_kbs_neu.php`.
Danach die Cronjobs wieder einschalten. Haben sich AGB oder AVV geändert, die PDFs mit einem einmaligen Cronjob neu
erzeugen: `php …/bin/agb-pdf.php --server`.

Die Vorlese-Stimme kommt aus dem GitHub-Release `stimme-1`. Das Paket baut `php bin/stimme-paket.php`; die
ausgegebene Prüfsumme gehört als `KBS_STIMME_SHA256` in die Installationsseite.

## Auf den Server bringen (hsc-sa.de/ki-business-suite/)

1. Die lokale, nicht versionierte `config.server.php` (Zugang zu `meine_datenbank` über TLS, eigener `APP_SCHLUESSEL`,
   `BASIS_URL = '/ki-business-suite'`) unverändert mit hochladen. Auf dem Webserver hat sie Vorrang vor `config.php`
   (`includes/bootstrap.php`); lokal gilt weiter `config.php`. Den `APP_SCHLUESSEL` danach nicht mehr ändern.
2. Tabellen: am 18.11.2026 in `meine_datenbank` angelegt (22 Tabellen `kbs_…`). Neue Tabellen (z. B. der App Marketing)
   legt `Db::aktualisieren()` bei der ersten Anfrage nach dem Hochladen selbst aus `schema.sql` an (nur
   `CREATE TABLE IF NOT EXISTS kbs_…`, fremde Tabellen bleiben unberührt). Änderungen an
   bestehenden Tabellen (neue Spalten, Umstellung auf verschlüsselte `TEXT`-Spalten, Verschlüsselung vorhandener
   Daten) erledigt `Db::aktualisieren()` bei der ersten Anfrage nach dem Hochladen – **vorher eine Sicherung der
   `kbs_`-Tabellen ziehen.** `config.server.php` braucht dafür `DATEN_SCHLUESSEL` (siehe „Verschlüsselung der Daten“).
   In `config.server.php` außerdem `OEFFENTLICHE_URL`, `MAIL_MODUS = 'mail'` und `SMTP_ABSENDER` setzen (siehe `config.example.php`).
   Die Plattform-Abrechnung wird **am Tag des Uploads** in der Plattform-Verwaltung unter „Abrechnung“ eingeschaltet
   („Abrechnung ab heute einschalten“): Vorher entsteht keine Rechnung, auch keine erste; Zeiträume vor diesem Tag
   werden nie berechnet. Ausschalten geht nur, solange noch keine Abrechnung entstanden ist. (`ABRECHNUNG_AB` in
   `config.server.php` ist nicht nötig; ist es gesetzt, geht es vor.) **Vor dem Upload alle wartenden Registrierungen freigeben oder ablehnen** – ohne Testzeitraum haben
   sie mit der alten Registrierungsmail schon die erste Rechnung bekommen (wer vor dem Start ohne Testzeitraum
   registriert und erst danach freigeschaltet wird, bekommt den ersten Zeitraum ohnehin nicht noch einmal berechnet;
   das ist nur das Sicherheitsnetz). In der Betreiber-Organisation (`KBS_EIGENE_ORG`) vorher Anschrift und Steuernummer oder USt-IdNr.
   sowie die IBAN (steht in der Rechnungsmail) unter Einstellungen → Organisation eintragen, die FIBU-Art wählen (EÜR
   oder doppelte Buchführung) und die Apps FIBU und Rechnungen freischalten – ohne Anschrift, Steuernummer/USt-IdNr.,
   IBAN, FIBU-Art und diese Apps schlägt jede Rechnung fehl. „Kleinunternehmer“ prüfen (davon hängen die 19 % USt ab).
   AGB-Änderungen rechtlich prüfen lassen und Bestandskunden nach § 16 AGB ankündigen.
3. Den Ordner hochladen **ohne** `node_modules/`, `src/`, `tests/` und ohne die lokale `config.php`; `.htaccess`
   muss mit. `daten/logos/` muss für PHP beschreibbar sein.
4. Prüfen: `https://hsc-sa.de/ki-business-suite/config.php`, `…/lib/Db.php` und `…/daten/kuendigungen/x` müssen 403
   liefern (die Datenexporte gekündigter Organisationen dürfen nie direkt abrufbar sein).
5. Cronjobs: die vier Sammelaufrufe aus dem Abschnitt „Cronjobs“ weiter oben.
6. Schreibrechte: `daten/personal/` muss für
   PHP beschreibbar sein (Personaldokumente, verschlüsselt), ebenso `daten/archiv/` (Dateien des Archivs, verschlüsselt und
   schreibgeschützt – bei Sicherungen mitnehmen) und `daten/kuendigungen/` (verschlüsselte Datenexporte gekündigter
   Organisationen). `daten/kuendigungen/` muss für **beide** beschreibbar sein: für PHP im Webserver (Download, Löschen,
   Stoppen) und für den Benutzer des Cronjobs (Export). PHP legt den Ordner bei Bedarf selbst an, immer über
   `ExportAblage::ordner()` mit Modus 0770 (Besitzer und Gruppe), egal wer zuerst kommt; laufen Webserver und Cron unter
   verschiedenen Benutzern, müssen sie dieselbe Gruppe haben – sonst den Ordner vorher selbst anlegen und die Rechte
   passend setzen. `bin/kuendigungen.php` hebt `memory_limit` auf mindestens 1024M an. Bei großen Exporten außerdem
   `wait_timeout` der MariaDB prüfen (`SHOW VARIABLES LIKE 'wait_timeout'`): Der Export hält die Verbindung während des
   Packens offen. Bricht ein Export trotzdem ab (Speicher, Zeit, Verbindung), meldet das der nächste Lauf dem Betreiber
   per Mail und versucht es am Tag darauf erneut.
