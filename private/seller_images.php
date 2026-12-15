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
/** The editor has already checked edit access to the artist. */
function seller_image_download(PDO $pdo, int $sellerId, int $photoId): never {
  $st=$pdo->prepare('SELECT image_kind,slot,path FROM seller_images WHERE seller_id=? AND id=?');
  $st->execute([$sellerId,$photoId]);
  $photo=$st->fetch(PDO::FETCH_ASSOC);
  $bytes=false;
  if ($photo) {
    $path=(string)$photo['path'];
    if (artist_submission_photo_path($path)) {
      $bytes=artist_private_photo_bytes($path);
    } elseif (
      preg_match('~\Auploads/[0-9]{4}/[0-9]{2}/[a-f0-9]{32}\.(?:jpg|png|webp)\z~D',$path)
      || (getenv('LOCAL_PREVIEW_ISOLATED')==='1' && cfg('setup_key')==='local-preview-only-nonproduction'
        && preg_match('~\Auploads/preview-fixtures/artist-[1-3]-(?:portrait-1|work-[1-3])\.webp\z~D',$path))
    ) {
      $root=realpath(dirname(__DIR__).'/catalogus-public');
      $file=$root.'/'.$path;
      if ($root!==false && realpath($file)===$file && is_file($file)) {
        $bytes=@file_get_contents($file,false,null,0,16*1024*1024+1);
      }
    }
  }
  $info=is_string($bytes) && strlen($bytes)<=16*1024*1024 ? @getimagesizefromstring($bytes) : false;
  $extension=match ($info['mime']??null) {
    'image/jpeg'=>'jpg', 'image/png'=>'png', 'image/webp'=>'webp', default=>null,
  };
  if ($extension===null) { http_response_code(404); exit('Foto niet gevonden.'); }
  $position=$photo['image_kind']==='portrait'?'portret':'werk-'.(int)$photo['slot'];
  header('Cache-Control: private, no-store');
  header('X-Content-Type-Options: nosniff');
  header('Content-Type: '.$info['mime']);
  header('Content-Disposition: attachment; filename="kunstenaar-'.$sellerId.'-'.$position.'.'.$extension.'"');
  header('Content-Length: '.strlen($bytes));
  echo $bytes;
  exit;
}

function seller_image_check(string $kind,int $slot): void {
  if (!(($kind==='work' && $slot>=1 && $slot<=3) || ($kind==='portrait' && $slot===1))) {
    throw new InvalidArgumentException('Ongeldige fotopositie.');
  }
}
function seller_image_upload(PDO $pdo,int $sellerId,string $kind,int $slot,array $file,?int $actorId=null,bool $notifyArtist=false): void {
  seller_image_check($kind,$slot);
  $uploadError=$file['error']??UPLOAD_ERR_NO_FILE;
  if (in_array($uploadError,[UPLOAD_ERR_NO_TMP_DIR,UPLOAD_ERR_CANT_WRITE,UPLOAD_ERR_EXTENSION],true)) {
    throw new RuntimeException('Foto-upload kon niet worden verwerkt.');
  }
  if ($uploadError!==UPLOAD_ERR_OK
      || !isset($file['tmp_name']) || !is_string($file['tmp_name'])
      || !is_uploaded_file($file['tmp_name'])) {
    throw new PhotoValidationException('Selecteer een geldige foto om te uploaden.');
  }
  $st=$pdo->prepare('SELECT seller_type,submission_hash FROM lot_sellers WHERE id=?');
  $st->execute([$sellerId]);
  $seller=$st->fetch(PDO::FETCH_ASSOC);
  if (($seller['seller_type']??'')!=='kunstenaar') throw new InvalidArgumentException('Foto’s zijn alleen voor kunstenaars.');
  if (!empty($seller['submission_hash'])) {
    require_once __DIR__.'/artist_submissions.php';
    $path=artist_private_photo_store(artist_private_webp($file['tmp_name']));
  } else {
    $path=store_image($file['tmp_name'],(string)($file['name']??'foto'),$kind==='portrait');
  }
  $previous=null;
  $commitAttempted=false;
  try {
    $pdo->beginTransaction();
    $find=$pdo->prepare('SELECT path FROM seller_images WHERE seller_id=? AND image_kind=? AND slot=? FOR UPDATE');
    $find->execute([$sellerId,$kind,$slot]);
    $previous=$find->fetchColumn();
    $save=$pdo->prepare('INSERT INTO seller_images (seller_id,image_kind,slot,path) VALUES (?,?,?,?)
      ON DUPLICATE KEY UPDATE path=VALUES(path)');
    $save->execute([$sellerId,$kind,$slot,$path]);
    if ($actorId!==null) $pdo->prepare('UPDATE lot_sellers SET updated_by_admin_id=?,updated_by_name=?,updated_at=UTC_TIMESTAMP() WHERE id=?')->execute([$actorId,seller_actor_name($pdo,$actorId),$sellerId]);
    if ($notifyArtist) seller_queue_artist_profile_update($pdo,$sellerId);
    $commitAttempted=true;
    if (!$pdo->commit()) throw new RuntimeException('Foto-opslag kon niet worden bevestigd.');
  } catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if (!$commitAttempted) seller_image_unlink($pdo,$path);
    throw $ex;
  }
  if (is_string($previous) && $previous!==$path) {
    seller_image_unlink($pdo,$previous);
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
  seller_image_unlink($pdo,(string)$path);
}
function seller_image_clear(PDO $pdo,int $sellerId): void {
  $rows=seller_image_rows($pdo,$sellerId);
  $pdo->prepare('DELETE FROM seller_images WHERE seller_id=?')->execute([$sellerId]);
  foreach($rows as $row) seller_image_unlink($pdo,(string)$row['path']);
}

function seller_image_unlink(PDO $pdo, string $path): void {
  if (artist_submission_photo_path($path)) {
    artist_private_photo_delete($pdo,$path);
  } else {
    catalog_safe_unlink_photo($path,dirname(__DIR__).'/catalogus-public');
  }
}
