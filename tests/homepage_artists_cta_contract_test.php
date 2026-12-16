<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$home = file_get_contents($root . '/catalogus-public/index.php');
$artists = file_get_contents($root . '/catalogus-public/kunstenaars.php');
if (!is_string($home) || !is_string($artists)) {
    throw new RuntimeException('Homepage or artists page missing.');
}

if (!preg_match('~<nav class="front-hero-actions"[^>]*>(.*?)</nav>~s', $home, $match)) {
    throw new RuntimeException('Homepage title bar must contain a navigation row.');
}
if (!str_contains($match[1], '<?php if (!$showGoodCauses): ?>')) {
    throw new RuntimeException('The hero good-cause button must be shown only while the project panel is hidden.');
}
$actions = str_replace(['<?php if (!$showGoodCauses): ?>', '<?php endif; ?>'], '', $match[1]);
$links = [
    'kunstenaars.php' => 'Deelnemende kunstenaars',
    'goede-doel.php' => 'Meer over het goede doel',
    'vorige-editie.php' => 'Vorige editie',
];
$expected = '';
foreach ($links as $path => $label) {
    $expected .= '<a class="front-btn front-btn-outline" href="<?=e(url(\'' . $path . '\'))?>">' . $label . '</a>';
}
if (preg_replace('~>\s+<~', '><', trim($actions)) !== $expected) {
    throw new RuntimeException('The title bar must show exactly the three expected links in order.');
}
if (!str_contains($home, "assets/homepage-bundle.css'))?>?v=3")) {
    throw new RuntimeException('Homepage title bar CSS needs the updated cache version.');
}
if (!str_contains($artists, 'if ($artistsOverviewEnabled) {')) {
    throw new RuntimeException('Artists destination must keep coming-soon behavior.');
}
$assets = $root . '/catalogus-public/assets/';
$sources = ['home-v18.css', 'home-recruitment-preview.css', 'public-buttons.css', 'public-footer.css'];
$expected = '';
foreach ($sources as $name) {
    $source = file_get_contents($assets . $name);
    if ($source === false || str_contains($home, "assets/" . $name)) {
        throw new RuntimeException("Homepage stylesheet source missing or loaded separately: $name");
    }
    $expected .= $source;
}
if (file_get_contents($assets . 'homepage-bundle.css') !== $expected) {
    throw new RuntimeException(
        'Regenerate homepage-bundle.css by concatenating ' . implode(', ', $sources) . ' in that order, then update its URL version.'
    );
}

echo "PASS homepage title bar shows exactly three links in the expected order.\n";
