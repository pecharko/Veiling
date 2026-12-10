<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/private/public_photo_cache.php';
header('Cache-Control: private, no-store');

function photo_not_found(): never {
    http_response_code(404);
    exit;
}

$path = $_GET['pad'] ?? null;
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit;
}
if (!is_string($path)) photo_not_found();

$public = true;
$variant = 'full';
if (!preg_match(PUBLIC_PHOTO_ASSET_PATH, $path)) {
    require dirname(__DIR__) . '/private/bootstrap.php';

    if (preg_match(CATALOG_PHOTO_UPLOAD_PATH, $path, $parts)) {
        $original = $parts[1];
        if (isset($parts[2])) $variant = 'overview';
    } elseif (getenv('LOCAL_PREVIEW_ISOLATED') === '1' && cfg('setup_key') === 'local-preview-only-nonproduction'
        && preg_match(PREVIEW_PHOTO_FIXTURE_PATH, $path)) {
        $original = $path;
    } else {
        photo_not_found();
    }

    $options = ['options' => ['min_range' => 1]];
    $lot = filter_input(INPUT_GET, 'kavel', FILTER_VALIDATE_INT, $options);
    $artist = filter_input(INPUT_GET, 'kunstenaar', FILTER_VALIDATE_INT, $options);
    $settings = settings();
    if ($lot && !$artist) {
        $query = db()->prepare("SELECT 1 FROM lot_images i JOIN lots l ON l.id=i.lot_id
            WHERE i.lot_id=? AND i.path=? AND l.status IN ('published','sold') LIMIT 1");
        $owner = $lot;
        $visible = (int)($settings['is_published'] ?? 0) === 1;
    } elseif ($artist && !$lot) {
        $query = db()->prepare("SELECT 1 FROM seller_images i JOIN lot_sellers s ON s.id=i.seller_id
            WHERE i.seller_id=? AND i.path=? AND s.seller_type='kunstenaar'
            AND s.artist_published=1 AND s.artist_name<>'' LIMIT 1");
        $owner = $artist;
        $visible = (int)($settings['show_artists_overview'] ?? 1) === 1;
    } else {
        photo_not_found();
    }
    $query->execute([$owner, $original]);
    if (!$query->fetchColumn()) photo_not_found();

    $public = $visible && (int)($settings['is_site_online'] ?? 1) === 1;
    if (!$public) {
        $preview = admin_preview_active();
        header('Cache-Control: private, no-store');
        if (!$preview) photo_not_found();
    }

    if ($variant === 'overview') {
        $source = __DIR__ . '/' . $original;
        if (realpath($source) !== $source || !is_file($source)) photo_not_found();
    }
}

$file = __DIR__ . '/' . $path;
if (realpath($file) !== $file || !is_file($file)) photo_not_found();
$bytes = @file_get_contents($file, false, null, 0, 16 * 1024 * 1024 + 1);
if ($bytes === false || $bytes === '' || strlen($bytes) > 16 * 1024 * 1024) photo_not_found();

$types = ['webp' => 'image/webp', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'png' => 'image/png', 'avif' => 'image/avif', 'gif' => 'image/gif'];
header('Content-Type: ' . $types[pathinfo($path, PATHINFO_EXTENSION)]);
header('X-Content-Type-Options: nosniff');
if ($public) public_photo_revalidate($bytes, $variant);
header('Content-Length: ' . strlen($bytes));
if ($method === 'GET') echo $bytes;
