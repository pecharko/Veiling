<?php
declare(strict_types=1);

// Preserve navigation to the homepage, catalog, artists and previous edition,
// with the mockup actions in the closing section.
$source = file_get_contents(dirname(__DIR__).'/catalogus-public/goede-doel.php');
if (!is_string($source)) throw new RuntimeException('Good cause page unavailable.');
if (!str_contains($source, "require __DIR__ . '/public-header.php'")) {
    throw new RuntimeException('Shared navigation is missing.');
}
$homeReturn = '<a class="back-link" href="<?=e(url(\'index.php\'))?>">← Terug naar de startpagina</a>';
$topSection = 'class="shell cause-announcement-inner">';
$actions = strstr($source, '<div class="cause-actions">');
if (!preg_match('~' . preg_quote($topSection, '~') . '\s*' . preg_quote($homeReturn, '~') . '~', $source)
    || $actions === false
    || !str_contains($actions, "url('kunstwerk-interesse.php')")
    || !str_contains($actions, "url('kavels.php')")
    || substr_count($source, $homeReturn) !== 1
    || !str_contains($source, "assets/goede-doel.css'))?>?v=7")) {
    throw new RuntimeException('Expected a homepage link at the top and a catalog link at the bottom, and previous edition only in the header.');
}
echo "PASS good cause header and return link destinations.\n";
