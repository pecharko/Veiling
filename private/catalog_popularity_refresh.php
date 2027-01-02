<?php
declare(strict_types=1);
require_once __DIR__ . '/catalog_popular_lots.php';
require_once __DIR__ . '/catalog_mutex.php';

const CATALOG_POPULAR_VALID_HOURS = 4;
const CATALOG_POPULAR_LATE_SECONDS = 7200;

/** @return array<string,int> Number of committed labels by catalog section. */
function catalog_popularity_refresh(PDO $pdo): array {
    catalog_data_lock($pdo, 0);
    try {
        restore_journal_require_clear();
        $pdo->exec("UPDATE catalog_popularity_refresh SET last_attempt_at=UTC_TIMESTAMP(), last_attempt_status='running' WHERE id=1");
        $pdo->beginTransaction();
        $split = (bool)$pdo->query('SELECT catalog_split_active FROM settings WHERE id=1')->fetchColumn();
        $days = catalog_popularity_days($pdo);
        $groups = catalog_popular_lots($pdo, $split, $days);
        $success = (string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        $expires = (new DateTimeImmutable($success, new DateTimeZone('UTC')))
            ->modify('+' . CATALOG_POPULAR_VALID_HOURS . ' hours')->format('Y-m-d H:i:s');
        $pdo->exec('UPDATE lots SET popular_until=NULL, popular_views=NULL, updated_at=updated_at WHERE popular_until IS NOT NULL');
        $award = $pdo->prepare('UPDATE lots SET popular_until=?, popular_views=?, updated_at=updated_at WHERE id=?');
        foreach (array_merge(...array_values($groups)) as $lot) {
            $award->execute([$expires, $lot['total_views'], $lot['lot_id']]);
        }
        $pdo->prepare("UPDATE catalog_popularity_refresh SET last_success_at=?, last_attempt_status='success', split_active=?, days=? WHERE id=1")
            ->execute([$success, (int)$split, $days]);
        $pdo->commit();
        return array_map('count', $groups);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        try {
            $pdo->exec("UPDATE catalog_popularity_refresh SET last_attempt_at=UTC_TIMESTAMP(), last_attempt_status='failed' WHERE id=1");
        } catch (PDOException) {
            // The unchanging last success will also surface an overdue run.
        }
        throw $error;
    } finally {
        catalog_data_unlock($pdo);
    }
}

function catalog_popularity_clear(PDO $pdo): void {
    try {
        $pdo->exec('UPDATE catalog_popularity_refresh SET last_success_at=NULL, last_attempt_at=NULL, last_attempt_status=NULL WHERE id=1');
        $pdo->exec('UPDATE lots SET popular_until=NULL, popular_views=NULL, updated_at=updated_at WHERE popular_until IS NOT NULL');
    } catch (PDOException $error) {
        if ((string)$error->getCode() !== '42S02') throw $error;
    }
}

function catalog_popularity_health(PDO $pdo): array {
    $state = $pdo->query('SELECT *, TIMESTAMPDIFF(SECOND,last_success_at,UTC_TIMESTAMP()) AS age FROM catalog_popularity_refresh WHERE id=1')->fetch();
    $age = $state['age'] ?? null;
    return [
        'last_success_at'=>$state['last_success_at'] ?? null,
        'visible'=>$age !== null && $age >= 0 && $age < CATALOG_POPULAR_VALID_HOURS * 3600,
        'healthy'=>$age !== null && $age >= 0 && $age <= CATALOG_POPULAR_LATE_SECONDS
            && ($state['last_attempt_status'] ?? null) !== 'failed',
        'failed'=>($state['last_attempt_status'] ?? null) === 'failed',
    ];
}

function catalog_popularity_report(PDO $pdo): array {
    $rows = $pdo->query("SELECT p.last_success_at, p.split_active, p.days, l.id AS lot_id, l.lot_number, l.title,
        l.sale_location, l.popular_views AS total_views
        FROM catalog_popularity_refresh p
        LEFT JOIN lots l ON l.popular_until=DATE_ADD(p.last_success_at, INTERVAL ".CATALOG_POPULAR_VALID_HOURS." HOUR)
            AND l.popular_until>UTC_TIMESTAMP() AND l.status='published'
        WHERE p.id=1 ORDER BY l.popular_views DESC, l.id ASC")->fetchAll();
    $state = $rows[0] ?? [];
    $split = (bool)($state['split_active'] ?? false);
    $groups = $split ? ['veiling'=>[], 'markt'=>[]] : ['alle'=>[]];
    foreach ($rows as $row) {
        if ($row['lot_id'] !== null) $groups[$split ? $row['sale_location'] : 'alle'][] = $row;
    }
    return [$groups, $split, isset($state['last_success_at']) ? (int)$state['days'] : null, $state['last_success_at'] ?? null];
}
