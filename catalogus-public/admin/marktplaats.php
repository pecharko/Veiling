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
$showSold = ($_GET['sold'] ?? '') === '1';
$params = array_filter(['q'=>$query,'sold'=>$showSold ? '1' : ''],static fn(string $value): bool => $value !== '');
$actionUrl = url('admin/marktplaats.php',$params);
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

$lots = [];
$history = [];
if ($query === '' || $number !== null) {
    $status = $showSold ? "(l.status='sold' OR (l.status='published' AND l.auction_only=0))" : "l.status='published' AND l.auction_only=0";
    $stmt = $pdo->prepare("SELECT l.id,l.lot_number,l.title,l.market_price,l.status,
        (SELECT path FROM lot_images WHERE lot_id=l.id ORDER BY sort_order,id LIMIT 1) AS cover
        FROM lots l WHERE l.sale_location='markt' AND $status".
        ($number !== null ? ' AND l.lot_number=?' : '').' ORDER BY l.lot_number');
    $stmt->execute($number === null ? [] : [$number]);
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
if ($number !== null && $showSold) {
    $stmt = $pdo->prepare('SELECT e.* FROM marketplace_sale_events e
        LEFT JOIN lots l ON l.id=e.lot_id WHERE e.lot_number=? AND l.id IS NULL ORDER BY e.id DESC');
    $stmt->execute([$number]);
    $archived = $stmt->fetchAll();
}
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
<?php if ($error !== ''): ?><div class="alert error" role="alert"><?=e($error)?></div><?php endif; ?>
<?php if ($manage): ?>
<section class="dashboard-panel">
  <h2>Toegang voor assistenten</h2>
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
</section>
<?php endif; ?>
<section class="dashboard-panel">
  <h2>Marktkavels</h2>
  <form method="get" action="<?=e(url('admin/marktplaats.php'))?>">
    <p><label>Kavelnummer <input type="search" name="q" inputmode="numeric" value="<?=e($query)?>"></label></p>
    <p><label><input type="checkbox" name="sold" value="1" <?=$showSold?'checked':''?>> Toon verkochte kavels</label></p>
    <button class="secondary" type="submit">Filter toepassen</button>
  </form>
  <?php if (!$lots && !$archived): ?><p><?= $query !== '' && $number === null ? 'Vul een geldig kavelnummer in.' : 'Geen marktkavels gevonden.' ?></p><?php endif; ?>
  <?php if ($archived): ?>
    <h3>Verkoophistoriek van verwijderd kavel <?=e((string)$number)?></h3>
    <?php $renderHistory($archived); ?>
  <?php endif; ?>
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
    <article class="dashboard-panel">
      <h3>Kavel <?=e((string)$lot['lot_number'])?> · <?=e($lot['title'])?></h3>
      <?php if ($lot['cover']): ?><img class="dashboard-cover" width="56" height="56" src="<?=e(url($lot['cover']))?>" alt="" loading="lazy"><?php endif; ?>
      <p>Marktprijs <?=e($lot['market_price'] === null ? '—' : money($lot['market_price']))?> · <strong><?=$sold?'Verkocht':'Beschikbaar'?></strong></p>
      <?php if ($sold): ?>
        <p>Verkoopprijs <?=e($price === null ? '—' : money($price))?> · Medewerker <?=e($sale['actor_name'] ?? '—')?> · Verkooptijdstip <?=e(isset($sale) ? lot_audit_label($sale['occurred_at']) : '—')?></p>
      <?php endif; ?>
      <?php $renderHistory($events); ?>
      <?php if (!$sold || $manage): ?>
        <form method="post" action="<?=e($actionUrl)?>">
          <?=csrf_field()?>
          <input type="hidden" name="lot_id" value="<?=$id?>">
          <input type="hidden" name="version" value="<?=e((string)($latest['id'] ?? '0'))?>">
          <?php if (!$sold || $price !== null): ?>
            <label>Verkoopprijs (€) <input name="price" type="number" min="1" max="9999999999" step="1" required
              value="<?=e($sold ? (string)$price : (lot_positive_whole_euro_valid($defaultPrice) ? $defaultPrice : ''))?>"></label>
            <button type="submit" class="secondary" name="action" value="<?=$sold?'correction':'sale'?>"
              <?=$sold?'':'data-market-sale'?>><?=$sold?'Prijs corrigeren':'Verkoop registreren'?></button>
          <?php endif; ?>
          <?php if ($sold): ?><button type="submit" class="secondary" name="action" value="reversal" formnovalidate
            onclick="return confirm('Verkoop terugdraaien en kavel opnieuw beschikbaar maken?')">Verkoop terugdraaien</button><?php endif; ?>
        </form>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
</section>
<script>
document.querySelectorAll('[data-market-sale]').forEach(button => {
  button.form.addEventListener('submit', event => {
    const lot = button.closest('article').querySelector('h3').textContent;
    if (!window.confirm(lot + ' verkopen voor € ' + button.form.elements.price.value + '?')) event.preventDefault();
  });
});
</script>
<?php admin_bottom(); ?>
