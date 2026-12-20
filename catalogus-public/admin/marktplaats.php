<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/private/bootstrap.php';
require_once dirname(__DIR__,2).'/private/marketplace.php';
require_once dirname(__DIR__,2).'/private/catalog_mutex.php';
require_auth();
header('Cache-Control: no-store, private');

$pdo = db();
$actor = (int)$_SESSION['admin_id'];
$role = effective_admin_role();
$manage = can_edit_auction();
$access = marketplace_access($pdo);
if (!marketplace_can_access($access,$role,$actor)) {
    http_response_code(403);
    exit('Je hebt geen toegang tot Marktplaats.');
}

$query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$number = preg_match('/^[0-9]{1,6}$/D',$query) && (int)$query > 0 ? (int)$query : null;
$saleFilter = match ($_GET['sold'] ?? '') {
    '1'=>'1',
    'only'=>'only',
    default=>'',
};
$params = array_filter(['q'=>$query,'sold'=>$saleFilter],static fn(string $value): bool => $value !== '');
$perPage = filter_var($_GET['per_page'] ?? null,FILTER_VALIDATE_INT);
$perPage = in_array($perPage,[20,50,100],true) ? $perPage : 20;
$page = max(1,(int)filter_var($_GET['pagina'] ?? null,FILTER_VALIDATE_INT));
if ($perPage !== 20) $params['per_page'] = $perPage;
if ($page !== 1) $params['pagina'] = $page;
$error = '';
$assistants = [];
if ($manage) {
    $assistants = $pdo->query("SELECT id,name FROM admins WHERE role='assistant' AND is_active=1 ORDER BY name,id")->fetchAll();
}

if (is_post()) {
    check_csrf();
    catalog_lock_for_request($pdo);
    $role = effective_admin_role();
    $manage = can_edit_auction();
    if (!marketplace_can_access(marketplace_access($pdo),$role,$actor)) {
        http_response_code(403);
        exit('Je toegang tot Marktplaats is ingetrokken.');
    }
    $action = $_POST['action'] ?? '';
    if ($action !== 'sale' && !$manage) {
        http_response_code(403);
        exit('Je hebt geen rechten voor deze actie.');
    }
    try {
        $pdo->beginTransaction();
        if ($action === 'access') {
            $selected = $_POST['assistants'] ?? [];
            if (!is_array($selected)) throw new InvalidArgumentException('Kies geldige assistenten.');
            $eligible = array_map('intval',$pdo->query("SELECT id FROM admins WHERE role='assistant' AND is_active=1 FOR SHARE")->fetchAll(PDO::FETCH_COLUMN));
            $ids = [];
            foreach ($selected as $value) {
                if (!is_string($value) || !ctype_digit($value) || !in_array((int)$value,$eligible,true)) {
                    throw new InvalidArgumentException('Een geselecteerde assistent is intussen niet meer beschikbaar.');
                }
                $ids[(int)$value] = (int)$value;
            }
            $pdo->prepare('UPDATE marketplace_access SET enabled=?,assistant_ids=? WHERE id=1')
                ->execute([isset($_POST['enabled']) ? 1 : 0,json_encode(array_values($ids),JSON_THROW_ON_ERROR)]);
            $message = 'Marktplaatstoegang opgeslagen.';
        } elseif (in_array($action,['sale','correction','reversal'],true)) {
            $id = filter_var($_POST['lot_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id) throw new InvalidArgumentException('Kies een geldig kavel.');
            marketplace_record($pdo,$id,$action,$_POST['price'] ?? null,$_POST['version'] ?? null,$actor);
            $message = match ($action) {
                'sale'=>'Verkoop geregistreerd.',
                'correction'=>'Verkoopprijs gecorrigeerd.',
                'reversal'=>'Verkoop teruggedraaid. Het kavel is weer beschikbaar.',
            };
        } else {
            throw new InvalidArgumentException('Ongeldige actie.');
        }
        $pdo->commit();
        flash($message);
        redirect('admin/marktplaats.php',$params);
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

$availableCondition = "l.status='published' AND l.auction_only=0";
$soldCondition = "l.status='sold'";
$marketWhere = "FROM lots l WHERE l.sale_location='markt'";
$counts = $pdo->query("SELECT COUNT(CASE WHEN $availableCondition THEN 1 END) AS available,
    COUNT(CASE WHEN $soldCondition THEN 1 END) AS sold
    $marketWhere AND l.status IN ('published','sold')")->fetch();
$lots = [];
$history = [];
$total = 0;
$pages = 1;
if ($query === '' || $number !== null) {
    $status = match ($saleFilter) {
        '1'=>"($soldCondition OR ($availableCondition))",
        'only'=>$soldCondition,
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
        $where ORDER BY l.lot_number LIMIT $perPage OFFSET $offset");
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
if ($number !== null && $saleFilter !== '') {
    $stmt = $pdo->prepare('SELECT e.* FROM marketplace_sale_events e
        LEFT JOIN lots l ON l.id=e.lot_id WHERE e.lot_number=? AND l.id IS NULL ORDER BY e.id DESC');
    $stmt->execute([$number]);
    $archived = $stmt->fetchAll();
}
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

admin_top('Marktplaats');
?>
<div class="dashboard-modern marketplace-dashboard">
<?php if ($error !== ''): ?><div class="alert error" role="alert"><?=e($error)?></div><?php endif; ?>
<div class="dashboard-stats dashboard-lot-stats marketplace-stats" aria-label="Overzicht marktkavels">
  <?php foreach ([
      ['', 'Beschikbaar', '◇', (int)$counts['available']],
      ['only', 'Verkocht', '✓', (int)$counts['sold']],
  ] as [$tileFilter,$label,$icon,$count]): ?>
    <?php $tileParams = $perPage === 20 ? [] : ['per_page'=>$perPage]; ?>
    <?php if ($tileFilter !== '') $tileParams['sold'] = $tileFilter; ?>
    <a class="dashboard-stat" href="<?=e(url('admin/marktplaats.php',$tileParams))?>" <?=$saleFilter===$tileFilter?'aria-current="page"':''?>>
      <span class="dashboard-icon" aria-hidden="true"><?=e($icon)?></span>
      <div><small><?=e($label)?></small><div><strong><?=$count?></strong> <?=$count===1?'kavel':'kavels'?></div></div>
    </a>
  <?php endforeach; ?>
</div>
<section class="dashboard-panel" aria-labelledby="marketplace-lots-title">
  <div class="dashboard-panel-heading">
    <div><h2 id="marketplace-lots-title">Marktkavels</h2><p><?=$total?> <?=$total===1?'resultaat':'resultaten'?></p></div>
    <?php if ($manage): ?>
    <details class="marketplace-access">
      <summary>Toegang voor assistenten</summary>
      <form method="post" action="<?=e($actionUrl)?>">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="access">
        <p><label><input type="checkbox" name="enabled" value="1" <?=$access['enabled']?'checked':''?>> Marktplaats openen voor geselecteerde assistenten</label></p>
        <?php if (!$assistants): ?><p>Er zijn geen actieve assistenten.</p><?php endif; ?>
        <?php foreach ($assistants as $assistant): ?>
          <p><label><input type="checkbox" name="assistants[]" value="<?=(int)$assistant['id']?>" <?=in_array((int)$assistant['id'],$access['assistants'],true)?'checked':''?>>
            <?=e(admin_name_label($assistant['name']))?></label></p>
        <?php endforeach; ?>
        <button class="secondary" type="submit">Toegang opslaan</button>
      </form>
    </details>
    <?php endif; ?>
  </div>
  <form class="dashboard-filters" method="get" role="search" action="<?=e(url('admin/marktplaats.php'))?>">
    <label class="dashboard-search"><span class="sr-only">Zoek op kavelnummer</span>
      <input type="search" name="q" inputmode="numeric" placeholder="Zoek op kavelnummer…" value="<?=e($query)?>">
    </label>
    <label><span class="sr-only">Verkoopstatus</span>
      <select name="sold">
        <option value="" <?=$saleFilter===''?'selected':''?>>Alleen beschikbare kavels</option>
        <option value="only" <?=$saleFilter==='only'?'selected':''?>>Alleen verkochte kavels</option>
        <option value="1" <?=$saleFilter==='1'?'selected':''?>>Beschikbare en verkochte kavels</option>
      </select>
    </label>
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
    <table class="dashboard-table">
      <thead><tr><th scope="col">Nr.</th><th scope="col">Foto</th><th scope="col">Titel</th>
        <th scope="col">Marktprijs</th><th scope="col">Status</th><th scope="col">Verkoopdetails</th><th scope="col">Acties</th></tr></thead>
      <tbody>
  <?php foreach ($lots as $lot):
      $id = (int)$lot['id'];
      $events = $history[$id] ?? [];
      $latest = $events[0] ?? null;
      $price = $latest['sale_price'] ?? null;
      $sale = null;
      foreach ($events as $event) {
          if ($event['event_type'] === 'sale') { $sale = $event; break; }
      }
      $sold = $lot['status'] === 'sold';
      $defaultPrice = lot_price_input_value($lot['market_price']);
      ?>
    <tr>
      <td><strong><?=e(str_pad((string)$lot['lot_number'],3,'0',STR_PAD_LEFT))?></strong></td>
      <td class="dashboard-cover-cell">
        <?php if ($lot['cover']): ?><img class="dashboard-cover" width="52" height="52" src="<?=e(url($lot['cover']))?>" alt="" loading="lazy">
        <?php else: ?><span class="dashboard-cover-empty" aria-label="Geen foto">▧</span><?php endif; ?>
      </td>
      <td class="dashboard-title">
        <?php if ($manage): ?><a href="<?=e(url('admin/kavel.php',['id'=>$id]))?>"><?=e($lot['title'])?></a>
        <?php else: ?><strong><?=e($lot['title'])?></strong><?php endif; ?>
      </td>
      <td><?=e($lot['market_price'] === null ? '—' : money($lot['market_price']))?></td>
      <td><span class="dashboard-badge <?=$sold?'is-sold':'is-published'?>"><?=$sold?'Verkocht':'Beschikbaar'?></span></td>
      <td>
        <?php if ($sold): ?>
          <strong><?=e($price === null ? '—' : money($price))?></strong>
          <div><?=e($sale['actor_name'] ?? '—')?></div>
          <div><?=e(isset($sale) ? lot_audit_label($sale['occurred_at']) : '—')?></div>
        <?php elseif (!$events): ?>—<?php endif; ?>
        <?php $renderHistory($events); ?>
      </td>
      <td>
      <?php if (!$sold || $manage): ?>
        <form class="seller-row-actions marketplace-lot-actions" method="post" action="<?=e($actionUrl)?>">
          <?=csrf_field()?>
          <input type="hidden" name="lot_id" value="<?=$id?>">
          <input type="hidden" name="version" value="<?=e((string)($latest['id'] ?? '0'))?>">
          <?php if (!$sold || $price !== null): ?>
            <label for="market-price-<?=$id?>"><span class="sr-only">Verkoopprijs voor kavel <?=(int)$lot['lot_number']?> in euro</span>
              <input id="market-price-<?=$id?>" name="price" type="number" min="1" max="9999999999" step="1" required
                placeholder="Verkoopprijs (€)" value="<?=e($sold ? (string)$price : (lot_positive_whole_euro_valid($defaultPrice) ? $defaultPrice : ''))?>">
            </label>
            <button type="submit" class="secondary" name="action" value="<?=$sold?'correction':'sale'?>"
              <?php if (!$sold): ?>data-market-sale="<?=e('Kavel '.$lot['lot_number'].' · '.$lot['title'])?>"<?php endif; ?>><?=$sold?'Prijs corrigeren':'Verkoop registreren'?></button>
          <?php endif; ?>
          <?php if ($sold): ?><button type="submit" class="secondary" name="action" value="reversal" formnovalidate
            onclick="return confirm('Verkoop terugdraaien en kavel opnieuw beschikbaar maken?')">Verkoop terugdraaien</button><?php endif; ?>
        </form>
      <?php else: ?>—<?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$lots): ?>
    <tr><td colspan="7"><?= $query !== '' && $number === null ? 'Vul een geldig kavelnummer in.' : 'Geen marktkavels gevonden.' ?>
      <?php if ($query !== '' || $saleFilter !== '' || $perPage !== 20): ?><a href="<?=e(url('admin/marktplaats.php'))?>">Wis filters</a>.<?php endif; ?>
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
</section>
</div>
<script>
document.querySelectorAll('[data-market-sale]').forEach(button => {
  button.form.addEventListener('submit', event => {
    if (!window.confirm(button.dataset.marketSale + ' verkopen voor € ' + button.form.elements.price.value + '?')) event.preventDefault();
  });
});
</script>
<?php admin_bottom(); ?>
