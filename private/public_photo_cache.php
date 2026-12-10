<?php
declare(strict_types=1);

require_once __DIR__ . '/photo_overview.php';

const PUBLIC_PHOTO_ASSET_PATH = '~\Aassets/[a-zA-Z0-9._-]+\.(?:webp|jpe?g|png|avif|gif)\z~D';
const CATALOG_PHOTO_UPLOAD_PATH = '~\A(uploads/[0-9]{4}/[0-9]{2}/[a-f0-9]{32}\.(?:webp|jpg|png))(\.overview\.webp)?\z~D';
const PREVIEW_PHOTO_FIXTURE_PATH = '~\Auploads/preview-fixtures/artist-[1-3]-(?:portrait-1|work-[1-3])\.webp\z~D';

function public_photo_url(string $path, array $owner = []): string {
    if (preg_match(PUBLIC_PHOTO_ASSET_PATH, $path)) {
        return url('foto.php', ['pad' => $path]);
    }
    if ($owner && (preg_match(CATALOG_PHOTO_UPLOAD_PATH, $path) || preg_match(PREVIEW_PHOTO_FIXTURE_PATH, $path))) {
        return url('foto.php', ['pad' => $path] + $owner);
    }
    return url($path);
}

/** Build a responsive source list without creating any photo files while rendering. */
function public_detail_photo_sources(string $path, string $publicRoot, array $owner, ?int $width = null, ?int $height = null): array {
    $src = public_photo_url($path, $owner);
    $sources = ['src' => $src, 'thumbnail' => $src, 'srcset' => '', 'ratio' => 1.0];
    $overview = catalog_overview_photo_path($path, $publicRoot);
    if ($overview === $path) return $sources;

    if (str_starts_with($overview, 'kunstenaarsfoto.php?')) {
        if (!$width || !$height || !function_exists('imagecreatefromstring') || !function_exists('imagewebp')) return $sources;
        // The authorized endpoint generates this size on demand, with an original-image fallback.
        $variantWidth = catalog_overview_dimensions($width, $height)[0] ?? 0;
    } else {
        $original = $publicRoot . '/' . $path;
        $variant = $publicRoot . '/' . $overview;
        if (realpath($original) !== $original || realpath($variant) !== $variant) return $sources;
        $originalBytes = @filesize($original);
        $variantBytes = @filesize($variant);
        if (!$originalBytes || !$variantBytes || $variantBytes >= $originalBytes) return $sources;
        $originalInfo = @getimagesize($original);
        $variantWidth = @getimagesize($variant)[0] ?? 0;
        [$width, $height] = $originalInfo ?: [0, 0];
    }

    if (!$width || !$height || !$variantWidth || $variantWidth >= $width) return $sources;
    $thumbnail = public_photo_url($overview, $owner);
    return [
        'src' => $src,
        'thumbnail' => $thumbnail,
        'srcset' => $thumbnail . ' ' . $variantWidth . 'w, ' . $src . ' ' . $width . 'w',
        'ratio' => $width / $height,
    ];
}

/** Call only after checking that the current representation is publicly accessible. */
function public_photo_revalidate(string $bytes, string $variant): void {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) return;

    $etag = '"' . $variant . '-' . hash('sha256', $bytes) . '"';
    header('Cache-Control: private, no-cache');
    header('ETag: ' . $etag);

    $ifNoneMatch = trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    $validators = array_map('trim', explode(',', $ifNoneMatch));
    if ($ifNoneMatch === '*' || in_array($etag, $validators, true) || in_array('W/' . $etag, $validators, true)) {
        http_response_code(304);
        exit;
    }
}
