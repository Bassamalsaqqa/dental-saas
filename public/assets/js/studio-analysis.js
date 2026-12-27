/* Report navigation and record links. Amounts and pagination come from the server. */
(() => {
  'use strict';

  const workspace = document.querySelector('.analysis-workspace');
  if (!workspace) return;

  const panels = [...workspace.querySelectorAll('[data-analysis-panel]')];
  const links = [...workspace.querySelectorAll('[data-analysis-target]')];
  const tabs = [...workspace.querySelectorAll('.analysis-task-navigation [data-analysis-target]')];

  function selectPanel(moveFocus = false) {
    const target = links.find(link => link.hash === location.hash);
    const chosen = target?.dataset.analysisTarget || 'cash';
    const panel = panels.find(item => item.dataset.analysisPanel === chosen);
    for (const item of panels) item.hidden = item !== panel;
    const period = workspace.querySelector('.analysis-period');
    if (period) {
      const action = new URL(period.action);
      action.hash = target?.hash || '';
      period.action = action.href;
    }
    for (const tab of tabs) {
      if (tab.dataset.analysisTarget === chosen) tab.setAttribute('aria-current', 'true');
      else tab.removeAttribute('aria-current');
    }

    if (moveFocus && panel) {
      const destination = document.getElementById(location.hash.slice(1)) || panel;
      const heading = destination.querySelector('h2') || destination;
      heading.tabIndex = -1;
      heading.focus({ preventScroll: true });
      destination.scrollIntoView();
    }
  }

  window.addEventListener('popstate', () => selectPanel());
  window.addEventListener('hashchange', () => selectPanel(!!location.hash && !history.state?.analysisTab));
  for (const link of links) {
    link.addEventListener('click', event => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      const ordinary = tabs.includes(link);
      if (location.hash !== link.hash) {
        history.pushState({ analysisTab: ordinary }, '', link.href);
      }
      selectPanel(!ordinary);
      if (ordinary) link.focus({ preventScroll: true });
    });
  }
  selectPanel();
  // One row per calendar month in the filtered range. Keep only position in this history entry.
  const series = workspace.querySelector('.analysis-monthly-series');
  const months = [...workspace.querySelectorAll('.analysis-monthly-series > a.analysis-detail')];
  months.forEach((link, index) => link.addEventListener('click', event => {
    if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    history.replaceState({...history.state, analysisPosition: {index, top: series.scrollTop}}, '');
  }));
  window.addEventListener('pageshow', async () => {
    const position = history.state?.analysisPosition;
    if (!position) return;
    const {analysisPosition, ...rest} = history.state;
    history.replaceState(rest, '');
    const {index, top} = position;
    if (!Number.isInteger(index) || !months[index] || !Number.isFinite(top) || top < 0) return;
    const link = months[index];
    await document.fonts.ready;
    // Native scroll restoration and the responsive table layout run after pageshow.
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    if (!link.getClientRects().length || ![document.body, link, series].includes(document.activeElement)) return;
    series.scrollTop = top;
    link.focus({preventScroll:true});
    link.scrollIntoView({block:'nearest', inline:'nearest'});
  });
  // The browser can move focus back to the fragment after deferred scripts run.
  const entry = location.hash;
  if (entry && !history.state?.analysisPosition) {
    const focusEntry = () => requestAnimationFrame(() => {
      if (location.hash === entry && document.activeElement === document.body) selectPanel(true);
    });
    if (document.readyState === 'complete') focusEntry();
    else window.addEventListener('load', focusEntry, { once: true });
  }
  workspace.querySelector('[data-analysis-print]')?.addEventListener('click', () => print());
  workspace.addEventListener('click', event => {
    const row = event.target.closest('tr[data-href]');
    if (!row || event.defaultPrevented || event.button !== 0
      || event.target.closest('a,button,input,select,textarea') || String(getSelection()).trim()) return;
    if (event.ctrlKey || event.metaKey || event.shiftKey) window.open(row.dataset.href, '_blank', 'noopener');
    else location.assign(row.dataset.href);
  });
})();
