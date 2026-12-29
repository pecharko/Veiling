<?php
declare(strict_types=1);

// The artists overview omits its own navigation item and retains its return links.
$source = file_get_contents(dirname(__DIR__) . '/catalogus-public/kunstenaars.php');
if (!is_string($source)) {
    throw new RuntimeException('Artists overview source unavailable.');
}
if (!str_contains($source, "require __DIR__ . '/public-header.php'")) {
    throw new RuntimeException('Shared navigation is missing.');
}
$homepageLink = '<a class="back-link" href="<?=e(url(\'index.php\'))?>">← Terug naar startpagina</a>';
if (substr_count($source, $homepageLink) !== 2 ||
    !str_contains($source, '<div class="artists-overview-bottom-action" style="display:block;margin-top:0;padding-top:clamp(60px,5vw,80px)">')) {
    throw new RuntimeException('Artists overview requires a homepage return link above and below the artist list.');
}
if (str_contains($source, '← Terug naar de catalogus')) {
    throw new RuntimeException('Artists overview return links must go to the homepage rather than the catalog anchor.');
}
if (!str_contains($source, '<h1>Ontmoet onze kunstenaars</h1>')) {
    throw new RuntimeException('Artists overview heading must remain intact.');
}
if (!str_contains($source, "catalogus.css'))?>?v=223")) {
    throw new RuntimeException('Artist directory must bust stylesheet cache for updated button style.');
}
echo "PASS artist navigation and shared homepage return links.\n";
