<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$mode = $argv[1] ?? '';
if ($argc !== 2 || !in_array($mode, ['--copy', '--drop-legacy-column'], true)) {
    fwrite(STDERR, "Gebruik: php scripts/migrate_artist_photos.php --copy|--drop-legacy-column\n");
    exit(2);
}

require_once dirname(__DIR__).'/private/bootstrap.php';
require_once dirname(__DIR__).'/private/artist_photo_storage.php';
require_once dirname(__DIR__).'/private/catalog_mutex.php';
require_once dirname(__DIR__).'/private/restore_journal.php';

try {
    $pdo = db();
    catalog_data_lock($pdo);
    try {
        restore_journal_require_clear();
        $legacy = (bool)$pdo->query("SHOW COLUMNS FROM seller_images LIKE 'submission_webp'")->fetch();
        $condition = "path LIKE 'kunstenaarsfoto.php?%'".($legacy ? ' OR submission_webp IS NOT NULL' : '');
        $columns = $legacy ? 'id,path,submission_webp' : 'id,path';
        $find = $pdo->prepare("SELECT $columns FROM seller_images WHERE id>? AND ($condition) ORDER BY id LIMIT 1");
        $lastId = 0;
        $count = 0;
        $bytesTotal = 0;
        $references = [];
        while (true) {
            $find->execute([$lastId]);
            $row = $find->fetch(PDO::FETCH_ASSOC);
            $find->closeCursor();
            if (!$row) break;
            $lastId = (int)$row['id'];
            $path = $row['path'];
            if (!artist_submission_photo_path($path) || isset($references[$path])) {
                throw new RuntimeException("Ongeldige of dubbele fotoverwijzing bij record $lastId.");
            }
            $references[$path] = true;
            $encoded = $row['submission_webp'] ?? null;
            $bytes = $encoded === null ? null : base64_decode($encoded, true);
            if ($encoded !== null && (!is_string($bytes) || !artist_private_photo_valid($bytes))) {
                throw new RuntimeException("Ongeldige WebP bij record $lastId.");
            }
            if ($mode === '--copy' && $bytes !== null) artist_private_photo_write($path, $bytes);
            $stored = artist_private_photo_bytes($path);
            if ($stored === null || ($bytes !== null &&
                (strlen($stored) !== strlen($bytes) || hash('sha256', $stored) !== hash('sha256', $bytes)))) {
                throw new RuntimeException("Privébestand ontbreekt of wijkt af bij record $lastId.");
            }
            $count++;
            $bytesTotal += strlen($stored);
        }
        if ($mode === '--drop-legacy-column' && $legacy) {
            $pdo->exec('ALTER TABLE seller_images DROP COLUMN submission_webp');
        }
        printf("Geverifieerd: %d privéfoto’s (%d WebP-bytes). Base64-kolom: %s.\n",
            $count, $bytesTotal, $legacy && $mode === '--copy' ? 'behouden' : 'afwezig');
    } finally {
        catalog_data_unlock($pdo);
    }
} catch (Throwable $error) {
    fwrite(STDERR, "Fotomigratie gestopt: ".$error->getMessage()."\n");
    exit(1);
}
