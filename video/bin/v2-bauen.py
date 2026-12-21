# Erzeugt Version 2 des KBS-Spots (compositions/v2/*.html, 40 s, 1080×1920) – Konzept „Waben-Baukasten“.
# Gemeinsames Gerüst: Hintergrund, Schrift und die Sechseck-Wabe (KI-Agent in der Mitte, sechs Apps außen) sind in allen
# Szenen identisch, damit die Überblendungen nicht springen. Aufruf aus dem Projektordner: python -I bin/v2-bauen.py
import os
import re

W, H = 1080, 1920
GSAP = '<script src="https://cdn.jsdelivr.net/npm/gsap@3.14.2/dist/gsap.min.js"></script>'
ZIEL = os.path.join('compositions', 'v2')

# Wabe: Mittelpunkt im Vollzustand (540, 1000), Box 800×760; Zellen spitz oben, 250 × 289 px.
ZW, ZH = 250, 289
ZELLEN = [  # Schlüssel, Beschriftung, Versatz zum Mittelpunkt
    ('fibu', 'FIBU', -133, -231),
    ('kontakte', 'Kontakte', 133, -231),
    ('crm', 'CRM', 266, 0),
    ('rechnungen', 'Rechnungen', 133, 231),
    ('projekte', 'Projekte', -133, 231),
    ('marketing', 'Marketing', -266, 0),
]
VOLL = {'y': 0, 'scale': 1}
MINI = {'y': -700, 'scale': 0.42}   # Mittelpunkt (540, 300)
MITTEL = {'y': -300, 'scale': 0.7}  # Mittelpunkt (540, 700)
TEMPO = 1.3  # Eingangsanimationen ruhiger als in der ersten Fassung
# Szenen: (Kompositions-ID, Datei, Start im Film, sichtbare Länge); jede Szene ist 5 s länger als in der ersten Fassung
# Gesamtlänge 80 s (Musik ist 80 s lang); die Wabe-Szene entfällt, die Übersicht (01b: Startseite, Dashboard, KI-Agent) bekommt ihre Zeit
SZENEN = [('v2-01-alte-endkarte', '01-alte-endkarte', 9.5), ('v2-01b-uebersicht', '01b-uebersicht', 11.5),
          ('v2-03-fibu', '03-fibu', 9.25), ('v2-04-vertrieb', '04-vertrieb', 9.25),
          ('v2-05-projekte-marketing', '05-projekte-marketing', 9.25), ('v2-06-ki-agent', '06-ki-agent', 11),
          ('v2-07-saas', '07-saas', 9.25), ('v2-08-endkarte', '08-endkarte', 11)]
BLENDE = 0.6  # Überlappung der Szenen im Wurzel-Zeitstrahl
LAENGE = {fid: v for fid, _d, v in SZENEN}


def host(fid):
    """Länge des Szenen-Hosts: sichtbare Länge plus Überblendung (letzte Szene ohne)."""
    return LAENGE[fid] + (0 if fid == SZENEN[-1][0] else BLENDE)


def css(p, extra=''):
    return f'''<style>
@font-face{{font-family:"Plus Jakarta Sans";font-weight:200 800;font-style:normal;font-display:block;src:url("assets/fonts/plus-jakarta-sans-latin-wght-normal.woff2") format("woff2");}}
#root{{position:absolute;inset:0;width:100%;height:100%;overflow:hidden;font-family:"Plus Jakarta Sans",sans-serif;color:#ffffff;font-variant-numeric:tabular-nums;}}
.{p}-bg{{position:absolute;inset:0;background:linear-gradient(155deg,#081133 0%,#0c184b 52%,#26236f 100%);}}
.{p}-glow{{position:absolute;inset:0;background:radial-gradient(650px 430px at 95% 6%,rgba(76,181,224,.22),transparent 70%),radial-gradient(600px 490px at 100% 100%,rgba(131,106,220,.35),transparent 70%),radial-gradient(540px 430px at 0% 65%,rgba(8,94,198,.30),transparent 70%);}}
.{p}-ebene{{position:absolute;inset:0;}}
.{p}-ebene > *{{position:absolute;}}
.{p}-kicker{{font-size:34px;font-weight:700;letter-spacing:.16em;text-transform:uppercase;color:#8fc8ee;}}
.{p}-titel{{left:65px;right:151px;font-size:66px;font-weight:800;letter-spacing:-.02em;line-height:1.12;}}
.{p}-titel span{{display:block;}}
.{p}-verlauf{{background:linear-gradient(90deg,#3fd4f0,#4f8dff 55%,#a78bfa);-webkit-background-clip:text;background-clip:text;color:transparent;}}
.{p}-karte{{left:65px;right:151px;padding:48px 54px;border-radius:40px;background:rgba(255,255,255,.07);border:1.5px solid rgba(143,200,238,.28);}}
.{p}-klein{{font-size:36px;color:#b9c4e0;}}
.{p}-zahl{{font-size:120px;font-weight:800;letter-spacing:-.03em;color:#19c6e8;line-height:1.05;}}
.{p}-pille{{display:inline-block;padding:10px 26px;border-radius:100px;font-size:30px;font-weight:700;color:#8fd8f5;background:rgba(37,99,235,.28);border:1.5px solid rgba(143,200,238,.35);}}
.{p}-wabe{{left:140px;top:620px;width:800px;height:760px;}}
.{p}-wabe > *{{position:absolute;}}
.{p}-zelle{{width:{ZW}px;height:{ZH}px;clip-path:polygon(50% 0,100% 25%,100% 75%,50% 100%,0 75%,0 25%);background:linear-gradient(160deg,rgba(143,200,238,.75),rgba(139,92,246,.6));}}
.{p}-innen{{position:absolute;inset:4px;clip-path:polygon(50% 0,100% 25%,100% 75%,50% 100%,0 75%,0 25%);background:linear-gradient(160deg,#13235f,#1b1a5a);}}
.{p}-an{{position:absolute;inset:4px;clip-path:polygon(50% 0,100% 25%,100% 75%,50% 100%,0 75%,0 25%);background:linear-gradient(150deg,#19c6e8,#2563eb 50%,#8b5cf6);opacity:0;}}
.{p}-text{{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;font-size:33px;font-weight:700;text-align:center;}}
.{p}-text i{{width:110px;height:121px;display:block;background:url("assets/kbs-zeichen.png") center/contain no-repeat;}}
.{p}-text small{{font-size:27px;font-weight:700;color:#e6f6ff;}}
{extra}
</style>'''


def hintergrund(p, dauer):
    return (f'<div class="clip {p}-bg" id="{p}-hintergrund" data-start="0" data-duration="{dauer}" data-track-index="0">'
            f'<div class="{p}-glow"></div></div>')


def wabe(p):
    teile = [f'<div class="{p}-wabe" id="{p}-wabe">']
    for schluessel, text, dx, dy in [('agent', '', 0, 0)] + ZELLEN:
        links = 400 - ZW / 2 + dx
        oben = 380 - ZH / 2 + dy
        if schluessel == 'agent':
            inhalt = f'<i></i><small>KI-Agent</small>'
        else:
            inhalt = text
        teile.append(f'<div class="{p}-zelle" id="{p}-z-{schluessel}" style="left:{links:.0f}px;top:{oben:.0f}px">'
                     f'<div class="{p}-innen"></div><div class="{p}-an" id="{p}-an-{schluessel}"></div>'
                     f'<div class="{p}-text">{inhalt}</div></div>')
    teile.append('</div>')
    return ''.join(teile)


def wabe_start(p, zustand, an=(), ohne=False):
    """Setzt die Wabe zu Beginn der Szene in den Zustand, mit dem die vorige Szene endet."""
    zeilen = [f'tl.set("#{p}-wabe", {{x:0, y:{zustand["y"]}, scale:{zustand["scale"]}, transformOrigin:"50% 50%"}}, 0);']
    for schluessel in ['agent'] + [z[0] for z in ZELLEN]:
        zeilen.append(f'tl.set("#{p}-an-{schluessel}", {{opacity:{1 if schluessel in an else 0}}}, 0);')
        if ohne:
            zeilen.append(f'tl.set("#{p}-z-{schluessel}", {{opacity:0}}, 0);')
    return '\n  '.join(zeilen)


def tempo(skript):
    """Dehnt Startzeiten, Dauern und Staffelungen der Eingangsanimationen um TEMPO."""
    zahl = lambda m: f'{float(m) * TEMPO:.3f}'.rstrip('0').rstrip('.')
    skript = re.sub(r'(duration|stagger):([\d.]+)', lambda m: f'{m.group(1)}:{zahl(m.group(2))}', skript)
    return re.sub(r'([}\]]), ([\d.]+)\);', lambda m: f'{m.group(1)}, {zahl(m.group(2))});', skript)


def startzustand(skript):
    """tl.set(…, 0) greift im pausierten Zeitstrahl bei t=0 nicht – Startzustände daher direkt mit gsap.set setzen."""
    return re.sub(r'tl\.set\((.*?), 0\);', r'gsap.set(\1);', skript)


def frame(fid, p, dauer, inhalt, skript, extra_css='', spaet=''):
    return f'''<template>
{GSAP}
{css(p, extra_css)}
<div id="root" data-composition-id="{fid}" data-width="{W}" data-height="{H}" data-start="0" data-duration="{dauer}">
  {hintergrund(p, dauer)}
  <div class="clip {p}-ebene" id="{p}-inhalt" data-start="0" data-duration="{dauer}" data-track-index="1">
    {inhalt}
  </div>
</div>
<script>
(function () {{
  const tl = gsap.timeline({{ paused: true }});
  const q = (s) => document.querySelector(s);
  const euro = (v) => Math.round(v).toLocaleString("de-DE") + " €";
  {startzustand(tempo(skript))}
  {spaet}
  window.__timelines["{fid}"] = tl;
}})();
</script>
</template>
'''


def schreiben(name, text):
    with open(os.path.join(ZIEL, name), 'w', encoding='utf-8', newline='\n') as f:
        f.write(text)


def an_aus(p, aus=(), an=(), start=0.1):
    zeilen = []
    for i, s in enumerate(aus):
        zeilen.append(f'tl.to("#{p}-an-{s}", {{opacity:0, duration:0.45, ease:"power2.out"}}, {start + i * 0.05:.2f});')
    for i, s in enumerate(an):
        zeilen.append(f'tl.to("#{p}-an-{s}", {{opacity:1, duration:0.5, ease:"power2.out"}}, {start + 0.25 + i * 0.22:.2f});')
    return '\n  '.join(zeilen)


def ausgang(p, ids, zeit):
    return '\n  '.join(f'tl.to("#{p}-{i}", {{opacity:0, x:-140, filter:"blur(10px)", duration:0.8, ease:"power2.in"}}, {zeit + n * 0.08:.2f});'
                       for n, i in enumerate(ids))


def ein(p, i, zeit, y=34, dauer=0.6):
    # Übergang: neue Inhalte gleiten von rechts mit Unschärfe herein (die alten verlassen das Bild nach links)
    return (f'tl.fromTo("#{p}-{i}", {{opacity:0, x:{y * 4}, filter:"blur(10px)"}}, '
            f'{{opacity:1, x:0, filter:"blur(0px)", duration:{dauer + 0.2:.2f}, ease:"power3.out"}}, {zeit});')


# Gemeinsame Teile der Endkarte (Szene 01 = alte Endkarte, Szene 08 = neue Endkarte)
END_CSS = lambda p: f'''
.{p}-schein{{left:90px;top:40px;width:900px;height:680px;background:radial-gradient(closest-side,rgba(76,181,224,.38),rgba(131,106,220,.18) 55%,transparent);}}
.{p}-marke{{left:0;right:0;top:173px;text-align:center;}}
.{p}-marke img{{width:367px;height:auto;display:inline-block;}}
.{p}-wortmarke{{margin-top:43px;font-size:97px;font-weight:800;letter-spacing:-.02em;}}
.{p}-ki{{background:linear-gradient(90deg,#3fd4f0,#4f8dff);-webkit-background-clip:text;background-clip:text;color:transparent;}}
.{p}-claim{{margin-top:17px;font-size:30px;}}
.{p}-kontakt{{left:86px;right:86px;top:929px;text-align:center;}}
.{p}-bereiche{{font-size:45px;font-weight:600;color:#b9c4e0;line-height:1.5;}}
.{p}-bereiche span{{display:block;}}
.{p}-linie{{width:367px;height:9px;margin:48px auto;border-radius:9px;background:linear-gradient(90deg,#19c6e8,#2563eb 45%,#8b5cf6);}}
.{p}-name{{margin-top:26px;font-size:71px;font-weight:800;letter-spacing:-.02em;white-space:nowrap;}}
.{p}-mail{{margin-top:19px;font-size:65px;font-weight:700;color:#19c6e8;}}
.{p}-web{{margin-top:19px;font-size:41px;color:#8a97b8;}}
.{p}-dsgvo{{display:inline-flex;align-items:center;gap:14px;margin-top:30px;padding:10px 32px;border-radius:100px;font-size:32px;font-weight:700;color:#8fd8f5;background:rgba(37,99,235,.28);border:1.5px solid rgba(143,200,238,.35);}}
.{p}-dsgvo svg{{width:38px;height:38px;flex:none;}}
.{p}-test{{display:inline-block;margin-top:44px;padding:16px 40px;border-radius:100px;font-size:42px;font-weight:800;color:#6ee7b7;background:rgba(52,211,153,.16);border:2px solid rgba(110,231,183,.55);}}
'''


def endkarte(p, b1, b2, zusatz=''):
    return f'''<div class="{p}-schein" id="{p}-schein"></div>
    <div class="{p}-marke" id="{p}-marke">
      <img id="{p}-zeichen" src="assets/kbs-zeichen.png" alt="">
      <p class="{p}-wortmarke" id="{p}-wortmarke"><span class="{p}-ki">KI</span> Business Suite</p>
      <p class="{p}-kicker {p}-claim" id="{p}-claim">Intelligente Lösungen für Unternehmen</p>
      <p class="{p}-dsgvo" id="{p}-dsgvo"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 4.5 6v5.5c0 4.6 3.2 8.4 7.5 9.5 4.3-1.1 7.5-4.9 7.5-9.5V6z"/><path d="m8.8 12.2 2.2 2.2 4.3-4.4"/></svg>EU-DSGVO konform</p>
    </div>
    <div class="{p}-kontakt" id="{p}-kontakt">
      <p class="{p}-bereiche"><span id="{p}-b1">{b1}</span><span id="{p}-b2">{b2}</span></p>
      <div class="{p}-linie" id="{p}-linie"></div>
      <p class="{p}-kicker" id="{p}-jetzt">Jetzt kennenlernen</p>
      <p class="{p}-name" id="{p}-name">Herrmann Schiffermüller</p>
      <p class="{p}-mail" id="{p}-mail">hsc@hsc-sa.de</p>
      <p class="{p}-web" id="{p}-web">hsc-sa.de/ki-business-suite</p>
      {zusatz}
    </div>'''


# ── 01 Alte Endkarte: steht fertig da, Kontakt und Bereiche treten ab, Sechseck und Wortmarke bleiben ──────────────
OS_ICON = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m8 7-5 5 5 5M16 7l5 5-5 5M14 5l-4 14"/></svg>'


def szene01():
    p = 'v01'
    skript = f'''
  tl.fromTo("#{p}-zeichen", {{filter:"brightness(1.18)"}}, {{filter:"brightness(1)", duration:1.2, ease:"sine.inOut"}}, 0);
'''
    extra = END_CSS(p) + f'''
.{p}-os{{left:86px;right:86px;top:1590px;text-align:center;}}
.{p}-os-pille{{display:inline-flex;align-items:center;gap:20px;padding:20px 46px;border-radius:100px;font-size:46px;font-weight:800;color:#6ee7b7;background:rgba(52,211,153,.16);border:2px solid rgba(110,231,183,.55);}}
.{p}-os-pille svg{{width:54px;height:54px;flex:none;}}
.{p}-os-zeile{{margin-top:18px;font-size:41px;font-weight:700;color:#e2e8f8;}}
'''
    badge = (f'<div class="{p}-os" id="{p}-os"><span class="{p}-os-pille">{OS_ICON}Jetzt Open Source</span>'
             f'<p class="{p}-os-zeile">auf GitHub verfügbar</p></div>')
    # Die alte Endkarte steht länger; dann treten die Kontaktzeilen gestaffelt nach unten ab, das Sechseck atmet;
    # der Open-Source-Hinweis erscheint unten und rückt in die frei gewordene Mitte
    v = LAENGE['v2-01-alte-endkarte']
    spaet = '\n  '.join([
        f'tl.fromTo("#{p}-os", {{opacity:0, y:40}}, {{opacity:1, y:0, duration:0.7, ease:"power3.out"}}, 1.2);',
        f'tl.to("#{p}-dsgvo", {{opacity:0, y:-20, duration:0.7, ease:"power2.in"}}, {v - 3.2});',
        f'tl.to("#{p}-kontakt > *", {{opacity:0, y:70, filter:"blur(8px)", duration:0.9, stagger:0.1, ease:"power2.in"}}, {v - 3.2});',
        f'tl.to("#{p}-schein", {{opacity:0.55, duration:1.6, ease:"sine.inOut"}}, {v - 2.6});',
        f'tl.fromTo("#{p}-zeichen", {{scale:1}}, {{scale:1.04, duration:1.1, yoyo:true, repeat:1, ease:"sine.inOut", transformOrigin:"50% 50%", immediateRender:false}}, {v - 2.4});',
        f'tl.to("#{p}-os", {{y:-540, scale:1.1, duration:1.0, ease:"power3.inOut", transformOrigin:"50% 50%"}}, {v - 2.2});'])
    return frame('v2-01-alte-endkarte', p, host('v2-01-alte-endkarte'),
                 endkarte(p, 'Buchhaltung · Kunden · Rechnungen', 'Projekte · Marketing') + badge, skript, extra, spaet)


# ── 01b Übersicht: Screenshot der Suite im Browser-Fenster; Sechseck und Wortmarke bleiben wie am Ende von Szene 01 ──
def szene01b():
    p, fid = 'v01b', 'v2-01b-uebersicht'
    extra = END_CSS(p) + f'''
.{p}-fenster{{left:65px;width:864px;top:900px;border-radius:30px;overflow:hidden;background:#fff;border:1.5px solid rgba(143,200,238,.35);box-shadow:0 40px 90px rgba(3,8,30,.55);}}
.{p}-leiste{{height:56px;display:flex;align-items:center;gap:12px;padding:0 24px;background:#0e1a45;font-size:24px;font-weight:600;color:#b9c4e0;}}
.{p}-leiste i{{width:16px;height:16px;border-radius:50%;background:#3b4a7d;display:block;}}
.{p}-bild{{position:relative;height:409px;overflow:hidden;}}
.{p}-bild img{{position:absolute;left:0;top:0;display:block;width:864px;height:409px;object-fit:cover;}}
.{p}-leiste span{{position:relative;}}
.{p}-leiste b{{position:absolute;left:112px;top:0;line-height:56px;font-weight:600;white-space:nowrap;}}
'''
    inhalt = f'''{endkarte(p, '', '')}
    <div class="{p}-fenster" id="{p}-fenster"><div class="{p}-leiste"><i></i><i></i><i></i><b id="{p}-lt1">KI Business Suite · Anmeldung</b><b id="{p}-lt2">KI Business Suite · Übersicht</b><b id="{p}-lt3">KI Business Suite · KI-Agent</b></div>
      <div class="{p}-bild"><img id="{p}-bild1" src="assets/kbs-startseite.png" alt="Startseite der KI Business Suite"><img id="{p}-bild2" src="assets/kbs-dashboard.png" alt="Dashboard der KI Business Suite"><img id="{p}-bild3" src="assets/kbs-ki-agent.png" alt="KI-Agent der KI Business Suite"></div></div>
    <p class="{p}-kicker" id="{p}-kick1" style="left:65px;top:1400px">Startseite</p>
    <p class="{p}-titel" id="{p}-titel1" style="top:1455px"><span>Alle wichtigen Anwendungen</span><span class="{p}-verlauf">an einem zentralen Ort.</span></p>
    <p class="{p}-kicker" id="{p}-kick2" style="left:65px;top:1400px">Dashboard</p>
    <p class="{p}-titel" id="{p}-titel2" style="top:1455px"><span>Dein Unternehmen</span><span class="{p}-verlauf">auf einen Blick.</span></p>
    <p class="{p}-kicker" id="{p}-kick3" style="left:65px;top:1400px">KI-Agent</p>
    <p class="{p}-titel" id="{p}-titel3" style="top:1455px"><span>Frag einfach</span><span class="{p}-verlauf">deinen KI-Agenten.</span></p>'''
    skript = '\n  '.join([f'tl.set("#{p}-dsgvo", {{opacity:0}}, 0);', f'tl.set("#{p}-kontakt", {{opacity:0}}, 0);', f'tl.set("#{p}-schein", {{opacity:0.55}}, 0);',
                        f'tl.set("#{p}-bild2", {{opacity:0}}, 0);', f'tl.set("#{p}-lt2", {{opacity:0}}, 0);',
                        f'tl.set("#{p}-bild3", {{opacity:0}}, 0);', f'tl.set("#{p}-lt3", {{opacity:0}}, 0);'])
    v = LAENGE[fid]
    spaet = '\n  '.join([ein(p, 'fenster', 0.25), ein(p, 'kick1', 0.6, 20, 0.5), ein(p, 'titel1', 0.75),
                         ausgang(p, ['kick1', 'titel1'], 4.0), ein(p, 'kick2', 4.85, 20, 0.5), ein(p, 'titel2', 5.0),
                         ausgang(p, ['kick2', 'titel2'], 6.9), ein(p, 'kick3', 7.7, 20, 0.5), ein(p, 'titel3', 7.85),

                         f'tl.fromTo("#{p}-bild1", {{scale:1, transformOrigin:"1% 28%"}}, {{scale:1.25, duration:3.4, ease:"sine.inOut"}}, 0.9);',
                         f'tl.to("#{p}-bild2", {{opacity:1, duration:0.6, ease:"power2.inOut"}}, 4.2);',
                         f'tl.to("#{p}-lt1", {{opacity:0, duration:0.4}}, 4.2);',
                         f'tl.to("#{p}-lt2", {{opacity:1, duration:0.4}}, 4.4);',
                         f'tl.fromTo("#{p}-bild2", {{scale:1, transformOrigin:"27% 30%"}}, {{scale:1.4, duration:1.6, ease:"sine.inOut", immediateRender:false}}, 4.4);',
                         f'tl.to("#{p}-bild2", {{transformOrigin:"60% 85%", duration:1.0, ease:"sine.inOut"}}, 6.0);',
                         f'tl.to("#{p}-bild3", {{opacity:1, duration:0.6, ease:"power2.inOut"}}, 7.2);',
                         f'tl.to("#{p}-lt2", {{opacity:0, duration:0.4}}, 7.2);',
                         f'tl.to("#{p}-lt3", {{opacity:1, duration:0.4}}, 7.4);',
                         f'tl.fromTo("#{p}-bild3", {{scale:1, transformOrigin:"50% 30%"}}, {{scale:1.3, duration:2.2, ease:"sine.inOut", immediateRender:false}}, 7.4);',
                         f'tl.to("#{p}-bild3", {{transformOrigin:"55% 82%", duration:1.0, ease:"sine.inOut"}}, 9.5);',
                         ausgang(p, ['fenster', 'kick3', 'titel3'], v - 1.1)])
    return frame(fid, p, host(fid), inhalt, skript, extra, spaet)


# ── 02 Die Wabe: Sechseck wird zur Mitte, sechs Apps legen sich herum ──────────────────────────────────────────────
def szene02():
    p = 'v02'
    extra = END_CSS(p) + f'''
.{p}-titel{{top:170px;}}
.{p}-unter{{left:65px;right:151px;top:1440px;text-align:center;font-size:40px;font-weight:600;color:#b9c4e0;line-height:1.35;}}
'''
    inhalt = f'''<div class="{p}-schein" id="{p}-schein"></div>
    {wabe(p)}
    <div class="{p}-marke" id="{p}-marke">
      <img id="{p}-zeichen" src="assets/kbs-zeichen.png" alt="">
      <p class="{p}-wortmarke" id="{p}-wortmarke"><span class="{p}-ki">KI</span> Business Suite</p>
      <p class="{p}-kicker {p}-claim" id="{p}-claim">Intelligente Lösungen für Unternehmen</p>
    </div>
    <p class="{p}-titel" id="{p}-titel"><span id="{p}-t1">Alle wichtigen</span><span id="{p}-t2">Anwendungen an einem</span><span id="{p}-t3" class="{p}-verlauf">zentralen Ort.</span></p>
    <p class="{p}-unter" id="{p}-unter">Sechs Apps und ein KI-Agent – in einer Suite.</p>'''
    zeilen = [wabe_start(p, VOLL, ohne=True),
              f'tl.set("#{p}-schein", {{opacity:0.55}}, 0);',
              f'tl.to(["#{p}-wortmarke","#{p}-claim"], {{opacity:0, y:-24, duration:0.45, ease:"power2.in"}}, 0.05);',
              f'tl.to("#{p}-schein", {{opacity:0, duration:0.8}}, 0.2);',
              # Sechseck (Mitte 540/375, 367 px breit) wandert in die Mittelzelle (Bild-Mitte 540/975, 110 px)
              f'tl.to("#{p}-zeichen", {{y:600, scale:0.3, duration:1.0, ease:"power3.inOut", transformOrigin:"50% 50%"}}, 0.15);',
              f'tl.fromTo("#{p}-z-agent", {{opacity:0, scale:0.85}}, {{opacity:1, scale:1, duration:0.45, ease:"power2.out"}}, 0.95);',
              f'tl.to("#{p}-zeichen", {{opacity:0, duration:0.25}}, 1.15);',
              f'tl.fromTo("#{p}-an-agent", {{opacity:0}}, {{opacity:1, duration:0.6, ease:"power2.out"}}, 1.1);']
    for i, (s, _t, dx, dy) in enumerate(ZELLEN):
        zeilen.append(f'tl.fromTo("#{p}-z-{s}", {{opacity:0, x:{-dx * 0.7:.0f}, y:{-dy * 0.7:.0f}, scale:0.4}}, '
                      f'{{opacity:1, x:0, y:0, scale:1, duration:0.6, ease:"back.out(1.5)"}}, {1.3 + i * 0.14:.2f});')
    zeilen += [ein(p, 't1', 1.0), ein(p, 't2', 1.2), ein(p, 't3', 1.45),
               ein(p, 'unter', 2.4, 20, 0.5)]
    v = LAENGE['v2-02-wabe']
    spaet = '\n  '.join(
        [f'tl.to("#{p}-an-agent", {{opacity:0.6, duration:0.9, yoyo:true, repeat:3, ease:"sine.inOut"}}, {v - 5.4:.2f});',
         ausgang(p, ['titel', 'unter'], v - 1.4),
         f'tl.to("#{p}-wabe", {{y:{MINI["y"]}, scale:{MINI["scale"]}, duration:1.1, ease:"power3.inOut"}}, {v - 1.15:.2f});'])
    return frame('v2-02-wabe', p, host('v2-02-wabe'), inhalt, '\n  '.join(zeilen), extra, spaet)


# Gerüst der Funktionsszenen 03–05: Mini-Wabe oben, Kicker + Titel, Karten darunter
def funktionsszene(fid, p, dauer, sichtbar, kicker, titel, karten, vorher, jetzt, extra_css, skript, karten_ids):
    inhalt = f'''{wabe(p)}
    <p class="{p}-kicker" id="{p}-kick" style="left:65px;top:530px">{kicker}</p>
    <p class="{p}-titel" id="{p}-titel" style="top:585px">{titel}</p>
    {karten}'''
    erste = not vorher  # Szene 03: Die Wabe entsteht hier selbst (keine Wabe-Szene davor)
    zeilen = [wabe_start(p, MINI, an=vorher, ohne=erste), an_aus(p, aus=vorher, an=jetzt),
              ein(p, 'kick', 0.25, 20, 0.5), ein(p, 'titel', 0.4)]
    if erste:
        zeilen.append(f'tl.fromTo("#{p}-z-agent", {{opacity:0, scale:0.85}}, {{opacity:1, scale:1, duration:0.45, ease:"power2.out"}}, 0.1);')
        for i, (s_, _t, dx, dy) in enumerate(ZELLEN):
            zeilen.append(f'tl.fromTo("#{p}-z-{s_}", {{opacity:0, x:{-dx * 0.7:.0f}, y:{-dy * 0.7:.0f}, scale:0.4}}, '
                          f'{{opacity:1, x:0, y:0, scale:1, duration:0.6, ease:"back.out(1.5)"}}, {0.3 + i * 0.14:.2f});')
    # Beim Wechsel „atmet“ die Wabe einmal; im Halt pulsieren die aktiven Zellen, am Ende gleitet alles nach links hinaus
    zeilen.append(f'tl.to("#{p}-wabe", {{scale:{MINI["scale"] * 1.1:.3f}, duration:0.45, yoyo:true, repeat:1, ease:"sine.inOut"}}, 0.05);')
    zeilen.append(skript)
    v = LAENGE[fid]
    spaet = [f'tl.to("#{p}-an-{s}", {{opacity:0.6, duration:0.9, yoyo:true, repeat:3, ease:"sine.inOut"}}, {v - 5.2:.2f});'
             for s in jetzt]
    spaet.append(ausgang(p, ['kick', 'titel'] + karten_ids, v - 1.1))
    return frame(fid, p, host(fid), inhalt, '\n  '.join(zeilen), extra_css, '\n  '.join(spaet))


def szene03():
    p = 'v03'
    extra = f'''
.{p}-balken{{margin-top:26px;}}
.{p}-zeile{{display:flex;justify-content:space-between;font-size:34px;color:#e2e8f8;margin-bottom:10px;}}
.{p}-zeile b{{font-weight:700;}}
.{p}-spur{{height:18px;border-radius:9px;background:rgba(255,255,255,.08);overflow:hidden;}}
.{p}-fuell{{height:100%;border-radius:9px;}}
.{p}-pillen{{display:flex;flex-wrap:wrap;gap:16px;margin-top:40px;}}
'''
    karten = f'''<div class="{p}-karte" id="{p}-karte" style="top:800px">
      <p class="{p}-klein">Ergebnis 2026</p>
      <p class="{p}-zahl" id="{p}-zahl">0 €</p>
      <div class="{p}-balken" id="{p}-r1"><div class="{p}-zeile"><span>Erlöse</span><b>212.400 €</b></div><div class="{p}-spur"><div class="{p}-fuell" id="{p}-f1" style="width:100%;background:linear-gradient(90deg,#19c6e8,#2563eb)"></div></div></div>
      <div class="{p}-balken" id="{p}-r2"><div class="{p}-zeile"><span>Aufwand</span><b>128.150 €</b></div><div class="{p}-spur"><div class="{p}-fuell" id="{p}-f2" style="width:60%;background:linear-gradient(90deg,#6d5ce8,#8b5cf6)"></div></div></div>
      <div class="{p}-pillen"><span class="{p}-pille" id="{p}-p1">EÜR</span><span class="{p}-pille" id="{p}-p2">Bilanz</span><span class="{p}-pille" id="{p}-p3">GuV</span><span class="{p}-pille" id="{p}-p4">SKR03 / SKR04</span><span class="{p}-pille" id="{p}-p5">UStVA</span></div>
    </div>'''
    skript = '\n  '.join([
        f'tl.fromTo("#{p}-karte", {{opacity:0, x:160, filter:"blur(10px)"}}, {{opacity:1, x:0, filter:"blur(0px)", duration:0.8, ease:"power3.out"}}, 0.85);',
        'const z = {v:0};',
        f'tl.fromTo(z, {{v:0}}, {{v:84250, duration:1.4, ease:"power3.out", onUpdate: () => {{ q("#{p}-zahl").textContent = euro(z.v); }} }}, 1.1);',
        f'tl.fromTo("#{p}-f1", {{scaleX:0}}, {{scaleX:1, duration:0.9, ease:"power3.out", transformOrigin:"0% 50%"}}, 1.6);',
        f'tl.fromTo("#{p}-f2", {{scaleX:0}}, {{scaleX:1, duration:0.9, ease:"power3.out", transformOrigin:"0% 50%"}}, 1.8);',
        f'tl.fromTo(["#{p}-r1","#{p}-r2"], {{opacity:0}}, {{opacity:1, duration:0.4, stagger:0.2}}, 1.5);',
    ] + [f'tl.fromTo("#{p}-p{i}", {{opacity:0, y:16, scale:0.9}}, {{opacity:1, y:0, scale:1, duration:0.4, ease:"back.out(2)"}}, {2.5 + i * 0.13:.2f});' for i in range(1, 6)])
    return funktionsszene('v2-03-fibu', p, 0, 0, 'FIBU',
                          f'Buchführung mit <span class="{p}-verlauf">EÜR, Bilanz und GuV</span>', karten,
                          [], ['fibu'], extra, skript, ['karte'])


def szene04():
    p = 'v04'
    extra = f'''
.{p}-phasen{{display:flex;gap:16px;margin-top:28px;}}
.{p}-phase{{flex:1;padding:22px 20px;border-radius:24px;background:rgba(37,99,235,.18);border:1.5px solid rgba(143,200,238,.25);}}
.{p}-phase i{{display:block;font-style:normal;font-size:26px;color:#b9c4e0;}}
.{p}-phase b{{display:block;margin-top:6px;font-size:36px;font-weight:800;}}
.{p}-re{{display:flex;justify-content:space-between;align-items:baseline;font-size:38px;font-weight:700;}}
.{p}-re span{{font-size:32px;font-weight:500;color:#b9c4e0;}}
.{p}-status{{display:flex;align-items:center;gap:18px;margin-top:22px;font-size:32px;font-weight:700;}}
.{p}-offen{{padding:8px 22px;border-radius:100px;background:rgba(248,113,113,.18);color:#fca5a5;}}
.{p}-bezahlt{{padding:8px 22px;border-radius:100px;background:rgba(52,211,153,.2);color:#6ee7b7;}}
.{p}-gebucht{{margin-top:16px;font-size:32px;color:#6ee7b7;font-weight:600;}}
'''
    karten = f'''<div class="{p}-karte" id="{p}-karte1" style="top:800px">
      <p class="{p}-klein">Pipeline im CRM</p>
      <p class="{p}-zahl" id="{p}-zahl">0 €</p>
      <div class="{p}-phasen"><div class="{p}-phase" id="{p}-ph1"><i>Erstkontakt</i><b>12.000 €</b></div><div class="{p}-phase" id="{p}-ph2"><i>Angebot</i><b>18.500 €</b></div><div class="{p}-phase" id="{p}-ph3"><i>Verhandlung</i><b>12.000 €</b></div></div>
    </div>
    <div class="{p}-karte" id="{p}-karte2" style="top:1235px">
      <p class="{p}-re">RE-0044-2026 <span>Café am Markt · 640 €</span></p>
      <div class="{p}-status"><span class="{p}-offen" id="{p}-offen">offen</span><span class="{p}-bezahlt" id="{p}-bezahlt">bezahlt ✓</span></div>
      <p class="{p}-gebucht" id="{p}-gebucht">automatisch in der FIBU gebucht</p>
    </div>'''
    skript = '\n  '.join([
        f'tl.fromTo("#{p}-karte1", {{opacity:0, x:160, filter:"blur(10px)"}}, {{opacity:1, x:0, filter:"blur(0px)", duration:0.8, ease:"power3.out"}}, 0.85);',
        'const z = {v:0};',
        f'tl.fromTo(z, {{v:0}}, {{v:42500, duration:1.3, ease:"power3.out", onUpdate: () => {{ q("#{p}-zahl").textContent = euro(z.v); }} }}, 1.1);',
        f'tl.fromTo(["#{p}-ph1","#{p}-ph2","#{p}-ph3"], {{opacity:0, x:-30}}, {{opacity:1, x:0, duration:0.5, stagger:0.15, ease:"power3.out"}}, 1.4);',
        f'tl.fromTo("#{p}-karte2", {{opacity:0, x:160, filter:"blur(10px)"}}, {{opacity:1, x:0, filter:"blur(0px)", duration:0.8, ease:"power3.out"}}, 2.2);',
        f'tl.set("#{p}-bezahlt", {{opacity:0, scale:0.6}}, 0);',
        f'tl.set("#{p}-gebucht", {{opacity:0}}, 0);',
        f'tl.to("#{p}-offen", {{opacity:0.35, duration:0.3}}, 3.1);',
        f'tl.to("#{p}-bezahlt", {{opacity:1, scale:1, duration:0.5, ease:"back.out(2.2)"}}, 3.15);',
        f'tl.fromTo("#{p}-gebucht", {{opacity:0, y:14}}, {{opacity:1, y:0, duration:0.5, ease:"power3.out"}}, 3.5);',
    ])
    return funktionsszene('v2-04-vertrieb', p, 0, 0, 'Vertrieb',
                          f'<span class="{p}-verlauf">Kontakte, CRM</span> und Rechnungen', karten,
                          ['fibu'], ['kontakte', 'crm', 'rechnungen'], extra, skript, ['karte1', 'karte2'])


def szene05():
    p = 'v05'
    extra = f'''
.{p}-proj{{display:flex;align-items:center;gap:20px;margin-top:24px;font-size:34px;}}
.{p}-proj i{{width:22px;height:22px;border-radius:50%;flex:none;}}
.{p}-proj span{{width:330px;flex:none;}}
.{p}-spur{{flex:1;height:16px;border-radius:8px;background:rgba(255,255,255,.08);overflow:hidden;}}
.{p}-fuell{{height:100%;border-radius:8px;background:linear-gradient(90deg,#19c6e8,#2563eb);}}
.{p}-proj b{{width:90px;text-align:right;font-weight:700;}}
.{p}-art{{margin-top:30px;font-size:30px;color:#b9c4e0;}}
.{p}-mkt{{display:flex;align-items:center;gap:30px;}}
.{p}-mkt .{p}-zahl{{font-size:110px;}}
.{p}-mkt p{{font-size:34px;line-height:1.3;color:#e2e8f8;}}
.{p}-frei{{margin-top:14px;font-size:30px;color:#6ee7b7;font-weight:600;}}
'''
    projekte = [('Website-Relaunch', '#34d399', 72), ('ERP-Einführung', '#fbbf24', 45), ('Messe 2027', '#34d399', 20)]
    zeilen_html = ''.join(
        f'<div class="{p}-proj" id="{p}-pr{i}"><i style="background:{farbe}"></i><span>{name}</span>'
        f'<div class="{p}-spur"><div class="{p}-fuell" id="{p}-pf{i}" style="width:{wert}%"></div></div><b>{wert} %</b></div>'
        for i, (name, farbe, wert) in enumerate(projekte, 1))
    karten = f'''<div class="{p}-karte" id="{p}-karte1" style="top:800px">
      <p class="{p}-klein">Portfolio · Ampeln · Roadmap</p>
      {zeilen_html}
      <p class="{p}-art" id="{p}-art">klassisch oder agil mit Scrum und Kanban</p>
    </div>
    <div class="{p}-karte" id="{p}-karte2" style="top:1225px">
      <div class="{p}-mkt"><p class="{p}-zahl" id="{p}-zahl">0</p><p>persönliche Mail-Entwürfe vom KI-Agenten</p></div>
      <p class="{p}-frei" id="{p}-frei">Versand erst nach deiner Freigabe</p>
    </div>'''
    skript = '\n  '.join([
        f'tl.fromTo("#{p}-karte1", {{opacity:0, x:160, filter:"blur(10px)"}}, {{opacity:1, x:0, filter:"blur(0px)", duration:0.8, ease:"power3.out"}}, 0.85);',
        f'tl.fromTo(["#{p}-pr1","#{p}-pr2","#{p}-pr3"], {{opacity:0, x:-24}}, {{opacity:1, x:0, duration:0.45, stagger:0.15, ease:"power3.out"}}, 1.15);',
        f'tl.fromTo(["#{p}-pf1","#{p}-pf2","#{p}-pf3"], {{scaleX:0}}, {{scaleX:1, duration:0.8, stagger:0.15, ease:"power3.out", transformOrigin:"0% 50%"}}, 1.4);',
        f'tl.fromTo("#{p}-art", {{opacity:0}}, {{opacity:1, duration:0.4}}, 2.0);',
        f'tl.fromTo("#{p}-karte2", {{opacity:0, x:160, filter:"blur(10px)"}}, {{opacity:1, x:0, filter:"blur(0px)", duration:0.8, ease:"power3.out"}}, 2.3);',
        'const z = {v:0};',
        f'tl.fromTo(z, {{v:0}}, {{v:48, duration:1.1, ease:"power2.out", onUpdate: () => {{ q("#{p}-zahl").textContent = Math.round(z.v); }} }}, 2.5);',
        f'tl.fromTo("#{p}-frei", {{opacity:0, y:12}}, {{opacity:1, y:0, duration:0.45, ease:"power3.out"}}, 3.5);',
    ])
    return funktionsszene('v2-05-projekte-marketing', p, 0, 0, 'Arbeit',
                          f'<span class="{p}-verlauf">Projekte</span> und Marketing', karten,
                          ['kontakte', 'crm', 'rechnungen'], ['projekte', 'marketing'], extra, skript, ['karte1', 'karte2'])


def szene06():
    p = 'v06'
    extra = f'''
.{p}-hinweis{{left:65px;right:151px;top:680px;font-size:32px;color:#8fc8ee;font-weight:600;}}
.{p}-frage{{right:151px;top:770px;padding:30px 44px;border-radius:48px 48px 12px 48px;font-size:44px;font-weight:600;background:linear-gradient(120deg,#2563eb,#8b5cf6);}}
.{p}-antwort{{top:930px;border-radius:48px 48px 48px 12px;}}
.{p}-von{{display:flex;align-items:center;gap:20px;font-size:30px;color:#b9c4e0;margin-bottom:10px;}}
.{p}-von i{{width:52px;height:58px;display:block;background:url("assets/kbs-zeichen.png") center/contain no-repeat;}}
.{p}-punkt{{display:inline-block;width:14px;height:14px;border-radius:50%;background:#8fc8ee;margin-left:8px;}}
.{p}-eintrag{{margin-top:24px;}}
.{p}-eintrag p{{margin-top:8px;font-size:38px;font-weight:600;line-height:1.25;}}
'''
    eintraege = [('CRM', 'Angebot an Nordlicht UG – Do.'), ('Rechnungen', '2 überfällig · 3.530 €'),
                 ('Projekte', 'Meilenstein Relaunch – Fr.')]
    eintr_html = ''.join(f'<div class="{p}-eintrag" id="{p}-e{i}"><span class="{p}-pille">{app}</span><p>{text}</p></div>'
                         for i, (app, text) in enumerate(eintraege, 1))
    inhalt = f'''{wabe(p)}
    <p class="{p}-kicker" id="{p}-kick" style="left:65px;top:530px">KI-Agent</p>
    <p class="{p}-titel" id="{p}-titel" style="top:585px">Kennt <span class="{p}-verlauf" style="display:inline">alle deine Apps.</span></p>
    <p class="{p}-hinweis" id="{p}-hinweis">Modelle in der EU · ändert nur nach deiner Freigabe</p>
    <div class="{p}-frage" id="{p}-frage">Was steht diese Woche an?</div>
    <div class="{p}-karte {p}-antwort" id="{p}-antwort">
      <div class="{p}-von" id="{p}-von"><i></i>KI-Agent<span id="{p}-denk"><span class="{p}-punkt"></span><span class="{p}-punkt"></span><span class="{p}-punkt"></span></span></div>
      {eintr_html}
    </div>'''
    zeilen = [wabe_start(p, MINI, an=['projekte', 'marketing']),
              an_aus(p, aus=['projekte', 'marketing'], an=['agent'])]
    # Der KI-Agent verbindet alle Apps: die Zellen leuchten reihum auf und bleiben an
    for i, (s, *_r) in enumerate(ZELLEN):
        zeilen.append(f'tl.to("#{p}-an-{s}", {{opacity:1, duration:0.35, ease:"power2.out"}}, {0.9 + i * 0.12:.2f});')
    zeilen += [ein(p, 'kick', 0.25, 20, 0.5), ein(p, 'titel', 0.4), ein(p, 'hinweis', 0.9, 16, 0.5),
               f'tl.fromTo("#{p}-frage", {{opacity:0, y:30, scale:0.92}}, {{opacity:1, y:0, scale:1, duration:0.5, ease:"back.out(1.8)", transformOrigin:"100% 100%"}}, 1.3);',
               f'tl.fromTo("#{p}-antwort", {{opacity:0, x:160, filter:"blur(10px)"}}, {{opacity:1, x:0, filter:"blur(0px)", duration:0.8, ease:"power3.out"}}, 1.9);',
               f'tl.fromTo("#{p}-denk", {{opacity:1}}, {{opacity:0, duration:0.2}}, 2.6);',
               f'tl.fromTo("#{p}-denk .{p}-punkt", {{opacity:0.3}}, {{opacity:1, duration:0.25, stagger:0.12, repeat:1, yoyo:true}}, 1.95);']
    for i in range(1, 4):
        zeilen.append(f'tl.fromTo("#{p}-e{i}", {{opacity:0, y:22}}, {{opacity:1, y:0, duration:0.5, ease:"power3.out"}}, {2.7 + (i - 1) * 0.45:.2f});')
    spaet = ausgang(p, ['kick', 'titel', 'hinweis', 'frage', 'antwort'], LAENGE['v2-06-ki-agent'] - 1.3)
    return frame('v2-06-ki-agent', p, host('v2-06-ki-agent'), inhalt, '\n  '.join(zeilen), extra, spaet)


def szene07():
    p = 'v07'
    extra = f'''
.{p}-pillen{{left:65px;right:151px;top:1030px;display:flex;flex-wrap:wrap;justify-content:center;gap:18px;}}
.{p}-pillen .{p}-pille{{font-size:38px;padding:14px 32px;}}
.{p}-sicher{{top:1235px;}}
.{p}-haken{{display:flex;align-items:flex-start;gap:20px;margin-top:18px;font-size:34px;line-height:1.3;color:#e2e8f8;}}
.{p}-haken i{{flex:none;width:44px;height:44px;border-radius:50%;background:rgba(52,211,153,.2);color:#6ee7b7;font-style:normal;font-weight:800;font-size:28px;display:flex;align-items:center;justify-content:center;}}
.{p}-schild{{display:flex;align-items:center;gap:18px;font-size:36px;font-weight:700;}}
.{p}-schild svg{{width:50px;height:50px;color:#5ab0ff;flex:none;}}
'''
    haken = ['AES-256 mit eigenem Schlüssel je Organisation', 'DSGVO: keine Tracking-Cookies, keine Werbung',
             'Betrieb in einem deutschen Rechenzentrum']
    haken_html = ''.join(f'<div class="{p}-haken" id="{p}-h{i}"><i>✓</i><span>{t}</span></div>' for i, t in enumerate(haken, 1))
    inhalt = f'''{wabe(p)}
    <p class="{p}-kicker" id="{p}-kick" style="left:65px;top:150px">Software-as-a-Service (SaaS)</p>
    <p class="{p}-titel" id="{p}-titel" style="top:205px">Modular aufgebaut. <span class="{p}-verlauf">Nimm, was du brauchst.</span></p>
    <div class="{p}-pillen" id="{p}-pillen"><span class="{p}-pille" id="{p}-p1">einzeln lizenzierbar</span><span class="{p}-pille" id="{p}-p2">hochgradig skalierbar</span></div>
    <div class="{p}-karte {p}-sicher" id="{p}-sicher">
      <div class="{p}-schild"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 4.5 6v5.5c0 4.6 3.2 8.4 7.5 9.5 4.3-1.1 7.5-4.9 7.5-9.5V6z"/><path d="m8.8 12.2 2.2 2.2 4.3-4.4"/></svg>Sicher bei dir</div>
      {haken_html}
    </div>'''
    alle = ['agent'] + [z[0] for z in ZELLEN]
    zeilen = [wabe_start(p, MINI, an=alle),
              f'tl.to("#{p}-wabe", {{y:{MITTEL["y"]}, scale:{MITTEL["scale"]}, duration:0.9, ease:"power3.inOut"}}, 0.05);']
    # Modular: die Apps gehen aus und schalten sich einzeln wieder dazu
    for i, s in enumerate(z[0] for z in ZELLEN):
        zeilen.append(f'tl.to("#{p}-an-{s}", {{opacity:0, duration:0.35}}, {0.9 + i * 0.03:.2f});')
        zeilen.append(f'tl.to("#{p}-z-{s}", {{opacity:0.25, duration:0.35}}, {0.9 + i * 0.03:.2f});')
        zeilen.append(f'tl.to("#{p}-z-{s}", {{opacity:1, duration:0.35, ease:"power2.out"}}, {1.45 + i * 0.2:.2f});')
    zeilen += [ein(p, 'kick', 0.7, 20, 0.5), ein(p, 'titel', 0.85),
               f'tl.fromTo(["#{p}-p1","#{p}-p2"], {{opacity:0, y:20, scale:0.9}}, {{opacity:1, y:0, scale:1, duration:0.45, stagger:0.2, ease:"back.out(2)"}}, 2.0);',
               f'tl.fromTo("#{p}-sicher", {{opacity:0, x:160, filter:"blur(10px)"}}, {{opacity:1, x:0, filter:"blur(0px)", duration:0.8, ease:"power3.out"}}, 2.6);']
    for i in range(1, 4):
        zeilen.append(f'tl.fromTo("#{p}-h{i}", {{opacity:0, x:-20}}, {{opacity:1, x:0, duration:0.4, ease:"power3.out"}}, {2.95 + (i - 1) * 0.3:.2f});')
    spaet = ausgang(p, ['pillen', 'sicher'], LAENGE['v2-07-saas'] - 1.1)  # Kicker und Titel nimmt Szene 08 mit
    return frame('v2-07-saas', p, host('v2-07-saas'), inhalt, '\n  '.join(zeilen), extra, spaet)


def szene08():
    p = 'v08'
    extra = END_CSS(p) + f'''
.{p}-pillen{{left:65px;right:151px;top:1030px;display:flex;flex-wrap:wrap;justify-content:center;gap:18px;}}
.{p}-pillen .{p}-pille{{font-size:38px;padding:14px 32px;}}
'''
    inhalt = f'''{wabe(p)}
    <p class="{p}-kicker" id="{p}-kick" style="left:65px;top:150px">Software-as-a-Service (SaaS)</p>
    <p class="{p}-titel" id="{p}-titel" style="top:205px">Modular aufgebaut. <span class="{p}-verlauf">Nimm, was du brauchst.</span></p>
    {endkarte(p, 'FIBU · Vertrieb · Projekte', 'Marketing · KI-Agent',
              f'<p class="{p}-test" id="{p}-test">30 Tage kostenlos testen</p>')}'''
    alle = [z[0] for z in ZELLEN]
    zeilen = [wabe_start(p, MITTEL, an=['agent']),
              f'tl.set(["#{p}-marke","#{p}-kontakt","#{p}-schein"], {{opacity:0}}, 0);',
              ausgang(p, ['kick', 'titel'], 0.05)]
    # Die Apps ziehen sich in die Mitte zurück, das Sechseck wächst zur Endkarte
    for i, (s, _t, dx, dy) in enumerate(ZELLEN):
        zeilen.append(f'tl.to("#{p}-z-{s}", {{x:{-dx}, y:{-dy}, scale:0.3, opacity:0, duration:0.6, ease:"power3.in"}}, {0.2 + i * 0.05:.2f});')
    zeilen += [f'tl.to("#{p}-z-agent", {{opacity:0, duration:0.3}}, 0.85);',
               f'tl.set("#{p}-marke", {{opacity:1}}, 0.85);',
               f'tl.set(["#{p}-wortmarke","#{p}-claim","#{p}-dsgvo"], {{opacity:0}}, 0);',
               # Mittelzelle (Bild-Mitte ≈ 540/683, 77 px) → Endkarten-Zeichen (Mitte 540/375, 367 px)
               f'tl.fromTo("#{p}-zeichen", {{y:308, scale:0.21, transformOrigin:"50% 50%"}}, {{y:0, scale:1, duration:1.0, ease:"expo.out"}}, 0.85);',
               f'tl.fromTo("#{p}-schein", {{opacity:0, scale:0.7}}, {{opacity:1, scale:1, duration:1.2, ease:"power2.out"}}, 1.0);',
               f'tl.fromTo("#{p}-wortmarke", {{opacity:0, y:36}}, {{opacity:1, y:0, duration:0.6, ease:"power3.out"}}, 1.5);',
               f'tl.fromTo("#{p}-claim", {{opacity:0, y:16}}, {{opacity:1, y:0, duration:0.6, ease:"power3.out"}}, 1.75);',
               f'tl.fromTo("#{p}-dsgvo", {{opacity:0, y:16}}, {{opacity:1, y:0, duration:0.6, ease:"power3.out"}}, 1.95);',
               f'tl.set("#{p}-kontakt", {{opacity:1}}, 1.9);',
               f'tl.fromTo("#{p}-b1", {{opacity:0, y:20}}, {{opacity:1, y:0, duration:0.5, ease:"power3.out"}}, 2.0);',
               f'tl.fromTo("#{p}-b2", {{opacity:0, y:20}}, {{opacity:1, y:0, duration:0.5, ease:"power3.out"}}, 2.2);',
               f'tl.fromTo("#{p}-linie", {{scaleX:0}}, {{scaleX:1, duration:0.6, ease:"power3.inOut"}}, 2.45);',
               f'tl.fromTo("#{p}-jetzt", {{opacity:0, y:14}}, {{opacity:1, y:0, duration:0.45, ease:"power3.out"}}, 2.9);',
               f'tl.fromTo("#{p}-name", {{opacity:0, y:30}}, {{opacity:1, y:0, duration:0.6, ease:"power3.out"}}, 3.2);',
               f'tl.fromTo("#{p}-mail", {{opacity:0, y:30}}, {{opacity:1, y:0, duration:0.6, ease:"power3.out"}}, 3.6);',
               f'tl.fromTo("#{p}-web", {{opacity:0}}, {{opacity:1, duration:0.5}}, 4.0);',
               f'tl.fromTo("#{p}-test", {{opacity:0, y:20, scale:0.9}}, {{opacity:1, y:0, scale:1, duration:0.55, ease:"back.out(2)"}}, 4.3);',
               f'tl.fromTo("#{p}-zeichen", {{filter:"brightness(1)"}}, {{filter:"brightness(1.18)", duration:1.5, ease:"sine.inOut", immediateRender:false}}, 4.5);']
    # Im langen Halt pulsiert der Testhinweis sanft
    spaet = f'tl.to("#{p}-test", {{scale:1.06, duration:0.8, yoyo:true, repeat:3, ease:"sine.inOut", transformOrigin:"50% 50%"}}, 7.2);'
    return frame('v2-08-endkarte', p, host('v2-08-endkarte'), inhalt, '\n  '.join(zeilen), extra, spaet)


def wurzel():
    """index.html: Szenen-Hosts nach SZENEN mit Überblendung BLENDE, Musik über die ganze Länge."""
    hosts, blenden, start = [], [], 0.0
    for i, (fid, datei, v) in enumerate(SZENEN):
        hosts.append(f'      <div id="el-{fid}" class="scene" data-composition-id="{fid}" '
                     f'data-composition-src="compositions/v2/{datei}.html" data-start="{start:g}" '
                     f'data-duration="{host(fid):g}" data-track-index="{i % 2}" data-track-kind="graphics"></div>')
        if i:
            vorher = SZENEN[i - 1][0]
            blenden.append(f'        tl.to("#el-{vorher}", {{ opacity: 0, duration: {BLENDE}, ease: "power2.inOut" }}, {start:g});')
            blenden.append(f'        tl.fromTo("#el-{fid}", {{ opacity: 0 }}, {{ opacity: 1, duration: {BLENDE}, ease: "power2.inOut" }}, {start:g});')
        start += v
    nl = '\n'
    return f'''<!DOCTYPE html>
<html lang="de">
  <head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=1080, height=1920">
    <!-- Version 2, Konzept „Waben-Baukasten“, {start:g} s – erzeugt von bin/v2-bauen.py. Version 1: archiv/index-v1.html -->
    <script src="https://cdn.jsdelivr.net/npm/gsap@3.14.2/dist/gsap.min.js" integrity="sha384-sG0Hv1tP1lZCk9KQmrIbY/XNwi+OY84GQqhMscbnsoBFqAz8KNCil1kvfL3Hbbk2" crossorigin="anonymous"></script>
    <style>
      * {{ margin: 0; padding: 0; box-sizing: border-box; }}
      html, body {{ width: 1080px; height: 1920px; overflow: hidden; background: #000; }}
      #root {{ position: relative; width: 100%; height: 100%; overflow: hidden; background: #081133; }}
      .scene {{ position: absolute; inset: 0; width: 100%; height: 100%; }}
    </style>
  </head>
  <body>
    <div id="root" data-composition-id="main" data-start="0" data-duration="{start:g}" data-width="1080" data-height="1920">
{nl.join(hosts)}

      <audio id="el-bgm" src="assets/bgm/track-v2-{start:g}s.mp3" data-start="0" data-duration="{start:g}" data-track-index="11" data-volume="0.6"></audio>
    </div>

    <script>
      window.__timelines = window.__timelines || {{}};
      window.__timelines["main"] = gsap.timeline({{ paused: true }});
      (function () {{ var tl = window.__timelines["main"];
{nl.join(blenden)}
        tl.to({{}}, {{ duration: {start:g} }}, 0);
      }})();
    </script>
  </body>
</html>
'''


if __name__ == '__main__':
    os.makedirs(ZIEL, exist_ok=True)
    for name, f in [('01-alte-endkarte.html', szene01), ('01b-uebersicht.html', szene01b), ('03-fibu.html', szene03),
                    ('04-vertrieb.html', szene04), ('05-projekte-marketing.html', szene05),
                    ('06-ki-agent.html', szene06), ('07-saas.html', szene07), ('08-endkarte.html', szene08)]:
        schreiben(name, f())
        print('geschrieben:', os.path.join(ZIEL, name))
    with open('index.html', 'w', encoding='utf-8', newline='\n') as f:
        f.write(wurzel())
    print('geschrieben: index.html')
