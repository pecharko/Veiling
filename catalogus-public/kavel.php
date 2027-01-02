<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/bootstrap.php';
require_once dirname(__DIR__) . '/private/public_catalog_order.php';
require_once dirname(__DIR__) . '/private/public_photo_cache.php';
require_once dirname(__DIR__) . '/private/public_social_footer.php';
require_once dirname(__DIR__) . '/private/catalog_preview_modes.php';
require_once dirname(__DIR__) . '/private/catalog_popular_lots.php';
require_once dirname(__DIR__) . '/private/lot_artist.php';
require_public_site_online();
$s = settings();
$splitPreview = catalog_split_active($s);
$lotNum = filter_input(INPUT_GET, 'nr', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if (((int)($s['is_published'] ?? 0) !== 1 && !admin_preview_active()) || !$lotNum) { http_response_code(404); exit('Kavel niet gevonden.'); }
$st = db()->prepare("SELECT l.*, CASE WHEN seller.seller_type='kunstenaar' THEN seller.artist_name ELSE '' END AS artist_name, CASE WHEN seller.seller_type='kunstenaar' AND seller.artist_published=1 THEN seller.artist_url ELSE '' END AS artist_url, CASE WHEN seller.seller_type='kunstenaar' AND seller.artist_published=1 THEN seller.id ELSE NULL END AS published_artist_id FROM lots l LEFT JOIN lot_sellers seller ON seller.id=l.seller_id WHERE l.lot_number=? AND l.status IN ('published','sold') LIMIT 1");
$st->execute([$lotNum]);
$lot = $st->fetch();
if (!$lot) { http_response_code(404); exit('Kavel niet gevonden.'); }
$popularLotIds = catalog_popular_ids(db(), [$lot], $splitPreview, (bool)($s['catalog_split_active'] ?? false));
$isPopular = isset($popularLotIds[(int)$lot['id']]);
require_once dirname(__DIR__) . '/private/visitor_stats.php';
track_catalog_view((int)$lot['id']);
$imagesSt = db()->prepare('SELECT path FROM lot_images WHERE lot_id=? ORDER BY sort_order, id');
$imagesSt->execute([(int)$lot['id']]);
$images = $imagesSt->fetchAll(PDO::FETCH_COLUMN);
$saleLocation = (string)($lot['sale_location'] ?? '');
$catalogReturn = url('kavels.php', $splitPreview ? ['deel' => $saleLocation] : []) . '#kavelresultaten';
$fromArtists = filter_input(INPUT_GET, 'van') === 'kunstenaars';
$artistPage = $fromArtists ? filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]) : null;
$artistPageParams = $artistPage ? ['pagina' => $artistPage] : [];
$returnUrl = $fromArtists ? url('kunstenaars.php', $artistPageParams) : $catalogReturn;
$returnLabel = $fromArtists ? 'Terug naar kunstenaars' : 'Terug naar de catalogus';
if (filter_input(INPUT_GET, 'van') === 'kunstenaar' && (int)($lot['published_artist_id'] ?? 0) > 0
    && (int)($s['show_artists_overview'] ?? 1) === 1) {
  $returnUrl = url('kunstenaar.php', ['id' => (int)$lot['published_artist_id'], 'van' => 'kunstenaars']);
  $returnLabel = 'Terug naar kunstenaar';
}
$neighborOrigin = $fromArtists ? ['van' => 'kunstenaars'] + $artistPageParams : [];
$neighborScope = PUBLIC_ORDER_LOTS . ($splitPreview ? ' AND l.sale_location=current_lot.sale_location' : '');
$orderColumns = public_lot_order_columns($splitPreview && $saleLocation === 'veiling');
$previousLot = public_catalog_neighbor_clause($orderColumns, 'l', 'current_lot', true);
$nextLot = public_catalog_neighbor_clause($orderColumns, 'l', 'current_lot', false);
$neighbors = db()->prepare("SELECT
  (SELECT l.lot_number FROM lots l WHERE $neighborScope $previousLot) AS previous_number,
  (SELECT l.lot_number FROM lots l WHERE $neighborScope $nextLot) AS next_number
  FROM lots current_lot WHERE current_lot.lot_number=? AND current_lot.status IN ('published','sold')");
$neighbors->execute([$lotNum]);
$adjacent = $neighbors->fetch(PDO::FETCH_ASSOC);
$prev = $adjacent['previous_number'] ?? null;
$next = $adjacent['next_number'] ?? null;
$cover = $images[0] ?? 'assets/placeholder.svg';
$photoOwner = ['kavel' => (int)$lot['id']];
$photos = array_map(static fn(string $path): array => public_detail_photo_sources($path, __DIR__, $photoOwner), $images);
$coverPhoto = $photos[0] ?? public_detail_photo_sources($cover, __DIR__, $photoOwner);
$photoSizes = static function (float $ratio): string {
  return sprintf(
    '(max-width: 530px) min(calc(100vw - 62px), %.3Fpx), (max-width: 800px) min(calc(100vw - 90px), %.3Fpx), (max-width: 1100px) min(calc(54vw - 81.16px), calc(%.3Fvw), %.3Fpx), min(calc(54vw - 96.28px), 671px, %.3Fpx)',
    320 * $ratio, 390 * $ratio, 67 * $ratio, 620 * $ratio, 620 * $ratio
  );
};
?><!doctype html><html lang="nl"><head><link rel="icon" type="image/png" sizes="48x48" href="<?=e(url('favicon.png', ['v' => 19]))?>"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="description" content="<?=e($lot['title'] . ' — ' . $lot['subtitle'])?>"><meta property="og:title" content="<?=e('Kavel ' . $lotNum . ' — ' . $lot['title'])?>"><meta property="og:image" content="<?=e(public_photo_url($cover, ['kavel' => (int)$lot['id']]))?>"><title><?=e($lot['title'])?> | Kavel <?=e((string)$lotNum)?></title><?php if (!admin_preview_active()): ?><link rel="canonical" href="https://41lokeren.be/kavel.php?nr=<?=(int)$lotNum?>"><?php endif; ?><link rel="stylesheet" href="<?=e(url('assets/catalogus.css'))?>?v=220"><link rel="stylesheet" href="<?=e(url('assets/public-buttons.css'))?>?v=8">  <link rel="stylesheet" href="<?=e(url('assets/public-footer.css'))?>?v=1">
</head>
<body><?php admin_preview_banner(); ?>
<?php require __DIR__ . '/public-header.php'; ?>
<main class="detail-page shell"><a class="back-link" href="<?=e($returnUrl)?>">← <?=e($returnLabel)?></a><div class="detail-page-grid"><div class="detail-gallery">
  <div class="main-photo"><img id="mainPhoto" src="<?=e($coverPhoto['src'])?>"
    <?php if ($coverPhoto['srcset'] !== ''): ?>srcset="<?=e($coverPhoto['srcset'])?>" sizes="<?=e($photoSizes($coverPhoto['ratio']))?>"<?php endif; ?>
    alt="<?=e($lot['title'])?>"><?php if ($lot['status'] === 'sold'): ?><span class="lot-sold-badge detail-sold-badge">Verkocht</span><?php elseif ($isPopular): ?><span class="lot-popular-tag detail-popular-tag">Populair</span><?php endif; ?>
  </div>
  <?php if (count($photos) > 1): ?>
    <div class="thumb-row">
      <?php foreach ($photos as $idx => $photo): ?>
        <button type="button" class="thumb gallery-thumb" aria-label="Toon foto <?=($idx+1)?>" aria-pressed="<?=$idx===0?'true':'false'?>"
          data-photo="<?=e($photo['src'])?>" data-photo-srcset="<?=e($photo['srcset'])?>" data-photo-sizes="<?=e($photoSizes($photo['ratio']))?>">
          <img loading="lazy" src="<?=e($photo['thumbnail'])?>" alt="Detailfoto <?=($idx+1)?>">
        </button>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div><div class="detail-copy"><p class="eyebrow detail-category">KAVEL <?=e(str_pad((string)$lotNum,3,'0',STR_PAD_LEFT))?><?php if ($splitPreview && ($lot['sale_location'] ?? '') === 'veiling' && !empty($lot['auction_number'])): ?> · VEILINGNR. <?= (int)$lot['auction_number'] ?><?php endif; ?> · <?=e($lot['category'])?></p><h1><?=e($lot['title'])?></h1><?php if (!empty($lot['artist_name'])): ?><p class="detail-artist"><span class="lot-artist-label">Kunstenaar:</span> <span class="lot-artist-name" title="<?=e($lot['artist_name'])?>"><?php if ((int)($lot['published_artist_id'] ?? 0) > 0): ?><a href="<?=e(url('kunstenaar.php', ['id'=>(int)$lot['published_artist_id'], 'kavel'=>$lotNum]))?>"><?=e($lot['artist_name'])?></a><?php else: ?><?=lot_artist_markup($lot)?><?php endif; ?></span></p><?php endif; ?><?php if($lot['subtitle']): ?><p class="detail-subtitle"><?=e($lot['subtitle'])?></p><?php endif; ?><?php if($lot['description']): ?><div class="detail-description"><span class="detail-field-label">Beschrijving</span><div class="detail-field-value"><?=nl2br(e($lot['description']))?></div></div><?php endif; ?><?php if($lot['details']): ?><div class="detail-specs"><span class="detail-field-label">Details, afmetingen en staat</span><div class="detail-field-value"><?=nl2br(e($lot['details']))?></div></div><?php endif; ?><?php if (($previewPrice = catalog_preview_price($lot, $splitPreview)) !== null): ?><div class="detail-estimate"><span><?=e($previewPrice["label"])?></span><strong><?=e($previewPrice["amount"])?></strong></div><?php endif; ?><div class="detail-actions"><button id="detailFavorite" class="btn btn-dark" data-favorite="<?=$lotNum?>" type="button" aria-pressed="false">♡ Bewaar als favoriet</button><button id="shareLot" class="btn btn-outline" type="button">Deel dit kavel</button></div><div class="detail-notice"><?= $splitPreview && ($lot["sale_location"] ?? "") === "markt" ? "Dit marktplaatskavel kan tijdens de kijkdagen onmiddellijk ter plaatse worden aangekocht." : "Bieden gebeurt uitsluitend tijdens de fysieke veiling. Deze website aanvaardt geen online biedingen." ?></div></div></div><nav class="detail-side-nav" aria-label="Navigeren tussen kavels"><?php if($prev): ?><a class="detail-side-nav-prev" href="<?=e(url('kavel.php',['nr'=>(int)$prev] + $neighborOrigin))?>" aria-label="Vorige"><span class="detail-side-nav-text">Vorige</span><svg class="detail-side-nav-icon" aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5m7-7-7 7 7 7"/></svg></a><?php endif; ?><?php if($next): ?><a class="detail-side-nav-next" href="<?=e(url('kavel.php',['nr'=>(int)$next] + $neighborOrigin))?>" aria-label="Volgende"><span class="detail-side-nav-text">Volgende</span><svg class="detail-side-nav-icon" aria-hidden="true" focusable="false" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14m-7-7 7 7-7 7"/></svg></a><?php endif; ?></nav><nav class="detail-bottom-nav" aria-label="Terug naar overzicht"><a href="<?=e($returnUrl)?>"><?=e($returnLabel)?></a></nav></main><footer class="footer"><div class="shell footer-inner public-footer-inner"><span class="footer-brand"><strong>41 LOKEREN · VEILING 2027</strong></span><p class="footer-secondary-note">Bieden gebeurt live in de zaal – vrije toegang, geen online biedingen of registratie vereist.</p><a href="<?=e(url('privacy.php'))?>">Privacy</a><a href="https://pecharko-website.pages.dev/">Designed by Pecharko</a><?php public_social_footer(); ?></div></footer></body></html>
