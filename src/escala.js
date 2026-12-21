'use strict';

// Regras das escalas: formato do evento na agenda, bloco [ESCALA_DATA], histórico
// append-only, detecção de conflito, trava por data + evento e auditoria.

const { SOURCE } = require('./googleCalendar');
const { addDays, isoWithOffset, shortStamp } = require('./dates');
const { normalize, joinNames } = require('./text');

const BLOCK_START = '[ESCALA_DATA]';
const BLOCK_END = '[/ESCALA_DATA]';

class ConflictError extends Error {
  constructor(current) {
    super('A escala mudou enquanto você respondia.');
    this.name = 'ConflictError';
    this.current = current; // evento atual (ou null se não existe mais)
  }
}

class AuditError extends Error {
  constructor(cause) {
    super('Não foi possível registrar a auditoria.');
    this.name = 'AuditError';
    this.cause = cause;
  }
}

class BrokenEventError extends Error {
  constructor() {
    super('Esta escala não pode ser alterada pelo Win.Calend.');
    this.name = 'BrokenEventError';
  }
}

function sameNames(a, b) {
  if (a.length !== b.length) return false;
  const na = a.map(normalize).sort();
  const nb = b.map(normalize).sort();
  return na.every((x, i) => x === nb[i]);
}

function includesName(list, name) {
  const n = normalize(name);
  return list.some((x) => normalize(x) === n);
}

function historyLine(h) {
  const when = shortStamp(h.at);
  const who = h.byName || h.by;
  const obs = h.observation ? ` Observação: ${h.observation}` : '';
  switch (h.action) {
    case 'CREATE':
      return `- ${when} — inserido por ${who}: ${h.after.join(', ')}.${obs}`;
    case 'ADD':
      return `- ${when} — adição por ${who}: de ${h.before.join(', ')} para ${h.after.join(', ')}.${obs}`;
    case 'REPLACE':
      return `- ${when} — troca por ${who}: de ${h.before.join(', ')} para ${h.after.join(', ')}. Motivo: ${h.reason}.${obs}`;
    case 'REMOVE':
      return `- ${when} — remoção por ${who}: de ${h.before.join(', ')} para ${h.after.join(', ')}. Motivo: ${h.reason}.`;
    default:
      return `- ${when} — ${h.action} por ${who}.`;
  }
}

function renderDescription(data) {
  const lines = [
    'Escala gerenciada pelo Win.Calend.',
    `Evento: ${data.eventName} (${data.eventType})`,
    `Responsável(is): ${data.assignees.join(', ')}`,
  ];
  if (data.observations.length) lines.push(`Observações: ${data.observations.join(' / ')}`);
  lines.push('', 'Histórico de alterações:');
  for (const h of data.history) lines.push(historyLine(h));
  lines.push('', BLOCK_START, JSON.stringify(data), BLOCK_END);
  return lines.join('\n');
}

function decodeHtml(text) {
  return text
    .replace(/<br\s*\/?>/gi, '\n')
    .replace(/<[^>]+>/g, '')
    .replace(/&quot;/g, '"')
    .replace(/&#39;/g, "'")
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&nbsp;/g, ' ')
    .replace(/&amp;/g, '&');
}

/** Lê o bloco [ESCALA_DATA]. Retorna o objeto ou null se ausente/ilegível. */
function parseBlock(description) {
  if (!description) return null;
  const tryParse = (text) => {
    const start = text.indexOf(BLOCK_START);
    const end = text.indexOf(BLOCK_END, start + 1);
    if (start < 0 || end < 0) return null;
    try {
      const data = JSON.parse(text.slice(start + BLOCK_START.length, end).trim());
      const ok = data && typeof data === 'object'
        && typeof data.catalogEventId === 'string'
        && typeof data.eventName === 'string'
        && Array.isArray(data.assignees)
        && Array.isArray(data.observations)
        && Array.isArray(data.history);
      return ok ? data : null;
    } catch {
      return null;
    }
  };
  return tryParse(description) || tryParse(decodeHtml(description));
}

/** Converte o evento do Google no formato interno. */
function parseEvent(ev) {
  const priv = (ev.extendedProperties && ev.extendedProperties.private) || {};
  if (priv.source !== SOURCE) return null;
  const data = parseBlock(ev.description);
  return {
    googleEventId: ev.id,
    date: ev.start && ev.start.date,
    summary: ev.summary || '',
    catalogEventId: data ? data.catalogEventId : priv.catalogEventId || null,
    broken: !data,
    data,
  };
}

function buildResource(date, data) {
  return {
    summary: `${data.eventName} — ${data.assignees.join(', ')}`,
    description: renderDescription(data),
    start: { date },
    end: { date: addDays(date, 1) },
    transparency: 'transparent',
    extendedProperties: {
      private: {
        source: SOURCE,
        catalogEventId: data.catalogEventId,
        eventType: data.eventType,
      },
    },
  };
}

function createEscalaService({ calendar, audit, timezone, now = () => new Date() }) {
  const locks = new Map();

  /** Trava em memória por data + evento do catálogo. */
  async function withLock(key, fn) {
    const prev = locks.get(key) || Promise.resolve();
    let release;
    const mine = new Promise((r) => { release = r; });
    const chain = prev.then(() => mine);
    locks.set(key, chain);
    await prev;
    try {
      return await fn();
    } finally {
      release();
      if (locks.get(key) === chain) locks.delete(key);
    }
  }

  async function listRange(from, to) {
    const events = await calendar.listEvents({ from, to });
    return events.map(parseEvent).filter(Boolean);
  }

  function sortEntries(list) {
    return list.sort((a, b) => (a.date === b.date
      ? entryName(a).localeCompare(entryName(b), 'pt-BR')
      : a.date.localeCompare(b.date)));
  }

  function entryName(e) {
    return e.data ? e.data.eventName : e.summary;
  }

  async function listDay(date) {
    return sortEntries(await listRange(date, date));
  }

  async function findExisting(date, catalogEventId) {
    const day = await listRange(date, date);
    return day.find((e) => e.catalogEventId === catalogEventId) || null;
  }

  function stamp() {
    return isoWithOffset(now(), timezone);
  }

  function writeAudit(entry) {
    try {
      audit.log(entry);
    } catch (err) {
      throw new AuditError(err);
    }
  }

  function auditBase(user, date, data, googleEventId) {
    return {
      userId: user.id,
      username: user.username,
      date,
      catalogEventId: data.catalogEventId,
      eventName: data.eventName,
      googleEventId,
    };
  }

  /** Nova escala sem conflito. */
  async function create({ date, catalogEvent, name, observation, user }) {
    return withLock(`${date}|${catalogEvent.id}`, async () => {
      const existing = await findExisting(date, catalogEvent.id);
      if (existing) throw new ConflictError(existing);
      const data = {
        version: 1,
        catalogEventId: catalogEvent.id,
        eventName: catalogEvent.name,
        eventType: catalogEvent.type,
        assignees: [name],
        observations: observation ? [observation] : [],
        history: [{
          at: stamp(), action: 'CREATE', by: user.username, byName: user.displayName, after: [name],
          ...(observation ? { observation } : {}),
        }],
      };
      const created = await calendar.insertEvent(buildResource(date, data));
      writeAudit({
        ...auditBase(user, date, data, created.id),
        action: 'CREATE_EVENT', before: [], after: [name], observation: observation || null,
      });
      return { googleEventId: created.id, before: [], after: [name], data };
    });
  }

  /** Relê o evento e garante que ninguém mexeu nele desde que o usuário viu. */
  async function loadExpected(date, catalogEventId, expected) {
    const current = await findExisting(date, catalogEventId);
    if (!current) throw new ConflictError(null);
    if (current.broken) throw new BrokenEventError();
    if (!sameNames(current.data.assignees, expected)) throw new ConflictError(current);
    return current;
  }

  function nextData(current, assignees, entry, observation) {
    const data = JSON.parse(JSON.stringify(current.data));
    data.assignees = assignees;
    if (observation) data.observations.push(observation);
    data.history.push(entry); // histórico só cresce
    return data;
  }

  /** Adiciona pessoa/time a uma escala existente. */
  async function add({ date, catalogEventId, expected, name, observation, user }) {
    return withLock(`${date}|${catalogEventId}`, async () => {
      const current = await loadExpected(date, catalogEventId, expected);
      const before = current.data.assignees.slice();
      if (includesName(before, name)) throw new ConflictError(current);
      const after = [...before, name];
      const data = nextData(current, after, {
        at: stamp(), action: 'ADD', by: user.username, byName: user.displayName, before, after,
        ...(observation ? { observation } : {}),
      }, observation);
      await calendar.updateEvent(current.googleEventId, buildResource(date, data));
      writeAudit({
        ...auditBase(user, date, data, current.googleEventId),
        action: 'ADD_ASSIGNEE', before, after, observation: observation || null,
      });
      return { googleEventId: current.googleEventId, before, after, data };
    });
  }

  /** Troca: remove `out` e coloca `name` no lugar. Motivo obrigatório. */
  async function replace({ date, catalogEventId, expected, out, name, reason, observation, user }) {
    if (!reason) throw new Error('Motivo obrigatório na troca.');
    return withLock(`${date}|${catalogEventId}`, async () => {
      const current = await loadExpected(date, catalogEventId, expected);
      const before = current.data.assignees.slice();
      const outN = out.map(normalize);
      const after = [];
      let inserted = false;
      for (const person of before) {
        if (outN.includes(normalize(person))) {
          if (!inserted) { after.push(name); inserted = true; }
        } else if (normalize(person) !== normalize(name)) {
          after.push(person);
        }
      }
      if (!inserted) after.push(name);
      const data = nextData(current, after, {
        at: stamp(), action: 'REPLACE', by: user.username, byName: user.displayName, before, after, reason,
        ...(observation ? { observation } : {}),
      }, observation);
      await calendar.updateEvent(current.googleEventId, buildResource(date, data));
      writeAudit({
        ...auditBase(user, date, data, current.googleEventId),
        action: 'REPLACE_ASSIGNEE', before, after, reason, observation: observation || null,
      });
      return { googleEventId: current.googleEventId, before, after, data };
    });
  }

  /** Remove uma pessoa/time de uma escala com mais de um responsável. */
  async function removeAssignee({ date, catalogEventId, expected, name, reason, user }) {
    if (!reason) throw new Error('Motivo obrigatório na exclusão.');
    return withLock(`${date}|${catalogEventId}`, async () => {
      const current = await loadExpected(date, catalogEventId, expected);
      const before = current.data.assignees.slice();
      const after = before.filter((p) => normalize(p) !== normalize(name));
      if (after.length === before.length || after.length === 0) throw new ConflictError(current);
      const data = nextData(current, after, {
        at: stamp(), action: 'REMOVE', by: user.username, byName: user.displayName, before, after, reason,
      });
      await calendar.updateEvent(current.googleEventId, buildResource(date, data));
      writeAudit({
        ...auditBase(user, date, data, current.googleEventId),
        action: 'REMOVE_ASSIGNEE', before, after, reason,
      });
      return { googleEventId: current.googleEventId, before, after, data };
    });
  }

  /** Exclui a escala inteira. A auditoria guarda a foto completa do que foi removido. */
  async function deleteEscala({ date, catalogEventId, expected, reason, user }) {
    if (!reason) throw new Error('Motivo obrigatório na exclusão.');
    return withLock(`${date}|${catalogEventId}`, async () => {
      const current = await loadExpected(date, catalogEventId, expected);
      const before = current.data.assignees.slice();
      await calendar.deleteEvent(current.googleEventId);
      writeAudit({
        ...auditBase(user, date, current.data, current.googleEventId),
        action: 'DELETE_EVENT', before, after: [], reason,
        extra: { snapshot: { summary: current.summary, data: current.data } },
      });
      return { googleEventId: current.googleEventId, before, after: [], data: current.data };
    });
  }

  return {
    listRange: async (from, to) => sortEntries(await listRange(from, to)),
    listDay,
    findExisting,
    create,
    add,
    replace,
    removeAssignee,
    deleteEscala,
  };
}

module.exports = {
  createEscalaService,
  parseEvent,
  parseBlock,
  renderDescription,
  buildResource,
  includesName,
  ConflictError,
  AuditError,
  BrokenEventError,
};
