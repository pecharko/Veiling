<?php
declare(strict_types=1);

require_once __DIR__ . '/analytics_control.php';
require_once __DIR__ . '/catalog_mutex.php';
require_once __DIR__ . '/restore_journal.php';

/** A public view must leave the admin inactivity clock untouched. */
function visitor_stats_exclude_admin_session(): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE && !isset($_COOKIE['catalog_admin'])) return false;
    if (!admin_preview_session_present()) return false;
    $adminId = $_SESSION['admin_id'] ?? null;
    $lastActivity = $_SESSION['admin_last_activity_at'] ?? null;
    return is_int($adminId) && $adminId > 0
        && !admin_idle_expired(is_int($lastActivity) ? $lastActivity : null, time())
        && admin_session_credentials_valid($adminId);
}

function track_catalog_view(?int $lotId = null): void
{
    if (!analytics_collection_enabled()) return;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return;
    if (($_SERVER['HTTP_DNT'] ?? '') === '1') return;
    $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($agent === '' || preg_match('/bot|crawl|spider|preview|headless/i', $agent)) return;
    $secret = cfg('analytics_secret');
    if (!is_string($secret) || strlen($secret) < 32) return;
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) return;
    $day = gmdate('Y-m-d');
    $locked = false;
    $started = false;
    try {
        $pdo = db();
        if ($pdo->inTransaction()) return; // Never commit or roll back a caller's transaction.
        if (visitor_stats_exclude_admin_session()) return;
        catalog_data_lock($pdo, 0);
        $locked = true;
        restore_journal_require_clear();
        if (analytics_ip_is_excluded($pdo)) return; // Before HMAC and INSERT, for every session at this IP.
        $identifier = hash_hmac('sha256', $day . ':' . $ip . ':' . $agent, $secret, true);
        $pdo->beginTransaction();
        $started = true;
        $stmt = $pdo->prepare('INSERT INTO visitor_stats_daily (visit_date, visitor_id, page_kind, lot_id, views) VALUES (?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE views = views + 1');
        $stmt->execute([$day, $identifier, $lotId === null ? 'home' : 'lot', $lotId ?? 0]);
        $pdo->commit();
        $started = false;
    } catch (Throwable $exception) {
        try { if ($started && $pdo->inTransaction()) $pdo->rollBack(); }
        catch (Throwable $rollbackError) { error_log('Analytics rollback could not be confirmed.'); }
        error_log('Analytics unavailable (no visitor details logged).');
    } finally {
        if ($locked) {
            try { catalog_data_unlock($pdo); }
            catch (Throwable $e) { error_log('Analytics lock release failed.'); }
        }
    }
}
