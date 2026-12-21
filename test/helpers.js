'use strict';

const fs = require('fs');
const os = require('os');
const path = require('path');
const bcrypt = require('bcryptjs');
const { createApp } = require('../src/server');
const { createFakeCalendar } = require('../src/fakeCalendar');

function tmpDir() {
  return fs.mkdtempSync(path.join(os.tmpdir(), 'win-calend-'));
}

function writeUsers(dataDir, users) {
  const list = users.map((u, i) => ({
    id: u.id || `usr_0${i + 1}`,
    username: u.username,
    displayName: u.displayName || u.username,
    passwordHash: bcrypt.hashSync(u.password || 'senha-forte-123', 4),
    role: u.role || 'lider',
    active: u.active !== false,
    createdAt: '2026-12-21T17:00:00-03:00',
  }));
  fs.writeFileSync(path.join(dataDir, 'users.json'), JSON.stringify({ users: list }));
  return list;
}

function testConfig(dataDir, extra = {}) {
  return {
    port: 0,
    sessionSecret: 'segredo-de-teste',
    sessionHours: 8,
    calendarId: 'test',
    keyFile: '',
    timezone: 'America/Sao_Paulo',
    dataDir,
    login: { maxFailures: 5, windowMinutes: 15, blockMinutes: 15 },
    maxQueryDays: 366,
    deleteAdminOnly: false,
    cookieSecure: false,
    ...extra,
  };
}

/** App completo com calendário falso e relógio fixo (21/12/2026 14:30 em São Paulo). */
function setup({ users, now, config } = {}) {
  const dataDir = tmpDir();
  const userList = writeUsers(dataDir, users || [
    { username: 'gabriel', displayName: 'Gabriel', role: 'admin' },
    { username: 'maria', displayName: 'Maria', role: 'lider' },
  ]);
  const calendar = createFakeCalendar();
  const clock = { t: new Date('2026-12-21T17:30:00Z') };
  const built = createApp({
    config: testConfig(dataDir, config),
    calendar,
    now: now || (() => clock.t),
    logger: { error() {} },
  });
  return { ...built, dataDir, calendar, clock, users: userList };
}

/** Sessão de chat direta (sem HTTP), para testar a máquina de estados. */
function chatSession(ctx, username = 'gabriel') {
  const u = ctx.users.find((x) => x.username === username);
  const session = {
    user: { id: u.id, username: u.username, displayName: u.displayName, role: u.role },
  };
  const first = ctx.chatbot.start(session);
  const say = (text) => ctx.chatbot.handle(session, { text });
  const pick = (optionId) => ctx.chatbot.handle(session, { optionId });
  return { session, first, say, pick };
}

/** Acha o id da opção cujo rótulo contém `label`. */
function optionId(res, label) {
  const o = res.options.find((x) => x.label.replace(/^\d+\.\s*/, '') === label)
    || res.options.find((x) => x.label.includes(label));
  if (!o) throw new Error(`Opção "${label}" não encontrada em: ${res.options.map((x) => x.label).join(' | ')}`);
  return o.id;
}

async function choose(chat, res, label) {
  return chat.pick(optionId(res, label));
}

/** Atalho: fluxo completo de nova escala. */
async function novaEscala(ctx, chat, {
  date, event, type = 'Regular', name, observation, conflict, out, reason,
}) {
  let r = await chat.say('cancelar');
  r = await choose(chat, r, 'Nova escala');
  r = await chat.say(date);
  if (r.messages.some((m) => m.startsWith('Ainda não há eventos'))) {
    r = await chat.say(event);
    r = await choose(chat, r, type);
  } else {
    const has = r.options.some((o) => o.label.replace(/^\d+\.\s*/, '') === event);
    if (has) r = await choose(chat, r, event);
    else {
      r = await choose(chat, r, 'Novo evento');
      r = await chat.say(event);
      if (r.options.some((o) => o.id.startsWith('type:'))) r = await choose(chat, r, type);
    }
  }
  if (conflict) {
    r = await choose(chat, r, conflict === 'add' ? 'Adicionar pessoa/time' : 'Trocar pessoa/time');
    if (out) r = await choose(chat, r, out);
  }
  r = await chat.say(name);
  if (reason) r = await chat.say(reason);
  if (observation) {
    r = await choose(chat, r, 'Sim');
    r = await chat.say(observation);
  } else {
    r = await choose(chat, r, 'Não');
  }
  const confirmRes = r;
  r = await choose(chat, r, 'Confirmar');
  return { r, confirmRes };
}

function readAudit(dataDir) {
  const file = path.join(dataDir, 'auditoria.jsonl');
  if (!fs.existsSync(file)) return [];
  return fs.readFileSync(file, 'utf8').split('\n').filter(Boolean).map((l) => JSON.parse(l));
}

module.exports = {
  createFakeCalendar, setup, chatSession, optionId, choose, novaEscala, readAudit, tmpDir,
};
