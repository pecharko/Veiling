<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/bootstrap.php';
require_once dirname(__DIR__) . '/private/public_catalog_order.php';
require_once dirname(__DIR__) . '/private/public_photo_cache.php';
require_once dirname(__DIR__) . '/private/photo_overview.php';
require_once dirname(__DIR__) . '/private/catalog_preview_modes.php';
require_once dirname(__DIR__) . '/private/public_social_footer.php';
require_once dirname(__DIR__).'/private/lot_artist.php';
require_public_site_online();
$settings = settings();
$artistsOverviewEnabled = (int)($settings['show_artists_overview'] ?? 1) === 1;
// Authenticated admin previews may inspect the published directory before public launch.
// This never enables the overview for regular visitors or includes unpublished artists.
$artistsOverviewEnabled = $artistsOverviewEnabled || admin_preview_active();
// Select public metadata and cover paths only.
$artists = [];
$auctionLotsByArtist = [];
$total = 0;
$page = $pages = 1;
$perPage = 6;
$artistRecruitmentEnabled = (int)($settings['show_artist_recruitment'] ?? 1) === 1;
$artistTileEnabled = $artistRecruitmentEnabled && (int)($settings['show_artist_invitation_tile'] ?? 1) === 1;
$invitationDeadline = ($settings + ['submission_deadline' => '2027-06-15'])['submission_deadline'];
$pageLink = static fn(int $number): string => url('kunstenaars.php', $number > 1 ? ['pagina' => $number] : []);
if ($artistsOverviewEnabled) {
  $pdo = db();
  $publicArtists = "s.seller_type='kunstenaar' AND s.artist_name<>'' AND s.artist_published=1";
  $total = (int)$pdo->query("SELECT COUNT(*) FROM lot_sellers s WHERE $publicArtists")->fetchColumn();
  $pages = max(1, (int)ceil(($total + (int)$artistTileEnabled) / $perPage));
  $requestedPage = filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
  $page = min($requestedPage ?: 1, $pages);
  $stmt = $pdo->prepare("
    SELECT s.id, s.artist_name, s.artist_slogan, si.path AS portrait_path, a.changed_at AS published_at
    FROM lot_sellers s
    LEFT JOIN artist_status_audit a ON a.seller_id=s.id AND a.new_status=1
    LEFT JOIN seller_images si
      ON si.seller_id=s.id AND si.image_kind='portrait' AND si.slot=1
    WHERE $publicArtists
    ORDER BY " . public_artist_order_sql() . "
    LIMIT ? OFFSET ?
  ");
  $tileSlots = (int)$artistTileEnabled;
  $stmt->bindValue(1, $perPage - ($page === 1 ? $tileSlots : 0), PDO::PARAM_INT);
  $stmt->bindValue(2, max(0, ($page - 1) * $perPage - $tileSlots), PDO::PARAM_INT);
  $stmt->execute();
  $artists = $stmt->fetchAll(PDO::FETCH_ASSOC);
  if ($artists && ((int)($settings['is_published'] ?? 0) === 1 || admin_preview_active())) {
    $artistIds = array_column($artists, 'id');
    $placeholders = implode(',', array_fill(0, count($artistIds), '?'));
    $lots = $pdo->prepare("SELECT l.id, l.seller_id, l.lot_number, l.title,
      (SELECT li.path FROM lot_images li WHERE li.lot_id=l.id ORDER BY li.sort_order, li.id LIMIT 1) AS cover
      FROM lots l
      WHERE " . PUBLIC_ORDER_LOTS . " AND l.sale_location='veiling' AND l.seller_id IN ($placeholders)
      ORDER BY " . public_lot_order_sql(catalog_split_active($settings)));
    $lots->execute($artistIds);
    foreach ($lots->fetchAll(PDO::FETCH_ASSOC) as $lot) {
      $auctionLotsByArtist[(int)$lot['seller_id']][] = $lot;
    }
  }
}
?><!doctype html>
<html lang="nl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="description" content="Ontmoet de kunstenaars achter de kunstwerken van 41 Lokeren. Ontdek hun verhaal en hun werk.">
  <title>Onze kunstenaars · 41 Lokeren</title>
  <?php if (!admin_preview_active()): ?><link rel="canonical" href="https://41lokeren.be/kunstenaars.php<?=e($page > 1 ? '?pagina=' . $page : '')?>"><?php endif; ?>
  <link rel="icon" type="image/png" sizes="48x48" href="<?=e(url('favicon.png', ['v' => 19]))?>">
  <link rel="stylesheet" href="<?=e(url('assets/catalogus.css'))?>?v=225"><link rel="stylesheet" href="<?=e(url('assets/public-buttons.css'))?>?v=8">
  <link rel="stylesheet" href="<?=e(url('assets/public-footer.css'))?>?v=1">
</head>
<body>
<?php admin_preview_banner(); ?>
<?php require __DIR__ . '/public-header.php'; ?>
<main class="shell artists-overview">
  <a class="back-link" href="<?=e(url('index.php'))?>">← Terug naar startpagina</a>
  <div class="artists-overview-heading">
    <div>
      <h1>Ontmoet onze kunstenaars</h1>
      <p>Elk werk heeft een maker en een verhaal. Ontdek de kunstenaars die hun talent inzetten voor <?= (int)($settings['show_good_causes'] ?? 0) === 1 || admin_preview_active() ? 'Emiliani en Matinu vzw' : 'het goede doel' ?>.</p>
    </div>
    <?php if ($artistRecruitmentEnabled): ?>
      <aside class="artists-overview-invite<?= $page === 1 ? ' invitation-mobile-only' : '' ?>">
        <h2>Ben jij kunstenaar en wil je ook deelnemen?</h2>
        <p>Stel jouw werk tentoon en steun het goede doel.<br>We verwelkomen graag creatief talent.</p>
        <a href="<?=e(url('kunstenaar-interesse.php', ['van' => 'kunstenaars', 'pagina' => $page]))?>">Meld je aan als kunstenaar <span aria-hidden="true">→</span></a>
      </aside>
    <?php endif; ?>
  </div>
  <?php if (!$artistsOverviewEnabled): ?>
    <section class="artists-overview-empty" aria-label="Kunstenaars binnenkort beschikbaar">
      <h2>Binnenkort beschikbaar</h2>
      <p>Binnenkort vind je hier een overzicht van de deelnemende kunstenaars.</p>
    </section>
  <?php elseif ($artists || ($artistTileEnabled && $page === 1)): ?>
    <div class="artists-overview-grid">
      <?php if ($artistTileEnabled && $page === 1):
        $invitationForArtist = true;
        require __DIR__ . '/invitation-tile.php';
      endif; ?>
      <?php foreach ($artists as $artist):
        $recentlyPublished = public_catalog_recently_published($artist['published_at']);
        $auctionLots = $auctionLotsByArtist[(int)$artist['id']] ?? [];
        $name = trim((string)$artist['artist_name']);
        $slogan = trim((string)$artist['artist_slogan']);
        $portrait = trim((string)($artist['portrait_path'] ?? ''));
        $validUpload = preg_match('~^uploads/[0-9]{4}/[0-9]{2}/[a-f0-9]{32}\\.(?:webp|jpg|png)$~D', $portrait) === 1;
        $validFixture = getenv('LOCAL_PREVIEW_ISOLATED') === '1'
          && cfg('setup_key') === 'local-preview-only-nonproduction'
          && preg_match('~^uploads/preview-fixtures/artist-[1-3]-portrait-1\\.webp$~D', $portrait) === 1;
        $portrait = ($validUpload || $validFixture || artist_submission_photo_path($portrait)) ? $portrait : '';
      ?>
      <article class="artists-overview-entry">
      <a class="artists-overview-card" href="<?=e(url('kunstenaar.php',['id'=>(int)$artist['id'], 'van'=>'kunstenaars']))?>" aria-label="Ontdek kunstenaar <?=e($name)?><?= $recentlyPublished ? ' · Nieuw' : '' ?>">
        <span class="artists-overview-image">
          <?php if ($portrait !== ''): ?>
            <img src="<?=e(public_photo_url(catalog_overview_photo_path($portrait, __DIR__), ['kunstenaar' => (int)$artist['id']]))?>" alt="Portret van <?=e($name)?>" loading="lazy" decoding="async" width="480" height="600">
          <?php else: ?>
            <span class="artists-overview-placeholder" aria-hidden="true">41</span>
          <?php endif; ?>
        </span>
        <?php if ($recentlyPublished): ?><span class="public-new-tag">Nieuw</span><?php endif; ?>
        <span class="artists-overview-card-body">
          <strong><?=e($name)?></strong>
          <?php if ($slogan !== ''): ?><span class="artists-overview-slogan"><?=e($slogan)?></span><?php endif; ?>
        </span>
      </a>
      <?php if ($auctionLots): ?>
        <div class="artists-overview-auction">
          <ul class="artists-overview-lots" aria-label="Veilingkavels van <?=e($name)?>">
            <?php foreach ($auctionLots as $lot):
              $number = (int)$lot['lot_number'];
              $label = 'Bekijk kavel ' . $number . ': ' . $lot['title'];
              $cover = catalog_overview_photo_path($lot['cover'] ?: 'assets/placeholder.svg', __DIR__);
            ?>
              <li><a href="<?=e(url('kavel.php', ['nr' => $number, 'van' => 'kunstenaars'] + ($page > 1 ? ['pagina' => $page] : [])))?>" aria-label="<?=e($label)?>" title="<?=e($label)?>">
                <img src="<?=e(public_photo_url($cover, ['kavel' => (int)$lot['id']]))?>" alt="" loading="lazy" decoding="async" width="52" height="52">
              </a></li>
            <?php endforeach; ?>
          </ul>
          <p><?=count($auctionLots)?> <?=count($auctionLots) === 1 ? 'kavel' : 'kavels'?> in de veiling</p>
        </div>
      <?php endif; ?>
      </article>
      <?php endforeach; ?>
    </div>
    <?php if ($pages > 1): ?>
      <nav class="pagination artists-overview-pagination" aria-label="Paginering kunstenaars">
        <?php if ($page > 1): ?><a class="page-arrow" href="<?=e($pageLink($page - 1))?>">← Vorige</a><?php endif; ?>
        <span>Pagina <?=$page?> van <?=$pages?></span>
        <?php if ($page < $pages): ?><a class="page-arrow" href="<?=e($pageLink($page + 1))?>">Volgende →</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ($artistsOverviewEnabled && $total < 3): ?>
    <p class="artists-overview-empty">Binnenkort worden er nog meer kunstenaars bekend gemaakt.</p>
  <?php endif; ?>
  <div class="artists-overview-bottom-action" style="display:block;margin-top:0;padding-top:clamp(60px,5vw,80px)">
    <a class="back-link" href="<?=e(url('index.php'))?>">← Terug naar startpagina</a>
  </div>
</main>
<footer class="footer"><div class="shell footer-inner public-footer-inner"><span class="footer-brand"><strong>41 LOKEREN · VEILING 2027</strong></span><p class="footer-secondary-note">Bieden gebeurt live in de zaal – vrije toegang, geen online biedingen of registratie vereist.</p><a href="<?=e(url('privacy.php'))?>">Privacy</a><a href="https://pecharko-website.pages.dev/">Designed by Pecharko</a><?php public_social_footer(); ?></div></footer>
</body>
</html>
