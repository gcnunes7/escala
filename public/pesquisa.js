'use strict';

// Pesquisa de escalas: filtros combináveis, enviados ao servidor (api/index.php?route=search).
(function main() {
  const $ = (id) => document.getElementById(id);
  const form = $('search-form');
  const fEvent = $('f-event');
  const fRole = $('f-role');
  const fFrom = $('f-from');
  const fTo = $('f-to');
  const fQ = $('f-q');
  const err = $('form-error');
  const results = $('results');
  const btn = $('search-button');
  let minQuery = 3;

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
    let data = {};
    try { data = await res.json(); } catch { /* vazio */ }
    if (res.status === 401) location.replace('./');
    return { ok: res.ok, data };
  }

  const fold = (s) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

  /** Texto com o trecho pesquisado destacado (sem innerHTML com dados). */
  function highlighted(text, q) {
    const frag = document.createDocumentFragment();
    if (!q) { frag.append(text); return frag; }
    const i = fold(text).indexOf(fold(q));
    if (i < 0) { frag.append(text); return frag; }
    frag.append(text.slice(0, i), el('mark', '', text.slice(i, i + q.length)), text.slice(i + q.length));
    return frag;
  }

  function fillOptions(o) {
    minQuery = o.minQuery || 3;
    o.eventGroups.forEach((g) => {
      const og = document.createElement('optgroup');
      og.label = g.type;
      const all = el('option', '', `Todos do tipo ${g.type}`);
      all.value = `type:${g.type}`;
      og.appendChild(all);
      g.events.forEach((e) => {
        const opt = el('option', '', e.name);
        opt.value = `evt:${e.id}`;
        og.appendChild(opt);
      });
      fEvent.appendChild(og);
    });
    o.roles.forEach((r) => {
      const opt = el('option', '', r);
      opt.value = r;
      fRole.appendChild(opt);
    });
    $('period-hint').textContent = `Em branco: de hoje até ${o.defaultDays} dias para frente.`;
  }

  const BELL = '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M6 16v-5a6 6 0 1 1 12 0v5l1.5 2h-15L6 16ZM10 20.5a2 2 0 0 0 4 0" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round"/></svg>';
  let current = [];

  function paintBell(b, on) {
    b.setAttribute('aria-pressed', String(on));
    b.classList.toggle('on', on);
    b.innerHTML = `${BELL}<span>${on ? 'Lembrete ativo' : 'Lembrar'}</span>`;
  }

  async function setReminders(items, on) {
    const { ok, data } = await api('reminders/set', { ids: items.map((i) => i.id), on });
    if (!ok) {
      err.textContent = data.error || 'Não consegui salvar o lembrete.';
      return false;
    }
    items.forEach((i) => { i.reminded = on; });
    return true;
  }

  function paintBulk() {
    const bar = document.getElementById('bulk');
    if (!bar) return;
    const on = current.filter((i) => i.reminded).length;
    bar.querySelector('.bulk-info').textContent = on
      ? `${on} de ${current.length} com lembrete`
      : 'Escolha de quais escalas quer ser lembrado.';
    bar.querySelector('.bulk-all').hidden = on === current.length;
    bar.querySelector('.bulk-none').hidden = on === 0;
  }

  function render(data, q) {
    results.textContent = '';
    current = data.results;
    const count = el('p', 's-count', data.count === 1 ? '1 escala encontrada' : `${data.count} escalas encontradas`);
    const small = el('small', '', `De ${data.fromBr} a ${data.toBr}${data.truncated ? ` · mostrando as ${data.results.length} primeiras` : ''}`);
    count.appendChild(small);
    results.appendChild(count);
    if (!data.results.length) {
      results.appendChild(el('div', 's-empty', 'Nenhuma escala com esses filtros.'));
      return;
    }
    const bar = el('div', 's-bulk');
    bar.id = 'bulk';
    bar.append(el('span', 'bulk-info'));
    const all = el('button', 's-secondary bulk-all', `Lembrar de todas (${data.results.length})`);
    all.type = 'button';
    const none = el('button', 's-secondary bulk-none', 'Tirar todos');
    none.type = 'button';
    all.addEventListener('click', async () => {
      all.disabled = true;
      if (await setReminders(current.filter((i) => !i.reminded), true)) {
        results.querySelectorAll('.s-bell').forEach((b) => paintBell(b, true));
      }
      all.disabled = false;
      paintBulk();
    });
    none.addEventListener('click', async () => {
      none.disabled = true;
      if (await setReminders(current.filter((i) => i.reminded), false)) {
        results.querySelectorAll('.s-bell').forEach((b) => paintBell(b, false));
      }
      none.disabled = false;
      paintBulk();
    });
    const btns = el('div', 's-bulk-actions');
    btns.append(all, none);
    bar.append(btns);
    results.appendChild(bar);

    let last = null;
    data.results.forEach((r) => {
      if (r.date !== last) {
        results.appendChild(el('h2', 's-day', `${r.dateBr} — ${r.weekday}`));
        last = r.date;
      }
      const item = el('article', 's-item');
      const h = el('h3');
      h.append(el('span', '', r.eventName));
      if (r.eventType) h.append(el('span', 's-chip', r.eventType));
      item.appendChild(h);
      const ul = el('ul');
      r.lines.forEach((l) => {
        const li = el('li');
        if (l.role) li.append(`${l.role}: `);
        li.append(highlighted(l.name, q));
        if (l.note) li.append(` — ${l.note}`);
        ul.appendChild(li);
      });
      item.appendChild(ul);
      if (!r.all) item.appendChild(el('p', 's-more', 'Mostrando só quem combina com os filtros.'));
      const bell = el('button', 's-bell');
      bell.type = 'button';
      paintBell(bell, !!r.reminded);
      bell.addEventListener('click', async () => {
        bell.disabled = true;
        if (await setReminders([r], !r.reminded)) paintBell(bell, r.reminded);
        bell.disabled = false;
        paintBulk();
      });
      item.appendChild(bell);
      results.appendChild(item);
    });
    paintBulk();
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    err.textContent = '';
    const q = fQ.value.trim();
    if (q && q.length < minQuery) {
      err.textContent = `Digite pelo menos ${minQuery} letras na descrição.`;
      fQ.focus();
      return;
    }
    if (fFrom.value && fTo.value && fTo.value < fFrom.value) {
      err.textContent = 'A data final precisa ser igual ou depois da inicial.';
      return;
    }
    btn.disabled = true;
    btn.textContent = 'Pesquisando…';
    try {
      const { ok, data } = await api('search', { event: fEvent.value, role: fRole.value, from: fFrom.value, to: fTo.value, q });
      if (!ok) {
        err.textContent = data.error || 'Algo deu errado. Tente novamente.';
        return;
      }
      render(data, q);
      results.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } catch {
      err.textContent = 'Não consegui falar com o servidor.';
    } finally {
      btn.disabled = false;
      btn.textContent = 'Pesquisar';
    }
  });

  $('clear-button').addEventListener('click', () => {
    form.reset();
    err.textContent = '';
    results.textContent = '';
  });

  api('search/options').then(({ ok, data }) => { if (ok) fillOptions(data); });
}());
