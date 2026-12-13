/* Taschenrechner – Rechenlogik (DOM-frei, mit node --test prüfbar). Kein eval: die CSP verbietet es. */
(function (root, fabrik) {
  if (typeof module === 'object' && module.exports) module.exports = fabrik();
  else root.KbsRechner = fabrik();
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  const ZEICHEN = { '+': '+', '-': '−', '*': '×', '/': '÷' };
  const ZIFFERN_MAX = 12;
  const VERLAUF_MAX = 20;
  // Darunter sind alle ganzen Zahlen auf 12 Stellen exakt
  const GRENZE = 1e12;
  const DURCH_NULL = 'Durch 0 teilen geht nicht.';
  const ZU_GROSS = 'Die Zahl ist zu groß.';

  const zahlFormat = new Intl.NumberFormat('de-DE', { maximumSignificantDigits: ZIFFERN_MAX });
  const geldFormat = new Intl.NumberFormat('de-DE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

  /** Auf 12 Stellen runden, damit 0,1 + 0,2 auch 0,3 ergibt. */
  const glatt = (x) => Number(x.toPrecision(ZIFFERN_MAX)) + 0;
  /** Kaufmännisch auf ganze Cent, auch bei negativen Beträgen. */
  const rundCent = (cent) => Math.sign(cent) * Math.round(Number(Math.abs(cent).toPrecision(15))) + 0;
  const format = (x) => zahlFormat.format(x);

  /* Ein Operand ist entweder getippt ({ roh: '12.5' }) oder berechnet ({ wert, text? }, text z. B. „10 %“). */
  const wertVon = (o) => (o.roh !== undefined ? Number(o.roh) : o.wert);
  function textVon(o) {
    if (o.roh === undefined) return o.text || format(o.wert);
    const [ganz, nach] = o.roh.split('.');
    const minus = ganz.startsWith('-') ? '-' : '';
    const gruppiert = ganz.replace('-', '').replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return minus + gruppiert + (nach === undefined ? '' : ',' + nach);
  }

  function neu(gesichert) {
    const z = { teile: [], eingabe: null, fertig: false, fehler: '', letzte: '', mwst: null, speicher: null, verlauf: [] };
    try {
      const d = JSON.parse(gesichert || '{}');
      if (Number.isFinite(d.speicher)) z.speicher = d.speicher;
      if (Array.isArray(d.verlauf)) {
        z.verlauf = d.verlauf.filter((v) => v && typeof v.rechnung === 'string' && Number.isFinite(v.wert)).slice(0, VERLAUF_MAX);
      }
    } catch (e) { /* unbrauchbarer Stand: leer beginnen */ }
    return z;
  }

  const sichern = (z) => JSON.stringify({ speicher: z.speicher, verlauf: z.verlauf });

  function zuruecksetzen(z) {
    Object.assign(z, { teile: [], eingabe: null, fertig: false, fehler: '', letzte: '', mwst: null });
  }

  /** Teile [Operand, Operator, Operand, …] auswerten, Punkt vor Strich. Wirft bei Division durch 0 und Überlauf. */
  function auswerten(teile) {
    const summanden = [wertVon(teile[0])];
    for (let i = 1; i < teile.length; i += 2) {
      const op = teile[i];
      const wert = wertVon(teile[i + 1]);
      const letzter = summanden.length - 1;
      if (op === '*') summanden[letzter] *= wert;
      else if (op === '/') {
        if (wert === 0) throw new Error(DURCH_NULL);
        summanden[letzter] /= wert;
      } else summanden.push(op === '-' ? -wert : wert);
    }
    return pruefen(summanden.reduce((a, b) => a + b, 0));
  }

  function pruefen(x) {
    if (!Number.isFinite(x) || Math.abs(x) >= GRENZE) throw new Error(ZU_GROSS);
    return glatt(x);
  }

  /** Die Teile der Rechnung samt aktueller Eingabe, ohne einen offenen Operator am Ende. */
  const offen = (z) => (z.eingabe !== null ? [...z.teile, z.eingabe] : z.teile.slice(0, -1));
  const alsText = (teile) => teile.map((t) => (typeof t === 'string' ? ZEICHEN[t] : textVon(t))).join(' ');

  /** Der Wert, der gerade angezeigt wird (für Speicher, Vorzeichen und MwSt). */
  function aktuell(z) {
    if (z.eingabe !== null) return wertVon(z.eingabe);
    return z.teile.length ? wertVon(z.teile[z.teile.length - 2]) : 0;
  }

  function merken(z, rechnung, wert) {
    z.verlauf = [{ rechnung, wert }, ...z.verlauf].slice(0, VERLAUF_MAX);
  }

  function ergebnis(z) {
    const teile = offen(z);
    if (z.fertig || teile.length === 0) return;
    const wert = auswerten(teile);
    if (teile.length > 1) merken(z, alsText(teile), wert);
    Object.assign(z, { teile: [], eingabe: { wert }, fertig: true, letzte: alsText(teile) + ' =' });
  }

  function ziffer(z, taste) {
    if (z.fertig) zuruecksetzen(z);
    const roh = z.eingabe && z.eingabe.roh !== undefined ? z.eingabe.roh : '';
    if (taste === ',') {
      if (!roh.includes('.')) z.eingabe = { roh: (roh || '0') + '.' };
      return;
    }
    if (roh.replace(/\D/g, '').length >= ZIFFERN_MAX) return;
    z.eingabe = { roh: /^-?0$/.test(roh) ? roh.slice(0, -1) + taste : roh + taste };
  }

  function operator(z, op) {
    if (z.eingabe !== null) z.teile = [...z.teile, z.eingabe, op];
    else if (z.teile.length) z.teile[z.teile.length - 1] = op;
    else z.teile = [{ wert: 0 }, op];
    Object.assign(z, { eingabe: null, fertig: false, letzte: '' });
  }

  /** Bei + und − bezieht sich der Prozentsatz auf das bisher Gerechnete, sonst ist er ein Hundertstel. */
  function prozent(z) {
    if (z.eingabe === null) return;
    const satz = wertVon(z.eingabe);
    const op = z.teile[z.teile.length - 1];
    const basis = op === '+' || op === '-' ? auswerten(z.teile.slice(0, -1)) : 1;
    z.eingabe = { wert: pruefen(basis * satz / 100), text: textVon(z.eingabe) + ' %' };
    if (z.fertig) Object.assign(z, { fertig: false, letzte: '' });
    if (!z.teile.length) delete z.eingabe.text;
  }

  function vorzeichen(z) {
    if (z.eingabe === null) {
      if (z.teile.length) z.eingabe = { roh: '-0' };
    } else if (z.eingabe.roh !== undefined) {
      z.eingabe = { roh: z.eingabe.roh.startsWith('-') ? z.eingabe.roh.slice(1) : '-' + z.eingabe.roh };
    } else {
      z.eingabe = { wert: -z.eingabe.wert + 0 };
      if (z.fertig) z.letzte = '';
    }
  }

  function zurueck(z) {
    if (z.fertig) { zuruecksetzen(z); return; }
    if (z.eingabe === null) return;
    const roh = z.eingabe.roh !== undefined ? z.eingabe.roh.slice(0, -1) : '';
    z.eingabe = roh === '' || roh === '-' ? null : { roh };
  }

  /** richtung 1: Netto → Brutto, −1: Brutto → Netto. Gerechnet wird in ganzen Cent. */
  function mwst(z, richtung, satz) {
    if (!z.fertig) ergebnis(z);
    const betrag = rundCent(aktuell(z) * 100);
    const netto = richtung > 0 ? betrag : rundCent(betrag * 100 / (100 + satz));
    const brutto = richtung > 0 ? betrag + rundCent(betrag * satz / 100) : betrag;
    const wert = pruefen((richtung > 0 ? brutto : netto) / 100);
    const text = format(betrag / 100) + (richtung > 0 ? ' + ' : ' − ') + satz + ' % MwSt';
    merken(z, text, wert);
    Object.assign(z, { teile: [], eingabe: { wert }, fertig: true, letzte: text + ' =',
      mwst: { satz, netto, mwst: brutto - netto, brutto } });
  }

  function speicher(z, taste) {
    if (taste === 'mc') z.speicher = null;
    else if (taste === 'mr') {
      if (z.speicher === null) return;
      if (z.fertig) zuruecksetzen(z);
      z.eingabe = { wert: z.speicher };
    } else {
      z.speicher = pruefen((z.speicher || 0) + (taste === 'm+' ? 1 : -1) * aktuell(z));
      // Die nächste Ziffer beginnt eine neue Zahl
      if (z.eingabe !== null) z.eingabe = { wert: wertVon(z.eingabe) };
    }
  }

  /**
   * Eine Taste: '0'–'9', ',', '+', '-', '*', '/', '%', '=', 'zurueck', 'loeschen', 'vorzeichen', 'mc', 'mr', 'm+', 'm-',
   * 'mwst+19', 'mwst+7', 'mwst-19', 'mwst-7'. Ändert den Zustand z.
   */
  function druecken(z, taste) {
    const istZiffer = /^[\d,]$/.test(taste);
    if (taste === 'loeschen') { zuruecksetzen(z); return z; }
    if (z.fehler) {
      if (!istZiffer && taste !== 'mc') return z;
      zuruecksetzen(z);
    }
    // Der MwSt-Ausweis gehört nur zum gerade gerechneten Betrag
    if (!['m+', 'm-', 'mc'].includes(taste)) z.mwst = taste.startsWith('mwst') ? z.mwst : null;
    try {
      if (istZiffer) ziffer(z, taste);
      else if (ZEICHEN[taste]) operator(z, taste);
      else if (taste === '=') ergebnis(z);
      else if (taste === '%') prozent(z);
      else if (taste === 'vorzeichen') vorzeichen(z);
      else if (taste === 'zurueck') zurueck(z);
      else if (taste.startsWith('mwst')) mwst(z, taste[4] === '+' ? 1 : -1, Number(taste.slice(5)));
      else speicher(z, taste);
    } catch (e) {
      if (e.message !== DURCH_NULL && e.message !== ZU_GROSS) throw e;
      zuruecksetzen(z);
      z.fehler = e.message;
    }
    return z;
  }

  /** Ergebnis aus dem Verlauf als aktuelle Zahl einsetzen. */
  function uebernehmen(z, index) {
    const v = z.verlauf[index];
    if (!v) return z;
    if (z.fertig || z.fehler) zuruecksetzen(z);
    z.mwst = null;
    z.eingabe = { wert: v.wert };
    return z;
  }

  function anzeige(z) {
    if (z.fehler) return z.fehler;
    if (z.eingabe !== null) return z.eingabe.roh !== undefined ? textVon(z.eingabe) : format(z.eingabe.wert);
    return format(aktuell(z));
  }

  /** Die Zeile über der Zahl: die laufende bzw. abgeschlossene Rechnung. */
  function rechnung(z) {
    if (z.letzte) return z.letzte;
    const teile = z.eingabe && z.eingabe.text ? [...z.teile, z.eingabe] : z.teile;
    return alsText(teile);
  }

  function mwstAusweis(z) {
    if (!z.mwst) return null;
    const geld = (cent) => geldFormat.format(cent / 100);
    return { satz: z.mwst.satz, netto: geld(z.mwst.netto), mwst: geld(z.mwst.mwst), brutto: geld(z.mwst.brutto) };
  }

  return { neu, sichern, druecken, uebernehmen, anzeige, rechnung, mwstAusweis, format };
});
