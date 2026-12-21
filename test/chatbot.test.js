'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('fs');
const path = require('path');
const {
  setup, chatSession, choose, novaEscala, readAudit,
} = require('./helpers');

// ---------- HTTP ----------

async function listen(app) {
  const server = app.listen(0);
  await new Promise((r) => server.once('listening', r));
  const base = `http://127.0.0.1:${server.address().port}`;
  return { server, base };
}

async function post(base, p, body, cookie) {
  const res = await fetch(`${base}${p}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', ...(cookie ? { Cookie: cookie } : {}) },
    body: JSON.stringify(body || {}),
  });
  return { status: res.status, body: await res.json(), cookie: res.headers.get('set-cookie') };
}

test('1. login correto, senha errada e usuário inativo', async () => {
  const ctx = setup({
    users: [
      { username: 'gabriel', displayName: 'Gabriel', role: 'admin', password: 'certa-123456' },
      { username: 'joao', displayName: 'João', password: 'certa-123456', active: false },
    ],
  });
  const { server, base } = await listen(ctx.app);
  try {
    const ok = await post(base, '/api/login', { username: 'gabriel', password: 'certa-123456' });
    assert.equal(ok.status, 200);
    assert.deepEqual(ok.body, { displayName: 'Gabriel', role: 'admin' });
    assert.match(ok.cookie, /HttpOnly/i);
    assert.match(ok.cookie, /SameSite=Lax/i);
    const cookie = ok.cookie.split(';')[0];

    const start = await post(base, '/api/chat/start', {}, cookie);
    assert.equal(start.body.messages[0], 'Olá, Gabriel. O que você quer fazer?');
    assert.deepEqual(start.body.options.map((o) => o.label), ['1. Nova escala', '2. Ver calendário', '3. Excluir escala', '4. Sair']);

    const me = await fetch(`${base}/api/me`, { headers: { Cookie: cookie } });
    assert.deepEqual(await me.json(), { username: 'gabriel', displayName: 'Gabriel', role: 'admin' });

    const wrong = await post(base, '/api/login', { username: 'gabriel', password: 'errada' });
    assert.equal(wrong.status, 401);
    assert.equal(wrong.body.error, 'Usuário ou senha inválidos');

    const unknown = await post(base, '/api/login', { username: 'ninguem', password: 'x' });
    assert.equal(unknown.body.error, 'Usuário ou senha inválidos');

    const inactive = await post(base, '/api/login', { username: 'joao', password: 'certa-123456' });
    assert.equal(inactive.status, 401);
    assert.equal(inactive.body.error, 'Usuário ou senha inválidos');

    const noSession = await post(base, '/api/chat', { text: 'oi' });
    assert.equal(noSession.status, 401);

    const actions = readAudit(ctx.dataDir).map((a) => a.action);
    assert.deepEqual(actions, ['LOGIN_OK', 'LOGIN_FAIL', 'LOGIN_FAIL', 'LOGIN_FAIL']);
    const raw = fs.readFileSync(path.join(ctx.dataDir, 'auditoria.jsonl'), 'utf8');
    assert.ok(!raw.includes('certa-123456') && !raw.includes('errada'), 'senha nunca vai para a auditoria');

    const out = await post(base, '/api/logout', {}, cookie);
    assert.deepEqual(out.body, { ok: true });
    assert.equal((await post(base, '/api/chat', { text: 'menu' }, cookie)).status, 401);
  } finally {
    server.close();
  }
});

test('1b. bloqueia após 5 falhas seguidas', async () => {
  const ctx = setup({ users: [{ username: 'gabriel', password: 'certa-123456' }] });
  const { server, base } = await listen(ctx.app);
  try {
    for (let i = 0; i < 5; i += 1) {
      // eslint-disable-next-line no-await-in-loop
      await post(base, '/api/login', { username: 'gabriel', password: 'errada' });
    }
    const blocked = await post(base, '/api/login', { username: 'gabriel', password: 'certa-123456' });
    assert.equal(blocked.status, 429);
    ctx.clock.t = new Date(ctx.clock.t.getTime() + 16 * 60000);
    const later = await post(base, '/api/login', { username: 'gabriel', password: 'certa-123456' });
    assert.equal(later.status, 200);
  } finally {
    server.close();
  }
});

// ---------- Catálogo ----------

test('3. evento novo entra no catálogo agrupado por tipo; nome duplicado (com/sem acento) não duplica', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  let r = await choose(chat, chat.first, 'Nova escala');
  r = await chat.say('04/01/2026');
  assert.ok(r.messages.some((m) => m.startsWith('Ainda não há eventos')), 'catálogo vazio vai direto ao cadastro');
  r = await chat.say('Culto da manhã');
  assert.deepEqual(r.options.map((o) => o.label), ['1. Regular', '2. Anual', '3. Novidades']);
  r = await choose(chat, r, 'Regular');
  assert.equal(r.messages.at(-1), 'Qual é o nome da pessoa ou do time?');

  const cat = JSON.parse(fs.readFileSync(path.join(ctx.dataDir, 'eventos.json'), 'utf8'));
  assert.equal(cat.events.length, 1);
  assert.equal(cat.events[0].name, 'Culto da manhã');
  assert.equal(cat.events[0].type, 'Regular');
  assert.equal(cat.events[0].createdBy, 'gabriel');
  const audit = readAudit(ctx.dataDir).find((a) => a.action === 'CREATE_CATALOG_EVENT');
  assert.equal(audit.username, 'gabriel');
  assert.equal(audit.catalogEventId, cat.events[0].id);

  // Mais dois eventos de outros tipos
  for (const [name, type] of [['Conferência anual', 'Anual'], ['Vigília jovem', 'Novidades']]) {
    r = await chat.say('menu');
    r = await choose(chat, r, 'Nova escala');
    r = await chat.say('04/01/2026');
    r = await choose(chat, r, 'Novo evento');
    r = await chat.say(name);
    r = await choose(chat, r, type);
  }

  r = await chat.say('menu');
  r = await choose(chat, r, 'Nova escala');
  r = await chat.say('04/01/2026');
  assert.equal(r.messages.at(-1), 'Qual é o evento?');
  assert.deepEqual(r.options.map((o) => [o.group || null, o.label]), [
    ['Regular', '1. Culto da manhã'],
    ['Anual', '2. Conferência anual'],
    ['Novidades', '3. Vigília jovem'],
    [null, '4. Novo evento'],
  ]);

  // Duplicado sem acento e com maiúsculas
  r = await choose(chat, r, 'Novo evento');
  r = await chat.say('  CULTO DA MANHA ');
  assert.ok(r.messages.some((m) => m.includes('já existe')), 'avisa que já existe');
  const cat2 = JSON.parse(fs.readFileSync(path.join(ctx.dataDir, 'eventos.json'), 'utf8'));
  assert.equal(cat2.events.length, 3);
});

// ---------- Conflito ----------

test('4. eventos diferentes no mesmo dia não conflitam; mesmo evento pergunta adicionar/trocar/cancelar', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da manhã', name: 'Time A' });
  const { r: second } = await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da noite', name: 'Maria' });
  assert.ok(second.messages[0].startsWith('Pronto:'));
  assert.equal(ctx.calendar.events.size, 2);

  let r = await chat.say('menu');
  r = await choose(chat, r, 'Nova escala');
  r = await chat.say('04/01/2026');
  r = await choose(chat, r, 'Culto da manhã');
  assert.equal(r.messages[0], 'Já existe escala de **Culto da manhã** em **04/01/2026** (domingo): **Time A**.');
  assert.equal(r.messages[1], 'O que você quer fazer?');
  assert.deepEqual(r.options.map((o) => o.label), ['1. Adicionar pessoa/time', '2. Trocar pessoa/time', '3. Cancelar']);
  r = await chat.say('3');
  assert.ok(r.messages[0].includes('Nada foi gravado'));
});

// ---------- Cancelar e idempotência ----------

test('10. cancelar em qualquer etapa não grava nada; confirmação duas vezes não duplica', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  // cancela na confirmação
  let r = await choose(chat, chat.first, 'Nova escala');
  r = await chat.say('04/01/2026');
  r = await chat.say('Culto da manhã');
  r = await choose(chat, r, 'Regular');
  r = await chat.say('Time A');
  r = await choose(chat, r, 'Sim');
  r = await chat.say('cancelar');
  assert.ok(r.messages[0].includes('Nada foi gravado'));
  assert.equal(r.inFlow, false);
  r = await choose(chat, r, 'Nova escala');
  r = await chat.say('04/01/2026');
  r = await choose(chat, r, 'Culto da manhã');
  r = await chat.say('Time A');
  r = await choose(chat, r, 'Não');
  r = await chat.pick('cancel');
  assert.equal(ctx.calendar.events.size, 0);
  assert.equal(ctx.calendar.calls.insert, 0);

  // cancela digitando "MENU" no meio
  r = await choose(chat, r, 'Ver calendário');
  r = await chat.say('MENU');
  assert.equal(r.options[0].label, '1. Nova escala');

  // dupla confirmação
  r = await choose(chat, r, 'Nova escala');
  r = await chat.say('04/01/2026');
  r = await choose(chat, r, 'Culto da manhã');
  r = await chat.say('Time A');
  r = await choose(chat, r, 'Não');
  const confirmId = r.options.find((o) => o.id.startsWith('confirm:')).id;
  const [a, b] = await Promise.all([chat.pick(confirmId), chat.pick(confirmId)]);
  assert.ok(a.messages[0].startsWith('Pronto:'));
  assert.ok(b.messages[0].includes('já foi gravado'));
  const again = await chat.pick(confirmId);
  assert.ok(again.messages[0].includes('já foi gravado'));
  assert.equal(ctx.calendar.events.size, 1);
  assert.equal(ctx.calendar.calls.insert, 1);
  assert.equal(readAudit(ctx.dataDir).filter((x) => x.action === 'CREATE_EVENT').length, 1);
});

// ---------- Falha do Google ----------

test('11. falha da API do Google não dá sucesso nem auditoria e oferece tentar novamente', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  let r = await choose(chat, chat.first, 'Nova escala');
  r = await chat.say('04/01/2026');
  r = await chat.say('Culto da manhã');
  r = await choose(chat, r, 'Regular');
  r = await chat.say('Time A');
  r = await choose(chat, r, 'Não');
  ctx.calendar.failNext(1);
  r = await choose(chat, r, 'Confirmar');
  assert.ok(!r.messages.some((m) => m.startsWith('Pronto')), 'não afirma sucesso');
  assert.ok(r.messages.some((m) => m.includes('Nada foi gravado')));
  assert.deepEqual(r.options.map((o) => o.label), ['1. Tentar novamente', '2. Cancelar']);
  assert.equal(readAudit(ctx.dataDir).filter((x) => x.action === 'CREATE_EVENT').length, 0);
  assert.equal(ctx.calendar.events.size, 0);

  r = await choose(chat, r, 'Tentar novamente');
  assert.ok(r.messages[0].startsWith('Pronto: **Culto da manhã** em **04/01/2026** (domingo) — **Time A**.'));
  assert.equal(readAudit(ctx.dataDir).filter((x) => x.action === 'CREATE_EVENT').length, 1);
});

// ---------- Data inválida ----------

test('12. data inválida é recusada e a pergunta se repete', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  let r = await choose(chat, chat.first, 'Nova escala');
  for (const bad of ['31/02/2026', '2026-01-04', 'amanhã', '00/01/2026']) {
    // eslint-disable-next-line no-await-in-loop
    r = await chat.say(bad);
    assert.match(r.messages[0], /DD\/MM\/AAAA/);
    assert.equal(r.messages.at(-1), 'Qual é a data da escala? (DD/MM/AAAA)');
  }
  // DD/MM assume o ano atual e avisa
  r = await chat.say('04/01');
  assert.ok(r.messages[0].includes('Considerei o ano atual: 04/01/2026 (domingo)'));
});

test('respostas inválidas repetem a pergunta sem perder o que já foi respondido', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  let r = await choose(chat, chat.first, 'Nova escala');
  r = await chat.say('04/01/2026');
  r = await chat.say('x'.repeat(81));
  assert.match(r.messages[0], /1 a 80/);
  r = await chat.say('Culto da manhã');
  r = await chat.say('9');
  assert.match(r.messages[0], /Regular, Anual ou Novidades/);
  r = await chat.say('anual');
  assert.equal(r.messages.at(-1), 'Qual é o nome da pessoa ou do time?');
});
