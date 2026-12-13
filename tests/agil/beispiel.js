/* PM-Agile – Beispielprojekt für das Hands-on: Backlog gefüllt, Sprint 1 abgeschlossen, Sprint 2 wird geplant. */
(function (root, fabrik) {
  if (typeof module === 'object' && module.exports) module.exports = fabrik(require('../../assets/js/agil/modell.js'));
  else root.PMA = Object.assign(root.PMA || {}, { beispiel: fabrik(root.PMA.modell) });
})(typeof self !== 'undefined' ? self : this, function (M) {
  'use strict';

  function beispielProjekt() {
    const z = M.projektAnlegen({ beispielTeam: true,
      name: 'Kundenportal „Auftrags-Lotse“',
      vision: 'Kunden verfolgen ihre Aufträge selbst, rund um die Uhr, ohne beim Service anzurufen.',
      ziel: 'Das Portal ist bis Quartalsende für die ersten 200 Pilotkunden freigeschaltet und senkt die Statusanrufe um ein Drittel.',
      sprintDauer: 10,
    });
    const pid = (name) => z.personen.find((p) => p.name.startsWith(name)).id;

    const e1 = M.epicSpeichern(z, { titel: 'Anmeldung & Konto', beschreibung: 'Kunden registrieren sich sicher und verwalten ihre Daten.' }).id;
    const e2 = M.epicSpeichern(z, { titel: 'Auftragsübersicht', beschreibung: 'Alle Aufträge mit Status auf einen Blick.' }).id;
    const e3 = M.epicSpeichern(z, { titel: 'Benachrichtigungen', beschreibung: 'Kunden werden bei Änderungen aktiv informiert.' }).id;

    const neu = (epicId, titel, alsEin, moechte, damit, akzeptanz, punkte) =>
      M.storySpeichern(z, { epicId, titel, alsEin, moechte, damit, akzeptanz, punkte }).id;

    /* Sprint 1: abgeschlossen (Velocity 16). */
    const s1 = neu(e1, 'Registrierung per E-Mail', 'Neukunde', 'mich mit E-Mail und Passwort registrieren', 'das Portal nutzen zu können',
      ['Bestätigungsmail wird versendet', 'Passwort mit mindestens 10 Zeichen'], 5);
    const s2 = neu(e1, 'Anmeldung und Passwort zurücksetzen', 'registrierter Kunde', 'mich anmelden und mein Passwort zurücksetzen', 'auch nach Vergessen wieder Zugriff zu haben',
      ['Anmeldung nach drei Fehlversuchen kurz gesperrt', 'Link zum Zurücksetzen gilt 1 Stunde'], 3);
    const s3 = neu(e2, 'Liste meiner Aufträge', 'Kunde', 'eine Liste meiner Aufträge sehen', 'den Überblick zu behalten',
      ['Sortierung nach Datum', 'Aufträge der letzten 12 Monate sichtbar'], 8);

    z.stories.forEach((s) => { s.status = 'fertig'; });
    const sp1 = M.sprintAnlegen(z, { start: '2026-09-07' }).id;
    const sprint1 = M.sprint(z, sp1);
    Object.assign(sprint1, {
      ziel: 'Kunden können sich registrieren, anmelden und ihre Aufträge ansehen.',
      status: 'abgeschlossen', tag: 10, zusage: 16, velocity: 16,
    });
    [s1, s2, s3].forEach((id, i) => {
      const s = M.story(z, id);
      s.sprintId = sp1;
      s.fertigTag = [4, 6, 9][i];
    });
    sprint1.events = { refinement: true, planning: true, review: true, retro: true };
    sprint1.review.feedback.push({ id: M.neueId(z, 'f'), von: pid('Dr.'), text: 'Die Auftragsliste braucht eine Suche nach Auftragsnummer.', uebernommen: false });
    sprint1.retro.gut.push({ id: M.neueId(z, 'r'), text: 'Das Daily blieb bei 15 Minuten.' });
    sprint1.retro.besser.push({ id: M.neueId(z, 'r'), text: 'Stories waren zu spät geschätzt.' });
    sprint1.retro.massnahmen.push({ id: M.neueId(z, 'r'), text: 'Jeden Mittwoch 45 Minuten Backlog Refinement', personId: pid('Anna'), erledigt: true });
    sprint1.hindernisse.push({ id: M.neueId(z, 'h'), text: 'Testserver war zwei Tage nicht erreichbar.', personId: pid('Tim'), tag: 3, geloest: true });

    /* Product Backlog: teils bereit, teils noch grob. */
    neu(e2, 'Suche nach Auftragsnummer', 'Kunde', 'meine Aufträge nach Auftragsnummer suchen', 'schnell den richtigen Auftrag zu finden',
      ['Treffer erscheinen beim Tippen', 'Kein Treffer zeigt einen klaren Hinweis'], 3);
    neu(e2, 'Auftragsdetails mit Statusverlauf', 'Kunde', 'zu einem Auftrag den Statusverlauf sehen', 'zu wissen, wann meine Ware ankommt',
      ['Alle Statuswechsel mit Datum', 'Voraussichtliches Lieferdatum sichtbar'], 5);
    neu(e3, 'E-Mail bei Statusänderung', 'Kunde', 'bei jeder Statusänderung eine E-Mail erhalten', 'nicht selbst nachsehen zu müssen',
      ['Mail enthält Auftragsnummer und neuen Status', 'Versand höchstens 5 Minuten nach der Änderung'], 8);
    neu(e1, 'Profildaten ändern', 'Kunde', 'meine Adresse und Telefonnummer ändern', 'dass Lieferungen richtig ankommen',
      ['Änderungen werden nach Bestätigung gespeichert'], 2);
    neu(e3, 'Benachrichtigungen ein- und ausschalten', 'Kunde', 'festlegen, worüber ich informiert werde', 'nicht mit Mails überhäuft zu werden',
      [], null);
    neu(e2, 'Rechnungen als PDF herunterladen', 'Kunde', 'meine Rechnungen als PDF laden', 'sie ohne Nachfrage zu verbuchen',
      ['Rechnung enthält die Auftragsnummer'], 13);
    neu(e3, 'Push-Nachrichten auf dem Smartphone', 'Kunde', 'Push-Nachrichten erhalten', 'sofort informiert zu sein',
      [], 21);
    neu(e1, 'Anmeldung mit Zwei-Faktor-Code', 'Kunde', 'mich zusätzlich mit einem Code bestätigen', 'mein Konto besser zu schützen',
      [], null);

    return z;
  }

  /* Nexus-Beispiel: drei Teams, ein Product Backlog, Sprint 1 abgeschlossen, Abhängigkeiten zwischen den Teams. */
  function beispielNexus() {
    const z = M.projektAnlegen({ beispielTeam: true,
      name: 'Kundenportal „Auftrags-Lotse“ (Nexus)',
      vision: 'Kunden verfolgen ihre Aufträge selbst, rund um die Uhr, ohne beim Service anzurufen.',
      ziel: 'Das Portal ist bis Quartalsende für die ersten 200 Pilotkunden freigeschaltet und senkt die Statusanrufe um ein Drittel.',
      sprintDauer: 10,
      framework: 'nexus',
    });
    const [alpha, beta, gamma] = z.teams.map((x) => x.id);
    const pid = (name) => z.personen.find((p) => p.name.startsWith(name)).id;

    const e1 = M.epicSpeichern(z, { titel: 'Anmeldung & Konto', beschreibung: 'Kunden registrieren sich sicher und verwalten ihre Daten.' }).id;
    const e2 = M.epicSpeichern(z, { titel: 'Auftragsübersicht', beschreibung: 'Alle Aufträge mit Status auf einen Blick.' }).id;
    const e3 = M.epicSpeichern(z, { titel: 'Benachrichtigungen', beschreibung: 'Kunden werden bei Änderungen aktiv informiert.' }).id;

    const neu = (epicId, teamId, titel, alsEin, moechte, damit, akzeptanz, punkte) => {
      const id = M.storySpeichern(z, { epicId, titel, alsEin, moechte, damit, akzeptanz, punkte }).id;
      if (teamId) M.story(z, id).teamId = teamId;
      return id;
    };

    /* Sprint 1: abgeschlossen (Velocity 21, je Team 8, 8 und 5). */
    const s1 = neu(e1, alpha, 'Registrierung per E-Mail', 'Neukunde', 'mich mit E-Mail und Passwort registrieren', 'das Portal nutzen zu können',
      ['Bestätigungsmail wird versendet', 'Passwort mit mindestens 10 Zeichen'], 5);
    const s2 = neu(e1, alpha, 'Anmeldung und Passwort zurücksetzen', 'registrierter Kunde', 'mich anmelden und mein Passwort zurücksetzen', 'auch nach Vergessen wieder Zugriff zu haben',
      ['Anmeldung nach drei Fehlversuchen kurz gesperrt', 'Link zum Zurücksetzen gilt 1 Stunde'], 3);
    const s3 = neu(e2, beta, 'Liste meiner Aufträge', 'Kunde', 'eine Liste meiner Aufträge sehen', 'den Überblick zu behalten',
      ['Sortierung nach Datum', 'Aufträge der letzten 12 Monate sichtbar'], 8);
    const s4 = neu(e3, gamma, 'Mail-Versand als Grundbaustein', 'Betreiber', 'einen zentralen Dienst für E-Mails', 'später Benachrichtigungen versenden zu können',
      ['Vorlagen sind konfigurierbar', 'Versandfehler werden protokolliert'], 5);
    M.abhaengigkeitSetzen(z, s3, s2);

    z.stories.forEach((s) => { s.status = 'fertig'; });
    const sp1 = M.sprintAnlegen(z, { start: '2026-09-07' }).id;
    const sprint1 = M.sprint(z, sp1);
    Object.assign(sprint1, {
      ziel: 'Kunden können sich registrieren, anmelden und ihre Aufträge ansehen. Der Mail-Dienst steht bereit.',
      status: 'abgeschlossen', tag: 10, zusage: 21, velocity: 21,
      teamVelocity: { [alpha]: 8, [beta]: 8, [gamma]: 5 },
    });
    [s1, s2, s3, s4].forEach((id, i) => {
      const s = M.story(z, id);
      s.sprintId = sp1;
      s.fertigTag = [4, 6, 9, 8][i];
    });
    sprint1.events = { refinement: true, planning: true, review: true, retro: true };
    sprint1.integration.push(
      { id: M.neueId(z, 'i'), tag: 5, ok: false, text: 'Anmeldung von Alpha und Auftragsliste von Beta passen nicht zusammen (Sitzungsdaten).' },
      { id: M.neueId(z, 'i'), tag: 7, ok: true, text: 'Schnittstelle zur Sitzung abgestimmt, Build grün.' },
      { id: M.neueId(z, 'i'), tag: 10, ok: true, text: 'Alle Teams integriert, Abnahmetests bestanden.' },
    );
    sprint1.review.feedback.push({ id: M.neueId(z, 'f'), von: pid('Dr.'), text: 'Die Auftragsliste braucht eine Suche nach Auftragsnummer.', uebernommen: false });
    sprint1.retro.gut.push({ id: M.neueId(z, 'r'), text: 'Das Nexus Daily Scrum hat die Schnittstellenprobleme früh sichtbar gemacht.' });
    sprint1.retro.besser.push({ id: M.neueId(z, 'r'), text: 'Abhängigkeiten zwischen Alpha und Beta wurden erst am Tag 5 entdeckt.' });
    sprint1.retro.massnahmen.push({ id: M.neueId(z, 'r'), text: 'Cross-Team Refinement jeden Mittwoch, bevor die Teams planen', personId: pid('Anna'), erledigt: true });
    sprint1.teamRetro[beta] = { gut: [{ id: M.neueId(z, 'r'), text: 'Pair Programming mit Team Alpha' }], besser: [], massnahmen: [] };
    sprint1.hindernisse.push({ id: M.neueId(z, 'h'), text: 'Testserver war zwei Tage nicht erreichbar.', personId: pid('Tim'), tag: 3, geloest: true });

    /* Product Backlog: Teams zugeordnet, Abhängigkeiten sichtbar, ein paar Stories noch grob. */
    neu(e2, beta, 'Suche nach Auftragsnummer', 'Kunde', 'meine Aufträge nach Auftragsnummer suchen', 'schnell den richtigen Auftrag zu finden',
      ['Treffer erscheinen beim Tippen', 'Kein Treffer zeigt einen klaren Hinweis'], 3);
    const details = neu(e2, beta, 'Auftragsdetails mit Statusverlauf', 'Kunde', 'zu einem Auftrag den Statusverlauf sehen', 'zu wissen, wann meine Ware ankommt',
      ['Alle Statuswechsel mit Datum', 'Voraussichtliches Lieferdatum sichtbar'], 5);
    const mail = neu(e3, gamma, 'E-Mail bei Statusänderung', 'Kunde', 'bei jeder Statusänderung eine E-Mail erhalten', 'nicht selbst nachsehen zu müssen',
      ['Mail enthält Auftragsnummer und neuen Status', 'Versand höchstens 5 Minuten nach der Änderung'], 8);
    const profil = neu(e1, alpha, 'Profildaten ändern', 'Kunde', 'meine Adresse und Telefonnummer ändern', 'dass Lieferungen richtig ankommen',
      ['Änderungen werden nach Bestätigung gespeichert'], 2);
    const einst = neu(e3, gamma, 'Benachrichtigungen ein- und ausschalten', 'Kunde', 'festlegen, worüber ich informiert werde', 'nicht mit Mails überhäuft zu werden',
      [], null);
    neu(e2, beta, 'Rechnungen als PDF herunterladen', 'Kunde', 'meine Rechnungen als PDF laden', 'sie ohne Nachfrage zu verbuchen',
      ['Rechnung enthält die Auftragsnummer'], 13);
    neu(e3, null, 'Push-Nachrichten auf dem Smartphone', 'Kunde', 'Push-Nachrichten erhalten', 'sofort informiert zu sein',
      [], 21);
    neu(e1, null, 'Anmeldung mit Zwei-Faktor-Code', 'Kunde', 'mich zusätzlich mit einem Code bestätigen', 'mein Konto besser zu schützen',
      [], null);
    M.abhaengigkeitSetzen(z, mail, details); // Gamma braucht Beta
    M.abhaengigkeitSetzen(z, einst, profil); // Gamma braucht Alpha
    return z;
  }

  return { beispielProjekt, beispielNexus };
});
