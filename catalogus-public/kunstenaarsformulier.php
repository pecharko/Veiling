<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require_once dirname(__DIR__).'/private/artist_submissions.php';
require_public_site_online();
header('Cache-Control: no-store');

if (is_post()) {
    header('Content-Type: application/json; charset=utf-8');
    $field='human';
    try {
        // This public endpoint uses no admin/session authority. Cross-origin forms cannot set this header.
        if (($_SERVER['HTTP_X_ARTIST_PROPOSAL']??'')!=='1') { http_response_code(403); exit; }
        if (!artist_verify_human($_POST['cf-turnstile-response']??null)) throw new InvalidArgumentException('De menscontrole is verlopen of niet gelukt. Probeer opnieuw.');
        $field='email';
        $photos=[];
        $positions=['portrait','work1','work2','work3'];
        if (array_diff(array_keys($_FILES),$positions)) throw new InvalidArgumentException('Kies één portret en maximaal drie foto’s als voorbeeld van je werk.');
        foreach ($positions as $position) {
            $file=$_FILES[$position]??null;
            if (!$file || ($file['error']??null)===UPLOAD_ERR_NO_FILE) continue;
            $field=$position;
            $photos[$position]=artist_submission_photo($file);
        }
        $field='artist_name';
        $input=[];
        foreach (['artist_name'=>50,'artist_slogan'=>250,'artist_intro'=>500,'artist_url'=>2048,'artist_instagram_url'=>2048,'email'=>254] as $key=>$limit) {
            $field=$key;
            $value=$_POST[$key]??'';
            if (!is_string($value) || mb_strlen(trim($value))>$limit) throw new InvalidArgumentException('Controleer de lengte van dit veld.');
            $input[$key]=trim($value);
            if ($key==='artist_name' && $input[$key]==='') throw new InvalidArgumentException('Vul je kunstenaarsnaam in.');
            if ($key==='artist_url') lot_artist_validate($input['artist_name'],$value);
            if ($key==='artist_instagram_url') artist_instagram_validate($value);
        }
        catalog_lock_for_request(db());
        artist_submission_save(db(),$input,$photos);
        // A saved submission always gets a receipt, independently of artist publication.
        artist_send_submission_receipt(db(),$input['email'],$input['artist_name']);
        echo json_encode(['ok'=>true]);
    } catch (DomainException) {
        http_response_code(409); echo json_encode(['error'=>ARTIST_DUPLICATE,'field'=>'email','duplicate'=>true]);
    } catch (InvalidArgumentException | PhotoValidationException $error) {
        http_response_code(422); echo json_encode(['error'=>$error->getMessage(),'field'=>$field]);
    } catch (Throwable $error) {
        error_log('[Kunstenaarsformulier] Versturen mislukt bij '.$field.' ('.get_class($error).').');
        http_response_code(503); echo json_encode(['error'=>'Versturen is tijdelijk niet gelukt. Probeer opnieuw of mail het veilingteam.']);
    }
    exit;
}
$sitekey=artist_local_preview()?'1x00000000000000000000AA':(string)cfg('artist_turnstile_sitekey');
$photoField=static function(string $key,string $label): void { ?>
    <figure class="<?=$key==='portrait'?'artist-profile-portrait':'artist-brochure-artwork'?> proposal-photo" data-photo="<?=e($key)?>">
      <span class="proposal-photo-label edit-only"><?=e($label)?></span>
      <div class="lot-editor-photo lot-editor-photo-add">
        <img hidden alt="<?=e($label)?>">
        <label class="lot-editor-photo-add-picker edit-only">
          <span class="lot-editor-upload-icon" aria-hidden="true">＋</span>
          <strong>Foto toevoegen</strong>
          <span class="lot-editor-photo-add-help">JPG, PNG, WebP, HEIC of HEIF · max. 16 MB</span>
          <input type="file" id="<?=e($key)?>" accept="image/*" aria-label="<?=e($label . ' toevoegen')?>">
        </label>
        <button type="button" class="lot-editor-remove-photo edit-only" data-remove hidden aria-label="<?=e($label . ' verwijderen')?>">Foto verwijderen</button>
      </div>
      <small class="edit-only" role="status"></small>
    </figure>
<?php };
?><!doctype html>
<html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Maak je kunstenaarspagina · 41 Lokeren</title>
<link rel="stylesheet" href="<?=e(url('assets/catalogus.css'))?>?v=220">
<link rel="stylesheet" href="<?=e(url('assets/public-buttons.css'))?>?v=8">
<link rel="stylesheet" href="<?=e(url('assets/photo-upload-tile.css'))?>">
<link rel="stylesheet" href="<?=e(url('assets/kunstenaarsformulier.css', ['v'=>substr((string)hash_file('sha256', __DIR__ . '/assets/kunstenaarsformulier.css'), 0, 12)]))?>">
<link rel="icon" type="image/png" sizes="48x48" href="<?=e(url('favicon.png', ['v' => 19]))?>"></head><body>
<?php require __DIR__ . '/public-header.php'; ?>
<main class="artist-profile shell artist-brochure proposal">
<a class="back-link" href="<?=e(url('kunstenaar-interesse.php'))?>">← Terug naar interesse voor kunstenaars</a>
<div id="receipt" hidden tabindex="-1"><h1>Bedankt voor je inzending!</h1><p>41 Lokeren bekijkt je voorstel. Het veilingteam neemt contact met je op over de volgende stappen.</p></div>
<form id="proposal" method="post" enctype="multipart/form-data" data-sitekey="<?=e($sitekey)?>">
<div class="proposal-help edit-only"><h1>Maak je kunstenaarspagina</h1>
<p>Vul je naam in en stel jezelf voor. Alleen je kunstenaarsnaam en je privé-e-mailadres zijn verplicht bij inzending. Voor publicatie hebben we ook een portret nodig.</p>
<p>Foto’s worden vóór verzending verkleind tot maximaal 1.800 pixels en 1,5 MB per foto.</p></div>
<fieldset id="profile-fields" disabled><legend class="sr-only">Profielgegevens</legend>
<article class="artist-brochure-sheet">
<header class="artist-brochure-heading"><p class="eyebrow">Ontmoet de kunstenaar</p>
<label class="edit-only">Kunstenaarsnaam <input name="artist_name" maxlength="50" required autocomplete="nickname" placeholder="Jouw kunstenaarsnaam"></label>
<h1 class="preview-only" data-text="artist_name"></h1>
<label class="edit-only">Slogan <input name="artist_slogan" maxlength="250" placeholder="Jouw werk in één zin"></label>
<div class="artist-brochure-subheading preview-only"><span class="artist-brochure-rule"></span><p class="artist-profile-slogan" data-text="artist_slogan"></p><span class="artist-brochure-rule"></span></div></header>
<div class="edit-only">
  <h2>Voorbeelden van je werk (portfolio)</h2>
  <p>Voeg een portret en maximaal drie foto’s van je werk toe. Die voorbeelden geven het veilingteam een beter beeld van je portfolio. Met deze foto’s meld je geen kunstwerken aan voor de veiling.</p>
</div>
<div class="artist-brochure-columns"><div class="artist-brochure-column">
<?php $photoField('portrait','Portret'); $photoField('work1','Voorbeeld van je werk 1'); ?></div>
<div class="artist-brochure-column">
<label class="edit-only">Introductie <textarea name="artist_intro" maxlength="500" rows="5" placeholder="Vertel iets over jezelf en je werk"></textarea></label>
<div class="artist-profile-intro preview-only" data-text="artist_intro"></div>
<?php $photoField('work2','Voorbeeld van je werk 2'); $photoField('work3','Voorbeeld van je werk 3'); ?></div></div>
<div class="artist-brochure-links"><label class="edit-only">Website <input name="artist_url" maxlength="2048" placeholder="https://"></label>
<label class="edit-only">Instagram <input name="artist_instagram_url" maxlength="2048" placeholder="@gebruikersnaam"></label>
<a class="artist-brochure-link preview-only" data-link="artist_url">Website</a><a class="artist-brochure-link preview-only" data-link="artist_instagram_url">Instagram</a></div>
</article></fieldset>
<div class="proposal-actions"><button class="artist-brochure-link edit-only" id="preview" type="button" disabled>Bekijk mijn pagina</button>
<button class="artist-brochure-link preview-only" id="edit" type="button">Verder bewerken</button></div>
<section id="review" hidden><h2>Stuur je pagina ter beoordeling</h2><p>Je voorstel komt bij het veilingteam. Je privé-e-mailadres gebruiken we om je aanvraag op te volgen. Afspraken over deelname en kavels volgen persoonlijk.</p>
<label>Privé-e-mailadres <input type="email" autocomplete="email" name="email" required maxlength="254"></label>
<div id="human" tabindex="-1"></div><button type="button" id="retry" hidden>Menscontrole opnieuw laden</button>
<button class="artist-brochure-link" type="submit">Stuur ter beoordeling</button></section>
<p role="alert" id="feedback"></p>
<noscript>Schakel JavaScript in om je profiel te maken, of mail ons.</noscript>
<p>Hulp nodig? Mail het veilingteam op <a href="mailto:veiling@41lokeren.be">veiling@41lokeren.be</a>.</p>
</form></main><script src="<?=e(url('assets/photo-upload.js', ['v'=>substr((string)hash_file('sha256', __DIR__ . '/assets/photo-upload.js'), 0, 12)]))?>" defer></script>
<script src="<?=e(url('assets/kunstenaarsformulier.js', ['v'=>substr((string)hash_file('sha256', __DIR__ . '/assets/kunstenaarsformulier.js'), 0, 12)]))?>" defer></script></body></html>
