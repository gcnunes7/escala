'use strict';

// Treinamento: operador vê só o dele; líder e administrador escolhem entre os três.
(function main() {
  const tabs = document.getElementById('tabs');
  const loading = document.getElementById('loading');
  const ORDER = ['operador', 'lider', 'admin'];

  function allowed(level) {
    return level === 'admin' || level === 'lider' ? ORDER : ['operador'];
  }

  function show(name, list, push) {
    const tab = list.includes(name) ? name : list[0];
    ORDER.forEach((n) => {
      document.getElementById(`sec-${n}`).hidden = n !== tab;
      const b = tabs.querySelector(`[data-tab="${n}"]`);
      b.setAttribute('aria-selected', String(n === tab));
    });
    if (push) history.replaceState(null, '', `#${tab}`);
    window.scrollTo({ top: 0 });
  }

  fetch('api/index.php?route=me', { credentials: 'same-origin' })
    .then((r) => (r.status === 401 ? null : r.json()))
    .then((me) => {
      if (!me) {
        location.replace('./');
        return;
      }
      loading.remove();
      const level = me.level || (me.role === 'admin' ? 'admin' : 'operador');
      const list = allowed(level);
      tabs.querySelectorAll('button').forEach((b) => {
        b.hidden = !list.includes(b.dataset.tab);
        b.addEventListener('click', () => show(b.dataset.tab, list, true));
      });
      tabs.hidden = list.length === 1;
      document.querySelectorAll('[data-go]').forEach((a) => a.addEventListener('click', (e) => {
        e.preventDefault();
        show(a.dataset.go, list, true);
      }));
      const fromHash = location.hash.replace('#', '');
      const start = ORDER.includes(fromHash) ? fromHash : (level === 'admin' ? 'admin' : level === 'lider' ? 'lider' : 'operador');
      show(start, list, false);
    })
    .catch(() => { loading.textContent = 'Não consegui carregar. Verifique a conexão.'; });
}());
