<?php
declare(strict_types=1);
/**
 * Browser-level regression test against localhost PHP server + disposable MySQL.
 * No OVHcloud endpoints, secrets, or production accounts are used.
 */
require dirname(__DIR__) . '/private/bootstrap.php';
require dirname(__DIR__) . '/private/catalog_mutex.php';
require_once dirname(__DIR__) . '/private/catalog_popularity_refresh.php';
require_once dirname(__DIR__) . '/private/marketplace.php';
// Exercise the public artist overview and profile contracts during routed PHP HTTP CI.
(static function (): void {
  require __DIR__ . '/public_artist_profile_contract_test.php';
  require __DIR__ . '/public_artists_directory_contract_test.php';
})();

// Apply role extension only to the disposable CI database used by this test.
if (getenv('GITHUB_ACTIONS') === 'true' && db()->query('SELECT DATABASE()')->fetchColumn() === 'auction_test') {
  $column = db()->query("SHOW COLUMNS FROM admins LIKE 'role'")->fetch();
  if (!$column) db()->exec("ALTER TABLE admins ADD COLUMN role ENUM('administrator','assistant') NOT NULL DEFAULT 'administrator'");
  if (!db()->query("SHOW COLUMNS FROM lots LIKE 'sale_location'")->fetch()) {
    db()->exec("ALTER TABLE lots ADD COLUMN sale_location ENUM('markt','veiling') NOT NULL DEFAULT 'markt', ADD COLUMN auction_number INT UNSIGNED NULL DEFAULT NULL, ADD UNIQUE KEY uq_lots_auction_number (auction_number), ADD CONSTRAINT chk_lots_auction_number_positive CHECK (auction_number IS NULL OR auction_number >= 1)");
  }

}


$base = 'http://localhost:8090';
$jar = tempnam(sys_get_temp_dir(), 'catalog-ci-cookie');
$fixtures = sys_get_temp_dir() . '/catalog-ci-' . bin2hex(random_bytes(6));
mkdir($fixtures);
$count = 0;

function claim(bool $ok, string $message): void {
  global $count;
  ++$count;
  if (!$ok) throw new RuntimeException("FAILED {$message}");
  echo "PASS {$message}\n";
}
function request_page(string $url, ?array $data = null, bool $multipart = false, array $headers = [], bool $anonymous = false): array {
  global $base, $jar;
  $ch = curl_init($base . $url);
  $responseLocation = null;
  $responseHeaders = [];
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 4,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_HEADER => false,
    CURLOPT_HEADERFUNCTION => static function($ch, string $header) use (&$responseLocation, &$responseHeaders): int {
      if (stripos($header, 'Location:') === 0) $responseLocation = trim(substr($header, strlen('Location:')));
      foreach (['Cache-Control', 'ETag'] as $name) {
        if (stripos($header, $name.':') === 0) {
          $responseHeaders[$name] = trim(substr($header, strlen($name) + 1));
        }
      }
      return strlen($header);
    },
    CURLOPT_HTTPHEADER => $headers,
  ]);
  if (!$anonymous) {
    curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
  }
  if ($data !== null) {
    // Existing synthetic lot fixtures explicitly consent to donation-style saves.
    // Tests can send donation_confirmed=0 to exercise the refusal path.
    if (str_starts_with($url,'/admin/kavel.php') && ($data['action']??'')==='save'
        && !array_key_exists('donation_confirmed',$data)) {
      $data['donation_confirmed']='1';
    }
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $data : http_build_query($data));
  }
  $html = curl_exec($ch);
  if ($html === false) throw new RuntimeException('HTTP client failed: ' . curl_error($ch));
  $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  return [$status, (string)$html, $responseLocation, $responseHeaders];
}
function token(string $html): string {
  if (!preg_match('/name="csrf" value="([a-f0-9]+)"/', $html, $m)) {
    throw new RuntimeException('CSRF token missing on page');
  }
  return $m[1];
}
function lot_count(): int { return (int)db()->query('SELECT COUNT(*) FROM lots')->fetchColumn(); }
function by_number(int $nr): array|false {
  $p = db()->prepare('SELECT * FROM lots WHERE lot_number=?');
  $p->execute([$nr]);
  return $p->fetch();
}

try {
  claim(marketplace_requires_open_confirmation(new DateTimeImmutable('2027-09-14T21:59:59+00:00'))
    && !marketplace_requires_open_confirmation(new DateTimeImmutable('2027-09-14T22:00:00+00:00')),
    'Early opening confirmation stops at midnight on 15 September in Belgium');
  claim(money('850.50') === '€ 850,50'
      && money('1234.56') === '€ 1.234,56'
      && money('100') === '€ 100'
      && money('1234.00') === '€ 1.234',
    'Public whole euro prices have no cents; legacy fractional prices remain visible');
  $assetPhotoUrl = '/foto.php?pad=assets%2Fvoorbeeld-elise-van-acker-portret.webp';
  [$photoStatus, $photoBody, , $photoHeaders] = request_page($assetPhotoUrl, anonymous: true);
  claim($photoStatus === 200 && str_starts_with($photoBody, 'RIFF')
    && ($photoHeaders['Cache-Control'] ?? '') === 'private, no-cache' && isset($photoHeaders['ETag']),
    'Public site asset provides a browser cache validator');
  [$photoStatus, $photoBody] = request_page($assetPhotoUrl, headers: ['If-None-Match: '.$photoHeaders['ETag']], anonymous: true);
  claim($photoStatus === 304 && $photoBody === '', 'An unchanged static photo returns an empty 304');
  [$photoStatus] = request_page('/foto.php?pad=assets%2F..%2Findex.php', headers: ['If-None-Match: *'], anonymous: true);
  claim($photoStatus === 404, 'Photo requests cannot target files outside the allowed photo namespace');
  [$status] = request_page('/admin/fotos-bulk.php');
  claim($status === 404, 'Unauthenticated bulk import GET returns 404');
  [$status] = request_page('/admin/fotos-bulk.php', ['action' => 'process']);
  claim($status === 404, 'Unauthenticated bulk import POST returns 404');

  [$status, $html] = request_page('/admin/login.php');
  claim($status === 200, 'Login form loads');
  $csrf = token($html);
  [$status] = request_page('/admin/login.php', [
    'csrf' => $csrf,
    'email' => 'ci-admin@example.invalid',
    'password' => 'ci-password-not-a-real-secret',
  ]);
  claim($status === 303, 'Valid login redirects');

  foreach (['index.php','kunstenaars.php','verkopers.php'] as $overview) {
    [$status,$emptyOverview]=request_page('/admin/'.$overview);
    claim($status===200 && !str_contains($emptyOverview,'is-buddy-warning'),
      'Zero-count Zonder buddy tile is omitted in '.$overview);
  }

  $filterUsers = [
    ['ci-filter-active@example.invalid', 'assistant', 1],
    ['ci-filter-inactive@example.invalid', 'assistant', 0],
    ['ci-filter-auctioneer@example.invalid', 'veilingmeester', 1],
  ];
  $insertFilterUser = db()->prepare("INSERT INTO admins (name,email,password_hash,role,is_active)
    VALUES ('CI filteraccount',?,'unused-test-hash',?,?)");
  $deleteFilterUser = db()->prepare('DELETE FROM admins WHERE email = ?');
  $fixtureEmails = [];
  try {
    foreach ($filterUsers as $fixture) {
      $insertFilterUser->execute($fixture);
      $fixtureEmails[] = $fixture[0];
    }
    $fixtureEmailsWithAdmin = [...$fixtureEmails, 'ci-admin@example.invalid'];
    foreach ([
      'all' => [0, 1, 2, 3],
      'active' => [0, 2, 3],
      'off' => [1],
      'administrator' => [3],
      'veilingmeester' => [2],
      'assistant' => [0, 1],
    ] as $filter => $expectedUsers) {
      [$status, $html] = request_page('/admin/gebruikers.php?filter='.$filter);
      preg_match('~<table class="ua-user-list">.*?</table>~s', $html, $table);
      $visibleUsers = array_keys(array_filter($fixtureEmailsWithAdmin,
        static fn(string $email): bool => str_contains($table[0] ?? '', $email)));
      $filterHref = $filter === 'all' ? 'gebruikers.php' : 'gebruikers.php?filter='.$filter;
      claim($status === 200 && $visibleUsers === $expectedUsers
        && str_contains($html, $filterHref.'#ua-filters" aria-current="true"'),
        'User management filters accounts and highlights the selected tile: '.$filter);
      if ($filter === 'all') {
        claim(substr_count($html, 'class="ua-stat"') === 6
          && !str_contains($html, 'id="ua-search"') && !str_contains($html, 'id="ua-filter"')
          && str_contains($table[0], '<th scope="col">Rol</th>')
          && str_contains($table[0], '<td class="ua-user-role">Veilingmeester</td>')
          && str_contains($table[0], '<td class="ua-user-role">Assistent</td>')
          && str_contains($table[0], '<td class="ua-user-role">Administrator</td>'),
          'User management has six tiles and a dedicated role column');
      }
    }
  } finally {
    foreach ($fixtureEmails as $email) $deleteFilterUser->execute([$email]);
  }

  $invitationFixtures = [
    ['expired-cleanup@example.invalid', -1, null, null],
    ['pending-cleanup@example.invalid', 1, null, null],
    ['accepted-cleanup@example.invalid', -1, '2026-01-01 00:00:00', null],
    ['revoked-cleanup@example.invalid', 1, null, '2026-01-01 00:00:00'],
  ];
  [$usersStatus, $usersPage] = request_page('/admin/gebruikers.php');
  $cleanupAction = 'delete-inactive-invitations';
  $existingRemovable = (int)db()->query('SELECT COUNT(*) FROM admin_invitations
    WHERE accepted_at IS NULL AND (revoked_at IS NOT NULL OR expires_at <= UTC_TIMESTAMP())')->fetchColumn();
  claim($usersStatus===200 && str_contains($usersPage,$cleanupAction)===($existingRemovable>0),
    'Invitation cleanup visibility follows the presence of expired or revoked invitations');

  $insertInvite = db()->prepare("INSERT INTO admin_invitations
    (name,email,role,created_at,expires_at,accepted_at,revoked_at)
    VALUES ('CI uitnodiging',?,'assistant',@cleanup_fixture_created_at,
      TIMESTAMPADD(HOUR,?,UTC_TIMESTAMP()),?,?)");
  db()->exec('SET @cleanup_fixture_created_at = UTC_TIMESTAMP() - INTERVAL 2 DAY');
  foreach ($invitationFixtures as $invitation) $insertInvite->execute($invitation);
  $savedInvites = static fn(): array => db()->query(
    "SELECT email FROM admin_invitations WHERE email LIKE '%-cleanup@example.invalid' ORDER BY email"
  )->fetchAll(PDO::FETCH_COLUMN);
  [, $usersPage] = request_page('/admin/gebruikers.php');
  claim(str_contains($usersPage,$cleanupAction), 'Inactive invitations make the cleanup action available');
  $fixturePositions = array_map(static fn(array $fixture) => strpos($usersPage, $fixture[0]), $invitationFixtures);
  claim(!in_array(false, $fixturePositions, true) && $fixturePositions[3] < $fixturePositions[2]
    && $fixturePositions[2] < $fixturePositions[1] && $fixturePositions[1] < $fixturePositions[0],
    'Invitations with the same creation timestamp show newest ID first');
  $cleanupRequest = ['action'=>$cleanupAction, 'current_password'=>'ci-password-not-a-real-secret'];
  [$deniedCsrf] = request_page('/admin/gebruikers.php', ['csrf'=>'invalid']+$cleanupRequest);
  [$deniedPassword] = request_page('/admin/gebruikers.php', [
    'csrf'=>token($usersPage), 'current_password'=>'wrong-password',
  ]+$cleanupRequest);
  claim($deniedCsrf===403 && $deniedPassword===200 && count($savedInvites())===4,
    'Invitation cleanup requires CSRF and the current password');
  [$cleaned] = request_page('/admin/gebruikers.php', ['csrf'=>token($usersPage)]+$cleanupRequest);
  [, $usersPage] = request_page('/admin/gebruikers.php');
  $expectedFlash = ($existingRemovable+2).' uitnodigingen verwijderd.';
  claim($cleaned===303 && $savedInvites()===['accepted-cleanup@example.invalid',
      'pending-cleanup@example.invalid']
    && str_contains($usersPage,$expectedFlash)
    && !str_contains($usersPage,$cleanupAction),
    'Cleanup deletes expired and revoked invitations while preserving accepted and pending invitations');

  // Private seller CRUD with fake contacts and IBAN, before any lots are created.
  [$sellerStatus, $sellerPage] = request_page('/admin/verkopers.php');
  claim($sellerStatus === 200 && str_contains($sellerPage, '<h1>Verkopers</h1>')
      && !str_contains($sellerPage, 'name="bank_account_iban"')
      && !str_contains($sellerPage, 'id="seller-form"'), 'Seller overview has no embedded form');
  [$sellerStatus, $newSellerPage] = request_page('/admin/verkoper.php');
  claim($sellerStatus===200 && str_contains($newSellerPage, 'name="bank_account_iban"')
      && str_contains($newSellerPage,'Terug naar verkopers'), 'New seller opens dedicated page');
  claim(str_contains($newSellerPage,'name="email" type="email"')
      && str_contains($newSellerPage,'id="seller-artist-fields"')
      && str_contains($newSellerPage,'<textarea name="internal_comment"')
      && !str_contains($newSellerPage,'name="street"'),
      'Seller form offers required details and conditional artist section');
  $sellerCsrf=token($newSellerPage);
  [$sellerRequiredStatus, $missingSellerPage] = request_page('/admin/verkoper.php', [
    'csrf'=>$sellerCsrf,'action'=>'save','seller_type'=>'particulier','name'=>'Incomplete'
  ]);
  claim($sellerRequiredStatus===200 && str_contains($missingSellerPage,'E-mail is verplicht.')
    && (int)db()->query("SELECT COUNT(*) FROM lot_sellers WHERE name='Incomplete'")->fetchColumn()===0,
    'Server rejects incomplete new seller without writing a row');
  [$sellerStatus] = request_page('/admin/kunstenaar-bewerken.php', [
    'csrf'=>$sellerCsrf,'action'=>'save','seller_type'=>'kunstenaar',
    'name'=>'Demo kunstenaar','email'=>'demo@example.invalid','street'=>'Fictieve straat',
    'house_number'=>'10','postal_code'=>'9160','municipality'=>'Lokeren',
    'bank_account_name'=>'Demo kunstenaar','bank_account_iban'=>'BE68 5390 0754 7034',
    'artist_name'=>'Demo Art','artist_url'=>'www.example.org',
    'artist_intro'=>'Fictieve korte voorstelling','internal_comment'=>"CI privé <notitie>\nTweede regel"
  ]);
  $sellerId=(int)db()->query("SELECT id FROM lot_sellers WHERE name='Demo kunstenaar'")->fetchColumn();
  claim($sellerStatus === 303 && $sellerId>0, 'Administrator creates artist seller');
  [$commentStatus,$artistCommentEditor]=request_page('/admin/kunstenaar-bewerken.php?id='.$sellerId);
  claim($commentStatus===200 && str_contains($artistCommentEditor,'CI privé &lt;notitie&gt;')
    && !str_contains($artistCommentEditor,'name="house_number"')
    && !db()->query("SHOW COLUMNS FROM lot_sellers WHERE Field IN ('street','house_number','postal_code','municipality')")->fetch(),
    'Artist editor escapes saved private comments and ignores address data sent by older forms');

  // Exercise the authenticated, bounded JSON picker end-to-end, not only source contracts.
  [$lookupStatus,$lookupBody]=request_page('/admin/seller-search.php?id='.$sellerId);
  $lookupData=json_decode($lookupBody,true);
  claim($lookupStatus===200 && is_array($lookupData)
    && count($lookupData['items']??[])===1
    && (int)$lookupData['items'][0]['id']===$sellerId
    && $lookupData['items'][0]['type']==='kunstenaar'
    && str_starts_with($lookupData['items'][0]['buddy_text'],'De buddy van de kunstenaar is ')
    && !str_contains($lookupBody,'ci-admin@example.invalid')
    && !str_contains($lookupBody,'demo@example.invalid')
    && !str_contains($lookupBody,'CI privé'),
    'Seller picker resolves selected artist without exposing private contact data');
  [$searchStatus,$searchBody]=request_page('/admin/seller-search.php?type=kunstenaar&q=Demo');
  $searchData=json_decode($searchBody,true);
  claim($searchStatus===200 && is_array($searchData)
    && in_array($sellerId,array_map(static fn(array $row):int=>(int)$row['id'],$searchData['items']??[]),true),
    'Seller picker searches artists by name and returns JSON');
  [$privateSearchStatus,$privateSearchBody]=request_page('/admin/seller-search.php?type=particulier&q=Demo');
  $privateSearchData=json_decode($privateSearchBody,true);
  claim($privateSearchStatus===200 && is_array($privateSearchData)
    && !in_array($sellerId,array_map(static fn(array $row):int=>(int)$row['id'],$privateSearchData['items']??[]),true),
    'Seller picker type filter excludes artists from private seller results');

  [$artistNameStatus, $artistNamePage] = request_page('/admin/kunstenaars.php');
  claim($artistNameStatus===200
      && str_contains($artistNamePage, '<a href="/admin/kunstenaar-bewerken.php?id='.$sellerId.'">Demo Art</a>'),
    'Editable artist name links to existing artist editor');
  $sellerRecord=db()->query("SELECT * FROM lot_sellers WHERE id=$sellerId")->fetch();
  claim($sellerRecord['bank_account_iban']==='BE68539007547034'
    && $sellerRecord['artist_url']==='https://www.example.org',
    'Seller IBAN and artist URL normalized on save');
  $creatorActor=(int)db()->query("SELECT id FROM admins WHERE email='ci-admin@example.invalid'")->fetchColumn();
  claim((int)$sellerRecord['created_by_admin_id']===$creatorActor
    && (int)$sellerRecord['updated_by_admin_id']===$creatorActor
    && $sellerRecord['created_by_name']!=='' && $sellerRecord['updated_by_name']!==''
    && $sellerRecord['created_at']!==null && $sellerRecord['updated_at']!==null,
    'Original creator and last updater recorded on first save');
  [$sellerStatus, $sellerEditPage] = request_page('/admin/kunstenaar-bewerken.php?id='.$sellerId);
  claim($sellerStatus===200 && str_contains($sellerEditPage,'value="Demo kunstenaar"'),
    'Seller form preloads existing data');
  claim(str_contains($sellerEditPage,'name="artist_intro"')
    && str_contains($sellerEditPage,'data-seller-gallery="portrait"')
    && str_contains($sellerEditPage,'data-max-photos="1"')
    && str_contains($sellerEditPage,'data-seller-new-file'),
    'Artist editor exposes biography and optional portrait photo tile');
  claim(str_contains($sellerEditPage,'class="primary seller-save-trigger"')
    && str_contains($sellerEditPage,'form="seller-manager-form"')
    && str_contains($sellerEditPage,'data-seller-gallery="work"')
    && str_contains($sellerEditPage,'data-max-photos="3"')
    && str_contains($sellerEditPage,'class="lot-editor-photo-add-picker"'),
    'Seller editor provides top save action and lot-style artwork photo picker');
  // A save that changes no canonical seller field must preserve last-update audit.
  db()->prepare("UPDATE lot_sellers SET updated_at='2020-01-01 00:00:00',updated_by_name='Earlier editor' WHERE id=?")->execute([$sellerId]);
  [$noChangeStatus] = request_page('/admin/kunstenaar-bewerken.php?id='.$sellerId, [
    'csrf'=>token($sellerEditPage),'action'=>'save','seller_id'=>(string)$sellerId,
    'seller_type'=>'kunstenaar','name'=>'Demo kunstenaar','email'=>'demo@example.invalid',
    'street'=>'Fictieve straat','house_number'=>'10','postal_code'=>'9160','municipality'=>'Lokeren',
    'bank_account_name'=>'Demo kunstenaar','bank_account_iban'=>'BE68539007547034',
    'artist_name'=>'Demo Art','artist_url'=>'https://www.example.org',
    'artist_intro'=>'Fictieve korte voorstelling',
  ]);
  $unchangedAudit=db()->query("SELECT updated_at,updated_by_name FROM lot_sellers WHERE id=$sellerId")->fetch();
  claim($noChangeStatus===303 && $unchangedAudit['updated_at']==='2020-01-01 00:00:00'
    && $unchangedAudit['updated_by_name']==='Earlier editor',
    'Saving unchanged seller does not create an audit update');
  $artistFixture=$fixtures.'/artist-work.png';
  $artistImage=imagecreatetruecolor(64,64);
  imagefill($artistImage,0,0,imagecolorallocate($artistImage,20,100,80));
  imagepng($artistImage,$artistFixture);
  imagedestroy($artistImage);
  [$sellerStatus] = request_page('/admin/kunstenaar-bewerken.php?id='.$sellerId, [
    'csrf'=>token($sellerEditPage),'action'=>'save','seller_id'=>(string)$sellerId,
    'seller_type'=>'kunstenaar','name'=>'Demo kunstenaar','email'=>'demo@example.invalid',
    'street'=>'Fictieve straat','house_number'=>'10','postal_code'=>'9160','municipality'=>'Lokeren',
    'artist_name'=>'Demo Art','artist_url'=>'www.example.org',
    'artist_intro'=>'Fictieve korte voorstelling',
    'photo_work_1'=>new CURLFile($artistFixture,'image/png','fictief-werk.png')
  ],true);
  $imagePath=(string)db()->query('SELECT path FROM seller_images WHERE seller_id='.$sellerId." AND image_kind='work' AND slot=1")->fetchColumn();
  claim($sellerStatus===303 && $imagePath!=='' && is_file(dirname(__DIR__).'/catalogus-public/'.$imagePath)
    && db()->query('SELECT artist_intro FROM lot_sellers WHERE id='.$sellerId)->fetchColumn()==='Fictieve korte voorstelling',
    'Artist introduction and first work photo saved with seller');

  // T-039C: new artist creation stages three works and one portrait in a single
  // multipart request. A failed photo must never erase the other three, and
  // the redirected artist editor must name confirmed and unconfirmed files.
  $artistBadPhoto=$fixtures.'/invalid-artist-photo.txt';
  file_put_contents($artistBadPhoto, 'Not an image');
  $artistPhotoSlots=[
    ['work',1],['work',2],['work',3],['portrait',1]
  ];
  $artistUploadRoot=dirname(__DIR__).'/catalogus-public/uploads/'.date('Y/m');
  for ($artistFailureMode=0; $artistFailureMode<2; ++$artistFailureMode) {
    for ($artistFailedAt=0; $artistFailedAt<count($artistPhotoSlots); ++$artistFailedAt) {
      $artistBatchNumber=930100 + 10*$artistFailureMode + $artistFailedAt;
      $artistBatchEmail='batch-artist-'.$artistBatchNumber.'@example.invalid';
      $artistBatch=[
        'csrf'=>$sellerCsrf,'action'=>'save','seller_id'=>'','seller_type'=>'kunstenaar',
        'name'=>'Fictieve fototest '.$artistBatchNumber,'email'=>$artistBatchEmail,
        'street'=>'Teststraat','house_number'=>'7','postal_code'=>'9160',
        'municipality'=>'Lokeren','artist_name'=>'Fictief Atelier '.$artistBatchNumber
      ];
      $artistNames=[];
      foreach ($artistPhotoSlots as $position=>$pair) {
        [$kind,$slot]=$pair;
        $key=$kind.'_'.$slot;
        $artistNames[$key]='batch-artist-'.$artistBatchNumber.'-'.$key.'.png';
        $source=($artistFailureMode===0 && $position===$artistFailedAt)
          ? $artistBadPhoto : $artistFixture;
        $artistBatch['photo_'.$key]=new CURLFile($source,'image/png',$artistNames[$key]);
      }
      $artistFilesBefore=glob($artistUploadRoot.'/*.webp') ?: [];
      [$failedKind,$failedSlot]=$artistPhotoSlots[$artistFailedAt];
      if ($artistFailureMode===1) {
        db()->exec('DROP TRIGGER IF EXISTS ci_reject_artist_image_insert');
        db()->exec("CREATE TRIGGER ci_reject_artist_image_insert BEFORE INSERT ON seller_images
          FOR EACH ROW BEGIN
            IF NEW.image_kind = '{$failedKind}' AND NEW.slot = {$failedSlot} THEN
              SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CI forced artist image INSERT error';
            END IF;
          END");
      }
      try {
        [$artistBatchStatus,$artistBatchBody]=request_page('/admin/kunstenaar-bewerken.php',
          $artistBatch,true,['X-Requested-With: XMLHttpRequest','Accept: application/json']);
      } finally {
        if ($artistFailureMode===1) db()->exec('DROP TRIGGER IF EXISTS ci_reject_artist_image_insert');
      }
      $artistIdSt=db()->prepare('SELECT id FROM lot_sellers WHERE email=?');
      $artistIdSt->execute([$artistBatchEmail]);
      $newArtistId=(int)$artistIdSt->fetchColumn();
      $artistRedirect=json_decode($artistBatchBody,true);
      claim($artistBatchStatus===200 && $newArtistId>0
        && is_array($artistRedirect)
        && ($artistRedirect['redirect']??'')==='/admin/kunstenaar-bewerken.php?id='.$newArtistId,
        'T-039C partial artist batch redirects to saved editor (mode '.$artistFailureMode.', photo '.($artistFailedAt+1).')');
      $artistRowsSt=db()->prepare('SELECT image_kind,slot,path FROM seller_images WHERE seller_id=? ORDER BY image_kind,slot');
      $artistRowsSt->execute([$newArtistId]);
      $artistRows=$artistRowsSt->fetchAll(PDO::FETCH_ASSOC);
      $artistSavedKeys=[];
      $artistSavedFiles=[];
      foreach ($artistRows as $row) {
        $artistSavedKeys[$row['image_kind'].'_'.$row['slot']]=true;
        $artistSavedFiles[]=dirname(__DIR__).'/catalogus-public/'.$row['path'];
      }
      $expectedFailedKey=$failedKind.'_'.$failedSlot;
      $artistFilesAfter=array_values(array_diff(glob($artistUploadRoot.'/*.webp') ?: [],$artistFilesBefore));
      claim(count($artistRows)===3 && !isset($artistSavedKeys[$expectedFailedKey])
        && count($artistSavedKeys)===3 && count($artistFilesAfter)===3
        && count(array_intersect($artistSavedFiles,$artistFilesAfter))===3
        && count(array_filter($artistSavedFiles,'is_file'))===3,
        'T-039C only 3 saved artist photos, no failed-write orphan (mode '.$artistFailureMode.', photo '.($artistFailedAt+1).')');
      [$artistPageStatus,$artistEditor]=request_page('/admin/kunstenaar-bewerken.php?id='.$newArtistId);
      $namesMatch=true;
      foreach ($artistNames as $key=>$name) {
        if (!str_contains($artistEditor,$name)) $namesMatch=false;
      }
      claim($artistPageStatus===200 && str_contains($artistEditor,'Foto’s opgeslagen (3/4)')
        && str_contains($artistEditor,'Upload niet bevestigd voor:')
        && str_contains($artistEditor,$artistNames[$expectedFailedKey])
        && str_contains($artistEditor,'voeg alleen ontbrekende foto’s opnieuw toe')
        && $namesMatch && substr_count($artistEditor,'class="lot-editor-photo seller-saved-photo"')===3,
        'T-039C artist editor shows named successes, missing work or portrait and saved previews (mode '.$artistFailureMode.', photo '.($artistFailedAt+1).')');
      // Existing artists upload one image by AJAX. A rejected image remains
      // absent and can be deliberately retried without duplicating saved slots.
      $artistAjaxBase=[
        'csrf'=>token($artistEditor),'action'=>'upload-photo',
        'seller_id'=>(string)$newArtistId,'image_kind'=>$failedKind,'slot'=>(string)$failedSlot
      ];
      [$artistRejectStatus,$artistRejectBody]=request_page(
        '/admin/kunstenaar-bewerken.php?id='.$newArtistId,
        $artistAjaxBase+['image'=>new CURLFile($artistBadPhoto,'image/png','invalid.png')],
        true,['X-Requested-With: XMLHttpRequest','Accept: application/json']);
      $artistRejected=json_decode($artistRejectBody,true);
      $artistRowsSt->execute([$newArtistId]);
      $stillThree=$artistRowsSt->fetchAll(PDO::FETCH_ASSOC);
      claim($artistRejectStatus===422 && ($artistRejected['ok']??null)===false
        && count($stillThree)===3,
        'T-039C failed immediate AJAX upload does not create a photo (mode '.$artistFailureMode.', photo '.($artistFailedAt+1).')');
      [$artistRetryStatus,$artistRetryBody]=request_page(
        '/admin/kunstenaar-bewerken.php?id='.$newArtistId,
        $artistAjaxBase+['image'=>new CURLFile($artistFixture,'image/png','retry-'.$artistBatchNumber.'.png')],
        true,['X-Requested-With: XMLHttpRequest','Accept: application/json']);
      $artistRetried=json_decode($artistRetryBody,true);
      $artistRowsSt->execute([$newArtistId]);
      $artistFinalRows=$artistRowsSt->fetchAll(PDO::FETCH_ASSOC);
      $finalArtistKeys=[];
      foreach ($artistFinalRows as $row) $finalArtistKeys[$row['image_kind'].'_'.$row['slot']]=true;
      claim($artistRetryStatus===200 && ($artistRetried['ok']??null)===true
        && ($artistRetried['kind']??null)===$failedKind
        && ($artistRetried['slot']??null)===$failedSlot
        && count($artistFinalRows)===4 && count($finalArtistKeys)===4,
        'T-039C confirmed AJAX retry fills only missing work/portrait (mode '.$artistFailureMode.', photo '.($artistFailedAt+1).')');
      if ($artistFailureMode===0 && $artistFailedAt===0) {
        $downloadUrl='/admin/kunstenaar-bewerken.php?id='.$newArtistId.'&download_photo='.(int)$artistRetried['image_id'];
        [$downloadStatus,$downloadBytes]=request_page($downloadUrl);
        [$storedPhotoStatus,$storedPhotoBytes]=request_page($artistRetried['image_url']);
        claim(($artistRetried['download_url']??null)===$downloadUrl
          && $downloadStatus===200 && $storedPhotoStatus===200
          && str_starts_with($downloadBytes,'RIFF') && $downloadBytes===$storedPhotoBytes,
          'Immediate upload returns a working download for the full stored photo');
        [$wrongArtistDownload]=request_page('/admin/kunstenaar-bewerken.php?id='.$sellerId.'&download_photo='.(int)$artistRetried['image_id']);
        claim($wrongArtistDownload===404,'Download rejects a photo from a different artist');
      }
      db()->prepare('DELETE FROM lot_sellers WHERE id=?')->execute([$newArtistId]);
      foreach ($artistFinalRows as $row) {
        @unlink(dirname(__DIR__).'/catalogus-public/'.$row['path']);
      }
    }
  }

  [$sellerStatus] = request_page('/admin/kunstenaar-bewerken.php?id='.$sellerId, [
    'csrf'=>token($sellerEditPage),'action'=>'save','seller_id'=>(string)$sellerId,
    'seller_type'=>'particulier','name'=>'Demo particulier','email'=>'nieuw@example.invalid',
    'street'=>'Fictieve straat','house_number'=>'10','postal_code'=>'9160','municipality'=>'Lokeren',
    'bank_account_name'=>'Demo particulier','bank_account_iban'=>'BE68 5390 0754 7034'
  ]);
  $sellerRecord=db()->query("SELECT * FROM lot_sellers WHERE id=$sellerId")->fetch();
  claim($sellerStatus===400 && $sellerRecord['seller_type']==='kunstenaar'
    && $sellerRecord['artist_name']==='Demo Art'
    && (int)db()->query('SELECT COUNT(*) FROM seller_images WHERE seller_id='.$sellerId)->fetchColumn()===1,
    'Seller type stays immutable, including for administrators');
  claim((int)$sellerRecord['created_by_admin_id']===$creatorActor
    && (int)$sellerRecord['updated_by_admin_id']===$creatorActor,
    'Editing keeps original creator and updates last editor');
  [$sellerStatus, $badSellerPage] = request_page('/admin/kunstenaar-bewerken.php?id='.$sellerId, [
    'csrf'=>$sellerCsrf,'action'=>'save','seller_id'=>(string)$sellerId,
    'seller_type'=>'kunstenaar','name'=>'Demo kunstenaar',
    'email'=>'bad-email','street'=>'Fictieve straat','house_number'=>'10',
    'postal_code'=>'9160','municipality'=>'Lokeren',
    'bank_account_iban'=>'BE68 5390 0754 7035'
  ]);
  claim($sellerStatus===200 && str_contains($badSellerPage,'geldig e-mailadres')
    && db()->query("SELECT name FROM lot_sellers WHERE id=$sellerId")->fetchColumn()==='Demo kunstenaar',
    'Invalid seller fields rejected without mutation');
  [$sellerStatus] = request_page('/admin/kunstenaars.php', [
    'csrf'=>$sellerCsrf,'action'=>'delete','seller_id'=>(string)$sellerId
  ]);
  claim($sellerStatus===303
    && (int)db()->query("SELECT COUNT(*) FROM lot_sellers WHERE id=$sellerId")->fetchColumn()===0,
    'Unused seller can be removed');
  [$sellerStatus] = request_page('/admin/verkoper.php', [
    'csrf'=>$sellerCsrf,'action'=>'save','seller_type'=>'particulier',
    'name'=>'Kavelverkoper Demo','email'=>'kavel@example.invalid',
    'street'=>'Voorbeeldstraat','house_number'=>'5','postal_code'=>'9160','municipality'=>'Lokeren',
    'bank_account_name'=>'Kavelverkoper Demo','bank_account_iban'=>'BE68 5390 0754 7034',
    'internal_comment'=>'Privé bij particulier'
  ]);
  $sellerLinkId=(int)db()->query("SELECT id FROM lot_sellers WHERE name='Kavelverkoper Demo'")->fetchColumn();
  claim($sellerStatus===303 && $sellerLinkId>0, 'Private seller available for lot association');
  [$privateCommentStatus,$privateCommentEditor]=request_page('/admin/verkoper.php?id='.$sellerLinkId);
  claim($privateCommentStatus===200 && str_contains($privateCommentEditor,'Privé bij particulier')
    && !str_contains($privateCommentEditor,'name="municipality"'),
    'Private seller editor shows its saved comment without address fields');

  [$privateNameStatus, $privateNamePage] = request_page('/admin/verkopers.php');
  claim($privateNameStatus===200
      && str_contains($privateNamePage, '<a href="/admin/verkoper.php?id='.$sellerLinkId.'">Kavelverkoper Demo</a>'),
    'Editable private seller name links to existing seller editor');
  [$status, $lotsNav] = request_page('/admin/index.php');
  claim($status===200 && str_contains($lotsNav,'>Verkopers</a>'),
    'Administrator navigation exposes seller management');

  [$status, $html] = request_page('/admin/kavel.php');
  claim($status === 200 && str_contains($html,'lot-editor-form'), 'Authenticated kavel editor reachable');
  claim(str_contains($html, 'name="title"') && str_contains($html, 'maxlength="50"'),
      'New lot title input is limited to 50 characters');
  $pickerJs=file_get_contents(dirname(__DIR__).'/catalogus-public/admin/lot-seller-picker.js');
  claim(str_contains($html,'name="donation_confirmed" value="0"')
    && str_contains($html,'lot-seller-picker.js')
    && is_string($pickerJs)
    && str_contains($pickerJs,'geen uitbetaling gebeuren naar de schenker')
    && str_contains($pickerJs,'window.confirm(warning)'),
    'New lot exposes explicit donation confirmation on save');
  [$donationStatus, $donationPage] = request_page('/admin/kavel.php', [
    'csrf'=>token($html),'action'=>'save','id'=>'0',
    'lot_number'=>'876541','title'=>'Schenking zonder verkoper','seller_id'=>'',
    'donation_confirmed'=>'0'
  ]);
  claim($donationStatus===200
    && str_contains($donationPage,'Bevestig dit om op te slaan')
    && !by_number(876541), 'Server rejects unconfirmed donation with no seller');
  claim(preg_match('/name="seller_percentage" type="range" min="0" max="60" step="30"\s+value="0"/', $html)===1,
      'New lot has a three-stop slider defaulting to 0%');
  $payoutPost=[
    'csrf'=>token($html),'action'=>'save','id'=>'0','lot_number'=>'876571',
    'title'=>'Verkoperspercentage test','seller_percentage'=>'30','donation_confirmed'=>'1',
  ];
  [$payoutStatus,$payoutPage]=request_page('/admin/kavel.php',$payoutPost);
  claim($payoutStatus===200 && str_contains($payoutPage,'Selecteer een verkoper voor een verkoperspercentage')
    && !by_number(876571), 'A payout requires a seller, even on a direct POST');
  db()->exec("INSERT INTO lot_sellers (seller_type,name) VALUES ('particulier','Testverkoper zonder IBAN')");
  $noBankSeller=(int)db()->lastInsertId();
  $sellerWithoutBuddyUrl='/admin/verkoper.php?id='.$noBankSeller;
  $sellerWithoutBuddyPost=['csrf'=>token($html),'action'=>'save','seller_id'=>(string)$noBankSeller,
    'seller_type'=>'particulier','name'=>'Andere naam zonder buddy','email'=>'buddy-ci@example.invalid'];
  [$status,$body]=request_page($sellerWithoutBuddyUrl,$sellerWithoutBuddyPost);
  claim($status===200 && str_contains($body,'Kies een actieve gebruiker als buddy.')
    && db()->query('SELECT name FROM lot_sellers WHERE id='.$noBankSeller)->fetchColumn()==='Testverkoper zonder IBAN',
    'Seller editor refuses saving without a buddy and preserves the original name');
  $actorForSeller=(int)db()->query("SELECT id FROM admins WHERE email='ci-admin@example.invalid'")->fetchColumn();
  $sellerWithoutBuddyPost['name']='Testverkoper zonder IBAN';
  [$status]=request_page($sellerWithoutBuddyUrl,$sellerWithoutBuddyPost+['buddy_admin_id'=>(string)$actorForSeller]);
  claim($status===303 && (int)db()->query('SELECT buddy_admin_id FROM lot_sellers WHERE id='.$noBankSeller)->fetchColumn()===$actorForSeller,
    'Seller editor stores a selected active buddy');
  [$payoutStatus,,$payoutLocation]=request_page('/admin/kavel.php',$payoutPost+['seller_id'=>(string)$noBankSeller]);
  $payoutLot=by_number(876571);
  $payoutId=(int)($payoutLot['id']??0);
  claim($payoutStatus===303 && $payoutId>0 && (int)$payoutLot['seller_percentage']===30
    && $payoutLocation==='/admin/kavel.php?id='.$payoutId, 'A payout is saved with missing bank details');
  [$payoutStatus,$payoutPage]=request_page($payoutLocation);
  claim($payoutStatus===200 && str_contains($payoutPage,'Bankgegevens ontbreken voor dit verkoperspercentage')
    && str_contains($payoutPage,'/admin/verkoper.php?id='.$noBankSeller.'&amp;from_lot=1&amp;lot_id='.$payoutId.'#verkoper-bankgegevens'),
    'The warning links to the seller bank details');
  [$payoutStatus,$payoutPage]=request_page('/admin/kavel.php?id='.$payoutId,array_replace($payoutPost,[
    'id'=>(string)$payoutId,'seller_id'=>(string)$sellerLinkId,'seller_percentage'=>'31',
  ]));
  claim($payoutStatus===200 && str_contains($payoutPage,'0%, 30% of 60%')
    && (int)by_number(876571)['seller_percentage']===30,'Forged percentage is rejected without changing the lot');
  [$payoutStatus,,$payoutLocation]=request_page('/admin/kavel.php?id='.$payoutId,array_replace($payoutPost,[
    'id'=>(string)$payoutId,'seller_id'=>(string)$noBankSeller,'title'=>'Gewijzigd zonder IBAN',
  ]));
  claim($payoutStatus===303 && $payoutLocation==='/admin/index.php'
    && by_number(876571)['title']==='Gewijzigd zonder IBAN',
    'A successful existing lot edit returns to the lot overview even when bank details are missing');
  [$payoutStatus,$payoutPage]=request_page($payoutLocation.'?q=876571');
  claim($payoutStatus===200 && str_contains($payoutPage,'Bankgegevens ontbreken voor dit verkoperspercentage'),
    'The lot overview shows the bank details warning after a successful edit');
  $bankLink='/admin/verkoper.php?id='.$noBankSeller.'#verkoper-bankgegevens';
  claim($payoutStatus===200 && str_contains($payoutPage,'<th scope="col">Bank</th>')
    && str_contains($payoutPage,'href="'.$bankLink.'" aria-label="Missing'),
    'Lot overview links to the editable seller bank details for a nonzero percentage');
  [$sellerBankStatus,$sellerBankPage]=request_page('/admin/verkopers.php?q=Testverkoper');
  claim($sellerBankStatus===200 && str_contains($sellerBankPage,'<th scope="col">Bank</th>')
    && str_contains($sellerBankPage,'href="'.$bankLink.'" aria-label="Missing'),
    'Private seller overview exposes the same missing-bank shortcut');
  [$sellerEditorStatus,$sellerEditorPage]=request_page('/admin/verkoper.php?id='.$noBankSeller);
  claim($sellerEditorStatus===200 && str_contains($sellerEditorPage,'Bankgegevens ontbreken voor een gekoppeld kavel')
    && str_contains($sellerEditorPage,'href="#verkoper-bankgegevens"'),
    'Private seller editor warns when bank details are missing for a payout lot');
  [$filterStatus,$filteredPayouts]=request_page('/admin/index.php?bank_details=missing&mine=1');
  claim($filterStatus===200 && str_contains($filteredPayouts,'id="dashboard-lot-'.$payoutId.'"')
    && substr_count($filteredPayouts,'id="dashboard-lot-')===1
    && str_contains($filteredPayouts,'name="bank_details" value="missing"'),
    'Missing bank details tile restricts results and preserves the filter with my lots');

  db()->exec("INSERT INTO lot_sellers (seller_type,name,artist_name) VALUES ('kunstenaar','Testartiest zonder IBAN','Banktest Kunstenaar')");
  $noBankArtist=(int)db()->lastInsertId();
  db()->prepare('UPDATE lots SET seller_id=? WHERE id=?')->execute([$noBankArtist,$payoutId]);
  $artistBankLink='/admin/kunstenaar-bewerken.php?id='.$noBankArtist.'#verkoper-bankgegevens';
  [$artistLotStatus,$artistLotPage]=request_page('/admin/index.php?q=876571');
  [$artistBankStatus,$artistBankPage]=request_page('/admin/kunstenaars.php?q=Banktest');
  claim($artistLotStatus===200 && $artistBankStatus===200
    && str_contains($artistBankPage,'<th scope="col">Bank</th>')
    && str_contains($artistLotPage,'href="'.$artistBankLink.'" aria-label="Missing')
    && str_contains($artistBankPage,'href="'.$artistBankLink.'" aria-label="Missing'),
    'Lot and artist overviews link to bank details in the dedicated artist editor');
  [$artistEditorStatus,$artistEditorPage]=request_page('/admin/kunstenaar-bewerken.php?id='.$noBankArtist);
  claim($artistEditorStatus===200 && str_contains($artistEditorPage,'Bankgegevens ontbreken voor een gekoppeld kavel'),
    'Artist editor warns when bank details are missing for a payout lot');
  db()->prepare('UPDATE lots SET seller_percentage=0 WHERE id=?')->execute([$payoutId]);
  [$artistEditorStatus,$artistEditorPage]=request_page('/admin/kunstenaar-bewerken.php?id='.$noBankArtist);
  claim($artistEditorStatus===200 && !str_contains($artistEditorPage,'Bankgegevens ontbreken voor een gekoppeld kavel'),
    'A zero-percent lot does not require bank details');
  db()->prepare('DELETE FROM lots WHERE id=?')->execute([$payoutId]);
  db()->prepare('DELETE FROM lot_sellers WHERE id=?')->execute([$noBankArtist]);
  db()->prepare('DELETE FROM lot_sellers WHERE id=?')->execute([$noBankSeller]);
  [$titleStatus, $tooLongTitlePage] = request_page('/admin/kavel.php', [
    'csrf' => token($html), 'action' => 'save',
    'lot_number' => '876542', 'title' => str_repeat('X', 51),
  ]);
  claim($titleStatus === 200 && str_contains($tooLongTitlePage, 'maximaal 50 tekens')
      && !by_number(876542),
      'Server rejects a 51-character title without inserting a lot');
  $newPhotoPos = strpos($html, 'id="lot-new-photo-grid"');
  $newBottomPos = strpos($html, 'class="lot-editor-bottom"');
  claim($newPhotoPos !== false && $newBottomPos !== false && $newBottomPos > $newPhotoPos
      && str_contains($html, 'class="secondary lot-editor-cancel"')
      && substr_count($html, 'button form="lot-editor-form" class="primary" type="submit">Kavel opslaan</button>') === 2
      && !str_contains($html, 'Wijzigingen opslaan →'),
      'New lot displays top cancel and both Kavel opslaan actions; bottom actions follow photos');

  $publicationPos = strpos($html, 'class="lot-editor-card lot-editor-publication"');
  $layoutPos = strpos($html, 'class="lot-editor-layout lot-editor-layout--single"');
  $basicPos = strpos($html, '<h2>Basisinformatie</h2>');
  claim($publicationPos !== false && $layoutPos !== false && $basicPos !== false
      && $publicationPos < $basicPos && $layoutPos < $basicPos && str_contains($html,'<h2>Publicatie</h2>'),
      'Administrator sees publication even while creating a lot');

  // A concurrent snapshot/restore owns the MySQL lock: valid POST must
  // fail closed before either SQL or photo-file mutations.
  catalog_data_lock(db(), 0);
  try {
    [$status, $blockedBody] = request_page('/admin/kavel.php', [
      'csrf' => token($html), 'action' => 'save',
      'lot_number' => '876543', 'title' => 'Must not be inserted'
    ]);
    claim($status === 503 && !by_number(876543)
        && str_contains($blockedBody, 'tijdelijk bezig'),
        'T-051 concurrent backup lock rejects lot POST with HTTP 503 and no DB mutation');
  } finally {
    catalog_data_unlock(db());
  }

  claim(str_contains($html,'<h2>Publicatie</h2>') && str_contains($html, '<select name="category">')
      && str_contains($html,'>Moderne Kunst</option>') && str_contains($html,'>Oude Meesters</option>')
      && str_contains($html,'<select name="status">')
      && str_contains($html,'<select name="sale_location">'),
      'Administrator can choose publication status and sale location for a new lot');
  claim(str_contains($html, 'class="admin-logout-form"') && str_contains($html, 'action="/admin/logout.php"') && !str_contains($html, 'href="/admin/logout.php"'), 'Navigation uses a POST logout form, never a GET link');
  claim(!str_contains($html, 'Foto-import') && !str_contains($html, 'fotos-bulk.php'), 'Bulk photo import absent from admin navigation');
  [$status, $systemcheck] = request_page('/admin/systeemcheck.php');
  claim($status === 200 && !str_contains($systemcheck, 'Afgeschermde fotobulkmap') && !str_contains($systemcheck, 'bulk via SFTP'), 'System check no longer requires bulk photo import');
  [$status] = request_page('/admin/fotos-bulk.php');
  claim($status === 404, 'Old bulk photo import GET returns 404');
  $lotsBeforeBulk = lot_count();
  [$status] = request_page('/admin/fotos-bulk.php', ['action' => 'process', 'csrf' => 'unused']);
  claim($status === 404 && lot_count() === $lotsBeforeBulk, 'Old bulk photo import POST returns 404 without lot changes');
  $csrf = token($html);
  $invalid = [
    'csrf' => $csrf, 'action' => 'save', 'id' => '0',
    'lot_number' => '99', 'title' => 'Nieuwe titel <&>',
    'category' => 'Moderne Kunst', 'description' => 'Niet opgeslagen',
    'market_price' => '-1', 'starting_bid' => '100', 'donation_confirmed'=>'1', 'status' => 'published',
  ];
  [$status, $html] = request_page('/admin/kavel.php', $invalid);
  claim($status === 200 && str_contains($html,'Marktprijs: vul een geheel aantal euro’s in (zonder decimalen, maximaal 10 cijfers).'), 'Invalid market price rejected');
  claim(str_contains($html, 'value="Nieuwe titel &lt;&amp;&gt;"'), 'Submitted title restored and HTML escaped');
  claim(str_contains($html, 'name="market_price" value="-1"') && str_contains($html,'name="starting_bid" value="100"'), 'Submitted market price and starting bid restored');
  claim(lot_count() === 0, 'No new lot after invalid valuation');
  foreach (['12.50','12,50','1e2','+1'] as $wrongPrice) {
    $invalid['market_price']=$wrongPrice;
    [$status, $page] = request_page('/admin/kavel.php', $invalid);
    claim($status===200 && str_contains($page,'Marktprijs: vul een geheel aantal euro'), 'Decimal/exponent market price rejected: '.$wrongPrice);
    claim(lot_count()===0, 'Invalid price never writes a lot');
  }
  $invalid['market_price']='125';
  $invalid['starting_bid']='10.50';
  [$status, $page] = request_page('/admin/kavel.php', $invalid);
  claim($status===200 && str_contains($page,'Startbod: vul een geheel aantal euro'), 'Fractional starting bid rejected');
  claim(lot_count()===0, 'Fractional starting bid never writes a lot');

  db()->prepare("INSERT INTO lots (lot_number,title,description,details,status) VALUES (10,'Originele titel','','','draft')")->execute();
  $id = (int)by_number(10)['id'];

  // Isolated category CRUD: roles, rename propagation and deletion while in use.
  [$categoryStatus, $categoryPage] = request_page('/admin/categorieen.php');
  claim($categoryStatus === 200 && str_contains($categoryPage, 'Moderne Kunst')
      && str_contains($categoryPage, 'Oude Meesters'),
      'Administrator can manage the initial categories');
  $categoryCsrf = token($categoryPage);
  [$categoryStatus] = request_page('/admin/categorieen.php', [
      'csrf'=>$categoryCsrf, 'action'=>'add', 'name'=>'Tijdelijke categorie']);
  claim($categoryStatus === 303
      && (int)db()->query("SELECT COUNT(*) FROM lot_categories WHERE name='Tijdelijke categorie'")->fetchColumn() === 1,
      'Administrator adds a category');
  $tempId = (int)db()->query("SELECT id FROM lot_categories WHERE name='Tijdelijke categorie'")->fetchColumn();
  [$categoryStatus] = request_page('/admin/categorieen.php', [
      'csrf'=>$categoryCsrf, 'action'=>'rename', 'category_id'=>(string)$tempId, 'name'=>'Tijdelijke naam']);
  claim($categoryStatus === 303
      && (int)db()->query("SELECT COUNT(*) FROM lot_categories WHERE name='Tijdelijke naam'")->fetchColumn() === 1,
      'Administrator renames an unused category');
  db()->prepare('UPDATE lots SET category=? WHERE id=?')->execute(['Tijdelijke naam',$id]);
  [$categoryStatus, $categoryPage] = request_page('/admin/categorieen.php', [
      'csrf'=>$categoryCsrf, 'action'=>'delete', 'category_id'=>(string)$tempId]);
  claim($categoryStatus === 200 && str_contains($categoryPage, 'Verwijderen kan alleen')
      && str_contains($categoryPage, '1 kavel(s)')
      && str_contains($categoryPage, 'disabled title="Categorie is in gebruik"')
      && (int)db()->query("SELECT COUNT(*) FROM lot_categories WHERE id=$tempId")->fetchColumn() === 1,
      'Usage count is correct and deletion is refused while a lot uses the category');
  [$categoryStatus] = request_page('/admin/categorieen.php', [
      'csrf'=>$categoryCsrf, 'action'=>'rename', 'category_id'=>(string)$tempId, 'name'=>'Categorie hernoemd']);
  claim($categoryStatus === 303 && by_number(10)['category'] === 'Categorie hernoemd',
      'Renaming a category propagates to linked lots');
  db()->prepare('UPDATE lots SET category=? WHERE id=?')->execute(['',$id]);
  [$categoryStatus] = request_page('/admin/categorieen.php', [
      'csrf'=>$categoryCsrf, 'action'=>'delete', 'category_id'=>(string)$tempId]);
  claim($categoryStatus === 303
      && (int)db()->query("SELECT COUNT(*) FROM lot_categories WHERE id=$tempId")->fetchColumn() === 0,
      'Unused category can be deleted');
  $invalid['id'] = (string)$id; $invalid['lot_number'] = '10'; $invalid['title']='Gewijzigde maar niet opgeslagen titel';
  // No effective change must never advance either the explicit audit or MySQL updated_at.
  $priorEditor=(int)db()->query("SELECT id FROM admins WHERE email='ci-admin@example.invalid'")->fetchColumn();
  db()->prepare("UPDATE lots SET updated_at='2020-01-01 00:00:00',
    last_edited_at='2020-01-01 00:00:00',last_edited_by_admin_id=? WHERE id=?")
    ->execute([$priorEditor,$id]);
  [$noopFormStatus,$noopForm]=request_page('/admin/kavel.php?id='.$id);
  [$noopStatus, , $noopRedirect] = request_page('/admin/kavel.php?id='.$id, [
    'csrf'=>token($noopForm),'action'=>'save','id'=>(string)$id,
    'lot_number'=>'10','title'=>'Originele titel','category'=>'','description'=>'','details'=>'',
    'market_price'=>'','starting_bid'=>'','auction_only'=>'0','seller_id'=>'',
    'status'=>'draft','sale_location'=>'markt','donation_confirmed'=>'1'
  ]);
  $noopRow=by_number(10);
  claim($noopStatus===303 && $noopRedirect==='/admin/index.php' && $noopRow['last_edited_at']==='2020-01-01 00:00:00'
    && (int)$noopRow['last_edited_by_admin_id']===$priorEditor
    && $noopRow['updated_at']==='2020-01-01 00:00:00',
    'Unchanged lot save does not create edit audit or advance updated_at');
  [$changedStatus, , $changedRedirect] = request_page('/admin/kavel.php?id='.$id, [
    'csrf'=>token($noopForm),'action'=>'save','id'=>(string)$id,
    'lot_number'=>'10','title'=>'Werkelijk gewijzigd','category'=>'','description'=>'','details'=>'',
    'market_price'=>'','starting_bid'=>'','seller_id'=>'',
    'status'=>'draft','sale_location'=>'markt','donation_confirmed'=>'1'
  ]);
  $changedLot=by_number(10);
  $actorId=(int)db()->query("SELECT id FROM admins WHERE email='ci-admin@example.invalid'")->fetchColumn();
  claim($changedStatus===303 && $changedRedirect==='/admin/index.php' && $changedLot['title']==='Werkelijk gewijzigd'
    && (int)$changedLot['last_edited_by_admin_id']===$actorId
    && $changedLot['last_edited_at']!==null,
    'Real lot metadata edit records the authenticated editor and time');
  db()->prepare("UPDATE lots SET last_edited_at='2020-01-02 00:00:00' WHERE id=?")->execute([$id]);
  [$repeatStatus] = request_page('/admin/kavel.php?id='.$id, [
    'csrf'=>token($noopForm),'action'=>'save','id'=>(string)$id,
    'lot_number'=>'10','title'=>'Werkelijk gewijzigd','category'=>'','description'=>'','details'=>'',
    'market_price'=>'','starting_bid'=>'','seller_id'=>'',
    'status'=>'draft','sale_location'=>'markt','donation_confirmed'=>'1'
  ]);
  claim($repeatStatus===303 && by_number(10)['last_edited_at']==='2020-01-02 00:00:00',
    'Saving an unchanged edited lot keeps last-edit audit unchanged');
  db()->prepare('UPDATE lots SET title=? WHERE id=?')->execute(['Originele titel',$id]);
  [$status, $existingLayout] = request_page('/admin/kavel.php?id=' . $id);
  claim(!str_contains($existingLayout, '<h2>Kavelinformatie</h2>')
      && !str_contains($existingLayout, 'class="lot-editor-side"')
      && str_contains($existingLayout, 'class="lot-editor-layout lot-editor-layout--single"'),
    'Existing lot has no redundant information card or unused side column');

  claim($status === 200
      && str_contains($existingLayout, 'class="lot-editor-card lot-editor-publication"')
      && strpos($existingLayout, '<h2>Publicatie</h2>') < strpos($existingLayout, '<h2>Basisinformatie</h2>')
      && substr_count($existingLayout, '<h2>Publicatie</h2>') === 1,
      'Existing lot publication appears once before basic information');
  $editPhotoPos = strpos($existingLayout, 'id="lot-photo-grid"');
  $editActionsPos = strrpos($existingLayout, 'class="lot-editor-bottom"');
  claim($status === 200 && $editPhotoPos !== false && $editActionsPos !== false
      && $editActionsPos > $editPhotoPos
      && substr_count($existingLayout, '>Wijzigingen opslaan</button>') === 2
      && str_contains($existingLayout, 'class="secondary lot-editor-cancel"')
      && str_contains($existingLayout, 'button form="lot-editor-form" class="primary" type="submit">Wijzigingen opslaan</button>'),
    'Edit lot top cancel and save label, bottom actions below photo gallery');
  [$status, $html] = request_page('/admin/kavel.php?id=' . $id, $invalid);
  claim($status === 200 && str_contains($html, 'value="Gewijzigde maar niet opgeslagen titel"'), 'Edit error retains changed title');
  claim(by_number(10)['title'] === 'Originele titel', 'Invalid edit did not change saved title');

  $invalid['id'] = '0'; $invalid['market_price'] = '10'; $invalid['starting_bid'] = '20';
  $invalid['title'] = 'Dubbel lotnummer & tekst';
  [$status, $html] = request_page('/admin/kavel.php', $invalid);
  claim($status === 200 && str_contains($html,'lotnummer is al uitgegeven'), 'Duplicate lot number rejected');
  claim(str_contains($html,'value="Dubbel lotnummer &amp; tekst"'), 'Duplicate error retains submitted title');
  claim(lot_count() === 1, 'Duplicate did not create lot');

  file_put_contents($fixtures . '/big.txt', str_repeat('x', 2200));
  $valid = [
    'csrf' => $csrf, 'action' => 'save', 'id' => '0', 'lot_number' => '20',
    'title' => 'Upload te groot', 'category' => 'Moderne Kunst',
    'description' => '', 'details' => '', 'estimate_min' => '', 'estimate_max' => '', 'status' => 'draft',
  ];
  $big = $valid;
  $big['photos[0]'] = new CURLFile($fixtures . '/big.txt', 'text/plain', 'big.txt');
  [$status, $html] = request_page('/admin/kavel.php', $big, true);
  claim($status === 200 && str_contains($html,'Foto-upload mislukt; het kavel is niet opgeslagen'), 'Upload status rejected before SQL');
  claim(!by_number(20), 'Oversize upload did not create lot');

  // A valid 32x32 PNG exercises the positive image path on temporary CI storage.
  $image = imagecreatetruecolor(32, 32);
  imagefill($image, 0, 0, imagecolorallocate($image, 35, 80, 105));
  imagepng($image, $fixtures . '/valid.png');
  imagedestroy($image);
  $small = $valid;
  $small['title'] = 'Geldig fotokavel';
  $small['seller_id']=(string)$sellerLinkId;
  $small['photos[0]'] = new CURLFile($fixtures . '/valid.png', 'image/png', 'valid.png');
  [$status, , $newLotRedirect] = request_page('/admin/kavel.php', $small, true);
  claim($status === 303 && $newLotRedirect === '/admin/index.php'
    && (bool)by_number(20), 'Successful new lot save returns to overview and persists photo');
  claim((int)by_number(20)['seller_id']===$sellerLinkId, 'New lot is linked to its private seller');
  [$status, $lotsWithSeller] = request_page('/admin/index.php');
  claim($status===200 && str_contains($lotsWithSeller,'<th scope="col">Verkoper</th>')
    && str_contains($lotsWithSeller,'class="dashboard-seller">Kavelverkoper Demo</td>'),
    'Admin lots overview displays linked seller name');
  [$mineStatus, $minePage] = request_page('/admin/index.php?mine=1');
  claim($mineStatus===200
      && str_contains($minePage, '<h2 id="dashboard-lots-title">Mijn kavels</h2>')
      && str_contains($minePage, 'Geldig fotokavel')
      && !str_contains($minePage, 'Originele titel')
      && str_contains($minePage, 'name="mine" value="1"')
      && str_contains($minePage, 'Filter het volledige overzicht')
      && preg_match('/class="dashboard-scope".*aria-label="Catalogusstatistieken"/s', $minePage)===1
      && str_contains($minePage, 'dashboard-scope-option is-selected')
      && str_contains($minePage, '>Alle kavels</strong>'),
    'Global Mijn kavels filter is above all dashboard tiles and filters table by creator');
  claim(preg_match('~<small>TOTAAL</small><div>\s*<strong>1</strong>\s+kavel\s*</div>~', $minePage)===1
      && !str_contains($minePage, '<strong>0</strong>'),
    'Dashboard shows one own lot and omits zero-count tiles');
  claim(str_contains($minePage, '/admin/index.php?status=draft&amp;mine=1')
      && !str_contains($minePage, '/admin/index.php?photos=none&amp;mine=1'),
    'Available tile links preserve creator scope and zero-count tile links are omitted');
  [$mineNoPhotoStatus, $mineNoPhotoPage] = request_page('/admin/index.php?mine=1&photos=none');
  claim($mineNoPhotoStatus===200
      && str_contains($mineNoPhotoPage, 'data-dashboard-result-count>0 resultaten</span>')
      && !str_contains($mineNoPhotoPage, 'Geldig fotokavel'),
    'No-photo tile shows only own unphotographed lots when global filter is on');
  [$mineSearchStatus, $mineSearchPage] = request_page('/admin/index.php?mine=1&q=Geldig');
  claim($mineSearchStatus===200 && str_contains($mineSearchPage, 'Geldig fotokavel')
      && str_contains($mineSearchPage, 'name="mine" value="1"'),
    'Mijn kavels remains active while searching');
  [$sellerStatus, $sellerBlocked] = request_page('/admin/verkopers.php', [
    'csrf'=>$sellerCsrf,'action'=>'delete','seller_id'=>(string)$sellerLinkId
  ]);
  claim($sellerStatus===200 && str_contains($sellerBlocked, 'Verwijder eerst de koppeling')
    && (int)db()->query("SELECT COUNT(*) FROM lot_sellers WHERE id=$sellerLinkId")->fetchColumn()===1,
    'Cannot delete a seller used by an existing lot');
  $st = db()->prepare('SELECT path FROM lot_images WHERE lot_id=?');
  $st->execute([(int)by_number(20)['id']]);
  $imagePath = (string)$st->fetchColumn();
  claim($imagePath !== '' && is_file(dirname(__DIR__) . '/catalogus-public/' . $imagePath), 'Photo DB and file linked');
  // Regression: adding photos to an EXISTING lot through the real HTTP endpoint,
  // then saving the lot's other fields, must preserve the DB rows and physical files.
  $existingLotId = (int)by_number(20)['id'];
  $storedPhotoPaths = [$imagePath];
  [$status, $existingEditor] = request_page('/admin/kavel.php?id='.$existingLotId);
  claim($status === 200 && str_contains($existingEditor, 'lot-photo-upload-form'),
    'Existing lot editor exposes the independent photo upload form');
  for ($expectedCount = 2; $expectedCount <= 3; ++$expectedCount) {
    [$status, $json] = request_page('/admin/kavel.php?id='.$existingLotId, [
      'csrf' => token($existingEditor), 'action' => 'add-photo', 'id' => (string)$existingLotId,
      'photos[0]' => new CURLFile($fixtures . '/valid.png', 'image/png', 'extra-'.$expectedCount.'.png'),
    ], true, ['Accept: application/json']);
    $payload = json_decode($json, true);
    claim($status === 200 && is_array($payload) && ($payload['ok'] ?? false) === true
        && (int)($payload['count'] ?? 0) === $expectedCount
        && (int)($payload['photo_id'] ?? 0) > 0,
      'Existing lot accepts photo '.$expectedCount.' and confirms persisted count');
    $photoRows = db()->prepare('SELECT path FROM lot_images WHERE lot_id=? ORDER BY id');
    $photoRows->execute([$existingLotId]);
    $storedPhotoPaths = $photoRows->fetchAll(PDO::FETCH_COLUMN);
    claim(count($storedPhotoPaths) === $expectedCount
        && count(array_filter($storedPhotoPaths, static fn($path) =>
          is_file(dirname(__DIR__) . '/catalogus-public/' . $path))) === $expectedCount,
      'Existing lot image rows and files persist after photo '.$expectedCount);
    [$status, $existingEditor] = request_page('/admin/kavel.php?id='.$existingLotId);
    claim($status === 200 && substr_count($existingEditor, 'alt="Kavelfoto"') === $expectedCount,
      'Existing lot renders all saved photos after reopening');
  }
  [$status, $limitJson] = request_page('/admin/kavel.php?id='.$existingLotId, [
    'csrf' => token($existingEditor), 'action' => 'add-photo', 'id' => (string)$existingLotId,
    'photos[0]' => new CURLFile($fixtures . '/valid.png', 'image/png', 'fourth.png'),
  ], true, ['Accept: application/json']);
  $limitResult = json_decode($limitJson, true);
  claim($status === 422 && ($limitResult['ok'] ?? null) === false
      && str_contains((string)($limitResult['error'] ?? ''), 'Maximaal 3'),
    'Existing lot refuses a fourth photo via the actual upload endpoint');
  [$status] = request_page('/admin/kavel.php?id='.$existingLotId, [
    'csrf' => token($existingEditor), 'action' => 'save', 'id' => (string)$existingLotId,
    'lot_number' => '20', 'title' => 'Kavel bijgewerkt na foto-upload',
    'category' => 'Moderne Kunst', 'sale_location' => 'markt', 'status' => 'draft',
  ]);
  claim($status === 303 && by_number(20)['title'] === 'Kavel bijgewerkt na foto-upload',
    'Saving existing lot data succeeds after photo uploads');
  $photoRows = db()->prepare('SELECT path FROM lot_images WHERE lot_id=? ORDER BY id');
  $photoRows->execute([$existingLotId]);
  $savedAfterEdit = $photoRows->fetchAll(PDO::FETCH_COLUMN);
  [$status, $reopened] = request_page('/admin/kavel.php?id='.$existingLotId);
  claim($status === 200 && $savedAfterEdit === $storedPhotoPaths
      && substr_count($reopened, 'alt="Kavelfoto"') === 3
      && count(array_filter($savedAfterEdit, static fn($path) =>
        is_file(dirname(__DIR__) . '/catalogus-public/' . $path))) === 3,
    'All three photos survive lot save and editor reopen');
  // Only remove image files created by this disposable localhost test.
  foreach ($storedPhotoPaths as $storedPhotoPath) {
    @unlink(dirname(__DIR__) . '/catalogus-public/' . $storedPhotoPath);
  }

  $bad = $valid;
  $bad['lot_number'] = '30'; $bad['title'] = 'Inhoud geen foto';
  file_put_contents($fixtures . '/bad.txt','invalid image bytes');
  $bad['photos[0]'] = new CURLFile($fixtures . '/bad.txt', 'image/png', 'bad.png');
  [$status, , $partialRedirect] = request_page('/admin/kavel.php', $bad, true);
  claim($status === 303
      && $partialRedirect === '/admin/kavel.php?id='.(int)by_number(30)['id']
      && (bool)by_number(30),
    'Partial photo failure stays on saved lot editor to show warning');
  [$status, $html] = request_page('/admin/kavel.php?id=' . by_number(30)['id']);
  claim($status === 200 && str_contains($html,'Foto’s opgeslagen (0/1)')
    && str_contains($html,'Upload niet bevestigd voor: bad.png')
    && str_contains($html,'voeg alleen ontbrekende foto’s opnieuw toe'),
    'Partial save shows confirmed photo count, failed file and safe retry guidance');

  // T-039B: partial batch saves must keep every confirmed photo, name the failed
  // file, and permit a deliberate retry. Real storage errors and SQL failures
  // are injected only into this disposable localhost/MySQL fixture.
  $batchUploadRoot = dirname(__DIR__) . '/catalogus-public/uploads/' . date('Y/m');
  for ($failureMode=0; $failureMode<2; ++$failureMode) {
    for ($failedAt=0; $failedAt<3; ++$failedAt) {
      $batchNumber=920100 + 10*$failureMode + $failedAt;
      $photoNames=[];
      $batch=[
        'csrf'=>$csrf, 'action'=>'save','id'=>'0',
        'lot_number'=>(string)$batchNumber, 'title'=>'Batch photo failure '.$batchNumber,
        'category'=>'Moderne Kunst','seller_id'=>(string)$sellerLinkId,'status'=>'draft'
      ];
      for ($photoIndex=0; $photoIndex<3; ++$photoIndex) {
        $photoNames[]='batch-'.$batchNumber.'-'.($photoIndex+1).'.png';
        $fixture=($failureMode===0 && $photoIndex===$failedAt) ? '/bad.txt' : '/valid.png';
        $batch['photos['.$photoIndex.']']=new CURLFile(
          $fixtures.$fixture,'image/png',$photoNames[$photoIndex]);
      }
      $beforeFiles=glob($batchUploadRoot.'/*.webp') ?: [];
      if ($failureMode===1) {
        $rejectOrder=100+$failedAt;
        db()->exec('DROP TRIGGER IF EXISTS ci_reject_lot_batch_photo');
        db()->exec("CREATE TRIGGER ci_reject_lot_batch_photo BEFORE INSERT ON lot_images
          FOR EACH ROW BEGIN
            IF NEW.sort_order = {$rejectOrder} THEN
              SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CI forced image INSERT error';
            END IF;
          END");
      }
      try {
        [$batchStatus,, $batchRedirect]=request_page('/admin/kavel.php',$batch,true);
      } finally {
        if ($failureMode===1) db()->exec('DROP TRIGGER IF EXISTS ci_reject_lot_batch_photo');
      }
      $savedLot=by_number($batchNumber);
      claim($batchStatus===303 && (bool)$savedLot
        && $batchRedirect==='/admin/kavel.php?id='.(int)$savedLot['id'],
        'T-039B partial batch persists lot and opens editor (mode '.$failureMode.', failed photo '.($failedAt+1).')');
      $savedId=(int)$savedLot['id'];
      $rows=db()->prepare('SELECT path FROM lot_images WHERE lot_id=? ORDER BY id');
      $rows->execute([$savedId]);
      $savedPaths=$rows->fetchAll(PDO::FETCH_COLUMN);
      $savedFiles=array_map(static fn($path) => dirname(__DIR__).'/catalogus-public/'.$path, $savedPaths);
      $newFiles=array_values(array_diff(glob($batchUploadRoot.'/*.webp') ?: [], $beforeFiles));
      claim(count($savedPaths)===2 && count($newFiles)===2
        && count(array_intersect($savedFiles,$newFiles))===2
        && count(array_unique($savedPaths))===2,
        'T-039B only two DB rows/files remain, no SQL-failure orphan (mode '.$failureMode.', photo '.($failedAt+1).')');

      [$pageStatus,$batchEditor]=request_page('/admin/kavel.php?id='.$savedId);
      $correctNames=true;
      foreach ($photoNames as $photoIndex=>$photoName) {
        if ($photoIndex!==$failedAt && !str_contains($batchEditor,$photoName)) $correctNames=false;
      }
      claim($pageStatus===200 && str_contains($batchEditor,'Foto’s opgeslagen (2/3)')
        && str_contains($batchEditor,'Upload niet bevestigd voor: '.$photoNames[$failedAt])
        && str_contains($batchEditor,'voeg alleen ontbrekende foto’s opnieuw toe')
        && $correctNames && substr_count($batchEditor,'alt="Kavelfoto"')===2,
        'T-039B success/failure names and two real saved images visible (mode '.$failureMode.', photo '.($failedAt+1).')');

      // Explicit retry of the missing third slot, never an automatic blind retry.
      [$retryStatus,$retryBody]=request_page('/admin/kavel.php?id='.$savedId,[
        'csrf'=>token($batchEditor),'action'=>'add-photo','id'=>(string)$savedId,
        'photos[0]'=>new CURLFile($fixtures.'/valid.png','image/png','retry-'.$batchNumber.'.png')
      ],true,['Accept: application/json']);
      $retry=json_decode($retryBody,true);
      $rows->execute([$savedId]);
      $finalPaths=$rows->fetchAll(PDO::FETCH_COLUMN);
      claim($retryStatus===200 && ($retry['ok']??null)===true
        && (int)($retry['count']??0)===3 && count($finalPaths)===3
        && count(array_unique($finalPaths))===3
        && count(array_filter($finalPaths,static fn($path)=>
          is_file(dirname(__DIR__).'/catalogus-public/'.$path)))===3,
        'T-039B manual retry fills only missing photo slot (mode '.$failureMode.', photo '.($failedAt+1).')');
      // The fixture is disposable; clean DB rows before unlinking only its own files.
      db()->prepare('DELETE FROM lots WHERE id=?')->execute([$savedId]);
      foreach ($finalPaths as $path) @unlink(dirname(__DIR__).'/catalogus-public/'.$path);
    }
  }

  // If the image INSERT succeeds but its subsequent audit UPDATE fails,
  // the user must not be told to retry that already persisted photo.
  $auditNumber=920130;
  db()->exec('DROP TRIGGER IF EXISTS ci_reject_lot_photo_audit');
  db()->exec("CREATE TRIGGER ci_reject_lot_photo_audit BEFORE UPDATE ON lots
    FOR EACH ROW BEGIN
      IF OLD.lot_number = {$auditNumber} THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CI forced lot audit error';
      END IF;
    END");
  try {
    [$auditStatus,, $auditRedirect]=request_page('/admin/kavel.php',[
      'csrf'=>$csrf,'action'=>'save','id'=>'0','lot_number'=>(string)$auditNumber,
      'title'=>'Audit failure after photo insert','seller_id'=>(string)$sellerLinkId,
      'photos[0]'=>new CURLFile($fixtures.'/valid.png','image/png','audit-saved.png')
    ],true);
  } finally {
    db()->exec('DROP TRIGGER IF EXISTS ci_reject_lot_photo_audit');
  }
  $auditLot=by_number($auditNumber);
  claim($auditStatus===303 && (bool)$auditLot
    && $auditRedirect==='/admin/kavel.php?id='.(int)$auditLot['id'],
    'T-039B audit failure keeps saved lot on editor');
  $auditPhotoSt=db()->prepare('SELECT path FROM lot_images WHERE lot_id=?');
  $auditPhotoSt->execute([(int)$auditLot['id']]);
  $auditPhotoPath=(string)$auditPhotoSt->fetchColumn();
  [$auditEditorStatus,$auditEditor]=request_page('/admin/kavel.php?id='.(int)$auditLot['id']);
  claim($auditEditorStatus===200 && str_contains($auditEditor,'Foto’s opgeslagen (1/1): audit-saved.png')
    && str_contains($auditEditor,'De bewerkingsgeschiedenis kon niet worden bijgewerkt')
    && !str_contains($auditEditor,'Upload niet bevestigd voor:')
    && $auditPhotoPath!=='' && is_file(dirname(__DIR__).'/catalogus-public/'.$auditPhotoPath),
    'T-039B audit write failure does not report stored image as failed');
  db()->prepare('DELETE FROM lots WHERE id=?')->execute([(int)$auditLot['id']]);
  @unlink(dirname(__DIR__).'/catalogus-public/'.$auditPhotoPath);

  [$status] = request_page('/admin/import.php', ['action'=>'save']);
  claim($status === 404, 'CSV import stays disabled');
  [$status] = request_page('/admin/kavel.php', [
    'action'=>'save', 'lot_number'=>'40', 'title'=>'No csrf'
  ]);
  claim($status === 403 && !by_number(40), 'CSRF rejection and no write');

  // Auction numbers are unique and monotonically assigned in the isolated MySQL fixture.
  [$status, $form] = request_page('/admin/kavel.php');
  claim($status === 200 && str_contains($form, 'name="sale_location"'), 'New lot exposes sale-location choice to administrator');
  [$status] = request_page('/admin/kavel.php', [
    'csrf'=>token($form), 'action'=>'save', 'lot_number'=>'301',
    'title'=>'Auction one'
  ]);
  claim($status===303 && by_number(301)['sale_location']==='markt' && by_number(301)['auction_number']===null,
    'New lot defaults to Markt if no sale location was selected');
  [$status, $form] = request_page('/admin/kavel.php?id='.(int)by_number(301)['id']);
  [$status] = request_page('/admin/kavel.php?id='.(int)by_number(301)['id'], [
    'csrf'=>token($form), 'action'=>'save', 'id'=>(string)by_number(301)['id'],
    'lot_number'=>'301', 'title'=>'Auction one', 'sale_location'=>'veiling'
  ]);
  claim($status===303 && (int)by_number(301)['auction_number']===1,
    'First auction assignment after creation starts at 1');
  [$status, $form] = request_page('/admin/kavel.php');
  [$status] = request_page('/admin/kavel.php', [
    'csrf'=>token($form), 'action'=>'save', 'lot_number'=>'302',
    'title'=>'Auction two'
  ]);
  claim($status===303 && by_number(302)['auction_number']===null,
    'Second lot also starts on Markt');
  [$status, $form] = request_page('/admin/kavel.php?id='.(int)by_number(302)['id']);
  [$status] = request_page('/admin/kavel.php?id='.(int)by_number(302)['id'], [
    'csrf'=>token($form), 'action'=>'save', 'id'=>(string)by_number(302)['id'],
    'lot_number'=>'302', 'title'=>'Auction two', 'sale_location'=>'veiling'
  ]);
  claim($status===303 && (int)by_number(302)['auction_number']===2,
    'Second auction number increments after assignment');
  // Reordering changes both the moved lot and every shifted lot: audit both.
  $auctionAuditActor=(int)db()->query("SELECT id FROM admins WHERE email='ci-admin@example.invalid'")->fetchColumn();
  db()->exec("UPDATE lots SET last_edited_at='2020-01-01 00:00:00' WHERE lot_number IN (301,302)");
  [$orderPageStatus,$orderPage]=request_page('/admin/veiling-organisatie.php');
  claim($orderPageStatus===200
    && preg_match('/name="order_version" value="([a-f0-9]{64})"/',$orderPage,$orderMatch)===1,
    'Auction order editor exposes a consistent version token');
  [$moveStatus]=request_page('/admin/veiling-organisatie.php',[
    'csrf'=>token($orderPage),'lot_id'=>(string)by_number(302)['id'],
    'position'=>'1','order_version'=>$orderMatch[1]
  ]);
  $moved=by_number(302);
  $shifted=by_number(301);
  claim($moveStatus===303 && (int)$moved['auction_number']===1
    && (int)$shifted['auction_number']===2
    && (int)$moved['last_edited_by_admin_id']===$auctionAuditActor
    && (int)$shifted['last_edited_by_admin_id']===$auctionAuditActor
    && $moved['last_edited_at']!=='2020-01-01 00:00:00'
    && $shifted['last_edited_at']!=='2020-01-01 00:00:00',
    'Moved and shifted auction numbers both record a real last editor and time');
  db()->exec("UPDATE lots SET last_edited_at='2020-01-02 00:00:00' WHERE lot_number IN (301,302)");
  [$noMovePageStatus,$noMovePage]=request_page('/admin/veiling-organisatie.php');
  claim($noMovePageStatus===200
    && preg_match('/name="order_version" value="([a-f0-9]{64})"/',$noMovePage,$noMoveMatch)===1,
    'Auction order version available for no-op validation');
  [$samePositionStatus]=request_page('/admin/veiling-organisatie.php',[
    'csrf'=>token($noMovePage),'lot_id'=>(string)by_number(302)['id'],
    'position'=>'1','order_version'=>$noMoveMatch[1]
  ]);
  claim($samePositionStatus===303
    && by_number(301)['last_edited_at']==='2020-01-02 00:00:00'
    && by_number(302)['last_edited_at']==='2020-01-02 00:00:00',
    'Saving unchanged auction order does not advance lot audit');
  [$restorePageStatus,$restorePage]=request_page('/admin/veiling-organisatie.php');
  claim($restorePageStatus===200
    && preg_match('/name="order_version" value="([a-f0-9]{64})"/',$restorePage,$restoreMatch)===1,
    'Auction order version available for restoring synthetic order');
  [$restoreStatus]=request_page('/admin/veiling-organisatie.php',[
    'csrf'=>token($restorePage),'lot_id'=>(string)by_number(301)['id'],
    'position'=>'1','order_version'=>$restoreMatch[1]
  ]);
  claim($restoreStatus===303 && (int)by_number(301)['auction_number']===1
    && (int)by_number(302)['auction_number']===2,
    'Restoring test auction order maintains consistent numbering');
  $auctionId=(int)by_number(301)['id'];
  [$status, $form] = request_page('/admin/kavel.php?id='.$auctionId);
  [$status] = request_page('/admin/kavel.php?id='.$auctionId, [
    'csrf'=>token($form), 'action'=>'save','id'=>(string)$auctionId,
    'lot_number'=>'301','title'=>'Auction one', 'sale_location'=>'markt'
  ]);
  claim($status===303 && by_number(301)['auction_number']===null &&
    by_number(301)['sale_location']==='markt' &&
    (int)by_number(302)['auction_number']===1,
    'Market reassignment clears auction number and closes the gap');
  [$status, $form] = request_page('/admin/kavel.php?id='.$auctionId);
  [$status] = request_page('/admin/kavel.php?id='.$auctionId, [
    'csrf'=>token($form), 'action'=>'save','id'=>(string)$auctionId,
    'lot_number'=>'301','title'=>'Auction one', 'sale_location'=>'veiling'
  ]);
  claim($status===303 && (int)by_number(301)['auction_number']===2,
    'Returning to auction gets next available number');
  try {
    db()->exec("UPDATE lots SET auction_number=2 WHERE lot_number=302");
    claim(false,'Database unique constraint must reject duplicate auction number');
  } catch (PDOException $e) {
    claim($e->getCode()==='23000','Database rejects duplicate auction number');
  }

  // Auction lots may be sold, but must move to market in a separate save before cancellation.
  [$httpStatus, $editor] = request_page('/admin/kavel.php?id='.$auctionId);
  [$httpStatus] = request_page('/admin/kavel.php?id='.$auctionId, [
    'csrf'=>token($editor), 'action'=>'save', 'id'=>(string)$auctionId,
    'lot_number'=>'301', 'title'=>'Auction one', 'sale_location'=>'veiling', 'status'=>'sold'
  ]);
  claim($httpStatus===303 && by_number(301)['status']==='sold', 'Auction lot may be sold');
  [$httpStatus, $editor] = request_page('/admin/kavel.php?id='.$auctionId);
  [$httpStatus, $body] = request_page('/admin/kavel.php?id='.$auctionId, [
    'csrf'=>token($editor), 'action'=>'save', 'id'=>(string)$auctionId,
    'lot_number'=>'301', 'title'=>'Blocked cancel', 'sale_location'=>'veiling', 'status'=>'canceled'
  ]);
  claim($httpStatus===200 && str_contains($body,'eerst afzonderlijk over naar Markt') &&
    str_contains($body, 'id="lot-cancel-warning"') && str_contains($body, 'Annuleren niet mogelijk') &&
    by_number(301)['status']==='sold' && by_number(301)['title']==='Auction one',
    'Auction lot cannot be canceled');
  [$httpStatus, $editor] = request_page('/admin/kavel.php?id='.$auctionId);
  [$httpStatus, $body] = request_page('/admin/kavel.php?id='.$auctionId, [
    'csrf'=>token($editor), 'action'=>'save', 'id'=>(string)$auctionId,
    'lot_number'=>'301', 'title'=>'Blocked combined cancel', 'sale_location'=>'markt', 'status'=>'canceled'
  ]);
  claim($httpStatus===200 && str_contains($body,'eerst afzonderlijk over naar Markt') &&
    str_contains($body, 'id="lot-cancel-warning"') && str_contains($body, 'Annuleren niet mogelijk') &&
    by_number(301)['sale_location']==='veiling' && by_number(301)['status']==='sold',
    'Cannot bypass two-step flow by combining transfer and cancel');
  [$httpStatus, $editor] = request_page('/admin/kavel.php?id='.$auctionId);
  [$httpStatus] = request_page('/admin/kavel.php?id='.$auctionId, [
    'csrf'=>token($editor), 'action'=>'save', 'id'=>(string)$auctionId,
    'lot_number'=>'301', 'title'=>'Auction one', 'sale_location'=>'markt', 'status'=>'published'
  ]);
  claim($httpStatus===303 && by_number(301)['sale_location']==='markt' &&
    by_number(301)['auction_number']===null && (int)by_number(302)['auction_number']===1,
    'Separate market transfer clears auction number and compacts sequence');
  [$httpStatus, $editor] = request_page('/admin/kavel.php?id='.$auctionId);
  [$httpStatus] = request_page('/admin/kavel.php?id='.$auctionId, [
    'csrf'=>token($editor), 'action'=>'save', 'id'=>(string)$auctionId,
    'lot_number'=>'301', 'title'=>'Auction one', 'sale_location'=>'markt', 'status'=>'canceled'
  ]);
  claim($httpStatus===303 && by_number(301)['status']==='canceled' &&
    by_number(301)['auction_number']===null, 'Market lot can be canceled after transfer');
  [$httpStatus, $editor] = request_page('/admin/kavel.php?id='.$auctionId);
  claim($httpStatus===200 && str_contains($editor,'value="canceled" selected'),
    'Canceled market status shown after reload');

  [$regularStatus,$regularPage]=request_page('/admin/index.php?q=301');
  [$canceledStatus,$canceledPage]=request_page('/admin/index.php?status=canceled&q=301');
  $canceledRow='id="dashboard-lot-'.$auctionId.'"';
  claim($regularStatus===200 && $canceledStatus===200
      && !str_contains($regularPage,$canceledRow) && str_contains($canceledPage,$canceledRow),
    'Canceled lot appears only in the canceled dashboard view');

  // Role and ownership checks against the real HTTP endpoint and isolated database.
  $actor = (int)db()->query("SELECT id FROM admins WHERE email='ci-admin@example.invalid'")->fetchColumn();
  db()->prepare("INSERT INTO lots (lot_number,title,description,details,status,created_by_admin_id) VALUES (401,'Own draft','','','draft',?)")->execute([$actor]);
  db()->exec("INSERT INTO lots (lot_number,title,description,details,status,created_by_admin_id) VALUES (402,'Other draft','','','draft',99999)");
  db()->prepare("INSERT INTO lots (lot_number,title,description,details,status,created_by_admin_id) VALUES (403,'Own published','','','published',?)")->execute([$actor]);
  // Publication readiness is independent of the actual publication state.
  // Use existing disposable CI lots; restore edited description fields afterwards.
  $rowById = static function (string $html, int $id): string {
    $needle = '<tr id="dashboard-lot-'.$id.'">';
    $start = strpos($html, $needle);
    if ($start === false) throw new RuntimeException('Kavelrij ontbreekt: '.$id);
    $end = strpos($html, '</tr>', $start);
    return substr($html, $start, $end - $start);
  };
  $emptyLotId = (int)by_number(401)['id'];
  [$readyPageStatus, $readyPage] = request_page('/admin/index.php');
  claim($readyPageStatus===200
      && str_contains($readyPage, '<th scope="col">Klaar om te publiceren</th>')
      && str_contains($rowById($readyPage, $emptyLotId), 'lot-readiness is-empty')
      && str_contains($rowById($readyPage, $emptyLotId), 'Foto en beschrijving ontbreken'),
    'Kavel zonder foto en beschrijving toont rode gereedheidsbadge');
  db()->prepare("UPDATE lots SET description='Fictieve beschrijving' WHERE id=?")->execute([$emptyLotId]);
  [$partialPageStatus, $partialPage] = request_page('/admin/index.php');
  claim($partialPageStatus===200
      && str_contains($rowById($partialPage, $emptyLotId), 'lot-readiness is-partial'),
    'Alleen een beschrijving toont oranje gereedheidsbadge');
  db()->prepare("UPDATE lots SET description='' WHERE id=?")->execute([$emptyLotId]);
  $photoLot = by_number(20);
  claim((bool)$photoLot, 'Bestaand fictief kavel met foto voor gereedheidstest');
  $photoLotId = (int)$photoLot['id'];
  $photoCountStmt=db()->prepare('SELECT COUNT(*) FROM lot_images WHERE lot_id=?');
  $photoCountStmt->execute([$photoLotId]);
  claim((int)$photoCountStmt->fetchColumn()>0, 'Gereedheidstest gebruikt een opgeslagen kavelfoto');
  $readinessUpdate=db()->prepare('UPDATE lots SET description=?,subtitle=?,details=? WHERE id=?');
  $readinessUpdate->execute(['Fictieve beschrijving','','',$photoLotId]);
  [$basicStatus, $basicPage] = request_page('/admin/index.php?q=20');
  claim($basicStatus===200
      && str_contains($rowById($basicPage, $photoLotId), 'lot-readiness is-basic')
      && str_contains($rowById($basicPage, $photoLotId), 'Basis compleet'),
    'Foto plus beschrijving toont lichtgroen, zonder verplichte aanvullende velden');
  $readinessUpdate->execute(['Fictieve beschrijving','Fictieve ondertitel','Fictieve details',$photoLotId]);
  [$completeStatus, $completePage] = request_page('/admin/index.php?q=20');
  claim($completeStatus===200
      && str_contains($rowById($completePage, $photoLotId), 'lot-readiness is-complete')
      && str_contains($rowById($completePage, $photoLotId), 'Kavel compleet'),
    'Foto beschrijving details en ondertitel tonen donkergroene gereedheidsbadge');
  $readinessUpdate->execute([(string)$photoLot['description'],(string)$photoLot['subtitle'],(string)$photoLot['details'],$photoLotId]);

  db()->prepare("UPDATE admins SET role='assistant' WHERE id=?")->execute([$actor]);
  [$assistantOverviewStatus, $assistantOverviewPage] = request_page('/admin/index.php');
  claim($assistantOverviewStatus===200, 'Assistant opens lot overview');
  $rowForLot = static function (string $html, string $title): string {
    foreach (explode('</tr>', $html) as $candidate) {
      if (str_contains($candidate, '>'.$title.'</a>')) return $candidate;
    }
    throw new RuntimeException('Kavelrij niet gevonden voor: '.$title);
  };
  $ownDraftRow = $rowForLot($assistantOverviewPage, 'Own draft');
  $otherDraftRow = $rowForLot($assistantOverviewPage, 'Other draft');
  $publishedRow = $rowForLot($assistantOverviewPage, 'Own published');
  claim(str_contains($ownDraftRow, '✎ Bewerken')
      && !str_contains($otherDraftRow, 'dashboard-edit')
      && !str_contains($publishedRow, 'dashboard-edit')
      && !str_contains($assistantOverviewPage, '>Bekijken</a>'),
    'Assistant sees Bewerk only on editable lots; view-only action is absent');
  claim(str_contains($assistantOverviewPage,'<th scope="col">Titel</th><th scope="col">Buddy</th>')
      && str_contains($otherDraftRow,'<span class="seller-readiness dashboard-bank-missing">Zonder buddy</span>'),
    'Lot overview shows the Buddy column and the warning for an unassigned lot');
  claim(str_contains($ownDraftRow, 'dashboard-lot-publication')
      && str_contains($otherDraftRow, 'dashboard-lot-publication')
      && str_contains($publishedRow, 'dashboard-lot-publication')
      && !str_contains($ownDraftRow, '<form class="dashboard-lot-status-form"')
      && !str_contains($otherDraftRow, '<form class="dashboard-lot-status-form"')
      && !str_contains($publishedRow, '<form class="dashboard-lot-status-form"'),
    'Assistant sees read-only lot status badges, never inline status selects');
  [$assistantStatusChange, $assistantStatusBody] = request_page('/admin/index.php', [
    'csrf'=>token($assistantOverviewPage),'action'=>'lot-status',
    'lot_id'=>(string)by_number(401)['id'],'status'=>'published'
  ], false, ['X-Requested-With: XMLHttpRequest', 'Accept: application/json']);
  claim($assistantStatusChange===403
      && (string)by_number(401)['status']==='draft',
    'Assistant cannot change status even on own draft through forged AJAX request');
  [$sellerOverviewStatus, $sellerAssistantOverview] = request_page('/admin/verkopers.php');
  claim($sellerOverviewStatus===200 && str_contains($sellerAssistantOverview,'<h1>Verkopers</h1>'),
    'Assistant may open seller management');
  [$sellerFormStatus, $sellerAssistantForm] = request_page('/admin/verkoper.php');
  claim($sellerFormStatus===200 && str_contains($sellerAssistantForm,'Nieuwe verkoper'),
    'Assistant may open new seller editor');
  [$sellerFormStatus] = request_page('/admin/verkoper.php', [
    'csrf'=>token($sellerAssistantForm),'action'=>'save','seller_type'=>'particulier',
    'name'=>'Fictieve assistentverkoper','email'=>'assistent@example.invalid',
    'street'=>'Voorbeeldstraat','house_number'=>'7','postal_code'=>'9160','municipality'=>'Lokeren'
  ]);
  $assistantSeller=db()->query("SELECT created_by_admin_id,updated_by_admin_id,created_by_name,updated_by_name,created_at,updated_at FROM lot_sellers WHERE name='Fictieve assistentverkoper'")->fetch();
  claim($sellerFormStatus===303 && $assistantSeller
    && (int)$assistantSeller['created_by_admin_id']===$actor
    && (int)$assistantSeller['updated_by_admin_id']===$actor
    && $assistantSeller['created_at']!==null && $assistantSeller['updated_at']!==null
    && $assistantSeller['created_by_name']!=='' && $assistantSeller['updated_by_name']!=='',
    'Assistant creates seller with authenticated creator and edit timestamps');
  // The earlier editor-save fixture omitted seller_id and therefore cleared that link.
  // Restore a linked test lot explicitly before asserting the positive with-lots filter.
  db()->prepare('UPDATE lots SET seller_id=? WHERE id=?')->execute([$sellerLinkId, $existingLotId]);
  claim((int)by_number(20)['seller_id']===$sellerLinkId,
    'With-lots fixture explicitly has an own seller linked to an existing lot');
  [$myPrivateStatus, $myPrivatePage] = request_page('/admin/verkopers.php?mine=1');
  // Kavelverkoper Demo was created earlier by the SAME administrator and has a lot.
  // The creator filter includes both records; the with-lots tile keeps only the linked one.
  claim($myPrivateStatus===200
      && str_contains($myPrivatePage,'<strong>Aangemaakt door mij</strong>')
      && str_contains($myPrivatePage,'Fictieve assistentverkoper')
      && str_contains($myPrivatePage,'Kavelverkoper Demo')
      && str_contains($myPrivatePage,'Filter het volledige overzicht')
      && strpos($myPrivatePage,'class="dashboard-scope"') < strpos($myPrivatePage,'seller-dashboard-stats')
      && str_contains($myPrivatePage,'MET KAVELS')
      && str_contains($myPrivatePage,'ZONDER KAVELS'),
    'Global Mijn verkopers scope includes both sellers created by this administrator');
  [$withLotsPrivateStatus, $withLotsPrivatePage] = request_page('/admin/verkopers.php?mine=1&tile=with_lots');
  claim($withLotsPrivateStatus===200
      && str_contains($withLotsPrivatePage,'Kavelverkoper Demo')
      && !str_contains($withLotsPrivatePage,'Fictieve assistentverkoper'),
    'With-lots tile returns only the own seller linked to a lot');
  [$allPrivateStatus, $allPrivatePage] = request_page('/admin/verkopers.php');
  claim($allPrivateStatus===200 && str_contains($allPrivatePage,'Kavelverkoper Demo')
      && str_contains($allPrivatePage,'Fictieve assistentverkoper'),
    'Alle verkopers restores complete seller scope');
  // Artist publication is role-protected, and publication locks even an assistant's own artist.
  [$assistantArtistStatus] = request_page('/admin/kunstenaar-bewerken.php', [
    'csrf'=>token($sellerAssistantForm),'action'=>'save','seller_type'=>'kunstenaar',
    'name'=>'Eigen testkunstenaar','email'=>'eigen-kunstenaar@example.invalid',
    'street'=>'Voorbeeldstraat','house_number'=>'7','postal_code'=>'9160','municipality'=>'Lokeren',
    'artist_name'=>'Eigen Atelier','artist_url'=>'https://example.org',
    'photo_portrait_1'=>new CURLFile($artistFixture,'image/png','eigen-portret.png')
  ],true);
  $ownArtistId=(int)db()->query("SELECT id FROM lot_sellers WHERE email='eigen-kunstenaar@example.invalid'")->fetchColumn();
  claim($assistantArtistStatus===303 && $ownArtistId>0
    && (int)db()->query('SELECT artist_published FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()===2,
    'Assistant creates artist with new status by default');
  [$myArtistStatus, $myArtistPage] = request_page('/admin/kunstenaars.php?mine=1');
  claim($myArtistStatus===200 && str_contains($myArtistPage,'<strong>Aangemaakt door mij</strong>')
      && str_contains($myArtistPage,'Eigen Atelier')
      && str_contains($myArtistPage,'<small>NIEUW</small>')
      && str_contains($myArtistPage,'<small>PROFIEL ONVOLLEDIG</small>')
      && !str_contains($myArtistPage,'<strong>0</strong>'),
    'Global Mijn kunstenaars selector includes status and readiness statistic tiles');
  db()->exec("INSERT INTO lot_sellers(seller_type,name,artist_name,artist_published)
    VALUES ('kunstenaar','CI kunstenaar met kavel','CI kunstenaar met kavel',2)");
  $linkedArtistId=(int)db()->lastInsertId();
  $draftUrl='/admin/kavel.php?id='.$emptyLotId;
  $draftPost=['csrf'=>token($assistantOverviewPage),'action'=>'save','id'=>(string)$emptyLotId,
    'lot_number'=>'401','title'=>'Own draft','status'=>'draft','sale_location'=>'markt'];
  [$unassignedLinkStatus,$unassignedLinkPage]=request_page($draftUrl,$draftPost+['seller_id'=>(string)$linkedArtistId]);
  claim($unassignedLinkStatus===200 && str_contains($unassignedLinkPage,'Wijs eerst een buddy toe')
    && by_number(401)['seller_id']===null,'Assistant cannot link a draft to an artist without a buddy');
  [$assignedLinkStatus]=request_page($draftUrl,$draftPost+['seller_id'=>(string)$ownArtistId]);
  [$buddyDashboardStatus,$buddyDashboard]=request_page('/admin/index.php?buddy=mine&q=401');
  claim($assignedLinkStatus===303 && (int)by_number(401)['seller_id']===$ownArtistId
    && by_number(401)['buddy_admin_id']===null && $buddyDashboardStatus===200
    && str_contains($buddyDashboard,'id="dashboard-lot-'.$emptyLotId.'"')
    && !str_contains($rowById($buddyDashboard,$emptyLotId),'>Zonder buddy</span>'),
    'Assistant can link a draft and the inherited buddy appears in the overview');
  [$unlinkStatus]=request_page($draftUrl,$draftPost+['seller_id'=>'','donation_confirmed'=>'1']);
  claim($unlinkStatus===303 && by_number(401)['seller_id']===null
    && (int)by_number(401)['buddy_admin_id']===$actor,'Unlink assigns the active original maker as buddy');
  $unlinkBuddyEmail='ci-unlink-buddy@example.invalid';
  $insertFilterUser->execute([$unlinkBuddyEmail,'assistant',1]);
  $unlinkBuddyId=(int)db()->lastInsertId();
  try {
    db()->prepare("UPDATE admins SET role='administrator' WHERE id=?")->execute([$actor]);
    [$status]=request_page($draftUrl,$draftPost+['seller_id'=>(string)$ownArtistId]);
    claim($status===303 && by_number(401)['buddy_admin_id']===null,'Linked lot keeps the inherited assignment');
    [$status,$body]=request_page($draftUrl);
    claim($status===200 && str_contains($body,'<select name="buddy_admin_id" disabled>'),
      'Linked editor keeps the standalone buddy list disabled while linked');
    [$status]=request_page($draftUrl,$draftPost+['seller_id'=>'','donation_confirmed'=>'1','buddy_admin_id'=>(string)$unlinkBuddyId]);
    claim($status===303 && by_number(401)['seller_id']===null
      && (int)by_number(401)['buddy_admin_id']===$unlinkBuddyId,'Administrator can choose an active buddy when unlinking a lot');
  } finally {
    db()->prepare('UPDATE lots SET seller_id=NULL,buddy_admin_id=? WHERE id=?')->execute([$actor,$emptyLotId]);
    db()->prepare("UPDATE admins SET role='assistant' WHERE id=?")->execute([$actor]);
    $deleteFilterUser->execute([$unlinkBuddyEmail]);
  }
  $linkArtistLot=db()->prepare('UPDATE lots SET seller_id=? WHERE id=?');
  try {
    $linkArtistLot->execute([$linkedArtistId,$existingLotId]);
    [$withoutLotsStatus,$withoutLotsPage]=request_page('/admin/kunstenaars.php?source=intern&tile=without_lots');
    claim($withoutLotsStatus===200
      && str_contains($withoutLotsPage,'href="/admin/kunstenaars.php?source=intern&amp;tile=without_lots" aria-current="page"')
      && str_contains($withoutLotsPage,'<small>KUNSTENAARS ZONDER KAVEL</small>')
      && str_contains($withoutLotsPage,'id="seller-row-'.$ownArtistId.'"')
      && !str_contains($withoutLotsPage,'id="seller-row-'.$linkedArtistId.'"'),
      'Artist without lots tile preserves the source and excludes artists linked to a lot');
  } finally {
    $linkArtistLot->execute([$sellerLinkId,$existingLotId]);
    db()->prepare('DELETE FROM lot_sellers WHERE id=?')->execute([$linkedArtistId]);
  }
  [$incompleteArtistStatus, $incompleteArtistPage] = request_page('/admin/kunstenaars.php?mine=1&tile=incomplete');
  claim($incompleteArtistStatus===200 && str_contains($incompleteArtistPage,'Eigen Atelier')
      && str_contains($incompleteArtistPage,'name="mine" value="1"')
      && str_contains($incompleteArtistPage,'name="tile" value="incomplete"'),
    'Incomplete-profile tile preserves artist ownership filter in search form');
  [$ownArtistStatus,$ownArtistEditor]=request_page('/admin/kunstenaar-bewerken.php?id='.$ownArtistId);
  claim($ownArtistStatus===200, 'Assistant can edit own unpublished artist');
  $ownPortraitId=(int)db()->query("SELECT id FROM seller_images WHERE seller_id=".$ownArtistId." AND image_kind='portrait'")->fetchColumn();
  $ownDownload='/admin/kunstenaar-bewerken.php?id='.$ownArtistId.'&download_photo='.$ownPortraitId;
  [$ownDownloadStatus,$ownDownloadBytes]=request_page($ownDownload);
  claim($ownPortraitId>0 && $ownDownloadStatus===200 && str_starts_with($ownDownloadBytes,'RIFF')
    && str_contains($ownArtistEditor,htmlspecialchars($ownDownload,ENT_QUOTES)),
    'Assistant who may edit can download the stored portrait');
  [$blockedEditorPublish,$blockedEditorResponse]=request_page('/admin/kunstenaar-bewerken.php?id='.$ownArtistId, [
    'csrf'=>token($ownArtistEditor),'action'=>'save','seller_type'=>'kunstenaar',
    'seller_id'=>(string)$ownArtistId,'artist_status'=>'published','artist_status_original'=>'2',
  ],false,['X-Requested-With: XMLHttpRequest']);
  claim($blockedEditorPublish===403 && str_contains($blockedEditorResponse,'kunstenaar')
    && !str_contains($ownArtistEditor,'name="artist_status"'),
    'Assistant cannot submit artist publication with the main save action');
  [$blockedPublish,$blockedPublishPage]=request_page('/admin/kunstenaars.php', [
    'csrf'=>token($ownArtistEditor),'action'=>'artist-publication',
    'seller_id'=>(string)$ownArtistId,'artist_status'=>'published'
  ]);
  claim($blockedPublish===200 && str_contains($blockedPublishPage,'Geen rechten om kunstenaars te publiceren')
    && (int)db()->query('SELECT artist_published FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()===2,
    'Forged assistant publication request is denied');
  db()->prepare("UPDATE admins SET role='administrator' WHERE id=?")->execute([$actor]);
  [$adminArtistListStatus,$adminArtistList]=request_page('/admin/kunstenaars.php');
  claim($adminArtistListStatus===200 && str_contains($adminArtistList,'seller-status-form'),
    'Administrator sees artist status controls');
  $artistSaveUrl='/admin/kunstenaar-bewerken.php?id='.$ownArtistId;
  [$adminArtistEditorStatus,$adminArtistEditor]=request_page($artistSaveUrl);
  claim($adminArtistEditorStatus===200
    && str_contains($adminArtistEditor,'name="artist_status" form="seller-manager-form"')
    && !str_contains($adminArtistEditor,'>Wijzig status</button>'),
    'Artist editor submits publication status with the main save button');
  $artistEditValues=db()->query('SELECT name,email,artist_name,artist_url,buddy_admin_id FROM lot_sellers WHERE id='.$ownArtistId)->fetch(PDO::FETCH_ASSOC);
  $artistSave=[
    'csrf'=>token($adminArtistEditor),'action'=>'save','seller_id'=>(string)$ownArtistId,'seller_type'=>'kunstenaar',
    'artist_status'=>'published','artist_status_original'=>'2',
  ];
  [$adminPublishStatus,$adminPublishResponse]=request_page(
    $artistSaveUrl,
    $artistSave+['name'=>'Eigen Atelier bijgewerkt']+$artistEditValues,
    false, ['X-Requested-With: XMLHttpRequest', 'Accept: application/json']
  );
  $artistResponse=json_decode($adminPublishResponse,true);
  [, $artistSaveNotice]=request_page('/admin/kunstenaars.php');
  claim($adminPublishStatus===200 && ($artistResponse['redirect']??'')==='/admin/kunstenaars.php'
    && str_contains($artistSaveNotice,'Wijzigingen aan de kunstenaar opgeslagen.')
    && db()->query('SELECT name FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()==='Eigen Atelier bijgewerkt'
    && (int)db()->query('SELECT artist_published FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()===1,
    'Administrator saves artist profile and publication together and sees the artist confirmation');
  $auditQuery=db()->prepare('SELECT previous_status,new_status,changed_by_name,changed_at FROM artist_status_audit WHERE seller_id=?');
  $auditQuery->execute([$ownArtistId]);
  $publicationAudit=$auditQuery->fetch(PDO::FETCH_ASSOC);
  claim((int)$publicationAudit['previous_status']===2 && (int)$publicationAudit['new_status']===1
    && $publicationAudit['changed_by_name']===$assistantSeller['created_by_name'] && $publicationAudit['changed_at']!==null,
    'Publication records the actual previous status, new status, actor and timestamp');
  db()->prepare("UPDATE lot_sellers SET updated_by_name='CI later edit' WHERE id=?")->execute([$ownArtistId]);
  [$auditPageStatus,$auditPage]=request_page('/admin/kunstenaar-bewerken.php?id='.$ownArtistId);
  claim($auditPageStatus===200
    && str_contains($auditPage,'van Nieuw naar Gepubliceerd')
    && strpos($auditPage,'Laatste statuswijziging:')<strpos($auditPage,'Laatste wijziging:')
    && str_contains($auditPage,'CI later edit')
    && !str_contains($auditPage,'class="admin-footer"')
    && str_contains($auditPage,'id="admin-session-warning"'),
    'Artist editor shows the status audit above the last edit and retains session warnings without the footer');
  $auditQuery->execute([$ownArtistId]);
  claim($publicationAudit===$auditQuery->fetch(PDO::FETCH_ASSOC),'Later profile audit does not replace the status audit');
  $linkArtistLot->execute([$ownArtistId,$existingLotId]);
  try {
    $publishedList='/admin/kunstenaars.php?status=published';
    [$listStatus,$listPage]=request_page($publishedList);
    $artistRow=preg_match('~<tr id="seller-row-'.$ownArtistId.'">(.*?)</tr>~s',$listPage,$match) ? $match[1] : '';
    $editorUrl='/admin/kunstenaar-bewerken.php?id='.$ownArtistId;
    [$editorStatus,$editorPage]=request_page($editorUrl);
    claim($listStatus===200 && $artistRow!=='' && !str_contains($artistRow,'value="new"')
      && $editorStatus===200 && !str_contains($editorPage,'<option value="new"'),
      'Linked artist has no selectable New status on overview or edit page');
    foreach ([$publishedList,$editorUrl] as $route) {
      [$status,$body]=request_page($route,[
        'csrf'=>token($editorPage),'action'=>'artist-publication',
        'seller_id'=>(string)$ownArtistId,'artist_status'=>'new'
      ]);
      claim($status===200 && str_contains($body,'Ontkoppel eerst alle kavels om deze kunstenaar op Nieuw te zetten.')
        && (int)db()->query('SELECT artist_published FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()===1,
        'Direct New status request preserves the status of an artist with a lot on '.$route);
    }
    [$saveStatus,$saveError]=request_page($editorUrl,[
      'csrf'=>token($editorPage),'action'=>'save','seller_id'=>(string)$ownArtistId,'seller_type'=>'kunstenaar',
      'artist_status'=>'new','artist_status_original'=>'1','name'=>'CI ongeldige wijziging',
    ]+$artistEditValues,false,['X-Requested-With: XMLHttpRequest']);
    claim($saveStatus===422 && str_contains($saveError,'Ontkoppel eerst alle kavels')
      && db()->query('SELECT name FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()==='Eigen Atelier bijgewerkt'
      && (int)db()->query('SELECT artist_published FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()===1,
      'Rejected artist status leaves both profile and publication unchanged');
  } finally {
    $linkArtistLot->execute([$sellerLinkId,$existingLotId]);
  }
  foreach (['administrator','veilingmeester'] as $publicationRole) {
    db()->prepare('UPDATE admins SET role=? WHERE id=?')->execute([$publicationRole,$actor]);
    [$publishedListStatus,$publishedListPage]=request_page('/admin/kunstenaars.php?status=published');
    claim($publishedListStatus===200 && str_contains($publishedListPage,'Eigen Atelier')
      && !str_contains($publishedListPage,'class="seller-delete-form"'),
      $publicationRole.' sees no delete action for the published internal artist');
    [$deletePublishedStatus,$deletePublishedPage]=request_page('/admin/kunstenaars.php?status=published',[
      'csrf'=>token($publishedListPage),'action'=>'delete','seller_id'=>(string)$ownArtistId
    ]);
    claim($deletePublishedStatus===200 && str_contains($deletePublishedPage,'Trek eerst de publicatie in')
      && (int)db()->query('SELECT artist_published FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()===1
      && (int)db()->query('SELECT COUNT(*) FROM seller_images WHERE seller_id='.$ownArtistId)->fetchColumn()===1,
      $publicationRole.' cannot delete the published internal artist or portrait via POST');
  }
  db()->prepare("UPDATE admins SET role='assistant' WHERE id=?")->execute([$actor]);
  [$lockedArtistStatus,$lockedArtistPage]=request_page('/admin/kunstenaar-bewerken.php?id='.$ownArtistId);
  claim($lockedArtistStatus===200 && !str_contains($lockedArtistPage,'name="artist_name"'), 'Assigned assistant can open the published artist editor with limited fields');
  [$lockedArtistDownload]=request_page($ownDownload);
  claim($lockedArtistDownload===403,'Assistant cannot download through the editor after publication');
  [$lockedArtistSaveStatus]=request_page('/admin/kunstenaar-bewerken.php?id='.$ownArtistId, [
    'csrf'=>token($ownArtistEditor),'action'=>'save','seller_id'=>(string)$ownArtistId,
    'seller_type'=>'kunstenaar','name'=>'Buddy wijziging','email'=>'eigen-kunstenaar@example.invalid',
    'street'=>'Voorbeeldstraat','house_number'=>'7','postal_code'=>'9160','municipality'=>'Lokeren',
    'artist_name'=>'Ongeoorloofde naamswijziging','artist_url'=>'https://example.org'
  ]);
  claim($lockedArtistSaveStatus===303
    && db()->query('SELECT name FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()==='Buddy wijziging'
    && db()->query('SELECT artist_name FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()==='Eigen Atelier',
    'Buddy can edit general fields and cannot change the published artist name');
  [$lockedArtistPhotoStatus]=request_page('/admin/kunstenaar-bewerken.php?id='.$ownArtistId, [
    'csrf'=>token($ownArtistEditor),'action'=>'delete-photo','seller_id'=>(string)$ownArtistId,
    'kind'=>'work','slot'=>'1'
  ]);
  claim($lockedArtistPhotoStatus===403, 'Assistant cannot change photos of own published artist');
  [$lockedArtistDeleteStatus,$lockedArtistDeletePage]=request_page('/admin/kunstenaars.php', [
    'csrf'=>token($ownArtistEditor),'action'=>'delete','seller_id'=>(string)$ownArtistId
  ]);
  claim($lockedArtistDeleteStatus===403 && str_contains($lockedArtistDeletePage,'Geen bewerkingsrechten')
    && (int)db()->query('SELECT COUNT(*) FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()===1,
    'Assistant cannot delete own published artist');
  db()->prepare("UPDATE admins SET role='veilingmeester' WHERE id=?")->execute([$actor]);
  [$masterArtistListStatus,$masterArtistList]=request_page('/admin/kunstenaars.php');
  [$masterUnpublishStatus]=request_page('/admin/kunstenaars.php', [
    'csrf'=>token($masterArtistList),'action'=>'artist-publication',
    'seller_id'=>(string)$ownArtistId,'artist_status'=>'unpublished'
  ]);
  claim($masterArtistListStatus===200 && $masterUnpublishStatus===303
    && (int)db()->query('SELECT artist_published FROM lot_sellers WHERE id='.$ownArtistId)->fetchColumn()===0,
    'Veilingmeester may unpublish artist');
  require_once dirname(__DIR__).'/private/artist_photo_storage.php';
  $refusalHash=hash('sha256','ci-artist-refusal');
  db()->prepare("INSERT INTO lot_sellers(seller_type,name,artist_name,email,created_by_admin_id,artist_published,submission_hash)
    VALUES ('kunstenaar','CI geweigerde kunstenaar','CI geweigerd atelier','refused@example.invalid',?,2,?)")->execute([$actor,$refusalHash]);
  $refusedArtistId=(int)db()->lastInsertId();
  $artistList='/admin/kunstenaars.php?status=refused';
  $refusedEditor='/admin/kunstenaar-bewerken.php?id='.$refusedArtistId;
  $deleteArtist=['csrf'=>token($masterArtistList),'action'=>'delete','seller_id'=>(string)$refusedArtistId];
  [$deleteStatus,$deletePage]=request_page($artistList,$deleteArtist);
  claim($deleteStatus===200 && str_contains($deletePage,'Een externe kunstenaar kan alleen worden geweigerd'),
    'External artist cannot be deleted before refusal');

  $privateRef='kunstenaarsfoto.php?ref='.bin2hex(random_bytes(16));
  $publicRoot=dirname(__DIR__).'/catalogus-public';
  $unrelatedPortrait=(string)db()->query('SELECT path FROM seller_images WHERE id='.$ownPortraitId)->fetchColumn();
  $workPath=dirname($unrelatedPortrait).'/'.bin2hex(random_bytes(16)).'.webp';
  $variantPath=catalog_overview_variant_path($workPath);
  claim(copy($publicRoot.'/'.$unrelatedPortrait,$publicRoot.'/'.$workPath)
    && copy($publicRoot.'/'.$unrelatedPortrait,$publicRoot.'/'.$variantPath),'Deletion fixture has an uploaded work and an overview variant');
  $privateBytes=$ownDownloadBytes;
  $cacheKey=catalog_private_overview_key($privateBytes);
  $cacheSlot=catalog_private_overview_dir(true).'/'.substr($cacheKey,0,2);
  file_put_contents($cacheSlot,$cacheKey."\n".$privateBytes);
  artist_private_photo_write($privateRef,$privateBytes);
  $insertPhoto=db()->prepare('INSERT INTO seller_images (seller_id,image_kind,slot,path) VALUES (?,?,1,?)');
  $insertPhoto->execute([$refusedArtistId,'work',$workPath]);
  $insertPhoto->execute([$refusedArtistId,'portrait',$privateRef]);
  $refuseArtist=array_replace($deleteArtist,['action'=>'refuse']);
  $changeArtistStatus=db()->prepare('UPDATE lot_sellers SET artist_published=? WHERE id=?');
  $changeArtistStatus->execute([1,$refusedArtistId]);
  $photoUrl = '/'.$privateRef;
  [$photoStatus, $photoBody, , $photoHeaders] = request_page($photoUrl, anonymous: true);
  claim($photoStatus === 200 && $photoBody === $privateBytes
    && ($photoHeaders['Cache-Control'] ?? '') === 'private, no-cache' && isset($photoHeaders['ETag']),
    'Public artist photo allows browser revalidation');
  $fullTag = $photoHeaders['ETag'];
  $condition = ['If-None-Match: "unrelated", W/'.$fullTag];
  [$photoStatus, $photoBody, , $photoHeaders] = request_page($photoUrl, headers: $condition, anonymous: true);
  claim($photoStatus === 304 && $photoBody === '' && ($photoHeaders['ETag'] ?? '') === $fullTag
    && ($photoHeaders['Cache-Control'] ?? '') === 'private, no-cache',
    'Matching weak ETag in a list returns an empty 304 for a public artist photo');
  $overviewUrl = $photoUrl.'&size=overview';
  [$photoStatus, $photoBody, , $photoHeaders] = request_page($overviewUrl, headers: $condition, anonymous: true);
  claim($photoStatus === 200 && $photoBody === $privateBytes && isset($photoHeaders['ETag'])
    && $photoHeaders['ETag'] !== $fullTag,
    'Overview and full artist photos have distinct validators even for identical bytes');
  [$photoStatus, $photoBody] = request_page($overviewUrl, headers: ['If-None-Match: '.$photoHeaders['ETag']], anonymous: true);
  claim($photoStatus === 304 && $photoBody === '', 'Matching overview ETag returns an empty 304');
  $privateFile = artist_private_photo_file($privateRef);
  $replacementBytes = file_get_contents($publicRoot.'/assets/voorbeeld-elise-van-acker-werk-01.webp');
  claim($privateFile !== null && is_string($replacementBytes) && $replacementBytes !== $privateBytes,
    'Replacement photo fixture has different WebP bytes');
  try {
    file_put_contents($privateFile, $replacementBytes);
    [$photoStatus, $photoBody, , $photoHeaders] = request_page($photoUrl, headers: $condition, anonymous: true);
    claim($photoStatus === 200 && $photoBody === $replacementBytes && isset($photoHeaders['ETag'])
      && $photoHeaders['ETag'] !== $fullTag, 'Replacement bytes invalidate the previous photo ETag');
  } finally {
    file_put_contents($privateFile, $privateBytes);
  }
  $workUrl = '/foto.php?'.http_build_query(['pad' => $workPath, 'kunstenaar' => $refusedArtistId]);
  $workOverviewUrl = '/foto.php?'.http_build_query(['pad' => $variantPath, 'kunstenaar' => $refusedArtistId]);
  [$workStatus, $workBody, , $workHeaders] = request_page($workUrl, anonymous: true);
  [$overviewStatus, , , $overviewHeaders] = request_page($workOverviewUrl, anonymous: true);
  claim($workStatus === 200 && $workBody === $privateBytes && ($workHeaders['Cache-Control'] ?? '') === 'private, no-cache'
    && isset($workHeaders['ETag'], $overviewHeaders['ETag']) && $overviewStatus === 200
    && $overviewHeaders['ETag'] !== $workHeaders['ETag'], 'Direct-upload artist photo and overview each have a validator');
  $workCondition = ['If-None-Match: '.$workHeaders['ETag']];
  [$workStatus, $workBody] = request_page($workUrl, headers: $workCondition, anonymous: true);
  claim($workStatus === 304 && $workBody === '', 'An unchanged direct-upload artist photo returns an empty 304');

  $lotWorkUrl = '/foto.php?'.http_build_query(['pad' => $workPath, 'kavel' => $existingLotId]);
  $lotStatusBefore = by_number(20)['status'];
  $catalogWasPublished = (int)db()->query('SELECT is_published FROM settings WHERE id=1')->fetchColumn();
  $setLotStatus = db()->prepare('UPDATE lots SET status=? WHERE id=?');
  db()->prepare('INSERT INTO lot_images (lot_id,path,sort_order) VALUES (?,?,99)')->execute([$existingLotId,$workPath]);
  try {
    db()->exec('UPDATE settings SET is_published=1 WHERE id=1');
    $setLotStatus->execute(['published',$existingLotId]);
    [$lotPhotoStatus, , , $lotPhotoHeaders] = request_page($lotWorkUrl, anonymous: true);
    claim($lotPhotoStatus === 200 && ($lotPhotoHeaders['Cache-Control'] ?? '') === 'private, no-cache'
      && isset($lotPhotoHeaders['ETag']), 'Published lot photo can be revalidated');
    $lotCondition = ['If-None-Match: '.$lotPhotoHeaders['ETag']];
    [$lotPhotoStatus, $lotPhotoBody] = request_page($lotWorkUrl, headers: $lotCondition, anonymous: true);
    claim($lotPhotoStatus === 304 && $lotPhotoBody === '', 'An unchanged lot photo returns an empty 304');
    $setLotStatus->execute(['draft',$existingLotId]);
    [$lotPhotoStatus, , , $lotPhotoHeaders] = request_page($lotWorkUrl, headers: $lotCondition, anonymous: true);
    claim($lotPhotoStatus === 404 && !isset($lotPhotoHeaders['ETag']), 'A withdrawn lot photo rejects an old validator');
  } finally {
    $setLotStatus->execute([$lotStatusBefore,$existingLotId]);
    db()->prepare('UPDATE settings SET is_published=? WHERE id=1')->execute([$catalogWasPublished]);
    db()->prepare('DELETE FROM lot_images WHERE lot_id=? AND path=?')->execute([$existingLotId,$workPath]);
  }

  $publishedArtistList='/admin/kunstenaars.php?status=published';
  foreach ([$publishedArtistList,$refusedEditor] as $route) {
    [$viewStatus,$viewPage]=request_page($route);
    claim($viewStatus===200 && !str_contains($viewPage,'class="artist-refusal"'),
      'Published artist has no refusal action on '.$route);
    [$postStatus,$postPage]=request_page($route,$refuseArtist);
    claim($postStatus===200 && str_contains($postPage,'Trek eerst de publicatie in')
      && (int)db()->query('SELECT artist_published FROM lot_sellers WHERE id='.$refusedArtistId)->fetchColumn()===1,
      'Direct refusal POST keeps the artist published on '.$route);
  }
  $changeArtistStatus->execute([0,$refusedArtistId]);
  [$workStatus, , , $workHeaders] = request_page($workUrl, headers: $workCondition, anonymous: true);
  claim($workStatus === 404 && !isset($workHeaders['ETag']), 'A withdrawn direct-upload artist photo rejects an old validator');
  [$photoStatus, $photoBody, , $photoHeaders] = request_page($photoUrl, headers: $condition, anonymous: true);
  claim($photoStatus === 404 && $photoBody === '' && ($photoHeaders['Cache-Control'] ?? '') === 'private, no-store'
    && !isset($photoHeaders['ETag']), 'An old ETag grants no anonymous access after unpublishing');
  [$photoStatus, $photoBody, , $photoHeaders] = request_page($photoUrl, headers: $condition);
  claim($photoStatus === 200 && $photoBody === $privateBytes && ($photoHeaders['Cache-Control'] ?? '') === 'private, no-store'
    && !isset($photoHeaders['ETag']), 'Authenticated preview of an unpublished photo remains non-cacheable');
  [$refuseStatus]=request_page($artistList,$refuseArtist);
  $auditQuery->execute([$refusedArtistId]);
  $refusalAudit=$auditQuery->fetch(PDO::FETCH_ASSOC);
  claim($refuseStatus===303 && (int)$refusalAudit['previous_status']===0 && (int)$refusalAudit['new_status']===3,
    'Veilingmeester refusal records the transition from unpublished to refused');

  foreach (['veilingmeester','assistant'] as $limitedRole) {
    db()->prepare('UPDATE admins SET role=? WHERE id=?')->execute([$limitedRole,$actor]);
    [$listStatus,$listPage]=request_page($artistList);
    [$deleteStatus,$deletePage]=request_page($artistList,$deleteArtist);
    claim($listStatus===200 && !str_contains($listPage,'class="seller-delete-form"')
      && $deleteStatus===200 && str_contains($deletePage,'Alleen een administrator kan een geweigerde kunstenaar verwijderen.')
      && (int)db()->query('SELECT COUNT(*) FROM seller_images WHERE seller_id='.$refusedArtistId)->fetchColumn()===2,
      $limitedRole.' cannot delete the refused artist, even by sending the POST directly');
  }

  db()->prepare("UPDATE admins SET role='administrator' WHERE id=?")->execute([$actor]);
  [$listStatus,$listPage]=request_page($artistList);
  [$editStatus,$editPage]=request_page($refusedEditor);
  claim($listStatus===200 && str_contains($listPage,'class="seller-delete-form"')
    && $editStatus===200 && str_contains($editPage,'Kunstenaar en foto’s verwijderen')
    && str_contains($editPage,'Indieningsdatum niet opgeslagen'),
    'Administrator sees the refused artist delete action in the list and the editor');
  [$invalidCsrf]=request_page($artistList,array_replace($deleteArtist,['csrf'=>'invalid']));
  claim($invalidCsrf===403,'Refused artist deletion requires a valid CSRF token');
  [$deleteStatus,,$deleteLocation]=request_page($artistList,$deleteArtist);
  clearstatcache();
  [$missingPrivatePhoto]=request_page($photoUrl, headers: $condition, anonymous: true);
  claim($deleteStatus===303 && $deleteLocation===$artistList
    && (int)db()->query('SELECT COUNT(*) FROM lot_sellers WHERE id='.$refusedArtistId)->fetchColumn()===0
    && (int)db()->query('SELECT COUNT(*) FROM seller_images WHERE seller_id='.$refusedArtistId)->fetchColumn()===0
    && !is_file($publicRoot.'/'.$workPath) && !is_file($publicRoot.'/'.$variantPath) && !is_file($cacheSlot) && artist_private_photo_bytes($privateRef)===null
    && $missingPrivatePhoto===404 && is_file($publicRoot.'/'.$unrelatedPortrait),
    'Administrator deletes refused artist, uploaded work, private portrait and derived photos without touching another artist');
  $refusal=db()->prepare('SELECT 1 FROM artist_submission_refusals WHERE submission_hash=?');
  $refusal->execute([$refusalHash]);
  claim(!$refusal->fetchColumn(),'Deleting a refused artist removes the submission block');

  db()->prepare("UPDATE admins SET role='assistant' WHERE id=?")->execute([$actor]);
  [$unlockedArtistStatus]=request_page('/admin/kunstenaar-bewerken.php?id='.$ownArtistId);
  claim($unlockedArtistStatus===200, 'Assistant regains own artist edit access after unpublishing');
  // Assistant cannot inspect, edit, remove or change gallery of an unrelated seller.
  db()->exec("INSERT INTO lot_sellers(seller_type,name,email,created_by_admin_id) VALUES ('particulier','Andere maker','ander@example.invalid',99999)");
  $foreignSellerId=(int)db()->lastInsertId();
  [$readOnlyPrivateListStatus, $readOnlyPrivateList] = request_page('/admin/verkopers.php');
  claim($readOnlyPrivateListStatus===200
      && str_contains($readOnlyPrivateList,'/admin/verkopers.php?view=1&amp;id='.$foreignSellerId.'&amp;type=particulier')
      && !str_contains($readOnlyPrivateList,'Alleen bekijken'),
    'Assistant sees a clickable seller name without an Alleen bekijken action');
  [$readOnlySellerStatus, $readOnlySellerPage] = request_page('/admin/verkopers.php?view=1&id='.$foreignSellerId.'&type=particulier');
  claim($readOnlySellerStatus===200 && str_contains($readOnlySellerPage,'Andere maker')
      && !str_contains($readOnlySellerPage,'ander@example.invalid')
      && !str_contains($readOnlySellerPage,'seller-manager-form')
      && !str_contains($readOnlySellerPage,'seller-save-trigger'),
    'Read-only seller detail hides contact data and has no editing form');
  [$readOnlyPostStatus] = request_page('/admin/verkopers.php?view=1&id='.$foreignSellerId.'&type=particulier', [
    'action'=>'save','name'=>'FORGED'
  ]);
  claim($readOnlyPostStatus===405
      && db()->query('SELECT name FROM lot_sellers WHERE id='.$foreignSellerId)->fetchColumn()==='Andere maker',
    'Read-only seller detail cannot be used to save');
  db()->exec("INSERT INTO lot_sellers(seller_type,name,artist_name,email,created_by_admin_id,artist_published) VALUES ('kunstenaar','Andere kunstenaar','Fictief Ander Atelier','andere-kunstenaar@example.invalid',99999,2)");
  $foreignArtistId=(int)db()->lastInsertId();
  [$readOnlyArtistListStatus, $readOnlyArtistList] = request_page('/admin/kunstenaars.php');
  claim($readOnlyArtistListStatus===200
      && str_contains($readOnlyArtistList,'/admin/kunstenaars.php?view=1&amp;id='.$foreignArtistId.'&amp;type=kunstenaar')
      && !str_contains($readOnlyArtistList,'Alleen bekijken'),
    'Assistant can follow another artist name to read-only profile');
  [$readOnlyArtistStatus, $readOnlyArtistPage] = request_page('/admin/kunstenaars.php?view=1&id='.$foreignArtistId.'&type=kunstenaar');
  claim($readOnlyArtistStatus===200 && str_contains($readOnlyArtistPage,'Fictief Ander Atelier')
      && !str_contains($readOnlyArtistPage,'andere-kunstenaar@example.invalid')
      && !str_contains($readOnlyArtistPage,'seller-manager-form'),
    'Other artist read-only profile accessible without exposing contact or editing');
  [$foreignArtistEditorStatus] = request_page('/admin/kunstenaar-bewerken.php?id='.$foreignArtistId);
  claim($foreignArtistEditorStatus===403,
    'Assistant still cannot edit another artist');
  [$forbiddenView] = request_page('/admin/verkoper.php?id='.$foreignSellerId);
  claim($forbiddenView===403, 'Assistant cannot open unrelated seller editor');
  [$forbiddenSave] = request_page('/admin/verkoper.php?id='.$foreignSellerId, [
    'csrf'=>token($sellerAssistantForm),'action'=>'save','seller_id'=>(string)$foreignSellerId,
    'seller_type'=>'particulier','name'=>'FORGED','email'=>'ander@example.invalid',
    'street'=>'Teststraat','house_number'=>'8','postal_code'=>'9160','municipality'=>'Lokeren'
  ]);
  claim($forbiddenSave===403 && db()->query('SELECT name FROM lot_sellers WHERE id='.$foreignSellerId)->fetchColumn()==='Andere maker',
    'Assistant cannot change unrelated seller even by forged POST');
  [$forbiddenDelete] = request_page('/admin/verkopers.php', [
    'csrf'=>token($sellerAssistantForm),'action'=>'delete','seller_id'=>(string)$foreignSellerId
  ]);
  claim($forbiddenDelete===403 && db()->query('SELECT COUNT(*) FROM lot_sellers WHERE id='.$foreignSellerId)->fetchColumn()==1,
    'Assistant cannot delete unrelated seller');
  [$forbiddenImage] = request_page('/admin/verkoper.php?id='.$foreignSellerId, [
    'csrf'=>token($sellerAssistantForm),'action'=>'delete-photo','seller_id'=>(string)$foreignSellerId,
    'image_kind'=>'portrait','slot'=>'1'
  ]);
  claim($forbiddenImage===403, 'Assistant cannot perform photo actions on unrelated seller');
  [$assistantListStatus, $assistantListPage]=request_page('/admin/verkopers.php');
  claim($assistantListStatus===200 && !str_contains($assistantListPage,'Alleen bekijken')
      && str_contains($assistantListPage,'/admin/verkopers.php?view=1&amp;id='.$foreignSellerId.'&amp;type=particulier'),
    'Unowned seller has read-only name link and no Alleen bekijken action');
  db()->prepare("UPDATE admins SET role='veilingmeester' WHERE id=?")->execute([$actor]);
  [$masterListStatus, $masterListPage] = request_page('/admin/verkopers.php');
  claim($masterListStatus===200 && str_contains($masterListPage,'<h1>Verkopers</h1>')
    && !str_contains($masterListPage,'Aangemaakt door / op')
    && !str_contains($masterListPage,'Laatst gewijzigd door / op'),
    'Auctioneer sees seller overview without audit columns');
  $assistantSellerId=(int)db()->query("SELECT id FROM lot_sellers WHERE name='Fictieve assistentverkoper'")->fetchColumn();
  [$masterEditStatus, $masterEditor] = request_page('/admin/verkoper.php?id='.$assistantSellerId);
  claim($masterEditStatus===200 && str_contains($masterEditor,'Laatste wijziging:'),
    'Auctioneer can open existing seller and see last editor');
  [$masterSaveStatus] = request_page('/admin/verkoper.php?id='.$assistantSellerId, [
    'csrf'=>token($masterEditor),'action'=>'save','seller_id'=>(string)$assistantSellerId,
    'seller_type'=>'particulier','name'=>'Fictieve verkoper gewijzigd',
    'email'=>'assistent@example.invalid','street'=>'Voorbeeldstraat',
    'house_number'=>'7','postal_code'=>'9160','municipality'=>'Lokeren',
    'created_by_admin_id'=>'999999','updated_by_admin_id'=>'999999',
    'created_by_name'=>'FAKE','updated_by_name'=>'FAKE'
  ]);
  $masterEditedSeller=db()->query("SELECT name,created_by_admin_id,updated_by_admin_id,created_by_name,updated_by_name,updated_at FROM lot_sellers WHERE id=".$assistantSellerId)->fetch();
  claim($masterSaveStatus===303 && $masterEditedSeller['name']==='Fictieve verkoper gewijzigd'
    && (int)$masterEditedSeller['created_by_admin_id']===$actor
    && (int)$masterEditedSeller['updated_by_admin_id']===$actor
    && $masterEditedSeller['created_by_name']===$assistantSeller['created_by_name']
    && $masterEditedSeller['updated_by_name']===$assistantSeller['updated_by_name']
    && $masterEditedSeller['updated_by_name']!=='FAKE'
    && $masterEditedSeller['updated_at']!==null,
    'Auctioneer edits seller and forged audit actor fields are ignored');
  db()->prepare("UPDATE admins SET role='assistant' WHERE id=?")->execute([$actor]);
  [$status, $ownForm] = request_page('/admin/kavel.php?id='.(int)by_number(401)['id']);
  claim($status===200 && !str_contains($ownForm,'alleen-lezen')
    && str_contains($ownForm,'<h2>Publicatie</h2>')
    && str_contains($ownForm,'<strong>Status:</strong> Nieuw — niet zichtbaar')
    && str_contains($ownForm,'<strong>Verkoopplaats:</strong> Markt')
    && !str_contains($ownForm,'<select name="status">') && !str_contains($ownForm,'<select name="sale_location">'),
    'Assistant may edit own draft and read its publication without changing it');
  [$status, $assistantNewForm] = request_page('/admin/kavel.php');
  claim($status===200 && !str_contains($assistantNewForm,'<h2>Publicatie</h2>'),
    'Assistant cannot see publication when creating a lot');
  $csrfAssistant = token($ownForm);
  [$status] = request_page('/admin/kavel.php?id='.(int)by_number(401)['id'], [
    'csrf'=>$csrfAssistant,'action'=>'save','id'=>(string)by_number(401)['id'],
    'lot_number'=>'401','title'=>'Own edited','status'=>'published','sale_location'=>'veiling'
  ]);
  claim($status===303 && by_number(401)['title']==='Own edited'
    && by_number(401)['status']==='draft' && by_number(401)['sale_location']==='markt',
    'Assistant edits own draft but cannot publish or change sale location by forged POST');
  [$status, $otherForm] = request_page('/admin/kavel.php?id='.(int)by_number(402)['id']);
  claim($status===200 && str_contains($otherForm,'alleen-lezen'), 'Other assistant draft is read-only');
  [$status] = request_page('/admin/kavel.php?id='.(int)by_number(402)['id'], [
    'csrf'=>$csrfAssistant,'action'=>'save','id'=>(string)by_number(402)['id'],
    'lot_number'=>'402','title'=>'FORGED'
  ]);
  claim($status===403 && by_number(402)['title']==='Other draft', 'Forged update of other draft blocked');
  [$status] = request_page('/admin/kavel.php?id='.(int)by_number(403)['id'], [
    'csrf'=>$csrfAssistant,'action'=>'delete-lot','id'=>(string)by_number(403)['id']
  ]);
  claim($status===403 && (bool)by_number(403), 'Assistant cannot remove published own lot');
  db()->prepare("UPDATE admins SET role='administrator' WHERE id=?")->execute([$actor]);
  [$adminOverviewStatus, $adminOverviewPage] = request_page('/admin/index.php?mine=1&pagina=1');
  claim($adminOverviewStatus===200
      && str_contains($adminOverviewPage, '<th scope="col">Publicatie</th><th scope="col">Klaar om te publiceren</th><th scope="col">Bank</th><th scope="col">Acties</th>')
      && str_contains($adminOverviewPage, 'dashboard-lot-publication')
      && str_contains($adminOverviewPage, 'seller-row-actions dashboard-lot-row-actions')
      && str_contains($adminOverviewPage, 'dashboard-lot-status-form')
      && str_contains($adminOverviewPage, 'name="action" value="lot-status"')
      && str_contains($adminOverviewPage, 'name="lot_id"'),
    'Administrator sees artist-style Publicatie badge and status selector in Acties');
  $statusHeaders=['X-Requested-With: XMLHttpRequest','Accept: application/json'];
  $lotStatusToken=token($adminOverviewPage);
  $testLotId=(int)by_number(401)['id'];
  [$publishStatus,$publishBody]=request_page('/admin/index.php?mine=1', [
    'csrf'=>$lotStatusToken,'action'=>'lot-status','lot_id'=>(string)$testLotId,'status'=>'published'
  ],false,$statusHeaders);
  $publishReply=json_decode($publishBody,true);
  claim($publishStatus===200 && ($publishReply['ok']??false)===true
      && ($publishReply['status']??'')==='published'
      && (string)by_number(401)['status']==='published',
    'Administrator publishes from overview through authenticated JSON request');
  [$noChangeStatus,$noChangeBody]=request_page('/admin/index.php', [
    'csrf'=>$lotStatusToken,'action'=>'lot-status','lot_id'=>(string)$testLotId,'status'=>'published'
  ],false,$statusHeaders);
  claim($noChangeStatus===200 && (json_decode($noChangeBody,true)['ok']??false)===true,
    'Repeated selection is safely idempotent');
  [$restoreStatus,$restoreBody]=request_page('/admin/index.php', [
    'csrf'=>$lotStatusToken,'action'=>'lot-status','lot_id'=>(string)$testLotId,'status'=>'draft'
  ],false,$statusHeaders);
  claim($restoreStatus===200 && (json_decode($restoreBody,true)['status']??'')==='draft'
      && (string)by_number(401)['status']==='draft',
    'Administrator can unpublish from overview');
  [$badStatus,$badBody]=request_page('/admin/index.php', [
    'csrf'=>$lotStatusToken,'action'=>'lot-status','lot_id'=>(string)$testLotId,'status'=>'invalid'
  ],false,$statusHeaders);
  claim($badStatus===422 && (json_decode($badBody,true)['ok']??true)===false
      && (string)by_number(401)['status']==='draft',
    'Invalid status is rejected without data mutation');
  [$badCsrfStatus]=request_page('/admin/index.php', [
    'csrf'=>'invalid','action'=>'lot-status','lot_id'=>(string)$testLotId,'status'=>'sold'
  ],false,$statusHeaders);
  claim($badCsrfStatus===403 && (string)by_number(401)['status']==='draft',
    'Missing or invalid CSRF prevents inline status mutation');
  db()->exec('UPDATE lots SET auction_only=1 WHERE id='.$testLotId);
  [$conflictStatus,$conflictBody]=request_page('/admin/index.php', [
    'csrf'=>$lotStatusToken,'action'=>'lot-status','lot_id'=>(string)$testLotId,'status'=>'published'
  ],false,$statusHeaders);
  claim($conflictStatus===422 && (json_decode($conflictBody,true)['ok']??true)===false
      && (string)by_number(401)['status']==='draft',
    'Auction-only market lot cannot be published by inline status selector');
  db()->exec('UPDATE lots SET auction_only=0 WHERE id='.$testLotId);
  $auctionLotId=(int)db()->query("SELECT id FROM lots WHERE sale_location='veiling' LIMIT 1")->fetchColumn();
  if ($auctionLotId>0) {
    $auctionBefore=(string)db()->query('SELECT status FROM lots WHERE id='.$auctionLotId)->fetchColumn();
    [$cancelStatus,$cancelBody]=request_page('/admin/index.php', [
      'csrf'=>$lotStatusToken,'action'=>'lot-status','lot_id'=>(string)$auctionLotId,'status'=>'canceled'
    ],false,$statusHeaders);
    claim($cancelStatus===422 && (json_decode($cancelBody,true)['ok']??true)===false
        && (string)db()->query('SELECT status FROM lots WHERE id='.$auctionLotId)->fetchColumn()===$auctionBefore,
      'Veiling lot cannot be canceled directly from overview');
  }
  [$missingStatus,$missingBody]=request_page('/admin/index.php', [
    'csrf'=>$lotStatusToken,'action'=>'lot-status','lot_id'=>'999999999','status'=>'sold'
  ],false,$statusHeaders);
  claim($missingStatus===404 && (json_decode($missingBody,true)['ok']??true)===false,
    'Missing lot status mutation returns an explicit JSON not-found response');
  [$status, $adminForm] = request_page('/admin/kavel.php?id='.(int)by_number(401)['id']);
  claim($status===200, 'Administrator regains editor');
  [$status, $conflict] = request_page('/admin/kavel.php?id='.(int)by_number(401)['id'], [
    'csrf'=>token($adminForm),'action'=>'save','id'=>(string)by_number(401)['id'],
    'lot_number'=>'401','title'=>'Blocked publication','status'=>'published',
    'sale_location'=>'markt','auction_only'=>'1'
  ]);
  claim($status===200 && str_contains($conflict,'Publicatie afgebroken') &&
    by_number(401)['status']==='draft' && by_number(401)['title']==='Own edited',
    'Auction-only on market aborts entire publication transaction');

  // A lot now stores only the seller foreign key; private bank data is not duplicated.
  [$status, $newSellerForm] = request_page('/admin/kunstenaar-bewerken.php');
  claim($status===200 && substr_count($newSellerForm, '>Kunstenaar opslaan</button>')===2
    && !str_contains($newSellerForm, 'Verkoper opslaan'),
    'New artist editor uses Kunstenaar opslaan on both save buttons');
  $sellerCreate=[
    'csrf'=>token($newSellerForm),'action'=>'save','seller_type'=>'kunstenaar',
    'name'=>'Fictieve maker','email'=>'maker@example.invalid','street'=>'Teststraat',
    'house_number'=>'7','postal_code'=>'9160','municipality'=>'Lokeren',
    'bank_account_name'=>'Fictieve maker','bank_account_iban'=>'BE68 5390 0754 7034',
    'artist_name'=>'Demo artiest','artist_url'=>'https://example.org/artist'
  ];
  [$status] = request_page('/admin/kunstenaar-bewerken.php',$sellerCreate);
  $artistSellerId=(int)db()->query("SELECT id FROM lot_sellers WHERE name='Fictieve maker'")->fetchColumn();
  claim($status===303 && $artistSellerId>0,'Artist seller created in private seller registry');
  [$status, $artistForm] = request_page('/admin/kavel.php');
  claim($status===200 && str_contains($artistForm,'name="seller_id"')
    && str_contains($artistForm,'+ Nieuwe particulier')
    && !str_contains($artistForm,'name="artist_name"')
    && !str_contains($artistForm,'name="bank_account_iban"'),
    'Lot form uses seller selector and private seller creation link only');
  $artistPost=[
    'csrf'=>token($artistForm),'action'=>'save','id'=>'0',
    'lot_number'=>'750000','title'=>'Kunstwerk met maker',
    'seller_id'=>(string)$artistSellerId,'status'=>'draft','sale_location'=>'markt','auction_only'=>'1'
  ];
  [$status, $publicationError] = request_page('/admin/kavel.php', array_replace($artistPost, ['status'=>'published']));
  claim($status===200 && str_contains($publicationError,'Kies Veiling als verkoopplaats')
    && !by_number(750000), 'Explicit publication on Markt is rejected at creation for an auction-only lot');
  [$status] = request_page('/admin/kavel.php',$artistPost);
  $artistStored=by_number(750000);
  claim($status===303 && $artistStored && (int)$artistStored['seller_id']===$artistSellerId,
    'Lot persists only its referenced seller ID');
  claim($artistStored['status']==='draft' && $artistStored['sale_location']==='markt'
    && (int)$artistStored['auction_only']===1, 'New auction-only lot is saved as a draft on Markt');
  [$status, $artistEditor] = request_page('/admin/kavel.php?id='.$artistStored['id']);
  claim($status===200 && str_contains($artistEditor,'value="'.$artistSellerId.'" selected'),
    'Existing lot reload selects the linked seller');
  [$status] = request_page('/admin/kavel.php?id='.$artistStored['id'], [
    'csrf'=>token($artistEditor),'action'=>'save','id'=>(string)$artistStored['id'],
    'lot_number'=>'750000','title'=>'Updated seller lot','seller_id'=>'999999',
    'status'=>'draft','sale_location'=>'markt'
  ]);
  claim($status===200 && (int)by_number(750000)['seller_id']===$artistSellerId,
    'Forged seller ID rejected without changing lot');
  [$status] = request_page('/admin/kavel.php?id='.$artistStored['id'], [
    'csrf'=>token($artistEditor),'action'=>'save','id'=>(string)$artistStored['id'],
    'lot_number'=>'750000','title'=>'Updated seller lot','seller_id'=>(string)$artistSellerId,
    'status'=>'draft','sale_location'=>'markt'
  ]);
  claim($status===303 && by_number(750000)['title']==='Updated seller lot'
    && (int)by_number(750000)['seller_id']===$artistSellerId,
    'Unrelated lot edit preserves linked seller');
  // The public sort editors share the auction move behavior, with separate positions.
  $lotOrderPage = '/admin/catalogus-volgorde.php';
  $artistOrderPage = $lotOrderPage.'?type=kunstenaars';
  $orderVersion = static function (string $html): string {
    if (!preg_match('/name="order_version" value="([a-f0-9]{64})"/', $html, $match)) {
      throw new RuntimeException('Missing public order version.');
    }
    return $match[1];
  };
  $insertOrderLot = db()->prepare("INSERT INTO lots (lot_number,title,description,details,status,sale_location)
      VALUES (?,?,'','','published','markt')");
  $insertOrderArtist = db()->prepare("INSERT INTO lot_sellers (seller_type,name,artist_name,artist_published)
      VALUES ('kunstenaar',?,?,1)");
  $orderSettings = db()->query('SELECT is_published, catalog_split_active, show_artist_recruitment, show_artwork_recruitment FROM settings WHERE id=1')->fetch();
  $auctionNumbers = db()->query('SELECT id,auction_number FROM lots ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
  $orderLots = $orderArtists = [];
  try {
    foreach ([950001, 950002] as $nr) {
      $insertOrderLot->execute([$nr, 'CI volgordekavel '.$nr]);
      $orderLots[] = (int)db()->lastInsertId();
      $artistName = 'CI volgordekunstenaar '.$nr;
      $insertOrderArtist->execute([$artistName, $artistName]);
      $orderArtists[] = (int)db()->lastInsertId();
    }
    db()->exec('UPDATE settings SET is_published=1, catalog_split_active=0,
      show_artist_recruitment=1, show_artwork_recruitment=1 WHERE id=1');
    foreach ([$lotOrderPage, $artistOrderPage] as $route) {
      [$publicStatus] = request_page($route, anonymous: true);
      claim($publicStatus===303, 'Public order editor requires login');
    }
    [$adminStatus, $adminOrderPage] = request_page($lotOrderPage);
    claim($adminStatus===200 && str_contains($adminOrderPage,'>Kunstenaarsvolgorde</a>')
      && str_contains($adminOrderPage,'>Catalogusvolgorde</a>'), 'Administrator sees both ordering menu items');
    [$invalidCsrf] = request_page($lotOrderPage, ['csrf'=>'invalid','record_id'=>$orderLots[1],'position'=>1]);
    claim($invalidCsrf===403, 'Public order requires CSRF protection');
    db()->prepare("UPDATE admins SET role='assistant' WHERE id=?")->execute([$actor]);
    foreach ([$lotOrderPage, $artistOrderPage] as $route) {
      [$assistantGet] = request_page($route);
      [$assistantPost] = request_page($route, ['csrf'=>token($adminOrderPage),'record_id'=>$orderLots[1],'position'=>1]);
      claim($assistantGet===403 && $assistantPost===403, 'Assistant cannot open or change public order');
    }
    [, $assistantHome] = request_page('/admin/index.php');
    claim(!str_contains($assistantHome,'admin/catalogus-volgorde.php'), 'Assistant has no public order menu items');

    db()->prepare("UPDATE admins SET role='veilingmeester' WHERE id=?")->execute([$actor]);
    foreach ([[$lotOrderPage,$orderLots],[$artistOrderPage,$orderArtists]] as [$route,$records]) {
      [$status, $editor] = request_page($route);
      claim($status===200 && str_contains($editor,'draggable="true"')
          && str_contains($editor,'>Catalogusvolgorde</a>') && str_contains($editor,'>Kunstenaarsvolgorde</a>'),
        'Veilingmeester sees both menu items and can reorder with drag or input');
      $firstMove = ['csrf'=>token($editor),'record_id'=>$records[1],'position'=>1,'order_version'=>$orderVersion($editor)];
      [$status] = request_page($route, $firstMove);
      claim($status===303, 'First public order move saves');
      [$stale, $stalePage] = request_page($route, array_replace($firstMove,['record_id'=>$records[0]]));
      claim($stale===200 && str_contains($stalePage,'De volgorde is intussen veranderd'), 'Stale reorder is refused');
      [$status, $editor] = request_page($route);
      [$status] = request_page($route, ['csrf'=>token($editor),'record_id'=>$records[0],
        'position'=>2,'order_version'=>$orderVersion($editor)]);
      claim($status===303, 'Second public order move saves');
    }
    [$catalogStatus,$catalogPage] = request_page('/kavels.php', anonymous: true);
    [$lotDetailStatus,$lotDetail] = request_page('/kavel.php?nr=950002', anonymous: true);
    [$directoryStatus,$directory] = request_page('/kunstenaars.php', anonymous: true);
    [$artistDetailStatus,$artistDetail] = request_page('/kunstenaar.php?id='.$orderArtists[1].'&van=kunstenaars', anonymous: true);
    $before = static fn(string $html, string $first, string $second): bool =>
        ($left = strpos($html,$first)) !== false && ($right = strpos($html,$second)) !== false && $left < $right;
    claim($catalogStatus===200 && $before($catalogPage,'CI volgordekavel 950002','CI volgordekavel 950001')
      && $lotDetailStatus===200 && str_contains($lotDetail,'detail-side-nav-next" href="/kavel.php?nr=950001"'),
      'Catalog list and next-lot link use public positions');
    claim($directoryStatus===200 && $before($directory,'CI volgordekunstenaar 950002','CI volgordekunstenaar 950001')
      && $artistDetailStatus===200 && preg_match('~detail-side-nav-next" href="/kunstenaar\.php\?[^"]*id='.$orderArtists[0].'(?:&amp;|")~',$artistDetail)===1,
      'Artist list and next-artist link use public positions');
    db()->exec('UPDATE settings SET catalog_split_active=1 WHERE id=1');
    [$splitStatus,$splitDetail] = request_page('/kavel.php?nr=950002', anonymous: true);
    claim($splitStatus===200 && str_contains($splitDetail,'/kavels.php?deel=markt#kavelresultaten')
      && str_contains($splitDetail,'detail-side-nav-next" href="/kavel.php?nr=950001"'),
      'Split catalog navigation keeps the matching section and sort order');
    [$splitListStatus, $splitList] = request_page('/kavels.php?deel=markt&zoek=95000', anonymous: true);
    claim($splitListStatus===200 && $before($splitList,'CI volgordekavel 950002','CI volgordekavel 950001')
      && str_contains($splitList, 'name="prijs"'),
      'Dedicated market catalog filters results and keeps the configured order');
    claim(array_intersect_key(db()->query('SELECT id,auction_number FROM lots ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR),$auctionNumbers)===$auctionNumbers,
      'Public reorder preserves existing auction numbers');
    $firstOrderId = static function (string $html): int {
      preg_match('~<tbody>\s*<tr[^>]+data-id="(\d+)"~',$html,$match);
      return (int)($match[1]??0);
    };
    $insertOrderLot->execute([950003,'CI Verborgen conceptkavel']);
    $hiddenLotId = (int)db()->lastInsertId();
    $orderLots[] = $hiddenLotId;
    db()->prepare("UPDATE lots SET status='draft' WHERE id=?")->execute([$hiddenLotId]);
    $insertOrderArtist->execute(['CI Verborgen kunstenaar','CI Verborgen kunstenaar']);
    $hiddenArtistId = (int)db()->lastInsertId();
    $orderArtists[] = $hiddenArtistId;
    db()->prepare('UPDATE lot_sellers SET artist_published=2 WHERE id=?')->execute([$hiddenArtistId]);
    db()->prepare("UPDATE lots SET status='sold' WHERE id=?")->execute([$orderLots[0]]);
    [, $lotEditorOrder] = request_page($lotOrderPage);
    [, $artistEditorOrder] = request_page($artistOrderPage);
    claim(!str_contains($lotEditorOrder,'data-id="'.$hiddenLotId.'"')
      && str_contains($lotEditorOrder,'data-id="'.$orderLots[0].'"')
      && !str_contains($artistEditorOrder,'data-id="'.$hiddenArtistId.'"'), 'Ordering editors list only publicly visible records');
    claim(str_contains($lotEditorOrder, '<th>Foto</th><th>Kavel</th>')
      && !str_contains($lotEditorOrder, '<th>Status</th>')
      && str_contains($artistEditorOrder, '<th>Kunstenaar</th><th>Status</th>'),
      'Catalog order shows a photo column while artist order retains its status column');
    [$forgedMove, $forgedMoveBody] = request_page($lotOrderPage,['csrf'=>token($lotEditorOrder),
      'record_id'=>$hiddenLotId,'position'=>1,'order_version'=>$orderVersion($lotEditorOrder)]);
    claim($forgedMove===200 && str_contains($forgedMoveBody,'Kies een bestaande rij'), 'Hidden lot cannot be reordered by POST');

    [$status] = request_page('/admin/index.php',['csrf'=>token($lotEditorOrder),'action'=>'lot-status',
      'lot_id'=>$hiddenLotId,'status'=>'published']);
    [, $updatedLotOrder] = request_page($lotOrderPage);
    claim($status===303 && $firstOrderId($updatedLotOrder)===$hiddenLotId
      && strpos($updatedLotOrder,'data-id="'.$orderLots[1].'"') < strpos($updatedLotOrder,'data-id="'.$orderLots[0].'"'),
      'Inline publication prepends lot and preserves the previous relative order');
    [$directStatus] = request_page('/admin/index.php',['csrf'=>token($updatedLotOrder),'action'=>'lot-status',
      'lot_id'=>$orderLots[1],'status'=>'sold']);
    claim($directStatus===422,'Market sales cannot bypass registration via the general lot overview');
    [$enabled] = request_page('/admin/marktplaats.php',['csrf'=>token($updatedLotOrder),'action'=>'sales-toggle','enabled'=>'1','confirm_early_sale'=>'1']);
    [$status] = request_page('/admin/marktplaats.php',['csrf'=>token($updatedLotOrder),'action'=>'sale',
      'lot_id'=>$orderLots[1],'version'=>'0','price'=>'62']);
    [, $soldOrder] = request_page($lotOrderPage);
    claim($enabled===303 && $status===303 && $firstOrderId($soldOrder)===$hiddenLotId, 'Published-to-sold transition keeps the existing order');

    [, $newLotEditor] = request_page('/admin/kavel.php');
    [$status] = request_page('/admin/kavel.php',['csrf'=>token($newLotEditor),'action'=>'save','id'=>'0',
      'lot_number'=>'950004','title'=>'CI Rechtstreeks gepubliceerd kavel','status'=>'published','sale_location'=>'markt']);
    $directLotId = (int)(by_number(950004)['id']??0);
    if ($directLotId) $orderLots[] = $directLotId;
    [, $directLotOrder] = request_page($lotOrderPage);
    claim($status===303 && $directLotId>0 && $firstOrderId($directLotOrder)===$directLotId,
      'Saving a new published lot immediately places it first');

    db()->prepare("INSERT INTO seller_images (seller_id,image_kind,slot,path)
      SELECT ?,'portrait',1,path FROM seller_images WHERE id=?")->execute([$hiddenArtistId,$ownPortraitId]);
    $artistEditorUrl = '/admin/kunstenaar-bewerken.php?id='.$hiddenArtistId;
    [$noBuddyStatus,$noBuddyPage]=request_page($artistEditorUrl, [
      'csrf'=>token($artistEditorOrder),'action'=>'artist-publication',
      'seller_id'=>(string)$hiddenArtistId,'artist_status'=>'published'
    ]);
    claim($noBuddyStatus===200 && str_contains($noBuddyPage,'Kies een actieve gebruiker als buddy.')
      && (int)db()->query('SELECT artist_published FROM lot_sellers WHERE id='.$hiddenArtistId)->fetchColumn()===2,
      'Artist with a portrait and no buddy cannot be published');
    $artistWithoutBuddyPost=['csrf'=>token($artistEditorOrder),'action'=>'save','seller_id'=>(string)$hiddenArtistId,
      'seller_type'=>'kunstenaar','name'=>'CI Verborgen kunstenaar','email'=>'buddy-artist-ci@example.invalid',
      'artist_name'=>'CI Verborgen kunstenaar','artist_intro'=>'Nieuwe voorstelling'];
    [$status,$body]=request_page($artistEditorUrl,$artistWithoutBuddyPost+['buddy_admin_id'=>'']);
    claim($status===200 && str_contains($body,'Kies een actieve gebruiker als buddy.')
      && db()->query('SELECT artist_intro FROM lot_sellers WHERE id='.$hiddenArtistId)->fetchColumn()!=='Nieuwe voorstelling',
      'Artist editor refuses saving with an empty buddy and preserves the profile');
    [$status]=request_page($artistEditorUrl,$artistWithoutBuddyPost+['buddy_admin_id'=>(string)$actor]);
    claim($status===303 && (int)db()->query('SELECT buddy_admin_id FROM lot_sellers WHERE id='.$hiddenArtistId)->fetchColumn()===$actor,
      'Artist editor stores a selected active buddy');
    [$status] = request_page($artistEditorUrl,['csrf'=>token($artistEditorOrder),
      'action'=>'artist-publication','seller_id'=>(string)$hiddenArtistId,'artist_status'=>'published']);
    [, $updatedArtistOrder] = request_page($artistOrderPage);
    claim($status===303 && $firstOrderId($updatedArtistOrder)===$hiddenArtistId
      && strpos($updatedArtistOrder,'data-id="'.$orderArtists[1].'"') < strpos($updatedArtistOrder,'data-id="'.$orderArtists[0].'"'),
      'Artist publication prepends the artist and preserves the previous relative order');

    // Keep comparisons within the visible fixture cards and exercise both real publication paths.
    db()->prepare('UPDATE lots SET published_at=UTC_TIMESTAMP() WHERE id=?')->execute([$orderLots[1]]);
    db()->exec('UPDATE settings SET catalog_split_active=0 WHERE id=1');
    $badges = static function (string $html): array {
      preg_match_all('~<span class="(?:directory-badge|lot-sold-badge|lot-popular-tag|public-new-tag)(?: detail-[^"]+)?">(Verkocht|Populair|Nieuw)</span>~', $html, $matches);
      return $matches[1];
    };
    $cardBadges = static function (string $html, string $title, string $tag) use ($badges): array {
      preg_match_all('~<' . $tag . ' class="(?:directory-card|artists-overview-card)"[^>]*>.*?</' . $tag . '>~s', $html, $cards);
      foreach ($cards[0] as $card) {
        if (str_contains($card,$title)) return $badges($card);
      }
      throw new RuntimeException('Missing public fixture card: '.$title);
    };
    $recordPopularity = db()->prepare('INSERT INTO visitor_stats_lot_totals (visit_date,lot_id,visitor_days,views)
      VALUES (UTC_DATE()-INTERVAL 1 DAY,?,1,100000)');
    $recordPopularity->execute([$orderLots[1]]);
    $recordPopularity->execute([$directLotId]);
    catalog_popularity_refresh(db());
    [, $catalog] = request_page('/kavels.php', anonymous: true);
    [, $directory] = request_page('/kunstenaars.php', anonymous: true);
    claim($cardBadges($catalog,'CI volgordekavel 950002','article')===['Verkocht']
      && $cardBadges($catalog,'CI Rechtstreeks gepubliceerd kavel','article')===['Populair']
      && $cardBadges($catalog,'CI Verborgen conceptkavel','article')===['Nieuw'],
      'Catalog shows one badge with precedence Verkocht, Populair, Nieuw');
    [, $soldDetail] = request_page('/kavel.php?nr=950002', anonymous: true);
    [, $popularDetail] = request_page('/kavel.php?nr=950004', anonymous: true);
    claim($badges($soldDetail)===['Verkocht'] && $badges($popularDetail)===['Populair'],
      'Lot details show Verkocht before Populair');
    claim($cardBadges($directory,'CI Verborgen kunstenaar','a')===['Nieuw']
      && $cardBadges($directory,'CI volgordekunstenaar 950001','a')===[],
      'Directory uses the publication audit and leaves artists without an audit unmarked');

    db()->prepare('UPDATE lots SET published_at=UTC_TIMESTAMP()-INTERVAL 7 DAY WHERE id=?')->execute([$hiddenLotId]);
    db()->prepare('UPDATE artist_status_audit SET changed_at=UTC_TIMESTAMP()-INTERVAL 7 DAY WHERE seller_id=?')->execute([$hiddenArtistId]);
    [, $catalog] = request_page('/kavels.php', anonymous: true);
    [, $directory] = request_page('/kunstenaars.php', anonymous: true);
    claim(!in_array('Nieuw',$cardBadges($catalog,'CI Verborgen conceptkavel','article'),true)
      && $cardBadges($directory,'CI Verborgen kunstenaar','a')===[],
      'New badges expire at seven days for lots and artists');

    for ($index = 1; $index <= 7; $index++) {
      $artistName = 'CI paginakunstenaar ' . $index;
      $insertOrderArtist->execute([$artistName, $artistName]);
      $orderArtists[] = (int)db()->lastInsertId();
    }
    [$firstStatus, $firstPage] = request_page('/kunstenaars.php', anonymous: true);
    [$secondStatus, $secondPage] = request_page('/kunstenaars.php?pagina=2', anonymous: true);
    $artistLinks = static function (string $html): array {
      preg_match_all('~<a class="artists-overview-card" href="([^"]+)"~', $html, $matches);
      return $matches[1];
    };
    $firstLinks = $artistLinks($firstPage);
    $secondLinks = $artistLinks($secondPage);
    claim($firstStatus === 200 && $secondStatus === 200
      && count($firstLinks) === 5 && count($secondLinks) > 0 && count($secondLinks) <= 6
      && preg_match('~<div class="artists-overview-grid">\s*<article class="invitation-tile">~', $firstPage) === 1
      && !str_contains($secondPage, '<article class="invitation-tile">')
      && array_intersect($firstLinks, $secondLinks) === []
      && str_contains($firstPage, 'href="/kunstenaars.php?pagina=2">Volgende')
      && str_contains($secondPage, 'href="/kunstenaars.php">← Vorige'),
      'Artist directory paginates without repeating cards or exceeding six per page');

    for ($number = 951001; $number <= 951007; $number++) {
      $insertOrderLot->execute([$number, 'CI uitnodigingskavel ' . $number]);
      $orderLots[] = (int)db()->lastInsertId();
    }
    db()->exec('UPDATE settings SET show_artist_recruitment=0, show_artwork_recruitment=1 WHERE id=1');
    [, $artistsWithoutRecruitment] = request_page('/kunstenaars.php', anonymous: true);
    [, $lotsWithRecruitment] = request_page('/kavels.php', anonymous: true);
    claim(!str_contains($artistsWithoutRecruitment, 'class="invitation-tile"')
      && !str_contains($artistsWithoutRecruitment, 'class="artists-overview-invite')
      && count($artistLinks($artistsWithoutRecruitment)) === 6
      && str_contains($lotsWithRecruitment, 'class="invitation-tile"')
      && str_contains($lotsWithRecruitment, 'class="directory-offer'),
      'Disabling artist recruitment removes its tile and banner without consuming a pagination slot or hiding lot invitations');

    db()->exec('UPDATE settings SET show_artist_recruitment=1, show_artwork_recruitment=0 WHERE id=1');
    [, $artistsWithRecruitment] = request_page('/kunstenaars.php', anonymous: true);
    [, $lotsWithoutRecruitment] = request_page('/kavels.php', anonymous: true);
    [, $laterLotsWithoutRecruitment] = request_page('/kavels.php?pagina=2', anonymous: true);
    claim(str_contains($artistsWithRecruitment, 'class="invitation-tile"')
      && !str_contains($lotsWithoutRecruitment, 'class="invitation-tile"')
      && !str_contains($lotsWithoutRecruitment, 'class="directory-offer')
      && !str_contains($laterLotsWithoutRecruitment, 'class="directory-offer')
      && substr_count($lotsWithoutRecruitment, 'class="directory-card"') === 6,
      'Disabling artwork recruitment removes its tile and banners on all pages and restores the lot slot');

    $publicLotStates = db()->query("SELECT id, status FROM lots WHERE status IN ('published','sold') ORDER BY id")
      ->fetchAll(PDO::FETCH_KEY_PAIR);
    $setLotStatus = db()->prepare('UPDATE lots SET status=?, updated_at=updated_at WHERE id=?');
    $firstLotsNotice = 'Binnenkort worden hier de eerste kavels van de veiling gepubliceerd.';
    $moreLotsNotice = 'Binnenkort worden er nog meer kavels bekend gemaakt.';
    try {
      db()->exec("UPDATE lots SET status='draft', updated_at=updated_at WHERE status IN ('published','sold')");
      foreach (array_slice(array_keys($publicLotStates), 0, 3) as $countVisible => $lotId) {
        [, $directory] = request_page('/kavels.php', anonymous: true);
        claim(str_contains($directory, $firstLotsNotice) === ($countVisible === 0)
          && str_contains($directory, $moreLotsNotice) === ($countVisible > 0),
          'Lot catalogue shows the publication notice for ' . $countVisible . ' public lots');
        $setLotStatus->execute(['published', $lotId]);
      }
      [, $directory] = request_page('/kavels.php', anonymous: true);
      [, $filteredDirectory] = request_page('/kavels.php?zoek=ci-geen-kavel-12901', anonymous: true);
      claim(!str_contains($directory, $firstLotsNotice) && !str_contains($directory, $moreLotsNotice)
        && str_contains($filteredDirectory, 'Geen kavels gevonden')
        && !str_contains($filteredDirectory, $firstLotsNotice),
        'Three public lots need no notice and an empty search retains its filter message');
    } finally {
      foreach ($publicLotStates as $lotId => $lotStatus) $setLotStatus->execute([$lotStatus, $lotId]);
    }
  } finally {
    db()->prepare("UPDATE admins SET role='administrator' WHERE id=?")->execute([$actor]);
    db()->prepare('UPDATE settings SET is_published=?, catalog_split_active=?, show_artist_recruitment=?, show_artwork_recruitment=? WHERE id=1')
      ->execute([$orderSettings['is_published'], $orderSettings['catalog_split_active'],
        $orderSettings['show_artist_recruitment'], $orderSettings['show_artwork_recruitment']]);
    db()->exec('UPDATE lots SET public_position=NULL,updated_at=updated_at');
    db()->exec('UPDATE lot_sellers SET public_position=NULL,updated_at=updated_at');
    $removePopularity = db()->prepare('DELETE FROM visitor_stats_lot_totals WHERE lot_id=?');
    foreach ($orderLots as $id) {
      $removePopularity->execute([$id]);
      db()->prepare('DELETE FROM marketplace_sale_events WHERE lot_id=?')->execute([$id]);
      db()->prepare('DELETE FROM lots WHERE id=?')->execute([$id]);
    }
    foreach ($orderArtists as $id) db()->prepare('DELETE FROM lot_sellers WHERE id=?')->execute([$id]);
  }

  // A selected assistant can sell a published market lot without a list price.
  $marketNumber=950101;
  db()->prepare("INSERT INTO lots (lot_number,title,description,details,status,sale_location)
      VALUES (?,'CI Marktplaats','','','published','markt')")->execute([$marketNumber]);
  $marketId=(int)db()->lastInsertId();
  $marketPage='/admin/marktplaats.php?q='.$marketNumber;
  [, $marketHtml]=request_page($marketPage);
  $marketToken=token($marketHtml);
  $marketPost=['csrf'=>$marketToken,'action'=>'sale','lot_id'=>$marketId,'version'=>'0'];
  try {
    $marketPositionsBefore=db()->query('SELECT id,market_position FROM lots ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    db()->exec('UPDATE marketplace_access SET enabled=0 WHERE id=1');
    foreach (['administrator','veilingmeester'] as $managerRole) {
      db()->prepare('UPDATE admins SET role=? WHERE id=?')->execute([$managerRole,$actor]);
      [, $closedMarket]=request_page($marketPage);
      $pricePost=['csrf'=>$marketToken,'action'=>'market-price','lot_id'=>$marketId];
      [$invalidMarketPrice]=request_page($marketPage,$pricePost+['market_price'=>'0.5','previous_market_price'=>'']);
      [$savedMarketPrice]=request_page($marketPage,$pricePost+['market_price'=>'0','previous_market_price'=>'']);
      $storedMarketPrice=by_number($marketNumber)['market_price'];
      [$staleMarketPrice]=request_page($marketPage,$pricePost+['market_price'=>'20','previous_market_price'=>'']);
      [$clearedMarketPrice]=request_page($marketPage,$pricePost+['market_price'=>'','previous_market_price'=>(string)$storedMarketPrice]);
      claim(str_contains($closedMarket,'Weet je zeker dat je de marktprijs wilt aanpassen?')
        && $invalidMarketPrice===422 && $savedMarketPrice===303 && $storedMarketPrice!==null && (int)$storedMarketPrice===0
        && $staleMarketPrice===409 && $clearedMarketPrice===303 && by_number($marketNumber)['market_price']===null,
        'Both marketplace managers can change or clear a whole-euro asking price after prompting for confirmation');
      [$blockedSale]=request_page($marketPage,$marketPost+['price'=>'65']);
      $allMarketPage='/admin/marktplaats.php?sold=1';
      [, $marketOrderPage]=request_page($allMarketPage);
      $move=['csrf'=>$marketToken,'action'=>'reorder','lot_id'=>$marketId,'position'=>'1','order_version'=>$orderVersion($marketOrderPage)];
      [$filteredMove]=request_page($marketPage.'&sold=1',$move);
      [$availableMove]=request_page('/admin/marktplaats.php',$move);
      [$moved]=request_page($allMarketPage,$move);
      claim($filteredMove===422 && $availableMove===422 && $moved===303
        && (int)db()->query('SELECT market_position FROM lots WHERE id='.$marketId)->fetchColumn()===1,
        'Marketplace managers can move an available lot only in the unfiltered All lots view');
      [, $orderBeforeStart]=request_page($allMarketPage);
      $move['order_version']=$orderVersion($orderBeforeStart);
      $move['position']='2';
      $startSale=['csrf'=>$marketToken,'action'=>'sales-toggle','enabled'=>'1'];
      [$started,$startNotice]=request_page($marketPage,$startSale);
      if (marketplace_requires_open_confirmation()) {
        claim($started===200 && str_contains($startNotice,'De verkoopdagen beginnen pas eind september 2027.')
          && str_contains($startNotice,'Ja, open de marktplaats')
          && !db()->query('SELECT enabled FROM marketplace_access WHERE id=1')->fetchColumn(),
          'Starting early shows an explicit confirmation and keeps sales closed');
        [$started]=request_page($marketPage,$startSale+['confirm_early_sale'=>'1']);
      }
      [, $openMarket]=request_page($allMarketPage);
      [$openOrder]=request_page($allMarketPage,$move);
      claim($blockedSale===409 && $started===303 && str_contains($closedMarket,'Start verkoop')
        && $openOrder===303 && str_contains($openMarket,'draggable="true"')
        && str_contains($openMarket,'<th scope="col">Verplaatsen</th>')
        && (int)db()->query('SELECT market_position FROM lots WHERE id='.$marketId)->fetchColumn()===2,
        'Both marketplace managers can reorder from All lots during sales');
      [$stopped]=request_page($marketPage,['csrf'=>$marketToken,'action'=>'sales-toggle','enabled'=>'0']);
      claim($stopped===303,'Marketplace managers can stop sales');
    }
    [, $withoutMarketPrice]=request_page($marketPage.'&prijs=zonder');
    claim(str_contains($withoutMarketPrice,'Marktplaats organisatie')
      && str_contains($withoutMarketPrice,'>Kavels zonder marktprijs</small>')
      && str_contains($withoutMarketPrice,'type="hidden" name="prijs" value="zonder"')
      && str_contains($withoutMarketPrice,'CI Marktplaats')
      && !str_contains($withoutMarketPrice,'<th scope="col">Verplaatsen</th>'),
      'Missing market price tile filters the list and keeps that filter during search');
    db()->prepare('UPDATE lots SET market_price=0 WHERE id=?')->execute([$marketId]);
    [, $marketPriceZero]=request_page($marketPage.'&prijs=zonder');
    db()->prepare('UPDATE lots SET market_price=NULL WHERE id=?')->execute([$marketId]);
    claim(!str_contains($marketPriceZero,'CI Marktplaats'),'An explicitly saved zero marketplace price is not missing');
    db()->prepare("UPDATE admins SET role='assistant' WHERE id=?")->execute([$actor]);
    [$closedStatus,$closedForAssistant]=request_page($marketPage);
    [, $assistantOverview]=request_page('/admin/index.php');
    [$deniedStart]=request_page($marketPage,['csrf'=>$marketToken,'action'=>'sales-toggle','enabled'=>'1']);
    [$deniedMove]=request_page('/admin/marktplaats.php',$move);
    [$deniedMarketPrice]=request_page($marketPage,$pricePost+['market_price'=>'20','previous_market_price'=>'']);
    claim($closedStatus===200 && $deniedStart===403 && $deniedMove===403 && $deniedMarketPrice===403
      && !str_contains($closedForAssistant,'name="market_price"')
      && str_contains($assistantOverview,'href="/admin/marktplaats.php"')
      && str_contains($closedForAssistant,'Verkoop gesloten') && !str_contains($closedForAssistant,'Verkoop registreren')
      && !str_contains($closedForAssistant,'<th scope="col">Acties</th>')
      && !str_contains($closedForAssistant,'<th scope="col">Verkoopdetails</th>'),
      'All assistants can view Marketplace while sales are closed, without managing sales or order');
    db()->exec('UPDATE marketplace_access SET enabled=1 WHERE id=1');
    [$allowed,$assistantMarket]=request_page($marketPage);
    claim($allowed===200 && str_contains($assistantMarket,'Verkoop registreren') && !str_contains($assistantMarket,'Stop verkoop')
      && str_contains($assistantMarket,'<th scope="col">Acties</th>')
      && !str_contains($assistantMarket,'<th scope="col">Verkoopdetails</th>'),
      'Any assistant can register sales when a manager opens sales');
    [, $pagedMarket]=request_page($marketPage.'&per_page=50&pagina=99');
    claim(str_contains($pagedMarket,'class="dashboard-filters"') && str_contains($pagedMarket,'class="dashboard-table"')
      && str_contains($pagedMarket,'value="50" selected') && str_contains($pagedMarket,'Pagina 1 / 1')
      && str_contains($pagedMarket,'CI Marktplaats'),
      'Marketplace retains the requested page size and clamps an out-of-range filtered page');
    foreach (['0','-1','6.5','6.0'] as $invalidPrice) {
      [$invalidSale]=request_page($marketPage,$marketPost+['price'=>$invalidPrice]);
      claim($invalidSale===422 && by_number($marketNumber)['status']==='published','Invalid sale price leaves the lot available');
    }
    [$sold]=request_page($marketPage,$marketPost+['price'=>'65']);
    [$duplicate]=request_page($marketPage,$marketPost+['price'=>'70']);
    $event=db()->query('SELECT * FROM marketplace_sale_events WHERE lot_id='.$marketId)->fetch();
    claim($sold===303 && $duplicate===409 && (int)$event['sale_price']===65
      && (int)$event['actor_id']===$actor && $event['occurred_at']!==null && by_number($marketNumber)['market_price']===null
      && (int)by_number($marketNumber)['market_position']===2,
      'Sale is registered once and keeps the original market price and position');
    [, $filteredMarket]=request_page($marketPage);
    [, $soldMarket]=request_page($marketPage.'&sold=1');
    [, $soldOnly]=request_page($marketPage.'&sold=only');
    claim(str_contains($soldOnly,'dashboard-two-tiles') && str_contains($soldOnly,'type="hidden" name="sold" value="only"')
      && !str_contains($soldOnly,'<select name="sold">')
      && str_contains($soldOnly,'CI Marktplaats') && str_contains($soldOnly,'Verkocht voor € 65')
      && !str_contains($soldOnly,'<th scope="col">Status</th>'),
      'Sold filter shows sold market lots with history and a compact table');
    claim(!str_contains($filteredMarket,'CI Marktplaats') && str_contains($soldMarket,'Verkoophistoriek')
      && !str_contains($soldMarket,'Verkoop terugdraaien'),'Assistants can view sold history without correction controls');
    $reversal=['csrf'=>$marketToken,'action'=>'reversal','lot_id'=>$marketId,'version'=>(string)$event['id']];
    [$denyReversal]=request_page($marketPage,$reversal);
    claim($denyReversal===403,'Assistant cannot reverse a sale');
    $marketLotEditor='/admin/kavel.php?id='.$marketId;
    $correction=['csrf'=>$marketToken,'action'=>'correct-market-sale','price'=>'72','version'=>(string)$event['id']];
    [, $assistantEditor]=request_page($marketLotEditor);
    [$denyCorrection]=request_page($marketLotEditor,$correction);
    claim($denyCorrection===403 && str_contains($assistantEditor,'<strong>Status:</strong> Verkocht')
      && str_contains($assistantEditor,'Verkoopprijs: <strong>€ 65</strong>')
      && str_contains($assistantEditor,'id="lot-seller-payout">€ 0</strong>')
      && !str_contains($assistantEditor,'lot-sale-correction-form') && !str_contains($assistantEditor,'Prijs corrigeren'),
      'Assistant sees sold status, recorded sale price and payout without correction rights');
    db()->exec('UPDATE marketplace_access SET enabled=0 WHERE id=1');
    [$revoked]=request_page($marketPage,$marketPost+['price'=>'70']);
    claim($revoked===409,'Stopping sales rejects a subsequent submission from an already open form');
    db()->prepare("UPDATE admins SET role='administrator' WHERE id=?")->execute([$actor]);
    $setSellerPercentage=db()->prepare('UPDATE lots SET seller_percentage=? WHERE id=?');
    $setSalePrice=db()->prepare('UPDATE marketplace_sale_events SET sale_price=? WHERE id=?');
    $originalSellerPercentage=by_number($marketNumber)['seller_percentage'];
    try {
      foreach ([[0,600,'€ 0'],[30,199,'€ 0'],[30,200,'€ 60'],[30,501,'€ 150,30'],
                [60,199,'€ 0'],[60,200,'€ 60'],[60,499,'€ 149,70'],[60,500,'€ 300'],[60,501,'€ 300,60']] as [$percent,$price,$expectedPayout]) {
        $setSellerPercentage->execute([$percent,$marketId]);
        $setSalePrice->execute([$price,$event['id']]);
        [$editorStatus,$valuation]=request_page($marketLotEditor);
        claim($editorStatus===200 && str_contains($valuation,'id="lot-seller-payout">'.$expectedPayout.'</strong>'),
          'Seller payout '.$percent.'% at € '.$price.' is '.$expectedPayout);
      }
    } finally {
      $setSellerPercentage->execute([$originalSellerPercentage,$marketId]);
      $setSalePrice->execute([$event['sale_price'],$event['id']]);
    }
    $allMarketPage='/admin/marktplaats.php?sold=1';
    [, $allMarketHtml]=request_page($allMarketPage);
    [$soldMove]=request_page($allMarketPage,['csrf'=>$marketToken,'action'=>'reorder','lot_id'=>$marketId,
      'position'=>'1','order_version'=>$orderVersion($allMarketHtml)]);
    claim($soldMove===303 && (int)by_number($marketNumber)['market_position']===1 && by_number($marketNumber)['status']==='sold',
      'A marketplace manager can move a sold lot without reversing its sale or removing it from the marketplace');
    [, $managerMarket]=request_page($marketPage.'&sold=only');
    $oldCorrection=$correction;
    $oldCorrection['action']='correction';
    $oldCorrection['lot_id']=$marketId;
    [$marketCorrectionDenied]=request_page($marketPage,$oldCorrection);
    claim($marketCorrectionDenied===422 && !str_contains($managerMarket,'Prijs corrigeren')
      && str_contains($managerMarket,'<th scope="col">Verkoopdetails</th>')
      && !str_contains($managerMarket,'<th scope="col">Acties</th>')
      && str_contains($managerMarket,'Verkoop terugdraaien'),
      'Closed Marketplace shows sold details and reversal without an empty sales action column');
    foreach (['administrator'=>'72','veilingmeester'=>'75'] as $managerRole=>$correctedPrice) {
      db()->prepare('UPDATE admins SET role=? WHERE id=?')->execute([$managerRole,$actor]);
      [, $soldEditor]=request_page($marketLotEditor);
      $correction['price']=$correctedPrice;
      [$corrected]=request_page($marketLotEditor,$correction);
      [$staleCorrection]=request_page($marketLotEditor,$correction);
      $event=db()->query('SELECT * FROM marketplace_sale_events WHERE lot_id='.$marketId.' ORDER BY id DESC LIMIT 1')->fetch();
      claim(str_contains($soldEditor,'value="correct-market-sale"') && $corrected===303 && $staleCorrection===409
        && $event['event_type']==='correction' && (string)$event['sale_price']===$correctedPrice
        && (int)$event['actor_id']===$actor && by_number($marketNumber)['market_price']===null,
        'A '.$managerRole.' can correct the sale from the lot editor, with an audit event and version checks');
      $correction['version']=$reversal['version']=(string)$event['id'];
    }
    db()->prepare("UPDATE admins SET role='administrator' WHERE id=?")->execute([$actor]);
    [$blockedDelete]=request_page($marketLotEditor,['csrf'=>$marketToken,'action'=>'delete-lot']);
    [$blockedTransfer,$transferBody]=request_page('/admin/kavel.php?id='.$marketId,['csrf'=>$marketToken,'action'=>'save',
      'lot_number'=>$marketNumber,'title'=>'CI Marktplaats','donation_confirmed'=>'1','status'=>'published','sale_location'=>'veiling']);
    claim($blockedDelete===403 && $blockedTransfer===200 && str_contains($transferBody,'Draai de verkoop eerst terug'),
      'Even an administrator cannot delete or move a sold market lot');
    [$reversed]=request_page($marketPage,$reversal);
    $last=(string)db()->query('SELECT MAX(id) FROM marketplace_sale_events WHERE lot_id='.$marketId)->fetchColumn();
    $newSale=$marketPost;
    $newSale['version']=$last;
    db()->exec('UPDATE marketplace_access SET enabled=1 WHERE id=1');
    [$resold]=request_page($marketPage,$newSale+['price'=>'82']);
    claim($reversed===303 && $resold===303 && (int)by_number($marketNumber)['market_position']===1
      && (int)db()->query('SELECT COUNT(*) FROM marketplace_sale_events WHERE lot_id='.$marketId)->fetchColumn()===5,
      'Corrections, reversal and resale append distinct events');
  } finally {
    db()->prepare("UPDATE admins SET role='administrator' WHERE id=?")->execute([$actor]);
    db()->exec('UPDATE marketplace_access SET enabled=0 WHERE id=1');
    $restoreMarketPosition=db()->prepare('UPDATE lots SET market_position=? WHERE id=?');
    foreach ($marketPositionsBefore as $positionId=>$positionValue) $restoreMarketPosition->execute([$positionValue,$positionId]);
    db()->prepare('DELETE FROM marketplace_sale_events WHERE lot_id=?')->execute([$marketId]);
    db()->prepare('DELETE FROM lots WHERE id=?')->execute([$marketId]);
  }

  $bidLot=(int)db()->query("SELECT id FROM lots WHERE sale_location='veiling' LIMIT 1")->fetchColumn();
  $bidPage='/admin/veiling-organisatie.php?startbod=zonder';
  [, $bidForm]=request_page('/admin/veiling-organisatie.php');
  $oldBid=db()->query('SELECT starting_bid FROM lots WHERE id='.$bidLot)->fetchColumn();
  try {
    $bidPost=['csrf'=>token($bidForm),'action'=>'startbid','lot_id'=>$bidLot,'previous_bid'=>(string)$oldBid];
    [$invalidBid,$invalidBidBody]=request_page($bidPage,$bidPost+['starting_bid'=>'-1']);
    [$filteredMove]=request_page($bidPage,['csrf'=>token($bidForm),'lot_id'=>$bidLot,'position'=>'1']);
    [$savedBid]=request_page($bidPage,$bidPost+['starting_bid'=>'0']);
    [, $withoutBidPage]=request_page($bidPage);
    $noMissingBid=(int)db()->query("SELECT COUNT(*) FROM lots WHERE sale_location='veiling'
      AND (starting_bid IS NULL OR starting_bid<0 OR starting_bid<>FLOOR(starting_bid))")->fetchColumn()===0;
    claim(str_contains($bidForm,'>Alle kavels</small>') && str_contains($withoutBidPage,'>Kavels zonder startbod</small>')!==$noMissingBid
      && !str_contains($withoutBidPage,'data-id="'.$bidLot.'"') && !str_contains($withoutBidPage,'id="auction-drop-form"'),
      'Auction filter tiles preserve startbid editing and hide newly completed lots without enabling reorder');
    $savedStartBid=db()->query('SELECT starting_bid FROM lots WHERE id='.$bidLot)->fetchColumn();
    claim(str_contains($bidForm,'Weet je zeker dat je het startbod wilt aanpassen?')
      && $invalidBid===200 && str_contains($invalidBidBody,'vanaf € 0') && $filteredMove===422
      && $savedBid===303 && $savedStartBid!==null && (int)$savedStartBid===0,
      'Inline startbid accepts an explicit zero and rejects a negative amount');
  } finally {
    db()->prepare('UPDATE lots SET starting_bid=? WHERE id=?')->execute([$oldBid,$bidLot]);
  }

  [, $zeroPriceEditor]=request_page('/admin/kavel.php');
  [$zeroPriceStatus]=request_page('/admin/kavel.php',['csrf'=>token($zeroPriceEditor),'action'=>'save','id'=>'0',
    'lot_number'=>'950102','title'=>'CI Kavel met nulprijzen','status'=>'draft','sale_location'=>'veiling',
    'starting_bid'=>'0','market_price'=>'0']);
  $zeroPriceLot=by_number(950102);
  claim($zeroPriceStatus===303 && isset($zeroPriceLot['starting_bid'],$zeroPriceLot['market_price'])
    && (int)$zeroPriceLot['starting_bid']===0 && (int)$zeroPriceLot['market_price']===0,
    'Kavel editor accepts zero for both the auction starting bid and the marketplace asking price');
  db()->exec('DELETE FROM lots WHERE lot_number=950102');

  // Logout is a state-changing action and must require a valid POST + CSRF.
  [$status] = request_page('/admin/logout.php');
  claim($status === 405, 'Authenticated GET logout is rejected without destroying session');
  [$status, $stillLoggedIn] = request_page('/admin/kavel.php');
  claim($status === 200 && str_contains($stillLoggedIn, 'lot-editor-form'), 'GET logout keeps authenticated session');
  [$status] = request_page('/admin/logout.php', ['csrf' => 'invalid']);
  claim($status === 403, 'Logout POST without a valid CSRF token is refused');
  [$status, $stillLoggedIn] = request_page('/admin/kavel.php');
  claim($status === 200 && str_contains($stillLoggedIn, 'lot-editor-form'), 'Rejected logout POST preserves authenticated session');
  [$status] = request_page('/admin/logout.php', ['csrf' => token($stillLoggedIn)]);
  claim($status === 303, 'Valid logout POST redirects to login');
  [$status] = request_page('/admin/kavel.php');
  claim($status === 303, 'Admin route is protected after logout');
  [$status] = request_page('/admin/logout.php');
  claim($status === 303, 'Unauthenticated logout remains behind login');

  echo "Kavel editor integration: {$count} checks passed on isolated localhost/MySQL.\n";
} finally {
  foreach (glob($fixtures.'/*') ?: [] as $item) @unlink($item);
  @rmdir($fixtures);
  @unlink($jar);
}
