<?php
declare(strict_types=1);
$root = dirname(__DIR__);
$home = file_get_contents($root . '/catalogus-public/index.php');
$admin = file_get_contents($root . '/catalogus-public/admin/instellingen.php');
$detail = file_get_contents($root . '/catalogus-public/kavel.php');
if ($home === false || $admin === false || $detail === false) { throw new RuntimeException('Missing PHP source'); }
$header = file_get_contents($root . '/catalogus-public/public-header.php');
if (!is_string($header) ||
    !str_contains($header, "if (!\$headerPublished) unset(\$headerLinks['kavels.php']);") ||
    !str_contains($header, 'if ($headerPublished): ?>') ||
    !str_contains($header, 'data-header-favorites')) {
  throw new RuntimeException('Missing public lot visibility guards in the shared header');
}
if (!str_contains($admin, 'Kavels tonen op website') || !str_contains($admin, "is_published")) {
  throw new RuntimeException('Global admin visibility toggle changed');
}
if (!str_contains($detail, "http_response_code(404)") || !str_contains($detail, "is_published")) {
  throw new RuntimeException('Direct lot URL access gate missing');
}
$catalog = file_get_contents($root . '/catalogus-public/kavels.php');
if ($catalog === false || !str_contains($catalog, 'require_public_site_online();')
    || !str_contains($catalog, "['is_published']") || !str_contains($catalog, 'PUBLIC_ORDER_LOTS')
    || !str_contains($catalog, 'if ($published) {')) {
  throw new RuntimeException('Dedicated catalog visibility gate missing');
}
echo "PASS global lot visibility contract\n";
