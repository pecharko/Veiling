<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$home = file_get_contents($root . '/catalogus-public/index.php');
$artists = file_get_contents($root . '/catalogus-public/kunstenaars.php');
if (!is_string($home) || !is_string($artists)) {
    throw new RuntimeException('Homepage or artists page missing.');
}

if (!str_contains($home, 'class="front-feature-card front-feature-artists" aria-label="Deelnemende kunstenaars"')
    || !str_contains($home, '>Deelnemende kunstenaars</span>')) {
    throw new RuntimeException('The participating artists link belongs on the artists card.');
}
if (!str_contains($home, '<a class="front-feature-card front-causes"')
    || !str_contains($home, 'id="front-causes-label">Meer info over het goede doel</span>')) {
    throw new RuntimeException('The published charity card must be a single link around the image and label.');
}
if (!str_contains($home, "assets/homepage-bundle.css'))?>?v=11")) {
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

echo "PASS homepage links for the artists card and the published charity card.\n";
