'use strict';

// Cliente falso do Google Calendar, em memória. Usado nos testes e no modo demonstração
// (npm run demo). Mesma interface de googleCalendar.js.

const { CalendarError, SOURCE } = require('./googleCalendar');

/** Cliente falso do Google Calendar, em memória. `failNext(n)` simula falhas da API. */
function createFakeCalendar() {
  const events = new Map();
  let seq = 0;
  let failures = 0;
  const calls = { insert: 0, update: 0, delete: 0, list: 0 };

  function maybeFail() {
    if (failures > 0) {
      failures -= 1;
      throw new CalendarError('Falha simulada do Google.');
    }
  }

  const clone = (x) => JSON.parse(JSON.stringify(x));

  return {
    events,
    calls,
    failNext(n = 1) { failures = n; },
    /** Insere um evento "cru", como se fosse criado manualmente no Google. */
    seed(ev) {
      seq += 1;
      const id = `seed${seq}`;
      events.set(id, { id, ...clone(ev) });
      return id;
    },
    async listEvents({ from, to }) {
      calls.list += 1;
      maybeFail();
      return [...events.values()]
        .filter((e) => {
          const p = e.extendedProperties && e.extendedProperties.private;
          return p && p.source === SOURCE && e.start.date >= from && e.start.date <= to;
        })
        .map(clone);
    },
    async insertEvent(resource) {
      calls.insert += 1;
      maybeFail();
      seq += 1;
      const ev = { id: `g${seq}`, ...clone(resource) };
      events.set(ev.id, ev);
      return clone(ev);
    },
    async updateEvent(id, resource) {
      calls.update += 1;
      maybeFail();
      if (!events.has(id)) throw new CalendarError('não encontrado');
      const ev = { id, ...clone(resource) };
      events.set(id, ev);
      return clone(ev);
    },
    async deleteEvent(id) {
      calls.delete += 1;
      maybeFail();
      events.delete(id);
    },
  };
}

module.exports = { createFakeCalendar };
