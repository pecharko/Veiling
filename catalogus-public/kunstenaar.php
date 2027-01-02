<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/bootstrap.php';
require_once dirname(__DIR__) . '/private/public_catalog_order.php';
require_once dirname(__DIR__) . '/private/public_photo_cache.php';
require_once dirname(__DIR__) . '/private/public_social_footer.php';
require_once dirname(__DIR__) . '/private/artist_photo_storage.php';
require_once dirname(__DIR__) . '/private/public_artist_auction_lots.php';
require_public_site_online();
// Always recheck visibility when an artist reopens an earlier mail link.
header('Cache-Control: no-store');
$settings = settings();
if ((int)($settings['show_artists_overview'] ?? 1) !== 1) {
  redirect('index.php', ['kunstenaar'=>'niet-beschikbaar']);
}
// Artist publication is independent from lot/catalog publication.
// The directory can list published artists while the catalog itself is hidden.
$artistId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if (!$artistId) {
  http_response_code(404);
  exit('Kunstenaar niet gevonden.');
}
// Only explicit public artist fields may leave seller management. Never SELECT *,
// contact information, bank data, creator identity, or unrelated sellers.
// Artist publication does not depend on whether linked lots are published.
$orderColumns = public_artist_order_columns();
$previousArtist = public_catalog_neighbor_clause($orderColumns, 'candidate', 's', true);
$nextArtist = public_catalog_neighbor_clause($orderColumns, 'candidate', 's', false);
$artistScope = str_replace('s.', 'candidate.', PUBLIC_ORDER_ARTISTS);
$stmt = db()->prepare("
  SELECT s.artist_name, s.artist_slogan, s.artist_intro, s.artist_url, s.artist_instagram_url,
    (SELECT candidate.id FROM lot_sellers candidate WHERE $artistScope $previousArtist) AS previous_id,
    (SELECT candidate.id FROM lot_sellers candidate WHERE $artistScope $nextArtist) AS next_id
  FROM lot_sellers s
  WHERE s.id=? AND s.seller_type='kunstenaar' AND s.artist_published=1 AND s.artist_name<>''");
$stmt->execute([$artistId]);
$artist = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$artist) {
  redirect('index.php', ['kunstenaar'=>'niet-beschikbaar']);
}
$auctionLots = public_artist_auction_lots(db(), [$artistId], $settings)[$artistId] ?? [];
// Only allow a return link to a real, public lot belonging to this artist.
// Reject arbitrary URLs and unrelated, unpublished or nonexistent lots.
$returnLotNum = filter_input(INPUT_GET, 'kavel', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if ($returnLotNum) {
  $returnStmt = db()->prepare("SELECT 1 FROM lots WHERE lot_number=? AND seller_id=? AND status IN ('published','sold') LIMIT 1");
  $returnStmt->execute([$returnLotNum, $artistId]);
  if (!$returnStmt->fetchColumn()) $returnLotNum = false;
}
$fromDirectory = filter_input(INPUT_GET, 'van') === 'kunstenaars';
$photoOwner = ['kunstenaar' => $artistId];
// Width of the brochure after the outer gutters and horizontal padding.
$desktopPhotoSpace = 'min(calc(100vw - 52px), 960px) - 2 * clamp(24px, 3.2vw, 42px)';

$photosStmt = db()->prepare("
  SELECT image_kind, slot, path
  FROM seller_images
  WHERE seller_id=? AND (image_kind='portrait' AND slot=1 OR image_kind='work' AND slot BETWEEN 1 AND 3)
  ORDER BY CASE WHEN image_kind='portrait' THEN 0 ELSE 1 END, slot
  LIMIT 4");
$photosStmt->execute([$artistId]);
$portrait = null;
$works = [];
foreach ($photosStmt->fetchAll(PDO::FETCH_ASSOC) as $photo) {
  $path = (string)$photo['path'];
  $normalUpload = preg_match('~^uploads/[0-9]{4}/[0-9]{2}/[a-f0-9]{32}\\.(?:webp|jpg|png)$~D', $path) === 1;
  // Synthetic fixtures have a separate fixed namespace. Never serve this
  // exception outside the isolated preview, even on an admin preview session.
  $syntheticPreview = getenv('LOCAL_PREVIEW_ISOLATED') === '1'
    && cfg('setup_key') === 'local-preview-only-nonproduction'
    && preg_match('~^uploads/preview-fixtures/artist-[1-3]-(?:portrait-1|work-[1-3])\\.webp$~D', $path) === 1;
  if (!$normalUpload && !$syntheticPreview && !artist_submission_photo_path($path)) continue;
  $file = $normalUpload || $syntheticPreview ? __DIR__ . '/' . $path : artist_private_photo_file($path);
  // Read only the metadata of a regular file at the validated photo path.
  $size = $file !== null && realpath($file) === $file && is_file($file) ? @getimagesize($file) : false;
  $image = ['path' => $path, 'width' => null, 'height' => null, 'ratio' => 1.0];
  if ($size && $size[0] > 0 && $size[1] > 0) {
    $image['width'] = $size[0];
    $image['height'] = $size[1];
    $image['ratio'] = $size[0] / $size[1];
  }
  if ($photo['image_kind'] === 'portrait') $portrait = $image;
  elseif ($photo['image_kind'] === 'work') $works[] = $image;
}
$workRows = [$works];
// The desktop gallery gives unusually wide works more room without changing their order.
if (count($works) === 3 && array_sum(array_column($works, 'ratio')) > 4.25) {
  $split = $works[0]['ratio'] >= $works[2]['ratio'] ? 1 : 2;
  $workRows = [array_slice($works, 0, $split), array_slice($works, $split)];
}
$name = (string)$artist['artist_name'];
$artistPageUrl = 'https://41lokeren.be/kunstenaar.php?id=' . (int)$artistId;
$slogan = trim((string)$artist['artist_slogan']);
$intro = trim((string)$artist['artist_intro']);
$artistWebsite = '';
$artistInstagram = '';
try {
  [, $artistWebsite] = lot_artist_validate($name, (string)($artist['artist_url'] ?? ''));
} catch (InvalidArgumentException) {
  // Invalid legacy URLs must never become public hyperlinks.
}
try {
  $artistInstagram = artist_instagram_validate((string)($artist['artist_instagram_url'] ?? ''));
} catch (InvalidArgumentException) {
  // A manipulated or invalid legacy profile is never emitted as a link.
}
?><!doctype html>
<html lang="nl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link rel="icon" type="image/png" sizes="48x48" href="<?=e(url('favicon.png', ['v' => 19]))?>">
  <title><?=e($name)?> · Kunstenaar · 41 Lokeren</title>
  <meta name="description" content="<?=e($slogan!=='' ? $slogan : 'Ontdek kunstenaar '.$name.' bij 41 Lokeren.')?>">
  <?php if (!admin_preview_active()): ?><link rel="canonical" href="<?=e($artistPageUrl)?>"><?php endif; ?>
  <link rel="stylesheet" href="<?=e(url('assets/catalogus.css'))?>?v=226"><link rel="stylesheet" href="<?=e(url('assets/public-buttons.css'))?>?v=8">
  <link rel="stylesheet" href="<?=e(url('assets/public-footer.css'))?>?v=1">
</head>
<body>
<?php admin_preview_banner(); ?>
<?php require __DIR__ . '/public-header.php'; ?>
<main class="artist-profile shell artist-brochure">
  <?php if ($returnLotNum): ?>
    <a class="back-link" href="<?=e(url('kavel.php', ['nr'=>(int)$returnLotNum]))?>">← Terug naar kavel</a>
  <?php elseif ($fromDirectory || filter_has_var(INPUT_GET, 'kavel')): ?>
    <a class="back-link" href="<?=e(url('kunstenaars.php'))?>">← Terug naar alle kunstenaars</a>
  <?php else: ?>
    <a class="back-link" href="<?=e(url('kavels.php'))?>">← Terug naar de catalogus</a>
  <?php endif; ?>
  <article class="artist-brochure-sheet">
    <header class="artist-brochure-heading">
      <p class="eyebrow">ONTMOET DE KUNSTENAAR</p>
      <h1><?=e($name)?></h1>
      <?php if ($slogan!==''): ?>
        <div class="artist-brochure-subheading">
          <span class="artist-brochure-rule" aria-hidden="true"></span>
          <p class="artist-profile-slogan"><?=e($slogan)?></p>
          <span class="artist-brochure-rule" aria-hidden="true"></span>
        </div>
      <?php endif; ?>
    </header>
    <?php if ($portrait || $intro !== ''): ?>
      <div class="artist-brochure-columns">
        <?php if ($portrait):
          $portraitPhoto = public_detail_photo_sources($portrait['path'], __DIR__, $photoOwner, $portrait['width'], $portrait['height']);
          $portraitColumn = $intro === '' ? $desktopPhotoSpace : "($desktopPhotoSpace - clamp(20px, 3.2vw, 42px)) / 2";
          $portraitSizes = sprintf('(max-width: 700px) min(calc(100vw - 68px), %.3Fpx), min(calc(%s), %.3Fpx)',
            320 * $portrait['ratio'], $portraitColumn, 390 * $portrait['ratio']);
        ?>
          <figure class="artist-profile-portrait">
            <img src="<?=e($portraitPhoto['src'])?>" alt="Portret van <?=e($name)?>" decoding="async"
              <?php if ($portraitPhoto['srcset'] !== ''): ?>srcset="<?=e($portraitPhoto['srcset'])?>" sizes="<?=e($portraitSizes)?>"<?php endif; ?>
              <?php if ($portrait['width'] !== null): ?>
                width="<?=$portrait['width']?>" height="<?=$portrait['height']?>"
                style="--portrait-width: <?=$portrait['width']?>px; --portrait-ratio: <?=$portrait['width']?> / <?=$portrait['height']?>"
              <?php endif; ?>>
          </figure>
        <?php endif; ?>
        <?php if ($intro !== ''): ?><div class="artist-profile-intro"><?=nl2br(e($intro))?></div><?php endif; ?>
      </div>
    <?php endif; ?>
    <?php if ($works): ?>
      <div class="artist-brochure-gallery">
        <?php $workNumber = 0; ?>
        <?php foreach ($workRows as $row): ?>
          <?php
            $ratios = array_column($row, 'ratio');
            $columns = implode(' ', array_map(static fn(float $ratio): string => 'minmax(0, ' . $ratio . 'fr)', $ratios));
            $rowWidth = 440 * array_sum($ratios);
          ?>
          <div class="artist-brochure-gallery-row"
            style="--artwork-columns: <?=e($columns)?>; --artwork-row-width: calc(<?=$rowWidth?>px + <?=count($row) - 1?> * var(--artwork-gap))">
            <?php foreach ($row as $work):
              $workPhoto = public_detail_photo_sources($work['path'], __DIR__, $photoOwner, $work['width'], $work['height']);
              $workSizes = sprintf('(max-width: 700px) min(calc(100vw - 68px), %.3Fpx), min(calc((%s - %d * clamp(14px, 2.5vw, 24px)) * %.8F), %.3Fpx)',
                320 * $work['ratio'], $desktopPhotoSpace, count($row) - 1, $work['ratio'] / array_sum($ratios), 350 * $work['ratio']);
            ?>
              <img src="<?=e($workPhoto['src'])?>" alt="Kunstwerk <?=++$workNumber?> van <?=e($name)?>" loading="lazy" decoding="async"
                <?php if ($workPhoto['srcset'] !== ''): ?>srcset="<?=e($workPhoto['srcset'])?>" sizes="<?=e($workSizes)?>"<?php endif; ?>
                <?php if ($work['width'] !== null): ?>width="<?=$work['width']?>" height="<?=$work['height']?>"<?php endif; ?>>
            <?php endforeach; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if ($auctionLots): ?>
      <section class="artist-brochure-auction" aria-label="Werken in de veiling">
        <h2>Werken in de veiling</h2>
        <?php public_artist_auction_tiles($auctionLots, $name, ['van' => 'kunstenaar']); ?>
      </section>
    <?php endif; ?>
      <div class="artist-brochure-links" role="group" aria-label="Links en delen">
        <?php if ($artistWebsite !== ''): ?>
          <p class="artist-brochure-website"><a class="artist-brochure-link" href="<?=e($artistWebsite)?>" rel="noreferrer" aria-label="Website van <?=e($name)?>"><svg aria-hidden="true" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/></svg><span>Website</span></a></p>
        <?php endif; ?>
        <?php if ($artistInstagram !== ''): ?>
          <p class="artist-brochure-instagram"><a class="artist-brochure-link" href="<?=e($artistInstagram)?>" target="_blank" rel="noopener noreferrer" aria-label="Instagram-profiel van <?=e($name)?> (opent in een nieuw tabblad)"><svg aria-hidden="true" viewBox="0 0 24 24" width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2.5" y="2.5" width="19" height="19" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="18" cy="6.5" r="1" fill="currentColor" stroke="none"/></svg><span>Instagram</span></a></p>
        <?php endif; ?>
        <p><button class="artist-brochure-link" id="artist-share" type="button" hidden data-share-url="<?=e($artistPageUrl)?>">Deel deze kunstenaar</button></p>
      </div>
      <p id="artist-share-status" role="status" hidden></p>
  </article>
  <?php if ($artist['previous_id'] || $artist['next_id']): ?>
    <nav class="detail-side-nav" aria-label="Navigeren tussen kunstenaars">
      <?php foreach ([
        ['prev', $artist['previous_id'], 'Vorige', 'M19 12H5m7-7-7 7 7 7'],
        ['next', $artist['next_id'], 'Volgende', 'M5 12h14m-7-7 7 7-7 7'],
      ] as [$direction, $neighborId, $label, $arrow]): ?>
        <?php if ($neighborId): ?>
          <a class="detail-side-nav-<?=$direction?>" href="<?=e(url('kunstenaar.php', ['id'=>(int)$neighborId, 'van'=>'kunstenaars']))?>" aria-label="<?=e($label)?>">
            <span class="detail-side-nav-text"><?=e($label)?></span>
            <svg class="detail-side-nav-icon" aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="<?=$arrow?>"/></svg>
          </a>
        <?php endif; ?>
      <?php endforeach; ?>
    </nav>
  <?php endif; ?>
</main>
<footer class="footer"><div class="shell footer-inner public-footer-inner"><span class="footer-brand"><strong>41 LOKEREN · VEILING 2027</strong></span><p class="footer-secondary-note">Bieden gebeurt live in de zaal – vrije toegang, geen online biedingen of registratie vereist.</p><a href="<?=e(url('privacy.php'))?>">Privacy</a><a href="https://pecharko-website.pages.dev/">Designed by Pecharko</a><?php public_social_footer(); ?></div></footer>
<script src="<?=e(url('assets/artist-share.js'))?>" defer></script>
</body>
</html>
