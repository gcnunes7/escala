'use strict';

// Cliente da Google Calendar API v3, isolado para poder ser trocado por um falso nos testes.
// Interface usada pelo restante do sistema:
//   listEvents({ from, to })   -> eventos do Win.Calend com start.date entre from e to (AAAA-MM-DD, inclusivo)
//   insertEvent(resource)      -> evento criado
//   updateEvent(id, resource)  -> evento atualizado
//   deleteEvent(id)            -> void

const { addDays } = require('./dates');

const SOURCE = 'win-calend';

class CalendarError extends Error {
  constructor(message, cause) {
    super(message);
    this.name = 'CalendarError';
    this.cause = cause;
  }
}

function createGoogleCalendarClient({ calendarId, keyFile }) {
  // Carregado só aqui para que os testes não dependam da biblioteca.
  const { google } = require('googleapis');
  const auth = new google.auth.GoogleAuth({
    keyFile,
    scopes: ['https://www.googleapis.com/auth/calendar.events'],
  });
  const api = google.calendar({ version: 'v3', auth });

  async function call(fn) {
    try {
      return await fn();
    } catch (err) {
      throw new CalendarError('O Google Calendar não respondeu como esperado.', err);
    }
  }

  async function listEvents({ from, to }) {
    // Margem de um dia de cada lado e filtro exato por start.date logo abaixo.
    const timeMin = `${addDays(from, -1)}T00:00:00Z`;
    const timeMax = `${addDays(to, 2)}T00:00:00Z`;
    const items = [];
    let pageToken;
    do {
      // eslint-disable-next-line no-await-in-loop
      const res = await call(() => api.events.list({
        calendarId,
        timeMin,
        timeMax,
        singleEvents: true,
        maxResults: 2500,
        privateExtendedProperty: [`source=${SOURCE}`],
        pageToken,
      }));
      items.push(...(res.data.items || []));
      pageToken = res.data.nextPageToken;
    } while (pageToken);
    return items.filter((e) => e.status !== 'cancelled' && e.start && e.start.date
      && e.start.date >= from && e.start.date <= to);
  }

  async function insertEvent(resource) {
    const res = await call(() => api.events.insert({ calendarId, requestBody: resource }));
    return res.data;
  }

  async function updateEvent(id, resource) {
    const res = await call(() => api.events.update({ calendarId, eventId: id, requestBody: resource }));
    return res.data;
  }

  async function deleteEvent(id) {
    await call(() => api.events.delete({ calendarId, eventId: id }));
  }

  return { listEvents, insertEvent, updateEvent, deleteEvent };
}

module.exports = { createGoogleCalendarClient, CalendarError, SOURCE };
