<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require_once dirname(__DIR__).'/private/artist_photo_storage.php';
require_once dirname(__DIR__).'/private/public_photo_cache.php';
require_no_index();
header('Cache-Control: private, no-store');
$ref=$_GET['ref']??'';
if (!is_string($ref) || !preg_match('/^[a-f0-9]{32}$/D',$ref)) { http_response_code(404); exit; }
$path='kunstenaarsfoto.php?ref='.$ref;
$stmt=db()->prepare("SELECT s.artist_published FROM seller_images i JOIN lot_sellers s ON s.id=i.seller_id
    WHERE i.path=? AND s.seller_type='kunstenaar'");
$stmt->execute([$path]);
$status=$stmt->fetchColumn();
if ($status===false) { http_response_code(404); exit; }
$public=(int)$status===1 && (int)(settings()['is_site_online']??1)===1;
if (!$public) {
    if (!admin_preview_session_present()) { http_response_code(404); exit; }
    // Starting the admin session sends its own cache headers.
    header('Cache-Control: private, no-store');
    require_auth(false);
}
$bytes=artist_private_photo_bytes($path);
if ($bytes===null) { http_response_code(404); exit; }
header('X-Content-Type-Options: nosniff');
header('Content-Type: image/webp');
$overview = ($_GET['size'] ?? null) === 'overview';
if ($overview) {
    $bytes=catalog_private_overview_webp($bytes) ?? $bytes;
}
if ($public) public_photo_revalidate($bytes, $overview ? 'overview' : 'full');
echo $bytes;
