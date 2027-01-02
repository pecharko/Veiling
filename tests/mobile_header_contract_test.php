<?php
declare(strict_types=1);

// Render the shared header without loading bootstrap or a database.
function settings(): array { return $GLOBALS['publicHeaderFixture']; }
function admin_preview_active(): bool { return false; }
if (!function_exists('e')) {
    function e(string $text): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
}
function url(string $file, array $params = []): string
{
    return '/' . $file . ($params ? '?' . http_build_query($params) : '');
}

$root = dirname(__DIR__);
$css = file_get_contents($root . '/catalogus-public/assets/catalogus.css');
if (!preg_match('/\.public-site-header\s*\{\s*position: relative;/s', $css) ||
    !str_contains($css, '.admin-preview-banner ~ header.public-site-header { top: auto !important; }')) {
    throw new RuntimeException('The header must scroll with the page, including in admin preview.');
}

$pages = [
    'index.php' => 'Home', 'kavels.php' => 'Bekijk kavels', 'kunstenaars.php' => 'Kunstenaars',
    'goede-doel.php' => 'De goede doelen', 'vorige-editie.php' => 'Vorige editie',
    'kavel.php' => null, 'kunstenaar.php' => null, 'kunstenaar-interesse.php' => null,
    'kunstwerk-interesse.php' => null, 'kunstenaarsformulier.php' => null, 'privacy.php' => null,
];
$GLOBALS['publicHeaderFixture'] = ['is_published' => 1, 'show_good_causes' => 1, 'contact_email' => 'test@example.invalid'];
$filters = ['categorie' => 'Keramiek'];
$onlyFavorites = false;
$resultsLink = static fn(array $params): string => url('kavels.php', $params) . '#kavelresultaten';
foreach ($pages as $pageName => $omitted) {
    $source = file_get_contents($root . '/catalogus-public/' . $pageName);
    $expectedVersion = match ($pageName) {
        'kunstenaar.php' => 226,
        'kunstenaars.php' => 225,
        'kavels.php' => 224,
        default => 220,
    };
    if (!str_contains($source, "require __DIR__ . '/public-header.php'") ||
        !str_contains($source, "assets/catalogus.css'))?>?v=" . $expectedVersion)) {
        throw new RuntimeException('Shared header or current stylesheet missing: ' . $pageName);
    }
    $_SERVER['SCRIPT_NAME'] = '/' . $pageName;
    ob_start();
    require $root . '/catalogus-public/public-header.php';
    $markup = ob_get_clean();
    foreach (['>Contact</a>', '>Werk aanbieden <span', 'data-header-favorites'] as $required) {
        if (substr_count($markup, $required) !== 2) throw new RuntimeException('Missing desktop or mobile link: ' . $required);
    }
    foreach (array_filter($pages) as $label) {
        if (substr_count($markup, '>' . $label . '</a>') !== ($label === $omitted ? 0 : 2)) {
            throw new RuntimeException('Incorrect page links on ' . $pageName);
        }
    }
    if (!str_contains($markup, '<span class="brand-name">41 LOKEREN</span>')) {
        throw new RuntimeException('Shared header brand changed.');
    }
}
$GLOBALS['publicHeaderFixture'] = ['is_published' => 0, 'show_good_causes' => 0];
$_SERVER['SCRIPT_NAME'] = '/index.php';
ob_start();
require $root . '/catalogus-public/public-header.php';
$markup = ob_get_clean();
if (str_contains($markup, '>Bekijk kavels</a>') || str_contains($markup, 'data-header-favorites') ||
    !str_contains($markup, 'mailto:veiling@41lokeren.be')) {
    throw new RuntimeException('Unpublished catalogue or fallback contact behavior regressed.');
}

require __DIR__ . '/artist_compact_previous_edition_contract_test.php';
require __DIR__ . '/lot_mobile_navigation_contract_test.php';
echo "PASS shared navigation, publishing guards and scrolling header.\n";
