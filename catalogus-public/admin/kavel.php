<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/bootstrap.php';
require_once dirname(__DIR__, 2) . '/private/public_catalog_order.php';
require dirname(__DIR__, 2) . '/private/images.php';
require_once dirname(__DIR__, 2) . '/private/photo_delete_safety.php';
require_once dirname(__DIR__, 2) . '/private/catalog_mutex.php';
require dirname(__DIR__, 2) . '/private/lot_form.php';
require_once dirname(__DIR__, 2) . '/private/marketplace.php';
require_once dirname(__DIR__, 2) . '/private/admin_names.php';
require_once dirname(__DIR__, 2) . '/private/lot_permissions.php';
require_once dirname(__DIR__, 2) . '/private/lot_categories.php';
require_once dirname(__DIR__, 2) . '/private/lot_sellers.php';
require_once dirname(__DIR__, 2) . '/private/lot_audit.php';
require_auth();
$pdo=db();
$id=max(0,(int)($_GET['id']??$_POST['id']??0));
$lot = null;
$buddyExpression=lot_buddy_expression();
$lotQuery='SELECT l.*, '.$buddyExpression.' AS effective_buddy_id FROM lots l WHERE l.id=?';
if($id){$st=$pdo->prepare($lotQuery);$st->execute([$id]);$lot=$st->fetch();if(!$lot){http_response_code(404);exit('Kavel niet gevonden.');}}
$error='';
if(is_post()){
  check_csrf();
  // Hold until request shutdown, including every DB and photo-file mutation.
  catalog_lock_for_request($pdo);
  // Re-read from storage after taking the catalog mutex; POST cannot dictate
  // authorization, current publication status or ownership.
  if ($id) {
    $authSt = $pdo->prepare($lotQuery);
    $authSt->execute([$id]);
    $lot = $authSt->fetch();
    if (!$lot) { http_response_code(404); exit('Kavel niet gevonden.'); }
    if (!lot_can_edit(effective_admin_role(), (int)$_SESSION['admin_id'], $lot)) {
      http_response_code(403);
      exit('Geen bewerkingsrechten voor dit kavel.');
    }
  } elseif (!lot_can_create(effective_admin_role())) {
    http_response_code(403);
    exit('Geen rechten om kavels aan te maken.');
  }
  $action=(string)($_POST['action']??'save');
  if ($action === 'correct-market-sale') {
    if (!can_edit_auction()) {
      http_response_code(403);
      exit('Geen rechten om de verkoopprijs te corrigeren.');
    }
    try {
      $pdo->beginTransaction();
      marketplace_record($pdo,$id,'correction',$_POST['price'] ?? null,$_POST['version'] ?? null,(int)$_SESSION['admin_id']);
      $pdo->commit();
      flash('Verkoopprijs gecorrigeerd.');
      redirect('admin/kavel.php',['id'=>$id]);
    } catch (DomainException|InvalidArgumentException $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      http_response_code($exception instanceof DomainException ? 409 : 422);
      $error = $exception->getMessage();
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      error_log('[Kavel verkoopprijs] Corrigeren mislukt.');
      http_response_code(500);
      $error = 'De verkoopprijs kon niet worden gecorrigeerd. Vernieuw de pagina en controleer de verkoop.';
    }
  }
  if($action==='add-photo' && $lot){
    $ajax = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    $uploaded = 0;
    $uploadError = '';
    try {
      $photos=photo_files($_FILES['photos']??[]);
      if (count($photos) !== 1 && $ajax) {
        $uploadError='Selecteer precies één foto.';
      } elseif (!$photos) {
        $uploadError='Kies minstens één foto om toe te voegen.';
      } else {
        $countSt=$pdo->prepare('SELECT COUNT(*) FROM lot_images WHERE lot_id=?');
        $countSt->execute([$id]);
        $available=max(0,3-(int)$countSt->fetchColumn());
        if (count($photos)>$available) {
          $uploadError='Maximaal 3 foto’s per kavel.';
        } else {
          foreach($photos as $i=>$photo){
            try {
              add_lot_image($id,$photo['tmp'],$photo['name'],100+$i);
              lot_audit_touch($pdo,$id,(int)$_SESSION['admin_id']);
              $uploaded++;
            } catch(Throwable $ex) {
              error_log('[Kavel foto toevoegen] '.$ex->getMessage());
              $uploadError='Foto kon niet worden verwerkt. Controleer het bestand en de lokale serverlogs.';
              break;
            }
          }
        }
      }
    } catch (RuntimeException $ex) {
      error_log('[Kavel foto-upload] '.$ex->getMessage());
      $uploadError='Foto-upload mislukt. Controleer het bestand en de lokale serverlogs.';
    }
    if ($ajax) {
      // The response reports actual DB state: never infer success from a redirect.
      header('Content-Type: application/json; charset=utf-8');
      header('Cache-Control: no-store, private');
      header('X-Content-Type-Options: nosniff');
      if ($uploaded !== 1 || $uploadError !== '') {
        http_response_code(422);
        echo json_encode(['ok'=>false,'error'=>$uploadError ?: 'Foto kon niet worden opgeslagen.'], JSON_UNESCAPED_UNICODE);
      } else {
        $lastPhotoSt=$pdo->prepare('SELECT id,path FROM lot_images WHERE lot_id=? ORDER BY id DESC LIMIT 1');
        $lastPhotoSt->execute([$id]);
        $savedPhoto=$lastPhotoSt->fetch();
        if (!$savedPhoto) {
          http_response_code(500);
          echo json_encode(['ok'=>false,'error'=>'Foto opgeslagen, maar kon niet worden opgehaald. Vernieuw de pagina.'], JSON_UNESCAPED_UNICODE);
        } else {
          $countSt=$pdo->prepare('SELECT COUNT(*) FROM lot_images WHERE lot_id=?');
          $countSt->execute([$id]);
          echo json_encode(['ok'=>true,'photo_id'=>(int)$savedPhoto['id'],'image_url'=>url((string)$savedPhoto['path']),'count'=>(int)$countSt->fetchColumn()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
      }
      exit;
    }
    flash($uploadError !== '' ? $uploadError : $uploaded.' foto(’s) toegevoegd.', $uploadError !== '' ? 'warning' : 'success');
    redirect('admin/kavel.php',['id'=>$id]);
  }
  if($action==='remove-photo'){
    $photoId=(int)($_POST['photo_id']??0);
    $get=$pdo->prepare('SELECT path FROM lot_images WHERE id=? AND lot_id=?');$get->execute([$photoId,$id]);$photo=$get->fetch();
    if($photo){
      $pdo->beginTransaction();
      try {
        $pdo->prepare('DELETE FROM lot_images WHERE id=? AND lot_id=?')->execute([$photoId,$id]);
        lot_audit_touch($pdo,$id,(int)$_SESSION['admin_id']);
        $pdo->commit();
      } catch(Throwable $ex) { if($pdo->inTransaction()) $pdo->rollBack(); throw $ex; }
      catalog_safe_unlink_photo((string)$photo['path'], dirname(__DIR__));
      flash('Foto verwijderd.');
    }
    redirect('admin/kavel.php',['id'=>$id]);
  }
  if($action==='delete-lot' && $lot){
    if (!lot_can_delete(effective_admin_role(), (int)$_SESSION['admin_id'], $lot)) {
      http_response_code(403); exit('Geen rechten om dit kavel te verwijderen.');
    }
    // Deletion and gap-free auction numbering are one atomic DB operation.
    // The request-wide catalog mutex also serializes number allocation.
    try {
      $pdo->beginTransaction();
      $st=$pdo->prepare('SELECT path FROM lot_images WHERE lot_id=?');$st->execute([$id]);$paths=$st->fetchAll(PDO::FETCH_COLUMN);
      $pdo->prepare('DELETE FROM lots WHERE id=?')->execute([$id]);
      if ($lot['auction_number'] !== null) compact_auction_numbers($pdo,(int)$_SESSION['admin_id']);
      $pdo->commit();
    } catch (Throwable $ex) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      error_log('Kavel verwijderen/hernummeren mislukt: '.$ex->getMessage());
      flash('Kavel kon niet verwijderd worden. Er zijn geen veilingsnummers gewijzigd.', 'warning');
      redirect('admin/kavel.php', ['id' => $id]);
    }
    // File removal only after successful DB commit; never on rollback.
    foreach ($paths as $path) catalog_safe_unlink_photo((string)$path, dirname(__DIR__));
    flash('Kavel verwijderd. Veilingsnummers zijn indien nodig herberekend.');redirect('admin/index.php');
  }
  if($action==='save'){
    $nr=(int)($_POST['lot_number']??0);
    $title=mb_substr(trim((string)($_POST['title']??'')),0,250);
    $subtitle=mb_substr(trim((string)($_POST['subtitle']??'')),0,250);
    $categoryInput = $_POST['category'] ?? '';
    $category = is_string($categoryInput) ? trim($categoryInput) : '';
    if (!is_string($categoryInput) && $error === '') $error = 'Ongeldige categorie.';
    // Browsers submit textarea line endings as CRLF; normalize to LF before length checks.
    $description=mb_substr(trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST['description']??''))),0,30000);
    $details=mb_substr(trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST['details']??''))),0,10000);
    $marketPrice=trim((string)($_POST['market_price']??''));
    $startingBid=trim((string)($_POST['starting_bid']??''));
    $rawSeller=$_POST['seller_id'] ?? '';
    $sellerId=null;
    if ($rawSeller !== '') {
      $parsedSeller=filter_var($rawSeller,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
      if ($parsedSeller===false || !seller_valid_id($pdo,(int)$parsedSeller)) {
        if ($error==='') $error='Kies een beschikbare verkoper. Geweigerde kunstenaars kunnen niet aan een kavel worden gekoppeld.';
      } else $sellerId=(int)$parsedSeller;
    }
    // A form opened before the release retains its existing percentage.
    $rawPercentage=$_POST['seller_percentage'] ?? (string)($lot['seller_percentage'] ?? 0);
    $sellerPercentage=0;
    if (!in_array($rawPercentage,['0','30','60'],true)) {
      if ($error==='') $error='Kies een verkoperspercentage van 0%, 30% of 60%.';
    } else {
      $sellerPercentage=(int)$rawPercentage;
    }
    if ($error==='' && $sellerPercentage>0 && $sellerId===null) {
      $error='Selecteer een verkoper voor een verkoperspercentage hoger dan 0%. Het kavel is niet opgeslagen.';
    }
    // Every seller-less lot is a donation with no payout. Require explicit
    // acknowledgement even if client-side JavaScript is disabled or bypassed.
    if ($rawSeller==='' && ($_POST['donation_confirmed']??'')!=='1' && $error==='') {
      $error='Er is geen verkoper geselecteerd. Deze kavel wordt beschouwd als geschonken voor de veiling; er zal geen uitbetaling gebeuren naar de schenker. Bevestig dit om op te slaan.';
    }
    $submittedStatus = in_array(($_POST['status'] ?? ''), ['draft','published','sold','canceled'], true) ? (string)$_POST['status'] : 'draft';
    // Assistants cannot publish, unpublish or use a fabricated POST status.
    $role = effective_admin_role();
    $status = lot_can_change_publication($role)
      ? $submittedStatus : (string)($lot['status'] ?? 'draft');
    $auctionOnly = !empty($_POST['auction_only']);
    // Assistants cannot move lots to or from the auction.
    $saleLocation=lot_can_change_publication($role)
      ? (string)($_POST['sale_location']??'markt')
      : (string)($lot['sale_location'] ?? 'markt');
    if($error!=='') { /* Existing validation error: no DB or photo writes. */ }
    elseif(mb_strlen($title)>50)$error='De titel mag maximaal 50 tekens bevatten.';
    elseif(mb_strlen($subtitle)>50)$error='De ondertitel mag maximaal 50 tekens bevatten.';
    elseif(mb_strlen($description)>250)$error='De beschrijving mag maximaal 250 tekens bevatten.';
    elseif(mb_strlen($details)>100)$error='Details, afmetingen en staat mogen maximaal 100 tekens bevatten.';
    elseif($nr<1 || $nr>999999)$error='Vul een geldig lotnummer in.';
    elseif(mb_strlen($category)>120 || ($category!=='' && !lot_category_exists($pdo,$category)))$error='Kies een categorie uit de lijst.';
    elseif(!in_array($saleLocation,['markt','veiling'],true))$error='Kies een geldige verkoopplaats.';
    elseif($status==='canceled' && ($saleLocation==='veiling' || (($lot['sale_location'] ?? '')==='veiling')))$error='Zet dit kavel eerst afzonderlijk over naar Markt en sla op voordat je het kunt annuleren.';
    elseif(lot_is_sold_market($lot ?? []) && ($status !== 'sold' || $saleLocation !== 'markt'))
      $error='Draai de verkoop eerst terug via Marktplaats voordat je de status of verkoopplaats wijzigt.';
    elseif($saleLocation==='markt' && $status==='sold' && !lot_is_sold_market($lot ?? []))
      $error='Registreer een marktverkoop via Marktplaats.';
    elseif($title==='')$error='Een titel is verplicht.';
    elseif (lot_publication_conflict($status, $saleLocation, $auctionOnly)) $error='Dit kavel is uitsluitend voor de veiling. Kies Veiling als verkoopplaats om het te publiceren. Publicatie afgebroken.';
    elseif(lot_is_sold_market($lot ?? []) && lot_price_input_value($lot['market_price']) !== $marketPrice)
      $error='De oorspronkelijke marktprijs blijft behouden zolang het kavel verkocht is.';
    elseif($marketPrice!=='' && !lot_is_sold_market($lot ?? []) && !lot_whole_euro_valid($marketPrice))$error='Marktprijs: vul een geheel aantal euro’s in (zonder decimalen, maximaal 10 cijfers).';
    elseif($startingBid!=='' && !lot_whole_euro_valid($startingBid))$error='Startbod: vul een geheel aantal euro’s in, vanaf € 0 (maximaal 10 cijfers).';
    else{
      // Valideer alle uploadstatussen voordat er een kavel wordt aangemaakt of gewijzigd.
      try{
        $photos=photo_files($_FILES['photos']??[]);
      }catch(RuntimeException $ex){
        error_log('[Kavel foto-upload] '.$ex->getMessage());
        $error='Foto-upload mislukt; het kavel is niet opgeslagen.';
      }
      if (!$error && $photos) {
        $existingPhotoCount = 0;
        if ($id) {
          $photoCountSt = $pdo->prepare('SELECT COUNT(*) FROM lot_images WHERE lot_id=?');
          $photoCountSt->execute([$id]);
          $existingPhotoCount = (int)$photoCountSt->fetchColumn();
        }
        if ($existingPhotoCount + count($photos) > 3) {
          $error = 'Maximaal 3 foto’s per kavel. Het kavel is niet opgeslagen.';
        }
      }
      if(!$error){
        try{
          // The catalog mutex serializes allocation and gap-free resequencing.
          // All lot changes and shifts must succeed together.
          $sellerBankMissing = $sellerPercentage>0 && $sellerId!==null && !seller_has_bank_details($pdo,$sellerId);
          $pdo->beginTransaction();
          $actorId=(int)$_SESSION['admin_id'];
          $previousSellerId=(int)($lot['seller_id']??0);
          $buddyId=$lot['buddy_admin_id']??null;
          if ($sellerId!==null) {
            if ($previousSellerId!==$sellerId) {
              $sellerBuddy=$pdo->prepare('SELECT buddy_admin_id FROM lot_sellers WHERE id=? FOR SHARE');
              $sellerBuddy->execute([$sellerId]);
              if (!$sellerBuddy->fetchColumn()) {
                throw new InvalidArgumentException('Wijs eerst een buddy toe aan de kunstenaar of verkoper voordat je dit kavel koppelt.');
              }
            }
            $buddyId=null;
          } elseif (buddy_can_assign($role) && isset($_POST['buddy_admin_id']) && $_POST['buddy_admin_id']!==''
              && ($previousSellerId>0 || !is_scalar($_POST['buddy_admin_id']) || (string)$_POST['buddy_admin_id']!==(string)$buddyId)) {
            $buddyId=buddy_require_active($pdo,$_POST['buddy_admin_id']);
          } elseif ($previousSellerId>0) {
            $buddyId=buddy_active_account($pdo,$lot['created_by_admin_id']??null)
              ?? buddy_require_active($pdo,$actorId);
          } elseif (!$id) {
            $buddyId=buddy_require_active($pdo,$actorId);
          }
          // A newly assigned ordinary lot number is never reusable, even after delete.
          // The permanent registry is part of this same transaction.
          if (!$id || (int)$lot['lot_number'] !== $nr) {
            $reserve = $pdo->prepare('INSERT INTO issued_lot_numbers (lot_number) VALUES (?)');
            $reserve->execute([$nr]);
          }
          $wasAuction = ($lot['auction_number'] ?? null) !== null;
          $auctionNumber = $saleLocation === 'markt' ? null : ($lot['auction_number'] ?? null);
          if ($saleLocation === 'veiling' && $auctionNumber === null) {
            $auctionNumber = next_auction_number($pdo);
          }
          $values=[$nr,$title,$subtitle,$category,$description,$details,lot_is_sold_market($lot ?? []) ? $lot['market_price'] : ($marketPrice===''?null:(string)(int)$marketPrice),$startingBid===''?null:(string)(int)$startingBid,(int)$auctionOnly,$status,$saleLocation,$auctionNumber,$sellerId,$sellerPercentage];
          $lotFieldsChanged=!$id || lot_effective_fields_changed($lot,$values)
            || (int)$buddyId !== (int)($lot['buddy_admin_id']??0);
          if($id){
            if($lotFieldsChanged) {
              $st=$pdo->prepare('UPDATE lots SET lot_number=?,title=?,subtitle=?,category=?,description=?,details=?,market_price=?,starting_bid=?,auction_only=?,status=?,sale_location=?,auction_number=?,seller_id=?,seller_percentage=?,buddy_admin_id=? WHERE id=?');
              $st->execute([...$values,$buddyId,$id]);
              $keepsMarketPosition = $saleLocation === 'markt' && ($status === 'sold' || ($status === 'published' && !$auctionOnly));
              if (isset($lot['market_position']) && !$keepsMarketPosition) {
                $pdo->prepare('UPDATE lots SET market_position=NULL WHERE id=?')->execute([$id]);
              }
              lot_audit_touch($pdo,$id,(int)$_SESSION['admin_id']);
            }
          } else {
            $st=$pdo->prepare('INSERT INTO lots (lot_number,title,subtitle,category,description,details,market_price,starting_bid,auction_only,status,sale_location,auction_number,seller_id,seller_percentage,created_by_admin_id,buddy_admin_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
            $st->execute([...$values,$actorId,$buddyId]);
            $id=(int)$pdo->lastInsertId();
          }
          if ($status === 'published' && ($lot['status'] ?? null) !== 'published') {
            public_catalog_record_lot_publication($pdo, $id);
          }
          if (public_order_lot_is_visible($status) && !public_order_lot_is_visible($lot['status'] ?? null)) {
            public_catalog_prepend($pdo, false, $id);
          }
          if ($saleLocation === 'markt' && $wasAuction) compact_auction_numbers($pdo,(int)$_SESSION['admin_id']);
          $pdo->commit();
          // A photo may have persisted even if its following audit write fails.
          // Report photo success separately, so no one retries an already saved image.
          $savedPhotos=[];
          $failedPhotos=[];
          $auditWarning=false;
          foreach ($photos as $i=>$photo) {
            try {
              add_lot_image($id,$photo['tmp'],$photo['name'],100+$i);
              $savedPhotos[]=$photo['name'];
            } catch (Throwable $ex) {
              error_log('[Kavel foto] '.$ex->getMessage());
              $failedPhotos[]=$photo['name'];
              continue;
            }
            try {
              lot_audit_touch($pdo,$id,(int)$_SESSION['admin_id']);
            } catch (Throwable $ex) {
              error_log('[Kavel foto audit] '.$ex->getMessage());
              $auditWarning=true;
            }
          }
          if ($failedPhotos || $auditWarning) {
            $notice='Kavel bewaard. Foto’s opgeslagen ('.count($savedPhotos).'/'.count($photos).'): '
              .($savedPhotos ? implode(', ',$savedPhotos) : 'geen').'.';
            if ($failedPhotos) {
              $notice.=' Upload niet bevestigd voor: '.implode(', ',$failedPhotos)
                .'. Controleer de foto’s hieronder en voeg alleen ontbrekende foto’s opnieuw toe.';
            }
            if ($auditWarning) {
              $notice.=' De bewerkingsgeschiedenis kon niet worden bijgewerkt; meld dit aan de beheerder.';
            }
            flash($notice,'warning');
            redirect('admin/kavel.php',['id'=>$id]);
          }
          $notice=!$lotFieldsChanged && !$photos ? 'Geen wijzigingen aan dit kavel.' : "Kavel en foto's bewaard.";
          if ($sellerBankMissing && $lot!==null) {
            flash($notice.' Bankgegevens ontbreken voor dit verkoperspercentage.','warning');
          } else {
            flash($notice,'success');
            if ($sellerBankMissing) redirect('admin/kavel.php',['id'=>$id]);
          }
          redirect('admin/index.php');
        }catch(InvalidArgumentException $ex){
          if ($pdo->inTransaction()) $pdo->rollBack();
          $error=$ex->getMessage();
        }catch(PDOException $ex){
          if ($pdo->inTransaction()) $pdo->rollBack();
          if($ex->getCode()==='23000'){
            $driverCode=(int)($ex->errorInfo[1] ?? 0);
            $detail=(string)($ex->errorInfo[2] ?? '');
            if($driverCode===1062 && str_contains($detail,'uq_lots_auction_number'))$error='Dit veilingsnummer bestaat al. Het kavel is niet opgeslagen.';
            elseif($driverCode===1062 && (str_contains($detail,'lot_number') || str_contains($detail,'PRIMARY'))) $error='Dit lotnummer is al uitgegeven en kan niet worden hergebruikt.';
            else $error='Een unieke waarde bestaat al. Het kavel is niet opgeslagen.';
          }
          else{$error='Kon kavel niet opslaan. Controleer de invoer.';error_log($ex->getMessage());}
        }catch(Throwable $ex){if ($pdo->inTransaction()) $pdo->rollBack();error_log('[Kavel bewaren] '.$ex->getMessage());$error='Er ging iets mis met het bewaren.';}
      }
    }
  }
}
if($id){$st=$pdo->prepare('SELECT * FROM lots WHERE id=?');$st->execute([$id]);$lot=$st->fetch();}
$images=[];if($lot){$st=$pdo->prepare('SELECT * FROM lot_images WHERE lot_id=? ORDER BY sort_order,id');$st->execute([$id]);$images=$st->fetchAll();}
$creatorLabel = 'Onbekend (bestaand kavel)';
if ($lot && !empty($lot['created_by_admin_id'])) {
  $creatorSt = $pdo->prepare('SELECT name FROM admins WHERE id=?');
  $creatorSt->execute([(int)$lot['created_by_admin_id']]);
  $creatorName = $creatorSt->fetchColumn();
  $creatorLabel = $creatorName === false ? 'Account niet meer aanwezig' : admin_name_label((string)$creatorName);
}
$lastEditorLabel='Nog niet gewijzigd';
if ($lot && !empty($lot['last_edited_by_admin_id'])) {
  $editorSt=$pdo->prepare('SELECT name,email FROM admins WHERE id=?');
  $editorSt->execute([(int)$lot['last_edited_by_admin_id']]);
  $editorRecord=$editorSt->fetch(PDO::FETCH_ASSOC);
  $lastEditorLabel=$editorRecord
    ? admin_name_label((string)($editorRecord['name']?:$editorRecord['email']))
    : 'Account niet meer aanwezig';
}
$suggestedNumber = '';
if (str_starts_with($error, 'Dit lotnummer is al uitgegeven en kan niet worden hergebruikt.')) {
  $highestNumber = $pdo->query('SELECT MAX(lot_number) FROM issued_lot_numbers')->fetchColumn();
  $nextNumber = first_available_lot_number(($highestNumber === null || $highestNumber === false) ? [] : [$highestNumber]);
  if ($nextNumber !== null) {
    $suggestedNumber = $nextNumber;
    $error = 'Dit lotnummer is al uitgegeven en kan niet worden hergebruikt. Voorgesteld nieuw lotnummer: ' . $nextNumber . '. Je kunt dit aanpassen.';
  } else {
    $error = 'Dit lotnummer is al uitgegeven en kan niet worden hergebruikt. Er is geen volgend lotnummer beschikbaar binnen de toegestane reeks.';
  }
}
if (!$lot && !is_post()) {
  $existingNumbers = $pdo->query('SELECT MAX(lot_number) FROM issued_lot_numbers')->fetchColumn();
  $suggestedNumber = first_available_lot_number(($existingNumbers === null || $existingNumbers === false) ? [] : [$existingNumbers]) ?? '';
}
$defaults=['lot_number'=>$suggestedNumber,'title'=>'','subtitle'=>'','category'=>'','description'=>'','details'=>'','market_price'=>'','starting_bid'=>'','auction_only'=>0,'status'=>'draft','sale_location'=>'markt','auction_number'=>'','seller_id'=>'','seller_percentage'=>0];
$submitted = ($error !== '' && is_post() && ($_POST['action'] ?? 'save') === 'save') ? $_POST : null;
$d=lot_form_values($defaults,$lot?:null,$submitted);
if ($submitted !== null && $suggestedNumber !== '') $d['lot_number'] = (string)$suggestedNumber;
$canEditLot = !$lot || lot_can_edit(effective_admin_role(), (int)$_SESSION['admin_id'], $lot);
$canChangePublication = lot_can_change_publication(effective_admin_role());
$isSoldMarketLot = lot_is_sold_market($lot ?? []);
$canCorrectSale = $canEditLot && can_edit_auction();
$publicationStatuses = ['draft'=>'Nieuw — niet zichtbaar','published'=>'Gepubliceerd','sold'=>'Verkocht','canceled'=>'Canceled'];
$sale = $isSoldMarketLot && marketplace_sales_enabled($pdo) !== null
  ? marketplace_latest_event($pdo,$id) : null;
if (isset($sale['sale_price'])) {
  $salePrice = (int)$sale['sale_price'];
  $sellerPercentage = (int)$lot['seller_percentage'];
  $payoutPercentage = match (true) {
    $sellerPercentage === 60 && $salePrice >= 500 => 60,
    in_array($sellerPercentage, [30, 60], true) && $salePrice >= 200 => 30,
    default => 0,
  };
  $sellerPayoutCents = $salePrice * $payoutPercentage;
}
$availableCategories = lot_category_names($pdo);
$selectedSeller=null;
$sellerBankMissing=false;
if (filter_var($d['seller_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])!==false) {
  try {
    $sellerQuery=$pdo->prepare("SELECT s.id,s.name,s.artist_name,s.seller_type,s.artist_published,s.created_by_admin_id,s.buddy_admin_id,buddy.name AS buddy_name,buddy.is_active AS buddy_active,si.path AS portrait_path FROM lot_sellers s LEFT JOIN admins buddy ON buddy.id=s.buddy_admin_id LEFT JOIN seller_images si ON si.seller_id=s.id AND si.image_kind='portrait' AND si.slot=1 WHERE s.id=? AND NOT (s.seller_type='kunstenaar' AND s.artist_published=3)");
    $sellerQuery->execute([(int)$d['seller_id']]);
    $selectedSeller=$sellerQuery->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($selectedSeller && $error==='' && (int)($lot['seller_percentage']??0)>0) {
      $sellerBankMissing=!seller_has_bank_details($pdo,(int)$selectedSeller['id']);
    }
  } catch (PDOException $ex) { error_log('[Kavel verkoper] Selectie laden mislukt.'); }
}
$selectedSellerName=$selectedSeller===null ? '' : (string)($selectedSeller['seller_type']==='kunstenaar' ? ($selectedSeller['artist_name']?:$selectedSeller['name']) : $selectedSeller['name']);
$selectedSellerType=$selectedSeller===null ? '' : ($selectedSeller['seller_type']==='kunstenaar'?'Kunstenaar':'Particulier');
$selectedSellerPortrait=$selectedSeller!==null && $selectedSeller['seller_type']==='kunstenaar' && seller_artist_has_portrait_path((string)($selectedSeller['portrait_path']??'')) ? url((string)$selectedSeller['portrait_path']) : null;
admin_top($lot?'Kavel '.str_pad((string)$lot['lot_number'],3,'0',STR_PAD_LEFT).' bewerken':'Nieuw kavel');
if (!$canEditLot) echo '<div class="alert warning" role="alert">Alleen de maker of buddy van een conceptkavel, de Veilingmeester of de Administrator mag dit kavel wijzigen. Dit kavel is alleen-lezen.</div>';
$cancelAuctionWarning = 'Zet dit kavel eerst afzonderlijk over naar Markt en sla op voordat je het kunt annuleren.';
if ($error === $cancelAuctionWarning) {
  // Progressive enhancement: warning remains readable when JavaScript is disabled.
  echo '<div class="alert error lot-cancel-fallback" role="alert">'.e($error).'</div>';
} elseif ($error) {
  echo '<div class="alert error" role="alert">'.e($error).'</div>';
}
?>
<?php if ($sellerBankMissing): ?>
  <div class="alert warning" role="alert">
    Bankgegevens ontbreken voor dit verkoperspercentage.
    <?php if (seller_can_edit(effective_admin_role(), (int)$_SESSION['admin_id'], $selectedSeller)): ?>
      Vul de naam van de rekeninghouder en het IBAN in bij de verkoper.
      <?php $sellerEditor = $selectedSeller['seller_type']==='kunstenaar' ? 'admin/kunstenaar-bewerken.php' : 'admin/verkoper.php'; ?>
      <a href="<?=e(url($sellerEditor,['id'=>(int)$selectedSeller['id'],'from_lot'=>1,'lot_id'=>$id]))?>#verkoper-bankgegevens">Bankgegevens van verkoper bewerken</a>
    <?php else: ?>
      Contacteer de veilingmeester om de bankgegevens te laten aanvullen.
    <?php endif; ?>
  </div>
<?php endif; ?>
<script src="<?=e(url('assets/photo-upload.js', ['v'=>substr((string)hash_file('sha256', __DIR__ . '/../assets/photo-upload.js'), 0, 12)]))?>" defer></script>
<?php if ($error === $cancelAuctionWarning): ?>
<dialog id="lot-cancel-warning" class="lot-cancel-dialog" aria-labelledby="lot-cancel-title" aria-describedby="lot-cancel-description">
  <div class="lot-cancel-dialog-content">
    <div class="lot-cancel-dialog-icon" aria-hidden="true">!</div>
    <h2 id="lot-cancel-title">Annuleren niet mogelijk</h2>
    <p id="lot-cancel-description"><?=e($cancelAuctionWarning)?></p>
    <form method="dialog"><button class="primary" type="submit">Begrepen</button></form>
  </div>
</dialog>
<script>
  (() => {
    const dialog = document.getElementById('lot-cancel-warning');
    if (dialog && typeof dialog.showModal === 'function') {
      dialog.showModal();
      const fallback = document.querySelector('.lot-cancel-fallback');
      if (fallback) fallback.hidden = true;
    }
  })();
</script>
<?php endif; ?>
<div class="lot-editor">
  <div class="lot-editor-toolbar">
    <div><a class="lot-editor-back" href="<?=e(url('admin/index.php'))?>">← Terug naar kavels</a><p class="lot-editor-hint">Beheer gegevens, waardering, publicatie en foto's op één plek.</p></div>
    <div class="lot-editor-toolbar-actions">
      <?php if($lot && $d['status']==='published'): ?><a class="secondary" href="<?=e(url('kavel.php',['nr'=>$d['lot_number']]))?>" target="_blank" rel="noopener">Bekijk online ↗</a><?php endif; ?>
      <a class="secondary lot-editor-cancel" href="<?=e(url('admin/index.php'))?>">Annuleren</a>
      <?php if($canEditLot): ?><button form="lot-editor-form" class="primary" type="submit"><?=$lot?'Wijzigingen opslaan':'Kavel opslaan'?></button><?php endif; ?>
    </div>
  </div>
  <?php if ($canCorrectSale && isset($sale['sale_price'])): ?>
    <form id="lot-sale-correction-form" method="post">
      <?=csrf_field()?>
      <input type="hidden" name="id" value="<?=$id?>">
      <input type="hidden" name="action" value="correct-market-sale">
      <input type="hidden" name="version" value="<?=e((string)$sale['id'])?>">
    </form>
  <?php endif; ?>
  <form id="lot-editor-form" method="post" enctype="multipart/form-data">
    <?=csrf_field()?><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="save"><input type="hidden" name="donation_confirmed" value="0">
    <fieldset <?=!$canEditLot?'disabled':''?> style="border:0;padding:0;margin:0;min-width:0">
        <?php if ($lot || $canChangePublication): ?>
        <section class="lot-editor-card lot-editor-publication">
          <div class="lot-editor-card-header"><div><h2>Publicatie</h2>
            <p><?= $canChangePublication ? 'Bepaal of bezoekers dit kavel mogen zien.' : 'Bekijk de publicatiestatus en verkoopplaats van dit kavel.' ?></p>
          </div></div>
          <div class="lot-editor-fields lot-editor-two">
            <?php if ($canChangePublication && !$isSoldMarketLot): ?>
              <label>Status<select name="status">
                <?php foreach ($publicationStatuses as $statusValue => $label): ?>
                  <option value="<?=e($statusValue)?>" <?=$statusValue==='sold'?'data-lot-auction-sold ':''?><?=$d['status']===$statusValue?'selected':''?>><?=e($label)?></option>
                <?php endforeach; ?>
              </select></label>
              <label>Verkoopplaats <select name="sale_location"><option value="markt" <?=$d['sale_location']==='markt'?'selected':''?>>Markt</option><option value="veiling" <?=$d['sale_location']==='veiling'?'selected':''?>>Veiling</option></select></label>
            <?php else: ?>
              <?php if ($canChangePublication): ?><input type="hidden" name="status" value="sold"><input type="hidden" name="sale_location" value="markt"><?php endif; ?>
              <p><strong>Status:</strong> <?=e($publicationStatuses[$d['status']] ?? 'Onbekend')?><?php if ($isSoldMarketLot): ?> · <a href="<?=e(url('admin/marktplaats.php',['q'=>(string)$d['lot_number'],'sold'=>'1']))?>">Bekijk in Marktplaats</a><?php endif; ?></p>
              <p><strong>Verkoopplaats:</strong> <?=$d['sale_location']==='veiling'?'Veiling':'Markt'?></p>
            <?php endif; ?>
            <?php if ($canChangePublication): ?><p class="lot-editor-help lot-full">Nieuwe kavels staan standaard als nieuw en niet zichtbaar op Markt. Administrator en Veilingmeester kunnen de publicatiestatus en verkoopplaats meteen aanpassen. Een gepubliceerd kavel wordt pas zichtbaar als de veilingwebsite zelf openbaar staat.</p><?php endif; ?>
          </div>
        </section>
        <?php endif; ?>
    <div class="lot-editor-layout lot-editor-layout--single">
      <div class="lot-editor-main">
        <section class="lot-editor-card"><div class="lot-editor-card-header"><span class="lot-editor-step">01</span><div><h2>Basisinformatie</h2><p>De belangrijkste gegevens die bezoekers in de catalogus zien.</p></div></div>
          <div class="lot-editor-fields lot-editor-two">
            <label class="lot-editor-checkbox lot-full lot-editor-auction-flag"><input type="checkbox" name="auction_only" value="1" aria-describedby="lot-auction-only-help" <?=!empty($d['auction_only'])?'checked':''?>> Uitsluitend veiling</label>
            <p class="lot-editor-help lot-full" id="lot-auction-only-help">Je kunt een nieuw kavel met deze optie op Markt bewaren. Kies bij publicatie Veiling als verkoopplaats.</p>
            <label class="lot-editor-lot-number"><span class="lot-editor-label">Lotnummer <span class="lot-required">*</span></span><input type="number" name="lot_number" min="1" max="999999" value="<?=e($d['lot_number'])?>" required></label>
            <div class="lot-editor-category-control"><label class="lot-editor-category">Categorie<select name="category"><option value="">Geen categorie</option><?php foreach ($availableCategories as $categoryName): ?><option value="<?=e($categoryName)?>" <?=$d['category']===$categoryName?'selected':''?>><?=e($categoryName)?></option><?php endforeach; ?></select></label><?php if (lot_category_can_manage(effective_admin_role())): ?><a class="secondary lot-editor-category-edit" href="<?=e(url('admin/categorieen.php'))?>" target="_blank" rel="noopener" aria-label="Categorieën bewerken (opent in een nieuw tabblad)">Bewerken</a><?php endif; ?></div>
            <div class="lot-editor-seller-picker lot-full">
              <span class="lot-editor-label">Verkoper</span>
              <select name="seller_id" id="lot-seller-id" aria-label="Geselecteerde verkoper" hidden>
                <option value="">Geen verkoper geselecteerd</option>
                <?php if($selectedSeller): ?><option value="<?=(int)$selectedSeller['id']?>" selected><?=e($selectedSellerName.' · '.$selectedSellerType)?></option><?php endif; ?>
              </select>
              <div class="lot-seller-selection">
                <span class="lot-seller-selection-icon" id="lot-seller-selection-icon" aria-hidden="true"><?php if($selectedSellerPortrait): ?><img src="<?=e($selectedSellerPortrait)?>" alt="" width="38" height="38" loading="lazy" decoding="async"><?php else: ?><?=$selectedSeller && $selectedSeller['seller_type']==='kunstenaar'?'🎨':'👤'?><?php endif; ?></span>
                <strong id="lot-seller-selected"><?=e($selectedSeller?$selectedSellerName.' · '.$selectedSellerType:'Geen verkoper geselecteerd (schenking)')?></strong>
                <button type="button" class="secondary" id="lot-seller-open" data-search-url="<?=e(url('admin/seller-search.php'))?>" <?=$canEditLot?'':'disabled'?>>Zoek verkoper</button>
              </div>
              <?php if (seller_can_manage(effective_admin_role()) && $canEditLot): ?>
              <div class="lot-seller-create-links">
                <a data-create-seller class="secondary lot-editor-category-edit" href="<?=e(url('admin/verkoper.php',['from_lot'=>1,'lot_id'=>$id]))?>" target="_blank" rel="opener">+ Nieuwe particulier</a>
                <a data-create-seller class="secondary lot-editor-category-edit" href="<?=e(url('admin/kunstenaar-bewerken.php',['from_lot'=>1,'lot_id'=>$id]))?>" target="_blank" rel="opener">+ Nieuwe kunstenaar</a>
              </div>
              <?php endif; ?>
              <dialog id="lot-seller-dialog" class="lot-seller-dialog" aria-labelledby="lot-seller-dialog-title">
                <div class="lot-seller-dialog-body">
                  <div class="lot-seller-dialog-heading"><h2 id="lot-seller-dialog-title">Verkoper selecteren</h2><button class="secondary" type="button" data-seller-close aria-label="Sluiten">✕</button></div>
                  <label for="lot-seller-search">Zoeken op naam of kunstenaarsnaam</label>
                  <input id="lot-seller-search" data-seller-search type="search" autocomplete="off" placeholder="Typ een naam…">
                  <div class="lot-seller-tabs" role="group" aria-label="Filter op verkoperstype">
                    <button type="button" data-seller-type="" aria-pressed="true">Alle</button>
                    <button type="button" data-seller-type="kunstenaar" aria-pressed="false">Kunstenaars</button>
                    <button type="button" data-seller-type="particulier" aria-pressed="false">Particulieren</button>
                  </div>
                  <div class="lot-seller-results" data-seller-results aria-live="polite">Zoeken…</div>
                  <div class="lot-seller-dialog-footer">
                    <button class="secondary" type="button" data-seller-empty>Geen verkoper (schenking)</button>
                    <button class="secondary" type="button" data-seller-close>Annuleren</button>
                  </div>
                </div>
              </dialog>
            </div>
            <p class="lot-editor-help lot-full" data-lot-linked-buddy <?=$selectedSeller?'':'hidden'?>><?=$selectedSeller?e(lot_seller_buddy_text($selectedSeller)):''?></p>
            <div class="lot-full" data-lot-buddy-field <?=$selectedSeller?'hidden':''?>>
              <?php $displayBuddy=$lot['buddy_admin_id']??($lot ? null : (int)$_SESSION['admin_id']); ?>
              <?php if ($canEditLot && buddy_can_assign(effective_admin_role())): ?>
                <?php
                  $buddyOptions=buddy_choices($pdo);
                  if (!empty($lot['seller_id'])) {
                    $creator=$lot['created_by_admin_id']??null;
                    $displayBuddy=isset($buddyOptions[$creator]) ? $creator : (int)$_SESSION['admin_id'];
                  }
                  $submittedBuddy=filter_var($submitted['buddy_admin_id']??$submitted['buddy_form_choice']??null,
                    FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                  if (isset($buddyOptions[$submittedBuddy])) $displayBuddy=$submittedBuddy;
                ?>
                <input type="hidden" name="buddy_form_choice" value="<?=e((string)$displayBuddy)?>" <?=$selectedSeller?'':'disabled'?>>
                <label>Buddy<select name="buddy_admin_id" <?=$selectedSeller?'disabled':''?>>
                  <?php if (!isset($buddyOptions[$displayBuddy??0])): ?><option value="<?=e((string)$displayBuddy)?>"><?=e(buddy_label($pdo,$displayBuddy))?></option><?php endif; ?>
                  <?php foreach ($buddyOptions as $buddyOptionId=>$buddyOptionLabel): ?>
                    <option value="<?=(int)$buddyOptionId?>" <?=(int)$displayBuddy===(int)$buddyOptionId?'selected':''?>><?=e($buddyOptionLabel)?></option>
                  <?php endforeach; ?>
                </select></label>
              <?php elseif (!empty($lot['seller_id'])): ?>
                <p class="lot-editor-help">Bij loskoppelen wordt de actieve maker de buddy. Als de maker niet actief is, word jij de buddy.</p>
              <?php else: ?>
                <p class="lot-editor-help"><strong>Buddy</strong> <?=e(buddy_label($pdo,$displayBuddy))?></p>
              <?php endif; ?>
            </div>
            <label class="lot-full"><span class="lot-editor-label">Titel <span class="lot-required">*</span></span><input type="text" name="title" value="<?=e($d['title'])?>" maxlength="50" required placeholder="Bijvoorbeeld: Champagnepakket"></label>
            <label class="lot-full">Ondertitel<input type="text" name="subtitle" value="<?=e($d['subtitle'])?>" maxlength="50" placeholder="Aanvullende informatie"></label>
          </div>
        </section>
        <section class="lot-editor-card"><div class="lot-editor-card-header"><span class="lot-editor-step">02</span><div><h2>Beschrijving</h2><p>Beschrijf het object zo helder mogelijk voor geïnteresseerde bezoekers.</p></div></div>
          <div class="lot-editor-fields"><label>Beschrijving<textarea name="description" rows="6" maxlength="250" placeholder="Wat maakt dit kavel bijzonder?"><?=e($d['description'])?></textarea></label><label>Details, afmetingen en staat<textarea name="details" rows="4" maxlength="100" placeholder="Afmetingen, technische informatie, eventuele gebruikssporen …"><?=e($d['details'])?></textarea></label></div>
        </section>
        <section class="lot-editor-card"><div class="lot-editor-card-header"><span class="lot-editor-step">03</span><div><h2>Waardebepaling</h2><p>Marktprijs en startbod in hele euro’s, zonder decimalen.</p></div></div>
          <div class="lot-editor-seller-percentage">
            <label for="lot-seller-percentage">Percentage verkoper</label>
            <input id="lot-seller-percentage" name="seller_percentage" type="range" min="0" max="60" step="30"
              value="<?=in_array((string)$d['seller_percentage'],['0','30','60'],true) ? e((string)$d['seller_percentage']) : '0'?>"
              aria-describedby="lot-seller-percentage-ticks lot-seller-percentage-hint">
            <div class="lot-editor-percentage-ticks" id="lot-seller-percentage-ticks">
              <span>0%</span><span>30% <small>(vanaf € 200)</small></span><span>60% <small>(vanaf € 500)</small></span>
            </div>
            <p id="lot-seller-percentage-hint">Bij 30% of 60% moet je een verkoper selecteren. Ontbrekende bankgegevens kun je later aanvullen.</p>
          </div>
          <div class="lot-editor-fields lot-editor-two"><label>Marktprijs (€)<input type="number" min="0" step="1" <?=lot_is_sold_market($lot ?? [])?'readonly ':''?>name="market_price" value="<?=e(lot_price_input_value($d['market_price'], $submitted !== null))?>" placeholder="0"></label><label>Startbod (€)<input type="number" min="0" max="9999999999" step="1" name="starting_bid" value="<?=e(lot_price_input_value($d['starting_bid'], $submitted !== null))?>" placeholder="0"></label></div>
          <?php if (isset($sale['sale_price'])): ?>
            <div class="lot-editor-fields lot-editor-two lot-editor-sale-value">
              <?php if ($canCorrectSale): ?>
                <label>Verkoopprijs (€)
                  <input form="lot-sale-correction-form" type="number" name="price" min="1" max="9999999999" step="1" required value="<?=e((string)$sale['sale_price'])?>">
                </label>
                <div><button form="lot-sale-correction-form" class="secondary" type="submit">Prijs corrigeren</button></div>
              <?php else: ?>
                <p class="lot-full">Verkoopprijs: <strong><?=e(money($sale['sale_price']))?></strong></p>
              <?php endif; ?>
              <p class="lot-full">Uit te betalen bedrag aan verkoper: <strong id="lot-seller-payout"><?=e(money($sellerPayoutCents / 100))?></strong></p>
            </div>
          <?php endif; ?>
        </section>
      </div>
    </div>
    </fieldset>
  </form>
  <?php if(!$lot): ?>
  <section class="lot-editor-card lot-editor-photos">
    <div class="lot-editor-card-header"><div><h2>Foto's bij dit kavel</h2><p>Selecteer maximaal 3 foto's. Ze verschijnen meteen als voorbeeld en worden opgeslagen zodra je het nieuwe kavel bewaart.</p></div></div>
    <div class="lot-editor-photo-grid" id="lot-new-photo-grid" data-max-photos="3">
      <div class="lot-editor-photo lot-editor-photo-add">
        <label class="lot-editor-photo-add-picker">
          <span class="lot-editor-upload-icon" aria-hidden="true">＋</span>
          <strong>Foto toevoegen</strong>
          <span class="lot-editor-photo-add-help">JPG, PNG, WebP, HEIC of HEIF · max. 16 MB</span>
          <input type="file" name="photos[]" form="lot-editor-form" accept="image/*" aria-label="Foto selecteren">
        </label>
      </div>
    </div>
    <div class="lot-editor-photo-upload-actions">
      <p class="lot-editor-help" id="lot-new-photo-status" role="status" aria-live="polite">Foto's worden opgeslagen wanneer je op Kavel opslaan klikt.</p>
    </div>
    <template id="lot-new-photo-picker-template">
      <div class="lot-editor-photo lot-editor-photo-add">
        <label class="lot-editor-photo-add-picker">
          <span class="lot-editor-upload-icon" aria-hidden="true">＋</span>
          <strong>Foto toevoegen</strong>
          <span class="lot-editor-photo-add-help">JPG, PNG, WebP, HEIC of HEIF · max. 16 MB</span>
          <input type="file" name="photos[]" form="lot-editor-form" accept="image/*" aria-label="Foto selecteren">
        </label>
      </div>
    </template>
    <script src="<?=e(url('admin/lot-new-photo-preview.js', ['v'=>substr((string)hash_file('sha256', __DIR__ . '/lot-new-photo-preview.js'), 0, 12)]))?>" defer></script>
  </section>
  <div class="lot-editor-bottom"><a class="secondary" href="<?=e(url('admin/index.php'))?>">Annuleren</a><?php if($canEditLot): ?><button form="lot-editor-form" class="primary" type="submit">Kavel opslaan</button><?php endif; ?></div>
  <?php endif; ?>
  <?php if($lot): ?>
  <section class="lot-editor-card lot-editor-photos"><div class="lot-editor-card-header"><div><h2>Foto's bij dit kavel</h2><p>De foto met het laagste volgnummer verschijnt als hoofdfoto. Voeg hier foto's toe of verwijder bestaande foto's.</p></div></div>
    <?php if($canEditLot && count($images)<3): ?>
    <form id="lot-photo-upload-form" method="post" enctype="multipart/form-data">
      <?=csrf_field()?><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="add-photo">
    </form>
    <?php endif; ?>
    <div class="lot-editor-photo-grid" id="lot-photo-grid" data-existing-count="<?=count($images)?>" data-max-photos="3">
      <?php foreach($images as $photo): ?>
      <div class="lot-editor-photo">
        <img src="<?=e(url($photo['path']))?>" alt="Kavelfoto">
        <?php if($canEditLot): ?><form method="post" onsubmit="return confirm('Deze foto verwijderen?')"><?=csrf_field()?><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="remove-photo"><input type="hidden" name="photo_id" value="<?=(int)$photo['id']?>"><button class="lot-editor-remove-photo" type="submit">Foto verwijderen</button></form><?php endif; ?>
      </div>
      <?php endforeach; ?>
      <?php if($canEditLot && count($images)<3): ?>
      <div class="lot-editor-photo lot-editor-photo-add">
        <label class="lot-editor-photo-add-picker">
          <span class="lot-editor-upload-icon" aria-hidden="true">＋</span>
          <strong>Foto toevoegen</strong>
          <span class="lot-editor-photo-add-help">JPG, PNG, WebP, HEIC of HEIF · max. 16 MB</span>
          <input type="file" name="photos[]" form="lot-photo-upload-form" accept="image/*" aria-label="Foto selecteren">
        </label>
      </div>
      <?php endif; ?>
    </div>
    <?php if($canEditLot && count($images)<3): ?>
    <div class="lot-editor-photo-upload-actions">
      <p class="lot-editor-help" id="lot-photo-upload-status" role="status" aria-live="polite"></p>
    </div>
    <template id="lot-photo-picker-template">
      <div class="lot-editor-photo lot-editor-photo-add">
        <label class="lot-editor-photo-add-picker">
          <span class="lot-editor-upload-icon" aria-hidden="true">＋</span>
          <strong>Foto toevoegen</strong>
          <span class="lot-editor-photo-add-help">JPG, PNG, WebP, HEIC of HEIF · max. 16 MB</span>
          <input type="file" name="photos[]" form="lot-photo-upload-form" accept="image/*" aria-label="Foto selecteren">
        </label>
      </div>
    </template>
    <script src="<?=e(url('admin/lot-photo-preview.js', ['v'=>substr((string)hash_file('sha256', __DIR__ . '/lot-photo-preview.js'), 0, 12)]))?>" defer></script>
    <?php endif; ?>
  </section>
  <div class="lot-editor-bottom"><a class="secondary" href="<?=e(url('admin/index.php'))?>">Annuleren</a><?php if($canEditLot): ?><button form="lot-editor-form" class="primary" type="submit">Wijzigingen opslaan</button><?php endif; ?></div>
  <?php if(lot_can_delete(effective_admin_role(), (int)$_SESSION['admin_id'], $lot)): ?><details class="lot-editor-danger"><summary>Gevarenzone — kavel definitief verwijderen</summary><p>Dit verwijdert het kavel en alle gekoppelde foto's. Deze actie kan niet ongedaan gemaakt worden.</p><form method="post" onsubmit="return confirm('Dit kavel en alle foto\'s definitief verwijderen?')"><?=csrf_field()?><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="delete-lot"><button class="danger" type="submit">Kavel definitief verwijderen</button></form></details><?php endif; ?>
  <?php endif; ?>
  <?php if($lot): ?>
    <div class="lot-audit-summary" aria-label="Bewerkingsgeschiedenis">
      <span><strong>Aangemaakt door:</strong> <?=e($creatorLabel)?> · <?=e(lot_audit_label((string)($lot['created_at']??'')))?> (Brussel)</span>
      <span><strong>Laatste wijziging:</strong> <?=e($lastEditorLabel)?> · <?=e(lot_audit_label($lot['last_edited_at']??null))?><?=!empty($lot['last_edited_at'])?' (Brussel)':''?></span>
    </div>
  <?php endif; ?>
</div>
<script src="<?=e(url('admin/lot-unsaved-warning.js', ['v'=>substr((string)hash_file('sha256', __DIR__ . '/lot-unsaved-warning.js'), 0, 12)]))?>" defer></script>

<script src="<?=e(url('admin/lot-seller-picker.js', ['v'=>substr((string)hash_file('sha256', __DIR__ . '/lot-seller-picker.js'), 0, 12)]))?>" defer></script>
<script>
(() => {
  const sold = document.querySelector('[data-lot-auction-sold]');
  const location = document.querySelector('select[name="sale_location"]');
  if (!sold || !location) return;
  const sync = () => {
    sold.disabled = location.value === 'markt';
    if (sold.disabled && sold.selected) sold.parentElement.value = 'published';
  };
  location.addEventListener('change', sync);
  sync();
})();
</script>
<?php admin_bottom(); ?>
