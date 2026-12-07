<?php
declare(strict_types=1);
require_once __DIR__.'/images.php';
require_once __DIR__.'/photo_delete_safety.php';
require_once __DIR__.'/lot_sellers.php';

/** Call only from authenticated seller management while holding the catalog mutex. */
function seller_image_rows(PDO $pdo,int $sellerId): array {
  $st=$pdo->prepare('SELECT id,seller_id,image_kind,slot,path FROM seller_images WHERE seller_id=? ORDER BY image_kind,slot');
  $st->execute([$sellerId]);
  return $st->fetchAll(PDO::FETCH_ASSOC);
}
function seller_image_check(string $kind,int $slot): void {
  if (!(($kind==='work' && $slot>=1 && $slot<=3) || ($kind==='portrait' && $slot===1))) {
    throw new InvalidArgumentException('Ongeldige fotopositie.');
  }
}
function seller_image_upload(PDO $pdo,int $sellerId,string $kind,int $slot,array $file,?int $actorId=null,bool $notifyArtist=false): void {
  seller_image_check($kind,$slot);
  if (($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK
      || !isset($file['tmp_name']) || !is_string($file['tmp_name'])
      || !is_uploaded_file($file['tmp_name'])) {
    throw new RuntimeException('Selecteer een geldige foto om te uploaden.');
  }
  $st=$pdo->prepare('SELECT seller_type,submission_hash FROM lot_sellers WHERE id=?');
  $st->execute([$sellerId]);
  $seller=$st->fetch(PDO::FETCH_ASSOC);
  if (($seller['seller_type']??'')!=='kunstenaar') throw new InvalidArgumentException('Foto’s zijn alleen voor kunstenaars.');
  $encoded=null;
  if (!empty($seller['submission_hash'])) {
    require_once __DIR__.'/artist_submissions.php';
    $encoded=artist_private_webp($file['tmp_name']);
    $path='kunstenaarsfoto.php?ref='.bin2hex(random_bytes(16));
  } else {
    $path=store_image($file['tmp_name'],(string)($file['name']??'foto'),$kind==='portrait');
  }
  $previous=null;
  try {
    $pdo->beginTransaction();
    $find=$pdo->prepare('SELECT path FROM seller_images WHERE seller_id=? AND image_kind=? AND slot=? FOR UPDATE');
    $find->execute([$sellerId,$kind,$slot]);
    $previous=$find->fetchColumn();
    $save=$pdo->prepare('INSERT INTO seller_images (seller_id,image_kind,slot,path,submission_webp) VALUES (?,?,?,?,?)
      ON DUPLICATE KEY UPDATE path=VALUES(path),submission_webp=VALUES(submission_webp)');
    $save->execute([$sellerId,$kind,$slot,$path,$encoded]);
    if ($actorId!==null) $pdo->prepare('UPDATE lot_sellers SET updated_by_admin_id=?,updated_by_name=?,updated_at=UTC_TIMESTAMP() WHERE id=?')->execute([$actorId,seller_actor_name($pdo,$actorId),$sellerId]);
    if ($notifyArtist) seller_queue_artist_profile_update($pdo,$sellerId);
    $pdo->commit();
  } catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($encoded===null) catalog_safe_unlink_photo($path,dirname(__DIR__).'/catalogus-public');
    throw $ex;
  }
  if (is_string($previous) && $previous!==$path) {
    catalog_safe_unlink_photo($previous,dirname(__DIR__).'/catalogus-public');
  }
}
function seller_image_delete(PDO $pdo,int $sellerId,string $kind,int $slot,?int $actorId=null,bool $notifyArtist=false): void {
  seller_image_check($kind,$slot);
  $pdo->beginTransaction();
  try {
    $st=$pdo->prepare('SELECT path FROM seller_images WHERE seller_id=? AND image_kind=? AND slot=? FOR UPDATE');
    $st->execute([$sellerId,$kind,$slot]);
    $path=$st->fetchColumn();
    if ($path===false) throw new InvalidArgumentException('Foto niet gevonden.');
    if ($kind==='portrait') {
      $statusQuery=$pdo->prepare('SELECT artist_published FROM lot_sellers WHERE id=? FOR UPDATE');
      $statusQuery->execute([$sellerId]);
      if ((int)$statusQuery->fetchColumn()===1) {
        throw new InvalidArgumentException('Trek eerst de publicatie van de kunstenaar in voordat je de portretfoto verwijdert.');
      }
    }
    $pdo->prepare('DELETE FROM seller_images WHERE seller_id=? AND image_kind=? AND slot=?')->execute([$sellerId,$kind,$slot]);
    if ($actorId!==null) $pdo->prepare('UPDATE lot_sellers SET updated_by_admin_id=?,updated_by_name=?,updated_at=UTC_TIMESTAMP() WHERE id=?')->execute([$actorId,seller_actor_name($pdo,$actorId),$sellerId]);
    if ($notifyArtist) seller_queue_artist_profile_update($pdo,$sellerId);
    $pdo->commit();
  } catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $ex;
  }
  catalog_safe_unlink_photo((string)$path,dirname(__DIR__).'/catalogus-public');
}
function seller_image_clear(PDO $pdo,int $sellerId): void {
  $rows=seller_image_rows($pdo,$sellerId);
  $pdo->prepare('DELETE FROM seller_images WHERE seller_id=?')->execute([$sellerId]);
  foreach($rows as $row) catalog_safe_unlink_photo((string)$row['path'],dirname(__DIR__).'/catalogus-public');
}
