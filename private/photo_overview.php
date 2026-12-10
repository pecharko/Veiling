<?php
declare(strict_types=1);

const CATALOG_OVERVIEW_PHOTO_SIZE = 800;

/** Derived files stay outside the snapshot photo filename pattern. */
function catalog_overview_variant_path(string $path): ?string {
    if (!preg_match('~\\Auploads/[0-9]{4}/[0-9]{2}/[a-f0-9]{32}\\.(?:webp|jpg|png)\\z~D', $path)) return null;
    return $path . '.overview.webp';
}

function catalog_overview_photo_path(string $path, string $publicRoot): string {
    if (preg_match('~\\Akunstenaarsfoto\\.php\\?ref=[a-f0-9]{32}\\z~D', $path)) {
        return $path . '&size=overview';
    }
    $variant = catalog_overview_variant_path($path);
    if ($variant === null) return $path;
    $original = $publicRoot . '/' . $path;
    $file = $publicRoot . '/' . $variant;
    if (!is_file($original) || !is_file($file) || is_link($file)) return $path;
    return $variant;
}

/** Dimensions shared by the browser source list and the existing encoder. */
function catalog_overview_dimensions(int $width, int $height): ?array {
    $longSide = max($width, $height);
    if ($longSide <= CATALOG_OVERVIEW_PHOTO_SIZE || $longSide > 1800) return null;
    $scale = CATALOG_OVERVIEW_PHOTO_SIZE / $longSide;
    return [max(1, (int)round($width * $scale)), max(1, (int)round($height * $scale))];
}

/** Return a distinct, smaller WebP, or let the caller use the original bytes. */
function catalog_overview_webp(string $bytes): ?string {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) return null;
    $info = @getimagesizefromstring($bytes);
    if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) return null;
    $dimensions = catalog_overview_dimensions($info[0], $info[1]);
    if ($dimensions === null) return null;
    [$width, $height] = $dimensions;
    $source = @imagecreatefromstring($bytes);
    if ($source === false) return null;
    $image = imagecreatetruecolor($width, $height);
    if ($image === false) return null;
    imagealphablending($image, false);
    imagesavealpha($image, true);
    if (!imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, $info[0], $info[1])) return null;

    $temp = fopen('php://temp', 'w+b');
    if ($temp === false) return null;
    try {
        if (!imagewebp($image, $temp, 82) || !rewind($temp)) return null;
        $output = stream_get_contents($temp);
        return is_string($output) && $output !== '' && strlen($output) < strlen($bytes) ? $output : null;
    } finally {
        fclose($temp);
    }
}

/** Caller writes under the same catalog mutex as the source photo. */
function catalog_prepare_overview_photo(string $path, string $publicRoot): void {
    $variant = catalog_overview_variant_path($path);
    if ($variant === null) return;
    $file = $publicRoot . '/' . $path;
    if (realpath($file) !== $file || !is_file($file)) return;
    $size = filesize($file);
    if (!$size || $size > 16 * 1024 * 1024 || file_exists($publicRoot . '/' . $variant)) return;
    $bytes = @file_get_contents($file, false, null, 0, $size);
    if (!is_string($bytes)) return;
    $overview = catalog_overview_webp($bytes);
    if ($overview === null) return;

    catalog_write_overview_file($publicRoot . '/' . $variant, $overview, 0644);
}

function catalog_private_overview_dir(bool $create): ?string {
    $root = realpath(sys_get_temp_dir());
    if ($root === false) return null;
    $directory = $root . '/veiling-overview-' . hash('sha256', __DIR__);
    if ($create && !is_dir($directory)) @mkdir($directory, 0700);
    if (realpath($directory) !== $directory || (fileperms($directory) & 0777) !== 0700) return null;
    return $directory;
}

function catalog_private_overview_key(string $bytes): string {
    return hash('sha256', "overview-webp-v1\0" . $bytes);
}

/** Delete only the cached variant matching the removed submission photo. */
function catalog_delete_private_overview_webp(string $bytes): void {
    $directory = catalog_private_overview_dir(false);
    if ($directory === null) return;
    $key = catalog_private_overview_key($bytes);
    $slot = $directory . '/' . substr($key, 0, 2);
    if (realpath($slot) !== $slot || !is_file($slot)) return;
    $prefix = $key . "\n";
    if (@file_get_contents($slot, false, null, 0, strlen($prefix)) === $prefix) @unlink($slot);
}

/** Call only after the private portrait endpoint has authorized the source photo. */
function catalog_private_overview_webp(string $bytes): ?string {
    $directory = catalog_private_overview_dir(true);
    if ($directory === null) return catalog_overview_webp($bytes);

    // A fixed set of slots bounds cache usage. The complete digest prevents a
    // slot collision or a restored/replaced photo from returning old bytes.
    $key = catalog_private_overview_key($bytes);
    $slot = $directory . '/' . substr($key, 0, 2);
    $prefix = $key . "\n";
    $cached = realpath($slot) === $slot && is_file($slot)
        ? @file_get_contents($slot, false, null, 0, 262144 + strlen($prefix))
        : false;
    if (is_string($cached) && str_starts_with($cached, $prefix) && strlen($cached) > strlen($prefix)) {
        return substr($cached, strlen($prefix));
    }

    $overview = catalog_overview_webp($bytes);
    if ($overview !== null && strlen($overview) <= 262144) {
        catalog_write_overview_file($slot, $prefix . $overview, 0600);
    }
    return $overview;
}

function catalog_write_overview_file(string $destination, string $bytes, int $mode): void {
    $directory = dirname($destination);
    $temp = @tempnam($directory, '.overview-');
    if ($temp === false) return;
    try {
        if (dirname($temp) === $directory && @file_put_contents($temp, $bytes) === strlen($bytes)
            && @chmod($temp, $mode)) {
            @rename($temp, $destination);
        }
    } finally {
        if (is_file($temp)) @unlink($temp);
    }
}
