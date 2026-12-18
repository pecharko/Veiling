<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/private/bootstrap.php';
require_once dirname(__DIR__,2).'/private/artist_submissions.php';
if (PHP_SAPI!=='cli' || !artist_local_preview() || (cfg('database')['host']??'')!=='preview-db' || db()->query('SELECT DATABASE()')->fetchColumn()!=='auction_test') throw new RuntimeException('Isolated preview required');
require_once dirname(__DIR__,2).'/private/snapshots.php';
function expect(bool $ok,string $description): void {
    if (!$ok) throw new RuntimeException($description);
}
if (($argv[1]??'')==='race') {
    try {
        catalog_lock_for_request(db());
        artist_submission_save(db(),['artist_name'=>'Gelijktijdige preview','email'=>$argv[2]],[]);
        echo 'created';
    } catch (DomainException) { echo 'duplicate'; }
    exit;
}
function request(string $path, ?array $data=null): array {
    $c=curl_init('http://127.0.0.1:8080/'.$path);
    curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>25]);
    if ($data!==null) curl_setopt_array($c,[CURLOPT_POSTFIELDS=>$data,CURLOPT_HTTPHEADER=>['X-Artist-Proposal: 1']]);
    $body=curl_exec($c);
    return [(int)curl_getinfo($c,CURLINFO_RESPONSE_CODE),$body,curl_getinfo($c,CURLINFO_REDIRECT_URL)];
}
$pdo=db();
$email='flow-'.bin2hex(random_bytes(8)).'@example.invalid';
$raceEmail='race-'.$email;
$image=dirname(__DIR__,2).'/catalogus-public/assets/voorbeeld-elise-van-acker-portret.webp';
$artistName='Proefatelier '.substr($email,5,16);
$payload=['artist_name'=>$artistName,'email'=>$email,'cf-turnstile-response'=>'XXXX.DUMMY.TOKEN.XXXX'];
foreach (['portrait','work1','work2','work3'] as $slot) $payload[$slot]=new CURLFile($image,'image/webp','test.webp');
$hash=artist_submission_hash($email);
$actor=(int)$pdo->query("SELECT id FROM admins WHERE email='ci-admin@example.invalid'")->fetchColumn();
$internalId=null;
$linkedLotId=null;
try {
    catalog_data_lock($pdo);
    try {
        $internalId=seller_save($pdo,null,['seller_type'=>'kunstenaar','name'=>'Interne test','artist_name'=>'Interne test','email'=>$email],$actor,'assistant');
    } finally { catalog_data_unlock($pdo); }
    $overview=$pdo->query('SELECT show_artists_overview FROM settings WHERE id=1')->fetchColumn();
    $publicationMail=$pdo->query('SELECT enabled FROM artist_publication_mail_settings WHERE id=1')->fetchColumn();
    try {
        $pdo->exec('UPDATE settings SET show_artists_overview=0 WHERE id=1');
        $pdo->exec('INSERT INTO artist_publication_mail_settings (id,enabled) VALUES (1,0) ON DUPLICATE KEY UPDATE enabled=0');
        [$code,$body]=request('kunstenaarsformulier.php',$payload);
    } finally {
        $pdo->prepare('UPDATE settings SET show_artists_overview=? WHERE id=1')->execute([$overview]);
        if ($publicationMail===false) {
            $pdo->exec('DELETE FROM artist_publication_mail_settings WHERE id=1');
        } else {
            $pdo->prepare('UPDATE artist_publication_mail_settings SET enabled=? WHERE id=1')->execute([$publicationMail]);
        }
    }
    expect($code===200 && json_decode($body,true)['ok'],'Four-photo submission: '.$code);
    $receipts=static function () use ($email): array {
        $messages=array_map('file_get_contents',glob(sys_get_temp_dir().'/artist-preview-mail/*.eml') ?: []);
        return array_values(array_filter($messages,static fn($message)=>str_starts_with($message,"To: ".$email."\nFrom: veiling@41lokeren.be\n")));
    };
    $history=$pdo->prepare('SELECT mail_kind FROM artist_publication_mail_history WHERE artist_name=? ORDER BY id');
    $receipt=$receipts();
    expect(count($receipt)===1 && str_contains($receipt[0],'Dag '.$artistName.',')
        && str_contains($receipt[0],'neemt binnenkort contact met je op'),'Receipt arrives with public directory and publication emails off');
    expect(request('kunstenaarsformulier.php',$payload)[0]===409 && $receipts()===$receipt,'Duplicate does not send a second receipt');
    $history->execute([$artistName]);
    expect($history->fetchAll(PDO::FETCH_COLUMN)===['receipt'],'Accepted receipt is in the shared history once');
    $find=$pdo->prepare('SELECT id FROM lot_sellers WHERE submission_hash=?');
    $find->execute([$hash]); $id=(int)$find->fetchColumn();
    $images=$pdo->prepare('SELECT path FROM seller_images WHERE seller_id=?');
    $images->execute([$id]); $rows=$images->fetchAll();
    expect(count($rows)===4 && count(array_filter($rows,static fn($row)=>artist_private_photo_bytes($row['path'])!==null))===4,'Private WebP storage');
    $url=$rows[0]['path'];
    $storageName=basename(artist_private_photo_file($url));
    [, $directBody]=request('private/artist-photos/'.$storageName);
    expect(is_string($directBody) && !artist_private_photo_valid($directBody),
        'Private file is not served directly from the public document root');
    $profileUnavailable=static function () use ($id): bool {
        [$status, , $redirect]=request('kunstenaar.php?id='.$id);
        return in_array($status,[302,303],true) && is_string($redirect)
            && str_ends_with($redirect,'/index.php?kunstenaar=niet-beschikbaar');
    };
    expect(request($url)[0]===404 && $profileUnavailable(),'Unpublished photo and profile hidden');
    $byId=array_column(seller_list($pdo),null,'id');
    $submittedAt=new DateTimeImmutable($byId[$id]['created_at'] ?? '1970-01-01',new DateTimeZone('UTC'));
    expect(abs(time()-$submittedAt->getTimestamp())<60,'Submission stores its creation time in UTC');
    expect((int)$byId[$id]['duplicate_profile']===1 && (int)$byId[$internalId]['duplicate_profile']===1,'Both duplicates visible');
    expect($byId[$internalId]['creator_role']==='assistant' && $byId[$internalId]['submission_hash']===null,'Internal origin preserved');
    $edit=$byId[$id]; $edit['artist_intro']='Bijgewerkt in beheer'; $edit['buddy_admin_id']=$actor;
    catalog_data_lock($pdo);
    try { seller_save($pdo,$id,$edit,$actor,'administrator'); }
    finally { catalog_data_unlock($pdo); }
    $edited=array_column(seller_list($pdo),null,'id')[$id];
    expect($edited['submission_hash']===$hash && (int)$edited['updated_by_admin_id']===$actor,'External origin and last editor independent');
    catalog_data_lock($pdo);
    try {
        seller_set_artist_publication($pdo,$id,1,'veilingmeester',$actor);
        foreach (['administrator','veilingmeester'] as $role) {
            try { seller_delete($pdo,$id,$role,$actor); throw new RuntimeException('Published external artist deletion accepted'); }
            catch(InvalidArgumentException $error) { expect(str_contains($error->getMessage(),'Trek eerst de publicatie in'),'Published external deletion blocked'); }
        }
    } finally { catalog_data_unlock($pdo); }
    expect(request($url)[0]===200 && request('kunstenaar.php?id='.$id)[0]===200,'Published via existing workflow');
    catalog_data_lock($pdo);
    try {
        try { artist_refuse($pdo,$id,'assistant',$actor,false,''); throw new RuntimeException('Assistant refusal accepted'); } catch(InvalidArgumentException) {}
        $before=glob(sys_get_temp_dir().'/artist-preview-mail/*.eml');
        foreach (['administrator','veilingmeester'] as $role) {
            try { artist_refuse($pdo,$id,$role,$actor,true,''); throw new RuntimeException('Published artist refusal accepted'); }
            catch(InvalidArgumentException $error) { expect(str_contains($error->getMessage(),'Trek eerst de publicatie in'),'Published artist refusal blocked'); }
        }
        expect($before===glob(sys_get_temp_dir().'/artist-preview-mail/*.eml') && request($url)[0]===200,'Blocked refusal sends no mail and keeps the published photo available');
        seller_set_artist_publication($pdo,$id,0,'veilingmeester',$actor);
        $pdo->prepare("INSERT INTO lots (lot_number,title,description,details,seller_id) VALUES (?,'Weigeringstest','','',?)")->execute([random_int(1000000,2000000000),$id]);
        $linkedLotId=(int)$pdo->lastInsertId();
        try { artist_refuse($pdo,$id,'administrator',$actor,false,''); throw new RuntimeException('Linked artist refusal accepted'); }
        catch(InvalidArgumentException $error) { expect(str_contains($error->getMessage(),'gekoppeld aan een kavel'),'Linked artist blocked'); }
        $pdo->prepare('DELETE FROM lots WHERE id=?')->execute([$linkedLotId]);
        $linkedLotId=null;
        $message="Dag Proefatelier,\n\nDit is een aangepast testbericht.";
        $result=artist_refuse($pdo,$id,'veilingmeester',$actor,true,$message);
        expect(str_contains($result,'lokale testmailbox'),'Local refusal mail delivered');
        $mails=array_map('file_get_contents',glob(sys_get_temp_dir().'/artist-preview-mail/*.eml') ?: []);
        expect(count(array_filter($mails,static fn($mail)=>str_starts_with($mail,"To: ".$email."\nFrom: noreply@41lokeren.be\n") && str_ends_with($mail,$message)))===1,'Edited refusal mail sent once from noreply');
        $history->execute([$artistName]);
        expect($history->fetchAll(PDO::FETCH_COLUMN)===['receipt','refusal'],'Accepted refusal is in the shared history');
        try { artist_refuse($pdo,$id,'veilingmeester',$actor,true,$message); throw new RuntimeException('Repeat refusal accepted'); } catch(InvalidArgumentException) {}
        try { seller_set_artist_publication($pdo,$id,0,'veilingmeester',$actor); throw new RuntimeException('Refused artist reactivated'); } catch(InvalidArgumentException) {}
        try { seller_delete($pdo,$id,'veilingmeester',$actor); throw new RuntimeException('Refused artist deleted by veilingmeester'); }
        catch(InvalidArgumentException $error) { expect(str_contains($error->getMessage(),'Alleen een administrator'),'Refused deletion requires administrator'); }
        expect(!seller_valid_id($pdo,$id),'Refused artist cannot be assigned to lots');
        $before=glob(sys_get_temp_dir().'/artist-preview-mail/*.eml');
        try { artist_refuse($pdo,$internalId,'administrator',$actor,true,''); throw new RuntimeException('Internal artist refusal accepted'); }
        catch(InvalidArgumentException $error) { expect(str_contains($error->getMessage(),'Alleen externe'),'Internal artist refusal blocked'); }
        expect($before===glob(sys_get_temp_dir().'/artist-preview-mail/*.eml'),'No internal refusal email');
    } finally { catalog_data_unlock($pdo); }
    try {
        snap_check_artist_refusals($pdo,['lot_sellers'=>[['submission_hash'=>$hash]],'artist_submission_refusals'=>[]]);
        throw new RuntimeException('Snapshot restored a rejected submission');
    } catch (RuntimeException $error) { expect(str_contains($error->getMessage(),'geweigerde aanvraag'),'Snapshot refuses resurrection before staging'); }
    $artists=array_column(seller_list($pdo),null,'id');
    expect((int)$artists[$id]['artist_published']===ARTIST_REFUSED && (int)$artists[$internalId]['artist_published']===2,'External artist remains visible as refused; internal status stays new');
    snap_check_artist_refusals($pdo,['lot_sellers'=>[$artists[$id]],'artist_submission_refusals'=>[['submission_hash'=>$hash]]]);
    $images->execute([$id]); expect(count($images->fetchAll())===4,'Photo bytes retained privately');
    expect(request($url)[0]!==200 && $profileUnavailable(),'Refused artist and portfolio are hidden publicly');
    $payload['email']=' '.strtoupper($email).' ';
    expect(request('kunstenaarsformulier.php',$payload)[0]===409,'Refusal blocks normalized original email');
    catalog_data_lock($pdo);
    try {
        $before=glob(sys_get_temp_dir().'/artist-preview-mail/*.eml');
        $refusal=$pdo->prepare('SELECT 1 FROM artist_submission_refusals WHERE submission_hash=?');
        try { seller_set_artist_publication($pdo,$id,2,'assistant',$actor,reactivate:true); throw new RuntimeException('Assistant reactivation accepted'); } catch(InvalidArgumentException) {}
        $refusal->execute([$hash]);
        expect((bool)$refusal->fetchColumn(),'Unauthorized reactivation keeps the refusal');
        seller_set_artist_publication($pdo,$id,2,'veilingmeester',$actor,reactivate:true);
        $reactivated=array_column(seller_list($pdo),null,'id')[$id];
        expect((int)$reactivated['artist_published']===2 && $reactivated['submission_hash']===$hash && (int)$reactivated['updated_by_admin_id']===$actor,'Reactivation restores the same artist as new and records the editor');
        $refusal->execute([$hash]);
        expect(!$refusal->fetchColumn() && seller_valid_id($pdo,$id),'Refusal marker removed and artist available for lots');
        try { seller_set_artist_publication($pdo,$id,2,'administrator',$actor,reactivate:true); throw new RuntimeException('Repeated reactivation accepted'); } catch(InvalidArgumentException) {}
        expect($before===glob(sys_get_temp_dir().'/artist-preview-mail/*.eml'),'No reactivation message generated');
        $history->execute([$artistName]);
        expect($history->fetchAll(PDO::FETCH_COLUMN)===['receipt','refusal'],'Reactivation preserves sent-mail history');
        expect(str_contains(artist_refuse($pdo,$id,'administrator',$actor,false,''),'Geen e-mail'),'Reactivated artist can be refused again');
        seller_set_artist_publication($pdo,$id,2,'administrator',$actor,reactivate:true);
    } finally { catalog_data_unlock($pdo); }
    expect(request($url)[0]!==200 && $profileUnavailable(),'Reactivated profile remains private until published');
    expect(request('kunstenaarsformulier.php',$payload)[0]===409,'Reactivation does not allow a duplicate submission');
    echo "PASS reactivation by publication roles, no mail and private until publication\n";

    echo "PASS four photos, private readback, publication and refusal with local mail\n";
    $children=[];
    foreach ([$raceEmail,' '.strtoupper($raceEmail).' '] as $address) {
        $proc=proc_open([PHP_BINARY,__FILE__,'race',$address],[1=>['pipe','w']],$pipes);
        $children[]=[$proc,$pipes[1]];
    }
    $out=[];
    foreach ($children as [$proc,$pipe]) { $out[]=stream_get_contents($pipe); fclose($pipe); expect(proc_close($proc)===0,'Concurrent submit'); }
    sort($out); expect($out===['created','duplicate'],'Exactly one profile on concurrent submission');
    $find->execute([artist_submission_hash($raceEmail)]);
    $raceId=(int)$find->fetchColumn();
    catalog_data_lock($pdo);
    try {
        $before=glob(sys_get_temp_dir().'/artist-preview-mail/*.eml');
        expect(str_contains(artist_refuse($pdo,$raceId,'administrator',$actor,false,''),'Geen e-mail'),'Refusal without mail');
        expect($before===glob(sys_get_temp_dir().'/artist-preview-mail/*.eml'),'No message generated');
    } finally { catalog_data_unlock($pdo); }
    echo "PASS concurrent case-insensitive submissions, role checks and refusal without mail\n";

    catalog_data_lock($pdo);
    try {
        artist_refuse($pdo,$id,'administrator',$actor,false,'');
        seller_delete($pdo,$id,'administrator',$actor);
    } finally { catalog_data_unlock($pdo); }
    $find->execute([$hash]);
    $images->execute([$id]);
    expect(!$find->fetchColumn() && $images->fetchAll()===[] && request($url)[0]===404 && artist_private_photo_bytes($url)===null,'Administrator deletion removes artist and private photos');
    [$code,$body]=request('kunstenaarsformulier.php',$payload);
    expect($code===200 && json_decode($body,true)['ok'],'Artist can submit again after deletion');
    $find->execute([$hash]);
    $resubmittedId=(int)$find->fetchColumn();
    expect($resubmittedId>0 && $resubmittedId!==$id,'Resubmission creates a new artist profile');
    echo "PASS refused artist and photo deletion by administrator\n";
} finally {
    $pdo->prepare('DELETE FROM artist_publication_mail_history WHERE artist_name=?')->execute([$artistName]);
    if ($linkedLotId!==null) $pdo->prepare('DELETE FROM lots WHERE id=?')->execute([$linkedLotId]);
    if ($internalId!==null) $pdo->prepare('DELETE FROM lot_sellers WHERE id=? AND email=?')->execute([$internalId,$email]);
    foreach ([$email,$raceEmail] as $testAddress) {
        $testHash=artist_submission_hash($testAddress);
        catalog_data_lock($pdo);
        try {
            $paths=$pdo->prepare('SELECT i.path FROM seller_images i JOIN lot_sellers s ON s.id=i.seller_id WHERE s.submission_hash=?');
            $paths->execute([$testHash]);
            $testPhotos=$paths->fetchAll(PDO::FETCH_COLUMN);
            $pdo->prepare('DELETE FROM lot_sellers WHERE submission_hash=?')->execute([$testHash]);
            $pdo->prepare('DELETE FROM artist_submission_refusals WHERE submission_hash=?')->execute([$testHash]);
            foreach ($testPhotos as $testPhoto) artist_private_photo_delete($pdo,$testPhoto);
        } finally { catalog_data_unlock($pdo); }
    }
    foreach (glob(sys_get_temp_dir().'/artist-preview-mail/*.eml') ?: [] as $file) {
        if (str_starts_with(file_get_contents($file),'To: '.$email."\n")) unlink($file);
    }
}
