/* Tabellenkalkulation – Rechenlogik (DOM-frei, mit node --test prüfbar). Kein eval: die CSP verbietet es.
 * Ein Blatt ist {z: {A1: 'Rohwert'}, f: {A1: {b, i, a, z}}, w: {A: 120}, sp: 26, ze: 200}. Gespeichert werden nur die
 * Rohwerte (Text, Zahl oder =Formel); berechnet wird immer im Browser. Formeln sind deutsch: Argumente mit „;“,
 * Dezimalkomma, Funktionen SUMME, MITTELWERT, MIN, MAX, ANZAHL, WENN, RUNDEN. */
(function (root, fabrik) {
  if (typeof module === 'object' && module.exports) module.exports = fabrik();
  else root.KbsTabellen = fabrik();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  const MAX_SPALTEN = 52;
  const MAX_ZEILEN = 1000;
  const STANDARD_SPALTEN = 26;
  const STANDARD_ZEILEN = 200;

  /** Ein Fehlerwert in einer Zelle (#DIV/0! usw.); er wandert durch alle Rechnungen weiter. */
  class Fehler {
    constructor(text) { this.text = text; }
    toString() { return this.text; }
  }
  const F = {
    div0: () => new Fehler('#DIV/0!'),
    wert: () => new Fehler('#WERT!'),
    name: () => new Fehler('#NAME?'),
    bezug: () => new Fehler('#BEZUG!'),
    zirkel: () => new Fehler('#ZIRKEL!'),
    syntax: () => new Fehler('#SYNTAX!'),
    zahl: () => new Fehler('#ZAHL!'),
  };

  // ---------- Zellbezüge ----------

  function spaltenName(nr) {
    let s = '';
    for (let n = nr; n > 0; n = Math.floor((n - 1) / 26)) s = String.fromCharCode(65 + ((n - 1) % 26)) + s;
    return s;
  }

  function spaltenNr(name) {
    let n = 0;
    for (const z of name.toUpperCase()) n = n * 26 + z.charCodeAt(0) - 64;
    return n;
  }

  /** „B12“ → {s: 2, z: 12} oder null. */
  function bezug(ref) {
    const m = /^([A-Z]{1,2})([1-9]\d{0,3})$/.exec(ref);
    return m ? { s: spaltenNr(m[1]), z: Number(m[2]) } : null;
  }

  const refText = (s, z) => spaltenName(s) + z;

  // ---------- Eingabe und Anzeige von Werten ----------

  const TAG = 86400000;
  const NULLTAG = Date.UTC(1899, 11, 30);

  function datumSeriell(tag, monat, jahr) {
    if (jahr < 100) jahr += 2000;
    const d = new Date(Date.UTC(jahr, monat - 1, tag));
    if (d.getUTCFullYear() !== jahr || d.getUTCMonth() !== monat - 1 || d.getUTCDate() !== tag) return null;
    return Math.round((d.getTime() - NULLTAG) / TAG);
  }

  function datumText(seriell) {
    const d = new Date(NULLTAG + Math.floor(seriell) * TAG);
    if (Number.isNaN(d.getTime()) || d.getUTCFullYear() < 1900 || d.getUTCFullYear() > 9999) return null;
    const zwei = (n) => String(n).padStart(2, '0');
    return zwei(d.getUTCDate()) + '.' + zwei(d.getUTCMonth() + 1) + '.' + d.getUTCFullYear();
  }

  const sauber = (x) => Number(x.toPrecision(15));

  function zahlAusText(t) {
    if (/^[+-]?(\d{1,3}(\.\d{3})+|\d+)(,\d+)?$/.test(t)) return Number(t.replace(/\./g, '').replace(',', '.'));
    if (/^[+-]?\d+\.\d+$/.test(t)) return Number(t);
    return null;
  }

  /**
   * Was eine eingetippte Zelle bedeutet: {art: 'leer'} | {art: 'zahl', wert, format?} | {art: 'text', wert}.
   * „12 %“ ist 0,12, „5 €“ ist 5, „31.12.2026“ ist eine Tageszahl; das Format dazu liefert die Ansicht mit.
   */
  function parseEingabe(roh) {
    const t = String(roh).trim();
    if (t === '') return { art: 'leer' };
    let m;
    if ((m = /^([+-]?[\d.,]+)\s*%$/.exec(t))) {
      const n = zahlAusText(m[1]);
      if (n !== null) return { art: 'zahl', wert: sauber(n / 100), format: 'prozent' };
    }
    if ((m = /^([+-]?[\d.,]+)\s*€$/.exec(t))) {
      const n = zahlAusText(m[1]);
      if (n !== null) return { art: 'zahl', wert: n, format: 'euro' };
    }
    if ((m = /^(\d{1,2})\.(\d{1,2})\.(\d{4}|\d{2})$/.exec(t))) {
      const s = datumSeriell(Number(m[1]), Number(m[2]), Number(m[3]));
      if (s !== null) return { art: 'zahl', wert: s, format: 'datum' };
    }
    const n = zahlAusText(t);
    if (n !== null) return { art: 'zahl', wert: n };
    return { art: 'text', wert: String(roh) };
  }

  function gruppiert(ganz) {
    return ganz.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  }

  function festkomma(x, stellen, tausender) {
    const neg = x < 0 && Number(Math.abs(x).toFixed(stellen)) !== 0;
    const [g, k] = Math.abs(x).toFixed(stellen).split('.');
    return (neg ? '−' : '') + (tausender ? gruppiert(g) : g) + (k ? ',' + k : '');
  }

  function allgemein(x) {
    if (Number.isInteger(x) && Math.abs(x) < 1e15) return String(x).replace('-', '−');
    let t = Number(x.toPrecision(10)).toString();
    if (/e/i.test(t)) return t.replace('e', 'E').replace('.', ',').replace('-', '−').replace(/E\+?/, (a) => (a.includes('+') ? 'E+' : 'E'));
    return t.replace('.', ',').replace('-', '−');
  }

  /** Der angezeigte Text eines Werts nach dem Zellformat {z: 'zahl'|'euro'|'prozent'|'datum'}. */
  function anzeige(wert, fm) {
    if (wert instanceof Fehler) return wert.text;
    if (wert === null || wert === undefined) return '';
    if (typeof wert === 'boolean') return wert ? 'WAHR' : 'FALSCH';
    if (typeof wert === 'string') return wert;
    const art = fm && fm.z;
    if (art === 'zahl') return festkomma(wert, 2, true);
    if (art === 'euro') return festkomma(wert, 2, true) + ' €';
    if (art === 'prozent') return Number((wert * 100).toFixed(2)).toString().replace('.', ',').replace('-', '−') + ' %';
    if (art === 'datum') return datumText(wert) ?? new Fehler('#ZAHL!').text;
    return allgemein(wert);
  }

  // ---------- Formeln: Zerlegen ----------

  const FUNKTIONEN = new Set(['SUMME', 'MITTELWERT', 'MIN', 'MAX', 'ANZAHL', 'WENN', 'RUNDEN']);

  /** Zerlegt eine Formel (ohne „=“) in Zeichen mit Position; wirft bei ungültigen Zeichen. */
  function zerlegen(text) {
    const tokens = [];
    let i = 0;
    while (i < text.length) {
      const c = text[i];
      if (/\s/.test(c)) { i++; continue; }
      let m;
      const rest = text.slice(i);
      if (c === '"') {
        let j = i + 1;
        let wert = '';
        for (;;) {
          if (j >= text.length) throw new Error('syntax');
          if (text[j] === '"') {
            if (text[j + 1] === '"') { wert += '"'; j += 2; continue; }
            break;
          }
          wert += text[j++];
        }
        tokens.push({ t: 'text', v: wert, s: i, e: j + 1 });
        i = j + 1;
      } else if ((m = /^#[A-ZÄÖÜ0-9/]+[!?]/.exec(rest))) {
        tokens.push({ t: 'fehler', v: m[0], s: i, e: i + m[0].length });
        i += m[0].length;
      } else if ((m = /^\$?([A-Za-z]{1,2})\$?([1-9]\d{0,3})(?![A-Za-z0-9_(.])/.exec(rest))) {
        const abs = /^\$?[A-Za-z]{1,2}\$/.test(m[0]);
        tokens.push({ t: 'ref', s: i, e: i + m[0].length, sp: spaltenNr(m[1]), ze: Number(m[2]), aS: m[0][0] === '$', aZ: abs });
        i += m[0].length;
      } else if ((m = /^(\d+([.,]\d+)?|[.,]\d+)/.exec(rest))) {
        tokens.push({ t: 'zahl', v: Number(m[0].replace(',', '.')), s: i, e: i + m[0].length });
        i += m[0].length;
      } else if ((m = /^[A-Za-zÄÖÜäöüß_][A-Za-zÄÖÜäöüß_0-9.]*/.exec(rest))) {
        tokens.push({ t: 'name', v: m[0].toUpperCase(), s: i, e: i + m[0].length });
        i += m[0].length;
      } else if ((m = /^(<>|<=|>=|[-+*/^&=<>%();:])/.exec(rest))) {
        tokens.push({ t: m[0], s: i, e: i + m[0].length });
        i += m[0].length;
      } else {
        throw new Error('syntax');
      }
    }
    return tokens;
  }

  // ---------- Formeln: Auswertungsbaum ----------

  function parsen(text) {
    const tokens = zerlegen(text);
    let p = 0;
    const vorn = () => tokens[p];
    const nimm = (t) => (tokens[p] && tokens[p].t === t ? tokens[p++] : null);
    const muss = (t) => { if (!nimm(t)) throw new Error('syntax'); };

    function vergleich() {
      let l = verkettung();
      for (let o; (o = ['=', '<>', '<=', '>=', '<', '>'].find((x) => vorn() && vorn().t === x));) {
        p++;
        l = { k: 'bin', o, l, r: verkettung() };
      }
      return l;
    }
    function verkettung() {
      let l = summe();
      while (nimm('&')) l = { k: 'bin', o: '&', l, r: summe() };
      return l;
    }
    function summe() {
      let l = produkt();
      for (let o; (o = vorn() && (vorn().t === '+' || vorn().t === '-') ? vorn().t : null);) {
        p++;
        l = { k: 'bin', o, l, r: produkt() };
      }
      return l;
    }
    function produkt() {
      let l = potenz();
      for (let o; (o = vorn() && (vorn().t === '*' || vorn().t === '/') ? vorn().t : null);) {
        p++;
        l = { k: 'bin', o, l, r: potenz() };
      }
      return l;
    }
    function potenz() {
      let l = vorzeichen();
      while (nimm('^')) l = { k: 'bin', o: '^', l, r: vorzeichen() };
      return l;
    }
    function vorzeichen() {
      if (nimm('-')) return { k: 'neg', x: vorzeichen() };
      if (nimm('+')) return vorzeichen();
      return prozent();
    }
    function prozent() {
      let x = atom();
      while (nimm('%')) x = { k: 'bin', o: '/', l: x, r: { k: 'zahl', v: 100 } };
      return x;
    }
    function atom() {
      const t = vorn();
      if (!t) throw new Error('syntax');
      p++;
      if (t.t === 'zahl') return { k: 'zahl', v: t.v };
      if (t.t === 'text') return { k: 'text', v: t.v };
      if (t.t === 'fehler') return { k: 'fehler', v: t.v };
      if (t.t === '(') { const x = vergleich(); muss(')'); return x; }
      if (t.t === 'ref') {
        if (nimm(':')) {
          const b = nimm('ref');
          if (!b) throw new Error('syntax');
          return { k: 'bereich', s1: Math.min(t.sp, b.sp), z1: Math.min(t.ze, b.ze), s2: Math.max(t.sp, b.sp), z2: Math.max(t.ze, b.ze) };
        }
        return { k: 'ref', s: t.sp, z: t.ze };
      }
      if (t.t === 'name') {
        if (t.v === 'WAHR') return { k: 'wahr', v: true };
        if (t.v === 'FALSCH') return { k: 'wahr', v: false };
        if (!nimm('(')) throw new Error('syntax');
        const args = [];
        if (!nimm(')')) {
          do { args.push(vergleich()); } while (nimm(';'));
          muss(')');
        }
        return { k: 'fn', n: t.v, args };
      }
      throw new Error('syntax');
    }

    const baum = vergleich();
    if (p < tokens.length) throw new Error('syntax');
    return baum;
  }

  // ---------- Formeln: Ausrechnen ----------

  function alsZahl(w) {
    if (w instanceof Fehler) return w;
    if (w === null) return 0;
    if (typeof w === 'number') return w;
    if (typeof w === 'boolean') return w ? 1 : 0;
    const e = parseEingabe(w);
    return e.art === 'zahl' ? e.wert : e.art === 'leer' ? 0 : F.wert();
  }

  function alsText(w) {
    if (w === null) return '';
    return anzeige(w);
  }

  function vergleichen(o, a, b) {
    let x = a === null ? (typeof b === 'string' ? '' : typeof b === 'boolean' ? false : 0) : a;
    let y = b === null ? (typeof a === 'string' ? '' : typeof a === 'boolean' ? false : 0) : b;
    const rang = (w) => (typeof w === 'number' ? 0 : typeof w === 'string' ? 1 : 2);
    let c;
    if (rang(x) !== rang(y)) c = rang(x) - rang(y);
    else if (typeof x === 'string') { x = x.toLowerCase(); y = y.toLowerCase(); c = x < y ? -1 : x > y ? 1 : 0; }
    else c = Number(x) - Number(y);
    switch (o) {
      case '=': return c === 0;
      case '<>': return c !== 0;
      case '<': return c < 0;
      case '>': return c > 0;
      case '<=': return c <= 0;
      default: return c >= 0;
    }
  }

  function runden(x, n) {
    const f = 10 ** n;
    const t = String(Math.abs(x));
    const r = /e/i.test(t) ? Math.round(Math.abs(x) * f) / f : Number(Math.round(Number(t + 'e' + n)) + 'e' + -n);
    return sauber(Math.sign(x) * r);
  }

  /**
   * Der Rechner eines Blatts: wert(ref) rechnet eine Zelle aus (mit Zwischenspeicher, Zirkelbezüge geben #ZIRKEL!).
   * Nach jeder Änderung des Blatts einen neuen erzeugen.
   */
  function rechner(blatt) {
    const speicher = new Map();
    const lauf = new Set();
    const baeume = new Map();

    function zelle(s, z) {
      if (s < 1 || z < 1 || s > blatt.sp || z > blatt.ze) return F.bezug();
      const ref = refText(s, z);
      if (speicher.has(ref)) return speicher.get(ref);
      if (lauf.has(ref)) return F.zirkel();
      lauf.add(ref);
      let w;
      try { w = auswerten(ref); } finally { lauf.delete(ref); }
      speicher.set(ref, w);
      return w;
    }

    function auswerten(ref) {
      const roh = blatt.z[ref];
      if (roh === undefined || roh === '') return null;
      if (roh[0] === "'") return roh.slice(1);
      if (roh[0] === '=' && roh.trim().length > 1) {
        let baum = baeume.get(roh);
        if (baum === undefined) {
          try { baum = parsen(roh.slice(1)); } catch (e) { baum = false; }
          baeume.set(roh, baum);
        }
        return baum === false ? F.syntax() : knoten(baum);
      }
      const e = parseEingabe(roh);
      return e.art === 'leer' ? null : e.wert;
    }

    /** Werte eines Arguments als Liste: Bereiche liefern Zellen, alles andere genau einen Wert. */
    function werte(n) {
      if (n.k !== 'bereich') return { liste: [knoten(n)], bereich: false };
      const liste = [];
      for (let z = n.z1; z <= n.z2; z++) for (let s = n.s1; s <= n.s2; s++) liste.push(zelle(s, z));
      return { liste, bereich: true };
    }

    function zahlen(args) {
      const aus = [];
      for (const a of args) {
        const { liste, bereich } = werte(a);
        for (const w of liste) {
          if (w instanceof Fehler) return w;
          if (bereich) { if (typeof w === 'number') aus.push(w); } // Text und Leeres in Bereichen zählen nicht
          else { const x = alsZahl(w); if (x instanceof Fehler) return x; aus.push(x); }
        }
      }
      return aus;
    }

    function funktion(n, args) {
      const zuFrueh = () => F.wert();
      switch (n) {
        case 'SUMME': { const l = zahlen(args); return l instanceof Fehler ? l : sauber(l.reduce((a, b) => a + b, 0)); }
        case 'MITTELWERT': {
          const l = zahlen(args);
          if (l instanceof Fehler) return l;
          return l.length ? sauber(l.reduce((a, b) => a + b, 0) / l.length) : F.div0();
        }
        case 'MIN': { const l = zahlen(args); return l instanceof Fehler ? l : l.length ? Math.min(...l) : 0; }
        case 'MAX': { const l = zahlen(args); return l instanceof Fehler ? l : l.length ? Math.max(...l) : 0; }
        case 'ANZAHL': {
          let c = 0;
          for (const a of args) {
            const { liste, bereich } = werte(a);
            for (const w of liste) if (typeof w === 'number' || (!bereich && w !== null && !(w instanceof Fehler) && parseEingabe(String(w)).art === 'zahl')) c++;
          }
          return c;
        }
        case 'WENN': {
          if (args.length < 2 || args.length > 3) return zuFrueh();
          const b = knoten(args[0]);
          if (b instanceof Fehler) return b;
          const wahr = typeof b === 'boolean' ? b : alsZahl(b);
          if (wahr instanceof Fehler) return wahr;
          if (wahr === true || (typeof wahr === 'number' && wahr !== 0)) return knoten(args[1]);
          return args.length === 3 ? knoten(args[2]) : false;
        }
        case 'RUNDEN': {
          if (args.length < 1 || args.length > 2) return zuFrueh();
          const x = alsZahl(knoten(args[0]));
          if (x instanceof Fehler) return x;
          const st = args.length === 2 ? alsZahl(knoten(args[1])) : 0;
          if (st instanceof Fehler) return st;
          return runden(x, Math.trunc(st));
        }
        default: return F.name();
      }
    }

    function knoten(n) {
      switch (n.k) {
        case 'zahl': return n.v;
        case 'text': return n.v;
        case 'wahr': return n.v;
        case 'fehler': return new Fehler(n.v);
        case 'ref': return zelle(n.s, n.z);
        case 'bereich': return F.wert();
        case 'neg': { const x = alsZahl(knoten(n.x)); return x instanceof Fehler ? x : -x; }
        case 'fn':
          if (!FUNKTIONEN.has(n.n)) return F.name();
          return funktion(n.n, n.args);
        case 'bin': {
          const a = knoten(n.l);
          if (a instanceof Fehler) return a;
          const b = knoten(n.r);
          if (b instanceof Fehler) return b;
          if (n.o === '&') return alsText(a) + alsText(b);
          if (['=', '<>', '<', '>', '<=', '>='].includes(n.o)) return vergleichen(n.o, a, b);
          const x = alsZahl(a);
          if (x instanceof Fehler) return x;
          const y = alsZahl(b);
          if (y instanceof Fehler) return y;
          let r;
          if (n.o === '+') r = x + y;
          else if (n.o === '-') r = x - y;
          else if (n.o === '*') r = x * y;
          else if (n.o === '/') { if (y === 0) return F.div0(); r = x / y; }
          else { r = x ** y; }
          return Number.isFinite(r) ? sauber(r) : F.zahl();
        }
        default: return F.syntax();
      }
    }

    return { wert: (ref) => { const b = bezug(ref); return b ? zelle(b.s, b.z) : F.bezug(); } };
  }

  // ---------- Blatt ----------

  function neuesBlatt() {
    return { z: {}, f: {}, w: {}, sp: STANDARD_SPALTEN, ze: STANDARD_ZEILEN };
  }

  /** Aus dem gespeicherten JSON; fehlende Teile werden ergänzt. */
  function blattAusJson(json) {
    const d = typeof json === 'string' ? JSON.parse(json) : json;
    const b = neuesBlatt();
    b.z = Object.assign({}, d.z);
    b.f = Object.assign({}, d.f);
    b.w = Object.assign({}, d.w);
    b.sp = Math.min(MAX_SPALTEN, Math.max(1, Number(d.sp) || STANDARD_SPALTEN));
    b.ze = Math.min(MAX_ZEILEN, Math.max(1, Number(d.ze) || STANDARD_ZEILEN));
    return b;
  }

  const blattZuJson = (b) => JSON.stringify({ z: b.z, f: b.f, w: b.w, sp: b.sp, ze: b.ze });
  const kopie = (b) => blattAusJson(blattZuJson(b));

  /** Setzt eine Zelle (leer = löschen). Ein Format aus der Eingabe (Prozent, Euro, Datum) gilt nur, wenn die Zelle noch keins hat. */
  function setze(blatt, ref, roh) {
    const text = String(roh);
    if (text.trim() === '') { delete blatt.z[ref]; return; }
    blatt.z[ref] = text;
    if (text[0] !== '=' && text[0] !== "'") {
      const e = parseEingabe(text);
      if (e.art === 'zahl' && e.format && !(blatt.f[ref] && blatt.f[ref].z)) blatt.f[ref] = Object.assign({}, blatt.f[ref], { z: e.format });
    }
  }

  // ---------- Formeln umschreiben (Zeilen/Spalten einfügen, löschen, Kopieren) ----------

  const refString = (t, s, z) => (t.aS ? '$' : '') + spaltenName(s) + (t.aZ ? '$' : '') + z;

  /** Schreibt alle Bezüge einer Formel um: einzel(token) bzw. bereich(token1, token2) liefern den neuen Text (oder null = unverändert). */
  function umschreiben(formel, einzel, bereich) {
    if (typeof formel !== 'string' || formel[0] !== '=') return formel;
    let tokens;
    try { tokens = zerlegen(formel.slice(1)); } catch (e) { return formel; }
    const text = formel.slice(1);
    let aus = '';
    let pos = 0;
    for (let i = 0; i < tokens.length; i++) {
      const t = tokens[i];
      if (t.t !== 'ref') continue;
      let ersatz;
      let ende = t.e;
      if (tokens[i + 1] && tokens[i + 1].t === ':' && tokens[i + 2] && tokens[i + 2].t === 'ref') {
        ersatz = bereich(t, tokens[i + 2]);
        ende = tokens[i + 2].e;
        i += 2;
      } else {
        ersatz = einzel(t);
      }
      if (ersatz === null) continue;
      aus += text.slice(pos, t.s) + ersatz;
      pos = ende;
    }
    return '=' + aus + text.slice(pos);
  }

  /** Bezüge um dz Zeilen und ds Spalten verschieben (beim Einfügen kopierter Zellen); $ hält fest. */
  function verschiebeFormel(formel, dz, ds) {
    const v = (t) => {
      const s = t.aS ? t.sp : t.sp + ds;
      const z = t.aZ ? t.ze : t.ze + dz;
      return s < 1 || z < 1 || s > MAX_SPALTEN || z > MAX_ZEILEN ? null : { s, z };
    };
    return umschreiben(formel, (t) => { const n = v(t); return n ? refString(t, n.s, n.z) : '#BEZUG!'; },
      (a, b) => { const x = v(a); const y = v(b); return x && y ? refString(a, x.s, x.z) + ':' + refString(b, y.s, y.z) : '#BEZUG!'; });
  }

  /** Neue Lage eines Index nach dem Einfügen (n > 0) bzw. Löschen (n < 0) von |n| Zeilen/Spalten ab „ab“; null = gelöscht. */
  function lage(i, ab, n) {
    if (n > 0) return i >= ab ? i + n : i;
    const k = -n;
    if (i < ab) return i;
    return i >= ab + k ? i - k : null;
  }

  function umbauen(blatt, achse, ab, n) {
    const spalten = achse === 'spalte';
    const grenze = spalten ? MAX_SPALTEN : MAX_ZEILEN;
    const alt = spalten ? blatt.sp : blatt.ze;
    if (n > 0 && alt + n > grenze) return false;
    if (n < 0 && alt + n < 1) return false;
    const verschiebe = (map, mitSpalteLeer) => {
      const neu = {};
      for (const [ref, wert] of Object.entries(map)) {
        const b = bezug(ref);
        if (!b) continue;
        const l = lage(spalten ? b.s : b.z, ab, n);
        if (l === null) continue;
        neu[spalten ? refText(l, b.z) : refText(b.s, l)] = wert;
      }
      return neu;
    };
    const einzel = (t) => {
      const l = lage(spalten ? t.sp : t.ze, ab, n);
      if (l === null) return '#BEZUG!';
      return refString(t, spalten ? l : t.sp, spalten ? t.ze : l);
    };
    const bereich = (a, b) => {
      const von = spalten ? a.sp : a.ze;
      const bis = spalten ? b.sp : b.ze;
      const lo = Math.min(von, bis);
      const hi = Math.max(von, bis);
      let nl;
      let nh;
      if (n > 0) { nl = lage(lo, ab, n); nh = lage(hi, ab, n); } else {
        const k = -n;
        nl = lo < ab ? lo : lo >= ab + k ? lo - k : ab;
        nh = hi < ab ? hi : hi >= ab + k ? hi - k : ab - 1;
        if (nl > nh) return '#BEZUG!';
      }
      const tl = spalten ? { ...a, sp: nl } : { ...a, ze: nl };
      const th = spalten ? { ...b, sp: nh } : { ...b, ze: nh };
      // Reihenfolge der Ecken beibehalten
      const ersteEcke = von <= bis ? [tl, th] : [th, tl];
      return refString(ersteEcke[0], ersteEcke[0].sp, ersteEcke[0].ze) + ':' + refString(ersteEcke[1], ersteEcke[1].sp, ersteEcke[1].ze);
    };
    const neuZ = verschiebe(blatt.z);
    for (const ref of Object.keys(neuZ)) neuZ[ref] = umschreiben(neuZ[ref], einzel, bereich);
    blatt.z = neuZ;
    blatt.f = verschiebe(blatt.f);
    if (spalten) {
      const w = {};
      for (const [name, breite] of Object.entries(blatt.w)) {
        const l = lage(spaltenNr(name), ab, n);
        if (l !== null) w[spaltenName(l)] = breite;
      }
      blatt.w = w;
      blatt.sp = alt + n;
    } else {
      blatt.ze = alt + n;
    }
    return true;
  }

  const zeileEinfuegen = (b, ab, n = 1) => umbauen(b, 'zeile', ab, n);
  const zeileLoeschen = (b, ab, n = 1) => umbauen(b, 'zeile', ab, -n);
  const spalteEinfuegen = (b, ab, n = 1) => umbauen(b, 'spalte', ab, n);
  const spalteLoeschen = (b, ab, n = 1) => umbauen(b, 'spalte', ab, -n);

  // ---------- CSV ----------

  /** Zerlegt CSV-Text (Trennzeichen ; , oder Tab wird erkannt, Anführungszeichen mit "" ) in Zeilen von Feldern. */
  function csvLesen(text) {
    let t = String(text).replace(/^\uFEFF/, '');
    const erste = t.split(/\r?\n/).find((z) => z.trim() !== '') || '';
    const zaehle = (c) => { let n = 0; let q = false; for (const x of erste) { if (x === '"') q = !q; else if (!q && x === c) n++; } return n; };
    const kandidaten = [';', '\t', ','].map((c) => [c, zaehle(c)]).sort((a, b) => b[1] - a[1]);
    const trenner = kandidaten[0][1] > 0 ? kandidaten[0][0] : ';';
    const zeilen = [];
    let zeile = [];
    let feld = '';
    let q = false;
    for (let i = 0; i < t.length; i++) {
      const c = t[i];
      if (q) {
        if (c === '"') { if (t[i + 1] === '"') { feld += '"'; i++; } else q = false; } else feld += c;
      } else if (c === '"' && feld === '') q = true;
      else if (c === trenner) { zeile.push(feld); feld = ''; }
      else if (c === '\n' || c === '\r') {
        if (c === '\r' && t[i + 1] === '\n') i++;
        zeile.push(feld); feld = '';
        zeilen.push(zeile); zeile = [];
      } else feld += c;
    }
    if (feld !== '' || zeile.length) { zeile.push(feld); zeilen.push(zeile); }
    while (zeilen.length && zeilen[zeilen.length - 1].every((x) => x === '')) zeilen.pop();
    return zeilen;
  }

  /** Macht aus CSV-Zeilen ein neues Blatt; zu große Tabellen werden abgeschnitten (abgeschnitten = true). */
  function blattAusCsv(zeilen) {
    const b = neuesBlatt();
    let abgeschnitten = false;
    const breite = zeilen.reduce((m, z) => Math.max(m, z.length), 0);
    if (zeilen.length > MAX_ZEILEN || breite > MAX_SPALTEN) abgeschnitten = true;
    zeilen.slice(0, MAX_ZEILEN).forEach((zeile, r) => {
      zeile.slice(0, MAX_SPALTEN).forEach((feld, c) => {
        if (feld === '') return;
        // Ein Text, der wie eine Formel aussieht, bleibt Text.
        setze(b, refText(c + 1, r + 1), feld[0] === '=' ? "'" + feld : feld);
      });
    });
    b.sp = Math.min(MAX_SPALTEN, Math.max(STANDARD_SPALTEN, breite));
    b.ze = Math.min(MAX_ZEILEN, Math.max(STANDARD_ZEILEN, zeilen.length));
    return { blatt: b, abgeschnitten };
  }

  function csvFeld(wert, fm) {
    if (wert === null) return '';
    let s;
    if (typeof wert === 'number') {
      s = fm && fm.z === 'datum' ? (datumText(wert) ?? '#ZAHL!')
        : fm && fm.z === 'euro' ? festkomma(wert, 2, false).replace('−', '-')
        : fm && fm.z === 'prozent' ? anzeige(wert, fm).replace(' %', '%').replace('−', '-')
        : fm && fm.z === 'zahl' ? festkomma(wert, 2, false).replace('−', '-')
        : allgemein(wert).replace('−', '-');
    } else {
      s = anzeige(wert);
      // Verhindert, dass Excel einen Text beim Öffnen als Formel ausführt.
      if (typeof wert === 'string' && /^[=+\-@\t\r]/.test(s)) s = "'" + s;
    }
    return /[;"\r\n]/.test(s) ? '"' + s.replace(/"/g, '""') + '"' : s;
  }

  /** Der benutzte Bereich des Blatts als CSV (Trennzeichen „;“, Zeilenende CRLF), mit den berechneten Werten. */
  function blattZuCsv(blatt) {
    let maxS = 0;
    let maxZ = 0;
    for (const ref of Object.keys(blatt.z)) { const b = bezug(ref); if (b) { maxS = Math.max(maxS, b.s); maxZ = Math.max(maxZ, b.z); } }
    const r = rechner(blatt);
    const zeilen = [];
    for (let z = 1; z <= maxZ; z++) {
      const felder = [];
      for (let s = 1; s <= maxS; s++) { const ref = refText(s, z); felder.push(csvFeld(r.wert(ref), blatt.f[ref])); }
      zeilen.push(felder.join(';'));
    }
    return zeilen.join('\r\n') + (zeilen.length ? '\r\n' : '');
  }

  return {
    MAX_SPALTEN, MAX_ZEILEN, STANDARD_SPALTEN, STANDARD_ZEILEN, Fehler,
    spaltenName, spaltenNr, bezug, refText, parseEingabe, anzeige, datumText,
    parsen, rechner, neuesBlatt, blattAusJson, blattZuJson, kopie, setze,
    umschreiben, verschiebeFormel, zeileEinfuegen, zeileLoeschen, spalteEinfuegen, spalteLoeschen,
    csvLesen, blattAusCsv, blattZuCsv,
  };
});
