# Erzeugt die sechs Szenen des KBS-Spots (compositions/frames/*.html) aus einem gemeinsamen Gerüst,
# damit Kopfzeile, Farben, Schrift und Abstände in allen Szenen identisch sind (Werte aus frame.md, Layout aus storyboard.html).
# Aufruf aus dem Projektordner: python -I bin/frames-bauen.py
import html
import json
import os

W, H = 1080, 1920
GSAP = '<script src="https://cdn.jsdelivr.net/npm/gsap@3.14.2/dist/gsap.min.js"></script>'


def css(p, extra=''):
    return f'''<style>
@font-face{{font-family:"Plus Jakarta Sans";font-weight:200 800;font-style:normal;font-display:block;src:url("assets/fonts/plus-jakarta-sans-latin-wght-normal.woff2") format("woff2");}}
#root{{position:absolute;inset:0;width:{W}px;height:{H}px;overflow:hidden;font-family:"Plus Jakarta Sans",sans-serif;color:#ffffff;font-variant-numeric:tabular-nums;}}
.{p}-bg{{position:absolute;inset:0;background:linear-gradient(155deg,#081133 0%,#0c184b 52%,#26236f 100%);}}
.{p}-glow{{position:absolute;inset:0;background:radial-gradient(650px 430px at 95% 6%,rgba(76,181,224,.22),transparent 70%),radial-gradient(600px 490px at 100% 100%,rgba(131,106,220,.35),transparent 70%),radial-gradient(540px 430px at 0% 65%,rgba(8,94,198,.30),transparent 70%);}}
.{p}-ebene{{position:absolute;inset:0;}}
.{p}-ebene > *{{position:absolute;}}
.{p}-kopf{{left:65px;right:151px;top:76px;display:flex;align-items:center;gap:32px;padding-bottom:38px;border-bottom:1.5px solid rgba(143,200,238,.28);}}
.{p}-kopf img{{width:108px;height:auto;display:block;}}
.{p}-kopf b{{display:block;font-size:50px;font-weight:700;line-height:1.15;}}
.{p}-kopf i{{display:block;font-style:normal;font-size:35px;color:#b9c4e0;}}
.{p}-punkt{{width:24px;height:24px;border-radius:50%;background:#34d399;margin-left:auto;box-shadow:0 0 0 11px rgba(52,211,153,.18);}}
.{p}-kicker{{font-size:34px;font-weight:700;letter-spacing:.16em;text-transform:uppercase;color:#8fc8ee;}}
.{p}-frage{{right:151px;max-width:713px;padding:37px 48px;border-radius:54px 54px 13px 54px;font-size:52px;font-weight:600;line-height:1.25;background:linear-gradient(120deg,#2563eb,#8b5cf6);}}
.{p}-antwort{{left:65px;right:151px;padding:54px;border-radius:54px 54px 54px 13px;background:rgba(255,255,255,.07);border:1.5px solid rgba(143,200,238,.28);}}
.{p}-von{{display:flex;align-items:center;gap:22px;font-size:32px;color:#b9c4e0;margin-bottom:32px;}}
.{p}-von i{{width:58px;height:64px;display:block;background:url("assets/kbs-zeichen.png") center/contain no-repeat;}}
.{p}-klein{{font-size:39px;color:#b9c4e0;}}
.{p}-zahl{{font-size:140px;font-weight:800;letter-spacing:-.03em;color:#19c6e8;line-height:1;}}
{extra}
</style>'''


def kopf(p):
    return (f'<div class="{p}-kopf" id="{p}-kopf"><img id="{p}-avatar" src="assets/kbs-zeichen.png" alt="">'
            f'<div><b>WebAgent</b><i>KI Business Suite</i></div><span class="{p}-punkt"></span></div>')


def zeichen(text, p, cls='z'):
    """Text in einzelne Zeichen-Spans zerlegen (für Tippen)."""
    return ''.join(f'<span class="{p}-{cls}">{html.escape(c) if c != " " else "&nbsp;"}</span>' for c in text)


def frame(fid, p, dauer, inhalt, skript, extra_css=''):
    return f'''<template>
{GSAP}
{css(p, extra_css)}
<div id="root" data-composition-id="{fid}" data-width="{W}" data-height="{H}" data-start="0" data-duration="{dauer}">
  <div class="clip {p}-bg" id="{p}-hintergrund" data-start="0" data-duration="{dauer}" data-track-index="0"><div class="{p}-glow"></div></div>
  <div class="clip {p}-ebene" id="{p}-inhalt" data-start="0" data-duration="{dauer}" data-track-index="1">
{inhalt}
  </div>
</div>
<script>
(function () {{
  const tl = gsap.timeline({{ paused: true }});
  const q = (s) => document.querySelector(s);
  const qa = (s) => Array.from(document.querySelectorAll(s));
  const euro = (v) => Math.round(v).toLocaleString("de-DE") + " €";
{skript}
  window.__timelines["{fid}"] = tl;
}})();
</script>
</template>
'''


frames = {}

# ---------------------------------------------------------------- 01
p = 'k01'
frage1 = 'Wie läuft mein November?'
inhalt = f'''    {kopf(p)}
    <div style="left:65px;right:130px;top:475px">
      <p class="{p}-kicker" id="{p}-kicker">Neu gedacht</p>
      <p class="{p}-titel"><span class="{p}-wort">Frag</span> <span class="{p}-wort">dein</span><br><span class="{p}-wort {p}-verlauf">Unternehmen.</span></p>
    </div>
    <div class="{p}-eingabe" id="{p}-eingabe"><span id="{p}-text">{zeichen(frage1, p)}</span><span class="{p}-caret" id="{p}-caret"></span><span class="{p}-senden" id="{p}-senden">➤</span></div>
    <div class="{p}-frage {p}-blase" id="{p}-blase" style="top:1000px">{html.escape(frage1)}</div>'''
extra = f'''.{p}-titel{{margin-top:43px;font-size:135px;font-weight:800;line-height:1.02;letter-spacing:-.035em;}}
.{p}-wort{{display:inline-block;}}
.{p}-verlauf{{background:linear-gradient(90deg,#3fd4f0,#4f8dff 55%,#a78bfa);-webkit-background-clip:text;background-clip:text;color:transparent;}}
.{p}-eingabe{{left:65px;right:151px;top:1253px;display:flex;align-items:center;gap:6px;padding:39px 39px 39px 54px;border-radius:999px;background:rgba(255,255,255,.09);border:2px solid rgba(143,200,238,.28);font-size:46px;font-weight:500;white-space:nowrap;}}
.{p}-z{{display:none;}}
.{p}-caret{{width:6px;height:62px;background:#19c6e8;margin-left:4px;}}
.{p}-senden{{margin-left:auto;flex:none;width:108px;height:108px;border-radius:50%;display:grid;place-items:center;background:linear-gradient(120deg,#2563eb,#8b5cf6);font-size:50px;}}'''
skript = f'''  tl.fromTo("#{p}-kicker", {{opacity:0, y:24}}, {{opacity:1, y:0, duration:0.5, ease:"power3.out"}}, 0.1);
  qa(".{p}-wort").forEach((w, i) => tl.fromTo(w, {{opacity:0, y:70}}, {{opacity:1, y:0, duration:0.7, ease:"power3.out"}}, 0.25 + i * 0.22));
  tl.fromTo("#{p}-eingabe", {{opacity:0, scale:0.92}}, {{opacity:1, scale:1, duration:0.5, ease:"back.out(1.6)"}}, 1.4);
  const zs = qa(".{p}-z");
  zs.forEach((z, i) => tl.set(z, {{display:"inline"}}, 1.75 + i * 0.055));
  // Cursor blinkt vor und nach dem Tippen (diskrete Zustände, seek-sicher)
  [1.9, 3.3].forEach(t => {{ tl.set("#{p}-caret", {{opacity:1}}, t); }});
  [3.15, 3.45].forEach(t => {{ tl.set("#{p}-caret", {{opacity:0}}, t); }});
  tl.set("#{p}-caret", {{opacity:0}}, 1.4); tl.set("#{p}-caret", {{opacity:1}}, 1.65);
  tl.fromTo("#{p}-senden", {{scale:1}}, {{scale:0.84, duration:0.1, ease:"power2.in"}}, 3.3);
  tl.to("#{p}-senden", {{scale:1, boxShadow:"0 0 0 18px rgba(139,92,246,.25)", duration:0.35, ease:"back.out(2)"}}, 3.4);
  tl.set(zs, {{display:"none"}}, 3.45);
  tl.fromTo("#{p}-blase", {{opacity:0, y:253, scale:0.96}}, {{opacity:1, y:0, scale:1, duration:0.55, ease:"power3.out"}}, 3.45);'''
frames['01-frag-dein-unternehmen'] = frame('01-frag-dein-unternehmen', p, 4, inhalt, skript, extra)

# ---------------------------------------------------------------- 02
p = 'k02'
saeulen = [46, 58, 41, 67, 72, 100]
monate = ['Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov']
inhalt = f'''    {kopf(p)}
    <div style="left:65px;right:151px;top:270px">
      <p class="{p}-kicker" id="{p}-kicker">KI Business Suite</p>
      <p class="{p}-claim"><span class="{p}-zeile">Alles an einem Ort.</span><br><span class="{p}-zeile">Mit KI, die deine Zahlen kennt.</span></p>
    </div>
    <div class="{p}-frage" id="{p}-frage" style="top:616px">{html.escape(frage1)}</div>
    <div class="{p}-denken" id="{p}-denken"><i></i><span></span><span></span><span></span></div>
    <div class="{p}-antwort" id="{p}-karte" style="top:788px">
      <div class="{p}-von" id="{p}-von"><i></i>WebAgent</div>
      <p class="{p}-klein" id="{p}-label">Gewinn im November</p>
      <p class="{p}-zahl" id="{p}-zahl" style="margin-top:17px">0 €</p>
      <div class="{p}-saeulen">{''.join(f'<span class="{p}-s" style="height:{h}%"></span>' for h in saeulen)}</div>
      <div class="{p}-monate" id="{p}-monate">{''.join(f'<i>{m}</i>' for m in monate)}</div>
      <p class="{p}-fuss" id="{p}-fuss">aus deiner FIBU · EÜR oder Bilanz &amp; GuV</p>
    </div>'''
extra = f'''.{p}-claim{{margin-top:26px;font-size:71px;font-weight:800;line-height:1.12;letter-spacing:-.02em;}}
.{p}-zeile{{display:inline-block;}}
.{p}-denken{{left:65px;top:800px;display:flex;align-items:center;gap:14px;}}
.{p}-denken i{{width:58px;height:64px;margin-right:10px;background:url("assets/kbs-zeichen.png") center/contain no-repeat;}}
.{p}-denken span{{width:18px;height:18px;border-radius:50%;background:#8fc8ee;opacity:.3;}}
.{p}-saeulen{{display:flex;align-items:flex-end;gap:24px;height:119px;margin-top:32px;}}
.{p}-s{{flex:1;border-radius:13px 13px 0 0;background:rgba(143,200,238,.35);transform-origin:50% 100%;}}
.{p}-s:last-child{{background:linear-gradient(180deg,#19c6e8,#2563eb);}}
.{p}-monate{{display:flex;gap:24px;margin-top:15px;}}
.{p}-monate i{{flex:1;text-align:center;font-style:normal;font-size:28px;color:#8a97b8;}}
.{p}-fuss{{margin-top:32px;padding-top:28px;border-top:1.5px solid rgba(143,200,238,.28);font-size:32px;color:#8a97b8;white-space:nowrap;}}'''
skript = f'''  tl.fromTo("#{p}-frage", {{y:384}}, {{y:0, duration:0.8, ease:"power3.inOut"}}, 0);
  const punkte = qa(".{p}-denken span");
  tl.fromTo("#{p}-denken", {{opacity:0}}, {{opacity:1, duration:0.2}}, 0.35);
  punkte.forEach((d, i) => {{ tl.fromTo(d, {{opacity:0.3, y:0}}, {{opacity:1, y:-10, duration:0.18, ease:"sine.out"}}, 0.45 + i * 0.12); tl.to(d, {{opacity:0.3, y:0, duration:0.18, ease:"sine.in"}}, 0.63 + i * 0.12); }});
  tl.set("#{p}-denken", {{opacity:0}}, 0.95);
  tl.fromTo("#{p}-karte", {{opacity:0, clipPath:"inset(0 0 100% 0 round 54px)"}}, {{opacity:1, clipPath:"inset(0 0 0% 0 round 54px)", duration:0.7, ease:"power3.out"}}, 0.9);
  tl.fromTo("#{p}-label", {{opacity:0, y:16}}, {{opacity:1, y:0, duration:0.4, ease:"power3.out"}}, 1.05);
  const z = {{ v: 0 }};
  tl.fromTo(z, {{v:0}}, {{v:18420, duration:1.3, ease:"power3.out", onUpdate: () => {{ q("#{p}-zahl").textContent = euro(z.v); }} }}, 1.15);
  tl.fromTo(".{p}-s", {{scaleY:0}}, {{scaleY:1, duration:0.6, ease:"power3.out", stagger:0.12}}, 2.4);
  tl.fromTo("#{p}-monate", {{opacity:0}}, {{opacity:1, duration:0.4}}, 2.5);
  tl.fromTo("#{p}-fuss", {{opacity:0, y:12}}, {{opacity:1, y:0, duration:0.4, ease:"power3.out"}}, 3.25);
  tl.fromTo("#{p}-kicker", {{opacity:0, y:18}}, {{opacity:1, y:0, duration:0.45, ease:"power3.out"}}, 3.6);
  qa(".{p}-zeile").forEach((zl, i) => tl.fromTo(zl, {{opacity:0, y:40}}, {{opacity:1, y:0, duration:0.6, ease:"power3.out"}}, 3.75 + i * 0.25));'''
frames['02-zahlen'] = frame('02-zahlen', p, 5, inhalt, skript, extra)

# ---------------------------------------------------------------- 03
p = 'k03'
rechnungen = [('RE-0041', 'Atelier Nordlicht', '2.380 €'), ('RE-0043', 'Muster Beratung', '1.150 €'), ('RE-0044', 'Café am Markt', '640 €')]
zeilen = ''.join(f'<div class="{p}-zeile" id="{p}-zeile{i}"><span><b>{n}</b> {html.escape(k)}</span><b class="{p}-betrag" id="{p}-betrag{i}">{b}<span class="{p}-haken" id="{p}-haken{i}">&nbsp;✓</span></b></div>' for i, (n, k, b) in enumerate(rechnungen))
inhalt = f'''    {kopf(p)}
    <div class="{p}-frage" id="{p}-frage" style="top:346px">Wer hat noch nicht bezahlt?</div>
    <div class="{p}-antwort" id="{p}-karte" style="top:562px">
      <div class="{p}-von" id="{p}-von"><i></i>WebAgent · 3 offene Rechnungen</div>
      {zeilen}
      <span class="{p}-status" id="{p}-status">✓ bezahlt – automatisch in der FIBU gebucht</span>
    </div>'''
extra = f'''.{p}-zeile{{display:flex;justify-content:space-between;gap:32px;font-size:43px;padding:28px 0;border-bottom:1.5px solid rgba(143,200,238,.15);}}
#{p}-zeile2{{border-bottom:0;}}
.{p}-zeile b{{font-weight:700;}}
.{p}-haken{{display:inline-block;}}
.{p}-status{{position:relative;margin-top:37px;display:inline-flex;align-items:center;gap:22px;font-size:39px;font-weight:700;color:#0b2a1f;background:#34d399;border-radius:999px;padding:19px 39px;}}'''
skript = f'''  tl.fromTo("#{p}-frage", {{opacity:0, y:40, scale:0.94}}, {{opacity:1, y:0, scale:1, duration:0.55, ease:"back.out(1.6)"}}, 0.1);
  tl.fromTo("#{p}-karte", {{opacity:0, clipPath:"inset(0 0 100% 0 round 54px)"}}, {{opacity:1, clipPath:"inset(0 0 0% 0 round 54px)", duration:0.6, ease:"power3.out"}}, 1.0);
  tl.fromTo("#{p}-von", {{opacity:0}}, {{opacity:1, duration:0.35}}, 1.1);
  [0, 1, 2].forEach(i => tl.fromTo("#{p}-zeile" + i, {{opacity:0, y:-24}}, {{opacity:1, y:0, duration:0.45, ease:"power3.out"}}, 1.3 + i * 0.3));
  tl.set("#{p}-haken0", {{opacity:0, scale:0}}, 0);
  tl.set("#{p}-haken1", {{display:"none"}}, 0); tl.set("#{p}-haken2", {{display:"none"}}, 0);
  tl.fromTo("#{p}-zeile0", {{color:"#ffffff"}}, {{color:"#34d399", duration:0.4, ease:"power2.out"}}, 2.7);
  tl.fromTo("#{p}-haken0", {{opacity:0, scale:0}}, {{opacity:1, scale:1, duration:0.45, ease:"back.out(3)"}}, 2.85);
  tl.fromTo("#{p}-status", {{opacity:0, scale:0.8, y:10}}, {{opacity:1, scale:1, y:0, duration:0.5, ease:"back.out(1.8)"}}, 3.8);'''
frames['03-rechnungen'] = frame('03-rechnungen', p, 5, inhalt, skript, extra)

# ---------------------------------------------------------------- 04
p = 'k04'
inhalt = f'''    {kopf(p)}
    <div class="{p}-frage" id="{p}-frage" style="top:346px">Was steht diese Woche an?</div>
    <div class="{p}-karte" id="{p}-karte1" style="top:562px">
      <div class="{p}-kopfz"><span>Vertrieb</span><em>gewichtet</em></div>
      <p class="{p}-wert"><span id="{p}-pipe">0 €</span> Pipeline</p>
      <p class="{p}-text" id="{p}-schritt">Nächster Schritt: Angebot an Nordlicht UG · Do.</p>
    </div>
    <div class="{p}-karte" id="{p}-karte2" style="top:1004px">
      <div class="{p}-kopfz"><span>Projekte</span><em>diese Woche</em></div>
      <p class="{p}-wert" id="{p}-projekt" style="font-size:67px;color:#ffffff">Website-Relaunch: Entwurf</p>
      <div class="{p}-balken"><span id="{p}-fuell"></span></div>
      <p class="{p}-text" id="{p}-meta">fällig Fr. · 12,5 Std. erfasst</p>
    </div>'''
extra = f'''.{p}-karte{{left:65px;right:151px;padding:48px 54px;border-radius:48px;background:rgba(255,255,255,.07);border:1.5px solid rgba(143,200,238,.28);}}
.{p}-kopfz{{display:flex;justify-content:space-between;align-items:baseline;font-size:35px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#8fc8ee;}}
.{p}-kopfz em{{font-style:normal;letter-spacing:0;text-transform:none;font-weight:600;color:#8a97b8;}}
.{p}-wert{{font-size:91px;font-weight:800;color:#19c6e8;margin-top:17px;letter-spacing:-.02em;line-height:1.08;}}
.{p}-text{{font-size:41px;color:#b9c4e0;margin-top:17px;line-height:1.35;}}
.{p}-balken{{height:14px;border-radius:14px;background:rgba(143,200,238,.18);margin-top:26px;overflow:hidden;}}
.{p}-balken span{{display:block;height:100%;width:100%;border-radius:14px;background:linear-gradient(90deg,#19c6e8,#2563eb 55%,#8b5cf6);transform-origin:0 50%;}}'''
skript = f'''  tl.fromTo("#{p}-frage", {{opacity:0, y:40, scale:0.94}}, {{opacity:1, y:0, scale:1, duration:0.55, ease:"back.out(1.6)"}}, 0.1);
  tl.fromTo("#{p}-karte1", {{opacity:0, x:-90}}, {{opacity:1, x:0, duration:0.6, ease:"power3.out"}}, 1.0);
  const z = {{ v: 0 }};
  tl.fromTo(z, {{v:0}}, {{v:42500, duration:1.1, ease:"power3.out", onUpdate: () => {{ q("#{p}-pipe").textContent = euro(z.v); }} }}, 1.15);
  tl.fromTo("#{p}-schritt", {{opacity:0, y:14}}, {{opacity:1, y:0, duration:0.45, ease:"power3.out"}}, 2.2);
  tl.fromTo("#{p}-karte2", {{opacity:0, x:-90}}, {{opacity:1, x:0, duration:0.6, ease:"power3.out"}}, 2.8);
  tl.fromTo("#{p}-fuell", {{scaleX:0}}, {{scaleX:0.72, duration:0.9, ease:"power3.out"}}, 3.25);
  tl.fromTo("#{p}-meta", {{opacity:0, y:14}}, {{opacity:1, y:0, duration:0.45, ease:"power3.out"}}, 3.8);'''
frames['04-was-steht-an'] = frame('04-was-steht-an', p, 5, inhalt, skript, extra)

# ---------------------------------------------------------------- 05
p = 'k05'
haken = ['AES-256-verschlüsselt, eigener Schlüssel je Organisation', 'DSGVO: keine Tracking-Cookies, keine Werbung', 'KI mit Modellen, die in der EU betrieben werden']
inhalt = f'''    {kopf(p)}
    <div class="{p}-frage" id="{p}-frage" style="top:346px">Und meine Daten?</div>
    <div class="{p}-antwort" id="{p}-karte" style="top:562px">
      <div class="{p}-von"><i></i>WebAgent</div>
      <div class="{p}-schildzeile">
        <svg viewBox="0 0 24 24" class="{p}-schild" fill="none" stroke="#19c6e8" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path id="{p}-p1" pathLength="1" d="M12 3 4.5 6v5.5c0 4.6 3.2 8.4 7.5 9.5 4.3-1.1 7.5-4.9 7.5-9.5V6z"/><path id="{p}-p2" pathLength="1" d="m8.8 12.2 2.2 2.2 4.3-4.4"/></svg>
        <p id="{p}-titel">Sicher bei dir.</p>
      </div>
      {''.join(f'<div class="{p}-haken" id="{p}-h{i}"><span class="{p}-kreis" id="{p}-k{i}">✓</span><span id="{p}-t{i}">{html.escape(t)}</span></div>' for i, t in enumerate(haken))}
    </div>'''
extra = f'''.{p}-schildzeile{{display:flex;align-items:center;gap:43px;margin-bottom:22px;}}
.{p}-schild{{width:151px;height:151px;flex:none;}}
.{p}-schildzeile p{{font-size:69px;font-weight:800;line-height:1.1;}}
.{p}-haken{{display:flex;gap:32px;align-items:flex-start;font-size:44px;line-height:1.35;padding:28px 0;}}
.{p}-kreis{{flex:none;display:grid;place-items:center;width:69px;height:69px;border-radius:50%;background:#34d399;color:#0b2a1f;font-weight:800;font-size:39px;}}'''
skript = f'''  tl.fromTo("#{p}-frage", {{opacity:0, y:40, scale:0.94}}, {{opacity:1, y:0, scale:1, duration:0.55, ease:"back.out(1.6)"}}, 0.1);
  tl.fromTo("#{p}-karte", {{opacity:0, clipPath:"inset(0 0 100% 0 round 54px)"}}, {{opacity:1, clipPath:"inset(0 0 0% 0 round 54px)", duration:0.6, ease:"power3.out"}}, 0.8);
  tl.fromTo("#{p}-p1", {{strokeDasharray:1, strokeDashoffset:1}}, {{strokeDashoffset:0, duration:0.7, ease:"power2.inOut"}}, 0.9);
  tl.fromTo("#{p}-p2", {{strokeDasharray:1, strokeDashoffset:1}}, {{strokeDashoffset:0, duration:0.35, ease:"power2.out"}}, 1.5);
  tl.fromTo("#{p}-titel", {{opacity:0, x:-20}}, {{opacity:1, x:0, duration:0.5, ease:"power3.out"}}, 1.3);
  [0, 1, 2].forEach(i => {{
    tl.fromTo("#{p}-k" + i, {{scale:0, opacity:0}}, {{scale:1, opacity:1, duration:0.4, ease:"back.out(2.6)"}}, 1.8 + i * 0.5);
    tl.fromTo("#{p}-t" + i, {{opacity:0, x:-24}}, {{opacity:1, x:0, duration:0.45, ease:"power3.out"}}, 1.85 + i * 0.5);
  }});
  tl.fromTo("#{p}-avatar", {{filter:"drop-shadow(0 0 0px rgba(76,181,224,0)) brightness(1)"}}, {{filter:"drop-shadow(0 0 26px rgba(76,181,224,.9)) brightness(1.25)", duration:0.7, ease:"power2.out"}}, 3.3);'''
frames['05-daten'] = frame('05-daten', p, 4, inhalt, skript, extra)

# ---------------------------------------------------------------- 06
p = 'k06'
inhalt = f'''    <div class="{p}-schein" id="{p}-schein"></div>
    <div class="{p}-marke">
      <img id="{p}-zeichen" src="assets/kbs-zeichen.png" alt="">
      <p class="{p}-wortmarke" id="{p}-wortmarke"><span class="{p}-ki">KI</span> Business Suite</p>
      <p class="{p}-kicker {p}-claim" id="{p}-claim">Intelligente Lösungen für Unternehmen</p>
    </div>
    <div class="{p}-kontakt">
      <p class="{p}-bereiche"><span id="{p}-b1">Buchhaltung · Kunden · Rechnungen</span><br><span id="{p}-b2">Projekte · Marketing</span></p>
      <div class="{p}-linie" id="{p}-linie"></div>
      <p class="{p}-kicker" id="{p}-jetzt">Jetzt kennenlernen</p>
      <p class="{p}-name" id="{p}-name">Herrmann Schiffermüller</p>
      <p class="{p}-mail" id="{p}-mail">hsc@hsc-sa.de</p>
      <p class="{p}-web" id="{p}-web">hsc-sa.de/ki-business-suite</p>
    </div>'''
extra = f'''.{p}-schein{{left:90px;top:40px;width:900px;height:680px;background:radial-gradient(closest-side,rgba(76,181,224,.38),rgba(131,106,220,.18) 55%,transparent);}}
.{p}-marke{{left:0;right:0;top:173px;text-align:center;}}
.{p}-marke img{{width:367px;height:auto;display:inline-block;}}
.{p}-wortmarke{{margin-top:43px;font-size:97px;font-weight:800;letter-spacing:-.02em;}}
.{p}-ki{{background:linear-gradient(90deg,#3fd4f0,#4f8dff);-webkit-background-clip:text;background-clip:text;color:transparent;}}
.{p}-claim{{margin-top:17px;font-size:30px;}}
.{p}-kontakt{{left:86px;right:86px;top:929px;text-align:center;}}
.{p}-bereiche{{font-size:45px;font-weight:600;color:#b9c4e0;line-height:1.5;}}
.{p}-bereiche span{{display:inline-block;}}
.{p}-linie{{width:367px;height:9px;margin:48px auto;border-radius:9px;background:linear-gradient(90deg,#19c6e8,#2563eb 45%,#8b5cf6);}}
.{p}-name{{margin-top:26px;font-size:71px;font-weight:800;letter-spacing:-.02em;white-space:nowrap;}}
.{p}-mail{{margin-top:19px;font-size:65px;font-weight:700;color:#19c6e8;}}
.{p}-web{{margin-top:19px;font-size:41px;color:#8a97b8;}}'''
skript = f'''  tl.fromTo("#{p}-zeichen", {{opacity:0, scale:0.55}}, {{opacity:1, scale:1, duration:1.0, ease:"expo.out"}}, 0.0);
  tl.fromTo("#{p}-schein", {{opacity:0, scale:0.7}}, {{opacity:1, scale:1, duration:1.2, ease:"power2.out"}}, 0.2);
  tl.fromTo("#{p}-wortmarke", {{opacity:0, y:36}}, {{opacity:1, y:0, duration:0.6, ease:"power3.out"}}, 0.75);
  tl.fromTo("#{p}-claim", {{opacity:0, y:16}}, {{opacity:1, y:0, duration:0.6, ease:"power3.out"}}, 1.05);
  tl.fromTo("#{p}-b1", {{opacity:0, y:20}}, {{opacity:1, y:0, duration:0.5, ease:"power3.out"}}, 1.5);
  tl.fromTo("#{p}-b2", {{opacity:0, y:20}}, {{opacity:1, y:0, duration:0.5, ease:"power3.out"}}, 1.75);
  tl.fromTo("#{p}-linie", {{scaleX:0}}, {{scaleX:1, duration:0.6, ease:"power3.inOut"}}, 2.05);
  tl.fromTo("#{p}-jetzt", {{opacity:0, y:14}}, {{opacity:1, y:0, duration:0.45, ease:"power3.out"}}, 2.7);
  tl.fromTo("#{p}-name", {{opacity:0, y:30}}, {{opacity:1, y:0, duration:0.6, ease:"power3.out"}}, 3.05);
  tl.fromTo("#{p}-mail", {{opacity:0, y:30}}, {{opacity:1, y:0, duration:0.6, ease:"power3.out"}}, 3.55);
  tl.fromTo("#{p}-web", {{opacity:0}}, {{opacity:1, duration:0.5}}, 4.0);
  tl.fromTo("#{p}-zeichen", {{filter:"brightness(1)"}}, {{filter:"brightness(1.18)", duration:2.4, ease:"sine.inOut", immediateRender:false}}, 4.5);'''
frames['06-endkarte'] = frame('06-endkarte', p, 7, inhalt, skript, extra)

os.makedirs('compositions/frames', exist_ok=True)
for fid, inhalt in frames.items():
    with open(f'compositions/frames/{fid}.html', 'w', encoding='utf-8', newline='\n') as f:
        f.write(inhalt)
print(json.dumps(sorted(frames)))
