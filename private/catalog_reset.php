<?php
declare(strict_types=1);
require_once __DIR__.'/photo_delete_safety.php';
require_once __DIR__.'/catalog_popularity_refresh.php';

/**
 * Destructive, explicit administrator operation.
 * Caller holds the catalog advisory mutex and has checked CSRF/role/confirmation.
 * Lots, their photo references and the issued-number registry reset atomically.
 */
function reset_catalog_lots(PDO $pdo): array {
  if ($pdo->inTransaction()) throw new LogicException('Catalog reset requires a new transaction.');
  $paths = [];
  try {
    $pdo->beginTransaction();
    if ($pdo->query("SELECT 1 FROM lots WHERE status='sold' AND sale_location='markt' LIMIT 1")->fetchColumn()) {
      throw new DomainException('Draai verkochte marktkavels eerst terug via Marktplaats.');
    }
    $paths = $pdo->query('SELECT DISTINCT i.path FROM lot_images i
      WHERE NOT EXISTS (SELECT 1 FROM seller_images s WHERE BINARY s.path=BINARY i.path)')->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec('DELETE FROM lot_images');
    $count = $pdo->exec('DELETE FROM lots');
    $pdo->exec('DELETE FROM issued_lot_numbers');
    catalog_popularity_clear($pdo);
    $pdo->commit();
    return ['deleted' => $count, 'paths' => $paths];
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}

/** Remove referenced photos, failing closed for suspicious filesystem paths. */
function reset_catalog_photo_files(array $paths, string $publicRoot): int {
  $failed = 0;
  foreach ($paths as $path) {
    if (!is_string($path) || !preg_match('~\\Auploads/[0-9]{4}/[0-9]{2}/[a-f0-9]{32}\\.(?:webp|jpg|png)\\z~D', $path)) continue;
    $candidate = rtrim($publicRoot, '/').'/'.$path;
    if (!is_file($candidate) && !is_link($candidate)) continue;
    if (!catalog_safe_unlink_photo($path, $publicRoot)) $failed++;
  }
  return $failed;
}
