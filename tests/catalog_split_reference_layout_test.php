<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$home = file_get_contents($root . '/catalogus-public/index.php');
$catalog = file_get_contents($root . '/catalogus-public/kavels.php');
$css = file_get_contents($root . '/catalogus-public/assets/catalogus.css');
if ($home === false || $catalog === false || $css === false) throw new RuntimeException('Layout files missing');
if (str_contains($home, 'id="catalogus"') || str_contains($home, 'catalog-preview-tabs')) {
    throw new RuntimeException('Catalog overview must be absent from the homepage.');
}
foreach (['id="catalogus"', 'catalog-preview-explain-copy', 'catalog-preview-tab-icon',
    'catalogus-veilinghamer-illustratie.webp', 'catalog-preview-help', 'Bied mee tijdens de benefietveiling',
    'Koop het meteen tijdens de kijkdagen', 'directory-grid'] as $piece) {
    if (!str_contains($catalog, $piece)) throw new RuntimeException('Dedicated catalog layout incomplete: ' . $piece);
}
if (substr_count($catalog, 'data-icon="auction-gavel"') !== 2) throw new RuntimeException('Matching gavel icons required.');
foreach (['.catalog-preview-tabs .front-recruit-button.active', 'catalog-preview-help strong', '@media(max-width:650px)'] as $rule) {
    if (!str_contains($css, $rule)) throw new RuntimeException('Responsive design missing: ' . $rule);
}
echo "PASS split catalog layout exists only on the dedicated page\n";
