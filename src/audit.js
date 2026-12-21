'use strict';

const { isoWithOffset } = require('./dates');

const FILE = 'auditoria.jsonl';

/** Registro de auditoria append-only em data/auditoria.jsonl. */
function createAudit(store, { timezone, now = () => new Date() }) {
  function log(entry) {
    const line = {
      at: isoWithOffset(now(), timezone),
      userId: entry.userId ?? null,
      username: entry.username ?? null,
      action: entry.action,
      date: entry.date ?? null,
      catalogEventId: entry.catalogEventId ?? null,
      eventName: entry.eventName ?? null,
      googleEventId: entry.googleEventId ?? null,
      before: entry.before ?? null,
      after: entry.after ?? null,
      reason: entry.reason ?? null,
      observation: entry.observation ?? null,
    };
    if (entry.extra) Object.assign(line, entry.extra);
    store.appendLine(FILE, line);
    return line;
  }

  function all() {
    return store.readLines(FILE);
  }

  return { log, all };
}

module.exports = { createAudit };
