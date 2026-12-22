// Formatierter Text für E-Mail und Geschäftsbrief: Aus jeder <textarea data-formatiert> wird ein Editor mit Formatierleiste
// (Rückgängig, Wiederholen, Fett, Kursiv, Ausrichtung, Absatzart). Die Textarea bleibt als verstecktes Feld erhalten und
// trägt das HTML; der Server bereinigt es erneut (lib/Formattext.php: nur p, h2, blockquote, br, strong, em, align).
(() => {
  const maskiere = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

  /** Klartext (Leerzeile = neuer Absatz, Zeilenumbruch = <br>) als Absätze. */
  const ausText = (text) => String(text).replace(/\r\n?/g, '\n').split(/\n\s*\n/).map((a) => a.trim()).filter(Boolean)
    .map((a) => '<p>' + a.split('\n').map((z) => maskiere(z.trim())).join('<br>') + '</p>').join('');

  const felder = document.querySelectorAll('textarea[data-formatiert]');
  const bauen = (feld) => {
    const form = feld.form;
    const knopf = (aktion, inhalt, name, gedrueckt) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'tab-werkzeug';
      b.dataset.aktion = aktion;
      b.setAttribute('aria-label', name);
      b.title = name;
      if (gedrueckt) b.setAttribute('aria-pressed', 'false');
      b.innerHTML = inhalt;
      b.addEventListener('mousedown', (e) => e.preventDefault()); // Auswahl im Text behalten
      return b;
    };
    const huelle = document.createElement('div');
    huelle.className = 'fe';
    const leiste = document.createElement('div');
    leiste.className = 'fe-leiste';
    leiste.setAttribute('role', 'toolbar');
    leiste.setAttribute('aria-label', 'Textformatierung');
    const auswahl = document.createElement('select');
    auswahl.className = 'select h-9 w-auto py-0 text-sm';
    auswahl.setAttribute('aria-label', 'Absatzart');
    auswahl.innerHTML = '<option value="p">Standard</option><option value="h2">Überschrift</option><option value="blockquote">Zitat</option>';
    leiste.append(
      knopf('undo', '↶', 'Rückgängig (Strg+Z)'), knopf('redo', '↷', 'Wiederholen (Strg+Y)'),
      knopf('bold', '<b>F</b>', 'Fett (Strg+B)', true), knopf('italic', '<i>K</i>', 'Kursiv (Strg+I)', true),
      knopf('justifyLeft', '≡', 'Linksbündig', true), knopf('justifyCenter', '☰', 'Zentriert', true), knopf('justifyRight', '≣', 'Rechtsbündig', true),
      auswahl,
    );
    const editor = document.createElement('div');
    editor.className = 'fe-flaeche';
    editor.contentEditable = 'true';
    editor.setAttribute('role', 'textbox');
    editor.setAttribute('aria-multiline', 'true');
    const label = feld.id ? document.querySelector('label[for="' + feld.id + '"]') : null;
    if (label) {
      label.id ||= feld.id + '-label';
      editor.setAttribute('aria-labelledby', label.id);
      label.addEventListener('click', () => editor.focus());
    }
    if (feld.getAttribute('aria-describedby')) editor.setAttribute('aria-describedby', feld.getAttribute('aria-describedby'));
    editor.style.minHeight = feld.dataset.mindesthoehe || '16rem';
    editor.innerHTML = feld.value;
    huelle.append(leiste, editor);
    feld.after(huelle);
    feld.hidden = true;
    feld.required = false;
    feld.removeAttribute('maxlength');
    feld.dataset.zaehler = 'aus';
    feld.formatLeiste = leiste;
    feld.formatEditor = editor;

    const werte = () => (editor.textContent.trim() === '' && !editor.querySelector('img') ? '' : editor.innerHTML);
    const uebernehmen = () => { feld.value = werte(); };
    const zustand = () => {
      leiste.querySelectorAll('[aria-pressed]').forEach((b) => {
        let an = false;
        try { an = document.queryCommandState(b.dataset.aktion); } catch { /* nicht unterstützt */ }
        b.setAttribute('aria-pressed', String(an));
      });
      let art = '';
      try { art = String(document.queryCommandValue('formatBlock')).toLowerCase().replace(/[<>]/g, ''); } catch { /* nicht unterstützt */ }
      auswahl.value = /^h[1-6]$/.test(art) ? 'h2' : (art === 'blockquote' ? 'blockquote' : 'p');
    };
    const imEditor = () => editor.contains(document.getSelection()?.anchorNode ?? null);
    document.addEventListener('selectionchange', () => { if (imEditor()) zustand(); });

    document.execCommand('defaultParagraphSeparator', false, 'p');
    leiste.addEventListener('click', (e) => {
      const b = e.target.closest('button[data-aktion]');
      if (!b) return;
      editor.focus();
      document.execCommand('styleWithCSS', false, 'false');
      document.execCommand(b.dataset.aktion, false);
      uebernehmen();
      zustand();
      editor.dispatchEvent(new Event('input', { bubbles: true }));
    });
    auswahl.addEventListener('change', () => {
      editor.focus();
      document.execCommand('formatBlock', false, auswahl.value);
      uebernehmen();
      zustand();
      editor.dispatchEvent(new Event('input', { bubbles: true }));
    });
    editor.addEventListener('input', uebernehmen);
    // Eingefügtes immer als reiner Text: keine fremden Schriften, Farben oder Bilder aus Word und Webseiten
    editor.addEventListener('paste', (e) => {
      e.preventDefault();
      const t = e.clipboardData?.getData('text/plain') ?? '';
      if (t) document.execCommand('insertText', false, t.replace(/\r\n?/g, '\n'));
    });
    editor.addEventListener('drop', (e) => e.preventDefault());
    feld.addEventListener('kbs:wert', () => { editor.innerHTML = feld.value; zustand(); });
    form?.addEventListener('formdata', (e) => e.formData.set(feld.name, werte()));
    uebernehmen();
  };
  felder.forEach(bauen);

  window.KbsFormat = {
    ausText,
    /** Klartext (z. B. KI-Entwurf) ins Feld setzen und den Editor nachführen. */
    setzeText(feld, text) {
      feld.value = ausText(text);
      feld.dispatchEvent(new Event('kbs:wert'));
      feld.dispatchEvent(new Event('input', { bubbles: true }));
    },
  };
})();
