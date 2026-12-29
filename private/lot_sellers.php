<?php
declare(strict_types=1);
require_once __DIR__ . '/lot_bank.php';
require_once __DIR__ . '/catalog_buddies.php';
require_once __DIR__ . '/lot_artist.php';
require_once __DIR__ . '/seller_mobile.php';
require_once __DIR__ . '/seller_audit.php';
require_once __DIR__ . '/photo_delete_safety.php';
require_once __DIR__ . '/artist_photo_storage.php';
require_once __DIR__ . '/public_catalog_order.php';

const ARTIST_REFUSED = 3;
const ARTIST_UNPUBLISH_CONFIRMATION = 'Wil je de publicatie intrekken? Deze kunstenaar is dan niet meer zichtbaar in het publieke kunstenaarsoverzicht.';
const ARTIST_STATUS_LABELS = [0=>'Niet gepubliceerd',1=>'Gepubliceerd',2=>'Nieuw',ARTIST_REFUSED=>'Geweigerd'];

/** Seller records contain personal and banking information: never use on public pages. */
function seller_can_manage(string $role): bool { return in_array($role,['administrator','veilingmeester','assistant'],true); }
/** Artist publication is distinct from ordinary seller editing and is never an assistant right. */
function seller_can_publish_artist(string $role): bool {
  return in_array($role,['administrator','veilingmeester'],true);
}
/** Only a stored, safe, physically available artist portrait permits publication. */
function seller_artist_has_portrait_path(string $path): bool {
  if (artist_submission_photo_path($path)) {
    return artist_private_photo_bytes($path) !== null;
  }
  return preg_match('~^uploads/[0-9]{4}/[0-9]{2}/[a-f0-9]{32}\\.(?:webp|jpg|png)$~D',$path)===1
    && is_file(dirname(__DIR__).'/catalogus-public/'.$path);
}

/**
 * Publication-readiness indicator for an artist, independent of live publication status.
 * A missing stored portrait always takes precedence over profile completeness.
 * Values are kept stable for the artist-list filter and for regression tests.
 */
function seller_artist_publication_readiness(array $seller,bool $hasPortrait,bool $hasWork): string {
  if (!$hasPortrait) return 'no_portrait';
  if (trim((string)($seller['artist_slogan']??''))==='' || trim((string)($seller['artist_intro']??''))==='') return 'missing_text';
  return $hasWork ? 'complete' : 'texts_ready';
}

/** Caller validates CSRF and acquires the catalog lock; only an artist may be published. */
function seller_set_artist_publication(PDO $pdo,int $sellerId,int $status,string $role,int $actorId,bool $reactivate=false): void {
  if ($sellerId<1 || $actorId<1 || !in_array($status,[0,1,2],true) || ($reactivate && $status!==2) || !seller_can_publish_artist($role)) {
    throw new InvalidArgumentException('Geen rechten om kunstenaars te publiceren.');
  }
  $pdo->beginTransaction();
  try {
    $st=$pdo->prepare('SELECT seller_type,artist_published,submission_hash,buddy_admin_id FROM lot_sellers WHERE id=? FOR UPDATE');
    $st->execute([$sellerId]);
    $seller=$st->fetch(PDO::FETCH_ASSOC);
    if (!$seller || $seller['seller_type']!=='kunstenaar') throw new InvalidArgumentException('Kunstenaar niet gevonden.');
    $publicationChanged=seller_apply_artist_publication($pdo,$sellerId,$seller,$status,$actorId,$reactivate);
    $pdo->commit();
  } catch(Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $ex;
  }
  if ($publicationChanged && $status===1) {
    seller_send_pending_artist_publication_mail($pdo);
  }
}

/** Apply publication changes inside the caller's transaction, using the locked artist row. */
function seller_apply_artist_publication(PDO $pdo,int $sellerId,array $seller,int $status,int $actorId,bool $reactivate=false): bool {
  $isRefused=(int)$seller['artist_published']===ARTIST_REFUSED;
  if ($reactivate && !$isRefused) throw new InvalidArgumentException('Deze kunstenaar is niet geweigerd.');
  if (!$reactivate && $isRefused) throw new InvalidArgumentException('Deze kunstenaar is al geweigerd.');
  if ($status===2 && (int)$seller['artist_published']!==2 && seller_has_lots($pdo,$sellerId)) {
    throw new InvalidArgumentException('Ontkoppel eerst alle kavels om deze kunstenaar op Nieuw te zetten.');
  }
  if ($reactivate && !empty($seller['submission_hash'])) {
    $pdo->prepare('DELETE FROM artist_submission_refusals WHERE submission_hash=?')->execute([$seller['submission_hash']]);
  }
  if ($status===1) {
    $portraitQuery=$pdo->prepare("SELECT path FROM seller_images WHERE seller_id=? AND image_kind='portrait' AND slot=1");
    $portraitQuery->execute([$sellerId]);
    $portrait=$portraitQuery->fetchColumn();
    if (!is_string($portrait) || !seller_artist_has_portrait_path($portrait)) {
      throw new InvalidArgumentException('Publiceren kan alleen met een opgeslagen portretfoto van de kunstenaar.');
    }
    buddy_require_active($pdo,$seller['buddy_admin_id']);
  }
  if ((int)$seller['artist_published']===$status) return false;
  $name=seller_actor_name($pdo,$actorId);
  $update=$pdo->prepare('UPDATE lot_sellers SET artist_published=?,updated_by_admin_id=?,updated_by_name=?,updated_at=UTC_TIMESTAMP() WHERE id=?');
  $update->execute([$status,$actorId,$name,$sellerId]);
  seller_record_artist_status_change($pdo,$sellerId,(int)$seller['artist_published'],$status,$name);
  if ($status===1) {
    public_catalog_prepend($pdo, true, $sellerId);
    $pdo->prepare('INSERT INTO artist_publication_mail_queue (seller_id) VALUES (?)')->execute([$sellerId]);
  } else {
    $pdo->prepare('DELETE FROM artist_publication_mail_queue WHERE seller_id=?')->execute([$sellerId]);
  }
  return true;
}

function seller_artist_publication_mail_enabled(PDO $pdo): bool {
  $enabled=$pdo->query('SELECT enabled FROM artist_publication_mail_settings WHERE id=1')->fetchColumn();
  return $enabled===false || (int)$enabled===1;
}

/** Apply the explicit notification choice while saving the directory settings. */
function seller_apply_artist_overview_mail_choice(PDO $pdo, bool $send): void {
  if (!$send) {
    $pdo->exec('DELETE FROM artist_publication_mail_queue WHERE is_profile_update=0');
    return;
  }

  $published="SELECT s.id FROM lot_sellers s
    WHERE s.seller_type='kunstenaar' AND s.artist_published=1
      AND TRIM(s.artist_name)<>'' AND TRIM(s.email)<>''";
  // One notification per artist. The publication message links to the latest profile.
  $pdo->exec("UPDATE artist_publication_mail_queue SET is_profile_update=0
    WHERE is_profile_update=1 AND seller_id IN ($published)");
  $pdo->exec("INSERT INTO artist_publication_mail_queue (seller_id)
    $published AND NOT EXISTS (SELECT 1 FROM artist_publication_mail_queue q WHERE q.seller_id=s.id)");
}

/** Queue a profile change inside its transaction, under the catalogue lock. */
function seller_queue_artist_profile_update(PDO $pdo, int $sellerId): void {
  // A pending publication takes precedence. Any pending mail links to the latest profile.
  $approve=$pdo->prepare("UPDATE artist_publication_mail_queue SET profile_update_approved=1
    WHERE seller_id=? AND is_profile_update=1 AND profile_update_approved=0
      AND seller_id IN (SELECT id FROM lot_sellers WHERE seller_type='kunstenaar' AND artist_published=1)");
  $approve->execute([$sellerId]);
  $stmt=$pdo->prepare("INSERT INTO artist_publication_mail_queue (seller_id,is_profile_update,profile_update_approved)
    SELECT s.id,1,1 FROM lot_sellers s
    WHERE s.id=? AND s.seller_type='kunstenaar' AND s.artist_published=1
      AND NOT EXISTS (SELECT 1 FROM artist_publication_mail_queue q WHERE q.seller_id=s.id)");
  $stmt->execute([$sellerId]);
}

/** Called after saving public settings or committing artist changes, under the catalogue lock. */
function seller_send_pending_artist_publication_mail(PDO $pdo, ?callable $send=null, ?int $onlySellerId=null): void {
  try {
    $settings=$pdo->query('SELECT is_site_online,show_artists_overview FROM settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    if ((int)($settings['is_site_online']??0)!==1 || (int)($settings['show_artists_overview']??0)!==1) return;
    if (!seller_artist_publication_mail_enabled($pdo)) return;
    if ($send===null && (getenv('LOCAL_PREVIEW_ISOLATED')==='1'
        || getenv('GITHUB_ACTIONS')==='true'
        || in_array(cfg('setup_key'),['local-preview-only-nonproduction','ci-test-only-nonproduction'],true))) return;

    $pending=$pdo->prepare("SELECT q.id AS queue_id,s.id,s.artist_name,s.email,q.is_profile_update FROM artist_publication_mail_queue q
      JOIN lot_sellers s ON s.id=q.seller_id
      WHERE s.seller_type='kunstenaar' AND s.artist_published=1 AND TRIM(s.artist_name)<>''
        AND (q.is_profile_update=0 OR q.profile_update_approved=1)
        AND (? IS NULL OR s.id=?)");
    $pending->execute([$onlySellerId,$onlySellerId]);
    $remove=$pdo->prepare('DELETE FROM artist_publication_mail_queue WHERE id=?');
    foreach ($pending->fetchAll(PDO::FETCH_ASSOC) as $artist) {
      $pdo->beginTransaction();
      $remove->execute([$artist['queue_id']]);
      if ($remove->rowCount()!==1 || !seller_send_artist_publication_mail(
        (int)$artist['id'],(string)$artist['artist_name'],(string)$artist['email'],$send,(int)$artist['is_profile_update']===1
      )) {
        $pdo->rollBack();
        continue;
      }
      seller_record_artist_mail($pdo,(string)$artist['artist_name'],(int)$artist['is_profile_update']===1 ? 'profile_update' : 'publication');
      $pdo->commit();
    }
  } catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Artist publication notification queue failed.');
  }
}

/** Keep the latest ten accepted messages across all artist mail types. */
function seller_record_artist_mail(PDO $pdo, string $artistName, string $kind): void {
  $record=$pdo->prepare('INSERT INTO artist_publication_mail_history (artist_name,is_profile_update,sent_at,mail_kind) VALUES (?,?,?,?)');
  $record->execute([$artistName,(int)($kind==='profile_update'),gmdate('Y-m-d H:i:s'),$kind]);
  $oldestKept=$pdo->query('SELECT id FROM artist_publication_mail_history ORDER BY id DESC LIMIT 1 OFFSET 9')->fetchColumn();
  if ($oldestKept!==false) {
    $pdo->prepare('DELETE FROM artist_publication_mail_history WHERE id<?')->execute([$oldestKept]);
  }
}

/** Send only after the change commits. Mail failure leaves the saved change intact. */
/** Artist notifications only. The optional SMTP configuration is private. */
function artist_deliver_mail(string $email, string $subject, string $body, array $headers): bool {
  $smtp = cfg('artist_smtp');
  if ($smtp === null) return mail($email, $subject, $body, $headers);
  if (!is_array($smtp)) return false;
  return artist_smtp_deliver($smtp, $email, $subject, $body, $headers);
}

function artist_smtp_deliver(array $smtp, string $email, string $subject, string $body, array $headers): bool {
  $sender = match ($headers['From'] ?? '') {
    '41 Lokeren <noreply@41lokeren.be>', 'noreply@41lokeren.be' => 'noreply@41lokeren.be',
    '41 Lokeren <veiling@41lokeren.be>', 'veiling@41lokeren.be' => 'veiling@41lokeren.be',
    default => null,
  };
  if ($sender === null || !filter_var($email, FILTER_VALIDATE_EMAIL)
      || preg_match('/[\x00-\x1f\x7f]/', $email . $subject)) return false;

  $host = $smtp['host'] ?? null;
  $port = $smtp['port'] ?? 465;
  $password = $smtp['passwords'][$sender] ?? null;
  if (!is_string($host) || !preg_match('/\A[a-z0-9.-]+\z/D', $host)
      || !is_int($port) || $port < 1 || $port > 65535
      || !is_string($password) || $password === '' || !function_exists('curl_init')) return false;

  $message = implode("\r\n", [
    'Date: '.gmdate(DATE_RFC2822),
    'Message-ID: <'.bin2hex(random_bytes(16)).'@41lokeren.be>',
    'From: 41 Lokeren <'.$sender.'>',
    'To: <'.$email.'>',
    'Subject: '.mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n", 9),
    'Reply-To: veiling@41lokeren.be',
    'Auto-Submitted: auto-generated',
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: base64',
    '',
    chunk_split(base64_encode(str_replace(["\r\n", "\r", "\n"], ["\n", "\n", "\r\n"], $body))),
  ]);

  $offset = 0;
  $curl = curl_init('smtps://'.$host.':'.$port);
  if ($curl === false) return false;
  if (!curl_setopt_array($curl, [
    CURLOPT_USERNAME => $sender,
    CURLOPT_PASSWORD => $password,
    CURLOPT_MAIL_FROM => '<'.$sender.'>',
    CURLOPT_MAIL_RCPT => ['<'.$email.'>'],
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_PROXY => '',
    CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_UPLOAD => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_READFUNCTION => static function ($handle, $stream, int $length) use ($message, &$offset): string {
      $chunk = substr($message, $offset, $length);
      $offset += strlen($chunk);
      return $chunk;
    },
  ])) return false;
  return curl_exec($curl) !== false;
}

function seller_send_artist_publication_mail(int $sellerId, string $artistName, string $email, ?callable $send=null, bool $isProfileUpdate=false): bool {
  if ($send===null && (getenv('LOCAL_PREVIEW_ISOLATED')==='1'
      || getenv('GITHUB_ACTIONS')==='true'
      || in_array(cfg('setup_key'),['local-preview-only-nonproduction','ci-test-only-nonproduction'],true))) return false;
  $email=trim($email);
  if (!filter_var($email,FILTER_VALIDATE_EMAIL)) return false;

  $link='https://41lokeren.be/kunstenaar.php?id='.$sellerId;
  $greeting=trim($artistName)==='' ? 'Dag,' : 'Dag '.trim($artistName).',';
  $message=$greeting."\n\n"
    ."Je kunstenaarspagina staat online op de website van de kunstveiling van 41 Lokeren. Bekijk je persoonlijke pagina hier:\n"
    .$link."\n\n"
    ."Deel je pagina met je vrienden, familie en volgers. Laat hen jouw werk ontdekken en nodig hen uit op onze kunstveiling voor het goede doel. Klik op ‘Deel deze kunstenaar’ op je pagina om de link meteen door te sturen of op je sociale media te plaatsen.\n\n"
    ."Wil je iets laten aanpassen aan je pagina? Neem contact op met je buddy of mail naar veiling@41lokeren.be. We brengen het zo snel mogelijk in orde.\n\n"
    ."Bedankt dat je meedoet!\n\n"
    ."Hartelijke groeten,\nHet veilingteam van 41 Lokeren\n";
  $subject='Je kunstenaarspagina staat online';
  if ($isProfileUpdate) {
    $subject='Je kunstenaarspagina is bijgewerkt';
    $message=$greeting."\n\n"
      ."We hebben je kunstenaarspagina op de website van de kunstveiling van 41 Lokeren bijgewerkt. Bekijk je pagina even en controleer of alles klopt:\n"
      .$link."\n\n"
      ."Heb je opmerkingen of wil je nog iets laten aanpassen? Neem contact op met je buddy of mail naar veiling@41lokeren.be. We brengen het zo snel mogelijk in orde.\n\n"
      ."Hartelijke groeten,\nHet veilingteam van 41 Lokeren\n";
  }
  $headers=[
    'From'=>'41 Lokeren <noreply@41lokeren.be>',
    'Reply-To'=>'veiling@41lokeren.be',
    'Content-Type'=>'text/plain; charset=UTF-8',
    'Auto-Submitted'=>'auto-generated',
  ];
  $send??='artist_deliver_mail';
  try {
    if ($send($email,$subject,$message,$headers)) return true;
  } catch (Throwable $ex) {
    // Do not expose addresses, content or transport details.
  }
  error_log('Artist publication notification failed.');
  return false;
}

function seller_can_edit(string $role,int $actorId,array $seller): bool {
  if (!seller_can_manage($role) || $actorId<=0) return false;
  if (buddy_can_assign($role)) return true;
  if ((int)($seller['buddy_admin_id']??0)===$actorId) return true;
  return seller_can_delete_as_owner($role,$actorId,$seller);
}

function seller_can_delete_as_owner(string $role,int $actorId,array $seller): bool {
  if (!seller_can_manage($role) || $actorId<=0) return false;
  if (buddy_can_assign($role)) return true;
  return (int)($seller['created_by_admin_id']??0)===$actorId
    && !(($seller['seller_type']??'')==='kunstenaar' && (int)($seller['artist_published']??0)===1);
}

function seller_can_edit_artist_fields(string $role,array $seller): bool {
  return buddy_can_assign($role) || (int)($seller['artist_published']??0)!==1;
}

function seller_require_edit(PDO $pdo,int $sellerId,string $role,int $actorId,?string $type=null): array {
  $label=$type==='kunstenaar'?'kunstenaar':'verkoper';
  if ($sellerId<1) throw new InvalidArgumentException(ucfirst($label).' niet gevonden.');
  $st=$pdo->prepare('SELECT * FROM lot_sellers WHERE id=?');
  $st->execute([$sellerId]);
  $seller=$st->fetch(PDO::FETCH_ASSOC);
  if (!$seller || ($type!==null && $seller['seller_type']!==$type)) { http_response_code(404); exit(ucfirst($label).' niet gevonden.'); }
  if (!seller_can_edit($role,$actorId,$seller)) {
    http_response_code(403);
    exit('Geen bewerkingsrechten voor deze '.$label.'.');
  }
  return $seller;
}

function seller_audit_time(?string $utc): string {
  if ($utc===null || $utc==='') return 'Niet geregistreerd';
  $when=new DateTimeImmutable($utc,new DateTimeZone('UTC'));
  return $when->setTimezone(new DateTimeZone('Europe/Brussels'))->format('d/m/Y H:i');
}


const SELLER_COMMENT_LIMIT = 1000;

function seller_clean(mixed $input): array {
  if (!is_array($input)) throw new InvalidArgumentException('Ongeldige verkopersgegevens.');
  $types = ['kunstenaar','particulier'];
  $type = $input['seller_type'] ?? '';
  if (!is_string($type) || !in_array($type, $types, true)) throw new InvalidArgumentException('Kies kunstenaar of particulier.');
  $limits = ['name'=>150,'email'=>254,'mobile_number'=>30,'internal_comment'=>SELLER_COMMENT_LIMIT,'bank_account_name'=>100,'bank_account_iban'=>42,'artist_name'=>50,'artist_url'=>2048,'artist_instagram_url'=>2048,'artist_intro'=>500,'artist_slogan'=>250];
  $fields = [];
  foreach ($limits as $key=>$limit) {
    $value=$input[$key] ?? '';
    if (!is_string($value)) throw new InvalidArgumentException('Ongeldige invoer.');
    $multiline=$key==='artist_intro' || $key==='internal_comment';
    if ($multiline) $value=str_replace(["\r\n","\r"],"\n",$value);
    $value=trim($value);
    $controlPattern=$multiline ? '/[\x00-\x09\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u';
    if (mb_strlen($value,'UTF-8')>$limit || preg_match($controlPattern,$value)!==0) {
      throw new InvalidArgumentException('Ongeldige of te lange invoer voor '.str_replace('_',' ',$key).'.');
    }
    $fields[$key]=$value;
  }
  $requiredLabels = ['name'=>'Naam','email'=>'E-mail'];
  foreach ($requiredLabels as $key=>$label) {
    if ($fields[$key]==='') throw new InvalidArgumentException($label.' is verplicht.');
  }
  if (filter_var($fields['email'],FILTER_VALIDATE_EMAIL)===false) throw new InvalidArgumentException('Vul een geldig e-mailadres in.');
  $fields['mobile_number']=seller_mobile_validate($fields['mobile_number']);
  [$fields['bank_account_name'],$fields['bank_account_iban']]=lot_bank_validate($fields['bank_account_name'],$fields['bank_account_iban']);
  if ($type==='kunstenaar') {
    if ($fields['artist_name']==='') throw new InvalidArgumentException('Kunstenaarsnaam is verplicht voor een kunstenaar.');
    [$fields['artist_name'],$fields['artist_url']]=lot_artist_validate($fields['artist_name'],$fields['artist_url']);
    $fields['artist_instagram_url']=artist_instagram_validate($fields['artist_instagram_url']);
  } else {
    $fields['artist_name']='';
    $fields['artist_url']='';
    $fields['artist_instagram_url']='';
    $fields['artist_intro']='';
    $fields['artist_slogan']='';
  }
  return ['seller_type'=>$type]+$fields;
}

function artist_origin_description(array $seller): string {
  if (!empty($seller['submission_hash'])) return 'Ingediend via kunstenaarsformulier';
  $label=match ($seller['creator_role']??'') { 'assistant'=>'assistent', 'administrator'=>'administrator', 'veilingmeester'=>'veilingmeester', default=>'beheerder' };
  return 'Aangemaakt door '.$label.' · '.($seller['creator_name'] ?: 'Onbekend');
}

function seller_list(PDO $pdo): array {
  return $pdo->query("SELECT s.*, EXISTS(SELECT 1 FROM lot_sellers other WHERE other.seller_type='kunstenaar' AND s.seller_type='kunstenaar'
    AND other.id<>s.id AND other.artist_published<>3 AND s.artist_published<>3
    AND (other.submission_hash IS NULL)<>(s.submission_hash IS NULL)
    AND BINARY LOWER(TRIM(other.email))=BINARY LOWER(TRIM(s.email))) AS duplicate_profile, COALESCE(NULLIF(s.created_by_name,''),NULLIF(creator.name,''),creator.email) AS creator_name, COALESCE(NULLIF(s.updated_by_name,''),NULLIF(editor.name,''),editor.email) AS editor_name, buddy.name AS buddy_name, buddy.is_active AS buddy_active, (SELECT COUNT(*) FROM lots l WHERE l.seller_id=s.id) AS lot_count, EXISTS(SELECT 1 FROM lots payout WHERE payout.seller_id=s.id AND payout.seller_percentage>0) AS has_payout_lots FROM lot_sellers s LEFT JOIN admins creator ON creator.id=s.created_by_admin_id LEFT JOIN admins editor ON editor.id=s.updated_by_admin_id LEFT JOIN admins buddy ON buddy.id=s.buddy_admin_id ORDER BY s.name,s.id")->fetchAll(PDO::FETCH_ASSOC);
}

function seller_choices(PDO $pdo): array {
  return $pdo->query("SELECT id,name,seller_type FROM lot_sellers
    WHERE NOT (seller_type='kunstenaar' AND artist_published=3) ORDER BY name,id")->fetchAll(PDO::FETCH_ASSOC);
}

function seller_valid_id(PDO $pdo, ?int $id): bool {
  if ($id===null) return true;
  $stmt=$pdo->prepare("SELECT 1 FROM lot_sellers WHERE id=? AND NOT (seller_type='kunstenaar' AND artist_published=3)");
  $stmt->execute([$id]);
  return $stmt->fetchColumn()!==false;
}

function seller_has_bank_details(PDO $pdo, int $id): bool {
  $stmt=$pdo->prepare("SELECT 1 FROM lot_sellers WHERE id=? AND TRIM(bank_account_name)<>'' AND TRIM(bank_account_iban)<>''");
  $stmt->execute([$id]);
  return $stmt->fetchColumn()!==false;
}

function seller_bank_fields_complete(array $seller): bool {
  return trim((string)($seller['bank_account_name']??''))!=='' && trim((string)($seller['bank_account_iban']??''))!=='';
}

function seller_has_lots(PDO $pdo, int $sellerId): bool {
  $stmt=$pdo->prepare('SELECT 1 FROM lots WHERE seller_id=? LIMIT 1');
  $stmt->execute([$sellerId]);
  return $stmt->fetchColumn()!==false;
}

function seller_has_payout_lots(PDO $pdo, int $sellerId): bool {
  $stmt=$pdo->prepare('SELECT 1 FROM lots WHERE seller_id=? AND seller_percentage>0 LIMIT 1');
  $stmt->execute([$sellerId]);
  return $stmt->fetchColumn()!==false;
}

/** Caller must have checked admin role, CSRF and catalog mutex. */
function seller_save(PDO $pdo, ?int $id, array $input, int $actorId, string $role, ?int $artistStatus=null): int {
  if ($actorId<1 || !seller_can_manage($role)) throw new InvalidArgumentException('Ongeldige bewerkingsrechten.');
  if ($artistStatus!==null && ($id===null || !in_array($artistStatus,[0,1,2],true) || !seller_can_publish_artist($role))) {
    throw new InvalidArgumentException('Geen rechten om de publicatiestatus van deze kunstenaar te wijzigen.');
  }
  $label=($input['seller_type']??'')==='kunstenaar'?'kunstenaar':'verkoper';
  $actorName=seller_actor_name($pdo,$actorId);
  $pdo->beginTransaction();
  try {
    if ($id!==null) {
      $check=$pdo->prepare('SELECT * FROM lot_sellers WHERE id=? FOR UPDATE');
      $check->execute([$id]);
      $current=$check->fetch(PDO::FETCH_ASSOC);
      if (!$current) throw new InvalidArgumentException(ucfirst($label).' niet gevonden.');
      if (!seller_can_edit($role,$actorId,$current)) throw new InvalidArgumentException('Geen bewerkingsrechten voor deze '.$label.'.');
      if ($current['seller_type']!==($input['seller_type']??null)) {
        throw new InvalidArgumentException($label==='kunstenaar'?'Het type kunstenaar kan na aanmaak niet worden gewijzigd.':'Het type verkoper kan na aanmaak niet worden gewijzigd.');
      }
      $editArtistFields=seller_can_edit_artist_fields($role,$current);
      if ($editArtistFields) {
        $data=seller_clean($input);
      } else {
        $general=array_intersect_key($input,array_flip(['name','email','mobile_number','internal_comment','bank_account_name','bank_account_iban']));
        $data=array_intersect_key(seller_clean(['seller_type'=>'particulier']+$general),$general);
      }
      if (!array_key_exists('internal_comment',$input)) unset($data['internal_comment']);
      if (buddy_can_assign($role) && array_key_exists('buddy_admin_id',$input)) {
        $newBuddy=$input['buddy_admin_id'];
        if (!is_scalar($newBuddy) || (string)$newBuddy!==(string)$current['buddy_admin_id']) {
          $data['buddy_admin_id']=buddy_require_active($pdo,$newBuddy);
        }
      }
      if (($data['buddy_admin_id']??$current['buddy_admin_id'])===null) {
        throw new InvalidArgumentException(buddy_can_assign($role)
          ? 'Kies een actieve gebruiker als buddy.'
          : 'Laat een veilingmeester of administrator eerst een buddy toewijzen.');
      }
      // Only a changed profile should update its last-editor audit fields.
      $changed=false;
      foreach ($data as $key=>$value) {
        if ((string)($current[$key]??'')!==(string)$value) {
          $changed=true;
          break;
        }
      }
      if ($artistStatus!==null) {
        if ($current['seller_type']!=='kunstenaar') throw new InvalidArgumentException('Kunstenaar niet gevonden.');
        if ((int)$current['artist_published']!==$artistStatus) {
          seller_apply_artist_publication($pdo,$id,array_replace($current,$data),$artistStatus,$actorId);
        }
      }
      if ($changed) {
        $sets=implode(',',array_map(static fn($key)=>$key.'=?',array_keys($data)));
        $stmt=$pdo->prepare('UPDATE lot_sellers SET '.$sets.',updated_by_admin_id=?,updated_by_name=?,updated_at=UTC_TIMESTAMP() WHERE id=?');
        $stmt->execute([...array_values($data),$actorId,$actorName,$id]);
      }
      if ($changed && $editArtistFields && ($input['notify_artist_update']??'')==='1' && $current['seller_type']==='kunstenaar' && (int)$current['artist_published']===1 && ($artistStatus===null || $artistStatus===1)) {
        foreach (['artist_name','artist_slogan','artist_intro','artist_url','artist_instagram_url'] as $key) {
          if ((string)($current[$key]??'')!==$data[$key]) {
            seller_queue_artist_profile_update($pdo,$id);
            break;
          }
        }
      }
    } else {
      $data=seller_clean($input);
      $data['buddy_admin_id']=buddy_require_active($pdo,buddy_can_assign($role) ? ($input['buddy_admin_id']??$actorId) : $actorId);
      // Status 2 means 'Nieuw'. Existing statuses 0 and 1 remain unchanged.
      $data['creator_role']=$role;
      $data['artist_published']=$data['seller_type']==='kunstenaar' ? 2 : 0;
      $keys=array_keys($data);
      $stmt=$pdo->prepare('INSERT INTO lot_sellers ('.implode(',',$keys).',created_by_admin_id,created_by_name,created_at,updated_by_admin_id,updated_by_name,updated_at) VALUES ('.implode(',',array_fill(0,count($keys),'?')).',?,?,UTC_TIMESTAMP(),?,?,UTC_TIMESTAMP())');
      $stmt->execute([...array_values($data),$actorId,$actorName,$actorId,$actorName]);
      $id=(int)$pdo->lastInsertId();
    }
    $pdo->commit();
    return $id;
  } catch(Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $ex;
  }
}

function seller_can_delete_refused_artist(string $role,array $seller): bool {
  return $role==='administrator' && $seller['seller_type']==='kunstenaar'
    && (int)$seller['artist_published']===ARTIST_REFUSED;
}

function seller_delete(PDO $pdo, int $id, string $role, int $actorId): void {
  $photos=[];
  $pdo->beginTransaction();
  try {
    $stmt=$pdo->prepare('SELECT * FROM lot_sellers WHERE id=? FOR UPDATE');
    $stmt->execute([$id]);
    $record=$stmt->fetch(PDO::FETCH_ASSOC);
    if (!$record) throw new InvalidArgumentException('Verkoper niet gevonden.');
    if (!seller_can_delete_as_owner($role,$actorId,$record)) throw new InvalidArgumentException('Geen rechten om deze verkoper te verwijderen.');
    if ($record['seller_type']==='kunstenaar' && (int)$record['artist_published']===1) {
      throw new InvalidArgumentException('Trek eerst de publicatie in om deze kunstenaar te verwijderen.');
    }
    $refusedArtist=$record['seller_type']==='kunstenaar' && (int)$record['artist_published']===ARTIST_REFUSED;
    if ($refusedArtist && !seller_can_delete_refused_artist($role,$record)) {
      throw new InvalidArgumentException('Alleen een administrator kan een geweigerde kunstenaar verwijderen.');
    }
    if (!$refusedArtist && !empty($record['submission_hash'])) {
      throw new InvalidArgumentException('Een externe kunstenaar kan alleen worden geweigerd, nadat alle kavels zijn ontkoppeld.');
    }
    $used=$pdo->prepare('SELECT COUNT(*) FROM lots WHERE seller_id=?');
    $used->execute([$id]);
    if ((int)$used->fetchColumn()>0) {
      $label=$record['seller_type']==='kunstenaar'?'kunstenaar':'verkoper';
      throw new InvalidArgumentException('Deze '.$label.' is gekoppeld aan kavels. Verwijder eerst de koppeling.');
    }
    $paths=$pdo->prepare('SELECT path FROM seller_images WHERE seller_id=?');
    $paths->execute([$id]);
    $photos=$paths->fetchAll(PDO::FETCH_ASSOC);
    $delete=$pdo->prepare('DELETE FROM lot_sellers WHERE id=?');
    $delete->execute([$id]);
    if ($refusedArtist && !empty($record['submission_hash'])) {
      $pdo->prepare('DELETE FROM artist_submission_refusals WHERE submission_hash=?')->execute([$record['submission_hash']]);
    }
    $pdo->commit();
    foreach ($photos as $photo) {
      if (artist_submission_photo_path($photo['path'])) {
        artist_private_photo_delete($pdo, $photo['path']);
      } else {
        catalog_safe_unlink_photo((string)$photo['path'],dirname(__DIR__).'/catalogus-public');
      }
    }
  } catch(Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $ex;
  }
}
