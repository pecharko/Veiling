<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/private/bootstrap.php';
require_once dirname(__DIR__,2).'/private/marketplace.php';
require_once dirname(__DIR__,2).'/private/catalog_mutex.php';
require_auth();
header('Cache-Control: no-store, private');

$pdo = db();
$actor = (int)$_SESSION['admin_id'];
$manage = can_edit_auction();
$salesEnabled = marketplace_sales_enabled($pdo);
if ($salesEnabled === null) {
    http_response_code(503);
    exit('Marktplaats is tijdelijk niet beschikbaar.');
}

$query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$number = preg_match('/^[0-9]{1,6}$/D',$query) && (int)$query > 0 ? (int)$query : null;
$saleFilter = match ($_GET['sold'] ?? '') {
    '1'=>'1',
    'only'=>'only',
    default=>'',
};
$missingPrice = ($_GET['prijs'] ?? '') === 'zonder';
$allLots = $saleFilter === '1' && !$missingPrice;
$params = array_filter(['q'=>$query,'sold'=>$saleFilter,'prijs'=>$missingPrice ? 'zonder' : ''],static fn(string $value): bool => $value !== '');
$perPage = filter_var($_GET['per_page'] ?? null,FILTER_VALIDATE_INT);
$perPage = in_array($perPage,[20,50,100],true) ? $perPage : 20;
$page = max(1,(int)filter_var($_GET['pagina'] ?? null,FILTER_VALIDATE_INT));
if ($perPage !== 20) $params['per_page'] = $perPage;
if ($page !== 1) $params['pagina'] = $page;
$error = '';
$confirmEarlySale = false;
$unfilteredOrder = $allLots && $query === '';

if (is_post()) {
    check_csrf();
    catalog_lock_for_request($pdo);
    $manage = can_edit_auction();
    $salesEnabled = marketplace_sales_enabled($pdo);
    $action = $_POST['action'] ?? '';
    if ($action !== 'sale' && !$manage) {
        http_response_code(403);
        exit('Je hebt geen rechten voor deze actie.');
    }
    try {
        $pdo->beginTransaction();
        if ($action === 'sales-toggle') {
            $enabled = $_POST['enabled'] ?? '';
            if (!in_array($enabled,['0','1'],true)) throw new InvalidArgumentException('Kies een geldige verkoopstand.');
            $confirmEarlySale = $enabled === '1' && $salesEnabled === false
                && marketplace_requires_open_confirmation() && ($_POST['confirm_early_sale'] ?? '') !== '1';
            if (!$confirmEarlySale) {
                $pdo->prepare('UPDATE marketplace_access SET enabled=? WHERE id=1')->execute([(int)$enabled]);
                $message = $enabled === '1' ? 'Verkoop gestart.' : 'Verkoop gestopt.';
            }
        } elseif ($action === 'reorder') {
            if (!$unfilteredOrder) throw new InvalidArgumentException('Kies Alle kavels en wis de zoekterm om de marktvolgorde te wijzigen.');
            $id = filter_var($_POST['lot_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $position = filter_var($_POST['position'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id || !$position) throw new InvalidArgumentException('Kies een kavel en een geldige marktpositie.');
            marketplace_move($pdo,$id,$position,$_POST['order_version'] ?? null,$actor);
            $message = 'Marktvolgorde opgeslagen.';
        } elseif ($action === 'market-price') {
            $id = filter_var($_POST['lot_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $marketPrice = $_POST['market_price'] ?? null;
            if (!$id || !is_string($marketPrice) || ($marketPrice !== '' && !lot_whole_euro_valid($marketPrice))) {
                throw new InvalidArgumentException('Vul een marktprijs in hele euro’s in, vanaf € 0, of laat het veld leeg.');
            }
            $stmt = $pdo->prepare("SELECT l.market_price FROM lots l
                WHERE l.id=? AND l.sale_location='markt' AND ".MARKET_AVAILABLE." FOR UPDATE");
            $stmt->execute([$id]);
            $lot = $stmt->fetch();
            if (!$lot || (string)$lot['market_price'] !== ($_POST['previous_market_price'] ?? null)) {
                throw new DomainException('Dit marktkavel of de marktprijs is intussen gewijzigd. Vernieuw de pagina.');
            }
            $marketPrice = $marketPrice === '' ? '' : (string)(int)$marketPrice;
            if (lot_price_input_value($lot['market_price']) !== $marketPrice) {
                $pdo->prepare('UPDATE lots SET market_price=? WHERE id=?')->execute([$marketPrice === '' ? null : $marketPrice,$id]);
                lot_audit_touch($pdo,$id,$actor);
            }
            $message = 'Marktprijs opgeslagen.';
        } elseif (in_array($action,['sale','reversal'],true)) {
            if ($action === 'sale' && $salesEnabled !== true) {
                throw new DomainException('De verkoop is gesloten. Vraag een veilingmeester of administrator om de verkoop te starten.');
            }
            $id = filter_var($_POST['lot_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id) throw new InvalidArgumentException('Kies een geldig kavel.');
            marketplace_record($pdo,$id,$action,$_POST['price'] ?? null,$_POST['version'] ?? null,$actor);
            $message = match ($action) {
                'sale'=>'Verkoop geregistreerd.',
                'reversal'=>'Verkoop teruggedraaid. Het kavel is weer beschikbaar.',
            };
        } else {
            throw new InvalidArgumentException('Ongeldige actie.');
        }
        $pdo->commit();
        if (!$confirmEarlySale) {
            flash($message);
            redirect('admin/marktplaats.php',$params);
        }
    } catch (DomainException|InvalidArgumentException $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code($exception instanceof DomainException ? 409 : 422);
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[Marktplaats] Opslaan mislukt.');
        http_response_code(500);
        $error = 'De wijziging kon niet worden opgeslagen. Vernieuw de pagina en controleer de status.';
    }
}

$canReorder = $manage && $unfilteredOrder;
$availableCondition = MARKET_AVAILABLE;
$soldCondition = MARKET_SOLD;
$visibleCondition = MARKET_LISTED;
$missingPriceCondition = "$visibleCondition AND l.market_price IS NULL";
$marketWhere = "FROM lots l WHERE l.sale_location='markt'";
$counts = $pdo->query("SELECT COUNT(CASE WHEN $availableCondition THEN 1 END) AS available,
    COUNT(CASE WHEN $soldCondition THEN 1 END) AS sold,
    COUNT(CASE WHEN $missingPriceCondition THEN 1 END) AS without_price
    $marketWhere AND l.status IN ('published','sold')")->fetch();
$lots = [];
$history = [];
$total = 0;
$pages = 1;
$order = marketplace_order($pdo);
$positions = array_flip(array_keys($order));
$orderVersion = $canReorder ? marketplace_order_version($order) : '';
$listOrder = MARKET_ORDER;
if ($query === '' || $number !== null) {
    $status = match (true) {
        $missingPrice=>$missingPriceCondition,
        $saleFilter==='1'=>$visibleCondition,
        $saleFilter==='only'=>$soldCondition,
        default=>$availableCondition,
    };
    $where = "$marketWhere AND $status".($number !== null ? ' AND l.lot_number=?' : '');
    $values = $number === null ? [] : [$number];
    $stmt = $pdo->prepare('SELECT COUNT(*) '.$where);
    $stmt->execute($values);
    $total = (int)$stmt->fetchColumn();
    $pages = max(1,(int)ceil($total/$perPage));
    $page = min($page,$pages);
    $offset = ($page-1)*$perPage;
    $stmt = $pdo->prepare("SELECT l.id,l.lot_number,l.title,l.market_price,l.status,
        (SELECT path FROM lot_images WHERE lot_id=l.id ORDER BY sort_order,id LIMIT 1) AS cover
        $where ORDER BY $listOrder LIMIT $perPage OFFSET $offset");
    $stmt->execute($values);
    $lots = $stmt->fetchAll();
    if ($lots) {
        $placeholders = implode(',',array_fill(0,count($lots),'?'));
        $stmt = $pdo->prepare("SELECT * FROM marketplace_sale_events WHERE lot_id IN ($placeholders) ORDER BY id DESC");
        $stmt->execute(array_column($lots,'id'));
        foreach ($stmt as $event) $history[$event['lot_id']][] = $event;
    }
}
// The permanent lot number also permits finding history after a lot was removed.
$archived = [];
if ($number !== null) {
    $stmt = $pdo->prepare('SELECT e.* FROM marketplace_sale_events e
        LEFT JOIN lots l ON l.id=e.lot_id WHERE e.lot_number=? AND l.id IS NULL ORDER BY e.id DESC');
    $stmt->execute([$number]);
    $archived = $stmt->fetchAll();
}
$visibleStatuses = array_column($lots,'status');
$showSaleDetails = in_array('sold',$visibleStatuses,true);
$showSaleActions = $salesEnabled && in_array('published',$visibleStatuses,true);
$columnCount = 5+(int)$showSaleDetails+(int)$showSaleActions+(int)$canReorder;
$pageUrl = static fn(int $target): string => url('admin/marktplaats.php',array_replace($params,['pagina'=>$target]));
$actionUrl = $pageUrl($page);
$renderHistory = static function (array $events): void {
    if (!$events) return;
    ?>
    <details><summary>Verkoophistoriek</summary><ul>
    <?php foreach ($events as $event): ?>
        <li><?=e(match ($event['event_type']) {
            'sale'=>'Verkocht voor '.money($event['sale_price']),
            'correction'=>'Prijs gecorrigeerd van '.money($event['previous_price']).' naar '.money($event['sale_price']),
            'reversal'=>'Verkoop teruggedraaid',
        })?> · <?=e($event['actor_name'])?> · <?=e(lot_audit_label($event['occurred_at']))?></li>
    <?php endforeach; ?>
    </ul></details>
    <?php
};

admin_top('Marktplaats organisatie');
?>
<div class="dashboard-modern marketplace-dashboard">
<?php if ($error !== ''): ?><div class="alert error" role="alert"><?=e($error)?></div><?php endif; ?>
<nav class="dashboard-stats dashboard-lot-stats dashboard-two-tiles marketplace-tiles" aria-label="Filter marktkavels">
  <?php foreach ([
      [['sold'=>'1'], 'Alle kavels', '◇', (int)$counts['available']+(int)$counts['sold'], $allLots, false],
      [[], 'Beschikbaar', '◉', (int)$counts['available'], !$missingPrice && $saleFilter==='', false],
      [['prijs'=>'zonder'], 'Kavels zonder marktprijs', '!', (int)$counts['without_price'], $missingPrice, true],
      [['sold'=>'only'], 'Verkocht', '✓', (int)$counts['sold'], !$missingPrice && $saleFilter==='only', true],
  ] as [$tileParams,$label,$icon,$count,$active,$hideWhenEmpty]):
      if ($hideWhenEmpty && $count===0) continue;
      if ($perPage !== 20) $tileParams['per_page'] = $perPage;
  ?>
    <a class="dashboard-stat<?=$icon==='!'?' is-warning':''?><?=$icon==='✓'?' marketplace-sold':''?>" href="<?=e(url('admin/marktplaats.php',$tileParams))?>" <?=$active?'aria-current="page"':''?>>
      <span class="dashboard-icon" aria-hidden="true"><?=e($icon)?></span>
      <div><small><?=e($label)?></small><div><strong><?=$count?></strong> <?=$count===1?'kavel':'kavels'?></div></div>
    </a>
  <?php endforeach; ?>
</nav>
<section class="dashboard-panel" aria-labelledby="marketplace-lots-title">
  <div class="dashboard-panel-heading">
    <div><h2 id="marketplace-lots-title">Marktkavels</h2><p><?=$total?> <?=$total===1?'resultaat':'resultaten'?></p></div>
    <div class="marketplace-sale-controls">
      <span class="dashboard-badge <?=$salesEnabled?'is-published':'is-canceled'?>"><?=$salesEnabled?'Verkoop geopend':'Verkoop gesloten'?></span>
      <?php if ($manage && !$confirmEarlySale): ?>
      <form method="post" action="<?=e($actionUrl)?>">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="sales-toggle">
        <input type="hidden" name="enabled" value="<?=$salesEnabled?'0':'1'?>">
        <button class="secondary" type="submit"><?=$salesEnabled?'Stop verkoop':'Start verkoop'?></button>
      </form>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($confirmEarlySale): ?>
    <div class="alert warning" role="alert">
      <p>Weet je zeker dat je de marktplaats wil openen? De verkoopdagen beginnen pas eind september 2027.</p>
      <form class="seller-row-actions" method="post" action="<?=e($actionUrl)?>">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="sales-toggle">
        <input type="hidden" name="enabled" value="1">
        <input type="hidden" name="confirm_early_sale" value="1">
        <button class="primary" type="submit">Ja, open de marktplaats</button>
        <a class="secondary" href="<?=e($actionUrl)?>">Annuleren</a>
      </form>
    </div>
  <?php endif; ?>
  <form class="dashboard-filters" method="get" role="search" action="<?=e(url('admin/marktplaats.php'))?>">
    <label class="dashboard-search"><span class="sr-only">Zoek op kavelnummer</span>
      <input type="search" name="q" inputmode="numeric" placeholder="Zoek op kavelnummer…" value="<?=e($query)?>">
    </label>
    <?php if ($missingPrice): ?><input type="hidden" name="prijs" value="zonder">
    <?php elseif ($saleFilter !== ''): ?><input type="hidden" name="sold" value="<?=e($saleFilter)?>"><?php endif; ?>
    <label><span class="sr-only">Kavels per pagina</span>
      <select name="per_page">
        <?php foreach ([20,50,100] as $limit): ?><option value="<?=$limit?>" <?=$perPage===$limit?'selected':''?>><?=$limit?> per pagina</option><?php endforeach; ?>
      </select>
    </label>
    <button class="primary" type="submit">Zoeken</button>
  </form>
  <?php if ($archived): ?>
    <h3>Verkoophistoriek van verwijderd kavel <?=e((string)$number)?></h3>
    <?php $renderHistory($archived); ?>
  <?php endif; ?>
  <div class="dashboard-table-scroll" tabindex="0" role="region" aria-label="Tabel met marktkavels">
    <table class="dashboard-table" id="market-order-table">
      <thead><tr><th scope="col">Positie</th><th scope="col">Nr.</th><th scope="col">Foto</th><th scope="col">Titel</th>
        <th scope="col">Marktprijs</th><?php if ($showSaleDetails): ?><th scope="col">Verkoopdetails</th><?php endif; ?><?php if ($showSaleActions): ?><th scope="col">Acties</th><?php endif; ?><?php if ($canReorder): ?><th scope="col">Verplaatsen</th><?php endif; ?></tr></thead>
      <tbody>
  <?php foreach ($lots as $lot):
      $id = (int)$lot['id'];
      $events = $history[$id] ?? [];
      $latest = $events[0] ?? null;
      $price = $latest['sale_price'] ?? null;
      $sold = $lot['status'] === 'sold';
      $defaultPrice = lot_price_input_value($lot['market_price']);
      $position = isset($positions[$id]) ? $positions[$id]+1 : null;
      $canMove = $canReorder && $position!==null;
      ?>
    <tr data-id="<?=$id?>" data-position="<?=e((string)$position)?>" draggable="<?=$canMove?'true':'false'?>">
      <td><strong><?=e($position===null?'—':(string)$position)?></strong>
        <?php if ($canMove): ?><span aria-hidden="true" title="Versleep">↕</span><?php endif; ?></td>
      <td><strong><?=e(str_pad((string)$lot['lot_number'],3,'0',STR_PAD_LEFT))?></strong></td>
      <td class="dashboard-cover-cell">
        <?php if ($lot['cover']): ?><img class="dashboard-cover" width="52" height="52" src="<?=e(url($lot['cover']))?>" alt="" loading="lazy">
        <?php else: ?><span class="dashboard-cover-empty" aria-label="Geen foto">▧</span><?php endif; ?>
      </td>
      <td class="dashboard-title">
        <?php if ($manage): ?><a href="<?=e(url('admin/kavel.php',['id'=>$id]))?>"><?=e($lot['title'])?></a>
        <?php else: ?><strong><?=e($lot['title'])?></strong><?php endif; ?>
        <?php if (!$sold) $renderHistory($events); ?>
      </td>
      <td>
        <?php if ($manage && !$sold): ?>
          <?php $validMarketPrice = lot_whole_euro_valid($defaultPrice); ?>
          <?php if ($defaultPrice !== '' && !$validMarketPrice): ?><p class="alert warning">Ongeldige opgeslagen marktprijs: <?=e(money($lot['market_price']))?></p><?php endif; ?>
          <form method="post" action="<?=e($actionUrl)?>" onsubmit="return confirm('Weet je zeker dat je de marktprijs wilt aanpassen?')">
            <?=csrf_field()?>
            <input type="hidden" name="action" value="market-price">
            <input type="hidden" name="lot_id" value="<?=$id?>">
            <input type="hidden" name="previous_market_price" value="<?=e((string)$lot['market_price'])?>">
            <label class="sr-only" for="market-asking-price-<?=$id?>">Marktprijs voor kavel <?=(int)$lot['lot_number']?></label>
            <input id="market-asking-price-<?=$id?>" name="market_price" type="number" min="0" max="9999999999" step="1" value="<?=e($validMarketPrice ? $defaultPrice : '')?>">
            <button type="submit" class="secondary">Opslaan</button>
          </form>
        <?php else: ?>
          <?=e($lot['market_price'] === null ? '—' : money($lot['market_price']))?>
        <?php endif; ?>
      </td>
      <?php if ($showSaleDetails): ?><td>
        <?php if ($sold): ?>
          <strong><?=e($price === null ? '—' : money($price))?></strong>
          <?php $renderHistory($events); ?>
          <?php if ($manage): ?>
            <form method="post" action="<?=e($actionUrl)?>">
              <?=csrf_field()?>
              <input type="hidden" name="lot_id" value="<?=$id?>">
              <input type="hidden" name="version" value="<?=e((string)($latest['id'] ?? '0'))?>">
              <button type="submit" class="secondary" name="action" value="reversal"
                onclick="return confirm('Verkoop terugdraaien en kavel opnieuw beschikbaar maken?')">Verkoop terugdraaien</button>
            </form>
          <?php endif; ?>
        <?php else: ?>—<?php endif; ?>
      </td><?php endif; ?>
      <?php if ($showSaleActions): ?><td>
        <?php if (!$sold): ?>
          <form class="seller-row-actions marketplace-lot-actions" method="post" action="<?=e($actionUrl)?>">
            <?=csrf_field()?>
            <input type="hidden" name="lot_id" value="<?=$id?>">
            <input type="hidden" name="version" value="<?=e((string)($latest['id'] ?? '0'))?>">
            <label for="market-price-<?=$id?>"><span class="sr-only">Verkoopprijs voor kavel <?=(int)$lot['lot_number']?> in euro</span>
              <input id="market-price-<?=$id?>" name="price" type="number" min="1" max="9999999999" step="1" required
                placeholder="Verkoopprijs (€)" value="<?=e(lot_positive_whole_euro_valid($defaultPrice) ? $defaultPrice : '')?>">
            </label>
            <button type="submit" class="secondary" name="action" value="sale"
              data-market-sale="<?=e('Kavel '.$lot['lot_number'].' · '.$lot['title'])?>">Verkoop registreren</button>
          </form>
        <?php else: ?>—<?php endif; ?>
      </td><?php endif; ?>
      <?php if ($canReorder): ?><td>
        <?php if ($canMove): ?><form method="post" class="auction-move-form" action="<?=e($actionUrl)?>">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="reorder">
          <input type="hidden" name="order_version" value="<?=e($orderVersion)?>">
          <input type="hidden" name="lot_id" value="<?=$id?>">
          <label>Nieuwe positie <input type="number" name="position" min="1" max="<?=count($order)?>" required value="<?=e((string)$position)?>"></label>
          <button type="submit" class="secondary">Verplaats</button>
        </form><?php else: ?>—<?php endif; ?>
      </td><?php endif; ?>
    </tr>
  <?php endforeach; ?>
  <?php if (!$lots): ?>
    <tr><td colspan="<?=$columnCount?>"><?= $query !== '' && $number === null ? 'Vul een geldig kavelnummer in.' : 'Geen marktkavels gevonden.' ?>
      <?php if ($query !== '' || $saleFilter !== '' || $missingPrice || $perPage !== 20): ?><a href="<?=e(url('admin/marktplaats.php'))?>">Wis filters</a>.<?php endif; ?>
    </td></tr>
  <?php endif; ?>
      </tbody>
    </table>
  </div>
  <nav class="dashboard-pagination" aria-label="Paginering marktkavels">
    <span><?=$total ? ($page-1)*$perPage+1 : 0?>–<?=min($total,$page*$perPage)?> van <?=$total?> <?=$total===1?'kavel':'kavels'?></span>
    <?php if ($page>1): ?><a href="<?=e($pageUrl($page-1))?>">← Vorige</a><?php endif; ?>
    <span>Pagina <?=$page?> / <?=$pages?></span>
    <?php if ($page<$pages): ?><a href="<?=e($pageUrl($page+1))?>">Volgende →</a><?php endif; ?>
  </nav>
  <?php if ($canReorder && $order): ?>
  <form method="post" action="<?=e($actionUrl)?>" data-order-table="market-order-table" hidden>
    <?=csrf_field()?>
    <input type="hidden" name="action" value="reorder">
    <input type="hidden" name="order_version" value="<?=e($orderVersion)?>">
    <input type="hidden" name="lot_id">
    <input type="hidden" name="position">
  </form>
  <?php endif; ?>
</section>
</div>
<?php if ($canReorder && $order): ?><script src="<?=e(url('admin/lot-order-drag.js'))?>" defer></script><?php endif; ?>
<script>
document.querySelectorAll('[data-market-sale]').forEach(button => {
  button.form.addEventListener('submit', event => {
    if (!window.confirm(button.dataset.marketSale + ' verkopen voor € ' + button.form.elements.price.value + '?')) event.preventDefault();
  });
});
</script>
<?php admin_bottom(); ?>
