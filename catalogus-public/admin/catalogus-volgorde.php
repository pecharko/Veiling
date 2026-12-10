<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/bootstrap.php';
require_once dirname(__DIR__, 2) . '/private/catalog_mutex.php';
require_once dirname(__DIR__, 2) . '/private/auction_organisation.php';
require_once dirname(__DIR__, 2) . '/private/public_catalog_order.php';
require_once dirname(__DIR__, 2) . '/private/lot_sellers.php';

require_auth();
if (!can_edit_auction()) {
    http_response_code(403);
    exit('Alleen de veilingmeester of administrator mag de volgorde wijzigen.');
}
$type = $_GET['type'] ?? 'kavels';
if (!in_array($type, ['kavels', 'kunstenaars'], true)) {
    http_response_code(404);
    exit('Volgorde niet gevonden.');
}
$artists = $type === 'kunstenaars';
$title = $artists ? 'Kunstenaarsvolgorde' : 'Catalogusvolgorde';
$pdo = db();
$error = '';
$select = $artists
    ? "SELECT s.id,s.artist_name AS title,s.name AS fallback_title,
           s.artist_published AS status,s.public_position FROM lot_sellers s
       WHERE s.seller_type='kunstenaar' ORDER BY " . public_artist_order_sql()
    : "SELECT l.id,l.lot_number AS number,l.title,l.status,l.public_position
       FROM lots l ORDER BY " . public_lot_order_sql();
$version = static fn(array $rows): string => hash('sha256', implode(',', array_map(
    static fn(array $row): string => $row['id'] . ':' . ($row['public_position'] ?? 'null'), $rows
)));
if (is_post()) {
    check_csrf();
    $id = filter_var($_POST['record_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $position = filter_var($_POST['position'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $submittedVersion = $_POST['order_version'] ?? '';
    if (!$id || !$position || !is_string($submittedVersion)) {
        $error = 'Kies een geldige positie.';
    } else {
        catalog_lock_for_request($pdo);
        try {
            $pdo->beginTransaction();
            $rows = $pdo->query($select)->fetchAll(PDO::FETCH_ASSOC);
            if (!hash_equals($version($rows), $submittedVersion)) {
                $pdo->rollBack();
                $error = 'De volgorde is intussen veranderd. Vernieuw de pagina en probeer opnieuw.';
            } else {
                $ids = array_map('intval', array_column($rows, 'id'));
                $ordered = auction_move_ids($ids, $id, $position);
                if ($ordered !== $ids) {
                    $previous = array_column($rows, 'public_position', 'id');
                    $save = $pdo->prepare($artists
                        ? "UPDATE lot_sellers SET public_position=?, updated_at=updated_at WHERE id=? AND seller_type='kunstenaar'"
                        : 'UPDATE lots SET public_position=?, updated_at=updated_at WHERE id=?');
                    foreach ($ordered as $index => $recordId) {
                        $newPosition = $index + 1;
                        if ((int)$previous[$recordId] !== $newPosition) $save->execute([$newPosition, $recordId]);
                    }
                }
                $pdo->commit();
                flash($title . ' opgeslagen.');
                redirect('admin/catalogus-volgorde.php', ['type' => $type]);
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $exception instanceof InvalidArgumentException
                ? 'Kies een bestaande rij en een positie binnen de lijst.'
                : 'Opslaan mislukt. Vernieuw de pagina en probeer opnieuw.';
            if (!($exception instanceof InvalidArgumentException)) error_log('[Public catalog order] ' . $exception->getMessage());
        }
    }
}

$rows = $pdo->query($select)->fetchAll(PDO::FETCH_ASSOC);
$orderVersion = $version($rows);
$lotStatuses = ['draft' => 'Concept', 'published' => 'Gepubliceerd', 'sold' => 'Verkocht', 'canceled' => 'Geannuleerd'];
admin_top($title);
?>
<section class="dashboard-panel">
  <p>Versleep een rij op desktop of kies een positie en klik op Verplaats. <?= $artists
      ? 'Alleen gepubliceerde kunstenaars verschijnen op de website.'
      : 'Alleen gepubliceerde en verkochte kavels verschijnen in de catalogus. Lot- en veilingsnummers blijven behouden.' ?></p>
  <?php if ($error !== ''): ?><div class="alert error" role="alert"><?=e($error)?></div><?php endif; ?>
  <?php if (!$rows): ?>
    <p><?= $artists ? 'Er zijn nog geen kunstenaars.' : 'Er zijn nog geen kavels.' ?></p>
  <?php else: ?>
    <div class="dashboard-table-scroll">
      <table class="dashboard-table" id="public-order-table">
        <thead><tr><th>Positie</th><?php if (!$artists): ?><th>Lotnummer</th><?php endif; ?><th><?= $artists ? 'Kunstenaar' : 'Kavel' ?></th><th>Status</th><th>Verplaatsen</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $index => $row):
          $rowTitle = $row['title'] ?: ($row['fallback_title'] ?? '');
          $editPage = $artists ? 'admin/kunstenaar-bewerken.php' : 'admin/kavel.php';
          $statusLabel = $artists ? (ARTIST_STATUS_LABELS[(int)$row['status']] ?? ARTIST_STATUS_LABELS[0]) : $lotStatuses[$row['status']];
        ?>
          <tr draggable="true" data-id="<?=(int)$row['id']?>" data-position="<?=$index + 1?>">
            <td><strong><?=$index + 1?></strong> <span aria-hidden="true" title="Versleep">↕</span></td>
            <?php if (!$artists): ?><td><?=(int)$row['number']?></td><?php endif; ?>
            <td><a href="<?=e(url($editPage, ['id' => (int)$row['id']]))?>"><?=e($rowTitle)?></a></td>
            <td><?=e($statusLabel)?></td>
            <td>
              <form method="post">
                <?=csrf_field()?>
                <input type="hidden" name="order_version" value="<?=e($orderVersion)?>">
                <input type="hidden" name="record_id" value="<?=(int)$row['id']?>">
                <label>Nieuwe positie <input type="number" name="position" min="1" max="<?=count($rows)?>" required value="<?=$index + 1?>" style="width:6rem" aria-label="Nieuwe positie voor <?=e($rowTitle)?>"></label>
                <button type="submit" class="secondary">Verplaats</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" id="public-order-drop" hidden>
      <?=csrf_field()?>
      <input type="hidden" name="order_version" value="<?=e($orderVersion)?>">
      <input type="hidden" name="record_id">
      <input type="hidden" name="position">
    </form>
  <?php endif; ?>
</section>
<?php if ($rows): ?>
<script>
(() => {
  const table = document.getElementById('public-order-table');
  const form = document.getElementById('public-order-drop');
  let dragging = null;
  table.addEventListener('dragstart', event => {
    const row = event.target.closest('tr[data-id]');
    if (!row || event.target.closest('a, form')) return;
    dragging = row.dataset.id;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', dragging);
  });
  table.addEventListener('dragover', event => {
    if (dragging && event.target.closest('tr[data-position]')) event.preventDefault();
  });
  table.addEventListener('drop', event => {
    const row = event.target.closest('tr[data-position]');
    if (!dragging || !row) return;
    event.preventDefault();
    form.elements.record_id.value = dragging;
    form.elements.position.value = row.dataset.position;
    dragging = null;
    form.requestSubmit();
  });
  table.addEventListener('dragend', () => { dragging = null; });
})();
</script>
<?php endif; ?>
<?php admin_bottom(); ?>
