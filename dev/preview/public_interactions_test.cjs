/* Browser regressions for the synthetic catalogue: branding, favorites, sharing and lot navigation. */
const assert = require('node:assert/strict');

const brandPages = [
  '/index.php', '/kavels.php', '/kunstenaar-interesse.php', '/kunstwerk-interesse.php',
  '/kunstenaars.php', '/goede-doel.php', '/vorige-editie.php',
];

async function visit(page, base, path) {
  const response = await page.goto(base + path);
  assert.equal(response.status(), 200, path);
}

async function checkBrand(page, base) {
  for (const path of brandPages) {
    await visit(page, base, path);
    const brand = page.getByRole('link', { name: '41 Lokeren - naar startpagina', exact: true });
    assert.equal(await brand.count(), 1, path);
    assert.equal(await brand.getAttribute('href'), '/index.php', path);
    const expectedBrand = '41 LOKEREN';
    assert.equal((await brand.textContent()).replace(/\s+/g, ' ').trim(), expectedBrand, path);
    const logo = brand.locator('.brand-mark');
    assert.equal(await logo.getAttribute('aria-hidden'), 'true');
    assert.equal(await logo.isVisible(), true);
    const logoUrl = await logo.evaluate(el => getComputedStyle(el).backgroundImage);
    assert.equal(await brand.locator('small').count(), 0);
    const imageUrl = new URL(logoUrl.match(/url\(["']?(.*?)["']?\)/)[1]);
    assert.equal(imageUrl.origin, base);
    assert.equal(imageUrl.pathname, '/foto.php', path);
    assert.equal(imageUrl.searchParams.get('pad'), 'assets/logo-41-club-lokeren-192.webp', path);
    assert.equal((await page.request.get(imageUrl.href)).status(), 200);
    await brand.evaluate(el => {
      for (const styleSheet of el.ownerDocument.styleSheets) styleSheet.disabled = true;
    });
    assert.equal((await brand.innerText()).replace(/\s+/g, ' ').trim(), expectedBrand, path);
  }
  await page.getByRole('link', { name: '41 Lokeren - naar startpagina', exact: true }).click();
  await page.waitForURL(base + '/index.php');
}

async function checkFavorites(page, base, lot) {
  const detailPath = '/kavel.php?nr=' + lot;
  const detailFavorite = page.locator('#detailFavorite');
  const cardFavorite = page.locator('.directory-card [data-favorite="' + lot + '"]');
  const checkState = async (button, active) => {
    assert.equal(await button.getAttribute('aria-pressed'), String(active));
    assert.equal(await button.evaluate(el => el.classList.contains('active')), active);
  };

  await visit(page, base, detailPath);
  await checkState(detailFavorite, false);
  await detailFavorite.click();
  await checkState(detailFavorite, true);
  await page.reload();
  await checkState(detailFavorite, true);
  await page.getByRole('link', { name: '← Terug naar de catalogus' }).click();
  await page.waitForURL(base + '/kavels.php#kavelresultaten');
  await checkState(cardFavorite, true);
  const headerFavorite = page.locator('#favoriteLink');
  const toggleFavorites = async (control, enabled) => {
    await control.scrollIntoViewIfNeeded();
    const scrollY = await page.evaluate(() => {
      document.body.dataset.favoriteToggleTest = 'same-page';
      return window.scrollY;
    });
    await control.click();
    await page.waitForURL(url => url.searchParams.has('favorieten') === enabled);
    assert.equal(await page.locator('body').getAttribute('data-favorite-toggle-test'), 'same-page');
    assert.equal(await page.evaluate(() => window.scrollY), scrollY);
  };
  if (await headerFavorite.isVisible()) {
    await toggleFavorites(headerFavorite, true);
    await page.mouse.move(0, 0);
    const offer = page.locator('.header-nav .public-header-offer');
    const background = element => element.evaluate(el => getComputedStyle(el).backgroundColor);
    assert.equal(await background(headerFavorite), await background(offer));
    assert.equal(await headerFavorite.getAttribute('aria-label'), 'Toon alle kavels');
    await toggleFavorites(headerFavorite, false);
    assert.notEqual(await background(headerFavorite), await background(offer));
    assert(await page.locator('.directory-card').count() > 1);
  }
  const showAll = page.locator('.directory-filter-actions').getByRole('link', {name:'Toon alle kavels', exact:true});
  await toggleFavorites(page.locator('#favoritesOnly'), true);
  await toggleFavorites(showAll, false);
  await toggleFavorites(page.locator('#favoritesOnly'), true);
  assert.equal(new URL(page.url()).searchParams.get('nummers'), String(lot));
  assert.equal(await page.locator('.directory-card').count(), 1);
  await checkState(cardFavorite, true);
  assert.equal(await page.locator('.directory-filter-actions').getByRole('link', {name:'Toon alle kavels', exact:true}).count(), 1);
  await page.getByRole('searchbox').fill(String(lot));
  await page.waitForURL(url => url.searchParams.get('zoek') === String(lot));
  const scrollY = await page.evaluate(() => {
    window.scrollBy({top: 120, behavior: 'instant'});
    document.body.dataset.favoriteScrollTest = 'same-page';
    return window.scrollY;
  });
  await cardFavorite.evaluate(el => el.click());
  await page.waitForURL(url => !url.searchParams.has('favorieten') && !url.searchParams.has('nummers'));
  assert.equal(await page.locator('body').getAttribute('data-favorite-scroll-test'), 'same-page');
  assert.equal(await page.evaluate(() => window.scrollY), scrollY);
  assert.equal(new URL(page.url()).searchParams.get('zoek'), String(lot));
  await checkState(cardFavorite, false);
  assert.equal(await headerFavorite.getAttribute('hidden'), '');
  await visit(page, base, '/kavels.php');
  await checkState(cardFavorite, false);
  const favoritesOnly = page.locator('#favoritesOnly');
  for (const link of [headerFavorite, favoritesOnly]) assert.equal(await link.getAttribute('hidden'), '');
  await cardFavorite.click();
  for (const link of [headerFavorite, favoritesOnly]) assert.equal(await link.getAttribute('hidden'), null);
  await cardFavorite.click();
  for (const link of [headerFavorite, favoritesOnly]) assert.equal(await link.getAttribute('hidden'), '');
  await visit(page, base, detailPath);
  await checkState(detailFavorite, false);
}

async function checkCatalogFilters(page, base, lot) {
  await visit(page, base, '/kavels.php');
  const tile = page.locator('.directory-grid > :first-child.invitation-tile');
  assert.equal(await tile.count(), 1);
  assert.match(await tile.locator('a').getAttribute('href'), /kunstwerk-interesse\.php/);
  const mobile = page.viewportSize().width <= 900;
  assert.equal(await tile.isVisible(), !mobile);
  assert.equal(await page.locator('.directory-offer').isVisible(), mobile);
  const category = page.getByLabel('Categorie');
  const option = await category.locator('option[value]:not([value=""])').first().getAttribute('value');
  await category.selectOption(option);
  await page.waitForURL(url => url.searchParams.get('categorie') === option);
  assert.equal(await tile.count(), 0);
  assert(await page.locator('.directory-card').count() > 0);
  await category.selectOption('');
  await page.waitForURL(url => !url.searchParams.has('categorie'));
  assert.equal(await page.getByLabel('Sorteren op').count(), 0);
  assert.equal(await page.getByLabel('Status', { exact: true }).count(), 0);
  assert.equal(await page.getByRole('button', { name: 'Zoeken', exact: true }).count(), 0);
  const search = page.getByRole('searchbox', { name: 'Zoek een kavel' });
  await search.fill(String(lot));
  await page.waitForURL(url => url.searchParams.get('zoek') === String(lot));
  assert.equal(await search.evaluate(el => document.activeElement === el), true);
  const matchingLot = page.locator('.directory-card-link[href="/kavel.php?nr=' + lot + '"]');
  assert.equal(await matchingLot.count(), 1);
  assert.equal(await matchingLot.isVisible(), true);
  const favoriteUrl = new URL(await page.locator('#favoritesOnly').getAttribute('href'), base);
  assert.equal(favoriteUrl.searchParams.get('zoek'), String(lot));
  await page.getByRole('link', { name: 'Wis filters' }).click();
  await page.waitForURL(url => !url.searchParams.has('zoek'));
  assert(await page.locator('.directory-card').count() > 1);
}

async function checkNavigation(page, base, lots, width) {
  for (const index of [0, 1, lots.length - 1]) {
    await visit(page, base, '/kavel.php?nr=' + lots[index]);
    const nav = page.getByRole('navigation', { name: 'Navigeren tussen kavels' });
    for (const [label, target, direction] of [
      ['Vorige', lots[index - 1], 'M19 12H5m7-7-7 7 7 7'],
      ['Volgende', lots[index + 1], 'M5 12h14m-7-7 7 7-7 7'],
    ]) {
      const link = nav.getByRole('link', { name: label, exact: true });
      if (target === undefined) {
        assert.equal(await link.count(), 0, label);
        continue;
      }
      assert.equal(await link.getAttribute('href'), '/kavel.php?nr=' + target);
      assert.equal((await link.textContent()).trim(), label);
      assert.equal(await link.locator('.detail-side-nav-text').isVisible(), width > 767);
      const arrow = link.locator('svg');
      assert.equal(await arrow.isVisible(), width <= 767);
      assert.equal(await arrow.getAttribute('aria-hidden'), 'true');
      assert.equal(await arrow.locator('path').getAttribute('d'), direction);
      if (width <= 767) {
        const box = await link.boundingBox();
        assert(box.width >= 44 && box.height >= 48, label + ' touch target');
      }
    }
    const goBack = index === lots.length - 1;
    await nav.getByRole('link', { name: goBack ? 'Vorige' : 'Volgende', exact: true }).click();
    await page.waitForURL(base + '/kavel.php?nr=' + lots[index + (goBack ? -1 : 1)]);
  }
}

async function checkArtistNavigation(page, base, width) {
  await visit(page, base, '/kunstenaars.php');
  const profiles = [];
  const tile = page.locator('.artists-overview-grid > :first-child.invitation-tile');
  assert.equal(await tile.count(), 1);
  assert.match(await tile.locator('a').getAttribute('href'), /kunstenaar-interesse\.php/);
  assert.equal(await tile.isVisible(), width > 900);
  const invite = page.locator('.artists-overview-invite');
  assert.equal(await invite.isVisible(), width <= 900);
  while (true) {
    const pageProfiles = await page.locator('a.artists-overview-card').evaluateAll(links =>
      links.map(link => link.getAttribute('href'))
    );
    assert(pageProfiles.length <= 6, 'The artist directory shows up to six cards per page');
    profiles.push(...pageProfiles);
    const next = page.getByRole('navigation', { name: 'Paginering kunstenaars' }).getByRole('link', { name: 'Volgende →' });
    if (!(await next.count())) break;
    await next.click();
    assert.equal(await tile.count(), 0);
    assert.equal(await invite.isVisible(), true);
  }
  assert.equal(new Set(profiles).size, profiles.length, 'Artist pages do not repeat cards');
  assert(profiles.length >= 2, 'Artist navigation fixture needs multiple published artists');
  for (const [index, path] of profiles.entries()) {
    await visit(page, base, path);
    const nav = page.getByRole('navigation', { name: 'Navigeren tussen kunstenaars' });
    for (const [label, target] of [
      ['Vorige', profiles[index - 1]],
      ['Volgende', profiles[index + 1]],
    ]) {
      const link = nav.getByRole('link', { name: label, exact: true });
      if (!target) {
        assert.equal(await link.count(), 0, label);
        continue;
      }
      assert.equal(await link.getAttribute('href'), target);
      assert.equal((await link.textContent()).trim(), label);
      assert.equal(await link.locator('.detail-side-nav-text').isVisible(), width > 767);
      assert.equal(await link.locator('svg').isVisible(), width <= 767);
    }
  }
  await page.getByRole('link', { name: 'Vorige', exact: true }).click();
  await page.waitForURL(base + profiles.at(-2));
}

async function checkShare(browser, base, viewport, lot) {
  const path = '/kavel.php?nr=' + lot;
  for (const mode of ['native', 'cancel', 'clipboard', 'delayed', 'legacy', 'manual']) {
    const context = await browser.newContext({ viewport });
    try {
      if (mode === 'clipboard') await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: base });
      await context.addInitScript(mode => {
        const calls = window.shareCalls = { native: [], clipboard: [], legacy: [], manual: [] };
        const share = {
          native: async data => { calls.native.push(data); },
          cancel: async data => { calls.native.push(data); throw new DOMException('Cancelled', 'AbortError'); },
          delayed: async data => { calls.native.push(data); throw new DOMException('Unavailable', 'NotAllowedError'); },
        }[mode];
        Object.defineProperty(navigator, 'share', { value: share });
        if (mode !== 'clipboard') {
          Object.defineProperty(navigator, 'clipboard', { value: {
            writeText: async text => {
              calls.clipboard.push(text);
              if (mode === 'delayed') return new Promise(resolve => { window.finishShareCopy = resolve; });
              throw new DOMException('Clipboard unavailable', 'NotAllowedError');
            },
          } });
        }
        document.execCommand = command => {
          calls.legacy.push([command, document.activeElement.value]);
          return mode === 'legacy';
        };
        window.prompt = (message, link) => { calls.manual.push([message, link]); return null; };
      }, mode);
      const page = await context.newPage();
      if (mode === 'clipboard') await page.clock.install();
      await visit(page, base, path + '#fragment');
      const title = await page.title();
      const button = page.locator('#shareLot');
      await button.click();
      const link = base + path;
      if (mode === 'delayed') {
        await page.waitForFunction(() => !!window.finishShareCopy);
        assert.equal(await button.textContent(), 'Deel dit kavel');
        await page.evaluate(() => window.finishShareCopy());
      }
      if (['clipboard', 'delayed', 'legacy'].includes(mode)) {
        await button.getByText('✓ Link gekopieerd').waitFor();
      } else {
        assert.equal(await button.textContent(), 'Deel dit kavel');
      }
      if (mode === 'clipboard') {
        assert.equal(await page.evaluate(() => navigator.clipboard.readText()), link);
        await page.clock.runFor(1000);
        await button.click();
        assert.equal(await page.evaluate(() => navigator.clipboard.readText()), link);
        await page.clock.runFor(1600);
        assert.equal(await button.textContent(), '✓ Link gekopieerd', 'Keep feedback for the latest successful copy');
        await page.clock.runFor(1000);
        assert.equal(await button.textContent(), 'Deel dit kavel', 'Restore the original share label');
      }
      const nativeArgs = ['native', 'cancel', 'delayed'].includes(mode) ? [{ title, url: link }] : [];
      assert.deepEqual(await page.evaluate(() => window.shareCalls), {
        native: nativeArgs,
        clipboard: ['delayed', 'legacy', 'manual'].includes(mode) ? [link] : [],
        legacy: ['legacy', 'manual'].includes(mode) ? [['copy', link]] : [],
        manual: mode === 'manual' ? [['Kopieer de link naar dit kavel:', link]] : [],
      }, mode);
    } finally {
      await context.close();
    }
  }
}

async function checkPublicInteractions(browser, base) {
  for (const width of [1440, 390]) {
    const viewport = { width, height: 900 };
    const context = await browser.newContext({ viewport });
    let lots;
    try {
      const page = await context.newPage();
      await checkBrand(page, base);
      assert.equal(await page.locator('#catalogus').count(), 0, 'The homepage has no catalogue');
      await visit(page, base, '/kavels.php');
      const count = Number.parseInt(await page.locator('.directory-count').innerText(), 10);
      lots = [];
      while (true) {
        lots.push(...await page.locator('.directory-card [data-favorite]').evaluateAll(
          elements => elements.map(el => Number(el.dataset.favorite))
        ));
        const next = page.getByRole('link', { name: 'Volgende →', exact: true });
        if (!(await next.count())) break;
        await next.click();
        assert.equal(await page.locator('.directory-offer').isVisible(), true);
      }
      assert(lots.length >= 3, 'Navigation fixture needs at least three visible lots');
      assert.equal(lots.length, count);
      await checkFavorites(page, base, lots[1]);
      await checkCatalogFilters(page, base, lots[1]);
      await checkNavigation(page, base, lots, width);
      await checkArtistNavigation(page, base, width);
    } finally {
      await context.close();
    }
    await checkShare(browser, base, viewport, lots[1]);
    console.log('PASS public interaction regressions at ' + width + ' px');
  }
}

function previewBase() {
  const url = new URL(process.env.PREVIEW_BASE_URL || 'http://localhost:8080');
  assert(url.protocol === 'http:' && ['127.0.0.1', 'localhost'].includes(url.hostname));
  return url.origin;
}

module.exports = { checkPublicInteractions, previewBase };

if (require.main === module) {
  const { chromium } = require('playwright');
  (async () => {
    const base = previewBase();
    const executablePath = process.env.PREVIEW_BROWSER_EXECUTABLE;
    const browser = await chromium.launch({ executablePath });
    try {
      console.log('Chromium ' + browser.version() + ' on ' + process.platform);
      await checkPublicInteractions(browser, base);
    } finally {
      await browser.close();
    }
  })().catch(error => {
    console.error(error);
    process.exitCode = 1;
  });
}
