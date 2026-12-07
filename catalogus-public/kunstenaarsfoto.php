<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require_once dirname(__DIR__).'/private/photo_overview.php';
require_no_index();
header('Cache-Control: private, no-store');
$ref=$_GET['ref']??'';
if (!is_string($ref) || !preg_match('/^[a-f0-9]{32}$/D',$ref)) { http_response_code(404); exit; }
$path='kunstenaarsfoto.php?ref='.$ref;
$stmt=db()->prepare("SELECT s.artist_published FROM seller_images i JOIN lot_sellers s ON s.id=i.seller_id
    WHERE i.path=? AND i.submission_webp IS NOT NULL AND s.seller_type='kunstenaar'");
$stmt->execute([$path]);
$status=$stmt->fetchColumn();
if ($status===false) { http_response_code(404); exit; }
$public=(int)$status===1 && (int)(settings()['is_site_online']??1)===1;
if (!$public) {
    if (!admin_preview_session_present()) { http_response_code(404); exit; }
    require_auth(false);
}
$stmt=db()->prepare('SELECT i.submission_webp FROM seller_images i JOIN lot_sellers s ON s.id=i.seller_id WHERE i.path=? AND (?=0 OR s.artist_published=1)');
$stmt->execute([$path,(int)$public]);
$content=$stmt->fetchColumn();
if (!is_string($content)) { http_response_code(404); exit; }
header('X-Content-Type-Options: nosniff');
header('Content-Type: image/webp');
$bytes=base64_decode($content,true);
if ($bytes === false) exit;
if (($_GET['size'] ?? null) === 'overview') {
    $bytes=catalog_private_overview_webp($bytes) ?? $bytes;
}
echo $bytes;
