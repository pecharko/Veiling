<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$home = file_get_contents($root . '/catalogus-public/index.php');
$artists = file_get_contents($root . '/catalogus-public/kunstenaars.php');
if (!is_string($home) || !is_string($artists)) {
    throw new RuntimeException('Homepage or artists page missing.');
}

if (str_contains($home, 'front-feature-artists') || !str_contains($home, "public-header.php")) {
    throw new RuntimeException('Keep the artists link in the navigation without a separate homepage card.');
}
$causesStart = strpos($home, '<section class="front-good-causes"');
$causesEnd = strpos($home, '<section class="front-recruit front-recruit-artist"');
if ($causesStart === false || $causesEnd === false || $causesStart >= $causesEnd
    || !str_contains($home, '<?php if ($showGoodCauses): ?>' . "\n    <section class=\"front-good-causes\"")) {
    throw new RuntimeException('The published charity section belongs above artist recruitment.');
}
$causes = substr($home, $causesStart, $causesEnd - $causesStart);
foreach (['#emiliani-title', '#matinu-title'] as $anchor) {
    if (!str_contains($causes, $anchor)) {
        throw new RuntimeException('Missing charity project link: ' . $anchor);
    }
}
if (!str_contains($home, "assets/homepage-bundle.css'))?>?v=19")) {
    throw new RuntimeException('Homepage CSS needs the updated cache version.');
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

echo "PASS homepage artists navigation and published charity section.\n";
