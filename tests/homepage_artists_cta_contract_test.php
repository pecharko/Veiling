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
$directoryLinks = strpos($home, 'class="front-good-causes front-catalog-links"');
$artworkRecruitment = strpos($home, 'class="front-recruit front-recruit-lot"');
if ($directoryLinks === false || $artworkRecruitment === false || $directoryLinks <= $artworkRecruitment
    || !str_contains($home, '<?php if ($showArtists || $published): ?>')
    || !str_contains($home, "\$s['show_artists_overview']")) {
    throw new RuntimeException('The homepage directory links must follow recruitment and respect availability.');
}
$linksMarkup = substr($home, $directoryLinks, strpos($home, '</section>', $directoryLinks) - $directoryLinks);
foreach (['showArtists' => 'kunstenaars.php', 'published' => 'kavels.php'] as $setting => $destination) {
    $branch = explode('<?php endif; ?>', explode('<?php if ($' . $setting . '): ?>', $linksMarkup, 2)[1] ?? '', 2)[0];
    if (!str_contains($branch, "url('$destination')") || !str_contains($branch, 'class="front-good-cause"')) {
        throw new RuntimeException('Missing conditional homepage link: ' . $destination);
    }
}
if (!str_contains($home, "assets/homepage-bundle.css'))?>?v=21")) {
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
