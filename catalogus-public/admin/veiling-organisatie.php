<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/bootstrap.php';
require_once dirname(__DIR__, 2) . '/private/catalog_mutex.php';
require_once dirname(__DIR__, 2) . '/private/auction_organisation.php';
require_once dirname(__DIR__, 2) . '/private/lot_form.php';
require_once dirname(__DIR__, 2) . '/private/lot_audit.php';
require_auth();
$pdo = db();
$error = '';
$missingBid = ($_GET['startbod'] ?? '') === 'zonder';
$pageParams = $missingBid ? ['startbod'=>'zonder'] : [];
$pageUrl = url('admin/veiling-organisatie.php',$pageParams);
$select = "SELECT l.id,l.lot_number,l.title,l.auction_number,l.status,l.starting_bid,(SELECT li.path FROM lot_images li WHERE li.lot_id=l.id ORDER BY li.sort_order,li.id LIMIT 1) AS cover FROM lots l WHERE l.sale_location='veiling' ORDER BY l.auction_number,l.id";
$canEdit = can_edit_auction();
$canReorder = $canEdit && !$missingBid;
if (is_post()) {
  if (!$canEdit) { http_response_code(403); exit('Alleen de veilingmeester of administrator mag de volgorde wijzigen.'); }
  check_csrf();
  $action = $_POST['action'] ?? 'reorder';
  if (!in_array($action,['startbid','reorder'],true) || ($action === 'reorder' && !$canReorder)) {
    http_response_code(422);
    exit('Schakel het filter uit om de veilingvolgorde te wijzigen.');
  }
  catalog_lock_for_request($pdo);
  try {
    $lotId = filter_var($_POST['lot_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($action === 'startbid') {
      $bid = $_POST['starting_bid'] ?? null;
      if (!$lotId || !is_string($bid) || ($bid !== '' && !lot_positive_whole_euro_valid($bid))) {
        throw new InvalidArgumentException('Vul een startbod in hele euro’s in, vanaf € 1, of laat het veld leeg.');
      }
      $pdo->beginTransaction();
      $stmt = $pdo->prepare("SELECT starting_bid FROM lots WHERE id=? AND sale_location='veiling' FOR UPDATE");
      $stmt->execute([$lotId]);
      $lot = $stmt->fetch();
      if (!$lot || (string)$lot['starting_bid'] !== ($_POST['previous_bid'] ?? null)) {
        throw new DomainException('Dit kavel of het startbod is intussen gewijzigd. Vernieuw de pagina.');
      }
      if (lot_price_input_value($lot['starting_bid']) !== $bid) {
        $pdo->prepare('UPDATE lots SET starting_bid=? WHERE id=?')->execute([$bid === '' ? null : (string)(int)$bid,$lotId]);
        lot_audit_touch($pdo,$lotId,(int)$_SESSION['admin_id']);
      }
      $pdo->commit();
      flash('Startbod opgeslagen.');
      redirect('admin/veiling-organisatie.php',$pageParams);
    }
    $position = filter_var($_POST['position'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!$lotId || !$position) throw new InvalidArgumentException('Kies een kavel en een geldig veilingsnummer.');
    $pdo->beginTransaction();
    $rows = $pdo->query($select)->fetchAll(PDO::FETCH_ASSOC);
    $ids = array_map(static fn (array $r): int => (int)$r['id'], $rows);
    $fingerprint = hash('sha256', implode(',', array_map(static fn (array $r): string => $r['id'].':'.($r['auction_number'] ?? 'null'), $rows)));
    if (!hash_equals($fingerprint, (string)($_POST['order_version'] ?? ''))) throw new RuntimeException('De volgorde is intussen veranderd. Vernieuw de pagina.');
    if (count($ids) !== count(array_filter($rows, static fn (array $r): bool => $r['auction_number'] !== null))) throw new RuntimeException('De nummering is onvolledig. Eerst controleren.');
    $ordered = auction_move_ids($ids, (int)$lotId, (int)$position);
    if ($ordered !== $ids) auction_apply_order($pdo, $ordered, (int)$_SESSION['admin_id']);
    $pdo->commit();
    flash('Veilingvolgorde opgeslagen. Kavels zijn doorlopend hernummerd.');
    redirect('admin/veiling-organisatie.php');
  } catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $error = $ex instanceof InvalidArgumentException || $ex instanceof DomainException
      ? $ex->getMessage() : 'Opslaan mislukt of de volgorde is gewijzigd. Vernieuw de pagina en probeer opnieuw.';
    if (!$ex instanceof InvalidArgumentException && !$ex instanceof DomainException) error_log('[Veiling organisatie] Opslaan mislukt.');
  }
}
$rows = $pdo->query($select)->fetchAll(PDO::FETCH_ASSOC);
$orderVersion = hash('sha256', implode(',', array_map(static fn (array $r): string => $r['id'].':'.($r['auction_number'] ?? 'null'), $rows)));
$total = count($rows);
$withoutBid = array_filter($rows,static fn(array $row): bool => !lot_positive_whole_euro_valid(lot_price_input_value($row['starting_bid'])));
if ($missingBid) $rows = $withoutBid;
admin_top('Veiling organisatie');
?>
<div class="dashboard-modern auction-dashboard">
<nav class="dashboard-stats dashboard-lot-stats dashboard-two-tiles" aria-label="Filter veilingkavels op startbod">
  <?php foreach ([
      [false,'Alle kavels','◇',$total],
      [true,'Kavels zonder startbod','!',count($withoutBid)],
  ] as [$filterMissing,$label,$icon,$count]): ?>
    <a class="dashboard-stat<?=$filterMissing?' is-warning':''?>" href="<?=e(url('admin/veiling-organisatie.php',$filterMissing ? ['startbod'=>'zonder'] : []))?>" <?=$missingBid===$filterMissing?'aria-current="page"':''?>>
      <span class="dashboard-icon" aria-hidden="true"><?=e($icon)?></span>
      <div><small><?=e($label)?></small><div><strong><?=$count?></strong> <?=$count===1?'kavel':'kavels'?></div></div>
    </a>
  <?php endforeach; ?>
</nav>
<section class="dashboard-panel">
  <div class="dashboard-panel-heading">
    <div><h2>Volgorde van de veiling</h2><p><?= $canReorder ? "Sleep een kavel naar een andere positie of geef het een nieuw veilingsnummer." : "Je kunt de veilingvolgorde bekijken, maar niet wijzigen." ?></p></div>
  </div>
  <?php if ($error !== ''): ?><div class="alert error" role="alert"><?=e($error)?></div><?php endif; ?>
  <?php if ($missingBid): ?><p>Deze lijst bevat kavels zonder geldig startbod. Schakel het filter uit om de volgorde te wijzigen.</p><?php endif; ?>
  <p><?=count($rows)?> kavels met verkoopplaats <strong>Veiling</strong>. Lotnummers blijven behouden; alleen veilingsnummers wijzigen.</p>
  <?php if (!$rows): ?><p><?= $missingBid ? 'Alle veilingkavels hebben een geldig startbod.' : 'Er zijn nog geen kavels in de veiling.' ?></p><?php endif; ?>
  <div class="dashboard-table-scroll" tabindex="0" role="region" aria-label="Tabel met veilingkavels">
    <table class="dashboard-table" id="auction-order-table">
      <thead><tr><th>Positie</th><th>Lotnummer</th><th>Foto</th><th>Kavel</th><th>Startbod (€)</th><th>Status</th><?php if ($canReorder): ?><th>Verplaatsen</th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($rows as $index => $row): ?>
        <tr draggable="<?= $canReorder ? 'true' : 'false' ?>" data-id="<?=(int)$row['id']?>" data-position="<?=$index+1?>">
          <td><strong><?=e((string)$row['auction_number'])?></strong> <?php if ($canReorder): ?><span aria-hidden="true" title="Versleep">↕</span><?php endif; ?></td>
          <td><?=e((string)$row['lot_number'])?></td>
          <td><?php if (!empty($row['cover'])): ?><img class="dashboard-cover" src="<?=e(url($row['cover']))?>" alt="" loading="lazy" width="52" height="52"><?php else: ?><span class="dashboard-cover-empty" aria-label="Geen foto">▧</span><?php endif; ?></td>
          <td><a href="<?=e(url('admin/kavel.php',['id'=>(int)$row['id']]))?>"><?=e($row['title'])?></a></td>
          <td>
            <?php $bid = lot_price_input_value($row['starting_bid']); $validBid = lot_positive_whole_euro_valid($bid); ?>
            <?php if ($bid !== '' && !$validBid): ?><p class="alert warning">Ongeldig opgeslagen startbod: <?=e(money($row['starting_bid']))?></p><?php endif; ?>
            <?php if ($canEdit): ?>
            <form method="post" action="<?=e($pageUrl)?>">
              <?=csrf_field()?>
              <input type="hidden" name="action" value="startbid">
              <input type="hidden" name="lot_id" value="<?=(int)$row['id']?>">
              <input type="hidden" name="previous_bid" value="<?=e((string)$row['starting_bid'])?>">
              <label class="sr-only" for="bid-<?=(int)$row['id']?>">Startbod voor kavel <?=(int)$row['lot_number']?></label>
              <input id="bid-<?=(int)$row['id']?>" type="number" min="1" max="9999999999" step="1" name="starting_bid" value="<?=e($validBid ? $bid : '')?>">
              <button type="submit" class="secondary">Opslaan</button>
            </form>
            <?php elseif ($validBid): ?><?=e(money($row['starting_bid']))?><?php elseif ($bid === ''): ?>—<?php endif; ?>
          </td>
          <td><?=e(['published'=>'Gepubliceerd','draft'=>'Concept','sold'=>'Verkocht','canceled'=>'Geannuleerd'][$row['status']] ?? '')?></td>
          <?php if ($canReorder): ?><td>
            <form method="post" class="auction-move-form">
              <?=csrf_field()?>
              <input type="hidden" name="order_version" value="<?=e($orderVersion)?>">
              <input type="hidden" name="lot_id" value="<?=(int)$row['id']?>">
              <label>Nieuw nr. <input type="number" name="position" min="1" max="<?=count($rows)?>" required value="<?=$index+1?>" style="width:6rem"></label>
              <button type="submit" class="secondary">Verplaats</button>
            </form>
          </td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($canReorder): ?>
  <form method="post" id="auction-drop-form" hidden>
    <?=csrf_field()?>
    <input type="hidden" name="order_version" value="<?=e($orderVersion)?>">
    <input type="hidden" name="lot_id" id="auction-drag-id">
    <input type="hidden" name="position" id="auction-drag-position">
  </form>
  <p id="auction-drag-help">Versleep een rij op desktop, of gebruik het nummer en de knop Verplaats (ook geschikt voor toetsenbord en mobiel).</p>
<?php endif; ?>
</section>
</div>
<?php if ($canReorder): ?>
<script>
(function () {
  const table = document.getElementById('auction-order-table');
  let dragging = null;
  table.addEventListener('dragstart', function (event) {
    const row = event.target.closest('tr[data-id]');
    if (!row) return;
    dragging = row.dataset.id;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', dragging);
  });
  table.addEventListener('dragover', function (event) {
    if (dragging && event.target.closest('tr[data-position]')) event.preventDefault();
  });
  table.addEventListener('drop', function (event) {
    const row = event.target.closest('tr[data-position]');
    if (!dragging || !row) return;
    event.preventDefault();
    document.getElementById('auction-drag-id').value = dragging;
    document.getElementById('auction-drag-position').value = row.dataset.position;
    document.getElementById('auction-drop-form').requestSubmit();
    dragging = null;
  });
  table.addEventListener('dragend', function () { dragging = null; });
})();
</script>
<?php endif; ?>
<?php admin_bottom(); ?>
