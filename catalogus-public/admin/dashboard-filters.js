(() => {
  'use strict';

  const form = document.querySelector('[data-dashboard-filters]');
  if (!form) return;
  const search = form.querySelector('input[type="search"]');
  const status = document.querySelector('[data-dashboard-filter-status]');
  const partSelector = '[data-dashboard-filter-part]';
  let timer;
  let request;
  let displayedUrl = location.pathname + location.search;

  async function applyFilters() {
    const next = new URL(form.action);
    next.search = '';
    next.hash = '';
    for (const [key, value] of new FormData(form)) {
      if (value !== '') next.searchParams.append(key, value);
    }
    if (next.pathname + next.search === displayedUrl) return;

    const controller = new AbortController();
    request = controller;
    try {
      const response = await fetch(next, {
        signal: controller.signal,
        headers: { Accept: 'text/html' },
        cache: 'no-store'
      });
      if (!response.ok || response.redirected) throw new Error('Filterresultaten niet beschikbaar.');

      const result = new DOMParser().parseFromString(await response.text(), 'text/html');
      if (controller.signal.aborted) return;
      const count = result.querySelector('[data-dashboard-result-count]');
      const parts = [...document.querySelectorAll(partSelector)].map(current => [
        current,
        result.querySelector(`[data-dashboard-filter-part="${current.dataset.dashboardFilterPart}"]`)
      ]);
      if (!count || parts.some(([, replacement]) => !replacement)) {
        throw new Error('Filterresultaten ontbreken.');
      }

      for (const [current, replacement] of parts) current.replaceWith(replacement);
      history.pushState(null, '', next);
      displayedUrl = next.pathname + next.search;
      status.textContent = count.textContent;
      document.dispatchEvent(new Event('dashboard:filtered'));
    } catch {
      if (!controller.signal.aborted) location.assign(next);
    } finally {
      if (request === controller) request = null;
    }
  }

  function schedule(delay = 0) {
    clearTimeout(timer);
    request?.abort();
    if (delay) timer = setTimeout(applyFilters, delay);
    else void applyFilters();
  }

  form.addEventListener('change', event => {
    if (event.target.matches('select')) schedule();
  });
  search.addEventListener('input', event => {
    if (!event.isComposing) schedule(250);
  });
  search.addEventListener('compositionend', () => schedule(250));
  form.addEventListener('submit', event => {
    event.preventDefault();
    schedule();
  });
  window.addEventListener('popstate', () => {
    if (location.pathname + location.search !== displayedUrl) {
      clearTimeout(timer);
      request?.abort();
      location.reload();
    }
  });
})();
