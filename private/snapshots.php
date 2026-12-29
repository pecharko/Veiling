<?php
declare(strict_types=1);
/** 41 Lokeren snapshot engine; lives outside the public document root. */
require_once __DIR__ . '/catalog_mutex.php';
require_once __DIR__ . '/catalog_popularity_refresh.php';
require_once __DIR__ . '/settings_cache.php';
require_once __DIR__ . '/restore_journal.php';
require_once __DIR__ . '/artist_photo_storage.php';
const SNAP_FORMAT = '41lokeren-v13-catalog-only';
const SNAP_TABLES = ['settings','lot_categories','lot_sellers','artist_status_audit','lots','lot_images','seller_images','artist_submission_refusals','marketplace_sale_events'];
const SNAP_INSERT = [
 'marketplace_sale_events'=>['id','lot_id','lot_number','event_type','previous_price','sale_price','actor_id','actor_name','occurred_at'],
 'artist_status_audit'=>['seller_id','previous_status','new_status','changed_by_name','changed_at'],
 'artist_submission_refusals'=>['submission_hash'],
 'settings'=>['id','title','subtitle','introduction','event_date','event_time','location','address','contact_email','practical_info','show_artist_recruitment','show_artwork_recruitment','is_published','is_site_online','catalog_split_active','show_report_issue_link','show_artists_overview','show_good_causes','submission_deadline','show_artist_invitation_tile','show_lot_invitation_tile','updated_at'],
 'lot_categories'=>['id','name'],
 'lot_sellers'=>['id','buddy_admin_id','seller_type','name','email','mobile_number','internal_comment','bank_account_name','bank_account_iban','submission_hash','creator_role','artist_name','artist_url','artist_instagram_url','artist_intro','artist_slogan','artist_published','public_position','created_by_admin_id','created_by_name','created_at','updated_by_admin_id','updated_by_name','updated_at'],
 'lots'=>['id','buddy_admin_id','lot_number','title','subtitle','category','description','details','estimate_min','estimate_max','market_price','starting_bid','auction_only','created_by_admin_id','status','sale_location','auction_number','seller_id','seller_percentage','public_position','market_position','published_at','created_at','updated_at','last_edited_by_admin_id','last_edited_at'],
 'lot_images'=>['id','lot_id','path','sort_order','source_name','created_at'],
 'seller_images'=>['id','seller_id','image_kind','slot','path','created_at'],
];
// Optional catalog columns during a schema transition.
const SNAP_OPTIONAL_COLUMNS = [
 'settings'=>['is_site_online','catalog_split_active','show_report_issue_link','show_artists_overview','show_artist_recruitment','show_artwork_recruitment','show_good_causes','submission_deadline','show_artist_invitation_tile','show_lot_invitation_tile'],
 'lots'=>['public_position','market_position','published_at','buddy_admin_id'],
 'lot_sellers'=>['public_position','buddy_admin_id'],
];
function snap_dir(): string {return __DIR__.'/backups';}
function snap_uploads(): string {return dirname(__DIR__).'/catalogus-public/uploads';}
function snap_init(): void {
 if(!class_exists(ZipArchive::class)) throw new RuntimeException('PHP-extensie zip ontbreekt. Vraag OVHcloud om ZipArchive of gebruik een handmatige backup.');
 $d=snap_dir(); if(!is_dir($d) && !mkdir($d,0700,true)) throw new RuntimeException('Kan private/backups niet aanmaken.');
 if(!is_writable($d)) throw new RuntimeException('Map private/backups is niet schrijfbaar.');
}
function snap_name(string $s): bool {return (bool)preg_match('/^snapshot-20[0-9]{6}-[0-9]{6}-[a-f0-9]{12}\.zip$/D',$s);}
function snap_path(string $s): string {if(!snap_name($s))throw new RuntimeException('Ongeldige snapshotnaam.');return snap_dir().'/'.$s;}
const SNAP_ALIAS_MAX_LENGTH = 120;
/** Resolve a regular snapshot in the real backup directory without following symlinks. */
function snap_mutable_path(string $name): string {
 if(!snap_name($name))throw new RuntimeException('Ongeldige snapshotnaam.');
 $dir=snap_dir();
 if(is_link($dir)||!is_dir($dir))throw new RuntimeException('Ongeldige snapshotmap.');
 $root=realpath($dir);
 if($root===false||$root!==$dir)throw new RuntimeException('Snapshotmap kan niet veilig worden gevalideerd.');
 $path=$root.DIRECTORY_SEPARATOR.$name;
 clearstatcache(true,$path);
 if(is_link($path)||!is_file($path)||realpath($path)!==$path)
  throw new RuntimeException('Snapshot niet gevonden of onveilig bestand.');
 return $path;
}
function snap_valid_alias(string $alias): bool {
 return preg_match('/^[^\p{Cc}\p{Zl}\p{Zp}]{0,'.SNAP_ALIAS_MAX_LENGTH.'}$/uD', $alias) === 1;
}
function snap_read_alias(string $path): string {
 $aliasPath = $path.'.alias';
 if(is_link($aliasPath) || !is_file($aliasPath)) return '';
 $alias = @file_get_contents($aliasPath, false, null, 0, SNAP_ALIAS_MAX_LENGTH * 4 + 1);
 return is_string($alias) && snap_valid_alias($alias) ? $alias : '';
}
/** Store the display alias beside the ZIP. Caller must hold snap_lock(). */
function snap_set_alias(string $name, string $alias): void {
 if(!snap_valid_alias($alias)) throw new InvalidArgumentException('Ongeldige snapshotalias.');
 $aliasPath = snap_mutable_path($name).'.alias';
 if($alias === '') {
  if((is_link($aliasPath) || is_file($aliasPath)) && !unlink($aliasPath))
   throw new RuntimeException('Kon snapshotalias niet wissen.');
  return;
 }
 $tmp = tempnam(snap_dir(), '.alias-');
 if($tmp === false) throw new RuntimeException('Kon tijdelijk aliasbestand niet aanmaken.');
 try {
  if(dirname($tmp) !== snap_dir() || file_put_contents($tmp, $alias) !== strlen($alias) || !rename($tmp, $aliasPath))
   throw new RuntimeException('Kon snapshotalias niet opslaan.');
 } finally {
  if(is_file($tmp)) unlink($tmp);
 }
}
/** Caller must hold snap_lock(). Never follow symlinks for deletion. */
function snap_delete(string $name): void {
 $path = snap_mutable_path($name);
 if(!unlink($path))throw new RuntimeException('Kon snapshot niet verwijderen.');
 $aliasPath = $path.'.alias';
 if((is_link($aliasPath) || is_file($aliasPath)) && !@unlink($aliasPath))
  error_log('[41Lokeren backup] Kon alias van verwijderde snapshot niet wissen.');
}
function snap_listing(): array {
 $items=[]; if(!is_dir(snap_dir()))return [];
 foreach(new DirectoryIterator(snap_dir()) as $file){
  if(!$file->isFile()||!snap_name($file->getFilename()))continue;
  $items[]=['name'=>$file->getFilename(),'size'=>$file->getSize(),'time'=>$file->getMTime(),
   'alias'=>$file->isLink() ? '' : snap_read_alias($file->getPathname())];
 }
 usort($items,fn($a,$b)=>strcmp($b['name'],$a['name']));return $items;
}
function snap_public_photo_path(string $path): bool {
 return preg_match('~^uploads/[0-9]{4}/[0-9]{2}/[a-f0-9]{32}\.(?:webp|jpg|png)$~D',$path)===1
  || (getenv('LOCAL_PREVIEW_ISOLATED')==='1' && function_exists('cfg')
   && cfg('setup_key')==='local-preview-only-nonproduction'
   && preg_match('~^uploads/preview-fixtures/artist-[1-3]-(?:portrait-1|work-[1-3])\.webp$~D',$path)===1);
}
function snap_assets(): array {
 $root=snap_uploads(); $result=[]; if(!is_dir($root))return $result;
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
 foreach($it as $file){if(!$file->isFile()||$file->isLink())continue;
  $rel=str_replace('\\','/',substr($file->getPathname(),strlen($root)+1));
  if(!snap_public_photo_path('uploads/'.$rel))continue;
  $result[$rel]=$file->getPathname();
 }
 ksort($result);return $result;
}
function snap_artist_photo_entry(string $path): ?string {
 return artist_submission_photo_path($path)
  ? 'artist-photos/'.substr($path, strlen(ARTIST_PRIVATE_PHOTO_PREFIX)).'.webp'
  : null;
}
function snap_require_referenced_photos(array $tables, array $hashes): void {
 $photos=$tables['lot_images'] ?? [];
 $artistEntries=[];
 foreach ($tables['seller_images'] ?? [] as $image) {
  $entry=snap_artist_photo_entry((string)($image['path']??''));
  if($entry===null){$photos[]=$image;continue;}
  if(isset($artistEntries[$entry])||!isset($hashes[$entry]))
   throw new RuntimeException('Snapshot bevat een ontbrekende of dubbele private kunstenaarsfoto.');
  $artistEntries[$entry]=true;
 }
 foreach($hashes as $entry=>$hash){
  if(str_starts_with($entry,'artist-photos/')&&!isset($artistEntries[$entry]))
   throw new RuntimeException('Snapshot bevat een private foto zonder verwijzing.');
 }
 foreach($photos as $image){
  $path=$image['path'] ?? null;
  if(!is_string($path) || !snap_public_photo_path($path) || !isset($hashes[$path]))
   throw new RuntimeException('Snapshot bevat niet alle kavelfoto’s: ontbrekende of ongeldige fotoverwijzing.');
 }
}
function snap_lock(){ $fp=fopen(snap_dir().'/.operation.lock','c'); if(!$fp||!flock($fp,LOCK_EX|LOCK_NB))throw new RuntimeException('Er loopt al een backup- of herstelbewerking.');return $fp; }
/** Read durable catalog data without derived analysis or legacy photo payloads. */
function snap_read_rows(PDO $pdo, string $table): array {
 $columns=$table==='seller_images'?implode(',',SNAP_INSERT[$table]):'*';
 $rows=$pdo->query('SELECT '.$columns.' FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC);
 if ($table==='lots') {
  foreach ($rows as &$row) unset($row['popular_until'], $row['popular_views']);
  unset($row);
 }
 return $rows;
}
/** Allow a simulated quota only through explicit internal calls (e.g. isolated CI tests). */
function snap_create(PDO $pdo,int $quotaBytes=1073741824): string {
 if($quotaBytes<=0)throw new InvalidArgumentException('Ongeldige hostinglimiet.');
 snap_init();$lock=snap_lock();$tmp=null;$catalogLocked=false;
 try{
  // Do not archive mixed or unverified data during an interrupted restore.
  restore_journal_require_clear();
  // Exclude every participating writer until the ZIP has been finalized.
  catalog_data_lock($pdo);$catalogLocked=true;
  // One InnoDB read view for ALL tables. Without this, concurrent commits can
  // make a snapshot contain old settings but newer lots or image references.
  // Our advisory mutex remains held while both DB rows and photos are archived.
  if($pdo->inTransaction())throw new RuntimeException('Snapshot vereist een nieuwe, afzonderlijke databasetransactie.');
  $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
  $pdo->beginTransaction();
  try{
   $rows=[];
   foreach(SNAP_TABLES as $table){
    $rows[$table]=snap_read_rows($pdo,$table);
   }
   $pdo->commit();
  }catch(Throwable $e){
   if($pdo->inTransaction())$pdo->rollBack();
   throw $e;
  }
  $assets=[];
  foreach(snap_assets() as $relative=>$file)$assets['uploads/'.$relative]=$file;
  foreach($rows['seller_images'] as $image){
   $entry=snap_artist_photo_entry($image['path']);
   if($entry===null)continue;
   $file=artist_private_photo_file($image['path']);
   if($file===null || artist_private_photo_bytes($image['path'])===null)
    throw new RuntimeException('Private kunstenaarsfoto ontbreekt of is beschadigd.');
   $assets[$entry]=$file;
  }
  $bytes=0;foreach($assets as $path)$bytes+=(int)filesize($path);
  if($bytes>350*1024*1024)throw new RuntimeException('Foto’s groter dan 350 MB. Maak eerst een handmatige kopie of vergroot hostingruimte.');
  $free=@disk_free_space(snap_dir());if(!snap_has_physical_capacity($free,$bytes))throw new RuntimeException('Te weinig vrije ruimte voor een snapshot.');
  // The catalog snapshot never captures visitor statistics, even when geo is installed.
  $format=SNAP_FORMAT;
  $payload=['format'=>$format,'created_at'=>gmdate('c'),'tables'=>$rows];
  $data=json_encode($payload,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
  if(strlen($data)>30*1024*1024)throw new RuntimeException('Snapshotdatabase te groot.');
  $space=snap_storage_stats($quotaBytes);
  if($space['warnings'])throw new RuntimeException('Opslaggebruik kan niet volledig worden bepaald; snapshot uit voorzorg geweigerd.');
  if(!snap_has_estimated_capacity($space,$bytes,strlen($data)))
   throw new RuntimeException('Onvoldoende geschatte hostingruimte voor deze snapshot (inclusief veiligheidsmarge). Download en verwijder eerst oude snapshots.');
  $name='snapshot-'.date('Ymd-His').'-'.bin2hex(random_bytes(6)).'.zip';$tmp=snap_dir().'/.building-'.bin2hex(random_bytes(8)).'.zip';
  $zip=new ZipArchive();if($zip->open($tmp,ZipArchive::CREATE|ZipArchive::EXCL)!==true)throw new RuntimeException('Kon ZIP niet aanmaken.');
  $hashes=[];
  try{
   $zip->addFromString('database.json',$data);$hashes['database.json']=hash('sha256',$data);
   // addFile may read lazily at close(). Do not trust pre-close hashes:
   // validate the real ZIP bytes below before publishing any new snapshot.
   foreach($assets as $entry=>$file){
    if(!$zip->addFile($file,$entry))
      throw new RuntimeException('Kon foto niet toevoegen: '.$entry);
    $hash=hash_file('sha256',$file);
    if(!is_string($hash))throw new RuntimeException('Kan foto checksum niet bepalen.');
    $hashes[$entry]=$hash;
   }
   snap_require_referenced_photos($rows,$hashes);
   $manifest=json_encode(['format'=>$format,'sha256'=>$hashes,'total_files'=>count($assets)],JSON_THROW_ON_ERROR);
   $zip->addFromString('manifest.json',$manifest);
  }finally{if(!$zip->close())throw new RuntimeException('Kon ZIP niet volledig schrijven.');}
  // Fail closed if source bytes changed before libzip finished reading files,
  // or if the completed ZIP/manifest contains any invalid/corrupt bytes.
  // Bounded streaming verification happens before publicizing the ZIP.
  snap_verified_file($tmp);
  if(!rename($tmp,snap_path($name)))throw new RuntimeException('Kon snapshot niet afronden.');$tmp=null;
  return $name;
 }finally{
  if($tmp&&is_file($tmp))@unlink($tmp);
  try{if($catalogLocked)catalog_data_unlock($pdo);}
  finally{flock($lock,LOCK_UN);fclose($lock);}
 }
}
/** Internal verification for a finished private ZIP, including a not-yet-published one. */
function snap_verified_file(string $path): array {
 if(is_link($path)||!is_file($path))throw new RuntimeException('Snapshot bestaat niet.');
 $zip=new ZipArchive();if($zip->open($path)!==true)throw new RuntimeException('ZIP onleesbaar.');
 try{
  $m=$zip->getFromName('manifest.json');$d=$zip->getFromName('database.json');
  if($m===false||$d===false||strlen($d)>30*1024*1024)throw new RuntimeException('Ongeldige snapshotinhoud.');
  $manifest=json_decode($m,true,512,JSON_THROW_ON_ERROR);$database=json_decode($d,true,512,JSON_THROW_ON_ERROR);
  if(($database['format']??null)!==SNAP_FORMAT||($manifest['format']??null)!==$database['format'])throw new RuntimeException('Niet-ondersteund snapshotformaat.');
  if(!is_array($database['tables']??null)||array_keys($database['tables'])!==SNAP_TABLES)
   throw new RuntimeException('Onvolledige databasetabellen.');
  $hashes=$manifest['sha256']??null;if(!is_array($hashes)||count($hashes)>20000||!isset($hashes['database.json']))throw new RuntimeException('Ongeldige bestandslijst.');
  if(!hash_equals($hashes['database.json'],hash('sha256',$d)))throw new RuntimeException('Database checksum ongeldig.');
  // Never import historic analytics from a catalog snapshot, including former v2-geo files.
  if(array_key_exists('analytics',$database))throw new RuntimeException('Catalogussnapshot mag geen bezoekersstatistieken bevatten.');
  $size=0;
  foreach($hashes as $entry=>$hash){
   if($entry==='database.json')continue;
   if(!is_string($entry)||(!snap_public_photo_path($entry)
    && !preg_match('~^artist-photos/[a-f0-9]{32}\.webp$~D',$entry))
    ||!preg_match('/^[a-f0-9]{64}$/D',(string)$hash))throw new RuntimeException('Ongeldige fotoverwijzing.');
   $st=$zip->statName($entry);if(!$st||$st['size']>12*1024*1024)throw new RuntimeException('Ontbrekende of te grote foto.');$size+=(int)$st['size'];
   if($size>350*1024*1024)throw new RuntimeException('Snapshot te groot.');
   // A valid ZIP CRC is not enough: verify every archived photo against the
   // SHA-256 in the manifest before declaring a snapshot restorable.
   $stream=$zip->getStream($entry);
   if(!is_resource($stream))throw new RuntimeException('Snapshotfoto is niet leesbaar.');
   $ctx=hash_init('sha256');$read=0;
   try{
    while(!feof($stream)){
     $chunk=fread($stream,1024*1024);
     if($chunk===false || ($chunk==='' && !feof($stream)))
       throw new RuntimeException('Snapshotfoto kon niet volledig worden gelezen.');
     $read+=strlen($chunk);
     if($read>(int)$st['size'])throw new RuntimeException('Snapshotfoto heeft onjuiste lengte.');
     hash_update($ctx,$chunk);
    }
   }finally{fclose($stream);}
   if($read!==(int)$st['size'] || !hash_equals($hash,hash_final($ctx)))
    throw new RuntimeException('Foto checksum ongeldig.');
   if(str_starts_with($entry,'artist-photos/')){
    $bytes=$zip->getFromName($entry);
    if(!is_string($bytes)||!artist_private_photo_valid($bytes))
     throw new RuntimeException('Ongeldige WebP in de snapshot.');
   }
  }
  if($zip->numFiles!==count($hashes)+1)throw new RuntimeException('Snapshot bevat onverwachte bestanden.');
  snap_require_referenced_photos($database['tables'],$hashes);
  foreach(SNAP_TABLES as $table) {
   if(!is_array($database['tables'][$table]))throw new RuntimeException('Ongeldige tabel '.$table);
   foreach($database['tables'][$table] as $row) {
    if(!is_array($row)||array_diff(array_keys($row),SNAP_INSERT[$table])) {
     throw new RuntimeException('Ongeldige kolommen bij '.$table);
    }
    if ($table==='artist_submission_refusals' || ($table==='lot_sellers' && isset($row['submission_hash']))) {
     if (!is_string($row['submission_hash']??null) || !preg_match('/^[a-f0-9]{64}$/D',$row['submission_hash'])) throw new RuntimeException('Ongeldige afdruk voor kunstenaarsformulier.');
    }
    $missing=array_diff(SNAP_INSERT[$table],array_keys($row));
    if(array_diff($missing,SNAP_OPTIONAL_COLUMNS[$table]??[]))throw new RuntimeException('Ongeldige kolommen bij '.$table);
    if (isset($row['public_position']) && (!is_int($row['public_position']) && !is_string($row['public_position'])
        || filter_var($row['public_position'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>4294967295]])===false)) {
     throw new RuntimeException('Ongeldige publiekspositie in snapshot.');
    }
    if (isset($row['market_position']) && (filter_var($row['market_position'],FILTER_VALIDATE_INT,
        ['options'=>['min_range'=>1,'max_range'=>4294967295]])===false || ($row['sale_location']??'')!=='markt'
        || (($row['status']??'')!=='sold' && (($row['status']??'')!=='published' || !empty($row['auction_only']))))) {
     throw new RuntimeException('Ongeldige marktpositie in snapshot.');
    }
    if($table==='lot_sellers' && (!is_string($row['internal_comment']) || mb_strlen($row['internal_comment'],'UTF-8')>1000)) {
     throw new RuntimeException('Ongeldige privéopmerking in snapshot.');
    }
    if($table==='artist_status_audit') {
     $statuses=[0,1,2,3,'0','1','2','3'];
     if(!in_array($row['previous_status'],$statuses,true)||!in_array($row['new_status'],$statuses,true)
       ||(int)$row['previous_status']===(int)$row['new_status']) {
      throw new RuntimeException('Ongeldige statuswijziging van kunstenaar in snapshot.');
     }
    }
    if($table==='lots' && !in_array($row['seller_percentage'],[0,30,60,'0','30','60'],true)) {
     throw new RuntimeException('Ongeldig verkoperspercentage in snapshot.');
    }
   }
  }
  return [$database,$hashes,$size];
 }finally{$zip->close();}
}
function snap_verified(string $name): array {
 return snap_verified_file(snap_path($name));
}
/**
 * Move the complete prior photo tree atomically to the existing private
 * recovery-evidence location while the restore journal still blocks PHP.
 * Never recursively delete old photos before the journal has been cleared.
 */
function snap_preserve_previous_photos(string $old, array $journal): string {
 $runId=$journal['run_id']??null;
 $oldName=$journal['old_uploads']??null;
 if(!is_string($runId)||!preg_match('/^[a-f0-9]{32}$/D',$runId)
    ||!is_string($oldName)||!preg_match('/^\.uploads-before-restore-[a-f0-9]{16}$/D',$oldName)
    ||basename($old)!==$oldName||dirname($old)!==dirname(snap_uploads()))
   throw new RuntimeException('Ongeldige fotomap voor herstelbewijs.');
 $active=restore_journal_read();
 if($active['run_id']!==$runId||$active['phase']!=='database_committed')
   throw new RuntimeException('Databasecommit niet bevestigd in hersteljournal.');
 $private=restore_journal_dir();
 $preserved=$private.'/.restore-preserved-old-'.$runId;
 if(is_link($private)||!is_dir($private)||is_link($old)||!is_dir($old)
    ||file_exists($preserved)||is_link($preserved))
   throw new RuntimeException('Oude foto-evidence is onveilig of reeds aanwezig.');
 $oldStat=stat($old);$privateStat=stat($private);
 if($oldStat===false||$privateStat===false||$oldStat['dev']!==$privateStat['dev'])
   throw new RuntimeException('Oude foto-evidence kan niet atomair worden verplaatst.');
 if(!rename($old,$preserved))throw new RuntimeException('Kon vorige fotomap niet veilig bewaren.');
 return $preserved;
}
function snap_check_artist_refusals(PDO $pdo,array $tables): void {
  // Refused profiles may be retained, but a restore must never reactivate them.
  $archivedRefusals=array_column($tables['artist_submission_refusals'],null,'submission_hash');
  $refused=$pdo->prepare('SELECT 1 FROM artist_submission_refusals WHERE submission_hash=?');
  $refusedArtists=[];
  foreach ($tables['lot_sellers'] as $seller) {
   if ((int)($seller['artist_published']??0)===3) {
    if ($seller['seller_type']!=='kunstenaar'
        || (!empty($seller['submission_hash']) && !isset($archivedRefusals[$seller['submission_hash']]))) {
     throw new RuntimeException('Onvolledige weigering in snapshot.');
    }
    $refusedArtists[$seller['id']]=true;
    continue;
   }
   if (empty($seller['submission_hash'])) continue;
   $refused->execute([$seller['submission_hash']]);
   if ($refused->fetchColumn() || isset($archivedRefusals[$seller['submission_hash']])) throw new RuntimeException('Dit snapshot bevat een geweigerde aanvraag. Kies een recenter herstelpunt.');
  }
  foreach ($tables['lots']??[] as $lot) {
   if (isset($refusedArtists[$lot['seller_id']??0])) throw new RuntimeException('Een kavel in het snapshot is gekoppeld aan een geweigerde kunstenaar.');
  }
}

function snap_restore(PDO $pdo,string $name): void {
 snap_init();$lock=snap_lock();$stage=null;$old=null;$catalogLocked=false;
 $journal=null;$oldSaved=false;$newActive=false;$hadUploads=false;$preservedOld=null;
 $dbCommitted=false;$commitAttempted=false;$settingsCacheLock=null;
 try{
  restore_journal_require_clear();
  catalog_data_lock($pdo);$catalogLocked=true;
  [$database,$hashes,$size]=snap_verified($name);
  if(($database['format']??null)!==SNAP_FORMAT)throw new RuntimeException('Oude snapshots worden na deze snapshotwijziging niet ondersteund.');
  snap_check_artist_refusals($pdo,$database['tables']);
  if (!$pdo->query("SHOW TABLES LIKE 'marketplace_sale_events'")->fetchColumn()) {
   throw new RuntimeException('Databasemigratie voor Marktplaats ontbreekt.');
  }
  $oldArtistPhotos=$pdo->query('SELECT path FROM seller_images')->fetchAll(PDO::FETCH_COLUMN);
  $stage=dirname(snap_uploads()).'/.restore-'.bin2hex(random_bytes(8));
  if(!mkdir($stage,0700))throw new RuntimeException('Kan tijdelijke fotomap niet maken.');
  $zip=new ZipArchive();if($zip->open(snap_path($name))!==true)throw new RuntimeException('Kan snapshot niet openen.');
  try{
   // Add immutable private files before changing DB references. A failed
   // restore can leave unreferenced files, while either DB version stays readable.
   foreach($database['tables']['seller_images'] as $image){
    $entry=snap_artist_photo_entry($image['path']);
    if($entry===null)continue;
    $bytes=$zip->getFromName($entry, ARTIST_PRIVATE_PHOTO_MAX_BYTES + 1);
    if(!is_string($bytes)||!hash_equals($hashes[$entry],hash('sha256',$bytes)))
     throw new RuntimeException('Private foto checksum ongeldig.');
    artist_private_photo_write($image['path'],$bytes);
   }
   foreach($hashes as $entry=>$hash){if(!str_starts_with($entry,'uploads/'))continue;
    $dest=$stage.'/'.substr($entry,strlen('uploads/'));$folder=dirname($dest);if(!is_dir($folder)&&!mkdir($folder,0700,true))throw new RuntimeException('Kan map niet maken.');
    $src=$zip->getStream($entry);$out=fopen($dest,'wb');if(!$src||!$out)throw new RuntimeException('Kon foto niet terugzetten.');
    $ctx=hash_init('sha256');while(!feof($src)){$part=fread($src,1024*1024);if($part===false)throw new RuntimeException('Leesfout in ZIP.');hash_update($ctx,$part);if(fwrite($out,$part)!==strlen($part))throw new RuntimeException('Schrijffout bij foto.');}fclose($out);fclose($src);
    if(!hash_equals($hash,hash_final($ctx)))throw new RuntimeException('Foto checksum ongeldig.');
   }}finally{$zip->close();}
  // Keep staging private until verification, then make the directory
  // hierarchy traversable for the HTTP server before activation.
  $directories=[$stage];
  $walk=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);
  foreach($walk as $item)if($item->isDir()&&!$item->isLink())$directories[]=$item->getPathname();
  foreach($directories as $directory){
   if(!chmod($directory,0755))throw new RuntimeException('Kan leesrechten voor herstelde fotomap niet instellen.');
  }
  $uploads=snap_uploads();$hadUploads=is_dir($uploads);
  if(is_link($uploads))throw new RuntimeException('De actieve fotomap mag geen symlink zijn.');
  // Validate same-filesystem atomic preservation before modifying live photos.
  if($hadUploads){
   $uploadsStat=stat($uploads);$privateStat=stat(restore_journal_dir());
   if(is_link(restore_journal_dir())||$uploadsStat===false||$privateStat===false
      ||$uploadsStat['dev']!==$privateStat['dev'])
    throw new RuntimeException('Vereiste private foto-evidence ligt niet op hetzelfde bestandssysteem.');
  }
  $old=dirname($uploads).'/.uploads-before-restore-'.bin2hex(random_bytes(8));
  if($hadUploads){
    // The restored tree must retain existing webserver protections.
    if(is_file($uploads.'/.htaccess')&&!copy($uploads.'/.htaccess',$stage.'/.htaccess'))
      throw new RuntimeException('Kan foto-beveiligingsregel niet kopiëren.');
  }else{
    if(file_put_contents($stage.'/.htaccess',"Options -Indexes\n<FilesMatch \"(?i)\\.(?:php[0-9]*|phtml|phar|cgi|pl|sh|shtml|htaccess|sql|ini|env|log)$\">\nRequire all denied\n</FilesMatch>\n")===false)
      throw new RuntimeException('Kan foto-beveiligingsregel niet aanmaken.');
  }

  // Journal is atomically published BEFORE either photo-directory rename.
  // On SIGKILL it survives; bootstrap fails closed on subsequent PHP GETs.
  $settingsCacheLock=settings_cache_begin_change();
  $journal=restore_journal_begin($name,$old,$stage,$hadUploads);
  if($hadUploads){
    if(!rename($uploads,$old))throw new RuntimeException('Kan huidige foto’s niet tijdelijk bewaren.');
    $oldSaved=true;
    restore_journal_phase($journal,'old_saved');
  }
  if(!rename($stage,$uploads))throw new RuntimeException('Kan nieuwe fotomap niet activeren.');$stage=null;
  $newActive=true;
  restore_journal_phase($journal,'photos_active');
  try{
   $pdo->beginTransaction();
   // Preserve live authentication state. Accounts, login history, invitations
   // and password resets are deliberately excluded from snapshot and restore.
   $buddyAccounts=$pdo->query('SELECT id,is_active FROM admins ORDER BY id FOR SHARE')->fetchAll(PDO::FETCH_KEY_PAIR);
   // The seller foreign key deletes artist status history alongside each seller.
   // Delete other catalog children before parents; restore categories before lots.
   foreach(['marketplace_sale_events','lot_images','seller_images','lots','lot_sellers','lot_categories','settings'] as $table)
     $pdo->exec('DELETE FROM '.$table);
   foreach(SNAP_TABLES as $table){
    $columns=SNAP_INSERT[$table];
    foreach(SNAP_OPTIONAL_COLUMNS[$table]??[] as $optional) {
     if(!$pdo->query("SHOW COLUMNS FROM `".$table."` LIKE '".$optional."'")->fetch()) {
      if (in_array($table,['lots','lot_sellers'],true)
          && array_filter($database['tables'][$table],static fn(array $row): bool => isset($row[$optional]))) {
       $feature=match ($optional) { 'market_position'=>'marktvolgorde', 'published_at'=>'publicatiedatum', 'buddy_admin_id'=>'buddytoewijzing', default=>'publieksvolgorde' };
       throw new RuntimeException('Databasemigratie voor '.$feature.' ontbreekt. Dit snapshot kan niet worden hersteld.');
      }
      $columns=array_values(array_filter($columns,fn($column)=>$column!==$optional));
     }
    }
    $cols=implode(',',$columns);$marks=implode(',',array_fill(0,count($columns),'?'));
    $insert=$table==='artist_submission_refusals'?'INSERT IGNORE INTO ':'INSERT INTO ';
    $stmt=$pdo->prepare($insert.$table.' ('.$cols.') VALUES ('.$marks.')');
    foreach($database['tables'][$table] as $row) {
     if ($table==='settings') {
      $row += ['submission_deadline'=>'2027-06-15','show_artist_invitation_tile'=>1,'show_lot_invitation_tile'=>1];
     }
     if (in_array('buddy_admin_id',$columns,true)) {
      // Old snapshots may use the active maker. Stale account references stay unassigned.
      $maker=(int)($row['created_by_admin_id']??0);
      $buddy=array_key_exists('buddy_admin_id',$row) ? $row['buddy_admin_id'] : (($buddyAccounts[$maker]??0) ? $maker : null);
      $row['buddy_admin_id']=empty($row['seller_id']) && isset($buddyAccounts[(int)$buddy]) ? (int)$buddy : null;
     }
     $stmt->execute(array_map(fn($col)=>$row[$col] ?? ($table==='settings' && in_array($col,['is_site_online','show_artists_overview','show_artist_recruitment','show_artwork_recruitment'],true) ? 1 : ($table==='settings' && in_array($col,['catalog_split_active','show_report_issue_link','show_good_causes'],true) ? 0 : null)), $columns));
    }
   }
   // Keep permanent lot-number reservations monotonic across snapshot restores.
   // A restore may reintroduce lots deleted after the snapshot was taken.
   // Never clear the registry here: only the administrator's explicit full reset can.
   $pdo->exec('INSERT IGNORE INTO issued_lot_numbers (lot_number) SELECT lot_number FROM lots');
   catalog_popularity_clear($pdo);
   // If commit throws, the outcome can be ambiguous. Keep maintenance on.
   $commitAttempted=true;
   if(!$pdo->commit())throw new RuntimeException('Databasecommit kon niet worden bevestigd.');
   $dbCommitted=true;
  }catch(Throwable $e){
    if($pdo->inTransaction())$pdo->rollBack();
    throw $e;
  }
  restore_journal_phase($journal,'database_committed');
  if($oldSaved){$preservedOld=snap_preserve_previous_photos($old,$journal);$oldSaved=false;}
  // This clears maintenance only after the complete old tree was atomically
  // preserved in private; no recursive deletion is allowed before this point.
  restore_journal_finish();$journal=null;
  try {
   foreach($oldArtistPhotos as $path)artist_private_photo_delete($pdo,$path);
  } catch(Throwable $cleanupError) {
   error_log('[41Lokeren restore] Private kunstenaarsfoto-opruiming onvolledig.');
  }
  if($preservedOld!==null){
   try{snap_remove_tree($preservedOld);}
   catch(Throwable $cleanupError){
    // The restored live DB/photos are already consistent and maintenance
    // cleared; leave remaining private evidence for operator review.
    error_log('[41Lokeren restore] Private old-photo cleanup incomplete; review required.');
   }
  }
 }catch(Throwable $e){
  // Roll back only when SQL commit was definitely NOT attempted. If commit
  // outcome is unknown, do not guess between old and new data; fail closed.
  if($pdo->inTransaction())$pdo->rollBack();
  if($journal!==null&&!$dbCommitted&&!$commitAttempted){
    try{
      if($newActive){
        snap_remove_tree(snap_uploads());$newActive=false;
      }
      if($oldSaved){
        if(!rename($old,snap_uploads()))throw new RuntimeException('Oude fotomap kon niet veilig worden teruggezet.');
        $oldSaved=false;
      }
      restore_journal_finish();$journal=null;
    }catch(Throwable $rollbackError){
      error_log('[41Lokeren restore] Manual recovery required: '.$rollbackError->getMessage());
      // Leave the journal in place, and preserve remaining recovery assets.
    }
  }
  throw $e;
 }finally{
  // A pending journal is evidence needed for manual recovery. Never delete
  // staging or old photos until a verified safe state has been restored.
  if($journal===null&&$stage&&is_dir($stage))snap_remove_tree($stage);
  settings_cache_end_change($settingsCacheLock);
  try{if($catalogLocked)catalog_data_unlock($pdo);}
  finally{flock($lock,LOCK_UN);fclose($lock);}
 }
}

function snap_remove_tree(string $dir): void {
 // A symlink at the root would make RecursiveDirectoryIterator traverse an
 // unrelated directory. Refuse before examining or deleting its children.
 if(is_link($dir))throw new RuntimeException('Symlink als fotomap is niet toegestaan.');
 if(!is_dir($dir))return;
 $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($it as $f){if($f->isDir()&&!$f->isLink())rmdir($f->getPathname());else unlink($f->getPathname());}rmdir($dir);
}

/** Hosting quota estimation, including all files reachable from the account root.
 * disk_free_space() on shared hosting may reflect shared volume, not the account quota.
 */
function snap_storage_stats(int $quotaBytes=1073741824): array {
 $root=dirname(__DIR__); $parts=['catalogus-public'=>0,'private'=>0,'www'=>0,'other'=>0];
 $count=0; $seen=[]; $warnings=[];
 try {
  $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::LEAVES_ONLY);
  foreach($it as $file){
   if($file->isLink()||!$file->isFile())continue;
   $path=$file->getPathname();
   $relative=substr($path,strlen($root)+1);
   $top=explode(DIRECTORY_SEPARATOR,$relative,2)[0];
   $section=isset($parts[$top])&&$top!=='other'?$top:'other';
   $size=$file->getSize(); if($size===false)continue;
   $parts[$section]+=(int)$size; $count++;
   if($count>80000){$warnings[]='Te veel bestanden om volledig te tellen; de schatting kan te laag zijn.';break;}
  }
 }catch(Throwable $e){$warnings[]='Niet alle bestanden konden gelezen worden. De schatting kan te laag zijn.';error_log('[41Lokeren storage] '.$e->getMessage());}
 $total=array_sum($parts);
 $backupBytes=0;foreach(snap_listing() as $item)$backupBytes+=(int)$item['size'];
 $uploadsBytes=0;foreach(snap_assets() as $path){$v=@filesize($path);if($v!==false)$uploadsBytes+=(int)$v;}
 $percent=$quotaBytes>0?($total/$quotaBytes*100):0;
 return ['quota'=>$quotaBytes,'total'=>$total,'free'=>max(0,$quotaBytes-$total),'percent'=>$percent,
  'parts'=>$parts,'snapshots'=>$backupBytes,'uploads'=>$uploadsBytes,'warnings'=>$warnings,'files'=>$count];
}
/** Shared disk-space guard: false means unknown and the estimated quota still applies. */
function snap_has_physical_capacity(int|float|false $diskFree,int $photoBytes): bool {
 if($photoBytes<0)return false;
 if($diskFree===false)return true;
 return $diskFree >= $photoBytes+20*1024*1024;
}
/** Consistent UI warning classification; no disk writes. */
function snap_storage_level(float $percent): string {
 if($percent>=90.0)return 'critical';
 if($percent>=80.0)return 'warning';
 return 'ok';
}
/** Estimated capacity preflight; fail closed when the file scan is incomplete. */
function snap_has_estimated_capacity(array $storage,int $photoBytes,int $databaseBytes): bool {
 if($photoBytes<0||$databaseBytes<0)return false;
 if(!empty($storage['warnings']))return false;
 $free=$storage['free']??null;
 if(!is_int($free)||$free<0)return false;
 return $free >= $photoBytes+$databaseBytes+20*1024*1024;
}

function snap_human_size(int|float $bytes): string {
 if($bytes>=1073741824)return number_format($bytes/1073741824,2,',','.').' GB';
 if($bytes>=1048576)return number_format($bytes/1048576,1,',','.').' MB';
 return number_format($bytes/1024,1,',','.').' KB';
}
