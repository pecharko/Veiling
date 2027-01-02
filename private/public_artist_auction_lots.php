<?php
declare(strict_types=1);

require_once __DIR__ . '/public_catalog_order.php';
require_once __DIR__ . '/catalog_preview_modes.php';
require_once __DIR__ . '/photo_overview.php';
require_once __DIR__ . '/public_photo_cache.php';

function public_artist_auction_lots(PDO $pdo, array $artistIds, array $settings): array {
  $auctionLotsByArtist = [];
  if ($artistIds && ((int)($settings['is_published'] ?? 0) === 1 || admin_preview_active())) {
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
  return $auctionLotsByArtist;
}

function public_artist_auction_tiles(array $auctionLots, string $name, array $origin): void {
  if (!$auctionLots) return;
  ?>
    <div class="artists-overview-auction">
      <ul class="artists-overview-lots" aria-label="Veilingkavels van <?=e($name)?>">
        <?php foreach ($auctionLots as $lot):
          $number = (int)$lot['lot_number'];
          $label = 'Bekijk kavel ' . $number . ': ' . $lot['title'];
          $cover = catalog_overview_photo_path($lot['cover'] ?: 'assets/placeholder.svg', dirname(__DIR__) . '/catalogus-public');
        ?>
          <li><a href="<?=e(url('kavel.php', ['nr' => $number] + $origin))?>" aria-label="<?=e($label)?>" title="<?=e($label)?>">
            <img src="<?=e(public_photo_url($cover, ['kavel' => (int)$lot['id']]))?>" alt="" loading="lazy" decoding="async" width="52" height="52">
          </a></li>
        <?php endforeach; ?>
      </ul>
      <p><?=count($auctionLots)?> <?=count($auctionLots) === 1 ? 'kavel' : 'kavels'?> in de veiling</p>
    </div>
  <?php
}
