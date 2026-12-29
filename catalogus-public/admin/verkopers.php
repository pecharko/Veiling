<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/private/bootstrap.php';
require_once dirname(__DIR__,2).'/private/lot_sellers.php';
require_once dirname(__DIR__,2).'/private/admin_names.php';
require_once dirname(__DIR__,2).'/private/catalog_mutex.php';
require_auth();
require_once dirname(__DIR__,2).'/private/artist_submissions.php';
// Read-only detail shares the already authorized seller/artist overview entry
// point. Keep the dedicated editor and all mutation routes unchanged.
if (($_GET['view'] ?? '') === '1') {
  require __DIR__ . '/verkoper-bekijken.php';
  exit;
}
$sellerScreen=($sellerScreen??'particulier')==='kunstenaar'?'kunstenaar':'particulier';
$screenUrl=$sellerScreen==='kunstenaar'?'admin/kunstenaars.php':'admin/verkopers.php';
$editorUrl=$sellerScreen==='kunstenaar'?'admin/kunstenaar-bewerken.php':'admin/verkoper.php';
$screenTitle=$sellerScreen==='kunstenaar'?'Kunstenaars':'Verkopers';
$screenSingular=$sellerScreen==='kunstenaar'?'kunstenaar':'verkoper';
$pdo=db();
$error='';
$sourceOptions=[''=>'Alle kunstenaars','intern'=>'Intern','extern'=>'Extern'];
$requestedSource=$_GET['source']??'';
$filterSource=$sellerScreen==='kunstenaar' && is_string($requestedSource) && isset($sourceOptions[$requestedSource]) ? $requestedSource : '';
$tileLabels=['without_lots'=>'Zonder kavels','with_lots'=>'Met kavels','incomplete'=>'Profiel onvolledig','bank_missing'=>'Bankgegevens missing'];
if ($sellerScreen==='kunstenaar') $tileLabels['duplicates']='Duplicates';
$canFilterMissingBuddy=buddy_can_assign(effective_admin_role());
if ($canFilterMissingBuddy) $tileLabels['buddy_missing']='Zonder buddy';
$requestedTile=$_GET['tile']??(($canFilterMissingBuddy && ($_GET['buddy']??'')==='missing')?'buddy_missing':'');
$tileFilter=is_string($requestedTile) && isset($tileLabels[$requestedTile]) ? $requestedTile : '';
if (is_post()) {
  check_csrf();
  if (!in_array(($_POST['action']??''),['delete','artist-publication','refuse'],true)) { http_response_code(400); exit('Ongeldige actie.'); }
  $sellerId=filter_var($_POST['seller_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if ($sellerId===false || $sellerId===null) { http_response_code(400); exit('Ongeldige selectie voor '.$screenSingular.'.'); }
  // Never allow an artist operation on the private-seller screen or vice versa.
  $screenCheck=$pdo->prepare('SELECT seller_type FROM lot_sellers WHERE id=?');
  $screenCheck->execute([(int)$sellerId]);
  if ($screenCheck->fetchColumn()!==$sellerScreen) { http_response_code(404); exit(ucfirst($screenSingular).' niet gevonden.'); }
  if (($_POST['action']??'')==='artist-publication' && $sellerScreen!=='kunstenaar') {
    http_response_code(403); exit('Deze actie is enkel beschikbaar bij kunstenaars.');
  }
  try {
    catalog_lock_for_request($pdo);
    if (!seller_can_manage(effective_admin_role())) { http_response_code(403); exit('Geen toegang.'); }
    if ($_POST['action']==='refuse') {
      if ($sellerScreen!=='kunstenaar' || !seller_can_publish_artist(effective_admin_role())) { http_response_code(403); exit('Geen toegang.'); }
      flash(artist_refuse($pdo,(int)$sellerId,effective_admin_role(),(int)$_SESSION['admin_id'],($_POST['notify']??'')==='1',(string)($_POST['message']??'')));
      header('Location: '.url($screenUrl,['status'=>'refused']).'#seller-row-'.(int)$sellerId,true,303);
      exit;
    }
    if (($_POST['action']??'')==='artist-publication') {
      $status=(string)($_POST['artist_status']??'');
      $reactivate=$status==='reactivate';
      if ($reactivate) $status='new';
      if (!in_array($status,['new','published','unpublished'],true)) throw new InvalidArgumentException('Ongeldige publicatiestatus.');
      seller_set_artist_publication($pdo,(int)$sellerId,['unpublished'=>0,'published'=>1,'new'=>2][$status],effective_admin_role(),(int)$_SESSION['admin_id'],$reactivate);
      if (($_SERVER['HTTP_X_REQUESTED_WITH']??'')==='XMLHttpRequest') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $audit=$pdo->prepare('SELECT updated_by_name FROM lot_sellers WHERE id=?');
        $audit->execute([$sellerId]);
        echo json_encode(['ok'=>true,'status'=>$status,'editor'=>$audit->fetchColumn()],JSON_UNESCAPED_UNICODE);
        exit;
      }
      flash($reactivate?'Kunstenaar teruggezet op Nieuw.':'Publicatiestatus kunstenaar aangepast.');
      if ($reactivate) {
        header('Location: '.url($screenUrl,['status'=>'new']).'#seller-row-'.(int)$sellerId,true,303);
        exit;
      }
      $returnStatus=in_array(($_GET['status']??''),['new','published','unpublished','refused'],true)?(string)$_GET['status']:'';
      $returnSearch=mb_substr(trim((string)($_GET['q']??'')),0,100);
      $returnReadiness=in_array(($_GET['readiness']??''),['no_portrait','missing_text','texts_ready','complete'],true)?(string)$_GET['readiness']:'';
      $returnParams=['status'=>$returnStatus,'readiness'=>$returnReadiness,'q'=>$returnSearch,'per_page'=>in_array((int)($_GET['per_page']??20),[20,50,100],true)?(int)$_GET['per_page']:20];
      if ($filterSource!=='') $returnParams['source']=$filterSource;
       if (($_GET['mine']??'')==='1') $returnParams['mine']='1';
       if (in_array($_GET['buddy']??'', ['mine','missing'], true)) $returnParams['buddy']=$_GET['buddy'];
       if ($tileFilter!=='') $returnParams['tile']=$tileFilter;
      foreach (['kunstenaar','particulier'] as $returnGroup) {
        $key='pagina_'.$returnGroup;
        $returnParams[$key]=max(1,(int)($_GET[$key]??1));
      }
      header('Location: '.url($screenUrl,$returnParams).'#seller-row-'.(int)$sellerId,true,303);
      exit;
    }
    $seller=seller_require_edit($pdo,(int)$sellerId,effective_admin_role(),(int)$_SESSION['admin_id'],$sellerScreen);
    if (!seller_can_delete_as_owner(effective_admin_role(),(int)$_SESSION['admin_id'],$seller)) {
      http_response_code(403); exit('Geen bewerkingsrechten om deze '.$screenSingular.' te verwijderen.');
    }
    seller_delete($pdo,(int)$sellerId,effective_admin_role(),(int)$_SESSION['admin_id']);
    if ($sellerScreen==='kunstenaar') {
      flash('Kunstenaar en bijbehorende foto’s verwijderd.');
      redirect($screenUrl,($_GET['status']??'')==='refused'?['status'=>'refused']:[]);
    }
    flash('Verkoper verwijderd.');
    redirect($screenUrl);
  } catch (InvalidArgumentException $ex) {
    $error=$ex->getMessage();
  } catch (PDOException $ex) {
    error_log('[Verkopersbeheer] Wijziging mislukt.');
    $error='Wijziging mislukt. Controleer de database.';
  }
  if (($_POST['action']??'')==='artist-publication' && ($_SERVER['HTTP_X_REQUESTED_WITH']??'')==='XMLHttpRequest' && $error!=='') {
    http_response_code(422);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok'=>false,'error'=>$error],JSON_UNESCAPED_UNICODE);
    exit;
  }
}
try {
  $rows=seller_list($pdo);
  $portraitPaths=$pdo->query("SELECT seller_id,path FROM seller_images WHERE image_kind='portrait' AND slot=1")->fetchAll(PDO::FETCH_KEY_PAIR);
  $workPaths=$pdo->query("SELECT seller_id,path FROM seller_images WHERE image_kind='work'")->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
  error_log('[Verkopersbeheer] Laden mislukt.');
  http_response_code(503);
  admin_top($screenTitle);
  echo '<div class="alert warning" role="alert">Verkopersbeheer is nog niet beschikbaar. Controleer of de afzonderlijke databasemigratie in de lokale testomgeving is toegepast.</div>';
  admin_bottom();
  exit;
}
admin_top($screenTitle);
if ($sellerScreen==='kunstenaar' && artist_local_preview() && seller_can_publish_artist(effective_admin_role())): ?>
<details class="dashboard-panel"><summary>Lokale testmailbox voor kunstenaars</summary>
<?php $messages=glob(sys_get_temp_dir().'/artist-preview-mail/*.eml') ?: [];
usort($messages,static fn($a,$b)=>filemtime($b)<=>filemtime($a));
if (!$messages): ?><p>Nog geen testmails ontvangen.</p><?php endif;
foreach (array_slice($messages,0,10) as $message): ?><pre style="white-space:pre-wrap"><?=e(file_get_contents($message))?></pre><?php endforeach; ?>
</details>
<?php endif; ?>

<?php
$filterStatus=in_array(($_GET['status']??''),['new','published','unpublished','refused'],true)?(string)$_GET['status']:'';
$filterReadiness=in_array(($_GET['readiness']??''),['no_portrait','missing_text','texts_ready','complete'],true)?(string)$_GET['readiness']:'';
$search=mb_substr(trim((string)($_GET['q']??'')),0,100);
$perPage=in_array((int)($_GET['per_page']??20),[20,50,100],true)?(int)($_GET['per_page']??20):20;
$buddyScope=($_GET['buddy']??'')==='mine' ? 'mine' : '';
$mine=$buddyScope==='' && ($_GET['mine']??'')==='1';
$ownSellerId=(int)$_SESSION['admin_id'];
function seller_page_url(string $groupType,int $page): string {
  $params=array_intersect_key($_GET,array_flip(['q','status','readiness','per_page','pagina_kunstenaar','pagina_particulier','mine','buddy','tile','source']));
  $params['pagina_'.$groupType]=$page;
  return url($GLOBALS['sellerScreen']==='kunstenaar'?'admin/kunstenaars.php':'admin/verkopers.php',$params).'#seller-list-'.$groupType.'-heading';
}
$artistCount=count(array_filter($rows,static fn($row)=>$row['seller_type']==='kunstenaar'));
$privateCount=count($rows)-$artistCount;
// Calculate readiness for all artists before filtering/pagination (no per-row DB queries).
$validWorkBySeller=[];
foreach ($workPaths as $workPhoto) {
  if (seller_artist_has_portrait_path((string)$workPhoto['path'])) $validWorkBySeller[(int)$workPhoto['seller_id']]=true;
}
foreach ($rows as &$row) {
  if ($row['seller_type']!=='kunstenaar') continue;
  $row['publication_readiness']=seller_artist_publication_readiness(
    $row,
    seller_artist_has_portrait_path((string)($portraitPaths[(int)$row['id']]??'')),
    isset($validWorkBySeller[(int)$row['id']])
  );
}
unset($row);
$screenRows=[];
$refusedRows=[];
foreach ($rows as $row) {
  if ($row['seller_type']!==$sellerScreen) continue;
  if ($buddyScope==='mine' && (int)($row['buddy_admin_id']??0)!==$ownSellerId) continue;
  $row['bank_missing']=(bool)$row['has_payout_lots'] && !seller_bank_fields_complete($row);
  if ($sellerScreen==='kunstenaar' && (int)$row['artist_published']===ARTIST_REFUSED) {
    $refusedRows[]=$row;
    continue;
  }
  if (!$mine || (int)$row['created_by_admin_id']===$ownSellerId) $screenRows[]=$row;
}
$showRefused=$sellerScreen==='kunstenaar' && $filterStatus==='refused';
$activeTile = $sellerScreen==='kunstenaar' ? match (true) {
  $showRefused => 'refused',
  in_array($tileFilter,['incomplete','bank_missing','buddy_missing','duplicates','without_lots'],true) => $tileFilter,
  $filterReadiness==='no_portrait' => 'no_portrait',
  $filterStatus!=='' => $filterStatus,
  default => 'total',
} : (in_array($tileFilter,['with_lots','without_lots','bank_missing','buddy_missing'],true) ? $tileFilter : 'total');
$matchesSource=static fn(array $row):bool => $filterSource==='' || (empty($row['submission_hash'])?'intern':'extern')===$filterSource;
$stats=[
  'total'=>count($screenRows),
  'without_lots'=>count(array_filter($screenRows,static fn($row)=>(int)$row['lot_count']===0 && $matchesSource($row))),
  'with_lots'=>count(array_filter($screenRows,static fn($row)=>(int)$row['lot_count']>0)),
  'published'=>count(array_filter($screenRows,static fn($row)=>(int)$row['artist_published']===1)),
  'new'=>count(array_filter($screenRows,static fn($row)=>(int)$row['artist_published']===2)),
  'unpublished'=>count(array_filter($screenRows,static fn($row)=>(int)$row['artist_published']===0)),
  'refused'=>count($refusedRows),
  'no_portrait'=>count(array_filter($screenRows,static fn($row)=>($row['publication_readiness']??'')==='no_portrait')),
  'incomplete'=>count(array_filter($screenRows,static fn($row)=>($row['publication_readiness']??'')!=='complete')),
  'bank_missing'=>count(array_filter($screenRows,static fn($row)=>$row['bank_missing'] && $matchesSource($row))),
  'buddy_missing'=>count(array_filter($screenRows,static fn($row)=>$row['buddy_admin_id']===null && $matchesSource($row))),
  'duplicates'=>count(array_filter($screenRows,static fn($row)=>$row['duplicate_profile'] && $matchesSource($row))),
];
function seller_dashboard_url(array $params=[]): string {
  $base=[];
  if (($GLOBALS['mine']??false)===true) $base['mine']='1';
  if ($GLOBALS['buddyScope']!=='') $base['buddy']=$GLOBALS['buddyScope'];
  if ($GLOBALS['filterSource']!=='') $base['source']=$GLOBALS['filterSource'];
  return url($GLOBALS['screenUrl'],array_merge($base,$params));
}
$scopeParams=array_intersect_key($_GET,array_flip(['q','status','readiness','per_page','tile','source']));
if ($showRefused) unset($scopeParams['status']);
if ($tileFilter==='buddy_missing') $scopeParams['tile']='buddy_missing';
$myParams=$scopeParams;
$myParams['mine']='1';
$facetRows=array_filter($showRefused?$refusedRows:$screenRows,static function($row) use ($filterStatus,$tileFilter,$search):bool {
  if ($filterStatus!=='' && $row['seller_type']==='kunstenaar'
      && (int)$row['artist_published']!==['unpublished'=>0,'published'=>1,'new'=>2,'refused'=>ARTIST_REFUSED][$filterStatus]) return false;
  if ($tileFilter==='without_lots' && (int)$row['lot_count']!==0) return false;
  if ($tileFilter==='with_lots' && (int)$row['lot_count']===0) return false;
  if ($tileFilter==='incomplete' && ($row['publication_readiness']??'')==='complete') return false;
  if ($tileFilter==='bank_missing' && !$row['bank_missing']) return false;
  if ($tileFilter==='buddy_missing' && $row['buddy_admin_id']!==null) return false;
  if ($tileFilter==='duplicates' && !$row['duplicate_profile']) return false;
  return $search==='' || mb_stripos((string)$row['name'],$search)!==false
    || mb_stripos((string)$row['artist_name'],$search)!==false;
});
$filteredRows=[];
$availableSources=[];
$availableReadiness=[];
foreach ($facetRows as $row) {
  $sourceMatches=$matchesSource($row);
  $readiness=$row['publication_readiness']??'';
  $readinessMatches=$sellerScreen!=='kunstenaar' || $filterReadiness==='' || $filterReadiness===$readiness;
  if ($readinessMatches) $availableSources[empty($row['submission_hash'])?'intern':'extern']=true;
  if ($sourceMatches) $availableReadiness[$readiness]=true;
  if ($sourceMatches && $readinessMatches) $filteredRows[]=$row;
}
$activeArtistFilters=[];
if ($sellerScreen==='kunstenaar') {
  $statusLabels=['new'=>'Nieuw','published'=>'Gepubliceerd','unpublished'=>'Niet gepubliceerd','refused'=>'Geweigerd'];
  $readinessLabels=['no_portrait'=>'Geen portret','missing_text'=>'Tekst ontbreekt','texts_ready'=>'Teksten compleet','complete'=>'Profiel compleet'];
  $readinessOptions=['no_portrait'=>'Rood – geen portret','missing_text'=>'Oranje – tekst ontbreekt','texts_ready'=>'Lichtgroen – teksten compleet','complete'=>'Donkergroen – profiel compleet'];
  $dashboardFacets=[
    'source'=>['Herkomst kunstenaar','Alle kunstenaars',array_intersect_key($sourceOptions,$availableSources),$filterSource,$sourceOptions[$filterSource]],
    'readiness'=>['Klaar om te publiceren','Alle gereedheidsniveaus',array_intersect_key($readinessOptions,$availableReadiness),$filterReadiness,$readinessLabels[$filterReadiness]??''],
  ];
  $activeArtistFilters=array_filter([
    $mine ? 'Mijn kunstenaars' : '',
    $filterSource!=='' ? $sourceOptions[$filterSource] : '',
    $statusLabels[$filterStatus]??'',
    $readinessLabels[$filterReadiness]??'',
    $tileLabels[$tileFilter]??'',
    $search!=='' ? 'Zoekterm: '.$search : '',
  ]);
}
?>
<div class="dashboard-modern seller-manager">
  <div class="dashboard-scope" data-dashboard-filter-part="scope" aria-label="Hoofdfilter voor het volledige <?=e($sellerScreen==='kunstenaar'?'kunstenaarsoverzicht':'verkopersoverzicht')?>">
    <div class="dashboard-scope-heading"><strong>Filter het volledige overzicht</strong></div>
    <div class="dashboard-scope-options" role="group" aria-label="Welke <?=e($sellerScreen==='kunstenaar'?'kunstenaars':'verkopers')?> tonen?">
      <a class="dashboard-stat dashboard-scope-option <?=!$showRefused&&!$mine&&$buddyScope===''?'is-selected':''?>" href="<?=e(url($screenUrl,$scopeParams))?>" <?=!$showRefused&&!$mine&&$buddyScope===''?'aria-current="page"':''?>><span class="dashboard-icon" aria-hidden="true">◇</span><span><strong>Alle <?=$sellerScreen==='kunstenaar'?'kunstenaars':'verkopers'?></strong><small>Van alle medewerkers</small></span><span class="dashboard-scope-check" aria-hidden="true"><?=!$showRefused&&!$mine&&$buddyScope===''?'✓':''?></span></a>
      <a class="dashboard-stat dashboard-scope-option <?=!$showRefused&&$buddyScope==='mine'?'is-selected':''?>" href="<?=e(url($screenUrl,['buddy'=>'mine']+($tileFilter==='buddy_missing'?array_diff_key($scopeParams,['tile'=>true]):$scopeParams)))?>" <?=!$showRefused&&$buddyScope==='mine'?'aria-current="page"':''?>><span class="dashboard-icon" aria-hidden="true">◎</span><span><strong>Mijn buddy-items</strong><small>Toegewezen aan mij</small></span><span class="dashboard-scope-check" aria-hidden="true"><?=!$showRefused&&$buddyScope==='mine'?'✓':''?></span></a>
      <a class="dashboard-stat dashboard-scope-option <?=!$showRefused&&$mine?'is-selected':''?>" href="<?=e(url($screenUrl,$myParams))?>" <?=!$showRefused&&$mine?'aria-current="page"':''?>><span class="dashboard-icon" aria-hidden="true">◉</span><span><strong>Aangemaakt door mij</strong></span><span class="dashboard-scope-check" aria-hidden="true"><?=!$showRefused&&$mine?'✓':''?></span></a>
    </div>
  </div>
  <div class="dashboard-stats seller-dashboard-stats" data-dashboard-filter-part="stats" aria-label="Statistieken <?=$sellerScreen==='kunstenaar'?'kunstenaars':'verkopers'?>">
    <?php
    $artistOverview=$sellerScreen==='kunstenaar';
    $bankTile=['Bankgegevens missing','!',['tile'=>'bank_missing']];
    $buddyTile=['Zonder buddy','!',['tile'=>'buddy_missing']];
    $tiles=['total'=>['Totaal','◇',[]]] + ($artistOverview ? [
      'no_portrait'=>['Zonder portret','!',['readiness'=>'no_portrait']],
      'incomplete'=>['Profiel onvolledig','!',['tile'=>'incomplete']],
      'without_lots'=>['Kunstenaars zonder kavel','!',['tile'=>'without_lots']],
      'bank_missing'=>$bankTile,
      'buddy_missing'=>$buddyTile,
      'duplicates'=>['Duplicates','!',['tile'=>'duplicates']],
      'new'=>['Nieuw','✦',['status'=>'new']],
      'published'=>['Gepubliceerd','◉',['status'=>'published']],
      'unpublished'=>['Niet gepubliceerd','◎',['status'=>'unpublished']],
      'refused'=>['Geweigerd','×',['status'=>'refused']],
    ] : [
      'bank_missing'=>$bankTile,
      'buddy_missing'=>$buddyTile,
      'without_lots'=>['Zonder kavels','!',['tile'=>'without_lots']],
      'with_lots'=>['Met kavels','▧',['tile'=>'with_lots']],
    ]);
    foreach ($tiles as $tileKey=>[$label,$icon,$params]):
      $count=$stats[$tileKey];
      if ($tileKey==='buddy_missing' && (!$canFilterMissingBuddy || $buddyScope==='mine')) continue;
      if ($count===0) continue;
      $href=match ($tileKey) {
        'total'=>url($screenUrl,$buddyScope!==''?['buddy'=>$buddyScope]:($mine?['mine'=>'1']:[])),
        'refused'=>url($screenUrl,$params),
        default=>seller_dashboard_url($params),
      };
      $warning=in_array($tileKey,['no_portrait','incomplete','bank_missing','buddy_missing','duplicates','without_lots'],true);
    ?>
      <a class="dashboard-stat<?=$warning?' is-warning':''?><?=$tileKey==='buddy_missing'?' is-buddy-warning':''?>" href="<?=e($href)?>" <?=$activeTile===$tileKey?'aria-current="page"':''?>
        <?php if ($tileKey==='bank_missing'): ?>aria-label="<?=e(($artistOverview?'Kunstenaars':'Verkopers').' met ontbrekende bankgegevens tonen')?>"<?php endif; ?>>
        <span class="dashboard-icon" aria-hidden="true"><?=e($icon)?></span>
        <div><small><?=e($tileKey==='bank_missing'?$label:mb_strtoupper($label))?></small><div>
          <strong><?=$count?></strong>
          <?=$artistOverview?($count===1?'kunstenaar':'kunstenaars'):($count===1?'verkoper':'verkopers')?>
        </div></div>
      </a>
    <?php endforeach; ?>
  </div>
  <p class="dashboard-subtitle"><?=$sellerScreen==='kunstenaar'?'Beheer kunstenaars, portretten en publicatiestatus. Contact- en bankgegevens blijven privé.':'Beheer particuliere verkopers en hun contact- en bankgegevens op één afgeschermde plaats.'?></p>
  <?php if ($error): ?><div class="alert error" role="alert"><?=e($error)?></div><?php endif; ?>
  <section class="dashboard-panel" aria-labelledby="seller-filter-heading">
    <div class="dashboard-panel-heading">
      <div>
        <h2 id="seller-filter-heading"><?=e($screenTitle)?></h2>
        <p>Zoek binnen <?=e($sellerScreen==='kunstenaar'?'kunstenaars':'particuliere verkopers')?>.</p>
      </div>
      <a class="primary" href="<?=e(url($editorUrl))?>">+ Nieuwe <?=e($screenSingular)?></a>
    </div>
    <form class="dashboard-filters seller-filters <?=$sellerScreen==='kunstenaar'?'':'seller-filters-private'?>" method="get" role="search" data-dashboard-filters>
      <label class="dashboard-search"><span class="sr-only">Zoek verkoper of kunstenaarsnaam</span><input type="search" name="q" placeholder="Zoek naam of kunstenaarsnaam…" value="<?=e($search)?>"></label>
      <?php if($sellerScreen==='kunstenaar'): ?>
        <?php require dirname(__DIR__,2).'/private/dashboard_filter_fields.php'; ?>
        <?php if ($filterStatus!==''): ?><input type="hidden" name="status" value="<?=e($filterStatus)?>"><?php endif; ?>
      <?php endif; ?>
      <?php if ($mine): ?><input type="hidden" name="mine" value="1"><?php endif; ?>
      <?php if ($tileFilter!==''): ?><input type="hidden" name="tile" value="<?=e($tileFilter)?>"><?php endif; ?>
      <label><span class="sr-only">Aantal verkopers per pagina</span><select name="per_page" aria-label="Verkopers per pagina"><?php foreach([20,50,100] as $limit): ?><option value="<?=$limit?>" <?=$perPage===$limit?'selected':''?>><?=$limit?> per pagina</option><?php endforeach; ?></select></label>
      <?php if ($buddyScope!==''): ?><input type="hidden" name="buddy" value="<?=e($buddyScope)?>"><?php endif; ?>
      <noscript><button class="primary" type="submit">Zoeken</button></noscript>
    </form>
    <p class="sr-only" role="status" data-dashboard-filter-status></p>
  </section>
  <?php foreach ([$sellerScreen=>($sellerScreen==='kunstenaar'?'Kunstenaars':'Particuliere verkopers')] as $groupType=>$groupLabel): ?>
    <?php
      $allGroupRows=array_values(array_filter($filteredRows,static fn($row)=>$row['seller_type']===$groupType));
      $groupTotal=count($allGroupRows);
      $groupPages=max(1,(int)ceil($groupTotal/$perPage));
      $groupPage=max(1,min($groupPages,(int)($_GET['pagina_'.$groupType]??1)));
      $groupRows=array_slice($allGroupRows,($groupPage-1)*$perPage,$perPage);
    ?>
  <section class="dashboard-panel" data-dashboard-filter-part="list" aria-labelledby="seller-list-<?=e($groupType)?>-heading">
    <div class="dashboard-panel-heading">
      <div><h2 id="seller-list-<?=e($groupType)?>-heading"><?=e(implode(' · ',[$groupLabel,...$activeArtistFilters]))?></h2><p data-dashboard-result-count><?=$groupTotal?> resultaten</p></div>
    </div>
    <div class="dashboard-table-scroll">
      <table class="dashboard-table seller-table">
        <thead><tr>
          <?php if ($groupType==='kunstenaar'): ?>
            <th scope="col">Portret</th><th scope="col">Kunstenaar</th><th scope="col">Buddy</th><th scope="col">Source</th><th scope="col">Duplicate</th><th scope="col">Publicatie</th><th scope="col">Klaar om te publiceren</th><th scope="col">Kavels</th><th scope="col">Bank</th><th scope="col">Acties</th>
          <?php else: ?>
            <th scope="col">Naam</th><th scope="col">Buddy</th><th scope="col">Kavels</th><th scope="col">Bank</th><th scope="col">Acties</th>
          <?php endif; ?>
        </tr></thead>
        <tbody>
          <?php foreach($groupRows as $r): ?>
            <tr id="seller-row-<?=(int)$r['id']?>">
              <?php $canEditSeller=seller_can_edit(effective_admin_role(),(int)$_SESSION['admin_id'],$r); ?>
              <?php if ($groupType==='kunstenaar'): ?>
                <?php
                  $portrait=(string)($portraitPaths[(int)$r['id']]??'');
                  $safePortrait=seller_artist_has_portrait_path($portrait);
                ?>
                <td class="seller-portrait-cell">
                  <?php if ($safePortrait): ?>
                    <img class="seller-portrait-thumb" src="<?=e(url($portrait))?>" alt="Portret van <?=e((string)$r['artist_name'])?>" loading="lazy" decoding="async" width="48" height="48">
                  <?php else: ?>
                    <span class="seller-portrait-placeholder" role="img" aria-label="Geen portret beschikbaar">👤</span>
                  <?php endif; ?>
                </td>
                <td class="dashboard-title"><a href="<?=e(url($canEditSeller?$editorUrl:$screenUrl,$canEditSeller?['id'=>(int)$r['id']]:['view'=>1,'id'=>(int)$r['id'],'type'=>'kunstenaar']))?>"><?=e((string)$r['artist_name'])?></a></td>
              <?php else: ?>
                <td class="dashboard-title"><a href="<?=e(url($canEditSeller?$editorUrl:$screenUrl,$canEditSeller?['id'=>(int)$r['id']]:['view'=>1,'id'=>(int)$r['id'],'type'=>'particulier']))?>"><?=e((string)$r['name'])?></a></td>
              <?php endif; ?>
              <td>
                <?php if ($r['buddy_admin_id']===null): ?>
                  <span class="seller-readiness dashboard-bank-missing">Zonder buddy</span>
                <?php else: ?>
                  <?=e(admin_name_label($r['buddy_name']))?>
                  <?php if (!(int)$r['buddy_active']): ?><small>Gedeactiveerd</small><?php endif; ?>
                <?php endif; ?>
              </td>
              <?php if ($groupType==='kunstenaar'): ?>
                <td><span class="seller-readiness <?=empty($r['submission_hash'])?'artist-origin-internal':'artist-origin-external'?>"><?=empty($r['submission_hash'])?'intern':'extern'?></span>
                  <?php if (empty($r['submission_hash'])): ?><small>Aangemaakt door <?=e($r['creator_name'] ?: 'Onbekend')?></small><?php endif; ?></td>
                <td><?php if ($r['duplicate_profile']): ?><span class="seller-readiness dashboard-bank-missing">Duplicate</span><?php endif; ?></td>
                <td><?php $artistStatus=(int)$r['artist_published']; ?><span class="seller-publication-status <?=([1=>'is-published',2=>'is-new',ARTIST_REFUSED=>'is-refused'][$artistStatus]??'is-unpublished')?>"><?=e(ARTIST_STATUS_LABELS[$artistStatus]??ARTIST_STATUS_LABELS[0])?></span></td>
                <?php
                  $readiness=(string)$r['publication_readiness'];
                  $readinessHelp=['no_portrait'=>'Een opgeslagen portretfoto ontbreekt','missing_text'=>'Slogan of korte voorstelling ontbreekt','texts_ready'=>'Portret, slogan en voorstelling aanwezig; nog geen werkfoto','complete'=>'Portret, slogan, voorstelling en minstens één werkfoto aanwezig'];
                ?>
                <td><span class="seller-readiness is-<?=e($readiness)?>" title="<?=e($readinessHelp[$readiness])?>"><?=e($readinessLabels[$readiness])?></span></td>
              <?php endif; ?>
              <td><span class="seller-lot-count"><?=(int)$r['lot_count']?></span></td>
              <td>
                <?php if ($r['bank_missing']): ?>
                  <?php if ($canEditSeller): ?>
                    <a class="seller-readiness dashboard-bank-missing" href="<?=e(url($editorUrl,['id'=>(int)$r['id']]))?>#verkoper-bankgegevens" aria-label="Missing — bankgegevens aanvullen">Missing</a>
                  <?php else: ?>
                    <strong class="seller-readiness dashboard-bank-missing">Missing</strong>
                  <?php endif; ?>
                <?php endif; ?>
              </td>
              <td><div class="seller-row-actions">
                <?php $canManageArtistStatus=$r['seller_type']==='kunstenaar' && seller_can_publish_artist(effective_admin_role());
                $canChangeArtistStatus=$canManageArtistStatus && $artistStatus!==ARTIST_REFUSED;
                $hasLots=(int)$r['lot_count']>0; ?>
                <?php if ($canManageArtistStatus && $artistStatus===ARTIST_REFUSED && !$hasLots): ?>
                  <form method="post">
                    <?=csrf_field()?>
                    <input type="hidden" name="action" value="artist-publication">
                    <input type="hidden" name="seller_id" value="<?=(int)$r['id']?>">
                    <button class="secondary" type="submit" name="artist_status" value="reactivate">Terugzetten op Nieuw</button>
                  </form>
                <?php endif; ?>
                <?php if($canChangeArtistStatus): ?>
                  <form method="post" class="seller-status-form" data-artist-published="<?=$artistStatus===1?1:0?>" action="<?=e(url($screenUrl,array_merge(['status'=>$filterStatus,'readiness'=>$filterReadiness,'q'=>$search,'per_page'=>$perPage],array_intersect_key($_GET,array_flip(['pagina_kunstenaar','pagina_particulier','mine','tile','source'])))))?>">
                    <?=csrf_field()?>
                    <input type="hidden" name="action" value="artist-publication">
                    <input type="hidden" name="seller_id" value="<?=(int)$r['id']?>">
                    <label class="sr-only" for="artist-status-<?=(int)$r['id']?>">Status van <?=e((string)$r['artist_name'])?></label>
                    <select id="artist-status-<?=(int)$r['id']?>" name="artist_status" onchange="this.form.requestSubmit()" aria-label="Publicatiestatus van <?=e((string)$r['artist_name'])?>">
                      <?php if($artistStatus===1 && !$safePortrait): ?>
                        <option value="" selected disabled>Gepubliceerd (portret ontbreekt)</option>
                      <?php endif; ?>
                      <?php if (!$hasLots): ?>
                        <option value="new" <?=$artistStatus===2?'selected':''?>>Nieuw</option>
                      <?php elseif ($artistStatus===2): ?>
                        <option value="" selected disabled>Nieuw</option>
                      <?php endif; ?>
                      <?php if($safePortrait): ?>
                        <option value="published" <?=$artistStatus===1?'selected':''?>>Gepubliceerd</option>
                      <?php endif; ?>
                      <option value="unpublished" <?=$artistStatus===0?'selected':''?>>Niet gepubliceerd</option>
                    </select>
                  </form>
                <?php endif; ?>
                <?php if($canEditSeller): ?><a class="dashboard-edit" href="<?=e(url($editorUrl,['id'=>(int)$r['id']]))?>">✎ Bewerken</a><?php endif; ?>
                <?php if($canChangeArtistStatus && $artistStatus!==1 && !empty($r['submission_hash'])): ?>
                  <?php if ((int)$r['lot_count']>0): ?>
                    <button class="secondary seller-delete" type="button" disabled title="Ontkoppel eerst alle kavels">Weigeren</button>
                  <?php else: ?>
                    <details class="artist-refusal"><summary>Weiger kunstenaar</summary><form method="post">
                      <?php $refusalId=$r['id']; $refusalName=(string)$r['artist_name'];
                      require dirname(__DIR__,2).'/private/artist_refusal_fields.php'; ?>
                    </form></details>
                  <?php endif; ?>
                <?php endif; ?>
                <?php $canDeleteSeller=seller_can_delete_as_owner(effective_admin_role(),(int)$_SESSION['admin_id'],$r) && ($r['seller_type']!=='kunstenaar' || $artistStatus!==1) && (
                  $r['seller_type']==='kunstenaar' && $artistStatus===ARTIST_REFUSED
                    ? seller_can_delete_refused_artist(effective_admin_role(),$r)
                    : empty($r['submission_hash'])
                ); ?>
                <?php if($canDeleteSeller): ?><form method="post" class="seller-delete-form" onsubmit="return window.confirm('<?=e($sellerScreen==='kunstenaar'?'Wil je deze kunstenaar en alle bijbehorende foto’s definitief verwijderen?':'Wil je werkelijk de particulier verwijderen? Dit kan niet ongedaan gemaakt worden.')?>');"><?=csrf_field()?><input type="hidden" name="action" value="delete"><input type="hidden" name="seller_id" value="<?=(int)$r['id']?>"><button class="secondary seller-delete" type="submit" <?=(int)$r['lot_count']>0?'disabled title="Verkoper is gekoppeld aan een kavel"':''?>>Verwijderen</button></form><?php endif; ?>
              </div></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$groupRows): ?><tr><td colspan="<?=$groupType==='kunstenaar'?10:5?>">Geen <?=e(mb_strtolower($groupLabel))?> gevonden. <a href="<?=e(url($screenUrl))?>">Wis filters</a>.</td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
    <nav class="dashboard-pagination" aria-label="Paginering <?=e(mb_strtolower($groupLabel))?>">
      <span><?=($groupTotal ? (($groupPage-1)*$perPage+1) : 0)?>–<?=min($groupTotal,$groupPage*$perPage)?> van <?=$groupTotal?></span>
      <?php if($groupPage>1): ?><a href="<?=e(seller_page_url($groupType,$groupPage-1))?>">← Vorige</a><?php endif; ?>
      <span>Pagina <?=$groupPage?> / <?=$groupPages?></span>
      <?php if($groupPage<$groupPages): ?><a href="<?=e(seller_page_url($groupType,$groupPage+1))?>">Volgende →</a><?php endif; ?>
    </nav>
  </section>
  <?php endforeach; ?>
  <?php if ($sellerScreen==='kunstenaar' && seller_can_publish_artist(effective_admin_role())): ?>
    <p class="seller-mail-link"><a class="secondary" href="<?=e(url('admin/kunstenaarsmails.php'))?>">Kunstenaarsmails</a></p>
  <?php endif; ?>

</div>
<script>
(() => {
  const unpublishConfirmation=<?=json_encode(ARTIST_UNPUBLISH_CONFIRMATION, JSON_HEX_TAG)?>;
  const statusLabels={new:'Nieuw',published:'Gepubliceerd',unpublished:'Niet gepubliceerd'};
  const statusClasses={new:'is-new',published:'is-published',unpublished:'is-unpublished'};
  const bindStatusForms = () => document.querySelectorAll('form.seller-status-form').forEach(form => {
    const select=form.querySelector('select[name="artist_status"]');
    if (!select) return;
    select.dataset.savedValue=select.value;
    const notice=document.createElement('span');
    notice.className='sr-only';
    notice.setAttribute('role','status');
    notice.setAttribute('aria-live','polite');
    form.appendChild(notice);
    form.addEventListener('submit',async event => {
      event.preventDefault();
      if (select.disabled || select.value===select.dataset.savedValue) return;
      const previous=select.dataset.savedValue;
      if (form.dataset.artistPublished==='1' && select.value!=='published' && !window.confirm(unpublishConfirmation)) {
        select.value=previous;
        return;
      }
      const payload=new FormData(form);
      select.disabled=true;
      notice.textContent='Publicatiestatus opslaan…';
      try {
        const response=await fetch(form.getAttribute('action'),{
          method:'POST',
          body:payload,
          headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'},
          credentials:'same-origin'
        });
        const contentType=response.headers.get('content-type') || '';
        if (response.redirected || !contentType.toLowerCase().includes('application/json')) {
          throw new Error('De server gaf geen geldig antwoord. Controleer of je nog bent aangemeld in de lokale administratie en vernieuw de pagina.');
        }
        const data=await response.json();
        if (!response.ok || !data.ok || data.status!==select.value) {
          throw new Error(data.error || 'Status kon niet worden opgeslagen.');
        }
        select.dataset.savedValue=select.value;
        form.dataset.artistPublished=data.status==='published'?'1':'0';
        const row=form.closest('tr');
        const badge=row?.querySelector('.seller-publication-status');
        if (badge) {
          badge.textContent=statusLabels[data.status];
          badge.classList.remove('is-new','is-published','is-unpublished');
          badge.classList.add(statusClasses[data.status]);
        }
        notice.textContent='Publicatiestatus opgeslagen.';
        document.dispatchEvent(new Event('dashboard:refresh'));
      } catch (error) {
        select.value=previous;
        notice.textContent='Opslaan mislukt.';
        window.alert(error instanceof Error ? error.message : 'Status kon niet worden opgeslagen.');
      } finally {
        select.disabled=false;
      }
    });
  });
  bindStatusForms();
  document.addEventListener('dashboard:filtered', bindStatusForms);
})();
</script>
<script src="<?=e(url('admin/dashboard-filters.js'))?>" defer></script>
<?php admin_bottom(); ?>
