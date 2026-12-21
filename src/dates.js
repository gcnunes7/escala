'use strict';

// Datas de escala são datas de calendário (AAAA-MM-DD), sem hora.
// O fuso só importa para saber "hoje" e para carimbar horários de histórico/auditoria.

const WEEKDAYS = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];

function pad(n, size = 2) {
  return String(n).padStart(size, '0');
}

function isRealDate(y, m, d) {
  if (y < 1900 || y > 2200 || m < 1 || m > 12 || d < 1) return false;
  const dt = new Date(Date.UTC(y, m - 1, d));
  return dt.getUTCFullYear() === y && dt.getUTCMonth() === m - 1 && dt.getUTCDate() === d;
}

function toIso(y, m, d) {
  return `${pad(y, 4)}-${pad(m)}-${pad(d)}`;
}

function zonedParts(date, timeZone) {
  const fmt = new Intl.DateTimeFormat('en-US', {
    timeZone,
    hourCycle: 'h23',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  });
  const out = {};
  for (const p of fmt.formatToParts(date)) {
    if (p.type !== 'literal') out[p.type] = parseInt(p.value, 10);
  }
  return out;
}

function todayIso(now, timeZone) {
  const p = zonedParts(now, timeZone);
  return toIso(p.year, p.month, p.day);
}

/** Carimbo ISO com o deslocamento do fuso, ex.: 2026-12-21T14:30:00-03:00 */
function isoWithOffset(now, timeZone) {
  const p = zonedParts(now, timeZone);
  const asUtc = Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second);
  const offsetMin = Math.round((asUtc - Math.floor(now.getTime() / 1000) * 1000) / 60000);
  const sign = offsetMin >= 0 ? '+' : '-';
  const abs = Math.abs(offsetMin);
  return `${toIso(p.year, p.month, p.day)}T${pad(p.hour)}:${pad(p.minute)}:${pad(p.second)}${sign}${pad(Math.floor(abs / 60))}:${pad(abs % 60)}`;
}

/**
 * Aceita DD/MM/AAAA ou DD/MM (ano atual).
 * Retorna { ok: true, date: 'AAAA-MM-DD', assumedYear: bool } ou { ok: false }.
 */
function parseDate(text, now, timeZone) {
  const raw = String(text || '').trim();
  // DD/MM/AAAA, DD/MM, ou só dígitos (DDMMAAAA / DDMM), como sai do teclado numérico.
  const m = raw.match(/^(\d{1,2})[/.-](\d{1,2})(?:[/.-](\d{4}))?$/)
    || raw.match(/^(\d{2})(\d{2})(\d{4})?$/);
  if (!m) return { ok: false };
  const d = parseInt(m[1], 10);
  const mo = parseInt(m[2], 10);
  const assumedYear = !m[3];
  const y = assumedYear ? zonedParts(now, timeZone).year : parseInt(m[3], 10);
  if (!isRealDate(y, mo, d)) return { ok: false };
  return { ok: true, date: toIso(y, mo, d), assumedYear };
}

/** Aceita MM/AAAA. Retorna { ok, start, end }. */
function parseMonth(text) {
  const raw = String(text || '').trim();
  const m = raw.match(/^(\d{1,2})[/.-](\d{4})$/) || raw.match(/^(\d{2})(\d{4})$/);
  if (!m) return { ok: false };
  const mo = parseInt(m[1], 10);
  const y = parseInt(m[2], 10);
  if (!isRealDate(y, mo, 1)) return { ok: false };
  const last = new Date(Date.UTC(y, mo, 0)).getUTCDate();
  return { ok: true, start: toIso(y, mo, 1), end: toIso(y, mo, last) };
}

function splitIso(iso) {
  const [y, m, d] = iso.split('-').map((x) => parseInt(x, 10));
  return { y, m, d };
}

function formatBr(iso) {
  const { y, m, d } = splitIso(iso);
  return `${pad(d)}/${pad(m)}/${pad(y, 4)}`;
}

function weekday(iso) {
  const { y, m, d } = splitIso(iso);
  return WEEKDAYS[new Date(Date.UTC(y, m - 1, d)).getUTCDay()];
}

function addDays(iso, days) {
  const { y, m, d } = splitIso(iso);
  const dt = new Date(Date.UTC(y, m - 1, d + days));
  return toIso(dt.getUTCFullYear(), dt.getUTCMonth() + 1, dt.getUTCDate());
}

function daysBetween(a, b) {
  const pa = splitIso(a);
  const pb = splitIso(b);
  return Math.round((Date.UTC(pb.y, pb.m - 1, pb.d) - Date.UTC(pa.y, pa.m - 1, pa.d)) / 86400000);
}

/** "2026-12-21T14:30:00-03:00" -> "2026-12-21 14:30" */
function shortStamp(isoStamp) {
  return String(isoStamp).slice(0, 16).replace('T', ' ');
}

module.exports = {
  WEEKDAYS,
  parseDate,
  parseMonth,
  formatBr,
  weekday,
  addDays,
  daysBetween,
  todayIso,
  isoWithOffset,
  shortStamp,
};
