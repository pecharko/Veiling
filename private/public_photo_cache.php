<?php
declare(strict_types=1);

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
