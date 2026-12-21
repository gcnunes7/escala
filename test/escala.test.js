'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const {
  setup, chatSession, choose, novaEscala, readAudit,
} = require('./helpers');
const { parseBlock } = require('../src/escala');

function onlyEvent(ctx) {
  assert.equal(ctx.calendar.events.size, 1);
  return [...ctx.calendar.events.values()][0];
}

test('2. nova escala sem conflito cria evento de dia inteiro com título, bloco e auditoria', async () => {
  const ctx = setup();
  const chat = chatSession(ctx, 'maria');
  const { r, confirmRes } = await novaEscala(ctx, chat, { date: '12/01/2026', event: 'Culto da manhã', name: 'Time A' });
  assert.match(confirmRes.messages[0], /Data: 12\/01\/2026 \(segunda-feira\) ⚠️ data no passado/);
  assert.equal(r.messages[0], 'Pronto: **Culto da manhã** em **12/01/2026** (segunda-feira) — **Time A**.');
  assert.equal(r.messages.at(-1), 'Quer ver o calendário?');

  const ev = onlyEvent(ctx);
  assert.deepEqual(ev.start, { date: '2026-01-12' });
  assert.deepEqual(ev.end, { date: '2026-01-13' });
  assert.equal(ev.summary, 'Culto da manhã — Time A');
  assert.equal(ev.extendedProperties.private.source, 'win-calend');
  assert.equal(ev.extendedProperties.private.eventType, 'Regular');
  assert.match(ev.description, /^Escala gerenciada pelo Win\.Calend\.\nEvento: Culto da manhã \(Regular\)\nResponsável\(is\): Time A\n/);
  assert.match(ev.description, /- 2026-12-21 14:30 — inserido por Maria: Time A\./);
  const data = parseBlock(ev.description);
  assert.equal(data.version, 1);
  assert.deepEqual(data.assignees, ['Time A']);
  assert.deepEqual(data.observations, []);
  assert.equal(data.history[0].action, 'CREATE');
  assert.equal(data.history[0].by, 'maria');
  assert.equal(data.history[0].at, '2026-12-21T14:30:00-03:00');

  const audit = readAudit(ctx.dataDir).find((a) => a.action === 'CREATE_EVENT');
  assert.equal(audit.username, 'maria');
  assert.equal(audit.userId, 'usr_02');
  assert.equal(audit.date, '2026-01-12');
  assert.equal(audit.googleEventId, ev.id);
  assert.deepEqual(audit.after, ['Time A']);
  assert.equal(audit.reason, null);
  assert.equal(audit.at, '2026-12-21T14:30:00-03:00');
});

test('5. adicionar mantém os atuais e acrescenta; nome já presente não duplica', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da noite', name: 'Maria' });
  const { r } = await novaEscala(ctx, chat, {
    date: '04/01/2026', event: 'Culto da noite', conflict: 'add', name: 'João',
  });
  assert.equal(r.messages[0], 'Pronto: **Culto da noite** em **04/01/2026** (domingo) — **Maria, João**.');
  const ev = onlyEvent(ctx);
  assert.equal(ev.summary, 'Culto da noite — Maria, João');
  assert.deepEqual(parseBlock(ev.description).assignees, ['Maria', 'João']);
  const audit = readAudit(ctx.dataDir).find((a) => a.action === 'ADD_ASSIGNEE');
  assert.deepEqual(audit.before, ['Maria']);
  assert.deepEqual(audit.after, ['Maria', 'João']);

  // Tentar adicionar "joao" de novo
  let x = await chat.say('menu');
  x = await choose(chat, x, 'Nova escala');
  x = await chat.say('04/01/2026');
  x = await choose(chat, x, 'Culto da noite');
  x = await choose(chat, x, 'Adicionar pessoa/time');
  x = await chat.say('joao');
  assert.match(x.messages[0], /já está nesta escala/);
  assert.equal(x.messages.at(-1), 'Qual é o nome da pessoa ou do time?');
  assert.deepEqual(parseBlock(onlyEvent(ctx).description).assignees, ['Maria', 'João']);
});

test('6. trocar exige motivo, atualiza título e guarda todas as trocas no histórico', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  await novaEscala(ctx, chat, { date: '12/01/2026', event: 'Culto da manhã', name: 'Time A' });

  // motivo vazio é recusado
  let r = await chat.say('menu');
  r = await choose(chat, r, 'Nova escala');
  r = await chat.say('12/01/2026');
  r = await choose(chat, r, 'Culto da manhã');
  r = await choose(chat, r, 'Trocar pessoa/time');
  assert.equal(r.messages.at(-1), 'Qual é o nome da nova pessoa ou do novo time?');
  r = await chat.say('Time B');
  assert.equal(r.messages.at(-1), 'Qual é o motivo da troca?');
  r = await chat.say('   ');
  assert.match(r.messages[0], /motivo é obrigatório/);
  assert.equal(r.messages.at(-1), 'Qual é o motivo da troca?');
  r = await chat.say('viagem do Time A');
  r = await choose(chat, r, 'Não');
  assert.match(r.messages[0], /Ação: trocar de Time A para Time B\nMotivo: viagem do Time A/);
  r = await choose(chat, r, 'Confirmar');
  assert.equal(r.messages[0], 'Pronto: **Culto da manhã** em **12/01/2026** (segunda-feira) — **Time B**.');

  const swaps = [['Time B', 'Time C', 'doença'], ['Time C', 'Time D', 'agenda']];
  for (const [, to, reason] of swaps) {
    // eslint-disable-next-line no-await-in-loop
    await novaEscala(ctx, chat, {
      date: '12/01/2026', event: 'Culto da manhã', conflict: 'replace', name: to, reason,
    });
  }

  const ev = onlyEvent(ctx);
  assert.equal(ev.summary, 'Culto da manhã — Time D');
  const data = parseBlock(ev.description);
  assert.deepEqual(data.assignees, ['Time D']);
  const replaces = data.history.filter((h) => h.action === 'REPLACE');
  assert.equal(replaces.length, 3);
  assert.deepEqual(replaces.map((h) => [h.before, h.after, h.reason, h.by]), [
    [['Time A'], ['Time B'], 'viagem do Time A', 'gabriel'],
    [['Time B'], ['Time C'], 'doença', 'gabriel'],
    [['Time C'], ['Time D'], 'agenda', 'gabriel'],
  ]);
  assert.equal(data.history[0].action, 'CREATE', 'a entrada original continua lá');
  assert.match(ev.description, /troca por Gabriel: de Time A para Time B\. Motivo: viagem do Time A\./);
  assert.match(ev.description, /troca por Gabriel: de Time C para Time D\. Motivo: agenda\./);
  const audits = readAudit(ctx.dataDir).filter((a) => a.action === 'REPLACE_ASSIGNEE');
  assert.equal(audits.length, 3);
  assert.equal(audits[0].reason, 'viagem do Time A');
});

test('6b. 30 trocas seguidas mantêm as 30 entradas', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  await novaEscala(ctx, chat, { date: '12/01/2026', event: 'Culto da manhã', name: 'P0' });
  for (let i = 1; i <= 30; i += 1) {
    // eslint-disable-next-line no-await-in-loop
    await novaEscala(ctx, chat, {
      date: '12/01/2026', event: 'Culto da manhã', conflict: 'replace', name: `P${i}`, reason: `motivo ${i}`,
    });
  }
  const data = parseBlock(onlyEvent(ctx).description);
  assert.equal(data.history.filter((h) => h.action === 'REPLACE').length, 30);
  assert.deepEqual(data.assignees, ['P30']);
});

test('6c. troca com várias pessoas pergunta quem sai', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da noite', name: 'Maria' });
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da noite', conflict: 'add', name: 'João' });
  let r = await chat.say('menu');
  r = await choose(chat, r, 'Nova escala');
  r = await chat.say('04/01/2026');
  r = await choose(chat, r, 'Culto da noite');
  r = await choose(chat, r, 'Trocar pessoa/time');
  assert.equal(r.messages.at(-1), 'Quem sai da escala?');
  assert.deepEqual(r.options.map((o) => o.label), ['1. Maria', '2. João', '3. Todos']);
  r = await choose(chat, r, 'Maria');
  r = await chat.say('Ana');
  r = await chat.say('folga');
  r = await choose(chat, r, 'Não');
  r = await choose(chat, r, 'Confirmar');
  assert.deepEqual(parseBlock(onlyEvent(ctx).description).assignees, ['Ana', 'João']);
});

test('7. observação opcional é gravada e aparece na consulta; sem observação não grava texto vazio', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  await novaEscala(ctx, chat, {
    date: '11/01/2026', event: 'Culto da manhã', name: 'Time B', observation: 'chegar 30 min antes',
  });
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da manhã', name: 'Time A' });
  const evs = [...ctx.calendar.events.values()];
  const withObs = parseBlock(evs.find((e) => e.start.date === '2026-01-11').description);
  const without = parseBlock(evs.find((e) => e.start.date === '2026-01-04').description);
  assert.deepEqual(withObs.observations, ['chegar 30 min antes']);
  assert.deepEqual(without.observations, []);
  assert.ok(!evs.find((e) => e.start.date === '2026-01-04').description.includes('Observações:'));
  const audit = readAudit(ctx.dataDir).filter((a) => a.action === 'CREATE_EVENT');
  assert.equal(audit[0].observation, 'chegar 30 min antes');
  assert.equal(audit[1].observation, null);

  let r = await chat.say('menu');
  r = await choose(chat, r, 'Ver calendário');
  r = await choose(chat, r, 'Mês inteiro');
  r = await chat.say('01/2026');
  assert.ok(r.messages[0].includes('11/01/2026 — domingo — Culto da manhã — Time B (obs.: chegar 30 min antes)'));
});

test('8. consulta por período e por mês, ordenada, com dia da semana; período vazio', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  await novaEscala(ctx, chat, { date: '11/01/2026', event: 'Culto da manhã', name: 'Time B' });
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da noite', name: 'Maria' });
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da noite', conflict: 'add', name: 'João' });
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da manhã', name: 'Time A' });
  await novaEscala(ctx, chat, { date: '01/02/2026', event: 'Culto da manhã', name: 'Time C' });
  // Evento criado à mão no Google: ignorado
  ctx.calendar.seed({ summary: 'Reunião', start: { date: '2026-01-05' }, end: { date: '2026-01-06' } });

  let r = await chat.say('menu');
  r = await choose(chat, r, 'Ver calendário');
  assert.deepEqual(r.options.map((o) => o.label), ['1. Período (data inicial e final)', '2. Mês inteiro']);
  r = await choose(chat, r, 'Mês inteiro');
  r = await chat.say('01/2026');
  assert.equal(r.messages[0], [
    'Calendário de 01/01/2026 a 31/01/2026:',
    '04/01/2026 — domingo — Culto da manhã — Time A',
    '04/01/2026 — domingo — Culto da noite — Maria e João',
    '11/01/2026 — domingo — Culto da manhã — Time B',
  ].join('\n'));
  assert.deepEqual(r.options.map((o) => o.label), ['1. Nova escala', '2. Ver outro período', '3. Menu principal']);

  r = await choose(chat, r, 'Ver outro período');
  r = await choose(chat, r, 'Período (data inicial e final)');
  r = await chat.say('10/01/2026');
  r = await chat.say('09/01/2026');
  assert.match(r.messages[0], /não pode ser anterior/);
  r = await chat.say('01/02/2026');
  assert.equal(r.messages[0], [
    'Calendário de 10/01/2026 a 01/02/2026:',
    '11/01/2026 — domingo — Culto da manhã — Time B',
    '01/02/2026 — domingo — Culto da manhã — Time C',
  ].join('\n'));

  r = await choose(chat, r, 'Ver outro período');
  r = await choose(chat, r, 'Período (data inicial e final)');
  r = await chat.say('01/01/2026');
  r = await chat.say('02/01/2027');
  assert.match(r.messages[0], /no máximo 366 dias/);

  r = await chat.say('menu');
  r = await choose(chat, r, 'Ver calendário');
  r = await choose(chat, r, 'Mês inteiro');
  r = await chat.say('03/2026');
  assert.equal(r.messages[0], 'Nenhuma escala encontrada no período.');
  assert.equal(r.messages[1], 'O que você quer fazer?');
});

test('8b. evento do sistema com bloco ilegível aparece na consulta e não pode ser alterado', async () => {
  const ctx = setup();
  const chat = chatSession(ctx);
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da manhã', name: 'Time A' });
  const ev = onlyEvent(ctx);
  ev.description = 'editado à mão';
  let r = await chat.say('menu');
  r = await choose(chat, r, 'Ver calendário');
  r = await choose(chat, r, 'Mês inteiro');
  r = await chat.say('01/2026');
  assert.match(r.messages[0], /04\/01\/2026 — domingo — Culto da manhã — Time A \(alterada fora do Win\.Calend; somente leitura\)/);
  r = await choose(chat, r, 'Nova escala');
  r = await chat.say('04/01/2026');
  r = await choose(chat, r, 'Culto da manhã');
  assert.ok(r.messages.some((m) => m.includes('não pode ser modificada')));
});

test('9. excluir escala inteira e remover uma pessoa registram auditoria e somem da consulta', async () => {
  const ctx = setup();
  const chat = chatSession(ctx, 'maria');
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da noite', name: 'Maria' });
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da noite', conflict: 'add', name: 'João' });
  await novaEscala(ctx, chat, { date: '04/01/2026', event: 'Culto da manhã', name: 'Time A' });

  // Remover só uma pessoa
  let r = await chat.say('menu');
  r = await choose(chat, r, 'Excluir escala');
  r = await chat.say('04/01/2026');
  assert.deepEqual(r.options.map((o) => o.label), [
    '1. Culto da manhã — Time A', '2. Culto da noite — Maria e João', '3. Cancelar',
  ]);
  r = await choose(chat, r, 'Culto da noite — Maria e João');
  r = await choose(chat, r, 'Remover só uma pessoa/time');
  r = await choose(chat, r, 'João');
  assert.equal(r.messages.at(-1), 'Qual é o motivo da exclusão?');
  r = await chat.say('');
  assert.match(r.messages[0], /motivo é obrigatório/);
  r = await chat.say('viagem');
  assert.deepEqual(r.options.map((o) => o.label), ['1. Confirmar exclusão', '2. Cancelar']);
  r = await choose(chat, r, 'Confirmar exclusão');
  assert.match(r.messages[0], /João\*\* saiu de \*\*Culto da noite/);
  let audit = readAudit(ctx.dataDir).find((a) => a.action === 'REMOVE_ASSIGNEE');
  assert.deepEqual(audit.before, ['Maria', 'João']);
  assert.deepEqual(audit.after, ['Maria']);
  assert.equal(audit.reason, 'viagem');
  assert.equal(audit.username, 'maria');

  // Excluir a escala inteira
  r = await choose(chat, r, 'Excluir escala');
  r = await chat.say('04/01/2026');
  r = await choose(chat, r, 'Culto da manhã — Time A');
  r = await chat.say('evento cancelado');
  r = await choose(chat, r, 'Confirmar exclusão');
  assert.match(r.messages[0], /^Escala excluída/);
  audit = readAudit(ctx.dataDir).find((a) => a.action === 'DELETE_EVENT');
  assert.deepEqual(audit.before, ['Time A']);
  assert.deepEqual(audit.after, []);
  assert.equal(audit.reason, 'evento cancelado');
  assert.equal(audit.username, 'maria');
  assert.equal(audit.snapshot.data.eventName, 'Culto da manhã');

  r = await choose(chat, r, 'Ver calendário');
  r = await choose(chat, r, 'Mês inteiro');
  r = await chat.say('01/2026');
  assert.equal(r.messages[0], 'Calendário de 01/01/2026 a 31/01/2026:\n04/01/2026 — domingo — Culto da noite — Maria');
});

test('conflito simultâneo: dois líderes lançando o mesmo evento na mesma data não criam dois eventos', async () => {
  const ctx = setup();
  const a = chatSession(ctx, 'gabriel');
  const b = chatSession(ctx, 'maria');
  await novaEscala(ctx, a, { date: '04/01/2026', event: 'Culto da manhã', name: 'Time A' });
  ctx.calendar.events.clear();

  async function upToConfirm(chat, name) {
    let r = await chat.say('menu');
    r = await choose(chat, r, 'Nova escala');
    r = await chat.say('18/01/2026');
    r = await choose(chat, r, 'Culto da manhã');
    r = await chat.say(name);
    return choose(chat, r, 'Não');
  }
  const ra = await upToConfirm(a, 'Time A');
  const rb = await upToConfirm(b, 'Time B');
  const [x, y] = await Promise.all([choose(a, ra, 'Confirmar'), choose(b, rb, 'Confirmar')]);
  assert.equal(ctx.calendar.events.size, 1);
  const loser = x.messages[0].startsWith('Pronto') ? y : x;
  assert.ok(loser.messages[0].includes('mudou'));
  assert.equal(loser.messages.at(-1), 'O que você quer fazer?');
});
