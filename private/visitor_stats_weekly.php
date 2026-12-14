<?php
declare(strict_types=1);
require_once __DIR__ . '/catalog_mutex.php';
require_once __DIR__ . '/restore_journal.php';

function visitor_stats_today_utc(): DateTimeImmutable
{
    return new DateTimeImmutable('today', new DateTimeZone('UTC'));
}

/** Move one UTC day outside the rolling 15-day window into its Monday bucket. */
function visitor_stats_compact_one_day(PDO $pdo): ?int
{
    if ($pdo->inTransaction()) throw new LogicException('Compaction requires a new transaction');
    catalog_data_lock($pdo, 0);
    try {
        restore_journal_require_clear();
        $cutoff = visitor_stats_today_utc()->modify('-14 days')->format('Y-m-d');
        $pdo->beginTransaction();
        $first = $pdo->prepare('SELECT visit_date FROM visitor_stats_day_totals
            WHERE visit_date < ? ORDER BY visit_date LIMIT 1 FOR UPDATE');
        $first->execute([$cutoff]);
        $day = $first->fetchColumn();
        $first->closeCursor();
        if ($day === false) {
            $pdo->commit();
            return null;
        }

        $raw = $pdo->prepare('SELECT 1 FROM visitor_stats_daily WHERE visit_date=? LIMIT 1');
        $raw->execute([$day]);
        $hasRawRecords = $raw->fetchColumn() !== false;
        $raw->closeCursor();
        if ($hasRawRecords) throw new RuntimeException('Calendar day still contains unarchived records');

        $date = new DateTimeImmutable($day, new DateTimeZone('UTC'));
        $week = $date->modify('monday this week')->format('Y-m-d');
        $dayMask = 1 << ((int)$date->format('N') - 1);
        $findWeek = $pdo->prepare('SELECT day_mask FROM visitor_stats_week_totals WHERE week_start=? FOR UPDATE');
        $findWeek->execute([$week]);
        $storedMask = (int)$findWeek->fetchColumn();
        $findWeek->closeCursor();
        if (($storedMask & $dayMask) !== 0) throw new RuntimeException('Calendar day already compacted');
        $totals = $pdo->prepare('INSERT INTO visitor_stats_week_totals (week_start, day_mask, visitor_days, views, lot_views)
            SELECT ?, ?, visitor_days, views, lot_views FROM visitor_stats_day_totals WHERE visit_date=?
            ON DUPLICATE KEY UPDATE day_mask=visitor_stats_week_totals.day_mask|VALUES(day_mask),
                visitor_days=visitor_stats_week_totals.visitor_days+VALUES(visitor_days),
                views=visitor_stats_week_totals.views+VALUES(views),
                lot_views=visitor_stats_week_totals.lot_views+VALUES(lot_views)');
        $totals->execute([$week, $dayMask, $day]);

        $lots = $pdo->prepare('INSERT INTO visitor_stats_week_lot_totals (week_start, lot_id, visitor_days, views)
            SELECT ?, lot_id, visitor_days, views FROM visitor_stats_lot_totals WHERE visit_date=?
            ON DUPLICATE KEY UPDATE visitor_days=visitor_stats_week_lot_totals.visitor_days+VALUES(visitor_days),
                views=visitor_stats_week_lot_totals.views+VALUES(views)');
        $lots->execute([$week, $day]);

        $deleteLots = $pdo->prepare('DELETE FROM visitor_stats_lot_totals WHERE visit_date=?');
        $deleteLots->execute([$day]);
        $deleteDay = $pdo->prepare('DELETE FROM visitor_stats_day_totals WHERE visit_date=?');
        $deleteDay->execute([$day]);
        if ($deleteDay->rowCount() !== 1) throw new RuntimeException('Compaction source day changed');
        $pdo->commit();
        return 1 + $deleteLots->rowCount();
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        catalog_data_unlock($pdo);
    }
}
