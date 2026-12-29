<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/private/bootstrap.php';
require_once dirname(__DIR__,2).'/private/lot_sellers.php';
require_once dirname(__DIR__,2).'/private/artist_submissions.php';
require_once dirname(__DIR__,2).'/private/seller_images.php';
require_once dirname(__DIR__,2).'/private/catalog_mutex.php';
require_auth();
$sellerScreen=($sellerScreen??'particulier')==='kunstenaar'?'kunstenaar':'particulier';
$screenUrl=$sellerScreen==='kunstenaar'?'admin/kunstenaars.php':'admin/verkopers.php';
$editorUrl=$sellerScreen==='kunstenaar'?'admin/kunstenaar-bewerken.php':'admin/verkoper.php';
$screenLabel=$sellerScreen==='kunstenaar'?'kunstenaar':'verkoper';
$newSaveLabel=ucfirst($screenLabel).' opslaan';
$notFound=ucfirst($screenLabel).' niet gevonden.';
$pdo=db();
$error='';
$actorId=(int)$_SESSION['admin_id'];
$actorRole=effective_admin_role();
$fromLot=($_GET['from_lot']??'')==='1';
$returnLotId=filter_var($_GET['lot_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$returnLotId=$returnLotId===false?0:(int)$returnLotId;
$returnLotUrl=url('admin/kavel.php',$returnLotId>0?['id'=>$returnLotId]:[]);
$defaults=['seller_type'=>'particulier','name'=>'','email'=>'','mobile_number'=>'','internal_comment'=>'','bank_account_name'=>'','bank_account_iban'=>'','artist_name'=>'','artist_url'=>'','artist_instagram_url'=>'','artist_intro'=>'','artist_slogan'=>''];
$editId=null;
if (isset($_GET['id'])) {
  $editId=filter_var($_GET['id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if ($editId===false) { http_response_code(404); exit($notFound); }
}
$saveMessage=$sellerScreen==='kunstenaar'
  ? ($editId===null?'Kunstenaar opgeslagen.':'Wijzigingen aan de kunstenaar opgeslagen.')
  : 'Verkoper opgeslagen.';
$existing=null;
$values=$defaults;
$values['seller_type']=$sellerScreen;
// Check ownership on every edit view and before any write, including photo actions.
if ($editId!==null) {
  $existing=seller_require_edit($pdo,$editId,$actorRole,$actorId,$sellerScreen);
}
if (isset($_GET['download_photo'])) {
  if (($_SERVER['REQUEST_METHOD']??'')!=='GET') {
    http_response_code(405); header('Allow: GET'); exit;
  }
  $photoId=filter_var($_GET['download_photo'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if ($sellerScreen!=='kunstenaar' || $editId===null || $photoId===false) {
    http_response_code(404); exit('Foto niet gevonden.');
  }
  if (!seller_can_edit_artist_fields($actorRole,$existing)) {
    http_response_code(403); exit('Geen toegang tot het fotobeheer.');
  }
  seller_image_download($pdo,$editId,$photoId);
}
$downloadPhotoUrl=static fn(int $photoId): string => url($editorUrl,['id'=>$editId,'download_photo'=>$photoId]);
$ajaxPhoto=is_post() && ($_SERVER['HTTP_X_REQUESTED_WITH']??'')==='XMLHttpRequest' && in_array(($_POST['action']??''),['upload-photo','delete-photo'],true);
$ajaxSave=is_post() && ($_SERVER['HTTP_X_REQUESTED_WITH']??'')==='XMLHttpRequest' && ($_POST['action']??'')==='save';
$ajaxReply=static function(int $code,array $body): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
  exit;
};
if (is_post()) {
  check_csrf();
  $action=(string)($_POST['action']??'');
  if (!in_array($action,['save','upload-photo','delete-photo','artist-publication','refuse'],true)) { http_response_code(400); exit('Ongeldige actie.'); }
  $rawId=$_POST['seller_id']??'';
  $postId=$rawId==='' ? null : filter_var($rawId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if ($postId===false || $postId!==$editId) { http_response_code(400); exit('Ongeldige selectie voor '.$screenLabel.'.'); }
  if ($action==='save' && ($_POST['seller_type']??'')!==$sellerScreen) {
    http_response_code(400); exit('Het type '.$screenLabel.' is vast en kan niet gewijzigd worden.');
  }
  $values=array_merge($defaults,array_intersect_key($_POST,$defaults));
  $notifyArtist=($_POST['notify_artist_update']??'')==='1';
  try {
    catalog_lock_for_request($pdo);
    if ($action==='refuse') {
      if ($sellerScreen!=='kunstenaar' || $editId===null || !seller_can_publish_artist($actorRole)) {
        http_response_code(403); exit('Geen toegang.');
      }
      flash(artist_refuse($pdo,$editId,$actorRole,$actorId,($_POST['notify']??'')==='1',(string)($_POST['message']??'')));
      redirect($editorUrl,['id'=>$editId]);
    }
    if ($action==='artist-publication') {
      if ($sellerScreen!=='kunstenaar' || $editId===null || !seller_can_publish_artist($actorRole)) {
        http_response_code(403); exit('Geen rechten om de publicatiestatus van deze kunstenaar te wijzigen.');
      }
      $status=(string)($_POST['artist_status']??'');
      $reactivate=$status==='reactivate';
      if ($reactivate) $status='new';
      if (!in_array($status,['new','published','unpublished'],true)) throw new InvalidArgumentException('Ongeldige publicatiestatus.');
      seller_set_artist_publication($pdo,$editId,['unpublished'=>0,'published'=>1,'new'=>2][$status],$actorRole,$actorId,$reactivate);
      flash($reactivate?'Kunstenaar teruggezet op Nieuw.':'Publicatiestatus kunstenaar aangepast.');
      redirect($editorUrl,['id'=>$editId]+($fromLot?['from_lot'=>1,'lot_id'=>$returnLotId]:[]));
    }
    if ($action==='upload-photo' || $action==='delete-photo') {
      if ($editId===null) throw new InvalidArgumentException('Bewaar eerst de '.$screenLabel.'.');
      $photoSeller=seller_require_edit($pdo,$editId,$actorRole,$actorId,$sellerScreen);
      if (!seller_can_edit_artist_fields($actorRole,$photoSeller)) {
        $message='De kunstenaarsfoto’s van een gepubliceerd profiel zijn alleen-lezen voor de buddy.';
        if ($ajaxPhoto) $ajaxReply(403,['error'=>$message]);
        http_response_code(403); exit($message);
      }
      $kind=(string)($_POST['image_kind']??'');
      $slot=filter_var($_POST['slot']??null,FILTER_VALIDATE_INT);
      if ($slot===false || $slot===null) throw new InvalidArgumentException('Ongeldige fotopositie.');
      if ($action==='upload-photo') seller_image_upload($pdo,$editId,$kind,(int)$slot,$_FILES['image']??[],$actorId,$notifyArtist);
      else seller_image_delete($pdo,$editId,$kind,(int)$slot,$actorId,$notifyArtist);
      if ($notifyArtist) seller_send_pending_artist_publication_mail($pdo,onlySellerId:$editId);
      if ($ajaxPhoto && $action==='delete-photo') $ajaxReply(200,['ok'=>true,'slot'=>(int)$slot,'kind'=>$kind,'deleted'=>true]);
      if ($ajaxPhoto) {
        $rows=seller_image_rows($pdo,$editId);
        $uploaded=null;
        foreach ($rows as $row) if ($row['image_kind']===$kind && (int)$row['slot']===(int)$slot) $uploaded=$row;
        if (!$uploaded) throw new RuntimeException('Foto opgeslagen maar niet teruggevonden.');
        $ajaxReply(200,['ok'=>true,'image_url'=>url((string)$uploaded['path']),'image_id'=>(int)$uploaded['id'],'download_url'=>$downloadPhotoUrl((int)$uploaded['id']),'slot'=>(int)$slot,'kind'=>$kind]);
      }
      flash($action==='upload-photo'?'Foto bewaard.':'Foto verwijderd.');
      redirect($editorUrl,['id'=>$editId]+($fromLot?['from_lot'=>1,'lot_id'=>$returnLotId]:[]));
    }
    $lockedSeller=$editId===null ? null : seller_require_edit($pdo,$editId,$actorRole,$actorId,$sellerScreen);
    $editArtistFields=$lockedSeller===null || seller_can_edit_artist_fields($actorRole,$lockedSeller);
    $notifyArtist=$notifyArtist && $editArtistFields;
    $artistStatus=null;
    if (array_key_exists('artist_status',$_POST)) {
      if ($sellerScreen!=='kunstenaar' || $lockedSeller===null || !seller_can_publish_artist($actorRole)) {
        $message='Geen rechten om de publicatiestatus van deze kunstenaar te wijzigen.';
        if ($ajaxSave) $ajaxReply(403,['ok'=>false,'error'=>$message]);
        http_response_code(403); exit($message);
      }
      $statusCodes=['unpublished'=>0,'published'=>1,'new'=>2];
      $status=$_POST['artist_status'];
      if (!is_string($status) || !array_key_exists($status,$statusCodes)) {
        throw new InvalidArgumentException('Ongeldige publicatiestatus voor de kunstenaar.');
      }
      $currentStatus=(int)$lockedSeller['artist_published'];
      $requestedStatus=$statusCodes[$status];
      $originalStatus=$_POST['artist_status_original']??(string)$currentStatus;
      if ((string)$requestedStatus!==$originalStatus && (string)$currentStatus!==$originalStatus && $requestedStatus!==$currentStatus) {
        throw new InvalidArgumentException('De publicatiestatus van deze kunstenaar is intussen gewijzigd. Vernieuw de pagina.');
      }
      if ((string)$requestedStatus!==$originalStatus) $artistStatus=$requestedStatus;
    }
    $savedId=seller_save($pdo,$editId,$_POST,$actorId,$actorRole,$artistStatus);
    if ($values['seller_type']!=='kunstenaar') seller_image_clear($pdo,$savedId);
    // New artists submit portrait/work images in one save request; each image
    // is committed separately. Do not imply that an already saved image failed.
    $savedPhotos=[];
    $failedPhotos=[];
    if ($values['seller_type']==='kunstenaar' && $editArtistFields) {
      foreach (['work'=>3,'portrait'=>1] as $kind=>$maxSlot) {
        for ($slot=1;$slot<=$maxSlot;$slot++) {
          $key='photo_'.$kind.'_'.$slot;
          $file=$_FILES[$key]??null;
          if (!is_array($file) || (int)($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE) continue;
          $filename=mb_substr(basename(str_replace('\\','/',(string)($file['name']??'foto'))),0,100);
          $filename=preg_replace('/[\\x00-\\x1f\\x7f]/u',' ', $filename) ?: 'foto';
          $label=($kind==='portrait'?'Portretfoto':'Werkfoto '.$slot).' ('.$filename.')';
          try {
            seller_image_upload($pdo,$savedId,$kind,$slot,$file,$actorId,$notifyArtist);
            $savedPhotos[]=$label;
          } catch (Throwable $photoError) {
            // An upload's error may include SQL/filenames; keep server logs generic.
            error_log('[Kunstenaar fotobatch] '.$kind.' '.$slot.' '.get_class($photoError));
            $failedPhotos[]=$label;
          }
        }
      }
    }
    if ($values['seller_type']==='kunstenaar' && ($notifyArtist || $artistStatus===1)) {
      seller_send_pending_artist_publication_mail($pdo,onlySellerId:$savedId);
    }
    if ($failedPhotos) {
      $notice='Kunstenaar bewaard. Foto’s opgeslagen ('.count($savedPhotos).'/'
        .(count($savedPhotos)+count($failedPhotos)).'): '
        .($savedPhotos ? implode('; ',$savedPhotos) : 'geen').'.'
        .' Upload niet bevestigd voor: '.implode('; ',$failedPhotos)
        .'. Controleer de foto’s hieronder en voeg alleen ontbrekende foto’s opnieuw toe.';
      flash($notice,'warning');
      if ($ajaxSave) $ajaxReply(200,['redirect'=>url($editorUrl,['id'=>$savedId]+($fromLot?['from_lot'=>1,'lot_id'=>$returnLotId]:[]))]);
      redirect($editorUrl,['id'=>$savedId]+($fromLot?['from_lot'=>1,'lot_id'=>$returnLotId]:[]));
    }
    if ($fromLot) {
      if ($ajaxSave) $ajaxReply(200,['redirect'=>url($editorUrl,['from_lot'=>1,'lot_id'=>$returnLotId,'completed'=>1,'seller_id'=>$savedId])]);
      redirect($editorUrl, ['from_lot'=>1,'lot_id'=>$returnLotId,'completed'=>1,'seller_id'=>$savedId]);
    }
    flash($saveMessage);
    if ($ajaxSave) $ajaxReply(200,['redirect'=>url($screenUrl)]);
    redirect($screenUrl);
  } catch (InvalidArgumentException | PhotoValidationException $ex) {
    $error=$ex->getMessage();
    if ($ajaxSave || $ajaxPhoto) $ajaxReply(422,['ok'=>false,'error'=>$error]);
  } catch (Throwable $ex) {
    error_log('[Verkoperseditor] Actie '.$action.' mislukt ('.get_class($ex).').');
    $error='De wijziging kon niet worden bevestigd. Controleer de huidige gegevens voordat je opnieuw probeert.';
    if ($ajaxSave || $ajaxPhoto) $ajaxReply(503,['ok'=>false,'error'=>$error]);
    http_response_code(503);
  }
} elseif ($editId!==null) {
  try {
    $st=$pdo->prepare('SELECT * FROM lot_sellers WHERE id=?');
    $st->execute([$editId]);
    $saved=$st->fetch(PDO::FETCH_ASSOC);
    if (!$saved) { http_response_code(404); exit($notFound); }
    $values=array_merge($defaults,$saved);
  } catch (PDOException $ex) {
    error_log('[Verkoper ophalen] Databasefout.');
    http_response_code(503);
    exit(ucfirst($screenLabel).' bewerken is momenteel niet beschikbaar.');
  }
}
if ($fromLot && ($_GET['completed']??'')==='1' && filter_var($_GET['seller_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])!==false) {
  $completedSellerId=(int)$_GET['seller_id'];
  admin_top(ucfirst($screenLabel).' opgeslagen');
  ?>
  <div class="seller-manager seller-editor-page">
    <div class="lot-editor-card seller-editor-card">
      <h2><?=e(ucfirst($screenLabel).' opgeslagen')?></h2>
      <p>Keer terug naar het kavelformulier om verder te werken. De nieuw aangemaakte <?=e($screenLabel)?> wordt automatisch geselecteerd.</p>
      <a class="primary" href="<?=e($returnLotUrl)?>">Terug naar kavel</a>
    </div>
  </div>
  <script>
  (() => {
    if (window.opener && !window.opener.closed) {
      window.opener.postMessage({type:'lot-seller-created',sellerId:<?= $completedSellerId ?>},window.location.origin);
      window.opener.focus();
      window.close();
    }
  })();
  </script>
  <?php
  admin_bottom();
  exit;
}
// On a failed photo action, redisplay the stored seller rather than an empty form.
if (is_post() && $editId!==null && in_array(($_POST['action']??''),['upload-photo','delete-photo','artist-publication','refuse'],true) && $error!=='') {
  $st=$pdo->prepare('SELECT * FROM lot_sellers WHERE id=?');
  $st->execute([$editId]);
  $saved=$st->fetch(PDO::FETCH_ASSOC);
  if ($saved) $values=array_merge($defaults,$saved);
}
$audit=null;
$statusAudit=null;
if ($editId!==null) {
  $auditStmt=$pdo->prepare("SELECT s.created_at,s.updated_at,s.submission_hash,s.creator_role,COALESCE(NULLIF(s.created_by_name,''),NULLIF(creator.name,''),creator.email) AS creator_name,COALESCE(NULLIF(s.updated_by_name,''),NULLIF(editor.name,''),editor.email) AS editor_name FROM lot_sellers s LEFT JOIN admins creator ON creator.id=s.created_by_admin_id LEFT JOIN admins editor ON editor.id=s.updated_by_admin_id WHERE s.id=?");
  $auditStmt->execute([$editId]);
  $audit=$auditStmt->fetch(PDO::FETCH_ASSOC);
  if ($sellerScreen==='kunstenaar') {
    $statusAuditStmt=$pdo->prepare('SELECT previous_status,new_status,changed_by_name,changed_at FROM artist_status_audit WHERE seller_id=?');
    $statusAuditStmt->execute([$editId]);
    $statusAudit=$statusAuditStmt->fetch(PDO::FETCH_ASSOC);
  }
}
$photos=$editId!==null?seller_image_rows($pdo,$editId):[];
$photoByKey=[];
foreach($photos as $photo)$photoByKey[$photo['image_kind'].'_'.$photo['slot']]=$photo;
$bankDetailsMissing=$editId!==null && !seller_bank_fields_complete($values) && seller_has_payout_lots($pdo,$editId);
admin_top($editId===null?'Nieuwe '.$screenLabel:ucfirst($screenLabel).' bewerken');
?>
<div class="seller-manager seller-editor-page">
  <div class="seller-editor-toolbar">
    <div><a class="lot-editor-back" href="<?=e($fromLot?$returnLotUrl:url($screenUrl))?>" <?=$fromLot?'data-return-to-lot="1"':''?>>← <?=$fromLot?'Terug naar kavel':($sellerScreen==='kunstenaar'?'Terug naar kunstenaars':'Terug naar verkopers')?></a>
      <p class="dashboard-subtitle">Beheer persoonsgegevens en bankgegevens op één afgeschermde plek.</p></div>
    <div class="lot-editor-toolbar-actions">
      <a class="secondary seller-editor-cancel" href="<?=e($fromLot?$returnLotUrl:url($screenUrl))?>" <?=$fromLot?'data-return-to-lot="1"':''?>>Annuleren</a>
      <button class="primary seller-save-trigger" type="submit" form="seller-manager-form"><?=e($editId!==null?'Wijzigingen opslaan':$newSaveLabel)?></button>
    </div>
  </div>
  <?php if ($error): ?><div class="alert error" role="alert"><?=e($error)?></div><?php endif; ?>
  <?php if ($bankDetailsMissing): ?>
    <div class="alert warning" role="alert">
      Bankgegevens ontbreken voor een gekoppeld kavel met <?= $sellerScreen==='kunstenaar'?'een uitbetalingspercentage van 30% of 60% voor de kunstenaar':'een verkoperspercentage van 30% of 60%' ?>.
      <a href="#verkoper-bankgegevens">Bankgegevens aanvullen</a>
    </div>
  <?php endif; ?>
  <section class="lot-editor-card seller-editor-card" id="seller-form" aria-labelledby="seller-editor-heading">
    <div class="lot-editor-card-header"><span class="lot-editor-step" aria-hidden="true">01</span><div><h2 id="seller-editor-heading"><?=$editId!==null?ucfirst($screenLabel).' bewerken':'Nieuwe '.$screenLabel?></h2><?php if ($sellerScreen!=='kunstenaar'): ?><p>Algemene gegevens zijn verplicht. Bankgegevens blijven optioneel. Het type kan na aanmaak niet worden gewijzigd.</p><?php endif; ?></div></div>
    <?php if ($editId!==null && $values['seller_type']==='kunstenaar'): ?>
      <?php $canPublishNow=isset($photoByKey['portrait_1']) && seller_artist_has_portrait_path((string)$photoByKey['portrait_1']['path']);
      $artistStatus=(int)($existing['artist_published']??0);
      $artistHasLots=seller_has_lots($pdo,$editId); ?>
      <div class="seller-fields-section">
        <h3>Publicatiestatus kunstenaar</h3>
        <?php if ($artistStatus===ARTIST_REFUSED): ?>
          <p><span class="seller-publication-status is-refused">Geweigerd</span></p>
          <?php if (seller_can_publish_artist($actorRole) && !$artistHasLots): ?>
            <form method="post">
              <?=csrf_field()?>
              <input type="hidden" name="action" value="artist-publication">
              <input type="hidden" name="seller_id" value="<?=(int)$editId?>">
              <button class="secondary" type="submit" name="artist_status" value="reactivate">Terugzetten op Nieuw</button>
            </form>
          <?php endif; ?>
          <?php if (seller_can_delete_refused_artist($actorRole,$values)): ?>
            <form method="post" class="seller-delete-form" action="<?=e(url($screenUrl,['status'=>'refused']))?>" onsubmit="return window.confirm('Wil je deze kunstenaar en alle bijbehorende foto’s definitief verwijderen?');">
              <?=csrf_field()?>
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="seller_id" value="<?=(int)$editId?>">
              <button class="secondary seller-delete" type="submit" <?=$artistHasLots?'disabled title="Ontkoppel eerst alle kavels"':''?>>Kunstenaar en foto’s verwijderen</button>
            </form>
          <?php endif; ?>
        <?php elseif (seller_can_publish_artist($actorRole)): ?>
          <div class="seller-status-form">
            <input type="hidden" name="artist_status_original" form="seller-manager-form" value="<?=$artistStatus?>">
            <label for="seller-edit-artist-status">Publicatiestatus
              <select id="seller-edit-artist-status" name="artist_status" form="seller-manager-form" <?php if ($artistStatus===1): ?>data-confirm-unpublish="<?=e(ARTIST_UNPUBLISH_CONFIRMATION)?>"<?php endif; ?>>
                <?php if (!$artistHasLots): ?>
                  <option value="new" <?=$artistStatus===2?'selected':''?>>Nieuw</option>
                <?php elseif ($artistStatus===2): ?>
                  <option value="" selected disabled>Nieuw</option>
                <?php endif; ?>
                <?php if ($canPublishNow): ?><option value="published" <?=$artistStatus===1?'selected':''?>>Gepubliceerd</option><?php elseif ($artistStatus===1): ?><option value="" selected disabled>Gepubliceerd (portret ontbreekt)</option><?php endif; ?>
                <option value="unpublished" <?=$artistStatus===0?'selected':''?>>Niet gepubliceerd</option>
              </select>
            </label>
          </div>
          <p class="lot-editor-help">Publiceren kan alleen als de kunstenaar een opgeslagen portretfoto en een actieve buddy heeft.<?php if (!empty($values['submission_hash']) && $artistStatus===1): ?> Trek eerst de publicatie in om deze kunstenaar te weigeren.<?php endif; ?></p>
          <?php if (!empty($values['submission_hash']) && $artistStatus!==1 && $artistHasLots): ?>
            <p class="lot-editor-help">Ontkoppel eerst alle kavels om deze kunstenaar te weigeren.</p>
          <?php elseif (!empty($values['submission_hash']) && $artistStatus!==1): ?>
            <details class="artist-refusal"><summary>Weiger kunstenaar</summary><form method="post">
              <?php $refusalId=$editId; $refusalName=(string)$values['artist_name'];
              require dirname(__DIR__,2).'/private/artist_refusal_fields.php'; ?>
            </form></details>
          <?php endif; ?>
        <?php else: ?>
          <p class="dashboard-subtitle"><strong>Status:</strong> <?=e(ARTIST_STATUS_LABELS[$artistStatus]??ARTIST_STATUS_LABELS[0])?>. Alleen Veilingmeester en Administrator mogen deze wijzigen.</p>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="seller-manager-form" id="seller-manager-form" data-seller-upload="1">
      <?=csrf_field()?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="seller_id" value="<?=$editId!==null?(int)$editId:''?>">
      <?php $displayBuddy=$existing===null ? $actorId : ($existing['buddy_admin_id']??null); ?>
      <div class="seller-fields-section">
        <?php if (buddy_can_assign($actorRole)): ?>
          <?php $buddyOptions=buddy_choices($pdo); ?>
          <label>Buddy<select name="buddy_admin_id" required>
            <?php if ($displayBuddy===null): ?>
              <option value="" selected disabled>Kies een buddy</option>
            <?php elseif (!isset($buddyOptions[$displayBuddy])): ?>
              <option value="<?=(int)$displayBuddy?>" selected><?=e(buddy_label($pdo,$displayBuddy))?></option>
            <?php endif; ?>
            <?php foreach ($buddyOptions as $buddyOptionId=>$buddyOptionLabel): ?>
              <option value="<?=(int)$buddyOptionId?>" <?=(int)$displayBuddy===(int)$buddyOptionId?'selected':''?>><?=e($buddyOptionLabel)?></option>
            <?php endforeach; ?>
          </select></label>
        <?php else: ?>
          <p><strong>Buddy</strong> <?=e(buddy_label($pdo,$displayBuddy))?></p>
        <?php endif; ?>
      </div>
      <div class="seller-fields-section">
        <h3>Algemene gegevens</h3>
        <div class="seller-fields-grid">
          <input type="hidden" name="seller_type" id="seller-type" value="<?=e($sellerScreen)?>">
          <?php if ($sellerScreen!=='kunstenaar'): ?>
            <p class="lot-editor-help seller-field-wide"><strong>Type:</strong> Particulier (vast na aanmaak)</p>
          <?php endif; ?>
          <label class="seller-field-wide">Naam <span class="lot-required">*</span><input name="name" maxlength="150" required value="<?=e((string)$values['name'])?>"></label>
          <label class="seller-field-wide">E-mail <span class="lot-required">*</span><input required name="email" type="email" maxlength="254" value="<?=e((string)$values['email'])?>"></label>
          <label class="seller-field-wide">Mobiel nummer <span class="seller-optional">(optioneel)</span><input type="tel" name="mobile_number" maxlength="30" autocomplete="tel" inputmode="tel" value="<?=e((string)$values['mobile_number'])?>" placeholder="0470 12 34 56 of +32 470 12 34 56" <?php if ($sellerScreen!=='kunstenaar'): ?>aria-describedby="seller-mobile-help"<?php endif; ?>></label>
          <?php if ($sellerScreen!=='kunstenaar'): ?>
            <p id="seller-mobile-help" class="lot-editor-help seller-field-wide">Belgisch gsm-nummer of internationaal nummer met landcode. Bij het opslaan wordt het formaat gecontroleerd.</p>
          <?php endif; ?>
          <label class="seller-field-wide">Opmerking <span class="seller-optional">(privé, optioneel)</span>
            <textarea name="internal_comment" rows="4" maxlength="<?=SELLER_COMMENT_LIMIT?>"><?=e(is_string($values['internal_comment'])?$values['internal_comment']:'')?></textarea>
          </label>
        </div>
      </div>
      <?php $focusIban=trim((string)$values['bank_account_name'])!=='' && trim((string)$values['bank_account_iban'])===''; ?>
      <div class="seller-fields-section" id="seller-bank-fields">
        <h3>Bankgegevens <span class="seller-private-label">Privé</span></h3>
        <div class="seller-fields-grid">
          <label>Naam bankrekeningnummer <span class="seller-optional">(optioneel)</span><input <?=$focusIban?'':'id="verkoper-bankgegevens"'?> name="bank_account_name" maxlength="100" autocomplete="off" value="<?=e((string)$values['bank_account_name'])?>"></label>
          <label>IBAN <span class="seller-optional">(optioneel)</span><input <?=$focusIban?'id="verkoper-bankgegevens"':''?> name="bank_account_iban" maxlength="42" autocomplete="off" spellcheck="false" value="<?=e((string)$values['bank_account_iban'])?>" placeholder="BE68 5390 0754 7034"></label>
        </div>
        <?php if ($sellerScreen!=='kunstenaar'): ?>
          <p class="lot-editor-help">Bankgegevens mogen leeg blijven. Een ingevuld IBAN wordt bij het opslaan gecontroleerd en verschijnt niet in de publieke catalogus.</p>
        <?php endif; ?>
      </div>
      <?php if ($existing!==null && !seller_can_edit_artist_fields($actorRole,$existing)): ?>
        <p class="lot-editor-help">De kunstenaarsgegevens en foto’s zijn alleen-lezen. Je kunt algemene gegevens en bankgegevens aanpassen.</p>
      <?php else: ?>
      <div class="seller-fields-section seller-artist-fields" id="seller-artist-fields" <?=$values['seller_type']==='kunstenaar'?'':'hidden'?>>
        <h3>Kunstenaarsgegevens</h3>
        <?php if ($sellerScreen==='kunstenaar' && $editId!==null && $artistStatus===1): ?>
          <label class="seller-notify-update">
            <input type="checkbox" name="notify_artist_update" value="1" autocomplete="off" aria-describedby="notify-artist-update-help">
            Mail de kunstenaar over deze wijziging
          </label>
          <p class="lot-editor-help" id="notify-artist-update-help">Vink dit aan vóór je het publieke profiel opslaat of een foto toevoegt of verwijdert. Na een fotoactie wordt het vinkje teruggezet.</p>
        <?php endif; ?>
        <div class="seller-fields-grid">
          <label><span>Kunstenaarsnaam <span class="lot-required">*</span></span><input required name="artist_name" maxlength="50" value="<?=e((string)$values['artist_name'])?>"></label>
          <label>Website kunstenaar (optioneel)<input name="artist_url" maxlength="2048" inputmode="url" value="<?=e((string)$values['artist_url'])?>" placeholder="https://..."></label>
          <label>Instagram-profiel (optioneel)<input name="artist_instagram_url" type="text" maxlength="2048" pattern="(?:@[A-Za-z0-9._]{1,30}|https://(?:www[.])?instagram[.]com/[A-Za-z0-9._]{1,30}/?)" title="Gebruik @gebruikersnaam of https://instagram.com/gebruikersnaam/" value="<?=e((string)$values['artist_instagram_url'])?>" placeholder="@gebruikersnaam"></label>
        </div>
        <div class="seller-introduction">
          <label for="artist-slogan">Slogan van de kunstenaar (optioneel)</label>
          <input id="artist-slogan" name="artist_slogan" type="text" maxlength="250" value="<?=e((string)$values['artist_slogan'])?>" placeholder="Een korte slogan van de kunstenaar">
          <p class="lot-editor-help">Maximaal 250 tekens.</p>
        </div>
        <div class="seller-introduction">
          <label for="artist-intro">Korte voorstelling van de kunstenaar (optioneel)</label>
          <textarea id="artist-intro" name="artist_intro" rows="4" maxlength="500" placeholder="Vertel kort wie de kunstenaar is..."><?=e((string)$values['artist_intro'])?></textarea>
          <p class="lot-editor-help">Maximaal 500 tekens.</p>
        </div>
        <div class="seller-gallery">
          <h4>Foto’s van werken <span class="seller-optional">(maximaal 3)</span></h4>
          <div class="lot-editor-photo-grid seller-lot-photo-grid" data-seller-gallery="work" data-max-photos="3" data-existing="<?=count(array_filter($photos,static fn($p)=>$p['image_kind']==='work'))?>" data-seller-id="<?=$editId!==null?(int)$editId:''?>">
            <?php foreach($photos as $photo): if($photo['image_kind']!=='work') continue; ?>
            <div class="lot-editor-photo seller-saved-photo" data-seller-slot="<?=(int)$photo['slot']?>">
              <img src="<?=e(url($photo['path']))?>" alt="Foto van werk">
              <a class="secondary seller-download-photo" href="<?=e($downloadPhotoUrl((int)$photo['id']))?>" download>Foto downloaden</a>
              <button type="button" class="lot-editor-remove-photo seller-remove-saved" data-kind="work" data-slot="<?=(int)$photo['slot']?>">Foto verwijderen</button>
            </div>
            <?php endforeach; ?>
            <div class="lot-editor-photo lot-editor-photo-add" data-seller-picker>
              <label class="lot-editor-photo-add-picker">
                <span class="lot-editor-upload-icon" aria-hidden="true">＋</span>
                <strong>Foto toevoegen</strong>
                <span class="lot-editor-photo-add-help">JPG, PNG, WebP, HEIC of HEIF · max. 16 MB</span>
                <input type="file" accept="image/*" data-seller-new-file aria-label="Foto van werk toevoegen">
              </label>
            </div>
          </div>
          <p class="lot-editor-help seller-photo-group-status" data-seller-status="work" role="status" aria-live="polite"></p>
          <h4>Portretfoto van de kunstenaar</h4>
          <div class="lot-editor-photo-grid seller-lot-photo-grid" data-seller-gallery="portrait" data-max-photos="1" data-existing="<?=isset($photoByKey['portrait_1'])?1:0?>" data-seller-id="<?=$editId!==null?(int)$editId:''?>">
            <?php if(isset($photoByKey['portrait_1'])): ?>
            <div class="lot-editor-photo seller-saved-photo" data-seller-slot="1">
              <img src="<?=e(url($photoByKey['portrait_1']['path']))?>" alt="Portret van kunstenaar">
              <a class="secondary seller-download-photo" href="<?=e($downloadPhotoUrl((int)$photoByKey['portrait_1']['id']))?>" download>Foto downloaden</a>
              <button type="button" class="lot-editor-remove-photo seller-remove-saved" data-kind="portrait" data-slot="1">Foto verwijderen</button>
            </div>
            <?php endif; ?>
            <div class="lot-editor-photo lot-editor-photo-add" data-seller-picker>
              <label class="lot-editor-photo-add-picker">
                <span class="lot-editor-upload-icon" aria-hidden="true">＋</span>
                <strong>Foto toevoegen</strong>
                <span class="lot-editor-photo-add-help">JPG, PNG, WebP, HEIC of HEIF · max. 16 MB</span>
                <input type="file" accept="image/*" data-seller-new-file aria-label="Portretfoto toevoegen">
              </label>
            </div>
          </div>
          <p class="lot-editor-help seller-photo-group-status" data-seller-status="portrait" role="status" aria-live="polite"></p>
          <p class="lot-editor-help">JPG, PNG, WebP, HEIC of HEIF · maximaal 16 MB en 48 megapixel per foto. Foto’s worden automatisch verkleind tot maximaal 1800 pixels en als WebP bewaard. Bij een nieuwe kunstenaar worden de foto’s bewaard zodra je op <?=e($newSaveLabel)?> klikt. Bij een bestaande <?=e($screenLabel)?> worden ze meteen opgeslagen.</p>
        </div>
      </div>
      <?php endif; ?>
      <div class="seller-form-actions">
        <a class="secondary" href="<?=e($fromLot?$returnLotUrl:url($screenUrl))?>" <?=$fromLot?'data-return-to-lot="1"':''?>>Annuleren</a>
        <button class="primary seller-save-trigger" type="submit" id="seller-save-button"><?=e($editId!==null?'Wijzigingen opslaan':$newSaveLabel)?></button>
      </div>
      <div id="seller-save-progress" class="seller-save-progress" role="status" aria-live="polite" hidden>
        <div class="seller-save-progress-heading"><strong id="seller-save-status">Gegevens uploaden…</strong><span id="seller-save-percent" hidden></span></div>
        <progress id="seller-upload-progress" max="100" aria-label="Voortgang upload"></progress>
        <p>Sluit deze pagina niet zolang het opslaan bezig is.</p>
      </div>
      <div id="seller-save-error" class="alert error" role="alert" hidden></div>
    </form>

  </section>
  <?php if ($audit): ?>
    <div class="seller-audit-summary">
      <?php if ($sellerScreen==='kunstenaar'): ?>
        <?=e(artist_origin_description($audit))?>
      <?php else: ?>
        <strong>Aangemaakt door:</strong> <?=e($audit['creator_name'] ?: 'Onbekend')?>
      <?php endif; ?>
      · <?=e($audit['created_at']
        ? seller_audit_time((string)$audit['created_at']).' (Brussel)'
        : (!empty($audit['submission_hash']) ? 'Indieningsdatum niet opgeslagen' : 'Aanmaakdatum niet opgeslagen'))?>
      <?php if ($sellerScreen==='kunstenaar'): ?>
        <div><strong>Laatste statuswijziging:</strong>
          <?php if ($statusAudit): ?>
            van <?=e(ARTIST_STATUS_LABELS[(int)$statusAudit['previous_status']])?> naar <?=e(ARTIST_STATUS_LABELS[(int)$statusAudit['new_status']])?>
            door <?=e($statusAudit['changed_by_name'])?> · <?=e(seller_audit_time($statusAudit['changed_at']))?> (Brussel)
          <?php else: ?>
            Geen statuswijziging vastgelegd
          <?php endif; ?>
        </div>
      <?php endif; ?>
      <div><strong>Laatste wijziging:</strong> <?=e($audit['editor_name'] ?: 'Onbekend')?> · <?=e($audit['updated_at'] ? seller_audit_time((string)$audit['updated_at']).' (Brussel)' : 'Niet geregistreerd')?></div>
    </div>
  <?php endif; ?>
</div>
<script>
(function () {
  document.querySelectorAll('[data-return-to-lot]').forEach(link => {
    link.addEventListener('click', event => {
      if (window.opener && !window.opener.closed && window.opener.location.origin===window.location.origin) {
        event.preventDefault();
        window.opener.focus();
        window.close();
      }
    });
  });
  const form=document.getElementById('seller-manager-form');
  const statusSelect=form?.elements.artist_status;
  if (statusSelect?.dataset.confirmUnpublish) {
    const initialIndex=statusSelect.selectedIndex;
    form.addEventListener('submit', event => {
      if (statusSelect.selectedIndex===initialIndex || window.confirm(statusSelect.dataset.confirmUnpublish)) return;
      event.preventDefault();
      statusSelect.selectedIndex=initialIndex;
    });
  }
  const screenLabel=<?=json_encode($screenLabel)?>;
  const saveMessage=<?=json_encode($saveMessage)?>;
  const submits=[...document.querySelectorAll('.seller-save-trigger')];
  const submit=form?.querySelector('#seller-save-button');
  const panel=document.getElementById('seller-save-progress');
  const bar=document.getElementById('seller-upload-progress');
  const pct=document.getElementById('seller-save-percent');
  const status=document.getElementById('seller-save-status');
  const error=document.getElementById('seller-save-error');
  let saving=false;
  if (form && submit && panel && bar && pct && status && error && window.XMLHttpRequest && window.FormData) {
    form.addEventListener('submit', event => {
      if (event.defaultPrevented) return;
      event.preventDefault();
      if (saving || !form.reportValidity()) return;
      saving=true;
      submits.forEach(button=>{button.disabled=true;button.dataset.originalText=button.textContent;button.textContent='Bezig met opslaan…';});
      error.hidden=true;
      error.textContent='';
      panel.hidden=false;
      pct.hidden=true;
      bar.removeAttribute('value');
      status.textContent="Gegevens en foto's uploaden…";
      const xhr=new XMLHttpRequest();
      xhr.open('POST',form.getAttribute('action') || window.location.href);
      xhr.setRequestHeader('X-Requested-With','XMLHttpRequest');
      xhr.responseType='json';
      const fail=message => {
        saving=false;
        submits.forEach(button=>{button.disabled=false;button.textContent=button.dataset.originalText;});
        panel.hidden=true;
        error.textContent=message;
        error.hidden=false;
      };
      xhr.upload.addEventListener('progress', e => {
        if (!saving || !e.lengthComputable || !e.total) return;
        bar.value=Math.min(100,Math.round(e.loaded*100/e.total));
        pct.textContent=bar.value+'%';
        pct.hidden=false;
      });
      xhr.upload.addEventListener('load', () => {
        if (!saving) return;
        status.textContent="Gegevens en foto's verwerken…";
        bar.removeAttribute('value');
        pct.hidden=true;
      });
      xhr.addEventListener('load', () => {
        // PHP may redirect an expired admin session to login. XHR follows that
        // redirect internally; the page itself would otherwise show a generic
        // 'save not confirmed' error instead of opening the login screen.
        // Recognize only the exact same-origin login route, never arbitrary
        // response URLs. A late POST is already rejected by require_auth().
        if (xhr.responseURL) {
          const responseUrl=new URL(xhr.responseURL,window.location.href);
          if (responseUrl.origin===window.location.origin && responseUrl.pathname.endsWith('/admin/login.php')) {
            saving=false;
            window.location.assign(responseUrl.href);
            return;
          }
        }
        const body=xhr.response;
        if (xhr.status===200 && body && typeof body.redirect==='string') {
          const target=new URL(body.redirect,window.location.href);
          if (target.origin===window.location.origin) {
            saving=false;
            status.textContent=saveMessage+' Pagina openen…';
            window.location.assign(target.href);
            return;
          }
        }
        if ((xhr.status===422 || xhr.status===403) && body && typeof body.error==='string') {
          fail(body.error);
          return;
        }
        fail(`Opslaan kon niet worden bevestigd. Controleer eerst of de ${screenLabel} al bewaard is voordat je opnieuw probeert.`);
      });
      xhr.addEventListener('error', () => fail(`Verbinding verbroken. Controleer eerst of de ${screenLabel} al bewaard is voordat je opnieuw probeert.`));
      xhr.addEventListener('abort', () => fail(`Upload afgebroken. Controleer eerst of de ${screenLabel} al bewaard is voordat je opnieuw probeert.`));
      try { xhr.send(new FormData(form)); }
      catch (_) { fail('Upload niet gestart. Controleer je verbinding.'); }
    });
    window.addEventListener('beforeunload', event => {
      if (saving) { event.preventDefault(); event.returnValue=''; }
    });
  }
  const type=document.getElementById('seller-type');
  const fields=document.getElementById('seller-artist-fields');
  if (!type || !fields) return;
  function sync() {
    const artist=type.value==='kunstenaar';
    fields.hidden=!artist;
    fields.querySelectorAll('input,textarea').forEach(input => {
      input.required=artist && input.name==='artist_name';
      input.disabled=!artist;
    });
  }
  type.addEventListener('change', sync);
  sync();
}());
</script>
<script src="<?=e(url('assets/photo-upload.js', ['v'=>substr((string)hash_file('sha256', __DIR__ . '/../assets/photo-upload.js'), 0, 12)]))?>" defer></script>
<script src="<?=e(url('admin/seller-photo-preview.js', ['v'=>substr((string)hash_file('sha256', __DIR__ . '/seller-photo-preview.js'), 0, 12)]))?>" defer></script>
<?php admin_bottom(); ?>
