<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/private/bootstrap.php';
require_once dirname(__DIR__,2).'/private/artist_submissions.php';
if (PHP_SAPI!=='cli' || !artist_local_preview() || (cfg('database')['host']??'')!=='preview-db' || db()->query('SELECT DATABASE()')->fetchColumn()!=='auction_test') throw new RuntimeException('Uitsluitend voor de geïsoleerde preview.');
$pdo=db();
if (!$pdo->query("SHOW COLUMNS FROM lot_sellers LIKE 'submission_hash'")->fetch()) {
    $sql=file_get_contents(dirname(__DIR__,2).'/database/migrations/20261129_artist_submissions.sql');
    $pdo->exec($sql);
}
catalog_lock_for_request($pdo);
$photo=base64_encode(file_get_contents(dirname(__DIR__,2).'/catalogus-public/assets/voorbeeld-elise-van-acker-portret.webp'));
$examples = [
    'nieuw' => ['Linde', null],
    'sara' => ['Sara', null],
    'daan' => ['Daan', null],
    'dubbel' => ['Mira', 2],
    'gepubliceerd' => ['Noor', 1],
];
foreach ($examples as $fixture => [$name, $internalStatus]) {
    $email='atelier-'.$fixture.'@example.invalid';
    if ($internalStatus !== null) {
        $find=$pdo->prepare('SELECT id FROM lot_sellers WHERE email=? AND submission_hash IS NULL');
        $find->execute([$email]);
        if (!$find->fetchColumn()) {
            $artist='Atelier '.$name.' (intern)';
            $pdo->prepare("INSERT INTO lot_sellers (seller_type,name,email,artist_name,artist_published,creator_role,created_by_name)
                VALUES ('kunstenaar',?,?,?,?, 'assistant','Previewassistent')")->execute([$artist,$email,$artist,$internalStatus]);
            $pdo->prepare("INSERT INTO seller_images (seller_id,image_kind,slot,path,submission_webp) VALUES (?,'portrait',1,?,?)")
                ->execute([(int)$pdo->lastInsertId(),'kunstenaarsfoto.php?ref='.bin2hex(random_bytes(16)),$photo]);
        }
    }
    try {
        artist_submission_save($pdo,['artist_name'=>'Atelier '.$name.' (extern)','email'=>$email,'artist_intro'=>'Een fictieve aanvraag voor de lokale preview.'],['portrait'=>$photo]);
    } catch (DomainException $error) {
        if ($error->getMessage()!==ARTIST_DUPLICATE) throw $error;
    }
}
echo "Lokale beoordelingsvoorbeelden beschikbaar.\n";
