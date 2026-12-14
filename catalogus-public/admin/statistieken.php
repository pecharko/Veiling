<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/bootstrap.php';
require_auth();
require_no_index();
require_once dirname(__DIR__, 2) . '/private/analytics_control.php';
require_once dirname(__DIR__, 2) . '/private/admin_names.php';
require_once dirname(__DIR__, 2) . '/private/visitor_stats_archive_one_day_experimental.php';
require_once dirname(__DIR__, 2) . '/private/visitor_stats_cron_log.php';
require_once dirname(__DIR__, 2) . '/private/visitor_stats_weekly.php';
require_once dirname(__DIR__, 2) . '/private/catalog_mutex.php';
require_once dirname(__DIR__, 2) . '/private/catalog_popular_lots.php';
require_once dirname(__DIR__, 2) . '/private/photo_overview.php';

// All deletion requires a current authenticated session, a valid CSRF token,
// a server-generated preview token and explicit confirmation in a second POST.
$deleteError = '';
$toggleError = '';
$ipToggleError = '';
$popularPeriodError = '';
$deletePreview = null;
$archivePreview = null;
$weeklyChartWeeks = filter_input(INPUT_GET, 'weken', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 4, 'max_range' => 30, 'default' => 8],
]) ?: 8;
$statisticsQuery = $weeklyChartWeeks === 8 ? [] : ['weken' => $weeklyChartWeeks];
$popularPeriodUrl = url('admin/statistieken.php', $statisticsQuery) . '#popular-lots-title';
if (is_post()) {
    check_csrf();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'set_popularity_period') {
        require_administrator();
        $days = $_POST['days'] ?? null;
        if (!in_array($days, ['7', '14'], true)) {
            $popularPeriodError = 'Kies 7 of 14 dagen.';
        } else {
            try {
                catalog_set_popularity_days(db(), (int)$days);
                flash('Periode voor populaire kavels opgeslagen.');
                header('Location: ' . $popularPeriodUrl, true, 303);
                exit;
            } catch (PDOException $error) {
                $popularPeriodError = 'De periode kon niet worden opgeslagen. Probeer later opnieuw.';
            }
        }
    }
    if ($action === 'toggle_ip_exclusion') {
        require_administrator();
        $enabled = $_POST['enabled'] ?? null;
        if (!is_string($enabled) || !in_array($enabled, ['0','1'], true)) {
            $ipToggleError = 'Ongeldige keuze voor IP-uitsluiting.';
        } else {
            try {
                catalog_lock_for_request(db());
                analytics_ip_set_exclusion(db(), $enabled === '1');
                flash($enabled === '1'
                    ? 'IP-uitsluiting ingeschakeld. Opgeslagen IP-adressen tellen niet mee.'
                    : 'IP-uitsluiting uitgeschakeld. De IP-lijst blijft bewaard.');
                redirect('admin/statistieken.php');
            } catch (Throwable $e) {
                $ipToggleError = 'IP-uitsluiting kon niet worden aangepast. Probeer later opnieuw.';
            }
        }
    }
    if ($action === 'toggle_collection') {
        $enabled = (string)($_POST['enabled'] ?? '');
        if (!in_array($enabled, ['0', '1'], true)) {
            $toggleError = 'Ongeldige keuze voor bezoekersregistratie.';
        } else {
            try {
                set_analytics_collection_enabled($enabled === '1');
                flash($enabled === '1'
                    ? 'Bezoekersregistratie ingeschakeld. Nieuwe bezoeken kunnen weer meetellen.'
                    : 'Bezoekersregistratie uitgeschakeld. Bestaande statistieken blijven bewaard.');
                redirect('admin/statistieken.php');
            } catch (Throwable $exception) {
                error_log('Analytics toggle failed (no visitor data logged).');
                $toggleError = 'Wijzigen mislukt. Controleer de schrijfrechten van de private map.';
            }
        }
    } elseif ($action === 'preview_archive') {
        unset($_SESSION['analytics_archive_pending']);
        try {
            $cutoff = visitor_stats_utc_cutoff();
            $stmt = db()->prepare('SELECT COUNT(*) FROM visitor_stats_daily WHERE visit_date < ?');
            $stmt->execute([$cutoff]);
            $count = (int)$stmt->fetchColumn();
            $token = bin2hex(random_bytes(24));
            $_SESSION['analytics_archive_pending'] = ['token' => $token, 'cutoff' => $cutoff, 'expires' => time() + 300];
            $archivePreview = ['token' => $token, 'cutoff' => $cutoff, 'count' => $count];
        } catch (Throwable $e) {
            $deleteError = 'Kon archivering niet voorbereiden. Controleer of de geautoriseerde aggregatietabellen bestaan.';
        }
    } elseif ($action === 'confirm_archive') {
        $pending = $_SESSION['analytics_archive_pending'] ?? null;
        unset($_SESSION['analytics_archive_pending']);
        if (!is_array($pending) || !is_string($pending['token'] ?? null)
            || !hash_equals($pending['token'], (string)($_POST['preview_token'] ?? ''))
            || (int)($pending['expires'] ?? 0) < time()
            || (string)($_POST['confirmation'] ?? '') !== 'ARCHIVEER') {
            $deleteError = 'Archiveringsbevestiging ongeldig of verlopen.';
        } else {
            try {
                // A bounded web request: the CLI cron remains the 14-day catch-up path.
                // Each day commits independently; do not conceal completed days on later failure.
                $archivedDays = 0;
                $deletedRows = 0;
                try {
                    for ($i = 0; $i < 3; ++$i) {
                        $result = archive_visitor_stats_one_day(db(), (string)$pending['cutoff']);
                        if ($result['days'] === 0) break;
                        $archivedDays += $result['days'];
                        $deletedRows += $result['rows'];
                    }
                } catch (Throwable $e) {
                    error_log('Manual archive batch interrupted; completed_days=' . $archivedDays);
                    $deleteError = 'Archivering onderbroken na ' . $archivedDays
                        . ' verwerkte UTC-dagen (' . $deletedRows
                        . ' records). Eerder voltooide dagen blijven veilig gearchiveerd. Controleer de status voordat je opnieuw start.';
                }
                if ($deleteError === '') {
                    flash($archivedDays === 0
                        ? 'Geen afgesloten dag om te archiveren.'
                        : $deletedRows . ' detailrecords van ' . $archivedDays
                          . ' UTC-dagen veilig samengevat en verwijderd. Maximaal 3 dagen per handmatige start; herhaal indien nodig.');
                    redirect('admin/statistieken.php');
                }
            } catch (Throwable $e) {
                error_log('Manual analytics archive failed; no details logged.');
                $deleteError = 'Archivering gestopt zonder gedeeltelijke wijziging van de lopende dag. Mogelijke oorzaken: een tweede verzoek, te veel records op één dag of een databasefout.';
            }
        }
    } elseif ($action === 'preview_delete') {
        unset($_SESSION['analytics_delete_pending']);
        $scope = (string)($_POST['scope'] ?? '');
        $cutoff = (string)($_POST['cutoff'] ?? '');
        if (!in_array($scope, ['all', 'before'], true)) {
            $deleteError = 'Ongeldige verwijderactie.';
        } elseif ($scope === 'before') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $cutoff, new DateTimeZone('UTC'));
            if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D', $cutoff)
                || !$date || $date->format('Y-m-d') !== $cutoff
                || $cutoff > gmdate('Y-m-d')) {
                $deleteError = 'Kies een geldige UTC-datum, uiterlijk vandaag.';
            }
        }
        if ($deleteError === '') {
            try {
                $pdo = db();
                if ($scope === 'before') {
                    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM visitor_stats_daily WHERE visit_date < ?');
                    $countStmt->execute([$cutoff]);
                    $count = (int)$countStmt->fetchColumn();
                    $extra = $pdo->prepare('SELECT COUNT(*) FROM visitor_stats_day_totals WHERE visit_date < ?');
                    $extra->execute([$cutoff]);
                    $count += (int)$extra->fetchColumn();
                    $weeks = $pdo->prepare('SELECT COUNT(*) FROM visitor_stats_week_totals WHERE week_start <= DATE_SUB(?, INTERVAL 7 DAY)');
                    $weeks->execute([$cutoff]);
                    $count += (int)$weeks->fetchColumn();
                } else {
                    $count = (int)$pdo->query('SELECT COUNT(*) FROM visitor_stats_daily')->fetchColumn();
                    $count += (int)$pdo->query('SELECT COUNT(*) FROM visitor_stats_day_totals')->fetchColumn();
                    $count += (int)$pdo->query('SELECT COUNT(*) FROM visitor_stats_week_totals')->fetchColumn();
                }
                $token = bin2hex(random_bytes(24));
                $_SESSION['analytics_delete_pending'] = [
                    'token' => $token, 'scope' => $scope,
                    'cutoff' => $scope === 'before' ? $cutoff : '',
                    'expires' => time() + 300,
                ];
                $deletePreview = [
                    'token' => $token, 'scope' => $scope,
                    'cutoff' => $scope === 'before' ? $cutoff : '',
                    'count' => $count,
                ];
            } catch (PDOException $exception) {
                $deleteError = 'Kon de statistiekgegevens niet controleren.';
            }
        }
    } elseif ($action === 'confirm_delete') {
        $pending = $_SESSION['analytics_delete_pending'] ?? null;
        unset($_SESSION['analytics_delete_pending']); // One attempt only.
        $token = (string)($_POST['preview_token'] ?? '');
        $phrase = (string)($_POST['confirmation'] ?? '');
        if (!is_array($pending) || !is_string($pending['token'] ?? null)
            || $token === '' || !hash_equals($pending['token'], $token)
            || !is_int($pending['expires'] ?? null) || $pending['expires'] < time()
            || !in_array($pending['scope'] ?? '', ['all', 'before'], true)
            || $phrase !== 'VERWIJDER') {
            $deleteError = 'Bevestiging ongeldig of verlopen. Start opnieuw.';
        } else {
            try {
                $pdo = db();
                // Delete both detailed and aggregated analytics atomically.
                // No TRUNCATE, no dynamic table names, no changes to lots/accounts.
                $analyticsLocked=false;
                catalog_data_lock($pdo,0);$analyticsLocked=true;
                restore_journal_require_clear();
                $pdo->beginTransaction();
                if ($pending['scope'] === 'before') {
                    $cutoff = (string)($pending['cutoff'] ?? '');
                    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $cutoff, new DateTimeZone('UTC'));
                    if (!preg_match('/^\\d{4}-\\d{2}-\\d{2}$/D', $cutoff)
                        || !$date || $date->format('Y-m-d') !== $cutoff
                        || $cutoff > gmdate('Y-m-d')) {
                        throw new RuntimeException('Ongeldige opgeslagen grensdatum.');
                    }
                    $stmt = $pdo->prepare('DELETE FROM visitor_stats_lot_totals WHERE visit_date < ?');
                    $stmt->execute([$cutoff]);
                    $stmt = $pdo->prepare('DELETE FROM visitor_stats_day_totals WHERE visit_date < ?');
                    $stmt->execute([$cutoff]);
                    $deleted = $stmt->rowCount();
                    $stmt = $pdo->prepare('DELETE FROM visitor_stats_daily WHERE visit_date < ?');
                    $stmt->execute([$cutoff]);
                    $deleted += $stmt->rowCount();
                    $stmt = $pdo->prepare('DELETE FROM visitor_stats_week_lot_totals WHERE week_start <= DATE_SUB(?, INTERVAL 7 DAY)');
                    $stmt->execute([$cutoff]);
                    $stmt = $pdo->prepare('DELETE FROM visitor_stats_week_totals WHERE week_start <= DATE_SUB(?, INTERVAL 7 DAY)');
                    $stmt->execute([$cutoff]);
                    $deleted += $stmt->rowCount();
                } else {
                    $pdo->exec('DELETE FROM visitor_stats_week_lot_totals');
                    $deleted = $pdo->exec('DELETE FROM visitor_stats_week_totals');
                    $pdo->exec('DELETE FROM visitor_stats_lot_totals');
                    $deleted += $pdo->exec('DELETE FROM visitor_stats_day_totals');
                    $deleted += $pdo->exec('DELETE FROM visitor_stats_daily');
                }
                $pdo->commit();
                $analyticsLocked=false;catalog_data_unlock($pdo);
                flash((string)$deleted . ' statistiekrecords definitief verwijderd.');
                redirect('admin/statistieken.php');
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('Analytics deletion failed (no sensitive details logged).');
                $deleteError = 'Verwijderen mislukt. Controleer de statistieken en probeer alleen na onderzoek opnieuw.';
            } finally {
                if ($analyticsLocked??false) catalog_data_unlock($pdo);
            }
        }
    } else {
        $deleteError = 'Onbekende actie.';
    }
}

$summary = ['visitors' => 0, 'views' => 0, 'lot_views' => 0];
$todayUtc = visitor_stats_today_utc();
$currentMonday = $todayUtc->modify('monday this week');
$weeklyChartStart = $currentMonday->modify('-' . $weeklyChartWeeks . ' weeks');
$reportStart = $currentMonday->modify('-4 weeks')->format('Y-m-d');
$dailyStart = $todayUtc->modify('-6 days');
$dailyChart = [];
for ($day = $todayUtc; $day >= $dailyStart; $day = $day->modify('-1 day')) {
    $dailyChart[$day->format('Y-m-d')] = ['label' => $day->format('d/m/Y'), 'visitors' => 0, 'views' => 0];
}
$weeklyChart = [];
$top = [];
$popularGroups = [];
$lotCovers = [];
$popularDays = 7;
$popularSplitActive = (int)(settings()['catalog_split_active'] ?? 0) === 1;
$available = true;
$campaign = ['visitors' => 0, 'views' => 0, 'lot_views' => 0];
try {
    $pdo = db();
    // Archived days are stored in totals; live days remain in visitor_stats_daily.
    // These date sets are disjoint because the archive transaction inserts totals
    // and removes the matching raw rows atomically.
    $recent = $pdo->prepare("SELECT COALESCE(SUM(visitors),0) visitors,
      COALESCE(SUM(views),0) views, COALESCE(SUM(lot_views),0) lot_views FROM (
        SELECT visitor_days visitors, views, lot_views FROM visitor_stats_week_totals WHERE week_start >= ?
        UNION ALL
        SELECT visitor_days visitors, views, lot_views FROM visitor_stats_day_totals WHERE visit_date >= ?
        UNION ALL
        SELECT COUNT(DISTINCT visitor_id) visitors, SUM(views) views,
          SUM(CASE WHEN page_kind='lot' THEN views ELSE 0 END) lot_views
        FROM visitor_stats_daily WHERE visit_date >= ? GROUP BY visit_date
      ) recent_days");
    $recent->execute([$reportStart, $reportStart, $reportStart]);
    $summary = $recent->fetch();
    $topLots = $pdo->prepare("SELECT l.id AS lot_id, l.lot_number, l.title, SUM(v.views) views
      FROM (
        SELECT lot_id, views FROM visitor_stats_week_lot_totals WHERE week_start >= ?
        UNION ALL
        SELECT lot_id, views FROM visitor_stats_lot_totals WHERE visit_date >= ?
        UNION ALL
        SELECT lot_id, views FROM visitor_stats_daily WHERE page_kind='lot' AND visit_date >= ?
      ) v INNER JOIN lots l ON l.id=v.lot_id
      GROUP BY l.id, l.lot_number, l.title ORDER BY views DESC, l.lot_number LIMIT 10");
    $topLots->execute([$reportStart, $reportStart, $reportStart]);
    $top = $topLots->fetchAll();
    $popularDays = catalog_popularity_days($pdo);
    $popularGroups = catalog_popular_lots($pdo, $popularSplitActive, $popularDays);
    $rankedLots = array_merge($top, ...array_values($popularGroups));
    $lotIds = array_values(array_unique(array_column($rankedLots, 'lot_id')));
    if ($lotIds) {
        $placeholders = implode(',', array_fill(0, count($lotIds), '?'));
        $covers = $pdo->prepare("SELECT l.id,
            (SELECT li.path FROM lot_images li WHERE li.lot_id=l.id ORDER BY li.sort_order, li.id LIMIT 1)
            FROM lots l WHERE l.id IN ($placeholders)");
        $covers->execute($lotIds);
        $lotCovers = $covers->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    // A single statement reads all tiers consistently while the cron compacts days.
    $periods = $pdo->query("SELECT week_start period_start, 1 weekly, visitor_days visitors, views, lot_views
        FROM visitor_stats_week_totals
        UNION ALL
        SELECT visit_date period_start, 0 weekly, visitor_days, views, lot_views
        FROM visitor_stats_day_totals
        UNION ALL
        SELECT visit_date period_start, 0 weekly, COUNT(DISTINCT visitor_id), SUM(views),
          SUM(CASE WHEN page_kind='lot' THEN views ELSE 0 END)
        FROM visitor_stats_daily GROUP BY visit_date");
    $visitorsByWeek = [];
    $currentMondayKey = $currentMonday->format('Y-m-d');
    $weeklyChartStartKey = $weeklyChartStart->format('Y-m-d');
    foreach ($periods as $row) {
        $date = $row['period_start'];
        $isWeek = (bool)$row['weekly'];
        foreach (array_keys($campaign) as $metric) {
            $campaign[$metric] += (int)$row[$metric];
        }
        if (!$isWeek && isset($dailyChart[$date])) {
            $dailyChart[$date]['visitors'] = (int)$row['visitors'];
            $dailyChart[$date]['views'] = (int)$row['views'];
        }
        if ($date >= $weeklyChartStartKey && $date < $currentMondayKey) {
            $monday = $isWeek ? $date : (new DateTimeImmutable($date, $todayUtc->getTimezone()))
                ->modify('monday this week')->format('Y-m-d');
            $visitorsByWeek[$monday] ??= ['visitors' => 0, 'views' => 0];
            $visitorsByWeek[$monday]['visitors'] += (int)$row['visitors'];
            $visitorsByWeek[$monday]['views'] += (int)$row['views'];
        }
    }
    for ($monday = $currentMonday->modify('-1 week'); $monday >= $weeklyChartStart; $monday = $monday->modify('-1 week')) {
        $week = $monday->format('Y-m-d');
        $weeklyChart[$week] = [
            'label' => $monday->format('d/m/Y') . ' – ' . $monday->modify('+6 days')->format('d/m/Y'),
        ] + ($visitorsByWeek[$week] ?? ['visitors' => 0, 'views' => 0]);
    }

} catch (PDOException $exception) {
    $available = false;
}
$cronRuns = visitor_stats_cron_log_read();
$cronSuccessful = array_slice(array_values(array_filter($cronRuns, static fn(array $run): bool => ($run['status'] ?? '') === 'ok')), 0, 3);
$cronAlerts = array_slice(array_values(array_filter($cronRuns, static fn(array $run): bool => in_array($run['status'] ?? '', ['error', 'limit'], true))), 0, 3);
$collectionEnabled = analytics_collection_enabled();
$ipAvailable = false;
$ipEnabled = true;
$ipAddressesByAdmin = [];
$ipCount = 0;
try {
    $ipEnabled = analytics_ip_exclusion_enabled(db());
    $uniqueAddresses = [];
    $addresses = db()->query('SELECT x.ip_address, x.admin_id, a.name
        FROM visitor_stats_ip_exclusions x JOIN admins a ON a.id=x.admin_id
        ORDER BY x.admin_id,x.created_at DESC,x.ip_address');
    while ($row = $addresses->fetch(PDO::FETCH_ASSOC)) {
        $adminId = (int)$row['admin_id'];
        $ipAddressesByAdmin[$adminId] ??= [
            'name' => admin_name_label($row['name']),
            'addresses' => [],
        ];
        $address = inet_ntop((string)$row['ip_address']);
        $ipAddressesByAdmin[$adminId]['addresses'][] = $address;
        $uniqueAddresses[$address] = true;
    }
    $ipCount = count($uniqueAddresses);
    $ipAvailable = true;
} catch (Throwable $e) { /* No raw address or database details in logs/output. */ }

$visitorCharts = [
    'daily' => ['Bezoekers per dag — laatste 7 dagen', 'Inclusief vandaag (UTC).', $dailyChart],
    'weekly' => ['Bezoekers per week', 'Maandag tot en met zondag (UTC). De huidige week verschijnt zodra die is afgelopen. Bezoekersdagen zijn de optelsom van de dagelijkse unieke bezoekers.', $weeklyChart],
];

$renderCover = static function (?string $cover): void {
    if ($cover !== null && $cover !== ''): ?>
      <img class="dashboard-cover" src="<?=e(url(catalog_overview_photo_path($cover, dirname(__DIR__))))?>" alt="" loading="lazy" width="52" height="52">
    <?php else: ?>
      <span class="dashboard-cover-empty" role="img" aria-label="Geen foto">▧</span>
    <?php endif;
};

admin_top('Bezoekersstatistieken');
?>
<style>
  .visitor-week-filter{display:flex;align-items:center;flex-wrap:wrap;gap:.6rem;margin-bottom:1rem}
  .visitor-week-filter input{width:7ch}
  .popular-period{display:flex;gap:.5rem;flex-wrap:wrap;margin:0 0 1rem}
  .popular-period button{padding:.45rem .8rem;border:1px solid #e8dfd8;border-radius:6px}
  .popular-period button[aria-pressed="true"]{background:#820017;color:#fff;border-color:#820017}
  .visitor-chart{display:block;width:100%;height:auto}
  .visitor-chart-grid{stroke:#d9cec6;stroke-width:1;vector-effect:non-scaling-stroke}
  .visitor-chart-label{fill:#4c5853;font:16px system-ui,sans-serif}
  .visitor-chart-visitors{color:#276356}
  .visitor-chart-axis-views{fill:#98243d}
  .visitor-chart-axis-visitors{fill:#276356}
  .visitor-chart-views .visitor-chart-point{fill:none}
  .visitor-chart-views{color:#98243d}
  .visitor-chart-line{fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round;vector-effect:non-scaling-stroke}
  .visitor-chart-views .visitor-chart-line{stroke-dasharray:6 4}
  .visitor-chart-point{fill:#fff;stroke:currentColor;stroke-width:2;vector-effect:non-scaling-stroke}
  .visitor-chart-legend{display:flex;flex-wrap:wrap;gap:.4rem 1.25rem}
  .visitor-chart-key{display:inline-block;width:1.4rem;margin-right:.35rem;vertical-align:middle;border-top:3px solid currentColor}
  .visitor-chart-key.visitor-chart-views{border-top-style:dashed}
  .visitor-chart-hit{fill:transparent;cursor:crosshair}
  .visitor-chart-tooltip{visibility:hidden;pointer-events:none}
  .visitor-chart-period:hover .visitor-chart-tooltip,.visitor-chart-period:focus .visitor-chart-tooltip{visibility:visible}
  .visitor-chart-tooltip rect{fill:#fff;stroke:#d9cec6}
  .visitor-chart-tooltip text{fill:#23322c;font:16px system-ui,sans-serif}
  .visitor-chart-tooltip-date{font-weight:700}
  @media(max-width:600px){.visitor-chart-label{font-size:20px}}
</style>
<div class="dashboard-modern">
  <section class="dashboard-panel" aria-labelledby="analytics-switch-title">
    <h2 id="analytics-switch-title">Bezoekersregistratie</h2>
    <p><strong>Huidige status: <?= $collectionEnabled ? 'Aan' : 'Uit' ?></strong></p>
    <p><?= $collectionEnabled
      ? 'Nieuwe bezoekers- en kavelweergaven worden geregistreerd.'
      : 'Nieuwe bezoekers- en kavelweergaven worden niet geregistreerd. De bestaande statistieken blijven beschikbaar.' ?></p>
    <?php if ($toggleError !== ''): ?><div class="alert error" role="alert"><?=e($toggleError)?></div><?php endif; ?>
    <form method="post" action="<?=e(url('admin/statistieken.php'))?>">
      <?=csrf_field()?>
      <input type="hidden" name="action" value="toggle_collection">
      <input type="hidden" name="enabled" value="<?= $collectionEnabled ? '0' : '1' ?>">
      <button type="submit" class="<?= $collectionEnabled ? '' : 'primary' ?>"><?= $collectionEnabled ? 'Registratie uitschakelen' : 'Registratie inschakelen' ?></button>
    </form>
    <p><small>Bestaande statistieken blijven bewaard bij uitschakeling.</small></p>
  </section>
  <section class="dashboard-panel" aria-labelledby="ip-exclusion-title">
    <h2 id="ip-exclusion-title">IP-adressen uitsluiten van statistieken</h2>
    <?php if (!$ipAvailable): ?>
      <p role="alert">IP-uitsluiting is tijdelijk niet beschikbaar. Bezoekersregistratie wordt uit voorzorg overgeslagen zolang de uitsluiting niet gecontroleerd kan worden.</p>
    <?php else: ?>
      <p><strong>Huidige status: <?= $ipEnabled ? 'Aan' : 'Uit' ?></strong> · <?=e($ipCount)?> opgeslagen IP-adressen.</p>
    <?php endif; ?>
    <p>Na elke geslaagde login slaan we het IP-adres per account op. Bestaande combinaties worden niet dubbel toegevoegd. Bij verwijdering van een account worden ook de bijbehorende IP-adressen verwijderd. Een IP-adres dat bij een ander account staat, blijft uitgesloten. Bij ingeschakelde uitsluiting telt geen enkel bezoek vanaf deze adressen mee in bezoekers- of kavelstatistieken, ook na uitloggen en vanuit een andere browser. Gebruikers die hetzelfde internetadres delen vallen onder dezelfde uitsluiting.</p>
    <p>Deze functie staat standaard aan. Als IP-uitsluiting uitstaat, komen anonieme bezoeken vanaf opgeslagen IP-adressen weer in aanmerking. De lijst blijft bewaard. Lijst en instelling zitten niet in snapshots en blijven bij herstel behouden.</p>
    <p>Bezoeken vanuit een aangemelde beheerderssessie tellen nooit mee. Test met IP-uitsluiting uit in een privévenster zonder aan te melden.</p>
    <?php if ($ipToggleError !== ''): ?><div class="alert error" role="alert"><?=e($ipToggleError)?></div><?php endif; ?>
    <form method="post" action="<?=e(url('admin/statistieken.php'))?>">
      <?=csrf_field()?>
      <input type="hidden" name="action" value="toggle_ip_exclusion">
      <input type="hidden" name="enabled" value="<?= $ipEnabled ? '0' : '1' ?>">
      <button type="submit" <?= !$ipAvailable ? 'disabled' : '' ?>><?= $ipEnabled ? 'IP-uitsluiting uitschakelen' : 'IP-uitsluiting inschakelen' ?></button>
    </form>
    <?php if ($ipAvailable && $ipAddressesByAdmin): ?>
      <div>
        <?php foreach ($ipAddressesByAdmin as ['name'=>$adminName, 'addresses'=>$addresses]): ?>
          <details>
            <summary><strong><?=e($adminName)?></strong> · <?=e(count($addresses))?> <?=count($addresses) === 1 ? 'IP-adres' : 'IP-adressen'?></summary>
            <ul>
              <?php foreach ($addresses as $address): ?><li><?=e($address)?></li><?php endforeach; ?>
            </ul>
          </details>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
  <p class="dashboard-subtitle">Overzicht van deze week en de vorige vier weken (UTC). Unieke bezoekers zijn daggebonden schattingen: wie op meerdere dagen terugkomt telt opnieuw mee.</p>
  <?php if (!$available): ?>
    <div class="alert error">Statistieken zijn nog niet beschikbaar. Controleer de database-installatie.</div>
  <?php else: ?>
    <div class="dashboard-stats">
      <div class="dashboard-stat"><div><small>UNIEKE BEZOEKERSDAGEN</small><div><strong><?=e((string)$summary['visitors'])?></strong></div></div></div>
      <div class="dashboard-stat"><div><small>PAGINAWEERGAVEN</small><div><strong><?=e((string)$summary['views'])?></strong></div></div></div>
      <div class="dashboard-stat"><div><small>KAVELWEERGAVEN</small><div><strong><?=e((string)$summary['lot_views'])?></strong></div></div></div>
    </div>
    <section class="dashboard-panel"><h2>Volledige veilingcampagne (tot vandaag)</h2>
      <p>Bezoekersdagen: <strong><?=e((string)$campaign['visitors'])?></strong> · Paginaweergaven: <strong><?=e((string)$campaign['views'])?></strong> · Kavelweergaven: <strong><?=e((string)$campaign['lot_views'])?></strong>.</p>
      <p>Dit zijn dagelijkse bezoekersschattingen, niet het aantal unieke personen over alle dagen.</p>
    </section>
    <?php foreach ($visitorCharts as $chart => [$title, $description, $rows]): ?>
      <section class="dashboard-panel" aria-labelledby="visitor-chart-<?=e($chart)?>">
        <h2 id="visitor-chart-<?=e($chart)?>"><?=e($title)?></h2>
        <p><?=e($description)?></p>
        <?php if ($chart === 'weekly'): ?>
          <form class="visitor-week-filter" method="get" action="<?=e(url('admin/statistieken.php#visitor-chart-weekly'))?>">
            <label for="visitor-chart-weeks">Aantal weken</label>
            <input id="visitor-chart-weeks" name="weken" type="number" min="4" max="30" step="1" value="<?= $weeklyChartWeeks ?>" required>
            <button type="submit">Toon weken</button>
          </form>
        <?php endif; ?>
        <?php if ($rows): ?>
          <?php
            $visitorLabel = $chart === 'daily' ? 'Unieke bezoekers' : 'Bezoekersdagen';
            $series = ['visitors' => $visitorLabel, 'views' => 'Paginaweergaven per bezoeker'];
            $rows = array_reverse($rows, true);
            $ratios = array_map(static fn(array $row): ?float =>
                $row['visitors'] > 0 ? $row['views'] / $row['visitors'] : null, $rows);
            $tickSteps = [
                'views' => ceil(max(1, max($ratios)) / 2) / 2,
                'visitors' => (int)ceil(max(1, max(array_column($rows, 'visitors'))) / 4),
            ];
            $xLabels = [];
            $points = ['visitors' => [], 'views' => []];
            $hoverPeriods = [];
            $lastIndex = count($rows) - 1;
            $tickIntervals = min($lastIndex, $chart === 'daily' ? 6 : 3);
            $labelIndices = [0];
            for ($tick = 1; $tick <= $tickIntervals; ++$tick) {
                $labelIndices[] = (int)round($tick * $lastIndex / $tickIntervals);
            }
            $index = 0;
            $spacing = 556 / max(1, $lastIndex);
            foreach ($rows as $start => $values) {
                $x = $lastIndex === 0 ? 342 : 64 + $spacing * $index;
                if (in_array($index, $labelIndices, true)) {
                    $date = new DateTimeImmutable($start, $todayUtc->getTimezone());
                    $xLabels[(int)round($x)] = $date->format($chart === 'daily' ? 'd/m' : 'd/m/y');
                }
                $tooltipY = 214;
                foreach ($series as $metric => $label) {
                    $value = $metric === 'views' ? $ratios[$start] : $values['visitors'];
                    if ($value === null) {
                        $points[$metric][] = null;
                        continue;
                    }
                    $y = (int)round(214 - 192 * $value / (4 * $tickSteps[$metric]));
                    $tooltipY = min($tooltipY, $y);
                    $points[$metric][] = [round($x, 2), $y];
                }
                $hitLeft = max(64, $x - $spacing / 2);
                $hitRight = min(620, $x + $spacing / 2);
                $hoverPeriods[] = [
                    'date' => $values['label'],
                    'visitorText' => $visitorLabel . ': ' . $values['visitors'],
                    'ratioText' => 'Paginaweergaven per bezoeker: ' . ($ratios[$start] === null
                        ? '—' : number_format($ratios[$start], 2, ',', '')),
                    'left' => round($hitLeft, 2),
                    'width' => round($hitRight - $hitLeft, 2),
                    'tooltipX' => (int)($x < 342 ? $x + 12 : $x - 312),
                    'tooltipY' => $tooltipY >= 104 ? $tooltipY - 80 : $tooltipY + 10,
                ];
                ++$index;
            }
          ?>
          <p class="visitor-chart-legend">
            <?php foreach ($series as $metric => $label): ?>
              <span><span class="visitor-chart-key visitor-chart-<?=e($metric)?>" aria-hidden="true"></span><?=e($label)?> (<?= $metric === 'visitors' ? 'linkeras' : 'rechteras' ?>)</span>
            <?php endforeach; ?>
          </p>
          <svg class="visitor-chart" viewBox="0 0 684 256" role="group" aria-labelledby="visitor-chart-<?=e($chart)?> visitor-chart-description-<?=e($chart)?>">
            <desc id="visitor-chart-description-<?=e($chart)?>">Van oud naar nieuw. Links staat het aantal bezoekers of bezoekersdagen, rechts paginaweergaven per bezoeker. Wijs een periode aan om de waarden te zien.</desc>
            <?php for ($tick = 0; $tick <= 4; ++$tick): $y = 214 - 48 * $tick; ?>
              <line class="visitor-chart-grid" x1="64" x2="620" y1="<?= $y ?>" y2="<?= $y ?>"/>
              <text class="visitor-chart-label visitor-chart-axis-visitors" x="55" y="<?= $y ?>" dy=".35em" text-anchor="end"><?= $tick * $tickSteps['visitors'] ?></text>
              <text class="visitor-chart-label visitor-chart-axis-views" x="629" y="<?= $y ?>" dy=".35em"><?=e(rtrim(rtrim(number_format($tick * $tickSteps['views'], 1, ',', ''), '0'), ','))?></text>
            <?php endfor; ?>
            <?php foreach ($xLabels as $x => $label): ?>
              <text class="visitor-chart-label" x="<?= $x ?>" y="242" text-anchor="middle"><?=e($label)?></text>
            <?php endforeach; ?>
            <?php foreach ($points as $metric => $seriesPoints): ?>
              <?php
                $commands = [];
                $pen = 'M';
                foreach ($seriesPoints as $point) {
                    if ($point === null) {
                        $pen = 'M';
                        continue;
                    }
                    $commands[] = $pen . $point[0] . ',' . $point[1];
                    $pen = 'L';
                }
              ?>
              <g class="visitor-chart-<?=e($metric)?>">
                <?php if ($commands): ?><path class="visitor-chart-line" d="<?=e(implode(' ', $commands))?>"/><?php endif; ?>
                <?php foreach (array_filter($seriesPoints) as [$x, $y]): ?>
                  <circle class="visitor-chart-point" cx="<?= $x ?>" cy="<?= $y ?>" r="<?= $metric === 'visitors' ? 3 : 5 ?>"/>
                <?php endforeach; ?>
              </g>
            <?php endforeach; ?>
            <?php foreach ($hoverPeriods as $period): ?>
              <g class="visitor-chart-period" role="img" tabindex="0"
                aria-label="<?=e($period['date'] . ' · ' . $period['visitorText'] . ' · ' . $period['ratioText'])?>">
                <rect class="visitor-chart-hit" x="<?= $period['left'] ?>" y="22" width="<?= $period['width'] ?>" height="192"/>
                <g class="visitor-chart-tooltip" aria-hidden="true" transform="translate(<?= $period['tooltipX'] ?> <?= $period['tooltipY'] ?>)">
                  <rect width="300" height="72" rx="6"/>
                  <text class="visitor-chart-tooltip-date" x="12" y="21"><?=e($period['date'])?></text>
                  <text x="12" y="41"><?=e($period['visitorText'])?></text>
                  <text x="12" y="61"><?=e($period['ratioText'])?></text>
                </g>
              </g>
            <?php endforeach; ?>
          </svg>
        <?php else: ?>
          <p>Nog geen gegevens voor een afgeronde week.</p>
        <?php endif; ?>
      </section>
    <?php endforeach; ?>
    <section class="dashboard-panel" aria-labelledby="popular-lots-title">
      <h2 id="popular-lots-title">Populaire kavels</h2>
      <p id="popular-lots-feedback" role="status"<?= $popularPeriodError === '' ? ' hidden' : ' class="alert error"' ?>><?=e($popularPeriodError)?></p>
      <form class="popular-period" method="post" action="<?=e($popularPeriodUrl)?>" aria-label="Periode populaire kavels">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="set_popularity_period">
        <?php foreach ([7, 14] as $days): ?>
          <button type="submit" name="days" value="<?= $days ?>" aria-pressed="<?= $days === $popularDays ? 'true' : 'false' ?>">Laatste <?= $days ?> dagen</button>
        <?php endforeach; ?>
      </form>
      <div id="popular-lots-results">
        <p>Deze kavels krijgen het label <strong>Populair</strong> op de website. De rangschikking telt kavelweergaven over <?= $popularDays ?> UTC-dagen, inclusief vandaag.</p>
        <?php foreach ($popularGroups as $group => $popularLots): ?>
          <?php if ($popularSplitActive): ?><h3><?=e($group === 'veiling' ? 'Veiling — top 5' : 'Marktplaats — top 5')?></h3><?php endif; ?>
          <div class="dashboard-table-scroll"><table class="dashboard-table">
            <thead><tr><th>Positie</th><th>Kavelnr.</th><th>Foto</th><th>Kavel</th><th>Weergaven</th><th>Label</th></tr></thead>
            <tbody>
            <?php foreach ($popularLots as $rank => $popularLot): ?>
              <tr>
                <td><?= (int)$rank + 1 ?></td>
                <td><?=e((string)$popularLot['lot_number'])?></td>
                <td class="dashboard-cover-cell"><?php $renderCover($lotCovers[$popularLot['lot_id']] ?? null); ?></td>
                <td><a href="<?=e(url('kavel.php', ['nr'=>(int)$popularLot['lot_number']]))?>" target="_blank" rel="noopener noreferrer"><?=e((string)$popularLot['title'])?></a></td>
                <td><?=e((string)$popularLot['total_views'])?></td>
                <td><strong>Populair</strong></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$popularLots): ?><tr><td colspan="6">Nog geen bekeken kavels in deze groep voor de gekozen periode.</td></tr><?php endif; ?>
            </tbody>
          </table></div>
        <?php endforeach; ?>
      </div>
    </section>
    <section class="dashboard-panel"><h2>Top 10 meest bekeken kavels</h2>
      <p>Deze week en de vorige vier weken (UTC).</p>
      <div class="dashboard-table-scroll"><table class="dashboard-table"><thead><tr><th>Nr.</th><th>Foto</th><th>Titel</th><th>Weergaven</th></tr></thead><tbody>
      <?php foreach ($top as $lot): ?>
        <tr>
          <td><?=e((string)$lot['lot_number'])?></td>
          <td class="dashboard-cover-cell"><?php $renderCover($lotCovers[$lot['lot_id']] ?? null); ?></td>
          <td><?=e($lot['title'])?></td>
          <td><?=e((string)$lot['views'])?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$top): ?><tr><td colspan="4">Nog geen kavelweergaven.</td></tr><?php endif; ?>
      </tbody></table></div>
    </section>
  <?php endif; ?>
  <section class="dashboard-panel" aria-labelledby="analytics-cron-title">
    <h2 id="analytics-cron-title">Automatische archivering — cronlog</h2>
    <p>De drie recentste geslaagde uitvoeringen en maximaal drie uitvoeringen met een fout of waarschuwing, uit de laatste 30 geregistreerde runs (UTC). Een waarschuwing betekent dat de inhaallimiet van 14 dagen bereikt is. Een ontbrekend log bewijst niet dat de cronjob niet actief is.</p>
    <?php if (!$cronRuns): ?>
      <p>Nog geen geregistreerde cronuitvoeringen. Controleer of de geplande taak actief is en of de private map schrijfbaar is.</p>
    <?php else: ?>
      <h3>Laatste 3 geslaagde uitvoeringen</h3>
      <div class="dashboard-table-scroll"><table class="dashboard-table">
        <thead><tr><th>Uitgevoerd (UTC)</th><th>Resultaat</th><th>Verwijderde records</th><th>Gearchiveerde dagen</th><th>Paginaweergaven</th></tr></thead>
        <tbody>
        <?php foreach ($cronSuccessful as $run): ?>
          <tr>
            <td><?=e((string)$run['finished_utc'])?></td>
            <td>Geslaagd</td>
            <td><?=e((string)$run['rows_deleted'])?></td>
            <td><?=e((string)($run['days_archived'] ?? 0))?></td>
            <td><?=e((string)($run['views_archived'] ?? 0))?></td>
          </tr>
        <?php endforeach; ?>
        <?php if (!$cronSuccessful): ?><tr><td colspan="5">Geen geslaagde uitvoeringen in de beschikbare loghistoriek.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
      <h3>Laatste 3 fouten of waarschuwingen</h3>
      <?php if (!$cronAlerts): ?>
        <p>Geen fouten of waarschuwingen in de beschikbare loghistoriek.</p>
      <?php else: ?>
        <div class="dashboard-table-scroll"><table class="dashboard-table">
          <thead><tr><th>Uitgevoerd (UTC)</th><th>Resultaat</th><th>Verwijderde records</th><th>Gearchiveerde dagen</th><th>Foutcategorie</th></tr></thead>
          <tbody>
          <?php foreach ($cronAlerts as $run): ?>
            <tr>
              <td><?=e((string)$run['finished_utc'])?></td>
              <td><?=e($run['status'] === 'limit' ? 'Waarschuwing: inhaallimiet bereikt' : 'Fout')?></td>
              <td><?=e((string)$run['rows_deleted'])?></td>
              <td><?=e((string)($run['days_archived'] ?? 0))?></td>
              <td><?=e((string)($run['error_type'] ?? '—'))?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    <?php endif; ?>
  </section>
  <section class="dashboard-panel" aria-labelledby="analytics-archive-title">
    <h2 id="analytics-archive-title">Handmatige archivering starten</h2>
    <p>Start de archivering onmiddellijk vanuit de adminpagina. Per bevestiging worden maximaal 3 afgesloten UTC-dagen ouder dan 3 dagen verwerkt, met maximaal 20.000 records per dag. Elke dag wordt binnen een eigen transactie samengevat voordat detailrecords worden verwijderd. De dagelijkse OVH-cron blijft onafhankelijk actief.</p>
    <?php if ($archivePreview !== null): ?>
      <p><strong><?=e((string)$archivePreview['count'])?></strong> historische detailrecords vóór <?=e($archivePreview['cutoff'])?> (UTC) komen in totaal in aanmerking. Per bevestiging worden maximaal 3 oudste dagen verwerkt (maximaal 20.000 records per dag).</p>
      <form method="post" action="<?=e(url('admin/statistieken.php'))?>" onsubmit="return confirm('Archiveren en detailcodes definitief wissen?');">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="confirm_archive">
        <input type="hidden" name="preview_token" value="<?=e($archivePreview['token'])?>">
        <label for="analytics-archive-confirm">Typ ARCHIVEER ter bevestiging</label>
        <input id="analytics-archive-confirm" name="confirmation" required autocomplete="off">
        <button type="submit" class="primary">Archivering nu starten</button>
        <a href="<?=e(url('admin/statistieken.php'))?>">Annuleren</a>
      </form>
    <?php else: ?>
      <form method="post" action="<?=e(url('admin/statistieken.php'))?>">
        <?=csrf_field()?>
        <input type="hidden" name="action" value="preview_archive">
        <button type="submit" <?=!$available?'disabled':''?>>Handmatige archivering voorbereiden</button>
      </form>
    <?php endif; ?>
  </section>
  <section class="dashboard-panel" aria-labelledby="analytics-delete-title">
    <h2 id="analytics-delete-title">Statistiekgegevens handmatig verwijderen</h2>
    <p>De dagelijkse archivering bewaart alleen voor de laatste 15 UTC-dagen afzonderlijke dagwaarden. Oudere tellingen blijven beschikbaar als weektotalen. Met de formulieren hieronder wis je statistiekgegevens definitief. De data-only snapshots bevatten deze statistieken niet.</p>
    <?php if ($deleteError !== ''): ?><div class="alert error" role="alert"><?=e($deleteError)?></div><?php endif; ?>
    <?php if ($deletePreview !== null): ?>
      <div class="alert" role="status">
        <strong>Controle vóór verwijderen</strong>
        <p><?=e((string)$deletePreview['count'])?> records gevonden voor
          <?= $deletePreview['scope'] === 'all' ? 'alle bezoekersstatistieken' : 'datums strikt vóór ' . e($deletePreview['cutoff']) . ' (UTC)' ?>.
          Het aantal kan bij gelijktijdige bezoekers nog veranderen.</p>
        <form method="post" action="<?=e(url('admin/statistieken.php'))?>" onsubmit="return confirm('Definitief statistiekrecords verwijderen? Dit kan niet ongedaan worden gemaakt.');">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="confirm_delete">
          <input type="hidden" name="preview_token" value="<?=e($deletePreview['token'])?>">
          <label for="analytics-confirm">Typ VERWIJDER om definitief te bevestigen</label>
          <input id="analytics-confirm" name="confirmation" required autocomplete="off" placeholder="VERWIJDER">
          <button type="submit" class="primary">Definitief verwijderen</button>
          <a href="<?=e(url('admin/statistieken.php'))?>">Annuleren</a>
        </form>
      </div>
    <?php else: ?>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:20px">
        <form method="post" action="<?=e(url('admin/statistieken.php'))?>">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="preview_delete">
          <input type="hidden" name="scope" value="before">
          <h3>Verwijder alles vóór een datum</h3>
          <p>Daggegevens worden verwijderd tot aan de gekozen datum (UTC). Weektotalen worden alleen verwijderd als de hele week vóór die datum valt.</p>
          <label for="analytics-before">Grensdatum</label>
          <input id="analytics-before" type="date" name="cutoff" required max="<?=e(gmdate('Y-m-d'))?>">
          <button type="submit" <?=!$available?'disabled':''?>>Bekijk te verwijderen records</button>
        </form>
        <form method="post" action="<?=e(url('admin/statistieken.php'))?>">
          <?=csrf_field()?>
          <input type="hidden" name="action" value="preview_delete">
          <input type="hidden" name="scope" value="all">
          <h3>Verwijder alle statistieken</h3>
          <p>Wist alle geregistreerde bezoekers- en kavelweergaven, ongeacht datum.</p>
          <button type="submit" <?=!$available?'disabled':''?>>Bekijk volledige verwijdering</button>
        </form>
      </div>
    <?php endif; ?>
  </section>
</div>
<script>
  (() => {
    const form = document.querySelector('.popular-period');
    if (!form) return;
    const results = document.getElementById('popular-lots-results');
    const feedback = document.getElementById('popular-lots-feedback');

    form.addEventListener('submit', async (event) => {
      if (!event.submitter) return;
      event.preventDefault();
      if (form.getAttribute('aria-busy') === 'true') return;
      form.setAttribute('aria-busy', 'true');
      feedback.hidden = true;

      try {
        const data = new FormData(form);
        data.set('days', event.submitter.value);
        const response = await fetch(form.getAttribute('action'), {
          method: 'POST',
          body: new URLSearchParams(data)
        });
        if (!response.ok) throw new Error('Popularity response was unavailable');

        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const errorMessage = page.getElementById('popular-lots-feedback')?.textContent.trim();
        const selected = page.querySelector('.popular-period button[aria-pressed="true"]');
        const updatedResults = page.getElementById('popular-lots-results');
        if (errorMessage || !selected || !updatedResults) {
          throw new Error(errorMessage || 'De periode kon niet worden bevestigd.');
        }

        for (const button of form.querySelectorAll('button[name="days"]')) {
          button.setAttribute('aria-pressed', String(button.value === selected.value));
        }
        results.replaceChildren(...updatedResults.childNodes);
      } catch {
        feedback.textContent = 'De wijziging kon niet worden bevestigd. Vernieuw de pagina om de opgeslagen periode te zien.';
        feedback.hidden = false;
      } finally {
        form.removeAttribute('aria-busy');
      }
    });
  })();
</script>
<?php admin_bottom(); ?>
