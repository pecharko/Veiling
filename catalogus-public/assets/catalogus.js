'use strict';
(() => {
  const legacyCatalogUrl = document.body.dataset.legacyCatalogUrl;
  if (legacyCatalogUrl) {
    const forwardLegacyCatalog = () => {
      if (window.location.hash === '#catalogus') window.location.replace(legacyCatalogUrl);
    };
    forwardLegacyCatalog();
    window.addEventListener('hashchange', forwardLegacyCatalog);
  }
  const KEY = 'veiling_catalogus_favorieten_v4';
  const getSaved = () => { try { const x = JSON.parse(localStorage.getItem(KEY) || '[]'); return Array.isArray(x) ? x.filter(n => Number.isInteger(n) && n > 0).slice(0, 300) : []; } catch { return []; } };
  const favoriteCheckUrl = document.currentScript?.dataset.favoriteCheckUrl;
  let saved = getSaved();

  async function checkSavedFavorites() {
    if (!favoriteCheckUrl || saved.length === 0) return;
    try {
      const sessionKey = KEY + '_checked';
      if (sessionStorage.getItem(sessionKey)) return;
      sessionStorage.setItem(sessionKey, '1');

      const requested = new Set(saved);
      const url = new URL(favoriteCheckUrl, window.location.href);
      url.searchParams.set('nummers', [...requested].join(','));
      const response = await fetch(url, { cache: 'no-store' });
      if (!response.ok) return;
      const { visible } = await response.json();
      if (!Array.isArray(visible) || !visible.every(number => requested.has(number))) return;

      const current = getSaved();
      const available = new Set(visible);
      const remaining = current.filter(number => !requested.has(number) || available.has(number));
      if (remaining.length === current.length) return;
      localStorage.setItem(KEY, JSON.stringify(remaining));
      saved = remaining;
      paint();
      updateFavoriteResults();
    } catch { /* Behoud favorieten als de controle of opslag niet beschikbaar is. */ }
  }

  function favoritesUrl(href) {
    const target = new URL(href);
    target.searchParams.set('favorieten', '1');
    target.searchParams.set('nummers', saved.join(','));
    if (!target.hash) target.hash = 'catalogus';
    return target;
  }
  function paint() {
    document.querySelectorAll('[data-favorite]').forEach(btn => {
      const n = Number(btn.dataset.favorite);
      const active = saved.includes(n);
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-pressed', String(active));
      btn.textContent = btn.id === 'detailFavorite' ? (active ? '♥ Opgeslagen als favoriet' : '♡ Bewaar als favoriet') : (active ? '♥' : '♡');
      btn.setAttribute('aria-label', active ? `Verwijder kavel ${n} uit favorieten` : `Bewaar kavel ${n}`);
    });
    for (const link of document.querySelectorAll('[data-header-favorites], #favoritesOnly')) {
      link.hidden = saved.length === 0;
      const count = link.querySelector('[data-favorite-count]');
      if (count) count.textContent = String(saved.length);
      if (!link.hasAttribute('aria-current')) link.href = favoritesUrl(link.href).href;
    }
  }
  function updateFavoriteResults() {
    if (document.body.dataset.favorites !== '1') return;
    const current = new URL(window.location.href);
    current.searchParams.delete('pagina');
    if (saved.length > 0) {
      refreshCatalogResults(favoritesUrl(current.href), { keepScroll: true });
    } else {
      current.searchParams.delete('favorieten');
      current.searchParams.delete('nummers');
      refreshCatalogResults(current, { keepScroll: true });
    }
  }

  function refreshSavedFavorites() {
    const hadFavorites = saved.length > 0;
    saved = getSaved();
    paint();
    if (hadFavorites && saved.length === 0) updateFavoriteResults();
  }
  window.addEventListener('pageshow', event => {
    if (event.persisted) refreshSavedFavorites();
  });
  window.addEventListener('storage', event => {
    if (event.key === KEY || event.key === null) refreshSavedFavorites();
  });
  // Delegated favourites also work after switching catalog sections without a reload.
  document.addEventListener('click', event => {
    const btn = event.target.closest('[data-favorite]');
    if (!btn) return;
    const n = Number(btn.dataset.favorite);
    saved = saved.includes(n) ? saved.filter(x => x !== n) : [...saved, n];
    try { localStorage.setItem(KEY, JSON.stringify(saved)); } catch { /* privévenster */ }
    paint();
    updateFavoriteResults();
  });

  let switchingCatalog = false;
  let displayedCatalogUrl = window.location.pathname + window.location.search;
  let filterTimer;
  let filterRequest;

  function stopFiltering() {
    clearTimeout(filterTimer);
    filterRequest?.abort();
  }

  function syncFavoriteLink(html) {
    const nextLinks = html.querySelectorAll('[data-header-favorites]');
    document.querySelectorAll('[data-header-favorites]').forEach((link, index) => {
      if (nextLinks[index]) link.replaceWith(nextLinks[index]);
    });
  }

  function filterCatalog(form) {
    const next = new URL(form.action);
    for (const [key, value] of new FormData(form)) {
      if (value !== '' || key === 'nummers') next.searchParams.set(key, value);
    }
    refreshCatalogResults(next);
  }

  async function refreshCatalogResults(next, { keepScroll = false, pushHistory = false } = {}) {
    const scrollY = window.scrollY;
    stopFiltering();
    const list = document.getElementById('directory-list');
    const actions = document.getElementById('directory-filter-actions');
    const count = document.querySelector('.directory-count');
    const intro = document.querySelector('.directory-intro');
    const request = filterRequest = new AbortController();
    list.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(next, {
        signal: request.signal,
        headers: { 'X-Catalog-Update': 'filters' },
      });
      if (!response.ok) throw new Error('Catalog filters unavailable');
      const html = new DOMParser().parseFromString(await response.text(), 'text/html');
      const nextList = html.getElementById('directory-list');
      const nextActions = html.getElementById('directory-filter-actions');
      const nextCount = html.querySelector('.directory-count');
      const nextIntro = html.querySelector('.directory-intro');
      if (!nextList || !nextActions || !nextCount || !nextIntro) throw new Error('Catalog results missing');
      if (request.signal.aborted) return;
      const focusedToggle = document.activeElement?.closest('[data-catalog-favorites-toggle]');
      list.replaceChildren(...nextList.childNodes);
      actions.replaceWith(nextActions);
      count.textContent = nextCount.textContent;
      intro.replaceWith(nextIntro);
      syncFavoriteLink(html);
      document.body.dataset.favorites = html.body.dataset.favorites;
      const favoriteFields = 'input:is([name="favorieten"], [name="nummers"])';
      const form = document.querySelector('.directory-filters');
      form.querySelectorAll(favoriteFields).forEach(field => field.remove());
      form.prepend(...html.querySelector('.directory-filters').querySelectorAll(favoriteFields));
      const nextTabs = html.querySelectorAll('.catalog-preview-tabs a');
      document.querySelectorAll('.catalog-preview-tabs a').forEach((tab, index) => {
        if (nextTabs[index]) tab.href = nextTabs[index].getAttribute('href');
      });
      displayedCatalogUrl = next.pathname + next.search;
      const url = displayedCatalogUrl + window.location.hash;
      if (pushHistory) window.history.pushState(null, '', url);
      else window.history.replaceState(window.history.state, '', url);
      paint();
      if (focusedToggle) {
        const selector = focusedToggle.matches('[data-header-favorites]')
          ? (focusedToggle.id ? '#favoriteLink' : '.public-mobile-menu [data-header-favorites]')
          : '#directory-filter-actions [data-catalog-favorites-toggle]';
        document.querySelector(selector)?.focus({ preventScroll: true });
      }
      if (keepScroll) window.scrollTo({ top: scrollY, behavior: 'instant' });
    } catch (_) {
      if (!request.signal.aborted) window.location.assign(next.href);
    } finally {
      if (filterRequest === request) {
        filterRequest = undefined;
        list.removeAttribute('aria-busy');
      }
    }
  }

  function scheduleCatalogFilter(event) {
    const search = event.target.closest('.directory-filters input[type="search"]');
    if (!search || event.isComposing || switchingCatalog) return;
    stopFiltering();
    filterTimer = setTimeout(() => filterCatalog(search.form), 220);
  }
  document.addEventListener('input', scheduleCatalogFilter);
  document.addEventListener('compositionend', scheduleCatalogFilter);
  document.addEventListener('change', event => {
    const select = event.target.closest('.directory-filters select');
    if (select && !switchingCatalog) filterCatalog(select.form);
  });
  document.addEventListener('submit', event => {
    const form = event.target.closest('.directory-filters');
    if (!form) return;
    event.preventDefault();
    if (!switchingCatalog) filterCatalog(form);
  });

  document.addEventListener('click', event => {
    const toggle = event.target.closest('a[data-catalog-favorites-toggle]');
    if (!toggle || event.defaultPrevented || event.button !== 0 || event.metaKey ||
        event.ctrlKey || event.shiftKey || event.altKey || switchingCatalog) return;
    event.preventDefault();
    refreshCatalogResults(new URL(toggle.href), { keepScroll: true, pushHistory: true });
  });

  // Change between Veiling / Marktplaats in place. The ordinary href is a fallback.
  window.addEventListener('popstate', () => {
    const requestedCatalogUrl = window.location.pathname + window.location.search;
    if (requestedCatalogUrl !== displayedCatalogUrl && document.querySelector('.directory-filters')) {
      window.location.reload();
    }
  });
  document.addEventListener('click', async event => {
    const tab = event.target.closest('.catalog-preview-tabs a');
    if (!tab || event.defaultPrevented || event.button !== 0 || event.metaKey ||
        event.ctrlKey || event.shiftKey || event.altKey || switchingCatalog) return;
    const next = new URL(tab.href, window.location.href);
    if (next.origin !== window.location.origin) return;
    event.preventDefault();
    if (next.pathname === window.location.pathname && next.search === window.location.search) return;
    stopFiltering();
    switchingCatalog = true;
    const oldSection = document.getElementById('catalogus');
    const oldScrollY = window.scrollY;
    try {
      const response = await fetch(next, { credentials: 'same-origin', headers: { 'Accept': 'text/html' } });
      if (!response.ok) throw new Error('Catalog switch unavailable');
      const html = new DOMParser().parseFromString(await response.text(), 'text/html');
      const newSection = html.getElementById('catalogus');
      if (!oldSection || !newSection || !newSection.querySelector('.catalog-preview-tabs')) {
        throw new Error('Catalog section missing');
      }
      oldSection.replaceWith(document.importNode(newSection, true));
      syncFavoriteLink(html);
      window.history.pushState({ catalogSection: true }, '', next.pathname + next.search);
      displayedCatalogUrl = next.pathname + next.search;
      paint();
      window.scrollTo({ top: oldScrollY, behavior: 'instant' });
      document.querySelector('.catalog-preview-tabs a[aria-current="page"]')?.focus({ preventScroll: true });
    } catch (_) {
      // On errors, retain the navigable tab instead of leaving the old content selected.
      window.location.assign(next.href);
    } finally {
      switchingCatalog = false;
    }
  });
  document.querySelectorAll('.gallery-thumb').forEach(btn => btn.addEventListener('click', () => {
    const img = document.querySelector('#mainPhoto');
    if (img) {
      if (btn.dataset.photoSrcset) {
        img.sizes = btn.dataset.photoSizes;
        img.srcset = btn.dataset.photoSrcset;
      } else {
        img.removeAttribute('sizes');
        img.removeAttribute('srcset');
      }
      img.src = btn.dataset.photo;
    }
    document.querySelectorAll('.gallery-thumb').forEach(el => el.setAttribute('aria-pressed', String(el === btn)));
  }));
  // Native delen waar mogelijk; robuuste kopieerfunctie op desktop en bij beperkte HTTPS-context.
  const shareButton = document.getElementById('shareLot');
  const shareLabel = shareButton?.textContent;
  let copyFeedbackTimer;
  if (shareButton) shareButton.addEventListener('click', async () => {
    const shareUrl = new URL(window.location.href);
    shareUrl.hash = ''; // Zorg voor een schone deelbare link.
    const link = shareUrl.toString();
    const title = document.title;
    if (typeof navigator.share === 'function') {
      try {
        await navigator.share({ title, url: link });
        return;
      } catch (err) {
        if (err && err.name === 'AbortError') return; // De gebruiker annuleerde zelf.
        // Onbeschikbare rechten / browserfouten: probeer klembord.
      }
    }
    let copied = false;
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      try {
        await navigator.clipboard.writeText(link);
        copied = true;
      } catch (_) { /* Geen permissie of geen veilige context. */ }
    }
    if (!copied) {
      const field = document.createElement('textarea');
      field.value = link;
      field.setAttribute('readonly', '');
      field.style.position = 'fixed';
      field.style.left = '-9999px';
      document.body.appendChild(field);
      field.select();
      try { copied = document.execCommand('copy'); } catch (_) { copied = false; }
      field.remove();
    }
    if (copied) {
      window.clearTimeout(copyFeedbackTimer);
      shareButton.textContent = '✓ Link gekopieerd';
      copyFeedbackTimer = window.setTimeout(() => { shareButton.textContent = shareLabel; }, 2500);
    } else {
      window.prompt('Kopieer de link naar dit kavel:', link);
    }
  });
  paint();
  checkSavedFavorites();
})();
