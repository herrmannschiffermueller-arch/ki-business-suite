# KBS-Werbespot – Videoprompt v1

Modell: `happywan-reference-to-video` (Venice), 39 s, 720p, 16:9, Ton an.
Die letzten 6 s (Logokarte aus `hsc-ki-app-finale.png`) kommen im Schnitt dazu → Gesamtlänge 45 s.

Referenzbilder (`reference_image_urls`, in dieser Reihenfolge):

1. `referenzen/ref-01-start-16x9.png` – Anfangsbild
2. `referenzen/ref-02-frau-sheet.png` – Character Sheet der Frau
3. `referenzen/ref-03-papierschlange.png` – Seeschlange aus Papier
4. `referenzen/ref-04-wasserwesen.png` – die Frau als Wasserwesen
5. `referenzen/ref-05-kiste-wrack.png` – Wrack mit Kiste
6. `referenzen/ref-06-strand-laptop.png` – Strand, Laptop, Sonne
7. `../kbs-logo.png` – Logo (nur das Sechseck-Emblem wird verwendet)

## Prompt

```
REFERENCES: <Image 1> is the exact opening frame: a businesswoman standing chest-deep in a grey stormy sea with a laptop and a coffee cup, a big wave building behind her. <Image 2> is the WOMAN: East Asian woman about 30, black hair slicked back in a low bun, wet black oversized blazer, white shirt, black trousers, white pearl bag strap. <Image 3> is the PAPER SERPENT: a giant sea serpent whose whole body is made of soaked paper documents, invoices, letters and folders. <Image 4> is the WOMAN TRANSFORMED: the same woman as a powerful dark sea creature with black scale armour covering her whole upper body, clawed hands, long wild black hair and a fish tail. <Image 5> is the WRECK and the CHEST: a sunken wooden ship in a deep blue underwater world with sharks and a giant octopus, and an old iron-bound wooden chest with a softly glowing cyan hexagon emblem on its lid. <Image 6> is the BEACH: black sand beach under breaking storm clouds with golden sunbeams; the woman kneels at the opened chest with a glowing laptop. <Image 7> is the brand emblem: the glowing hexagon with the circuit brain and arrow; use only this emblem, never its lettering. The pictures are references for looks only: ignore their layouts and build every scene yourself. Keep every design exactly as in the references.

IDEA: 39-second cinematic commercial. A businesswoman is literally drowning in work. She dives for a legendary AI app that sank with a ship, has to fight a monster made of paperwork, becomes a monster herself to win, and brings the chest ashore. When she switches on the laptop from the chest, the work starts doing itself and the storm breaks into sunshine. Feeling: from overwhelming pressure and danger to epic struggle to deep relief and calm. It should feel like a blockbuster trailer with a warm, human ending.

LOOK: photorealistic live-action fantasy, anamorphic lenses, 24 fps, fine film grain. Cold blue-grey and deep navy colour grading in the storm and underwater, turning warm golden at the end. Dynamic but readable camera: push-ins, underwater tracking, one fast handheld section during the fight. The woman acts with quiet determination, never panicked.

WORLD: one open ocean in a heavy storm with lightning and rain, the same sunken wreck on the sea floor below, and one black sand beach with cliffs. Storm and night until shot 9, then the clouds open and golden sun takes over.

Shot 1 (3s): Medium-wide shot exactly as <Image 1>. The woman stands chest-deep in the sea, staring at her laptop, coffee cup in her other hand. Behind her the big wave rises and rolls toward her. Slow push-in.
CUT TO
Shot 2 (3s): Close-up. She looks down into the dark water; deep below a faint cyan glow flickers. She snaps the laptop shut, lets go of the coffee cup and dives under. Splash.
CUT TO
Shot 3 (4s): Underwater tracking shot. She swims down through blue light rays past sharks toward the wreck from <Image 5>; the giant octopus moves slowly in the background. The chest with the glowing hexagon emblem appears at the wreck.
CUT TO
Shot 4 (4s): The paper serpent from <Image 3> bursts out of the water in the storm, roaring, loose wet sheets swirling around it, lightning behind. Low angle, the serpent towers over the tiny swimming woman.
CUT TO
Shot 5 (3s): Close-up on the woman's face, eyes narrowing. Dark scales spread over her skin and blazer, her hair breaks loose and flows wild, she rises from the waves transformed into the creature from <Image 4>.
CUT TO
Shot 6 (6s): Short brutal fight in the storm, fast handheld camera. The creature dodges the serpent's bite, grabs its neck with her claws and tears it apart. The serpent bursts into thousands of paper sheets that rain down into the sea and sink. Lightning flash on the impact.
CUT TO
Shot 7 (4s): The scales fall away, she is the woman from <Image 2> again. Underwater she grabs the chest by its iron handle at the wreck and swims upward with it through the storm-tossed water toward the shore.
CUT TO
Shot 8 (4s): The black sand beach from <Image 6>, still dark and stormy. She drags the chest out of the surf, kneels and opens the lid; cyan light from the emblem inside lights her wet face. She takes out a slim silver laptop and opens it.
CUT TO
Shot 9 (5s): Over-the-shoulder close-up of the laptop screen: an abstract modern dashboard where cards, invoices and mails sort themselves, charts rise and green checkmarks appear one after another, no readable words. In the background behind her the storm tears open and golden sunbeams fall onto the sea.
CUT TO
Shot 10 (3s): Wide shot from <Image 6>: she sits back on the sand in warm golden light, calm glittering sea, breathes out and smiles. Slow pull-back. The light grows brighter until the frame fades to a warm white glow.

Dialogue: Female voice-over in German, calm, warm, confident, in a professional commercial voice. Shot 1: "Ertrinken Sie auch in Arbeit?" Shot 3: "Die Lösung gibt es. Sie liegt nur ganz unten." Shot 9: "Rechnungen, Buchhaltung, Kunden – erledigt die KI Business Suite." Shot 10: "Für Sie bleibt das Wesentliche." Nobody on screen speaks; the woman never moves her lips.

AUDIO: Epic orchestral trailer music with deep drums building from shot 1 to the fight in shot 6, then breaking into a warm, hopeful theme from shot 9. Sounds: surf and wind (shot 1), splash and muffled underwater rumble (shots 2–3), serpent roar, thunder and rain (shot 4), crackling scales (shot 5), impacts, tearing paper and thunder (shot 6), bubbles (shot 7), waves on the beach and the creak of the chest lid (shot 8), soft digital chimes for each checkmark (shot 9), calm sea and seagulls (shot 10).

PHYSICAL CONSTRAINTS: Exactly one woman and one paper serpent; the woman and the sea creature are the same person, never shown together. Exactly one chest and one laptop come out of the chest; the first laptop is closed and left in the sea. The chest is about 80 cm wide and heavy: she drags it, never lifts it above her head. Sharks and octopus stay in the background and never attack. Water, waves and paper move with real weight; nothing floats in the air except paper torn by wind. The hexagon emblem always looks like <Image 7> and carries no letters. No text, letters, logos or subtitles anywhere in the video. 16:9 horizontal.
```
