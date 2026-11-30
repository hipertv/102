/* WEBSTREAM R9: busca local e grupos de Teste Rápido.
 * Não cria testes, altera créditos ou substitui os eventos de dashboard-real.js.
 */
(function () {
    'use strict';

    function ready() {
        var root = document.querySelector('body[data-ws-page="dashboard"] main.app-content .dashboard-page');
        if (!root) return;

        var search = root.querySelector('#dashboardQuickSearch');
        var empty = root.querySelector('#dashboardQuickSearchStatus');
        var groups = Array.from(root.querySelectorAll('[data-quick-group]')).map(function (group) {
            var toggle = group.querySelector('[data-quick-toggle]');
            var plans = group.querySelector('[data-quick-plans]');
            return {
                element: group,
                toggle: toggle,
                plans: plans,
                expanded: !toggle || toggle.getAttribute('aria-expanded') !== 'false',
                name: normalize(toggle ? toggle.textContent : ''),
                buttons: Array.from(group.querySelectorAll('.quick-test-generate')).map(function (button) {
                    return { element: button, text: normalize(button.textContent) };
                })
            };
        });

        function normalize(value) {
            var text = String(value || '').toLocaleLowerCase('pt-BR');
            if (typeof text.normalize === 'function') text = text.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
            return text.replace(/\s+/g, ' ').trim();
        }

        function expand(group, expanded) {
            if (group.toggle) group.toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            if (group.plans) group.plans.hidden = !expanded;
        }

        groups.forEach(function (group) {
            if (!group.toggle || !group.plans) return;
            group.toggle.addEventListener('click', function () {
                group.expanded = group.toggle.getAttribute('aria-expanded') !== 'true';
                expand(group, group.expanded);
            });
        });

        if (search) {
            search.addEventListener('input', function () {
                var query = normalize(search.value);
                var visible = 0;
                groups.forEach(function (group) {
                    var serverMatches = !query || group.name.indexOf(query) !== -1;
                    var matchingPlans = 0;
                    group.buttons.forEach(function (plan) {
                        var matches = serverMatches || plan.text.indexOf(query) !== -1;
                        plan.element.hidden = !matches;
                        if (matches) matchingPlans++;
                    });
                    var show = !query || matchingPlans > 0 || serverMatches;
                    group.element.hidden = !show;
                    if (show) visible++;
                    expand(group, query && show ? true : group.expanded);
                });
                if (empty) empty.hidden = !query || visible > 0;
            });
        }

        // Apenas opções de desenho dos gráficos existentes, sem tocar em séries ou valores.
        function styleCharts() {
            if (!window.Chart || typeof window.Chart.getChart !== 'function') return;
            var dark = document.documentElement.getAttribute('data-ws-theme') === 'dark';
            var ink = dark ? '#becde0' : '#53647b';
            var line = dark ? 'rgba(171,193,223,.14)' : 'rgba(93,115,146,.14)';
            root.querySelectorAll('canvas').forEach(function (canvas) {
                var chart = window.Chart.getChart(canvas);
                if (!chart || !chart.options.scales) return;
                ['x', 'y'].forEach(function (axis) {
                    var scale = chart.options.scales[axis];
                    if (!scale) return;
                    scale.ticks.color = ink;
                    scale.ticks.font = Object.assign({}, scale.ticks.font, { size: 11 });
                    if (axis === 'x') {
                        scale.ticks.autoSkip = true;
                        scale.ticks.maxTicksLimit = 8;
                        scale.ticks.maxRotation = 0;
                    } else if (scale.grid) {
                        scale.grid.color = line;
                    }
                });
                chart.update('none');
            });
        }
        styleCharts();
        new MutationObserver(styleCharts).observe(document.documentElement, { attributes: true, attributeFilter: ['data-ws-theme'] });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready, { once: true });
    else ready();
}());
