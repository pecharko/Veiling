<?php
declare(strict_types=1);
$home = file_get_contents(dirname(__DIR__) . '/catalogus-public/index.php');
if (!is_string($home)) throw new RuntimeException('Homepage missing');
foreach (['<form class="toolbar"', 'Filter toepassen', 'Wis filters', "l.title LIKE ?", "l.category = ?", "str_replace('l.market_price'"] as $removed) {
    if (str_contains($home, $removed)) throw new RuntimeException('Old lot filter remains: '.$removed);
}
$catalog = file_get_contents(dirname(__DIR__) . '/catalogus-public/kavels.php');
if ($catalog === false || str_contains($home, 'id="catalogus"')) throw new RuntimeException('Wrong catalog entry point');
foreach (['catalog-preview-tabs', 'public_lot_order_sql', 'id="favoritesOnly"', 'pagination directory-pagination'] as $retained) {
    if (!str_contains($catalog, $retained)) throw new RuntimeException('Required catalog functionality missing: '.$retained);
}
echo "PASS home has no lot filters; dedicated catalog retains split, favorites and pagination\n";
