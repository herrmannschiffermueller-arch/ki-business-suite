// App „Kommunikation“: Vorschau und Versand, KI-Entwurf, Adressvorschläge.
(() => {
  const form = document.getElementById('schreiben');
  if (!form) return;
  const dialog = document.getElementById('vorschau');
  const fehlerFeld = form.querySelector('[data-fehler]');
  const sendeFehler = dialog.querySelector('[data-sendefehler]');
  let geaendert = false;
  let gesendet = false;

  const zeige = (feld, text) => {
    feld.textContent = text;
    feld.classList.toggle('hidden', text === '');
  };

  const rufe = async (daten) => {
    let antwort;
    try {
      antwort = await fetch(form.getAttribute('action'), { method: 'POST', body: daten, credentials: 'same-origin' });
    } catch {
      throw new Error('Keine Verbindung zum Server.');
    }
    const text = await antwort.text();
    let json;
    try {
      json = JSON.parse(text);
    } catch {
      throw new Error(antwort.redirected ? 'Du bist nicht mehr angemeldet. Bitte melde dich in einem neuen Tab an.' : text.slice(0, 200) || 'Unerwartete Antwort des Servers.');
    }
    if (json.fehler) throw new Error(json.fehler);
    return json;
  };

  const daten = (aktion, mitDateien) => {
    const d = new FormData(form);
    d.set('aktion', aktion);
    if (!mitDateien) d.delete('dateien[]');
    return d;
  };

  // Knopf während der Anfrage sperren (kein doppelter Versand)
  const beschaeftigt = async (knopf, text, arbeit) => {
    const vorher = knopf.textContent;
    knopf.disabled = true;
    knopf.textContent = text;
    try {
      await arbeit();
    } finally {
      knopf.disabled = false;
      knopf.textContent = vorher;
    }
  };

  form.addEventListener('input', () => { geaendert = true; });
  window.addEventListener('beforeunload', (e) => { if (geaendert) e.preventDefault(); });

  // Versand aus der Vorschau oder direkt; die Fehlermeldung erscheint dort, wo der Nutzer gerade ist
  const senden = async (fehlerZiel) => {
    try {
      const antwort = await rufe(daten('senden', true));
      gesendet = true;
      geaendert = false;
      window.location.assign(antwort.ziel);
    } catch (f) {
      zeige(fehlerZiel, f.message);
    }
  };

  form.addEventListener('submit', (e) => {
    e.preventDefault();
    if (gesendet) return;
    zeige(fehlerFeld, '');
    const direkt = e.submitter?.hasAttribute('data-direkt') ?? false;
    const knoepfe = [...form.querySelectorAll('[type=submit]')];
    const knopf = direkt ? e.submitter : knoepfe[0];
    const andere = knoepfe.filter((k) => k !== knopf);
    andere.forEach((k) => { k.disabled = true; });
    beschaeftigt(knopf, direkt ? 'Wird gesendet …' : 'Einen Moment …', async () => {
      if (direkt) {
        await senden(fehlerFeld);
        return;
      }
      try {
        const v = await rufe(daten('vorschau', false));
        const kopf = dialog.querySelector('[data-kopf]');
        const dateien = [...form.querySelectorAll('input[type=file]')].flatMap((f) => [...f.files].map((d) => d.name));
        form.querySelectorAll('input[name="original_anhaenge[]"]:checked').forEach((h) => dateien.push(h.parentElement.textContent.trim()));
        kopf.replaceChildren();
        for (const [name, wert] of [['Von', v.von], ['An', v.an], ['Kopie', v.cc], ['Betreff', v.betreff], ['Anhänge', dateien.join(', ')]]) {
          if (!wert) continue;
          const dt = document.createElement('dt');
          dt.className = 'text-leise';
          dt.textContent = name;
          const dd = document.createElement('dd');
          dd.className = 'break-all';
          dd.textContent = wert;
          kopf.append(dt, dd);
        }
        zeige(sendeFehler, '');
        dialog.showModal();
        // Erst nach dem Öffnen und immer in einen frischen Rahmen: Im geschlossenen Dialog lädt Chrome den
        // abgeschotteten Rahmen nicht neu, die zweite Vorschau blieb dadurch leer.
        const alt = dialog.querySelector('iframe');
        const rahmen = alt.cloneNode(false);
        rahmen.srcdoc = v.html;
        alt.replaceWith(rahmen);
      } catch (f) {
        zeige(fehlerFeld, f.message);
      }
    }).finally(() => andere.forEach((k) => { k.disabled = false; }));
  });

  // Aus einer Anfrage heraus sind alle Angaben da: die Vorschau im Design der Organisation gleich zeigen
  if (form.hasAttribute('data-vorschau-sofort')) form.requestSubmit(form.querySelector('[type=submit]:not([data-direkt])'));

  dialog.querySelectorAll('[data-zurueck]').forEach((k) => k.addEventListener('click', () => dialog.close()));

  dialog.querySelector('[data-senden]').addEventListener('click', (e) => {
    if (gesendet) return;
    zeige(sendeFehler, '');
    beschaeftigt(e.currentTarget, 'Wird gesendet …', () => senden(sendeFehler));
  });

  form.querySelector('[data-entwurf]')?.addEventListener('click', (e) => {
    zeige(fehlerFeld, '');
    const text = form.querySelector('#k-text');
    beschaeftigt(e.currentTarget, 'Die KI schreibt …', async () => {
      try {
        const antwort = await rufe(daten('entwurf', false));
        text.value = antwort.text;
        text.dispatchEvent(new Event('input', { bubbles: true })); // Zeichenzähler nachführen
        text.focus();
      } catch (f) {
        zeige(fehlerFeld, f.message);
      }
    });
  });

  // Adressvorschläge zum zuletzt getippten Teil eines Empfängerfelds
  form.querySelectorAll('input[data-adressen]').forEach((feld) => {
    const liste = form.querySelector(`[data-vorschlaege="${feld.id}"]`);
    let warte;
    let nummer = 0;
    feld.addEventListener('input', () => {
      clearTimeout(warte);
      const suche = feld.value.split(/[,;]/).pop().trim();
      const meine = ++nummer;
      if (suche.length < 2) {
        liste.replaceChildren();
        return;
      }
      warte = setTimeout(async () => {
        const d = new FormData();
        d.set('csrf', form.querySelector('[name=csrf]').value);
        d.set('konto', form.querySelector('[name=konto]').value);
        d.set('aktion', 'adressen');
        d.set('suche', suche);
        let antwort;
        try {
          antwort = await rufe(d);
        } catch {
          return;
        }
        if (meine !== nummer) return;
        liste.replaceChildren(...antwort.vorschlaege.map((v) => {
          const knopf = document.createElement('button');
          knopf.type = 'button';
          knopf.className = 'btn btn-rand btn-klein';
          knopf.textContent = `${v.name} · ${v.adresse}`;
          knopf.addEventListener('click', () => {
            const teile = feld.value.split(/[,;]/).slice(0, -1).map((t) => t.trim()).filter(Boolean);
            feld.value = [...teile, v.adresse].join(', ') + ', ';
            liste.replaceChildren();
            geaendert = true;
            feld.focus();
          });
          return knopf;
        }));
      }, 250);
    });
  });
})();
