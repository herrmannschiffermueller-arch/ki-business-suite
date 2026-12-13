// Benutzer bearbeiten: Für Administratoren gilt die App-Auswahl nicht (Hinweis zeigen, Häkchen ausgrauen).
// Apps, die andere voraussetzen (Agile Projekte → Projekte, Projektcontrolling → Projekte und Rechnungen), werden mit ihnen ab- bzw. angehakt.
(function () {
  const rolle = document.querySelector('[data-rolle]');
  const feld = document.querySelector('[data-apps]');
  if (!rolle || !feld) return;
  const hinweis = feld.querySelector('[data-hinweis-admin]');
  const kaesten = Array.from(feld.querySelectorAll('input[name="apps[]"]'));
  function rolleZeigen() {
    const admin = rolle.value === 'admin';
    if (hinweis) hinweis.hidden = !admin;
    feld.classList.toggle('opacity-60', admin);
  }
  feld.addEventListener('change', (ev) => {
    const k = ev.target;
    if (!(k instanceof HTMLInputElement) || k.name !== 'apps[]') return;
    const braucht = (x) => (x.dataset.braucht || '').split(' ').filter(Boolean);
    if (k.checked) {
      kaesten.filter((x) => braucht(k).includes(x.value)).forEach((x) => { x.checked = true; });
    } else {
      kaesten.filter((x) => braucht(x).includes(k.value)).forEach((x) => { x.checked = false; });
    }
  });
  rolle.addEventListener('change', rolleZeigen);
  rolleZeigen();
})();
