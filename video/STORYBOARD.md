---
format: 1080x1920
duration: 30s
message: "Buchhaltung, Kunden, Rechnungen, Projekte und Marketing – an einem Ort, mit einem KI-Assistenten, der deine Zahlen kennt."
arc: Demo Loop — Frage → Produkt → Antwort 1 → Antwort 2 → Antwort 3 → Vertrauen → CTA
audience: "Inhaber kleiner Unternehmen, Büros und Vereine im deutschsprachigen Raum"
mode: collaborative
music: light calm corporate tech underscore, soft piano and warm pads, positive and unobtrusive, no vocals
---

## Video direction

**Bild und Zone:** 1080×1920. Ein durchgehender vertikaler Chat mit dem WebAgent auf dem Navy-Verlauf aus `frame.md`
(`bg` #081133 → `navy` → `indigo`, weiche Lichtflecken Cyan/Blau/Violett). Alle Inhalte in den oberen ~80 %, rechts
~12 % Rand frei (Shorts-Bedienelemente). Die Chat-Kopfzeile (Avatar `kbs-zeichen`, „WebAgent“, „KI Business Suite“,
grüner Online-Punkt) steht in Frame 1–5 pixelgleich an derselben Stelle – sie ist der Anker, der die Szenen zu einem
Film verbindet; nur der Verlauf darunter bewegt sich.

**Palette nach Rollen:** Text `text` (weiß), Nebentext `text-muted`, Zahlen und Akzente `primary` (Cyan), Nutzerblasen
Verlauf `blue` → `violet`, Antwortkarten `card-bg` mit `border`, „bezahlt/sicher“ `positive`. Schrift nur Plus Jakarta Sans
(lokal) über die Rollen aus `frame.md`; Zahlen mit `tabular-nums`.

**Bewegung und Enthüllungsmodell:** Ohne Sprecher folgt jede Enthüllung dem **Lesetakt**: Frage tippt → Antwort
erscheint → Zahl zählt → Detail rastet ein. Nie alles auf einmal; die zweite Hälfte jedes Frames enthüllt noch etwas.
Lange, ruhige Ausklänge (`power3`/`expo.out`), kleine Federn nur für Chat-Blasen (Spring-Pop). Während eines Halts
bewegt sich höchstens der blinkende Cursor oder der Online-Punkt.

**Rhythmus:** 01 schnell (Tippen) → 02–04 gleichmäßiger Frage-Antwort-Takt → 05 ruhiger (Vertrauen, kurzer Halt) →
06 Endkarte mit langem, stillem Halt (letzte ~2,5 s).

**Niemals:** Folienshow (alles vorne, dann Stillstand), Bildschirmschoner (alles schwebt unabhängig), Stockfotos,
Google Fonts, harte Schatten, schwebende Bokeh-Kugeln, Inhalte in der Shorts-Zone, das Original-Logo mit dunkler Schrift
auf Navy (stattdessen Zeichen + weiße Wortmarke).

## Frame 1 — Frag dein Unternehmen

- scene: Große Zeile „Frag dein Unternehmen.“, darunter tippt jemand „Wie läuft mein November?“ ins Chatfeld und sendet
- voiceover: ""
- duration: 4s
- transition_in: cut
- status: animated
- sketch: storyboard.html#frame-01
- src: compositions/frames/01-frag-dein-unternehmen.html
- type: hook
- persuasion: Direkte Ansprache + Neugier (eine Frage, die jeder Inhaber kennt)
- beat: curiosity
- asset_candidates: assets/kbs-zeichen.png — Sechseck-Zeichen als Avatar des WebAgents in der Chat-Kopfzeile

narrativeRole: Öffnet mit der Frage, die sich jeder Unternehmer stellt – und zeigt, dass man sie jetzt einfach stellen kann.
keyMessage: Du kannst dein Unternehmen einfach fragen.

Text im Bild: „Frag dein Unternehmen.“ · Eingabe: „Wie läuft mein November?“

- blueprint: prompt-type-submit-generate (Adapt)
- focal: assets/kbs-zeichen.png
- roles: kbs-zeichen = supporting (Avatar in der Kopfzeile)
- handoff_out: Nutzerblase „Wie läuft mein November?“ – rechtsbündig, rechter Rand x=930, Oberkante y≈1000 (aus dem Feld aufsteigend), scale 1, opacity 1, Bewegung nach oben

Adapt: Sub-Form A (Hook) – getippte Überschrift, dann tippt die Frage ins Chatfeld; endet beim Senden. Signatur: Zeichen für Zeichen mit blinkendem Cursor.
Scene 1 (0.0–1.4s): Navy-Grund, Kopfzeile steht. Kicker „Neu gedacht“, dann „Frag dein“ und „Unternehmen.“ Wort für Wort von unten; „Unternehmen.“ im Cyan-Violett-Verlauf – links bündig, oberes Drittel, dominant.
Scene 2 (1.4–3.3s): Das Eingabefeld (Pille) federt im unteren Bildteil auf; „Wie läuft mein November?“ tippt Zeichen für Zeichen hinter einem cyanfarbenen Cursor.
Scene 3 (3.3–4.0s): Senden-Knopf drückt ein (Press-Dip) und leuchtet; der getippte Text löst sich als Blase aus dem Feld und steigt nach oben (Übergabe an Frame 2).

## Frame 2 — Die Antwort kennt deine Zahlen

- scene: Antwortkarte des WebAgents: „Gewinn im November“ zählt auf 18.420 € hoch, Mini-Säulen der letzten sechs Monate; oben blendet der Claim ein
- voiceover: ""
- duration: 5s
- transition_in: crossfade
- status: animated
- sketch: storyboard.html#frame-02
- src: compositions/frames/02-zahlen.html
- type: product_intro
- persuasion: Show-don't-tell proof + Wertversprechen in Szene 2
- beat: clarity + relief
- asset_candidates: assets/kbs-zeichen.png — Avatar neben der Antwortblase

narrativeRole: Landet die Kernbotschaft: eine Suite für alles, mit einer KI, die die eigenen Zahlen kennt.
keyMessage: Alles an einem Ort – und die KI kennt deine Zahlen.

Text im Bild: Kicker „KI Business Suite“ · Claim „Alles an einem Ort. Mit KI, die deine Zahlen kennt.“ ·
Antwort „Gewinn im November: 18.420 €“ · Fußzeile der Karte „aus deiner FIBU · EÜR oder doppelt, mit Bilanz und GuV“

- blueprint: prompt-type-submit-generate (Adapt)
- focal: assets/kbs-zeichen.png
- roles: kbs-zeichen = supporting (Avatar in Kopfzeile und Antwortkarte)
- handoff_in: Nutzerblase „Wie läuft mein November?“ – kommt von y≈1000 und gleitet auf ihre Ruheposition (rechter Rand x=930, Oberkante y≈616), scale 1, opacity 1

Adapt: Sub-Form B, Antwort als Karte mit Zähler und Säulen statt Fließtext. Signatur: die Antwort baut sich fortschreitend auf.
Scene 1 (0.0–0.8s): Die Frage-Blase gleitet nach oben an ihren Platz; links pulsieren drei Denk-Punkte neben dem Avatar.
Scene 2 (0.8–2.4s): Die Antwortkarte wächst nach unten auf (oben verankert); „Gewinn im November“ erscheint, „18.420 €“ zählt von 0 hoch – Zahl in `primary`, größtes Element.
Scene 3 (2.4–3.6s): Sechs Säulen wachsen gestaffelt von links nach rechts, die November-Säule zuletzt im Cyan-Verlauf; Fußzeile „aus deiner FIBU · EÜR oder Bilanz & GuV“ blendet ein.
Scene 4 (3.6–5.0s): Oben setzen Kicker „KI Business Suite“ und der Claim „Alles an einem Ort. / Mit KI, die deine Zahlen kennt.“ zeilenweise ein; dann Halt.

## Frame 3 — Offene Rechnungen

- scene: Frage „Wer hat noch nicht bezahlt?“ → Antwortkarte mit drei offenen Rechnungen; eine springt auf „bezahlt ✓“ und zeigt „automatisch in der FIBU gebucht“
- voiceover: ""
- duration: 5s
- transition_in: crossfade
- status: animated
- sketch: storyboard.html#frame-03
- src: compositions/frames/03-rechnungen.html
- type: feature_showcase
- persuasion: Feature-to-benefit translation (Rechnung bezahlt → bucht sich selbst)
- beat: control + ease
- asset_candidates: assets/kbs-zeichen.png — Avatar neben der Antwortblase

narrativeRole: Zeigt den Alltag: Geld im Blick behalten, ohne Doppelarbeit zwischen Rechnungen und Buchhaltung.
keyMessage: Rechnungen und Buchhaltung arbeiten zusammen.

Text im Bild: Frage „Wer hat noch nicht bezahlt?“ · Liste „RE-0041 Atelier Nordlicht · 2.380 €“, „RE-0043 Muster
Beratung · 1.150 €“, „RE-0044 Café am Markt · 640 €“ · Status „bezahlt ✓ – automatisch in der FIBU gebucht“

- blueprint: agent-progress-theater (Adapt)
- focal: assets/kbs-zeichen.png
- roles: kbs-zeichen = supporting (Avatar)

Adapt: Quittungs-Karte, deren Zeilen eintreffen und abgehakt werden (Signatur: Zustandswechsel als Demo); kein Ladebalken.
Scene 1 (0.0–1.0s): Neue Frage „Wer hat noch nicht bezahlt?“ federt rechts oben unter der Kopfzeile ein.
Scene 2 (1.0–2.6s): Antwortkarte öffnet sich; Kopf „3 offene Rechnungen“, dann fallen die drei Zeilen (Nummer, Kunde, Betrag) gestaffelt ein.
Scene 3 (2.6–3.8s): Die erste Zeile kippt auf „bezahlt“: Betrag wird grün, ein Häkchen stempelt sich hinein.
Scene 4 (3.8–5.0s): Das grüne Etikett „✓ bezahlt – automatisch in der FIBU gebucht“ federt unter die Liste; Halt.

## Frame 4 — Was steht an?

- scene: Frage „Was steht diese Woche an?“ → zwei Antwortkarten: Vertrieb (Pipeline 42.500 €, nächster Schritt „Angebot an Nordlicht UG – Do.“) und Projekte (Aufgabe „Website-Relaunch: Entwurf“ fällig Fr., 12,5 Std. erfasst)
- voiceover: ""
- duration: 5s
- transition_in: crossfade
- status: animated
- sketch: storyboard.html#frame-04
- src: compositions/frames/04-was-steht-an.html
- type: feature_showcase
- persuasion: Rule of three im Lauf (FIBU → Rechnungen → Vertrieb/Projekte) + Value stacking
- beat: confidence
- asset_candidates: assets/kbs-zeichen.png — Avatar neben der Antwortblase

narrativeRole: Weitet den Blick von Geld auf Kunden und Arbeit: CRM und Projekte in derselben Unterhaltung.
keyMessage: Kunden, Vertrieb und Projekte – in derselben Suite.

Text im Bild: Frage „Was steht diese Woche an?“ · Karte „Vertrieb · Pipeline 42.500 € · Nächster Schritt: Angebot an
Nordlicht UG (Do.)“ · Karte „Projekte · Website-Relaunch: Entwurf fällig Fr. · 12,5 Std. erfasst“

- blueprint: prompt-type-submit-generate (Adapt)
- focal: assets/kbs-zeichen.png
- roles: kbs-zeichen = supporting (Avatar)

Adapt: Sub-Form B mit zwei Ergebniskarten statt einer; Signatur: Antwort baut sich Block für Block auf.
Scene 1 (0.0–1.0s): Frage „Was steht diese Woche an?“ federt rechts oben ein.
Scene 2 (1.0–2.8s): Karte „Vertrieb“ schiebt sich von links herein; „42.500 € Pipeline“ zählt hoch, dann „Nächster Schritt: Angebot an Nordlicht UG · Do.“.
Scene 3 (2.8–4.4s): Karte „Projekte“ folgt versetzt; „Website-Relaunch: Entwurf“, darunter füllt sich ein schmaler Fortschrittsbalken, „fällig Fr. · 12,5 Std. erfasst“ blendet ein.
Scene 4 (4.4–5.0s): Halt.

## Frame 5 — Und meine Daten?

- scene: Frage „Und meine Daten?“ → Antwort mit Schild-Symbol und drei Häkchen-Zeilen, die nacheinander einrasten
- voiceover: ""
- duration: 4s
- transition_in: crossfade
- status: animated
- sketch: storyboard.html#frame-05
- src: compositions/frames/05-daten.html
- type: benefit_highlight
- persuasion: Risk reversal (Datenschutz-Bedenken vor dem Kontakt ausräumen)
- beat: peace of mind
- asset_candidates: assets/kbs-zeichen.png — Avatar neben der Antwortblase

narrativeRole: Räumt den größten Einwand gegen KI im Unternehmen aus: Sicherheit und Datenschutz.
keyMessage: Sicher verschlüsselt, DSGVO, KI in der EU.

Text im Bild: Frage „Und meine Daten?“ · „AES-256-verschlüsselt, eigener Schlüssel je Organisation“ · „DSGVO: keine
Tracking-Cookies, keine Werbung“ · „KI mit Modellen, die in der EU betrieben werden“

- blueprint: agent-progress-theater (Adapt)
- focal: assets/kbs-zeichen.png
- roles: kbs-zeichen = supporting (Avatar)
- handoff_out: Avatar kbs-zeichen in der Kopfzeile – links oben (x≈65–173, y≈76–194), scale 1, opacity 1, beginnt zu leuchten; die Zoom-Überblendung trägt ihn in die Bildmitte

Adapt: Checkliste, deren Häkchen einrasten (Signatur); als ruhiger Vertrauens-Beat.
Scene 1 (0.0–0.8s): Frage „Und meine Daten?“ federt rechts oben ein.
Scene 2 (0.8–1.8s): Antwortkarte öffnet sich; das Schild-Symbol zeichnet sich als Linie, „Sicher bei dir.“ setzt ein.
Scene 3 (1.8–3.3s): Drei Zeilen mit grünem Häkchen rasten nacheinander ein: AES-256 · DSGVO · KI in der EU.
Scene 4 (3.3–4.0s): Kurzer Halt; der Avatar in der Kopfzeile beginnt zu leuchten (Übergabe an die Endkarte).

## Frame 6 — Endkarte KBS

- scene: Chat verdichtet sich ins Sechseck, das KBS-Logo baut sich auf; darunter Bereiche, Kontakt und Webadresse auf Navy-Verlauf mit Farblinie
- voiceover: ""
- duration: 7s
- transition_in: zoom-through
- status: animated
- sketch: storyboard.html#frame-06
- src: compositions/frames/06-endkarte.html
- type: cta
- persuasion: Value stacking + klarer nächster Schritt (persönlicher Ansprechpartner)
- beat: motivation + trust
- asset_candidates: assets/kbs-logo.png — offizielles Logo mit Schriftzug und Claim; assets/kbs-zeichen.png — Sechseck als Übergang aus dem Chat

narrativeRole: Schließt mit der Marke und einem persönlichen Kontakt statt eines anonymen „Jetzt registrieren“.
keyMessage: Melde dich bei Herrmann Schiffermüller.

Text im Bild: Logo · „Buchhaltung · Kunden · Rechnungen · Projekte · Marketing“ · „Jetzt kennenlernen:“ ·
„Herrmann Schiffermüller“ · „hsc@hsc-sa.de“ · „hsc-sa.de/ki-business-suite“

- blueprint: logo-assemble-lockup (Adapt)
- focal: assets/kbs-zeichen.png
- roles: kbs-zeichen = cutout (großes Sechseck, Bildmitte oben); kbs-logo = nicht verwenden (dunkle Schrift auf Navy unlesbar) – Wortmarke als weißer Text
- handoff_in: Sechseck-Zeichen kommt aus der Zoom-Überblendung und landet mittig (Mittelpunkt x=540, y≈470), Breite ≈370 px, opacity 1

Adapt: Das Zeichen blüht mittig auf, die Wortmarke setzt darunter ein und erweitert sich zur Kontakt-Endkarte. Signatur: die Marke entsteht im Bild und endet als zentrierte Lockup-Karte.
Scene 1 (0.0–1.4s): Das Sechseck blüht mit Cyan-Schein auf; „KI Business Suite“ (KI im Cyan-Blau-Verlauf) und der Claim „Intelligente Lösungen für Unternehmen“ setzen darunter ein.
Scene 2 (1.4–2.6s): „Buchhaltung · Kunden · Rechnungen / Projekte · Marketing“ blendet zeilenweise ein; die Farblinie zeichnet sich von der Mitte nach außen.
Scene 3 (2.6–4.4s): „Jetzt kennenlernen“, dann „Herrmann Schiffermüller“, dann „hsc@hsc-sa.de“ (Cyan) und „hsc-sa.de/ki-business-suite“ setzen nacheinander ein.
Scene 4 (4.4–7.0s): Stiller Halt der fertigen Endkarte; nur ein sehr langsames Glimmen des Zeichens.

---

## Version 2 – Waben-Baukasten (2026-11-26, freigegeben: Konzept A, 40 s)

Auftrag: Video neu gestalten, **beginnt mit der letzten Szene des bisherigen Videos** (Endkarte mit Sechseck, „KI Business Suite“),
aktualisierte Inhalte; Name „KI Business Suite“, der **KI-Agent** ist Teil der Suite. Format bleibt 1080×1920, ohne Sprecher,
Musik `assets/bgm/track.mp3`. Version 1 (`renders/video.mp4`, Frames 01–06 oben) bleibt unverändert; Version 2 kommt in
`compositions/v2/` und rendert nach `renders/video-v2.mp4`.

Neue Inhalte (Anmeldeseite und README, Stand 2026-11-26): „Alle wichtigen Anwendungen an einem zentralen Ort.“ ·
FIBU: Buchführung mit EÜR, Bilanz und GuV · Vertrieb: Kontakte, CRM, Rechnungen · Arbeit: Projekte (Portfolio-Dashboard,
Roadmap, agil mit Scrum/Kanban), Marketing (Reachouts, Entwürfe vom KI-Agenten), KI-Agent (kennt die eigenen Daten, Modelle
in der EU, ändert nur nach Freigabe) · AES-256 mit eigenem Schlüssel je Organisation · DSGVO · SaaS, modular, einzeln
lizenzierbar, hochgradig skalierbar, Betrieb in einem deutschen Rechenzentrum.

Konzeptvorschläge (Auswahl offen): A Waben-Baukasten (empfohlen) · B Agent am Steuer · C Konfigurator · D Vom Zettelchaos
zum zentralen Ort · E Die Anmeldeseite erzählt. Ablauf von A (≈40 s):

| # | Zeit | Szene |
|---|---|---|
| 01 | 0–3,5 s | Alte Endkarte steht (Sechseck, „KI Business Suite“); Kontaktzeilen blenden aus, das Sechseck bleibt |
| 02 | 3,5–8 s | „Alle wichtigen Anwendungen an einem zentralen Ort.“ – das Sechseck teilt sich in eine Wabe aus 7 Zellen, KI-Agent in der Mitte |
| 03 | 8–13 s | Zelle FIBU: „Buchführung mit EÜR, Bilanz und GuV“, Ergebnis zählt hoch, Mini-Bilanz |
| 04 | 13–18 s | Zellen Kontakte · CRM · Rechnungen: Pipeline, Rechnung „bezahlt ✓ – automatisch in der FIBU gebucht“ |
| 05 | 18–23 s | Zellen Projekte · Marketing: Ampel-Portfolio mit Roadmap; Kampagne mit Entwürfen vom KI-Agenten |
| 06 | 23–29 s | Mittelzelle KI-Agent leuchtet, Linien zu allen Zellen; Frage „Was steht diese Woche an?“ → Antwort aus mehreren Apps; „Modelle in der EU · ändert nur nach deiner Freigabe“ |
| 07 | 29–34 s | Zellen schalten einzeln an/aus: „SaaS · modular · einzeln lizenzierbar · hochgradig skalierbar“; Schild: AES-256 · DSGVO · deutsches Rechenzentrum |
| 08 | 34–40 s | Wabe schließt sich wieder zum Sechseck → neue Endkarte (Bereiche aktualisiert, Kontakt, Webadresse) |

Umsetzung: Szenen erzeugt `bin/v2-bauen.py` (`python -I bin/v2-bauen.py`) nach `compositions/v2/`; `index.html` ist jetzt
Version 2, die Wurzel von Version 1 liegt unter `archiv/index-v1.html` (zum erneuten Rendern zurück nach `index.html`
kopieren). Musik: `assets/bgm/track-v2-40s.mp3` (bisherige Musik mit Überblendung auf 40 s verlängert, Ausblendung ab 37 s).
Endkarte mit dem Hinweis „30 Tage kostenlos testen“ (ergänzt 2026-11-26). Render: `renders/video-v2.mp4`.

**Überarbeitung 2026-11-26 (Notiz: „Übergänge zu schnell“):** jede Szene 5 s länger → Gesamtlänge **80 s**
(01 8,5 s · 02 9,5 s · 03–05 je 10 s · 06 11 s · 07 10 s · 08 11 s; Zeitplan `SZENEN` in `bin/v2-bauen.py`, das jetzt auch
`index.html` erzeugt). Eingangsanimationen um den Faktor 1,3 ruhiger. Übergänge animiert: alte Inhalte gleiten verschwimmend
nach links hinaus, neue von rechts herein, die Wabe „atmet“ beim Wechsel und bleibt an ihrem Platz; im Halt pulsieren die
aktiven Zellen. Szenenüberblendung 0,6 s. Musik `assets/bgm/track-v2-80s.mp3` (bisherige Musik dreimal überblendet, Ausblendung ab 76 s).

**Querformat 16:9 (2026-11-26):** eigenes Unterprojekt `quer/` (1920×1080, 80 s, gleicher Ablauf und Zeitplan).
Layout: Endkarte mit Sechseck links und Text rechts; Wabe in Szene 02 rechts neben dem Titel, in den Szenen 03–07 links,
Inhalte in einer rechten Spalte. Szenen und `index.html` erzeugt `quer/bin/bauen.py` (`python -I bin/bauen.py` im Ordner
`quer/`), Render: `quer/renders/video-v2-quer.mp4`.
