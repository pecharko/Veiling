<?php
declare(strict_types=1);

require_once __DIR__.'/lot_artist.php';
require_once __DIR__.'/photo_overview.php';

const ARTIST_PRIVATE_PHOTO_MAX_BYTES = 12 * 1024 * 1024;
const ARTIST_PRIVATE_PHOTO_PREFIX = 'kunstenaarsfoto.php?ref=';

function artist_private_photo_directory(): string {
    return __DIR__.'/artist-photos';
}

function artist_private_photo_file(string $path): ?string {
    if (!artist_submission_photo_path($path)) return null;
    $directory = artist_private_photo_directory();
    if (realpath($directory) !== $directory) return null;
    return $directory.'/'.substr($path, strlen(ARTIST_PRIVATE_PHOTO_PREFIX)).'.webp';
}

function artist_private_photo_bytes(string $path): ?string {
    $file = artist_private_photo_file($path);
    if ($file === null || !is_file($file) || realpath($file) !== $file) return null;
    $bytes = @file_get_contents($file, false, null, 0, ARTIST_PRIVATE_PHOTO_MAX_BYTES + 1);
    return is_string($bytes) && artist_private_photo_valid($bytes) ? $bytes : null;
}

function artist_private_photo_valid(string $bytes): bool {
    return strlen($bytes) <= ARTIST_PRIVATE_PHOTO_MAX_BYTES
        && (@getimagesizefromstring($bytes)['mime'] ?? null) === 'image/webp';
}

/** The catalog lock serializes writers. An existing reference always identifies the same bytes. */
function artist_private_photo_write(string $path, string $bytes): void {
    if (!artist_submission_photo_path($path) || !artist_private_photo_valid($bytes)) {
        throw new RuntimeException('Ongeldige private kunstenaarsfoto.');
    }

    $directory = artist_private_photo_directory();
    if (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory)) {
        throw new RuntimeException('Kan de privémap voor kunstenaarsfoto’s niet aanmaken.');
    }
    $file = artist_private_photo_file($path);
    if ($file === null) throw new RuntimeException('Ongeldige privémap voor kunstenaarsfoto’s.');
    clearstatcache(true, $file);
    if (file_exists($file) || is_link($file)) {
        if (artist_private_photo_bytes($path) === $bytes) return;
        throw new RuntimeException('Er bestaat al een afwijkend privébestand voor deze foto.');
    }

    $temporary = tempnam($directory, '.foto-');
    if ($temporary === false) throw new RuntimeException('Kan geen tijdelijk fotobestand maken.');
    try {
        if (dirname($temporary) !== $directory
            || file_put_contents($temporary, $bytes) !== strlen($bytes)
            || hash_file('sha256', $temporary) !== hash('sha256', $bytes)
            || !rename($temporary, $file)) {
            throw new RuntimeException('Kon de privéfoto niet volledig opslaan.');
        }
    } finally {
        if (is_file($temporary)) @unlink($temporary);
    }
}

function artist_private_photo_store(string $bytes): string {
    $path = ARTIST_PRIVATE_PHOTO_PREFIX.bin2hex(random_bytes(16));
    artist_private_photo_write($path, $bytes);
    return $path;
}

/** Call after commit or a confirmed rollback, while holding the catalog lock. */
function artist_private_photo_delete(PDO $pdo, string $path): void {
    $file = artist_private_photo_file($path);
    if ($file === null || !is_file($file) || realpath($file) !== $file) return;

    $reference = $pdo->prepare('SELECT 1 FROM seller_images WHERE path=? LIMIT 1');
    $reference->execute([$path]);
    if ($reference->fetchColumn() !== false) return;

    $bytes = artist_private_photo_bytes($path);
    if (!@unlink($file)) {
        error_log('[41Lokeren] Private kunstenaarsfoto kon niet worden verwijderd.');
        return;
    }
    if ($bytes !== null) catalog_delete_private_overview_webp($bytes);
}
