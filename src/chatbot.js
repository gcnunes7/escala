'use strict';

// Máquina de estados do chatbot. Roda no servidor; o estado fica em session.chat.
// Cada etapa tem `ask` (monta a pergunta) e `handle` (trata a resposta).

const crypto = require('crypto');
const {
  parseDate, parseMonth, formatBr, weekday, daysBetween, todayIso,
} = require('./dates');
const { normalize, clean, joinNames } = require('./text');
const { TYPES } = require('./catalog');
const { CalendarError } = require('./googleCalendar');
const {
  ConflictError, AuditError, BrokenEventError, includesName,
} = require('./escala');

const LIMITS = { name: 80, reason: 500, observation: 500 };
const CANCEL_WORDS = ['cancelar', 'menu'];

const MSG = {
  googleFail: 'Não consegui falar com o Google Calendar agora. Nada foi gravado.',
  auditFail: 'A alteração não pôde ser registrada na auditoria, por isso a operação é considerada com falha. Avise o administrador antes de tentar de novo.',
  broken: 'Essa escala foi alterada fora do Win.Calend e não pode ser modificada por aqui. Ajuste-a direto no Google Calendar.',
  cancelled: 'Tudo bem, cancelei. Nada foi gravado.',
};

function opt(id, label, extra) {
  return { id, label, ...(extra || {}) };
}

function numbered(list) {
  return list.map((o, i) => ({ ...o, label: `${i + 1}. ${o.label}` }));
}

function dateLabel(iso) {
  return `${formatBr(iso)} (${weekday(iso)})`;
}

function createChatbot({
  catalog, escala, audit, timezone, maxQueryDays = 366, deleteAdminOnly = false, now = () => new Date(),
}) {
  // ---------- utilidades de resposta ----------

  function reply(messages, options = [], input = { type: 'none' }) {
    return { messages, options, input };
  }

  function textInput(placeholder, mode) {
    return { type: 'text', placeholder, ...(mode ? { mode } : {}) };
  }

  function goto(s, step, pre = []) {
    s.chat.step = step;
    const asked = STEPS[step].ask(s);
    return { ...asked, messages: [...pre, ...asked.messages] };
  }

  function invalid(s, message) {
    return goto(s, s.chat.step, [message]);
  }

  function toMenu(s, pre = []) {
    s.chat.d = {};
    return goto(s, 'MENU', pre);
  }

  function canDelete(s) {
    return !deleteAdminOnly || s.user.role === 'admin';
  }

  function newToken(s) {
    s.chat.token = crypto.randomBytes(9).toString('hex');
    return s.chat.token;
  }

  function validText(text, max) {
    const t = clean(text);
    return t.length >= 1 && t.length <= max ? t : null;
  }

  function lengthMsg(what, max) {
    return `${what} precisa ter de 1 a ${max} caracteres.`;
  }

  function dateErr() {
    return 'Não entendi essa data. Use o formato DD/MM/AAAA com uma data que exista no calendário, por exemplo 12/01/2026.';
  }

  function readDate(text) {
    return parseDate(text, now(), timezone);
  }

  function assumedNote(parsed) {
    return parsed.assumedYear ? [`Considerei o ano atual: ${dateLabel(parsed.date)}.`] : [];
  }

  function failOptions(s, step, pre) {
    s.chat.step = step;
    return reply(pre, numbered([opt('retry', 'Tentar novamente'), opt('cancel', 'Cancelar', { role: 'cancel' })]));
  }

  // ---------- etapas ----------

  const STEPS = {
    MENU: {
      ask(s) {
        const first = s.chat.greet
          ? `Olá, ${s.user.displayName}. O que você quer fazer?`
          : 'O que você quer fazer?';
        s.chat.greet = false;
        const options = [opt('menu:nova', 'Nova escala'), opt('menu:ver', 'Ver calendário')];
        if (canDelete(s)) options.push(opt('menu:excluir', 'Excluir escala'));
        options.push(opt('menu:sair', 'Sair'));
        return reply([first], numbered(options));
      },
      handle(s, a) {
        switch (a.optionId) {
          case 'menu:nova': s.chat.d = {}; return goto(s, 'NE_DATE');
          case 'menu:ver': s.chat.d = {}; return goto(s, 'V_MODE');
          case 'menu:excluir': s.chat.d = {}; return goto(s, 'D_DATE');
          case 'menu:sair': return { ...reply(['Até logo!']), logout: true };
          default: return invalid(s, 'Escolha uma das opções abaixo.');
        }
      },
    },

    // ----- Nova escala -----
    NE_DATE: {
      ask: () => reply(['Qual é a data da escala? (DD/MM/AAAA)'], [], textInput('DD/MM/AAAA', 'date')),
      handle(s, a) {
        const parsed = readDate(a.text);
        if (!parsed.ok) return invalid(s, dateErr());
        s.chat.d.date = parsed.date;
        s.chat.d.assumedYear = parsed.assumedYear;
        const pre = assumedNote(parsed);
        if (catalog.list().length === 0) {
          return goto(s, 'NE_NEW_NAME', [...pre, 'Ainda não há eventos cadastrados. Vamos cadastrar o primeiro.']);
        }
        return goto(s, 'NE_EVENT', pre);
      },
    },

    NE_EVENT: {
      ask() {
        const options = [];
        for (const g of catalog.grouped()) {
          for (const e of g.events) options.push(opt(`evt:${e.id}`, e.name, { group: g.type }));
        }
        options.push(opt('evt:new', 'Novo evento'));
        return reply(['Qual é o evento?'], numbered(options));
      },
      async handle(s, a) {
        if (a.optionId === 'evt:new') return goto(s, 'NE_NEW_NAME');
        const id = a.optionId && a.optionId.startsWith('evt:') ? a.optionId.slice(4) : null;
        const event = id && catalog.get(id);
        if (!event) return invalid(s, 'Escolha um evento da lista ou "Novo evento".');
        s.chat.d.event = event;
        return checkConflict(s);
      },
    },

    NE_NEW_NAME: {
      ask: () => reply(['Qual é o nome do novo evento?'], [], textInput('Nome do evento')),
      async handle(s, a) {
        const name = validText(a.text, LIMITS.name);
        if (!name) return invalid(s, lengthMsg('O nome do evento', LIMITS.name));
        const existing = catalog.findByName(name);
        if (existing) {
          s.chat.d.event = existing;
          return checkConflict(s, [`O evento **${existing.name}** (${existing.type}) já existe. Vou usar o que já está cadastrado.`]);
        }
        s.chat.d.newName = name;
        return goto(s, 'NE_NEW_TYPE');
      },
    },

    NE_NEW_TYPE: {
      ask: (s) => reply([`Qual é o tipo do evento **${s.chat.d.newName}**?`], numbered(TYPES.map((t) => opt(`type:${t}`, t)))),
      async handle(s, a) {
        const type = a.optionId && a.optionId.startsWith('type:') ? a.optionId.slice(5) : null;
        if (!TYPES.includes(type)) return invalid(s, 'Escolha um dos tipos: Regular, Anual ou Novidades.');
        const { event, existed } = catalog.add(s.chat.d.newName, type, s.user.username);
        s.chat.d.event = event;
        if (existed) {
          return checkConflict(s, [`O evento **${event.name}** (${event.type}) já existe. Vou usar o que já está cadastrado.`]);
        }
        try {
          audit.log({
            userId: s.user.id,
            username: s.user.username,
            action: 'CREATE_CATALOG_EVENT',
            catalogEventId: event.id,
            eventName: event.name,
            extra: { eventType: event.type },
          });
        } catch {
          return toMenu(s, [MSG.auditFail]);
        }
        return checkConflict(s, [`Evento **${event.name}** cadastrado como ${event.type}.`]);
      },
    },

    NE_CHECK_FAIL: {
      ask: () => reply([MSG.googleFail], numbered([opt('retry', 'Tentar novamente'), opt('cancel', 'Cancelar', { role: 'cancel' })])),
      async handle(s, a) {
        if (a.optionId === 'retry') return checkConflict(s);
        return invalid(s, 'Escolha "Tentar novamente" ou "Cancelar".');
      },
    },

    NE_CONFLICT: {
      ask(s) {
        const { d } = s.chat;
        return reply([
          `Já existe escala de **${d.event.name}** em **${formatBr(d.date)}** (${weekday(d.date)}): **${joinNames(d.existing)}**.`,
          'O que você quer fazer?',
        ], numbered([
          opt('conf:add', 'Adicionar pessoa/time'),
          opt('conf:replace', 'Trocar pessoa/time'),
          opt('cancel', 'Cancelar', { role: 'cancel' }),
        ]));
      },
      handle(s, a) {
        const { d } = s.chat;
        if (a.optionId === 'conf:add') {
          d.mode = 'add';
          return goto(s, 'NE_NAME');
        }
        if (a.optionId === 'conf:replace') {
          d.mode = 'replace';
          if (d.existing.length > 1) return goto(s, 'NE_OUT');
          d.out = d.existing.slice();
          return goto(s, 'NE_NAME');
        }
        return invalid(s, 'Escolha adicionar, trocar ou cancelar.');
      },
    },

    NE_OUT: {
      ask(s) {
        const options = s.chat.d.existing.map((n, i) => opt(`out:${i}`, n));
        options.push(opt('out:all', 'Todos'));
        return reply(['Quem sai da escala?'], numbered(options));
      },
      handle(s, a) {
        const { d } = s.chat;
        if (a.optionId === 'out:all') d.out = d.existing.slice();
        else {
          const i = a.optionId && a.optionId.startsWith('out:') ? parseInt(a.optionId.slice(4), 10) : NaN;
          if (!d.existing[i]) return invalid(s, 'Escolha quem sai da escala.');
          d.out = [d.existing[i]];
        }
        return goto(s, 'NE_NAME');
      },
    },

    NE_NAME: {
      ask(s) {
        const q = s.chat.d.mode === 'replace'
          ? 'Qual é o nome da nova pessoa ou do novo time?'
          : 'Qual é o nome da pessoa ou do time?';
        return reply([q], [], textInput('Pessoa ou time'));
      },
      handle(s, a) {
        const { d } = s.chat;
        const name = validText(a.text, LIMITS.name);
        if (!name) return invalid(s, lengthMsg('O nome', LIMITS.name));
        if (d.mode === 'add' && includesName(d.existing, name)) {
          return invalid(s, `**${name}** já está nesta escala. Digite outro nome.`);
        }
        if (d.mode === 'replace') {
          if (includesName(d.out, name)) return invalid(s, `**${name}** é quem está saindo. Digite o nome de quem entra.`);
          const staying = d.existing.filter((n) => !includesName(d.out, n));
          if (includesName(staying, name)) return invalid(s, `**${name}** já está nesta escala. Digite outro nome.`);
        }
        d.name = name;
        return goto(s, d.mode === 'replace' ? 'NE_REASON' : 'NE_OBS_ASK');
      },
    },

    NE_REASON: {
      ask: () => reply(['Qual é o motivo da troca?'], [], textInput('Motivo')),
      handle(s, a) {
        const reason = validText(a.text, LIMITS.reason);
        if (!reason) return invalid(s, `O motivo é obrigatório. ${lengthMsg('Ele', LIMITS.reason)}`);
        s.chat.d.reason = reason;
        return goto(s, 'NE_OBS_ASK');
      },
    },

    NE_OBS_ASK: {
      ask: () => reply(['Quer adicionar alguma observação?'], numbered([opt('obs:yes', 'Sim'), opt('obs:no', 'Não')])),
      handle(s, a) {
        if (a.optionId === 'obs:yes') return goto(s, 'NE_OBS_TEXT');
        if (a.optionId === 'obs:no') {
          s.chat.d.observation = null;
          return toConfirm(s);
        }
        return invalid(s, 'Responda Sim ou Não.');
      },
    },

    NE_OBS_TEXT: {
      ask: () => reply(['Digite a observação:'], [], textInput('Observação')),
      handle(s, a) {
        const obs = validText(a.text, LIMITS.observation);
        if (!obs) return invalid(s, lengthMsg('A observação', LIMITS.observation));
        s.chat.d.observation = obs;
        return toConfirm(s);
      },
    },

    NE_CONFIRM: {
      ask(s) {
        const { d } = s.chat;
        const lines = ['Confira antes de gravar:'];
        let dateLine = `Data: ${dateLabel(d.date)}`;
        if (d.date < todayIso(now(), timezone)) dateLine += ' ⚠️ data no passado';
        if (d.assumedYear) dateLine += ' (ano atual assumido)';
        lines.push(dateLine, `Evento: ${d.event.name} (${d.event.type})`);
        if (d.mode === 'create') {
          lines.push('Ação: inserir escala', `Pessoa/time: ${d.name}`);
        } else if (d.mode === 'add') {
          lines.push('Ação: adicionar pessoa/time', `Pessoa/time: ${d.name}`, `Ficará: ${[...d.existing, d.name].join(', ')}`);
        } else {
          lines.push(`Ação: trocar de ${d.out.join(', ')} para ${d.name}`, `Motivo: ${d.reason}`);
        }
        lines.push(`Observação: ${d.observation || '(nenhuma)'}`);
        return reply([lines.join('\n')], numbered([
          opt(`confirm:${s.chat.token}`, 'Confirmar', { role: 'primary' }),
          opt('cancel', 'Cancelar', { role: 'cancel' }),
        ]));
      },
      async handle(s, a) {
        if (a.optionId === `confirm:${s.chat.token}`) return executeNew(s);
        return invalid(s, 'Escolha Confirmar ou Cancelar.');
      },
    },

    NE_SAVE_FAIL: {
      ask: () => reply([MSG.googleFail], numbered([opt('retry', 'Tentar novamente'), opt('cancel', 'Cancelar', { role: 'cancel' })])),
      async handle(s, a) {
        if (a.optionId === 'retry') return executeNew(s);
        return invalid(s, 'Escolha "Tentar novamente" ou "Cancelar".');
      },
    },

    VIEW_ASK: {
      ask: () => reply(['Quer ver o calendário?'], numbered([opt('view:yes', 'Sim'), opt('view:no', 'Não')])),
      handle(s, a) {
        if (a.optionId === 'view:yes') { s.chat.d = {}; return goto(s, 'V_MODE'); }
        if (a.optionId === 'view:no') return toMenu(s);
        return invalid(s, 'Responda Sim ou Não.');
      },
    },

    // ----- Ver calendário -----
    V_MODE: {
      ask: () => reply(['Como você quer ver o calendário?'], numbered([
        opt('vmode:range', 'Período (data inicial e final)'),
        opt('vmode:month', 'Mês inteiro'),
      ])),
      handle(s, a) {
        if (a.optionId === 'vmode:range') return goto(s, 'V_START');
        if (a.optionId === 'vmode:month') return goto(s, 'V_MONTH');
        return invalid(s, 'Escolha período ou mês inteiro.');
      },
    },

    V_START: {
      ask: () => reply(['Qual é a data inicial? (DD/MM/AAAA)'], [], textInput('DD/MM/AAAA', 'date')),
      handle(s, a) {
        const p = readDate(a.text);
        if (!p.ok) return invalid(s, dateErr());
        s.chat.d.from = p.date;
        return goto(s, 'V_END', assumedNote(p));
      },
    },

    V_END: {
      ask: () => reply(['Qual é a data final? (DD/MM/AAAA)'], [], textInput('DD/MM/AAAA', 'date')),
      async handle(s, a) {
        const p = readDate(a.text);
        if (!p.ok) return invalid(s, dateErr());
        const { from } = s.chat.d;
        if (p.date < from) return invalid(s, `A data final não pode ser anterior à inicial (${formatBr(from)}).`);
        if (daysBetween(from, p.date) + 1 > maxQueryDays) {
          return invalid(s, `O período pode ter no máximo ${maxQueryDays} dias.`);
        }
        s.chat.d.to = p.date;
        return runQuery(s, assumedNote(p));
      },
    },

    V_MONTH: {
      ask: () => reply(['Qual mês e ano? (MM/AAAA)'], [], textInput('MM/AAAA', 'month')),
      async handle(s, a) {
        const p = parseMonth(a.text);
        if (!p.ok) return invalid(s, 'Não entendi. Use o formato MM/AAAA, por exemplo 01/2026.');
        s.chat.d.from = p.start;
        s.chat.d.to = p.end;
        return runQuery(s);
      },
    },

    V_FAIL: {
      ask: () => reply([MSG.googleFail], numbered([opt('retry', 'Tentar novamente'), opt('cancel', 'Menu principal', { role: 'cancel' })])),
      async handle(s, a) {
        if (a.optionId === 'retry') return runQuery(s);
        return invalid(s, 'Escolha "Tentar novamente" ou "Menu principal".');
      },
    },

    V_AFTER: {
      ask: () => reply(['O que você quer fazer agora?'], numbered([
        opt('after:nova', 'Nova escala'),
        opt('after:outro', 'Ver outro período'),
        opt('after:menu', 'Menu principal'),
      ])),
      handle(s, a) {
        if (a.optionId === 'after:nova') { s.chat.d = {}; return goto(s, 'NE_DATE'); }
        if (a.optionId === 'after:outro') { s.chat.d = {}; return goto(s, 'V_MODE'); }
        if (a.optionId === 'after:menu') return toMenu(s);
        return invalid(s, 'Escolha uma das opções.');
      },
    },

    // ----- Excluir escala -----
    D_DATE: {
      ask: () => reply(['Qual é a data da escala que você quer excluir? (DD/MM/AAAA)'], [], textInput('DD/MM/AAAA', 'date')),
      async handle(s, a) {
        const p = readDate(a.text);
        if (!p.ok) return invalid(s, dateErr());
        s.chat.d.date = p.date;
        return loadDay(s, assumedNote(p));
      },
    },

    D_LOAD_FAIL: {
      ask: () => reply([MSG.googleFail], numbered([opt('retry', 'Tentar novamente'), opt('cancel', 'Cancelar', { role: 'cancel' })])),
      async handle(s, a) {
        if (a.optionId === 'retry') return loadDay(s);
        return invalid(s, 'Escolha "Tentar novamente" ou "Cancelar".');
      },
    },

    D_PICK: {
      ask(s) {
        const { d } = s.chat;
        const options = d.day.map((e, i) => opt(`pick:${i}`, `${e.eventName} — ${joinNames(e.assignees)}`));
        options.push(opt('cancel', 'Cancelar', { role: 'cancel' }));
        return reply([`Escalas de ${dateLabel(d.date)}. Qual você quer excluir?`], numbered(options));
      },
      handle(s, a) {
        const { d } = s.chat;
        const i = a.optionId && a.optionId.startsWith('pick:') ? parseInt(a.optionId.slice(5), 10) : NaN;
        if (!d.day[i]) return invalid(s, 'Escolha uma das escalas da lista.');
        d.target = d.day[i];
        if (d.target.assignees.length > 1) return goto(s, 'D_SCOPE');
        d.scope = 'all';
        return goto(s, 'D_REASON');
      },
    },

    D_SCOPE: {
      ask: (s) => reply([`**${s.chat.d.target.eventName}** tem ${joinNames(s.chat.d.target.assignees)}. O que você quer fazer?`], numbered([
        opt('scope:all', 'Excluir a escala inteira'),
        opt('scope:one', 'Remover só uma pessoa/time'),
        opt('cancel', 'Cancelar', { role: 'cancel' }),
      ])),
      handle(s, a) {
        if (a.optionId === 'scope:all') { s.chat.d.scope = 'all'; return goto(s, 'D_REASON'); }
        if (a.optionId === 'scope:one') { s.chat.d.scope = 'one'; return goto(s, 'D_WHO'); }
        return invalid(s, 'Escolha uma das opções.');
      },
    },

    D_WHO: {
      ask: (s) => reply(['Quem sai da escala?'], numbered(s.chat.d.target.assignees.map((n, i) => opt(`who:${i}`, n)))),
      handle(s, a) {
        const { d } = s.chat;
        const i = a.optionId && a.optionId.startsWith('who:') ? parseInt(a.optionId.slice(4), 10) : NaN;
        if (!d.target.assignees[i]) return invalid(s, 'Escolha quem sai da escala.');
        d.who = d.target.assignees[i];
        return goto(s, 'D_REASON');
      },
    },

    D_REASON: {
      ask: () => reply(['Qual é o motivo da exclusão?'], [], textInput('Motivo')),
      handle(s, a) {
        const reason = validText(a.text, LIMITS.reason);
        if (!reason) return invalid(s, `O motivo é obrigatório. ${lengthMsg('Ele', LIMITS.reason)}`);
        s.chat.d.reason = reason;
        newToken(s);
        return goto(s, 'D_CONFIRM');
      },
    },

    D_CONFIRM: {
      ask(s) {
        const { d } = s.chat;
        const action = d.scope === 'all'
          ? `Ação: excluir a escala inteira (${d.target.assignees.join(', ')})`
          : `Ação: remover ${d.who} (ficará: ${d.target.assignees.filter((n) => n !== d.who).join(', ')})`;
        return reply([[
          'Confira antes de excluir:',
          `Data: ${dateLabel(d.date)}`,
          `Evento: ${d.target.eventName}`,
          action,
          `Motivo: ${d.reason}`,
        ].join('\n')], numbered([
          opt(`confirm:${s.chat.token}`, 'Confirmar exclusão', { role: 'destructive' }),
          opt('cancel', 'Cancelar', { role: 'cancel' }),
        ]));
      },
      async handle(s, a) {
        if (a.optionId === `confirm:${s.chat.token}`) return executeDelete(s);
        return invalid(s, 'Escolha "Confirmar exclusão" ou "Cancelar".');
      },
    },

    D_SAVE_FAIL: {
      ask: () => reply([MSG.googleFail], numbered([opt('retry', 'Tentar novamente'), opt('cancel', 'Cancelar', { role: 'cancel' })])),
      async handle(s, a) {
        if (a.optionId === 'retry') return executeDelete(s);
        return invalid(s, 'Escolha "Tentar novamente" ou "Cancelar".');
      },
    },
  };

  // ---------- ações que falam com o Google ----------

  async function checkConflict(s, pre = []) {
    const { d } = s.chat;
    let existing;
    try {
      existing = await escala.findExisting(d.date, d.event.id);
    } catch (err) {
      if (!(err instanceof CalendarError)) throw err;
      return failOptions(s, 'NE_CHECK_FAIL', [...pre, MSG.googleFail]);
    }
    if (existing && existing.broken) return toMenu(s, [...pre, MSG.broken]);
    if (existing) {
      d.existing = existing.data.assignees.slice();
      d.mode = null;
      d.out = null;
      return goto(s, 'NE_CONFLICT', pre);
    }
    d.existing = [];
    d.mode = 'create';
    return goto(s, 'NE_NAME', pre);
  }

  function toConfirm(s) {
    newToken(s);
    return goto(s, 'NE_CONFIRM');
  }

  async function executeNew(s) {
    const { d } = s.chat;
    const base = { date: d.date, user: s.user, observation: d.observation || null };
    let result;
    try {
      if (d.mode === 'create') {
        result = await escala.create({ ...base, catalogEvent: d.event, name: d.name });
      } else if (d.mode === 'add') {
        result = await escala.add({ ...base, catalogEventId: d.event.id, expected: d.existing, name: d.name });
      } else {
        result = await escala.replace({
          ...base, catalogEventId: d.event.id, expected: d.existing, out: d.out, name: d.name, reason: d.reason,
        });
      }
    } catch (err) {
      return handleWriteError(s, err, 'NE_SAVE_FAIL', () => checkConflict(s, ['Enquanto você respondia, a escala deste evento nesta data mudou. Veja como ela está agora:']));
    }
    s.chat.used = [...s.chat.used, s.chat.token].slice(-50);
    const msg = `Pronto: **${d.event.name}** em **${formatBr(d.date)}** (${weekday(d.date)}) — **${result.after.join(', ')}**.`;
    s.chat.d = {};
    return goto(s, 'VIEW_ASK', [msg]);
  }

  async function loadDay(s, pre = []) {
    const { d } = s.chat;
    let day;
    try {
      day = await escala.listDay(d.date);
    } catch (err) {
      if (!(err instanceof CalendarError)) throw err;
      return failOptions(s, 'D_LOAD_FAIL', [...pre, MSG.googleFail]);
    }
    const editable = day.filter((e) => !e.broken).map((e) => ({
      catalogEventId: e.catalogEventId,
      eventName: e.data.eventName,
      assignees: e.data.assignees.slice(),
    }));
    const notes = day.some((e) => e.broken)
      ? ['Há escala nesta data alterada fora do Win.Calend; ela não pode ser excluída por aqui.']
      : [];
    if (editable.length === 0) {
      return toMenu(s, [...pre, ...notes, `Nenhuma escala encontrada em ${dateLabel(d.date)}.`]);
    }
    d.day = editable;
    return goto(s, 'D_PICK', [...pre, ...notes]);
  }

  async function executeDelete(s) {
    const { d } = s.chat;
    const args = {
      date: d.date, catalogEventId: d.target.catalogEventId, expected: d.target.assignees, reason: d.reason, user: s.user,
    };
    let result;
    try {
      result = d.scope === 'all'
        ? await escala.deleteEscala(args)
        : await escala.removeAssignee({ ...args, name: d.who });
    } catch (err) {
      return handleWriteError(s, err, 'D_SAVE_FAIL', () => loadDay(s, ['Enquanto você respondia, as escalas desta data mudaram. Veja como estão agora:']));
    }
    s.chat.used = [...s.chat.used, s.chat.token].slice(-50);
    const msg = d.scope === 'all'
      ? `Escala excluída: **${d.target.eventName}** em **${formatBr(d.date)}** (${weekday(d.date)}). Estavam escalados: ${result.before.join(', ')}.`
      : `Pronto: **${d.who}** saiu de **${d.target.eventName}** em **${formatBr(d.date)}** (${weekday(d.date)}). Ficou: **${result.after.join(', ')}**.`;
    return toMenu(s, [msg]);
  }

  function handleWriteError(s, err, failStep, onConflict) {
    if (err instanceof CalendarError) return failOptions(s, failStep, [MSG.googleFail]);
    if (err instanceof AuditError) return toMenu(s, [MSG.auditFail]);
    if (err instanceof BrokenEventError) return toMenu(s, [MSG.broken]);
    if (err instanceof ConflictError) return onConflict();
    throw err;
  }

  async function runQuery(s, pre = []) {
    const { from, to } = s.chat.d;
    let list;
    try {
      list = await escala.listRange(from, to);
    } catch (err) {
      if (!(err instanceof CalendarError)) throw err;
      return failOptions(s, 'V_FAIL', [...pre, MSG.googleFail]);
    }
    if (list.length === 0) return toMenu(s, [...pre, 'Nenhuma escala encontrada no período.']);
    const lines = [`Calendário de ${formatBr(from)} a ${formatBr(to)}:`];
    for (const e of list) {
      if (e.broken) {
        lines.push(`${formatBr(e.date)} — ${weekday(e.date)} — ${e.summary} (alterada fora do Win.Calend; somente leitura)`);
      } else {
        const obs = e.data.observations.length ? ` (obs.: ${e.data.observations.join('; ')})` : '';
        lines.push(`${formatBr(e.date)} — ${weekday(e.date)} — ${e.data.eventName} — ${joinNames(e.data.assignees)}${obs}`);
      }
    }
    s.chat.d = {};
    return goto(s, 'V_AFTER', [...pre, lines.join('\n')]);
  }

  // ---------- entrada ----------

  function ensure(s) {
    if (!s.chat) s.chat = { step: 'MENU', d: {}, greet: true, used: [], token: null, queue: Promise.resolve() };
  }

  /** Primeira mensagem após o login (ou ao recarregar a página). */
  function start(s) {
    ensure(s);
    s.chat.greet = true;
    s.chat.d = {};
    return goto(s, 'MENU');
  }

  /** Converte a entrada em { optionId, text } usando as opções da etapa atual. */
  function resolve(s, input) {
    const text = typeof input.text === 'string' ? input.text.slice(0, 1000) : '';
    const options = STEPS[s.chat.step].ask(s).options;
    if (input.optionId) {
      const found = options.find((o) => o.id === input.optionId);
      return { optionId: found ? found.id : null, text: '', raw: input.optionId };
    }
    const t = text.trim();
    if (options.length) {
      if (/^\d{1,3}$/.test(t)) {
        const o = options[parseInt(t, 10) - 1];
        if (o) return { optionId: o.id, text: t };
      }
      const n = normalize(t);
      const byLabel = options.find((o) => normalize(o.label.replace(/^\d+\.\s*/, '')) === n);
      if (byLabel) return { optionId: byLabel.id, text: t };
    }
    return { optionId: null, text: t };
  }

  async function processInput(s, input) {
    ensure(s);
    const t = typeof input.text === 'string' ? normalize(input.text) : '';
    if (input.optionId === 'cancel' || CANCEL_WORDS.includes(t)) {
      const inFlow = s.chat.step !== 'MENU';
      return toMenu(s, inFlow ? [MSG.cancelled] : []);
    }
    // Confirmação repetida (duplo clique / reenvio): não grava de novo.
    if (typeof input.optionId === 'string' && input.optionId.startsWith('confirm:')
      && s.chat.used.includes(input.optionId.slice(8))) {
      return invalid(s, 'Isso já foi gravado. Nada foi duplicado.');
    }
    const a = resolve(s, input);
    if (a.optionId === 'cancel') return toMenu(s, [MSG.cancelled]);
    return STEPS[s.chat.step].handle(s, a);
  }

  /** Processa uma resposta. Respostas da mesma sessão são tratadas uma por vez. */
  function handle(s, input) {
    ensure(s);
    const run = s.chat.queue.then(() => processInput(s, input || {}));
    s.chat.queue = run.catch(() => {});
    return run.then((res) => ({ ...res, inFlow: s.chat.step !== 'MENU' }));
  }

  return { start, handle };
}

module.exports = { createChatbot, LIMITS };
