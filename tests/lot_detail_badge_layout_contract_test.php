<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$detail = file_get_contents($root . '/catalogus-public/kavel.php');
$css = file_get_contents($root . '/catalogus-public/assets/catalogus.css');
if (!is_string($detail) || !is_string($css)) throw new RuntimeException('Missing detail badge files');
function badges_expect(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$photoStart = strpos($detail, '<div class="main-photo">');
$photoEnd = strpos($detail, '</div>', $photoStart === false ? 0 : $photoStart);
$photo = $photoStart === false || $photoEnd === false ? '' : substr($detail, $photoStart, $photoEnd - $photoStart);
badges_expect(str_contains($photo, 'lot-sold-badge detail-sold-badge')
    && str_contains($photo, '<?php elseif ($isPopular): ?><span class="lot-popular-tag detail-popular-tag">'),
    'The main photo shows Verkocht or Populair, with Verkocht taking precedence');
badges_expect(!str_contains($detail, '<div class="detail-copy"><?php if ($lot[\'status\'] === \'sold\')'), 'Sold badge must leave detail text');
badges_expect(str_contains($css, '.lot-sold-badge,.public-new-tag,.lot-popular-tag{')
    && str_contains($css, 'transform:rotate(30deg)'), 'Sold and popular badges share the rotated ribbon style');
badges_expect(str_contains($css, '.main-photo .detail-sold-badge,.main-photo .detail-popular-tag{position:absolute;top:47px;')
    && str_contains($css, '.main-photo .detail-sold-badge{left:14px}')
    && str_contains($css, '.main-photo .detail-popular-tag{right:14px;'), 'Ribbons share a baseline on opposite sides');
badges_expect(str_contains($css, '.main-photo .detail-sold-badge,.main-photo .detail-popular-tag{top:39px;min-width:100px;padding:9px 9px;font-size:10px}'),
    'Mobile ribbons share the same dimensions');
badges_expect(preg_match("~catalogus\\.css'\\)\\)\\?>\\?v=([0-9]+)~",$detail,$version)===1 && (int)$version[1]>=189,
    'Detail page loads the stylesheet revision with positioned badges');
echo "PASS: detail badges have equal dimensions and opposite upper corners.\n";
