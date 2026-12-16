<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$home = file_get_contents($root . '/catalogus-public/index.php');
$artists = file_get_contents($root . '/catalogus-public/kunstenaars.php');
if (!is_string($home) || !is_string($artists)) {
    throw new RuntimeException('Homepage or artists page missing.');
}

if (!preg_match('~<\?php if \(!\$showGoodCauses\): \?>\s*<nav class="front-hero-actions"[^>]*>(.*?)</nav>~s', $home, $match)
    || substr_count($match[1], '<a ') !== 1
    || !str_contains($match[1], '>Meer over het goede doel</a>')) {
    throw new RuntimeException('The hero keeps only the charity link while the project card is hidden.');
}
if (!str_contains($home, 'class="front-feature-card front-feature-artists" aria-label="Deelnemende kunstenaars"')
    || !str_contains($home, '>Deelnemende kunstenaars</span>')) {
    throw new RuntimeException('The participating artists link belongs on the artists card.');
}
if (!str_contains($home, "assets/homepage-bundle.css'))?>?v=5")) {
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

echo "PASS homepage links for the artists card and both charity states.\n";
