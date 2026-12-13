// Werbespot auf der Anmeldeseite: Klick auf das Vorschaubild ersetzt es durch den Videoplayer und startet das Video.
// Ohne JavaScript öffnet der Link die Videodatei direkt.
(function () {
  document.querySelectorAll('[data-werbespot]').forEach(function (box) {
    var start = box.querySelector('[data-werbespot-start]');
    if (!start) return;
    start.addEventListener('click', function (ereignis) {
      ereignis.preventDefault();
      var bild = start.querySelector('img');
      var video = document.createElement('video');
      video.className = 'aspect-video w-full rounded-xl bg-[#081133]';
      video.controls = true;
      video.playsInline = true;
      video.preload = 'auto';
      video.src = start.getAttribute('href');
      if (bild) video.poster = bild.getAttribute('src');
      video.setAttribute('aria-label', 'Werbespot der KI Business Suite');
      if (box.dataset.untertitel) {
        var spur = document.createElement('track');
        spur.kind = 'captions';
        spur.srclang = 'de';
        spur.label = 'Deutsch';
        spur.src = box.dataset.untertitel;
        video.appendChild(spur);
      }
      start.replaceWith(video);
      video.focus();
      var wiedergabe = video.play();
      if (wiedergabe && wiedergabe.catch) wiedergabe.catch(function () { /* Browser blockiert: Steuerleiste bleibt zum Starten */ });
    });
  });
})();
