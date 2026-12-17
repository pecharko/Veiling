<?php
declare(strict_types=1);
// The exact popularity SQL must be tested against disposable MySQL with archived/raw days.
require dirname(__DIR__) . '/private/bootstrap.php';
require dirname(__DIR__) . '/private/catalog_popular_lots.php';
$pdo = db();
$cfg = cfg('database');
if (($cfg['name'] ?? '') !== 'auction_test' || cfg('setup_key') !== 'ci-test-only-nonproduction') {
  throw new RuntimeException('Refusing to create test fixtures outside disposable CI database');
}
foreach (['visitor_stats.sql', 'visitor_stats_aggregates.sql'] as $filename) {
  $schema = file_get_contents(dirname(__DIR__) . '/database/' . $filename);
  if (!is_string($schema)) throw new RuntimeException('Missing isolated test schema');
  preg_match_all('/CREATE TABLE IF NOT EXISTS[\s\S]*?;/i', $schema, $statements);
  foreach ($statements[0] as $statement) $pdo->exec($statement);
}
$pdo->beginTransaction();
try {
  $pdo->exec("UPDATE lots SET status='draft' WHERE status='published'");
  $recordArchived = $pdo->prepare('INSERT INTO visitor_stats_lot_totals (visit_date,lot_id,visitor_days,views) VALUES (UTC_DATE() - INTERVAL 3 DAY,?,?,?)');
  $recordActive = $pdo->prepare("INSERT INTO visitor_stats_daily (visit_date,visitor_id,page_kind,lot_id,views) VALUES (UTC_DATE(),?,'lot',?,?)");
  $insertLot = $pdo->prepare("INSERT INTO lots (lot_number,title,category,description,details,status,sale_location) VALUES (?,?,'Test','','',?,?)");
  $ids = ['veiling'=>[], 'markt'=>[]];
  foreach (['veiling','markt'] as $kind) {
    for ($i=0; $i<7; $i++) {
      $number = ($kind === 'veiling' ? 910000 : 920000) + $i;
      $insertLot->execute([$number, 'Fictieve test '.$kind.' '.$i, $i === 6 ? 'sold' : 'draft', $kind]);
      $id = (int)$pdo->lastInsertId();
      $ids[$kind][] = $id;
      $score = $i === 6 ? 100000 : 1000 - $i * 25;
      $recordArchived->execute([$id, 2, $score - 10]);
      $recordActive->execute([hash('sha256', 'popularity-ci-'.$id, true), $id, 10]);
    }
  }
  $publishLot = $pdo->prepare("UPDATE lots SET status='published' WHERE id=?");
  $publishLot->execute([$ids['veiling'][0]]);
  $publishLot->execute([$ids['markt'][0]]);
  if (catalog_popular_lots($pdo, false, 7) !== ['alle'=>[]]
      || catalog_popular_lots($pdo, true, 7) !== ['veiling'=>[], 'markt'=>[]]) {
    throw new RuntimeException('Fewer than three published lots must not receive any labels, even if sold lots have views');
  }
  $publishLot->execute([$ids['markt'][1]]);
  $groups = catalog_popular_lots($pdo, true, 7);
  if (count($groups['veiling']) !== 1 || $groups['markt'] !== []
      || (int)$groups['veiling'][0]['lot_id'] !== $ids['veiling'][0]
      || count(catalog_popular_lots($pdo, false, 7)['alle']) !== 1) {
    throw new RuntimeException('Three published lots across both groups must allow exactly one label for the top ranked lot');
  }
  foreach ($ids as $groupIds) {
    foreach (array_slice($groupIds, 0, 6) as $id) $publishLot->execute([$id]);
  }
  // An eight-day-old spike must not promote a kavel into the seven-day ranking.
  $oldDay = $pdo->prepare('INSERT INTO visitor_stats_lot_totals (visit_date,lot_id,visitor_days,views) VALUES (UTC_DATE() - INTERVAL 7 DAY,?,2,50000)');
  $oldDay->execute([$ids['veiling'][5]]);
  $oldDay->execute([$ids['markt'][5]]);
  $all = catalog_popular_lots($pdo, false, 7);
  if (array_keys($all) !== ['alle'] || count($all['alle']) !== 4) throw new RuntimeException('Twelve published lots must allow four labels');
  $groups = catalog_popular_lots($pdo, true, 7);
  if (array_keys($groups) !== ['veiling','markt'] || count($groups['veiling']) !== 2 || count($groups['markt']) !== 2) {
    throw new RuntimeException('Expected four labels shared across both groups');
  }
  foreach ($groups as $group => $ranked) {
    $expected = array_slice($ids[$group], 0, 2);
    $actual = array_map(static fn($row) => (int)$row['lot_id'], $ranked);
    if ($actual !== $expected) throw new RuntimeException('Bad view ranking or published-status filtering for '.$group);
    if ((int)$ranked[0]['total_views'] !== 1000) throw new RuntimeException('Archived and raw views not combined');
  }
  catalog_set_popularity_days($pdo, 14);
  $groups = catalog_popular_lots($pdo, true);
  foreach ($groups as $group => $ranked) {
    if ((int)$ranked[0]['lot_id'] !== $ids[$group][5]) {
      throw new RuntimeException('Persisted 14-day window did not change the default public ranking');
    }
  }
  $outsideWindow = $pdo->prepare('INSERT INTO visitor_stats_lot_totals (visit_date,lot_id,visitor_days,views) VALUES (UTC_DATE() - INTERVAL 14 DAY,?,2,100000)');
  $outsideWindow->execute([$ids['veiling'][4]]);
  if ((int)catalog_popular_lots($pdo, true)['veiling'][0]['lot_id'] !== $ids['veiling'][5]) {
    throw new RuntimeException('Popularity counted the fifteenth UTC date');
  }
} finally {
  $pdo->rollBack();
}
echo "PASS: persisted popularity period changes the public ranking and retains a correct 14-day cutoff.\n";
echo "PASS: live and archived seven-day views, split rankings and draft exclusions in isolated MySQL.\n";
