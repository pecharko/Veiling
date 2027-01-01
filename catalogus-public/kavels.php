<?php
declare(strict_types=1);

require dirname(__DIR__) . '/private/bootstrap.php';
require_once dirname(__DIR__) . '/private/public_catalog_order.php';
require_once dirname(__DIR__) . '/private/catalog_preview_modes.php';
require_once dirname(__DIR__) . '/private/catalog_popular_lots.php';
require_once dirname(__DIR__) . '/private/lot_artist.php';
require_once dirname(__DIR__) . '/private/photo_overview.php';
require_once dirname(__DIR__) . '/private/public_photo_cache.php';
require_once dirname(__DIR__) . '/private/public_social_footer.php';
require_public_site_online();

$s = settings();
$published = (int)($s['is_published'] ?? 0) === 1 || admin_preview_active();
$split = catalog_split_active($s);
$showGoodCauses = (int)($s['show_good_causes'] ?? 0) === 1 || admin_preview_active();
$get = static fn(string $key): string => is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
$favoriteVisibilityCheck = $get('favorieten-controle') === '1';
$onlyFavorites = $get('favorieten') === '1';
$favoriteNumbers = [];
if ($onlyFavorites || $favoriteVisibilityCheck) {
    foreach (array_slice(explode(',', substr($get('nummers'), 0, 3600)), 0, 300) as $number) {
        if (ctype_digit($number) && (int)$number > 0) $favoriteNumbers[(int)$number] = (int)$number;
    }
}
if ($favoriteVisibilityCheck) {
    $visible = [];
    if ((int)($s['is_published'] ?? 0) === 1 && $favoriteNumbers) {
        $placeholders = implode(',', array_fill(0, count($favoriteNumbers), '?'));
        $query = db()->prepare('SELECT l.lot_number FROM lots l WHERE ' . PUBLIC_ORDER_LOTS
            . " AND l.lot_number IN ($placeholders)");
        $query->execute(array_values($favoriteNumbers));
        $visible = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['visible' => $visible]);
    exit;
}
$requestedSection = $get('deel');
$section = $requestedSection === 'markt' ? 'markt' : 'veiling';
if ($published && $split && $onlyFavorites && $favoriteNumbers && $requestedSection === '') {
    $placeholders = implode(',', array_fill(0, count($favoriteNumbers), '?'));
    $preferredSection = db()->prepare("SELECT l.sale_location FROM lots l WHERE " . PUBLIC_ORDER_LOTS
        . " AND l.lot_number IN ($placeholders) AND l.sale_location IN ('veiling', 'markt')"
        . " ORDER BY (l.sale_location = 'veiling') DESC LIMIT 1");
    $preferredSection->execute(array_values($favoriteNumbers));
    if ($preferredSection->fetchColumn() === 'markt') $section = 'markt';
}
$search = mb_substr(trim($get('zoek')), 0, 100);
$category = mb_substr(trim($get('categorie')), 0, 100);
$statusOptions = ['' => 'Alle statussen', 'beschikbaar' => 'Beschikbaar', 'verkocht' => 'Verkocht'];
$status = array_key_exists($get('status'), $statusOptions) ? $get('status') : '';
$priceColumn = $section === 'veiling' ? 'l.starting_bid' : 'l.market_price';
$priceOptions = ['' => 'Alle prijzen', 'laag' => 'Minder dan € 200', 'midden' => '€ 200 tot € 499', 'hoog' => 'Vanaf € 500'];
$price = $split && array_key_exists($get('prijs'), $priceOptions) ? $get('prijs') : '';
$sortOptions = ['' => 'Catalogusvolgorde', 'nummer' => 'Kavelnummer', 'nieuw' => 'Nieuwste eerst', 'titel' => 'Titel A–Z'];
if ($split) {
    $sortOptions += ['prijs-op' => 'Prijs laag naar hoog', 'prijs-af' => 'Prijs hoog naar laag'];
}
$sort = array_key_exists($get('sorteren'), $sortOptions) ? $get('sorteren') : '';
$filters = array_filter([
    'deel' => $split ? $section : '', 'zoek' => $search, 'categorie' => $category,
    'status' => $status, 'prijs' => $price, 'sorteren' => $sort,
], static fn(string $value): bool => $value !== '');
$favoriteFilters = $onlyFavorites ? ['favorieten' => 1, 'nummers' => implode(',', $favoriteNumbers)] : [];
$catalogLink = static fn(array $params = []): string => url('kavels.php', $params);
$resultsLink = static fn(array $params = []): string => $catalogLink($params) . '#kavelresultaten';

$rows = $categories = $popular = [];
$total = 0;
$splitCounts = ['veiling' => 0, 'markt' => 0];
$page = $pages = 1;
$perPage = 6;
$firstLotsMessage = 'Binnenkort worden hier de eerste kavels van de veiling gepubliceerd.';
$artworkRecruitmentEnabled = (int)($s['show_artwork_recruitment'] ?? 1) === 1;
$lotTileEnabled = $artworkRecruitmentEnabled && (int)($s['show_lot_invitation_tile'] ?? 1) === 1 && !$onlyFavorites
    && $search === '' && $category === '' && $status === '' && $price === '';
$invitationDeadline = ($s + ['submission_deadline' => '2027-06-15'])['submission_deadline'];
if ($published) {
    require_once dirname(__DIR__) . '/private/visitor_stats.php';
    if (($_SERVER['HTTP_X_CATALOG_UPDATE'] ?? '') !== 'filters') {
        track_catalog_view();
    }
    $pdo = db();
    $scope = PUBLIC_ORDER_LOTS;
    if ($split) {
        $scope .= $section === 'markt' ? " AND l.sale_location='markt'" : " AND l.sale_location='veiling'";
        $counts = $pdo->query("SELECT l.sale_location, COUNT(*) FROM lots l WHERE " . PUBLIC_ORDER_LOTS
            . " GROUP BY l.sale_location")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach (array_keys($splitCounts) as $location) $splitCounts[$location] = (int)($counts[$location] ?? 0);
    }
    $categories = $pdo->query("SELECT DISTINCT l.category FROM lots l WHERE $scope AND l.category<>'' ORDER BY l.category")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array($category, $categories, true)) {
        $category = '';
        unset($filters['categorie']);
    }

    $where = [$scope];
    $params = [];
    if ($search !== '') {
        $term = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $where[] = "(l.title LIKE ? ESCAPE '!' OR l.subtitle LIKE ? ESCAPE '!' OR CAST(l.lot_number AS CHAR) LIKE ? ESCAPE '!' OR (seller.seller_type='kunstenaar' AND seller.artist_name LIKE ? ESCAPE '!'))";
        array_push($params, $term, $term, $term, $term);
    }
    if ($category !== '') {
        $where[] = 'l.category = ?';
        $params[] = $category;
    }
    if ($status !== '') {
        $where[] = 'l.status = ?';
        $params[] = $status === 'verkocht' ? 'sold' : 'published';
    }
    if ($price !== '') {
        $where[] = match ($price) {
            'laag' => "$priceColumn < 200",
            'midden' => "$priceColumn >= 200 AND $priceColumn < 500",
            'hoog' => "$priceColumn >= 500",
        };
    }
    if ($onlyFavorites) {
        if ($favoriteNumbers) {
            $where[] = 'l.lot_number IN (' . implode(',', array_fill(0, count($favoriteNumbers), '?')) . ')';
            array_push($params, ...array_values($favoriteNumbers));
        } else {
            $where[] = '1=0';
        }
    }

    $order = match ($sort) {
        'nummer' => 'l.lot_number, l.id',
        'nieuw' => 'l.published_at DESC, l.lot_number, l.id',
        'titel' => 'l.title, l.lot_number, l.id',
        'prijs-op' => "$priceColumn IS NULL, $priceColumn, l.lot_number, l.id",
        'prijs-af' => "$priceColumn IS NULL, $priceColumn DESC, l.lot_number, l.id",
        default => public_lot_order_sql($split && $section === 'veiling'),
    };
    $from = ' FROM lots l LEFT JOIN lot_sellers seller ON seller.id=l.seller_id WHERE ' . implode(' AND ', $where);
    $count = $pdo->prepare('SELECT COUNT(*)' . $from);
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $showPublicationNotice = !$onlyFavorites && $search === '' && $category === '' && $status === '' && $price === '';
    $pages = max(1, (int)ceil(($total + (int)$lotTileEnabled) / $perPage));
    $page = max(1, min($pages, (int)$get('pagina')));
    $tileSlots = (int)$lotTileEnabled;
    $limit = $perPage - ($page === 1 ? $tileSlots : 0);
    $offset = max(0, ($page - 1) * $perPage - $tileSlots);
    $list = $pdo->prepare("SELECT l.id, l.lot_number, l.auction_number, l.title, l.subtitle, l.category, l.details,
        l.status, l.published_at, l.popular_until, l.sale_location, l.starting_bid, l.market_price,
        CASE WHEN seller.seller_type='kunstenaar' THEN seller.artist_name ELSE '' END AS artist_name,
        CASE WHEN seller.seller_type='kunstenaar' AND seller.artist_published=1 THEN seller.artist_url ELSE '' END AS artist_url,
        CASE WHEN seller.seller_type='kunstenaar' AND seller.artist_published=1 THEN seller.id END AS published_artist_id,
        (SELECT li.path FROM lot_images li WHERE li.lot_id=l.id ORDER BY li.sort_order, li.id LIMIT 1) AS cover"
        . $from . " ORDER BY $order LIMIT $limit OFFSET $offset");
    $list->execute($params);
    $rows = $list->fetchAll();
    $popular = catalog_popular_ids($pdo, $rows, $split, (bool)($s['catalog_split_active'] ?? false));
}
$pageLink = static fn(int $number): string => $resultsLink($filters + $favoriteFilters + ($number > 1 ? ['pagina' => $number] : []));
$clearFilters = ($split ? ['deel' => $section] : []) + $favoriteFilters;
?><!doctype html>
<html lang="nl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#850015">
  <meta name="description" content="Ontdek de kavels voor de kunstveiling van 41 Lokeren en bewaar je favorieten.">
  <title>Bekijk kavels · 41 Lokeren</title>
  <?php if (!admin_preview_active()): ?><link rel="canonical" href="https://41lokeren.be/kavels.php<?=e($page > 1 ? '?pagina=' . $page : '')?>"><?php endif; ?>
  <link rel="icon" type="image/png" sizes="48x48" href="<?=e(url('favicon.png', ['v' => 19]))?>">
  <link rel="stylesheet" href="<?=e(url('assets/catalogus.css'))?>?v=224">
  <link rel="stylesheet" href="<?=e(url('assets/homepage-bundle.css'))?>?v=19">
  <link rel="stylesheet" href="<?=e(url('assets/kavels.css'))?>?v=6">
</head>
<body class="lot-directory" data-favorites="<?=$onlyFavorites ? '1' : '0'?>">
<?php admin_preview_banner(); ?>
<?php require __DIR__ . '/public-header.php'; ?>
<main class="shell directory-main" id="catalogus">
  <a class="back-link directory-back" href="<?=e(url('index.php'))?>">← Terug naar startpagina</a>
  <div class="directory-intro">
    <div>
      <h1>Ontdek de kavels</h1>
      <p class="directory-lead">
        Bijzondere kunstwerken en unieke objecten voor het goede doel.<br>
        Live veiling <?=empty($s['event_date']) ? 'verwacht in oktober 2027' : 'op ' . e(date_nl($s['event_date']))?><?=empty($s['location']) ? '' : ' in ' . e($s['location'])?>.
      </p>
      <p class="directory-intro-note">Bieden gebeurt uitsluitend tijdens de fysieke veiling, niet online.</p>
      <?php if ($published): ?>
        <p class="directory-intro-note">Bewaar je favorieten met het hartje <span class="directory-intro-heart" aria-hidden="true">♥</span> om je persoonlijke verlanglijst samen te stellen.</p>
      <?php endif; ?>
    </div>
    <?php if ($artworkRecruitmentEnabled): ?>
      <aside class="directory-offer<?= $page === 1 ? ' invitation-mobile-only' : '' ?>">
        <h2>Zelf een kunstwerk aanbieden?</h2>
        <p>Heb je een werk of object dat je wil schenken of verkopen ten voordele van <?= $showGoodCauses ? 'Emiliani &amp; Matinu vzw' : 'het goede doel' ?>?
          <?php if ($invitationDeadline): ?>Je kunt je werk aanmelden tot <?=e(date_nl($invitationDeadline))?>.<?php endif; ?></p>
        <a class="directory-button directory-button--primary" href="<?=e(url('kunstwerk-interesse.php'))?>">Werk aanbieden <span aria-hidden="true">→</span></a>
      </aside>
    <?php endif; ?>
  </div>

  <?php if (!$published): ?>
    <section class="empty-state"><h2>De catalogus wordt voorbereid</h2><p><?=e($firstLotsMessage)?></p></section>
  <?php else: ?>
  <section class="directory-results" id="kavelresultaten" aria-label="Kavelresultaten">
    <?php if ($split): ?>
    <div class="front-recruit front-recruit-artist catalog-preview-intro">
      <div class="shell front-recruit-artist-grid">
        <div class="front-recruit-photo front-recruit-illustration">
          <img src="<?=e(public_photo_url('assets/catalogus-veilinghamer-illustratie.webp'))?>"
               srcset="<?=e(public_photo_url('assets/catalogus-veilinghamer-illustratie-520.webp'))?> 520w,
                 <?=e(public_photo_url('assets/catalogus-veilinghamer-illustratie.webp'))?> 820w"
               sizes="(max-width: 900px) 144px, (max-width: 1050px) 185px, 315px"
               alt="Illustratie van een abstract schilderij met een veilinghamer en een kaartje Verkocht"
               width="820" height="820" loading="lazy" decoding="async">
        </div>
        <div class="catalog-preview-explain-copy front-recruit-copy">
          <h2 id="catalogus-verkoopplaatsen">Veiling en marktplaats.</h2>
          <p class="front-recruit-lead">Ontdek bijzondere stukken en kies hoe je meedoet.</p>
          <ul>
            <li><strong>Veiling:</strong> heb je een favoriet? Bied mee tijdens de benefietveiling. Het hoogste bod wint.</li>
            <li><strong>Marktplaats:</strong> iets moois gevonden? Koop het meteen tijdens de kijkdagen voor de vermelde marktprijs.</li>
          </ul>
        </div>
        <nav class="catalog-preview-tabs front-recruit-benefits" aria-label="Veiling of marktplaats">
          <a class="front-recruit-button <?= $section === 'veiling' ? 'active' : '' ?>" href="<?=e($catalogLink(['deel' => 'veiling'] + $favoriteFilters))?>" <?= $section === 'veiling' ? 'aria-current="page"' : '' ?>><span class="catalog-preview-tab-icon"><svg viewBox="0 0 48 48" fill="currentColor" aria-hidden="true" focusable="false" data-icon="auction-gavel"><g transform="rotate(35 24 24)"><rect x="13" y="10" width="22" height="14" rx="2"/><rect x="7" y="8" width="8" height="18" rx="2"/><rect x="33" y="8" width="8" height="18" rx="2"/><rect x="21" y="23" width="6" height="19" rx="2"/></g></svg></span>Veiling (<?=$splitCounts['veiling']?>)</a>
          <a class="front-recruit-button <?= $section === 'markt' ? 'active' : '' ?>" href="<?=e($catalogLink(['deel' => 'markt'] + $favoriteFilters))?>" <?= $section === 'markt' ? 'aria-current="page"' : '' ?>><span class="catalog-preview-tab-icon"><svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3.3" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M7 20 11 8h26l4 12v5c-1 4-6 5-9 1-3 4-8 4-11 0-3 4-8 4-11 0-3 4-8 3-9-1v-5z" transform="translate(3 0) scale(.88)"/><path d="M10 25v15h28V25M20 40V29h10v11"/></svg></span>Marktplaats (<?=$splitCounts['markt']?>)</a>
        </nav>
      </div>
    </div>
    <div class="catalog-preview-help">
      <span class="catalog-preview-icon catalog-preview-icon--small"><?= $section === 'veiling' ? '<svg viewBox="0 0 48 48" fill="currentColor" aria-hidden="true" focusable="false" data-icon="auction-gavel"><g transform="rotate(35 24 24)"><rect x="13" y="10" width="22" height="14" rx="2"/><rect x="7" y="8" width="8" height="18" rx="2"/><rect x="33" y="8" width="8" height="18" rx="2"/><rect x="21" y="23" width="6" height="19" rx="2"/></g></svg>' : '<svg viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3.3" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M7 20 11 8h26l4 12v5c-1 4-6 5-9 1-3 4-8 4-11 0-3 4-8 4-11 0-3 4-8 3-9-1v-5z" transform="translate(3 0) scale(.88)"/><path d="M10 25v15h28V25M20 40V29h10v11"/></svg>' ?></span>
      <div><strong><?= $section === 'veiling' ? 'Veiling' : 'Marktplaats' ?></strong>
        <p><?= $section === 'veiling' ? 'Deze kavels worden geveild. Je vindt hier het veilingsnummer en het startbod.' : 'Deze kavels kunnen tijdens de kijkdagen onmiddellijk worden aangekocht. Je vindt hier de marktprijs.' ?></p>
      </div>
    </div>
    <?php endif; ?>
    <form class="directory-filters" method="get" action="<?=e($catalogLink())?>#kavelresultaten">
      <?php foreach (array_intersect_key($filters, array_flip(['deel', 'sorteren', 'status'])) + $favoriteFilters as $key => $value): ?>
        <input type="hidden" name="<?=e($key)?>" value="<?=e($value)?>">
      <?php endforeach; ?>
      <label>
        <span>Zoek een kavel</span>
        <input type="search" name="zoek" maxlength="100" value="<?=e($search)?>" placeholder="Kavelnummer, titel of kunstenaar">
      </label>
      <?php foreach ([
          ['categorie', 'Categorie', $category, ['' => 'Alle categorieën'] + array_combine(array_map('strval', $categories), $categories)],
          ...($split ? [['prijs', $section === 'markt' ? 'Marktprijs' : 'Startbod', $price, $priceOptions]] : []),
      ] as [$key, $label, $selected, $options]): ?>
        <label<?= $key === 'prijs' ? ' class="directory-price-filter"' : '' ?>>
          <span><?=e($label)?></span>
          <select name="<?=e($key)?>">
            <?php foreach ($options as $value => $caption): ?>
              <option value="<?=e($value)?>"<?= (string)$value === $selected ? ' selected' : '' ?>><?=e($caption)?></option>
            <?php endforeach; ?>
          </select>
        </label>
      <?php endforeach; ?>
      <noscript><button class="directory-button" type="submit">Filters toepassen</button></noscript>
    </form>
    <div class="directory-filter-summary">
      <p class="directory-count" role="status" aria-atomic="true"><?=$total?> <?=$total === 1 ? 'kavel' : 'kavels'?></p>
      <div id="directory-filter-actions" class="directory-filter-actions">
        <?php if ($onlyFavorites): ?>
          <a class="directory-button" data-catalog-favorites-toggle href="<?=e($resultsLink($filters))?>">Toon alle kavels</a>
        <?php else: ?>
          <a class="directory-button" id="favoritesOnly" data-catalog-favorites-toggle hidden href="<?=e($resultsLink($filters + ['favorieten' => 1]))?>">♡ Toon alleen mijn favorieten</a>
        <?php endif; ?>
        <?php if ($search !== '' || $category !== '' || $status !== '' || $price !== '' || $sort !== ''): ?>
          <a class="directory-reset" href="<?=e($resultsLink($clearFilters))?>">Wis filters</a>
        <?php endif; ?>
      </div>
    </div>

    <div id="directory-list">
      <?php if (!$rows && !($showPublicationNotice && $total === 0)): ?>
        <div class="empty-state"><h2>Geen kavels gevonden</h2><p><?=$onlyFavorites && !$favoriteNumbers ? 'Tik op het hartje bij een kavel om het hier te bewaren.' : 'Pas je filters aan om meer kavels te vinden.'?></p></div>
      <?php endif; ?>
      <?php if ($rows || ($lotTileEnabled && $page === 1)): ?>
        <div class="directory-grid">
          <?php if ($lotTileEnabled && $page === 1):
            $invitationForArtist = false;
            require __DIR__ . '/invitation-tile.php';
          endif; ?>
          <?php foreach ($rows as $lot):
              $number = (int)$lot['lot_number'];
              $detail = url('kavel.php', ['nr' => $number]);
              $photo = catalog_overview_photo_path($lot['cover'] ?: 'assets/placeholder.svg', __DIR__);
              $lotPrice = catalog_preview_price($lot, $split);
          ?>
            <article class="directory-card">
              <div class="directory-photo">
                <a href="<?=e($detail)?>"><img loading="lazy" decoding="async" src="<?=e(public_photo_url($photo, ['kavel' => (int)$lot['id']]))?>" alt="<?=e($lot['title'])?>"></a>
                <?php if ($lot['status'] === 'sold'): ?><span class="directory-badge">Verkocht</span>
                <?php elseif (isset($popular[(int)$lot['id']])): ?><span class="directory-badge">Populair</span>
                <?php elseif (public_catalog_recently_published($lot['published_at'])): ?><span class="directory-badge">Nieuw</span><?php endif; ?>
                <button class="heart-btn directory-heart" type="button" data-favorite="<?=$number?>" aria-label="Bewaar kavel <?=$number?>" aria-pressed="false">♡</button>
              </div>
              <div class="directory-card-copy">
                <p class="directory-lot-number">Kavel #<?=e(str_pad((string)$number, 3, '0', STR_PAD_LEFT))?>
                  <?php if ($split && $section === 'veiling' && !empty($lot['auction_number'])): ?> · Veilingnr. <?=(int)$lot['auction_number']?><?php endif; ?>
                </p>
                <h2><a href="<?=e($detail)?>" title="<?=e($lot['title'])?>"><?=e($lot['title'])?></a></h2>
                <?php if (trim((string)$lot['subtitle']) !== ''): ?><p><?=e($lot['subtitle'])?></p><?php endif; ?>
                <?php if (trim((string)$lot['details']) !== ''): ?><p><?=e($lot['details'])?></p><?php endif; ?>
                <?php if (!empty($lot['artist_name'])): ?><p class="lot-artist"><strong class="lot-artist-label">Kunstenaar:</strong> <span class="lot-artist-name" title="<?=e($lot['artist_name'])?>"><?=lot_artist_markup($lot)?></span></p><?php endif; ?>
                <?php if ($lotPrice !== null): ?><p class="directory-price"><strong><?=e($lotPrice['label'])?></strong> <?=e($lotPrice['amount'])?></p><?php endif; ?>
                <a class="directory-button directory-card-link" href="<?=e($detail)?>" aria-label="Bekijk kavel <?=$number?>: <?=e($lot['title'])?>">Bekijk kavel <span aria-hidden="true">→</span></a>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
        <?php if ($pages > 1): ?>
          <nav class="pagination directory-pagination" aria-label="Paginering">
            <?php if ($page > 1): ?><a class="directory-button" href="<?=e($pageLink($page - 1))?>">← Vorige</a><?php endif; ?>
            <span>Pagina <?=$page?> van <?=$pages?></span>
            <?php if ($page < $pages): ?><a class="directory-button" href="<?=e($pageLink($page + 1))?>">Volgende →</a><?php endif; ?>
          </nav>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($showPublicationNotice && $total === 0): ?>
        <p class="empty-state"><?=e($firstLotsMessage)?></p>
      <?php elseif ($showPublicationNotice && $total < 3): ?>
        <p class="empty-state">Binnenkort worden er nog meer kavels bekend gemaakt.</p>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>
  <div class="directory-bottom-action" style="padding-top:clamp(60px,5vw,80px)">
    <a class="back-link" href="<?=e(url('index.php'))?>">← Terug naar startpagina</a>
  </div>
</main>
<footer class="footer"><div class="shell footer-inner public-footer-inner">
  <span class="footer-brand"><strong>41 LOKEREN · VEILING 2027</strong></span>
  <p class="footer-secondary-note">Bieden gebeurt live in de zaal – vrije toegang, geen online biedingen of registratie vereist.</p>
  <a href="<?=e(url('privacy.php'))?>">Privacy</a>
  <a href="https://pecharko-website.pages.dev/">Designed by Pecharko</a>
  <?php public_social_footer(); ?>
</div></footer>
</body>
</html>
