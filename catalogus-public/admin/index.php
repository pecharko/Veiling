<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/bootstrap.php';
require_once dirname(__DIR__, 2) . '/private/public_catalog_order.php';
require_auth();
require_once dirname(__DIR__, 2) . '/private/lot_permissions.php';
require_once dirname(__DIR__, 2) . '/private/catalog_mutex.php';
require_once dirname(__DIR__, 2) . '/private/lot_audit.php';
require_once dirname(__DIR__, 2) . '/private/lot_sellers.php';
require_once dirname(__DIR__, 2) . '/private/admin_names.php';
$pdo = db();
$s = settings();
// Status updates use the same server-side permissions and publication constraints
// as the lot editor. Never trust the status currently shown in the browser.
if (is_post()) {
  check_csrf();
  $isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest';
  $reply = static function (int $code, bool $ok, string $message, ?string $status = null) use ($isAjax): void {
    if ($isAjax) {
      http_response_code($code);
      header('Content-Type: application/json; charset=utf-8');
      header('Cache-Control: no-store, private');
      header('X-Content-Type-Options: nosniff');
      echo json_encode(['ok' => $ok, 'status' => $status, 'error' => $ok ? null : $message], JSON_UNESCAPED_UNICODE);
      exit;
    }
    if (!$ok) {
      http_response_code($code);
      exit(e($message));
    }
    flash($message);
    $params = array_intersect_key($_GET, array_flip(['q','category','status','sale_location','photos','bank_details','mine','per_page','pagina']));
    header('Location: '.url('admin/index.php', $params).'#dashboard-lot-'.(int)($_POST['lot_id'] ?? 0), true, 303);
    exit;
  };
  if (($_POST['action'] ?? '') !== 'lot-status') $reply(400, false, 'Ongeldige actie.');
  if (!lot_can_change_publication(effective_admin_role())) $reply(403, false, 'Geen rechten om de kavelstatus te wijzigen.');
  $lotId = filter_var($_POST['lot_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
  $newStatus = (string)($_POST['status'] ?? '');
  if ($lotId === false || $lotId === null || !in_array($newStatus, ['draft','published','sold','canceled'], true)) {
    $reply(422, false, 'Kies een geldige kavelstatus.');
  }
  catalog_lock_for_request($pdo);
  try {
    $pdo->beginTransaction();
    $currentStmt = $pdo->prepare('SELECT * FROM lots WHERE id=? FOR UPDATE');
    $currentStmt->execute([(int)$lotId]);
    $current = $currentStmt->fetch(PDO::FETCH_ASSOC);
    if (!$current) {
      $pdo->rollBack();
      $reply(404, false, 'Kavel niet gevonden.');
    }
    $location = (string)$current['sale_location'];
    if ($location === 'markt' && (($newStatus === 'sold') !== lot_is_sold_market($current))) {
      $pdo->rollBack();
      $reply(422, false, 'Registreer of draai een marktverkoop terug via Marktplaats.');
    }
    if ($newStatus === 'canceled' && $location === 'veiling') {
      $pdo->rollBack();
      $reply(422, false, 'Zet dit kavel eerst afzonderlijk over naar Markt voordat je het kunt annuleren.');
    }
    if (lot_publication_conflict($newStatus, $location, (bool)$current['auction_only'])) {
      $pdo->rollBack();
      $reply(422, false, 'Uitsluitend veiling: publicatie op Markt is niet toegestaan.');
    }
    if ((string)$current['status'] !== $newStatus) {
      $update = $pdo->prepare('UPDATE lots SET status=? WHERE id=?');
      $update->execute([$newStatus, (int)$lotId]);
      if (isset($current['market_position']) && $newStatus !== 'published') {
        $pdo->prepare('UPDATE lots SET market_position=NULL WHERE id=?')->execute([(int)$lotId]);
      }
      if ($newStatus === 'published') public_catalog_record_lot_publication($pdo, (int)$lotId);
      if (public_order_lot_is_visible($newStatus) && !public_order_lot_is_visible((string)$current['status'])) {
        public_catalog_prepend($pdo, false, (int)$lotId);
      }
      lot_audit_touch($pdo, (int)$lotId, (int)$_SESSION['admin_id']);
    }
    $pdo->commit();
    $reply(200, true, 'Kavelstatus opgeslagen.', $newStatus);
  } catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[Kavelstatus overzicht] Opslaan mislukt.');
    $reply(500, false, 'Kavelstatus kon niet worden opgeslagen.');
  }
}

$buddyScope=($_GET['buddy']??'')==='mine' ? 'mine' : '';
$mine = $buddyScope==='' && ($_GET['mine'] ?? '') === '1';
$canFilterMissingBuddy=buddy_can_assign(effective_admin_role());
$missingBuddyFilter=$canFilterMissingBuddy
  && (($_GET['buddy_missing']??'')==='1' || ($_GET['buddy']??'')==='missing');
$buddyExpression=lot_buddy_expression();
[$scopeCondition,$scopeArgs]=match (true) {
  $buddyScope==='mine' => [$buddyExpression.'=?',[(int)$_SESSION['admin_id']]],
  $mine => ['l.created_by_admin_id=?',[(int)$_SESSION['admin_id']]],
  default => ['',[]],
};
$scopeLabel=$buddyScope==='mine' ? 'Mijn buddy-items' : ($mine ? 'Mijn kavels' : 'Alle kavels');
$bankDetailsMissing = "l.seller_percentage > 0 AND NOT EXISTS (
  SELECT 1 FROM lot_sellers bank_seller WHERE bank_seller.id=l.seller_id
    AND TRIM(bank_seller.bank_account_name)<>'' AND TRIM(bank_seller.bank_account_iban)<>''
)";
$notCanceled = "l.status <> 'canceled'";
// The scope switch applies to every dashboard statistic and the results table.
$scopeCount = static function (string $condition) use ($pdo, $scopeCondition, $scopeArgs, $notCanceled): int {
  $sql = 'SELECT COUNT(*) FROM lots l WHERE '.$notCanceled.' AND ('.$condition.')';
  if ($scopeCondition!=='') $sql .= ' AND '.$scopeCondition;
  $statement = $pdo->prepare($sql);
  $statement->execute($scopeArgs);
  return (int)$statement->fetchColumn();
};
$statusLabels = ['published'=>'Gepubliceerd','draft'=>'Nieuw','sold'=>'Verkocht','canceled'=>'Geannuleerd'];
$statusQuery = $pdo->prepare('SELECT status, COUNT(*) FROM lots l'.($scopeCondition!=='' ? ' WHERE '.$scopeCondition : '').' GROUP BY status');
$statusQuery->execute($scopeArgs);
$statusCounts = $statusQuery->fetchAll(PDO::FETCH_KEY_PAIR);
$total = array_sum($statusCounts) - ($statusCounts['canceled']??0);
$inAuction = $scopeCount("l.sale_location='veiling'");
$inMarket = $scopeCount("l.sale_location='markt'");
$withoutPhoto = $scopeCount('NOT EXISTS (SELECT 1 FROM lot_images li WHERE li.lot_id=l.id)');
$withoutBankDetails = $scopeCount($bankDetailsMissing);
$q = mb_substr(trim((string)($_GET['q'] ?? '')),0,100);
$category = mb_substr(trim((string)($_GET['category'] ?? '')),0,100);
if ($category!=='') {
  $categoryQuery=$pdo->prepare('SELECT 1 FROM lots l WHERE category=?'.($scopeCondition!==''?' AND '.$scopeCondition:'').' LIMIT 1');
  $categoryQuery->execute([$category,...$scopeArgs]);
  if (!$categoryQuery->fetchColumn()) $category='';
}
$status = in_array($_GET['status'] ?? '', ['draft','published','sold','canceled'], true) ? (string)$_GET['status'] : '';
$saleLocation = in_array($_GET['sale_location'] ?? '', ['markt','veiling'], true) ? (string)$_GET['sale_location'] : '';
$photoFilter = ($_GET['photos'] ?? '') === 'none' ? 'none' : '';
$missingBankFilter = ($_GET['bank_details'] ?? '') === 'missing';
$page = max(1,min(1000,(int)($_GET['pagina'] ?? 1)));
$perPage = in_array((int)($_GET['per_page'] ?? 20),[20,50,100],true) ? (int)($_GET['per_page'] ?? 20) : 20;
$filters = [];
if ($q!=='') $filters['search']=['(CAST(lot_number AS CHAR) LIKE ? OR title LIKE ? OR category LIKE ?)', array_fill(0,3,'%'.$q.'%')];
if ($category!=='') $filters['category']=['category=?',[$category]];
$filters['status']=$status!=='' ? ['l.status=?',[$status]] : [$notCanceled,[]];
if ($saleLocation!=='') $filters['sale_location']=['sale_location=?',[$saleLocation]];
if ($photoFilter==='none') $filters['photos']=['NOT EXISTS (SELECT 1 FROM lot_images li WHERE li.lot_id=l.id)',[]];
if ($missingBankFilter) $filters['bank']=[$bankDetailsMissing,[]];
if ($missingBuddyFilter) $filters['buddy_missing']=[$buddyExpression.' IS NULL',[]];
if ($scopeCondition!=='') $filters['scope']=[$scopeCondition,$scopeArgs];
$filterQuery = static fn(array $criteria): array => [
  $criteria ? ' WHERE '.implode(' AND ',array_column($criteria,0)) : '',
  array_merge(...array_column($criteria,1)),
];
// Respect the other filters so only available alternatives appear in each list.
$facetValues = static function (string $column) use ($pdo,$filters,$filterQuery): array {
  $otherFilters=$filters;
  unset($otherFilters[$column]);
  [$where,$parameters]=$filterQuery($otherFilters);
  $where.=($where===''?' WHERE ':' AND ')."$column IS NOT NULL AND $column<>''";
  $query=$pdo->prepare("SELECT DISTINCT $column FROM lots l".$where." ORDER BY $column");
  $query->execute($parameters);
  return $query->fetchAll(PDO::FETCH_COLUMN);
};
$categories=$facetValues('category');
$saleLocationLabels=['markt'=>'Markt','veiling'=>'Veiling'];
$dashboardFacets=[
  'category'=>['Categorie','Alle categorieën',array_combine($categories,$categories),$category,$category],
  'sale_location'=>['Verkoopplaats','Alle verkoopplaatsen',array_intersect_key($saleLocationLabels,array_flip($facetValues('sale_location'))),$saleLocation,$saleLocationLabels[$saleLocation]??''],
];
[$w,$p]=$filterQuery($filters);
$count=$pdo->prepare('SELECT COUNT(*) FROM lots l '.$w);$count->execute($p);
$filtered=(int)$count->fetchColumn();
$pages=max(1,(int)ceil($filtered/$perPage));$page=min($page,$pages);
$st=$pdo->prepare('SELECT l.*, '.$buddyExpression.' AS effective_buddy_id, buddy.name AS buddy_name, buddy.is_active AS buddy_active, seller.buddy_admin_id AS seller_buddy_id, seller.name AS seller_name, seller.seller_type, seller.artist_published, seller.created_by_admin_id AS seller_creator_id, ('.$bankDetailsMissing.') AS seller_bank_details_missing, (SELECT COUNT(*) FROM lot_images li WHERE li.lot_id=l.id) AS photo_count, (SELECT li.path FROM lot_images li WHERE li.lot_id=l.id ORDER BY li.sort_order, li.id LIMIT 1) AS cover FROM lots l LEFT JOIN lot_sellers seller ON seller.id=l.seller_id LEFT JOIN admins buddy ON buddy.id=('.$buddyExpression.') '.$w.' ORDER BY l.lot_number LIMIT ? OFFSET ?');
$i=1;foreach($p as $val)$st->bindValue($i++,$val);
$st->bindValue($i++,$perPage,PDO::PARAM_INT);$st->bindValue($i,($page-1)*$perPage,PDO::PARAM_INT);$st->execute();$rows=$st->fetchAll();
/** Profielgereedheid, onafhankelijk van de feitelijke publicatiestatus. */
function lot_publication_readiness(array $lot): string {
  $hasPhoto = (int)($lot['photo_count'] ?? 0) > 0;
  $hasDescription = trim((string)($lot['description'] ?? '')) !== '';
  if (!$hasPhoto && !$hasDescription) return 'empty';
  if (!$hasPhoto || !$hasDescription) return 'partial';
  if (trim((string)($lot['details'] ?? '')) !== '' && trim((string)($lot['subtitle'] ?? '')) !== '') return 'complete';
  return 'basic';
}
function dashboard_stat_url(array $filters, bool $mine, string $buddyScope): string {
  if ($mine) $filters['mine']='1';
  if ($buddyScope!=='') $filters['buddy']=$buddyScope;
  return url('admin/index.php', $filters);
}
function dashboard_page_url(int $page): string { $p=$_GET;$p['pagina']=$page;return url('admin/index.php',$p); }
$allParams = array_intersect_key($_GET, array_flip(['q','category','status','sale_location','photos','bank_details','per_page']));
if ($missingBuddyFilter) $allParams['buddy_missing']='1';
$ownParams = $allParams;
$ownParams['mine']='1';
$activeTile = match (true) {
  $status === 'canceled' => 'canceled',
  $missingBuddyFilter => 'buddy_missing',
  $missingBankFilter => 'bank_missing',
  $photoFilter === 'none' => 'no_photo',
  $status !== '' => $status,
  $saleLocation !== '' => $saleLocation,
  default => 'total',
};
admin_top('Kaveloverzicht');
?>
<div class="dashboard-modern">
  <div class="dashboard-scope" data-dashboard-filter-part="scope" aria-label="Hoofdfilter voor het volledige kaveloverzicht">
    <div class="dashboard-scope-heading"><strong>Filter het volledige overzicht</strong></div>
    <div class="dashboard-scope-options" role="group" aria-label="Welke kavels tonen?">
      <a class="dashboard-stat dashboard-scope-option <?=($mine||$buddyScope!=='')?'':'is-selected'?>" href="<?=e(url('admin/index.php',$allParams))?>" <?=($mine||$buddyScope!=='')?'':'aria-current="page"'?>><span class="dashboard-icon" aria-hidden="true">◇</span><span><strong>Alle kavels</strong><small>Van alle medewerkers</small></span><span class="dashboard-scope-check" aria-hidden="true"><?=($mine||$buddyScope!=='')?'':'✓'?></span></a>
      <a class="dashboard-stat dashboard-scope-option <?=$buddyScope==='mine'?'is-selected':''?>" href="<?=e(url('admin/index.php',['buddy'=>'mine']+array_diff_key($allParams,['buddy_missing'=>true])))?>" <?=$buddyScope==='mine'?'aria-current="page"':''?>><span class="dashboard-icon" aria-hidden="true">◎</span><span><strong>Mijn buddy-items</strong><small>Toegewezen aan mij</small></span><span class="dashboard-scope-check" aria-hidden="true"><?=$buddyScope==='mine'?'✓':''?></span></a>
      <a class="dashboard-stat dashboard-scope-option <?=$mine?'is-selected':''?>" href="<?=e(url('admin/index.php',$ownParams))?>" <?=$mine?'aria-current="page"':''?>><span class="dashboard-icon" aria-hidden="true">◉</span><span><strong>Aangemaakt door mij</strong></span><span class="dashboard-scope-check" aria-hidden="true"><?=$mine?'✓':''?></span></a>
    </div>
  </div>
  <div class="dashboard-stats dashboard-lot-stats" data-dashboard-filter-part="stats" aria-label="Catalogusstatistieken">
    <?php
    $tiles = [
      'total'=>['Totaal','◇',$total,[], $mine?'Al mijn kavels tonen':'Alle kavels tonen'],
      'no_photo'=>['Kavels zonder foto','!',$withoutPhoto,['photos'=>'none'],'Kavels zonder foto tonen'],
      'bank_missing'=>['Bankgegevens missing','!',$withoutBankDetails,['bank_details'=>'missing'],'Kavels met ontbrekende bankgegevens tonen'],
      'buddy_missing'=>['Zonder buddy','!',$canFilterMissingBuddy ? $scopeCount($buddyExpression.' IS NULL') : 0,['buddy_missing'=>'1'],'Kavels zonder buddy tonen'],
      'draft'=>[$statusLabels['draft'],'✦',$statusCounts['draft']??0,['status'=>'draft'],'Nieuwe kavels tonen'],
      'published'=>[$statusLabels['published'],'◉',$statusCounts['published']??0,['status'=>'published'],'Gepubliceerde kavels tonen'],
      'veiling'=>['Kavels in Veiling','▧',$inAuction,['sale_location'=>'veiling'],'Kavels in Veiling tonen'],
      'markt'=>['Kavels in Markt','◎',$inMarket,['sale_location'=>'markt'],'Kavels in Markt tonen'],
      'sold'=>[$statusLabels['sold'],'✓',$statusCounts['sold']??0,['status'=>'sold'],'Verkochte kavels tonen'],
      'canceled'=>[$statusLabels['canceled'],'×',$statusCounts['canceled']??0,['status'=>'canceled'],'Geannuleerde kavels tonen'],
    ];
    foreach ($tiles as $tileKey=>[$label,$icon,$tileCount,$params,$accessibleLabel]):
      if ($tileKey==='buddy_missing' && (!$canFilterMissingBuddy || $buddyScope==='mine')) continue;
      if ((int)$tileCount===0) continue;
    ?>
      <a class="dashboard-stat<?=in_array($tileKey,['no_photo','bank_missing','buddy_missing','canceled'],true)?' is-warning':''?><?=$tileKey==='buddy_missing'?' is-buddy-warning':''?>" href="<?=e(dashboard_stat_url($params, $mine, $buddyScope))?>" aria-label="<?=e($accessibleLabel)?>" <?=$activeTile===$tileKey?'aria-current="page"':''?>>
        <span class="dashboard-icon" aria-hidden="true"><?=e($icon)?></span>
        <div><small><?=e($tileKey==='bank_missing'?$label:mb_strtoupper($label))?></small><div>
          <strong><?=(int)$tileCount?></strong>
          <?=$tileCount==1?'kavel':'kavels'?><?=$tileKey==='published'?' zichtbaar':''?>
        </div></div>
      </a>
    <?php endforeach; ?>
  </div>
  <section class="dashboard-panel" aria-labelledby="dashboard-lots-title">
    <div class="dashboard-panel-heading"><div><h2 id="dashboard-lots-title"><?=$status==='canceled'?'Geannuleerde kavels':($missingBuddyFilter?'Kavels zonder buddy':$scopeLabel)?></h2><p data-dashboard-filter-part="count"><span data-dashboard-result-count><?=e((string)$filtered)?> resultaten</span>. Ongepubliceerde kavels blijven onzichtbaar voor bezoekers.</p></div><div class="dashboard-lot-actions"><?php if (lot_can_create(effective_admin_role())): ?><a class="primary" href="<?=e(url('admin/kavel.php'))?>">+ Nieuw kavel</a><?php endif; ?></div></div>
    <form class="dashboard-filters" method="get" role="search" data-dashboard-filters>
      <label class="dashboard-search"><span class="sr-only">Zoek kavel of titel</span><input type="search" name="q" placeholder="Zoek kavel of titel…" value="<?=e($q)?>"></label>
      <?php require dirname(__DIR__,2).'/private/dashboard_filter_fields.php'; ?>
      <?php if ($status!==''): ?><input type="hidden" name="status" value="<?=e($status)?>"><?php endif; ?>
      <label><span class="sr-only">Aantal kavels per pagina</span><select name="per_page" aria-label="Kavels per pagina"><?php foreach([20,50,100] as $limit): ?><option value="<?=$limit?>" <?=$perPage===$limit?'selected':''?>><?=$limit?> per pagina</option><?php endforeach; ?></select></label>
      <?php if ($photoFilter==='none'): ?><input type="hidden" name="photos" value="none"><?php endif; ?>
      <?php if ($missingBankFilter): ?><input type="hidden" name="bank_details" value="missing"><?php endif; ?>
      <?php if ($missingBuddyFilter): ?><input type="hidden" name="buddy_missing" value="1"><?php endif; ?>
      <?php if ($mine): ?><input type="hidden" name="mine" value="1"><?php endif; ?>
      <?php if ($buddyScope!==''): ?><input type="hidden" name="buddy" value="<?=e($buddyScope)?>"><?php endif; ?>
      <noscript><button class="primary" type="submit">Zoeken</button></noscript>
    </form>
    <p class="sr-only" role="status" data-dashboard-filter-status></p>
    <div class="dashboard-table-scroll" data-dashboard-filter-part="list"><table class="dashboard-table"><thead><tr><th scope="col">Nr.</th><th scope="col">Foto</th><th scope="col">Titel</th><th scope="col">Buddy</th><th scope="col">Categorie</th><th scope="col">Verkoper</th><th scope="col">Verkoopplaats</th><th scope="col">Publicatie</th><th scope="col">Klaar om te publiceren</th><th scope="col">Bank</th><th scope="col">Acties</th></tr></thead><tbody>
    <?php foreach($rows as $row): ?><tr id="dashboard-lot-<?=(int)$row['id']?>">
      <td><strong><?=e(str_pad((string)$row['lot_number'],3,'0',STR_PAD_LEFT))?></strong></td>
      <td class="dashboard-cover-cell"><?php if(!empty($row['cover'])): ?><img class="dashboard-cover" src="<?=e(url($row['cover']))?>" alt="" loading="lazy" width="52" height="52"><?php else: ?><span class="dashboard-cover-empty" aria-label="Geen foto">▧</span><?php endif; ?></td>
      <td class="dashboard-title"><a href="<?=e(url('admin/kavel.php',['id'=>(int)$row['id']]))?>"><?=e($row['title'])?></a></td>
      <td>
        <?php if ($row['effective_buddy_id']===null): ?>
          <span class="seller-readiness dashboard-bank-missing">Zonder buddy</span>
        <?php else: ?>
          <?=e(admin_name_label($row['buddy_name']))?>
          <?php if (!(int)$row['buddy_active']): ?><small>Gedeactiveerd</small><?php endif; ?>
        <?php endif; ?>
      </td>
      <td><span class="dashboard-category"><?=e($row['category'])?></span></td>
      <td class="dashboard-seller"><?=($row['seller_name'] ?? '') !== '' ? e((string)$row['seller_name']) : '—'?></td>
      <td><?=e($row['sale_location'] === 'veiling' ? 'Veiling' : 'Markt')?></td>
      <td><span class="dashboard-badge dashboard-lot-publication <?=e(['draft'=>'is-new','published'=>'is-published','sold'=>'is-sold','canceled'=>'is-canceled'][$row['status']] ?? 'is-new')?>"><?=e($statusLabels[$row['status']] ?? 'Onbekend')?></span></td>
      <?php
        $readiness=lot_publication_readiness($row);
        $readinessLabels=['empty'=>'Foto en beschrijving ontbreken','partial'=>'Foto of beschrijving ontbreekt','basic'=>'Basis compleet','complete'=>'Kavel compleet'];
        $readinessTips=[
          'empty'=>'Er is geen foto en geen beschrijving',
          'partial'=>'Er ontbreekt nog een foto of beschrijving',
          'basic'=>'Foto en beschrijving aanwezig; vul ook ondertitel en Details, afmetingen en staat in',
          'complete'=>'Foto, beschrijving, ondertitel en Details, afmetingen en staat zijn aanwezig'
        ];
      ?>
      <td><span class="seller-readiness lot-readiness is-<?=e($readiness)?>" title="<?=e($readinessTips[$readiness])?>"><?=e($readinessLabels[$readiness])?></span></td>
      <td>
        <?php if ((int)$row['seller_bank_details_missing']): ?>
          <?php
            $canEditBankSeller=$row['seller_type']!==null && seller_can_edit(effective_admin_role(),(int)$_SESSION['admin_id'],[
              'seller_type'=>$row['seller_type'],
              'artist_published'=>$row['artist_published'],
              'created_by_admin_id'=>$row['seller_creator_id'],
              'buddy_admin_id'=>$row['seller_buddy_id'],
            ]);
          ?>
          <?php if ($canEditBankSeller): ?>
            <?php $bankEditor=$row['seller_type']==='kunstenaar'?'admin/kunstenaar-bewerken.php':'admin/verkoper.php'; ?>
            <a class="seller-readiness dashboard-bank-missing" href="<?=e(url($bankEditor,['id'=>(int)$row['seller_id']]))?>#verkoper-bankgegevens" aria-label="Missing — bankgegevens aanvullen">Missing</a>
          <?php else: ?>
            <strong class="seller-readiness dashboard-bank-missing">Missing</strong>
          <?php endif; ?>
        <?php endif; ?>
      </td>
      <td><div class="seller-row-actions dashboard-lot-row-actions">
        <?php if (lot_can_change_publication(effective_admin_role()) && !lot_is_sold_market($row)): ?>
          <form class="dashboard-lot-status-form" method="post" action="<?=e(url('admin/index.php',array_intersect_key($_GET,array_flip(['q','category','status','sale_location','photos','bank_details','mine','per_page','pagina']))))?>">
            <?=csrf_field()?>
            <input type="hidden" name="action" value="lot-status">
            <input type="hidden" name="lot_id" value="<?=(int)$row['id']?>">
            <label class="sr-only" for="lot-status-<?=(int)$row['id']?>">Status van <?=e((string)$row['title'])?></label>
            <select id="lot-status-<?=(int)$row['id']?>" name="status" aria-label="Publicatiestatus van <?=e((string)$row['title'])?>">
              <?php foreach (($row['sale_location']==='markt' ? ['draft','published','canceled'] : ['draft','published','sold','canceled']) as $statusKey): ?>
                <option value="<?=e($statusKey)?>" <?=$row['status']===$statusKey?'selected':''?>><?=e($statusLabels[$statusKey])?></option>
              <?php endforeach; ?>
            </select>
            <noscript><button class="secondary" type="submit">Opslaan</button></noscript>
          </form>
        <?php endif; ?>
        <?php if (lot_can_edit(effective_admin_role(), (int)$_SESSION['admin_id'], $row)): ?><a class="dashboard-edit" href="<?=e(url('admin/kavel.php',['id'=>(int)$row['id']]))?>">✎ Bewerken</a><?php endif; ?>
      </div></td>
    </tr><?php endforeach; ?>
    <?php if(!$rows): ?><tr><td colspan="11">Geen kavels gevonden. <a href="<?=e(url('admin/index.php'))?>">Wis filters</a>.</td></tr><?php endif; ?>
    </tbody></table></div>
    <nav class="dashboard-pagination" data-dashboard-filter-part="pagination" aria-label="Paginering kavels"><span><?=($filtered ? (($page-1)*$perPage+1) : 0)?>–<?=min($filtered,$page*$perPage)?> van <?=$filtered?> kavels</span><?php if($page>1): ?><a href="<?=e(dashboard_page_url($page-1))?>">← Vorige</a><?php endif; ?><span>Pagina <?=$page?> / <?=$pages?></span><?php if($page<$pages): ?><a href="<?=e(dashboard_page_url($page+1))?>">Volgende →</a><?php endif; ?></nav>
  </section>
</div>
<script>
(() => {
  const bindStatusForms = () => document.querySelectorAll('form.dashboard-lot-status-form').forEach(form => {
    const select = form.querySelector('select[name="status"]');
    if (!select) return;
    select.dataset.savedValue = select.value;
    const notice = document.createElement('span');
    notice.className = 'sr-only';
    notice.setAttribute('role', 'status');
    notice.setAttribute('aria-live', 'polite');
    form.appendChild(notice);
    form.addEventListener('change', event => {
      if (event.target === select) form.requestSubmit();
    });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (select.disabled || select.value === select.dataset.savedValue) return;
      const previous = select.dataset.savedValue;
      const requested = select.value;
      const payload = new FormData(form);
      select.disabled = true;
      notice.textContent = 'Kavelstatus opslaan…';
      try {
        const response = await fetch(form.getAttribute('action'), {
          method: 'POST',
          body: payload,
          headers: {'X-Requested-With':'XMLHttpRequest','Accept':'application/json'},
          credentials: 'same-origin'
        });
        const contentType = response.headers.get('content-type') || '';
        if (response.redirected || !contentType.toLowerCase().includes('application/json')) {
          throw new Error('De server gaf geen geldig antwoord. Controleer of je nog aangemeld bent.');
        }
        const data = await response.json();
        if (!response.ok || !data.ok || data.status !== requested) {
          throw new Error(data.error || 'Kavelstatus kon niet worden opgeslagen.');
        }
        select.dataset.savedValue = requested;
        const badge = form.closest('tr')?.querySelector('.dashboard-lot-publication');
        if (badge) {
          const styles = {draft:'is-new',published:'is-published',sold:'is-sold',canceled:'is-canceled'};
          badge.textContent = select.selectedOptions[0].textContent;
          badge.classList.remove('is-new','is-published','is-sold','is-canceled');
          badge.classList.add(styles[requested]);
        }
        notice.textContent = 'Kavelstatus opgeslagen.';
        document.dispatchEvent(new Event('dashboard:refresh'));
      } catch (error) {
        select.value = previous;
        notice.textContent = 'Opslaan mislukt.';
        window.alert(error instanceof Error ? error.message : 'Kavelstatus kon niet worden opgeslagen.');
      } finally {
        select.disabled = false;
      }
    });
  });
  bindStatusForms();
  document.addEventListener('dashboard:filtered', bindStatusForms);
})();
</script>
<script src="<?=e(url('admin/dashboard-filters.js'))?>" defer></script>
<?php admin_bottom(); ?>
