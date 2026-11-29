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
    if (($file['error'] ?? null)!==UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
        || filesize($path)>ARTIST_PHOTO_LIMIT) throw new InvalidArgumentException('Kies een foto van maximaal 1,5 MB.');
    $info = @getimagesize($path);
    if (!$info || max($info[0],$info[1])>1800) throw new InvalidArgumentException('Een foto mag maximaal 1.800 pixels breed of hoog zijn.');
    return artist_private_webp($path);
}

function artist_private_webp(string $path): string {
    $temp = tmpfile();
    if (!$temp) throw new RuntimeException('Fotoverwerking niet beschikbaar.');
    try {
        write_optimized_webp($path, stream_get_meta_data($temp)['uri']);
        rewind($temp);
        return base64_encode(stream_get_contents($temp));
    } finally {
        fclose($temp);
    }
}

/** Caller holds the catalog mutex. Public fields are explicitly allowlisted. */
function artist_submission_save(PDO $pdo, array $input, array $photos): int {
    $fields = array_intersect_key($input,array_flip(['email','artist_name','artist_url','artist_instagram_url','artist_slogan','artist_intro']));
    $data = seller_clean(['seller_type'=>'kunstenaar','name'=>$fields['artist_name']??'']+$fields);
    $hash = artist_submission_hash($data['email']);
    $pdo->beginTransaction();
    try {
        $blocked = $pdo->prepare('SELECT 1 FROM artist_submission_refusals WHERE submission_hash=?');
        $blocked->execute([$hash]);
        if ($blocked->fetchColumn()) throw new DomainException(ARTIST_DUPLICATE);
        $data['submission_hash']=$hash;
        $data['artist_published']=2;
        $keys=array_keys($data);
        $insert=$pdo->prepare('INSERT INTO lot_sellers ('.implode(',',$keys).') VALUES ('.implode(',',array_fill(0,count($keys),'?')).')');
        $insert->execute(array_values($data));
        $id=(int)$pdo->lastInsertId();
        $image=$pdo->prepare('INSERT INTO seller_images (seller_id,image_kind,slot,path,submission_webp) VALUES (?,?,?,?,?)');
        foreach ($photos as $position=>$encoded) {
            $portrait=$position==='portrait';
            $image->execute([$id,$portrait?'portrait':'work',$portrait?1:(int)substr($position,-1),
                'kunstenaarsfoto.php?ref='.bin2hex(random_bytes(16)), $encoded]);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($error instanceof PDOException && ($error->errorInfo[1]??0)===1062) throw new DomainException(ARTIST_DUPLICATE);
        throw $error;
    }
}

/** Caller holds the catalog mutex. The block and removal are atomic. */
function artist_refuse(PDO $pdo, int $id, string $role, bool $notify, string $reason): string {
    if (!seller_can_publish_artist($role)) throw new InvalidArgumentException('Geen rechten om een aanvraag te weigeren.');
    if ($notify && (trim($reason)==='' || mb_strlen($reason)>2000)) throw new InvalidArgumentException('Geef een toelichting van maximaal 2.000 tekens.');
    $pdo->beginTransaction();
    try {
        $select=$pdo->prepare('SELECT submission_hash,email,artist_published FROM lot_sellers WHERE id=? FOR UPDATE');
        $select->execute([$id]);
        $row=$select->fetch();
        if (!$row || !$row['submission_hash'] || (int)$row['artist_published']===1) throw new InvalidArgumentException('Alleen een ongepubliceerde externe aanvraag kan worden geweigerd.');
        $linked=$pdo->prepare('SELECT 1 FROM lots WHERE seller_id=? LIMIT 1');
        $linked->execute([$id]);
        if ($linked->fetchColumn()) throw new InvalidArgumentException('Ontkoppel eerst de bijbehorende kavels.');
        $images=$pdo->prepare('SELECT path FROM seller_images WHERE seller_id=?');
        $images->execute([$id]);
        $paths=$images->fetchAll(PDO::FETCH_COLUMN);
        $pdo->prepare('INSERT INTO artist_submission_refusals (submission_hash) VALUES (?)')->execute([$row['submission_hash']]);
        $pdo->prepare('DELETE FROM lot_sellers WHERE id=?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    foreach ($paths as $path) catalog_safe_unlink_photo($path,dirname(__DIR__).'/catalogus-public');
    if (!$notify) return 'Aanvraag geweigerd. Geen e-mail verstuurd.';
    $subject='Je aanvraag voor een kunstenaarspagina bij 41 Lokeren';
    $body="Dag,\n\nBedankt voor je inzending. We kunnen je aanvraag niet aanvaarden.\n\n".trim($reason)."\n\nHet veilingteam van 41 Lokeren";
    if (!artist_send_submission_mail((string)$row['email'], $subject, $body, 'noreply@41lokeren.be')) {
        return 'Aanvraag geweigerd. E-mail versturen mislukt.';
    }
    return artist_local_preview() ? 'Aanvraag geweigerd. E-mail afgeleverd in de lokale testmailbox.' : 'Aanvraag geweigerd. E-mail aangeboden voor verzending.';
}

function artist_send_submission_receipt(string $email, string $name): void {
    $subject='Bedankt voor je aanmelding bij Kunstveiling 41 Lokeren';
    $body="Dag ".$name.",\n\n"
        ."Bedankt voor je aanmelding en voor het delen van voorbeelden van je werk. We hebben je voorstel voor een kunstenaarspagina ontvangen.\n\n"
        ."Het veilingteam bekijkt je aanmelding en neemt binnenkort contact met je op om de volgende stappen te bespreken.\n\n"
        ."Heb je intussen een vraag? Stuur ons gerust een mailtje via veiling@41lokeren.be.\n\n"
        ."Hartelijke groeten,\nHet veilingteam van 41 Lokeren";
    if (!artist_send_submission_mail($email, $subject, $body, 'veiling@41lokeren.be')) {
        error_log('Artist submission receipt could not be sent.');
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
        return mail($email,$subject,$body,[
            'From'=>$from,
            'Reply-To'=>'veiling@41lokeren.be',
            'Content-Type'=>'text/plain; charset=UTF-8',
            'Auto-Submitted'=>'auto-generated',
        ]);
    } catch (Throwable) {
        return false;
    }
}
