'use strict';

// Win.Calend — frontend genérico: mostra mensagens e opções vindas do servidor e envia respostas.
// Toda a lógica do fluxo fica no servidor.

(function main() {
  const $ = (id) => document.getElementById(id);
  const loginView = $('login-view');
  const chatView = $('chat-view');
  const loginForm = $('login-form');
  const loginError = $('login-error');
  const loginButton = $('login-button');
  const messages = $('messages');
  const composer = $('composer');
  const chatForm = $('chat-form');
  const chatInput = $('chat-input');
  const sendButton = $('send-button');
  const cancelButton = $('cancel-button');
  const logoutButton = $('logout-button');
  const offline = $('offline');
  const pickerWrap = $('picker-wrap');
  const pickerInput = $('picker-input');

  let busy = false;
  let inputMode = null;

  // ---------- utilidades ----------

  function escapeHtml(text) {
    return String(text)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  /** Texto do servidor -> HTML seguro, com **negrito**. */
  function richText(text) {
    return escapeHtml(text).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
  }

  async function api(path, body) {
    const res = await fetch(`api/index.php?route=${encodeURIComponent(path)}`, {
      method: body === undefined ? 'GET' : 'POST',
      headers: body === undefined ? {} : { 'Content-Type': 'application/json' },
      body: body === undefined ? undefined : JSON.stringify(body),
      credentials: 'same-origin',
    });
    let data = {};
    try { data = await res.json(); } catch { /* resposta vazia */ }
    return { status: res.status, ok: res.ok, data };
  }

  function scrollToEnd() {
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    messages.scrollTo({ top: messages.scrollHeight, behavior: reduce ? 'auto' : 'smooth' });
  }

  // ---------- telas ----------

  function showLogin(message) {
    chatView.hidden = true;
    loginView.hidden = false;
    loginError.textContent = message || '';
    messages.textContent = '';
    $('password').value = '';
    setTimeout(() => $('username').focus(), 50);
  }

  function showChat() {
    loginView.hidden = true;
    chatView.hidden = false;
  }

  // ---------- mensagens ----------

  function clock() {
    const d = new Date();
    return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
  }

  const TICKS = '<svg class="ticks" viewBox="0 0 16 11" width="16" height="11" aria-hidden="true"><path d="M1 6l3 3L10.5 2.5M6.5 8.5 7.5 9.5 14.5 2.5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>';

  function addBubble(text, side) {
    const el = document.createElement('div');
    const isList = side === 'in' && text.startsWith('Calendário de');
    const last = messages.lastElementChild;
    const tail = !(last && last.classList.contains('bubble') && last.classList.contains(side) && !last.classList.contains('typing'));
    el.className = `bubble ${side}${tail ? ' tail' : ''}${isList ? ' list' : ''}`;
    el.innerHTML = `${richText(text)}<span class="meta-spacer"></span><span class="meta">${clock()}${side === 'out' ? TICKS : ''}</span>`;
    messages.appendChild(el);
    return el;
  }

  function addDayChip() {
    const chip = document.createElement('div');
    chip.className = 'day-chip';
    chip.textContent = 'Hoje';
    messages.appendChild(chip);
  }

  function setStatus(text) {
    $('chat-status').textContent = text;
  }

  function showTyping() {
    const el = document.createElement('div');
    const last = messages.lastElementChild;
    const tail = !(last && last.classList.contains('bubble') && last.classList.contains('in'));
    el.className = `bubble in typing${tail ? ' tail' : ''}`;
    el.setAttribute('aria-label', 'Win.Calend está digitando');
    el.innerHTML = '<span></span><span></span><span></span>';
    messages.appendChild(el);
    scrollToEnd();
    return el;
  }

  function closeOpenOptions() {
    messages.querySelectorAll('.options:not(.answered)').forEach((el) => {
      el.classList.add('answered');
      el.querySelectorAll('button').forEach((b) => { b.disabled = true; });
    });
  }

  function renderOptions(options) {
    if (!options || options.length === 0) return;
    const wrap = document.createElement('div');
    wrap.className = 'options';
    wrap.setAttribute('role', 'group');
    wrap.setAttribute('aria-label', 'Opções');

    let group = null;
    let currentGroup;
    let cancelGroup = null;

    options.forEach((o) => {
      const isCancel = o.role === 'cancel';
      if (isCancel) {
        cancelGroup = cancelGroup || document.createElement('div');
        cancelGroup.className = 'option-group';
      } else if (!group || o.group !== currentGroup) {
        if (o.group) {
          const h = document.createElement('div');
          h.className = 'section-header';
          h.textContent = o.group;
          wrap.appendChild(h);
        }
        group = document.createElement('div');
        group.className = 'option-group';
        wrap.appendChild(group);
        currentGroup = o.group;
      }

      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = `option${o.role ? ` ${o.role}` : ''}`;
      const label = document.createElement('span');
      label.textContent = o.label.replace(/^\d+\.\s*/, '');
      btn.appendChild(label);
      if (!isCancel && o.role !== 'destructive' && o.role !== 'primary') {
        const chev = document.createElement('span');
        chev.className = 'chev';
        chev.setAttribute('aria-hidden', 'true');
        chev.textContent = '›';
        btn.appendChild(chev);
      }
      btn.setAttribute('aria-label', o.label);
      btn.addEventListener('click', () => {
        if (busy) return;
        wrap.querySelectorAll('button').forEach((b) => { b.disabled = true; });
        send({ optionId: o.id }, o.label.replace(/^\d+\.\s*/, ''));
      });
      (isCancel ? cancelGroup : group).appendChild(btn);
    });

    if (cancelGroup) wrap.appendChild(cancelGroup);
    messages.appendChild(wrap);
  }

  /** Texto no formato do WhatsApp (*negrito*) -> HTML seguro para a prévia. */
  function whatsappHtml(text) {
    return escapeHtml(text).replace(/\*([^*\n]+)\*/g, '<strong>$1</strong>');
  }

  async function copyText(text) {
    try {
      await navigator.clipboard.writeText(text);
      return true;
    } catch {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', '');
      ta.style.position = 'fixed';
      ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      ta.setSelectionRange(0, text.length);
      let ok = false;
      try { ok = document.execCommand('copy'); } catch { ok = false; }
      ta.remove();
      return ok;
    }
  }

  function renderShare(share) {
    if (!share || !share.text) return;
    const card = document.createElement('div');
    card.className = 'share-card';

    const head = document.createElement('div');
    head.className = 'share-head';
    head.textContent = 'Prévia para o WhatsApp';

    const pre = document.createElement('div');
    pre.className = 'share-text';
    pre.innerHTML = whatsappHtml(share.text);

    const actions = document.createElement('div');
    actions.className = 'share-actions';

    const copy = document.createElement('button');
    copy.type = 'button';
    copy.className = 'share-btn';
    copy.textContent = 'Copiar';
    copy.addEventListener('click', async () => {
      const ok = await copyText(share.text);
      copy.textContent = ok ? 'Copiado ✓' : 'Não consegui copiar';
      setTimeout(() => { copy.textContent = 'Copiar'; }, 2000);
    });

    const wa = document.createElement('a');
    wa.className = 'share-btn wa';
    wa.href = `https://wa.me/?text=${encodeURIComponent(share.text)}`;
    wa.target = '_blank';
    wa.rel = 'noopener';
    wa.textContent = 'WhatsApp';

    actions.append(copy, wa);
    card.append(head, pre, actions);
    messages.appendChild(card);
  }

  function applyInput(input) {
    const type = input && input.type === 'text' ? 'text' : 'none';
    inputMode = type === 'text' ? input.mode || null : null;
    composer.classList.toggle('no-input', type !== 'text');
    chatInput.value = '';
    chatInput.placeholder = (input && input.placeholder) || 'Digite aqui';
    chatInput.setAttribute('inputmode', inputMode ? 'numeric' : 'text');
    chatInput.setAttribute('autocapitalize', inputMode ? 'off' : 'sentences');
    // Data: digitar ou escolher no calendário do aparelho.
    const picker = inputMode === 'date' || inputMode === 'month';
    pickerWrap.hidden = !picker;
    if (picker) {
      pickerInput.type = inputMode;
      pickerInput.value = '';
      chatInput.placeholder = inputMode === 'date' ? 'DD/MM/AAAA' : 'MM/AAAA';
    }
    sendButton.disabled = true;
    if (type === 'text' && window.matchMedia('(hover: hover)').matches) chatInput.focus();
  }

  function render(data) {
    const msgs = data.messages || [];
    // A prévia do WhatsApp entra antes da última pergunta.
    const splitAt = data.share && msgs.length > 1 ? msgs.length - 1 : msgs.length;
    msgs.slice(0, splitAt).forEach((m) => addBubble(m, 'in'));
    renderShare(data.share);
    msgs.slice(splitAt).forEach((m) => addBubble(m, 'in'));
    renderOptions(data.options);
    applyInput(data.input);
    cancelButton.hidden = !data.inFlow;
    scrollToEnd();
  }

  // ---------- envio ----------

  async function send(payload, echo) {
    if (busy) return;
    busy = true;
    closeOpenOptions();
    if (echo) addBubble(echo, 'out');
    const typing = showTyping();
    setStatus('digitando…');
    try {
      const { status, ok, data } = await api('chat', payload);
      typing.remove();
      setStatus('online');
      if (status === 401) {
        showLogin('Sua sessão expirou. Entre novamente.');
        return;
      }
      if (!ok) {
        addBubble(data.error || 'Algo deu errado. Tente novamente.', 'in');
        scrollToEnd();
        return;
      }
      if (data.logout) {
        render({ messages: data.messages });
        setTimeout(() => showLogin(), 700);
        return;
      }
      render(data);
    } catch {
      typing.remove();
      setStatus('online');
      addBubble('Não consegui falar com o servidor. Verifique a conexão e tente de novo.', 'in');
      scrollToEnd();
    } finally {
      busy = false;
    }
  }

  async function startChat() {
    showChat();
    messages.textContent = '';
    addDayChip();
    const typing = showTyping();
    const { status, data } = await api('chat/start', {});
    typing.remove();
    if (status === 401) {
      showLogin();
      return;
    }
    render(data);
  }

  /** Máscara de data/mês para o teclado numérico: 12012026 -> 12/01/2026 */
  function mask(value) {
    const digits = value.replace(/\D/g, '');
    if (inputMode === 'date') {
      const d = digits.slice(0, 8);
      if (d.length <= 2) return d;
      if (d.length <= 4) return `${d.slice(0, 2)}/${d.slice(2)}`;
      return `${d.slice(0, 2)}/${d.slice(2, 4)}/${d.slice(4)}`;
    }
    if (inputMode === 'month') {
      const d = digits.slice(0, 6);
      return d.length <= 2 ? d : `${d.slice(0, 2)}/${d.slice(2)}`;
    }
    return value;
  }

  // ---------- eventos ----------

  loginForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const username = $('username').value.trim();
    const password = $('password').value;
    if (!username || !password) {
      loginError.textContent = 'Preencha usuário e senha.';
      return;
    }
    loginButton.disabled = true;
    loginError.textContent = '';
    try {
      const { ok, data } = await api('login', { username, password });
      if (!ok) {
        loginError.textContent = data.error || 'Usuário ou senha inválidos';
        return;
      }
      $('password').value = '';
      await startChat();
    } catch {
      loginError.textContent = 'Não consegui falar com o servidor.';
    } finally {
      loginButton.disabled = false;
    }
  });

  chatInput.addEventListener('input', () => {
    if (inputMode && !/[^\d/]/.test(chatInput.value)) {
      const masked = mask(chatInput.value);
      if (masked !== chatInput.value) chatInput.value = masked;
    }
    sendButton.disabled = chatInput.value.trim() === '';
  });

  chatForm.addEventListener('submit', (e) => {
    e.preventDefault();
    const text = chatInput.value.trim();
    if (!text || busy) return;
    chatInput.value = '';
    sendButton.disabled = true;
    send({ text }, text);
  });

  // Calendário: o campo nativo cobre o botão; no computador abre com showPicker().
  pickerInput.addEventListener('click', () => {
    if (typeof pickerInput.showPicker === 'function') {
      try { pickerInput.showPicker(); } catch { /* o navegador abre sozinho */ }
    }
  });

  pickerInput.addEventListener('change', () => {
    const v = pickerInput.value;
    if (!v || busy) return;
    let text = '';
    let m = v.match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (m) text = `${m[3]}/${m[2]}/${m[1]}`;
    m = v.match(/^(\d{4})-(\d{2})$/);
    if (m) text = `${m[2]}/${m[1]}`;
    if (!text) return;
    chatInput.value = '';
    sendButton.disabled = true;
    send({ text }, text);
  });

  cancelButton.addEventListener('click', () => send({ text: 'cancelar' }, 'Cancelar'));

  logoutButton.addEventListener('click', async () => {
    await api('logout', {}).catch(() => {});
    showLogin();
  });

  function updateOnline() { offline.hidden = navigator.onLine; }
  window.addEventListener('online', updateOnline);
  window.addEventListener('offline', updateOnline);
  updateOnline();

  // ---------- início ----------

  api('me').then(({ ok }) => (ok ? startChat() : showLogin())).catch(() => showLogin());
}());
