'use strict';

const { normalize, clean, slugify } = require('./text');
const { isoWithOffset } = require('./dates');

const FILE = 'eventos.json';
const TYPES = ['Regular', 'Anual', 'Novidades'];

/** Catálogo de eventos (data/eventos.json). */
function createCatalog(store, { timezone, now = () => new Date() }) {
  function list() {
    const data = store.readJson(FILE, { events: [] });
    return Array.isArray(data.events) ? data.events : [];
  }

  function get(id) {
    return list().find((e) => e.id === id) || null;
  }

  function findByName(name) {
    const n = normalize(name);
    return list().find((e) => normalize(e.name) === n) || null;
  }

  /** Lista agrupada por tipo, na ordem Regular, Anual, Novidades; grupos vazios somem. */
  function grouped() {
    const all = list();
    return TYPES.map((type) => ({
      type,
      events: all
        .filter((e) => e.type === type)
        .sort((a, b) => a.name.localeCompare(b.name, 'pt-BR')),
    })).filter((g) => g.events.length > 0);
  }

  /** Cria se não existir (nome normalizado). Retorna { event, existed }. */
  function add(name, type, username) {
    if (!TYPES.includes(type)) throw new Error(`Tipo inválido: ${type}`);
    const existing = findByName(name);
    if (existing) return { event: existing, existed: true };
    const all = list();
    const base = `evt_${slugify(name)}`;
    let id = base;
    for (let i = 2; all.some((e) => e.id === id); i += 1) id = `${base}-${i}`;
    const event = {
      id,
      name: clean(name),
      type,
      createdBy: username,
      createdAt: isoWithOffset(now(), timezone),
    };
    store.writeJson(FILE, { events: [...all, event] });
    return { event, existed: false };
  }

  return { list, get, findByName, grouped, add };
}

module.exports = { createCatalog, TYPES };
