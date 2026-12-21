<?php
declare(strict_types=1);

function catalog_popularity_days(PDO $pdo): int
{
    try {
        $days = $pdo->query('SELECT days FROM visitor_stats_popularity_state WHERE id=1')->fetchColumn();
    } catch (PDOException $error) {
        if ((string)$error->getCode() !== '42S02') throw $error;
        // The existing seven-day ranking remains available during the additive schema rollout.
        return 7;
    }
    return (int)$days === 14 ? 14 : 7;
}

function catalog_set_popularity_days(PDO $pdo, int $days): void
{
    if (!in_array($days, [7, 14], true)) throw new InvalidArgumentException('Unsupported popularity window');
    $stmt = $pdo->prepare('INSERT INTO visitor_stats_popularity_state (id, days) VALUES (1, ?)
        ON DUPLICATE KEY UPDATE days=?');
    $stmt->execute([$days, $days]);
}

/**
 * The "Populair" ranking used by the refresh task and alternate-mode preview.
 * The selected window covers seven or fourteen UTC dates including today. Raw and archived dates are disjoint.
 * At most one in three published lots can receive the label across the whole catalogue.
 * No visitor identifiers are selected, and this function never writes data.
 *
 * @return array<string,list<array<string,mixed>>> Key 'alle', or 'veiling'/'markt'.
 */
function catalog_popular_lots(PDO $pdo, bool $splitActive, ?int $days = null): array
{
    $previousDays = match ($days ?? catalog_popularity_days($pdo)) {
        7 => 6,
        14 => 13,
        default => throw new InvalidArgumentException('Unsupported popularity window'),
    };
    $groups = $splitActive ? ['veiling' => [], 'markt' => []] : ['alle' => []];
    $sql = "SELECT l.id AS lot_id, l.lot_number, l.title, l.sale_location, SUM(v.views) AS total_views,
        (SELECT COUNT(*) DIV 3 FROM lots WHERE status='published') AS label_limit
      FROM (
        SELECT lot_id, SUM(views) AS views FROM visitor_stats_daily
        WHERE page_kind='lot' AND visit_date BETWEEN UTC_DATE() - INTERVAL $previousDays DAY AND UTC_DATE()
        GROUP BY lot_id
        UNION ALL
        SELECT lot_id, SUM(views) AS views FROM visitor_stats_lot_totals
        WHERE visit_date BETWEEN UTC_DATE() - INTERVAL $previousDays DAY AND UTC_DATE()
        GROUP BY lot_id
      ) v INNER JOIN lots l ON l.id=v.lot_id
      WHERE l.status='published'
      GROUP BY l.id, l.lot_number, l.title, l.sale_location
      HAVING SUM(v.views) > 0
      ORDER BY total_views DESC, l.id ASC";
    $awarded = 0;
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $lot) {
        if ($awarded >= (int)$lot['label_limit'] || $awarded === 5 * count($groups)) break;
        $group = $splitActive ? (string)$lot['sale_location'] : 'alle';
        if (!isset($groups[$group]) || count($groups[$group]) >= 5) continue;
        unset($lot['label_limit']);
        $groups[$group][] = $lot;
        $awarded++;
    }
    return $groups;
}

/** Public requests only inspect flags on lots they have already loaded. */
function catalog_popular_ids(PDO $pdo, array $lots, bool $viewSplit, bool $publicSplit): array
{
    $ids = [];
    if ($viewSplit !== $publicSplit) {
        // Only the authenticated preview may supply a different catalogue mode.
        try {
            foreach (catalog_popular_lots($pdo, $viewSplit) as $group) {
                foreach ($group as $lot) $ids[(int)$lot['lot_id']] = true;
            }
        } catch (PDOException) {
            error_log('Popular lot statistics unavailable for preview.');
        }
        return $ids;
    }
    $now = gmdate('Y-m-d H:i:s');
    foreach ($lots as $lot) {
        if ($lot['status'] === 'published' && ($lot['popular_until'] ?? '') > $now) {
            $ids[(int)$lot['id']] = true;
        }
    }
    return $ids;
}
