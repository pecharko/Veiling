<?php
declare(strict_types=1);
// Isolated GD integration test: no database, no OVH, no actual uploads.
if (!extension_loaded('gd') || !function_exists('imagewebp')) {
  fwrite(STDERR, "GD with WebP required for this test.\n"); exit(1);
}
$root = dirname(__DIR__);
$source = file_get_contents($root . '/private/images.php');
if ($source === false) throw new RuntimeException('Missing image code');
$needle = "require_once __DIR__ . '/bootstrap.php';";
if (substr_count($source, $needle) !== 1) throw new RuntimeException('Bootstrap structure changed');
require_once $root . '/private/photo_delete_safety.php';
require_once $root . '/private/public_photo_cache.php';
function url(string $path, array $params = []): string {
  return '/' . $path . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
}

$source = str_replace([$needle, "require_once __DIR__ . '/photo_delete_safety.php';"], '', $source);
// eval() cannot accept a strict_types declaration after its opening tag.
$source = preg_replace('/^<\\?php\\s*declare\\(strict_types=1\\);/', '<?php', $source, 1);
if ($source === null) throw new RuntimeException('Could not prepare isolated code');
eval('?>' . $source);
$tmp = sys_get_temp_dir() . '/veiling-gd-' . bin2hex(random_bytes(6));
if (!mkdir($tmp)) throw new RuntimeException('Failed to create temporary directory');
$produced = [];
try {
  foreach (['jpeg', 'png'] as $format) {
    $im = imagecreatetruecolor(3600, 2400);
    $color = imagecolorallocate($im, 20, 80, 130);
    imagefilledrectangle($im, 0, 0, 3599, 2399, $color);
    $input = $tmp . '/image.' . ($format === 'jpeg' ? 'jpg' : 'png');
    $saved = $format === 'jpeg' ? imagejpeg($im, $input, 90) : imagepng($im, $input);
    imagedestroy($im);
    if (!$saved) throw new RuntimeException('Could not create input');
    $relative = store_image($input, basename($input));
    $target = $root . '/catalogus-public/' . $relative;
    $produced[] = $target;
    $info = getimagesize($target);
    if (!$info || $info['mime'] !== 'image/webp' || $info[0] !== 1800 || $info[1] !== 1200) {
      throw new RuntimeException('Incorrect WebP dimensions or format for ' . $format);
    }
    $variant = $relative . '.overview.webp';
    $thumbnail = $root . '/catalogus-public/' . $variant;
    $thumbInfo = getimagesize($thumbnail);
    if ($thumbInfo[0] !== 800 || $thumbInfo[1] !== 533 || $thumbInfo['mime'] !== 'image/webp'
        || filesize($thumbnail) >= filesize($target)
        || catalog_overview_photo_path($relative, $root . '/catalogus-public') !== $variant) {
      throw new RuntimeException('Incorrect overview file for ' . $format);
    }
    $sources = public_detail_photo_sources($relative, $root . '/catalogus-public', ['kavel' => 42]);
    if ($sources['srcset'] !== $sources['thumbnail'] . ' 800w, ' . $sources['src'] . ' 1800w'
        || !str_contains($sources['thumbnail'], 'overview.webp&kavel=42') || $sources['ratio'] !== 1.5) {
      throw new RuntimeException('Photo sources must use measured widths and the authorized lot URLs');
    }
    unlink($thumbnail);
    $fallback = public_detail_photo_sources($relative, $root . '/catalogus-public', ['kavel' => 42]);
    if ($fallback['src'] !== $sources['src'] || $fallback['thumbnail'] !== $sources['src'] || $fallback['srcset'] !== '') {
      throw new RuntimeException('Missing overview falls back to the original photo');
    }
    catalog_prepare_overview_photo($relative, $root . '/catalogus-public');
    if (catalog_overview_webp((string) file_get_contents($thumbnail)) !== null) {
      throw new RuntimeException('A small image should keep its original bytes');
    }
    echo "PASS: $format 3600x2400 -> WebP 1800x1200 and overview 800x533\n";
  }
  $privateRef = 'kunstenaarsfoto.php?ref=' . str_repeat('a', 32);
  $private = public_detail_photo_sources($privateRef, $root . '/catalogus-public', ['kunstenaar' => 42], 1000, 1500);
  if ($private['srcset'] !== '/' . $privateRef . '&size=overview 533w, /' . $privateRef . ' 1000w'
      || public_detail_photo_sources($privateRef, $root . '/catalogus-public', ['kunstenaar' => 42], 360, 540)['srcset'] !== '') {
    throw new RuntimeException('Private portrait uses actual overview width and preserves small originals');
  }
  $oversized = $tmp . '/oversized.jpg';
  $handle = fopen($oversized, 'wb');
  ftruncate($handle, 16 * 1024 * 1024 + 1);
  fclose($handle);
  try { store_image($oversized, 'oversized.jpg'); throw new RuntimeException('Oversized upload accepted'); }
  catch (PhotoValidationException $e) {
    if (!str_contains($e->getMessage(), 'groter dan 16 MB')) throw $e;
    echo "PASS: upload above 16 MB rejected as a validation error\n";
  }

  $processingFailed = false;
  try {
    @write_optimized_webp($input, $tmp . '/missing-directory/output.webp');
  } catch (PhotoValidationException $e) {
    throw new RuntimeException('An unavailable destination is an internal processing failure.', 0, $e);
  } catch (RuntimeException) {
    $processingFailed = true;
  }
  if (!$processingFailed) throw new RuntimeException('Writing to an unavailable destination unexpectedly succeeded.');
  echo "PASS: unavailable destination is reported as an internal processing failure\n";
} finally {
  foreach ($produced as $path) catalog_safe_unlink_photo(substr($path, strlen($root . '/catalogus-public/')), $root . '/catalogus-public');
  foreach (glob($tmp . '/*') ?: [] as $path) unlink($path);
  rmdir($tmp);
}
echo "PASS: isolated GD integration; 48 MP peak-memory test remains open\n";
