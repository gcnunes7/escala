'use strict';

// Lembretes da pessoa: os desta semana (bolinha vermelha) ou todos os planejados (bolinha verde).
(function main() {
  const $ = (id) => document.getElementById(id);
  const list = $('l-list');
  const head = $('l-head');
  const tabs = $('tabs');
  let data = null;
  let view = 'week';

  function el(tag, cls, text) {
    const e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text !== undefined) e.textContent = text;
    return e;
  }

  async function api(path, body) {
    const res = await fetch(`api/index.php?route=${encodeURIComponent(path)}`, {
      method: body === undefined ? 'GET' : 'POST',
      headers: body === undefined ? {} : { 'Content-Type': 'application/json' },
      body: body === undefined ? undefined : JSON.stringify(body),
      credentials: 'same-origin',
    });
    let out = {};
    try { out = await res.json(); } catch { /* vazio */ }
    if (res.status === 401) location.replace('./');
    return { ok: res.ok, data: out };
  }

  function render() {
    const items = view === 'week' ? data.week : data.all;
    tabs.hidden = !data.weekCount || data.total === data.weekCount;
    tabs.querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.view === view)));
    head.textContent = '';
    if (view === 'week') {
      head.append(el('span', '', data.weekCount === 1 ? '1 escala nesta semana' : `${data.weekCount} escalas nesta semana`));
      head.append(el('small', '', `De ${data.weekStartBr} a ${data.weekEndBr}`));
    } else {
      head.append(el('span', '', data.total === 1 ? '1 lembrete planejado' : `${data.total} lembretes planejados`));
      head.append(el('small', '', data.total ? 'Todos os que você marcou, desta semana em diante.' : 'Você ainda não marcou nenhuma escala.'));
    }
    list.textContent = '';
    if (!items.length) return;
    let last = null;
    items.forEach((r) => {
      if (r.date !== last) {
        list.appendChild(el('h2', 's-day', `${r.dateBr} — ${r.weekday}${r.thisWeek && view === 'all' ? ' · esta semana' : ''}`));
        last = r.date;
      }
      const item = el('article', 's-item');
      const h = el('h3');
      h.append(el('span', '', r.eventName));
      if (r.eventType) h.append(el('span', 's-chip', r.eventType));
      item.appendChild(h);
      const ul = el('ul');
      r.lines.forEach((l) => {
        ul.appendChild(el('li', '', `${l.role ? `${l.role}: ` : ''}${l.name}${l.note ? ` — ${l.note}` : ''}`));
      });
      item.appendChild(ul);
      const rm = el('button', 's-bell on', 'Tirar lembrete');
      rm.type = 'button';
      rm.addEventListener('click', async () => {
        rm.disabled = true;
        const { ok } = await api('reminders/set', { ids: [r.id], on: false });
        if (!ok) { rm.disabled = false; return; }
        data.all = data.all.filter((i) => i.id !== r.id);
        data.week = data.week.filter((i) => i.id !== r.id);
        data.total = data.all.length;
        data.weekCount = data.week.length;
        if (view === 'week' && !data.weekCount) view = 'all';
        render();
      });
      item.appendChild(rm);
      list.appendChild(item);
    });
  }

  tabs.querySelectorAll('button').forEach((b) => b.addEventListener('click', () => { view = b.dataset.view; render(); }));

  api('reminders').then(({ ok, data: d }) => {
    if (!ok) {
      list.textContent = d.error || 'Não consegui carregar os lembretes.';
      return;
    }
    data = d;
    // Bolinha vermelha: abre nos desta semana. Verde: abre em todos.
    view = d.dot === 'red' ? 'week' : 'all';
    render();
  }).catch(() => { list.textContent = 'Não consegui carregar. Verifique a conexão.'; });
}());
