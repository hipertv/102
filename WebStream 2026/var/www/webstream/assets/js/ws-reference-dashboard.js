/* WEBSTREAM V4: espelha exclusivamente valores reais já renderizados pelo código original.
   Não cria dados, não faz requisições, não modifica endpoints nem eventos de botões. */
(function () {
  'use strict';
  function ready() {
    var badges = document.querySelectorAll('[data-ws-ref-source]');
    badges.forEach(function (badge) {
      var sourceId = badge.getAttribute('data-ws-ref-source');
      // IDs fixos criados pelo próprio PHP do dashboard; sem selectors externos arbitrários.
      if (!/^(clientsTotalActive|clientsTotalInactive|clientsTotalTotal|clientsTotalConnections)$/.test(sourceId || '')) return;
      var source = document.getElementById(sourceId);
      if (!source) return;
      var last = '';
      function sync() {
        var raw = (source.textContent || '').trim();
        var safe = raw && raw !== 'undefined' && raw !== 'null' ? raw : '—';
        if (safe !== last) { badge.textContent = safe; last = safe; }
      }
      sync();
      var observer = new MutationObserver(sync);
      observer.observe(source, { characterData: true, subtree: true, childList: true });
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready, {once: true});
  else ready();
}());
