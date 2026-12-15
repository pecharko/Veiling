<?php
declare(strict_types=1);

require_once __DIR__.'/lot_sellers.php';
require_once __DIR__.'/catalog_mutex.php';
require_once __DIR__.'/images.php';

const ARTIST_DUPLICATE = 'Met dit e-mailadres is al een kunstenaarsprofiel ingediend. Wil je iets aanpassen? Contacteer veiling@41lokeren.be.';
const ARTIST_PHOTO_LIMIT = 1500000;

function artist_local_preview(): bool {
    return getenv('LOCAL_PREVIEW_ISOLATED') === '1' && cfg('setup_key') === 'local-preview-only-nonproduction';
}

function artist_submission_hash(string $email): string {
    $key = artist_local_preview() ? 'isolated-preview-only-artist-fixture-key' : cfg('artist_submission_hmac_key');
    if (!is_string($key) || strlen($key)<32) throw new RuntimeException('Aanmeldingen zijn tijdelijk niet beschikbaar.');
    return hash_hmac('sha256', strtolower(trim($email)), $key);
}

function artist_verify_human(mixed $token): bool {
    if (!is_string($token) || $token === '' || strlen($token)>2048) return false;
    $preview = artist_local_preview();
    $secret = $preview ? '1x0000000000000000000000000000000AA' : cfg('artist_turnstile_secret');
    if (!$secret) return false;
    $request = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($request, [
        CURLOPT_POSTFIELDS => http_build_query(['secret'=>$secret,'response'=>$token]),
        CURLOPT_TIMEOUT => 8, CURLOPT_RETURNTRANSFER => true,
    ]);
    $reply = json_decode((string)curl_exec($request), true);
    if (($reply['success'] ?? false) !== true) return false;
    if ($preview) return ($reply['hostname'] ?? '')==='example.com' && $token==='XXXX.DUMMY.TOKEN.XXXX';
    return ($reply['action'] ?? '') === 'kunstenaarsformulier'
        && ($reply['hostname'] ?? '') === (cfg('artist_turnstile_hostname') ?: '41lokeren.be');
}

function artist_submission_photo(array $file): string {
    $path = $file['tmp_name'] ?? '';
    $uploadError = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if (in_array($uploadError, [UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION], true)) {
        throw new RuntimeException('Foto-upload kon niet worden verwerkt.');
    }
    if ($uploadError!==UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
        || filesize($path)>ARTIST_PHOTO_LIMIT) throw new InvalidArgumentException('Kies een foto van maximaal 1,5 MB.');
    $info = @getimagesize($path);
    if (!$info) throw new PhotoValidationException('Kies een geldige foto in JPG-, PNG- of WebP-formaat.');
    if (max($info[0],$info[1])>1800) throw new PhotoValidationException('Een foto mag maximaal 1.800 pixels breed of hoog zijn.');
    return artist_private_webp($path);
}

function artist_private_webp(string $path): string {
    $temp = tmpfile();
    if (!$temp) throw new RuntimeException('Fotoverwerking niet beschikbaar.');
    try {
        write_optimized_webp($path, stream_get_meta_data($temp)['uri']);
        rewind($temp);
        $bytes = stream_get_contents($temp);
        if (!is_string($bytes)) throw new RuntimeException('Fotoverwerking niet beschikbaar.');
        return $bytes;
    } finally {
        fclose($temp);
    }
}

/** Caller holds the catalog mutex. Public fields are explicitly allowlisted. */
function artist_submission_save(PDO $pdo, array $input, array $photos): int {
    $fields = array_intersect_key($input,array_flip(['email','artist_name','artist_url','artist_instagram_url','artist_slogan','artist_intro']));
    $data = seller_clean(['seller_type'=>'kunstenaar','name'=>$fields['artist_name']??'']+$fields);
    $hash = artist_submission_hash($data['email']);
    $stored = [];
    $commitAttempted = false;
    $pdo->beginTransaction();
    try {
        $blocked = $pdo->prepare('SELECT 1 FROM artist_submission_refusals WHERE submission_hash=?');
        $blocked->execute([$hash]);
        if ($blocked->fetchColumn()) throw new DomainException(ARTIST_DUPLICATE);
        $data['submission_hash']=$hash;
        $data['artist_published']=2;
        $keys=array_keys($data);
        $insert=$pdo->prepare('INSERT INTO lot_sellers ('.implode(',',$keys).',created_at) VALUES ('.implode(',',array_fill(0,count($keys),'?')).',UTC_TIMESTAMP())');
        $insert->execute(array_values($data));
        $id=(int)$pdo->lastInsertId();
        $image=$pdo->prepare('INSERT INTO seller_images (seller_id,image_kind,slot,path) VALUES (?,?,?,?)');
        foreach ($photos as $position=>$bytes) {
            $portrait=$position==='portrait';
            $path = artist_private_photo_store($bytes);
            $stored[] = $path;
            $image->execute([$id,$portrait?'portrait':'work',$portrait?1:(int)substr($position,-1),$path]);
        }
        $commitAttempted = true;
        if (!$pdo->commit()) throw new RuntimeException('Foto-opslag kon niet worden bevestigd.');
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (!$commitAttempted) foreach ($stored as $path) artist_private_photo_delete($pdo, $path);
        if ($error instanceof PDOException && ($error->errorInfo[1]??0)===1062) throw new DomainException(ARTIST_DUPLICATE);
        throw $error;
    }
}

function artist_refusal_message(string $name): string {
    return "Dag ".$name.",\n\n"
        ."Bedankt voor je aanmelding en voor het delen van je werk. Na overleg heeft het veilingteam beslist om voor deze editie geen kunstenaarspagina voor je te publiceren.\n\n"
        ."Heb je vragen? Mail ons gerust via veiling@41lokeren.be.\n\n"
        ."Hartelijke groeten,\nHet veilingteam van 41 Lokeren";
}

/** Caller holds the catalog mutex for both refusal and lot assignment. */
function artist_refuse(PDO $pdo, int $id, string $role, int $actorId, bool $notify, string $message): string {
    if (!seller_can_publish_artist($role)) throw new InvalidArgumentException('Geen rechten om een aanvraag te weigeren.');
    $pdo->beginTransaction();
    try {
        $select=$pdo->prepare("SELECT submission_hash,email,artist_name,artist_published FROM lot_sellers WHERE id=? AND seller_type='kunstenaar' FOR UPDATE");
        $select->execute([$id]);
        $row=$select->fetch();
        if (!$row) throw new InvalidArgumentException('Kunstenaar niet gevonden.');
        if (empty($row['submission_hash'])) throw new InvalidArgumentException('Alleen externe kunstenaarsinzendingen kunnen worden geweigerd.');
        if ((int)$row['artist_published']===1) throw new InvalidArgumentException('Trek eerst de publicatie in om deze kunstenaar te weigeren.');
        if ((int)$row['artist_published']===ARTIST_REFUSED) throw new InvalidArgumentException('Deze kunstenaar is al geweigerd.');
        if (seller_has_lots($pdo,$id)) throw new InvalidArgumentException('Deze kunstenaar is gekoppeld aan een kavel. Ontkoppel eerst alle kavels.');
        $message=trim($message);
        if ($notify && mb_strlen($message)>2000) throw new InvalidArgumentException('De e-mail mag maximaal 2.000 tekens bevatten.');
        $pdo->prepare('INSERT INTO artist_submission_refusals (submission_hash) VALUES (?)')->execute([$row['submission_hash']]);
        $update=$pdo->prepare('UPDATE lot_sellers SET artist_published=?,updated_by_admin_id=?,updated_by_name=?,updated_at=UTC_TIMESTAMP() WHERE id=?');
        $actorName=seller_actor_name($pdo,$actorId);
        $update->execute([ARTIST_REFUSED,$actorId,$actorName,$id]);
        seller_record_artist_status_change($pdo,$id,(int)$row['artist_published'],ARTIST_REFUSED,$actorName);
        $pdo->prepare('DELETE FROM artist_publication_mail_queue WHERE seller_id=?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    if (!$notify) return 'Kunstenaar geweigerd. Geen e-mail verstuurd.';
    $subject='Je aanvraag voor een kunstenaarspagina bij 41 Lokeren';
    $body=$message==='' ? artist_refusal_message((string)$row['artist_name']) : $message;
    if (!artist_send_submission_mail((string)$row['email'], $subject, $body, 'noreply@41lokeren.be')) {
        return 'Aanvraag geweigerd. E-mail versturen mislukt.';
    }
    artist_record_sent_submission_mail($pdo,(string)$row['artist_name'],'refusal');
    return artist_local_preview() ? 'Aanvraag geweigerd. E-mail afgeleverd in de lokale testmailbox.' : 'Aanvraag geweigerd. E-mail aangeboden voor verzending.';
}

function artist_send_submission_receipt(PDO $pdo, string $email, string $name): void {
    $subject='Bedankt voor je aanmelding bij Kunstveiling 41 Lokeren';
    $body="Dag ".$name.",\n\n"
        ."Bedankt voor je aanmelding en voor het delen van voorbeelden van je werk. We hebben je voorstel voor een kunstenaarspagina ontvangen.\n\n"
        ."Het veilingteam bekijkt je aanmelding en neemt binnenkort contact met je op om de volgende stappen te bespreken.\n\n"
        ."Heb je intussen een vraag? Stuur ons gerust een mailtje via veiling@41lokeren.be.\n\n"
        ."Hartelijke groeten,\nHet veilingteam van 41 Lokeren";
    if (!artist_send_submission_mail($email, $subject, $body, 'veiling@41lokeren.be')) {
        error_log('Artist submission receipt could not be sent.');
        return;
    }
    artist_record_sent_submission_mail($pdo,$name,'receipt');
}

function artist_record_sent_submission_mail(PDO $pdo, string $name, string $kind): void {
    try {
        seller_record_artist_mail($pdo,$name,$kind);
    } catch (Throwable) {
        // The message has already been accepted. Do not retry it if history logging fails.
        error_log('Artist submission mail history could not be saved.');
    }
}

function artist_send_submission_mail(string $email, string $subject, string $body, string $from): bool {
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) return false;
    try {
        if (artist_local_preview()) {
            $folder=sys_get_temp_dir().'/artist-preview-mail';
            if (!is_dir($folder) && !mkdir($folder,0700) && !is_dir($folder)) return false;
            return file_put_contents($folder.'/'.bin2hex(random_bytes(12)).'.eml',
                "To: ".$email."\nFrom: ".$from."\nSubject: ".$subject."\n\n".$body)!==false;
        }
        if (getenv('LOCAL_PREVIEW_ISOLATED')==='1' || getenv('GITHUB_ACTIONS')==='true'
            || in_array(cfg('setup_key'),['local-preview-only-nonproduction','ci-test-only-nonproduction'],true)) return false;
        return artist_deliver_mail($email,$subject,$body,[
            'From'=>$from,
            'Reply-To'=>'veiling@41lokeren.be',
            'Content-Type'=>'text/plain; charset=UTF-8',
            'Auto-Submitted'=>'auto-generated',
        ]);
    } catch (Throwable) {
        return false;
    }
}
