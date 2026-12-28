<?php
declare(strict_types=1);
/** Real HTTP/session/CSRF + disposable MySQL; refuses all production targets. */
require dirname(__DIR__) . '/private/bootstrap.php';
require_once dirname(__DIR__) . '/private/catalog_popularity_refresh.php';
require_once dirname(__DIR__) . '/private/analytics_control.php';
if (getenv('GITHUB_ACTIONS') !== 'true' || cfg('setup_key') !== 'ci-test-only-nonproduction'
    || (cfg('database')['host'] ?? '') !== '127.0.0.1'
    || db()->query('SELECT DATABASE()')->fetchColumn() !== 'auction_test') {
    throw new RuntimeException('Only isolated localhost CI fixture permitted');
}
$pdo = db();
$jar = tempnam(sys_get_temp_dir(), 'preview-admin-');
$guestJar = tempnam(sys_get_temp_dir(), 'preview-guest-');
$checks = 0;
function preview_check(bool $ok, string $message): void {
    global $checks; $checks++;
    if (!$ok) throw new RuntimeException($message);
    echo "PASS $message\n";
}
function preview_request(string $path, ?array $data = null, bool $guest = false): array {
    global $jar, $guestJar;
    $cookie = $guest ? $guestJar : $jar;
    $headers = [];
    $ch = curl_init('http://localhost:8090' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_COOKIEFILE=>$cookie, CURLOPT_COOKIEJAR=>$cookie, CURLOPT_TIMEOUT=>15,
        CURLOPT_USERAGENT=>'CI genuine browser',
        CURLOPT_HEADERFUNCTION=>static function ($ch, string $line) use (&$headers): int {
            if (str_contains($line, ':')) {
                [$key,$value] = explode(':', $line, 2);
                $headers[strtolower(trim($key))][] = trim($value);
            }
            return strlen($line);
        }]);
    if ($data !== null) curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>http_build_query($data)]);
    $body = curl_exec($ch); $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    if ($body === false) throw new RuntimeException('Local HTTP fixture unavailable');
    return [$status,(string)$body,$headers];
}
function preview_csrf(string $body): string {
    if (!preg_match('/name="csrf" value="([a-f0-9]+)"/', $body, $m)) throw new RuntimeException('Missing CSRF');
    return $m[1];
}
function preview_login(): string {
    [$status,$body] = preview_request('/admin/login.php');
    preview_check($status === 200, 'Local admin login form');
    [$status] = preview_request('/admin/login.php', ['csrf'=>preview_csrf($body),
        'email'=>'ci-admin@example.invalid','password'=>'ci-password-not-a-real-secret']);
    preview_check($status === 303, 'Authenticated preview principal');
    [$status,$body] = preview_request('/admin/index.php');
    preview_check($status === 200 && str_contains($body, 'name="admin_preview_action" value="start"')
        && str_contains($body, 'target="_blank"'), 'Menu provides POST preview in new tab');
    return preview_csrf($body);
}
function preview_views(): int {
    return (int)db()->query('SELECT COALESCE(SUM(views),0) FROM visitor_stats_daily')->fetchColumn();
}
$settingsBefore = settings();
$accountBefore = $pdo->query("SELECT id,password_hash,is_active,role FROM admins WHERE email='ci-admin@example.invalid'")->fetch();
$wasEnabled = analytics_collection_enabled();
try {
    set_analytics_collection_enabled(true);
    if (!$pdo->query("SHOW COLUMNS FROM settings LIKE 'is_site_online'")->fetch()) {
        $pdo->exec("ALTER TABLE settings ADD COLUMN is_site_online TINYINT NOT NULL DEFAULT 1");
    }
    foreach (['database/visitor_stats.sql','database/visitor_stats_aggregates.sql',
              'database/migrations/20261214_visitor_stats_week_totals.sql'] as $fixtureSql) {
        $sql = file_get_contents(dirname(__DIR__).'/'.$fixtureSql);
        $sql = preg_replace('/^\s*--[^\n]*$/m', '', (string)$sql);
        foreach (explode(';', (string)$sql) as $statement) if (trim($statement) !== '') $pdo->exec($statement);
    }
    $pdo->exec("ALTER TABLE admins MODIFY COLUMN role ENUM('administrator','assistant','veilingmeester') NOT NULL DEFAULT 'administrator'");
    $pdo->exec('DELETE FROM visitor_stats_ip_exclusions');
    analytics_ip_set_exclusion($pdo, true);
    $pdo->exec('DELETE FROM visitor_stats_daily');
    $pdo->exec('UPDATE settings SET is_published=0,is_site_online=1 WHERE id=1');
    $insert = $pdo->prepare('INSERT INTO lots (lot_number,title,category,description,details,status) VALUES (?,?,?,?,?,?)');
    foreach ([990101=>'published',990102=>'sold',990103=>'draft'] as $number=>$state) {
        $insert->execute([$number,'Preview fixture '.$state,'Preview CI','','',$state]);
    }

    [$status,$body,$headers] = preview_request('/index.php?admin_preview=1', null, true);
    preview_check($status === 200 && !str_contains($body,'Preview fixture') && !str_contains($body,'ADMINVOORBEELD'), 'Anonymous query cannot reveal hidden lots');
    preview_check(!str_contains(implode(' ', $headers['set-cookie'] ?? []), 'catalog_admin='), 'Ordinary visitor receives no admin session cookie');
    [$status] = preview_request('/kavel.php?nr=990101', null, true);
    preview_check($status === 404, 'Anonymous direct lot remains hidden');
    [$systemGuest] = preview_request('/admin/systeemcheck.php', null, true);
    preview_check($systemGuest === 303, 'Anonymous users must sign in to see system checks');
    [$reportGuest] = preview_request('/admin/statistieken-overzicht.php', null, true);
    preview_check($reportGuest === 303, 'Anonymous users must sign in to see statistics');
    [$status] = preview_request('/index.php', ['admin_preview_action'=>'start','csrf'=>'invalid'], true);
    preview_check($status === 303, 'Anonymous preview POST requires login');

    $csrf = preview_login();
    $statsMonday = (new DateTimeImmutable('today', new DateTimeZone('UTC')))->modify('monday this week');
    $previousMonday = $statsMonday->modify('-1 week')->format('Y-m-d');
    $previousSunday = $statsMonday->modify('-1 day')->format('Y-m-d');
    $historicalMonday = $statsMonday->modify('-10 weeks')->format('Y-m-d');
    $pdo->prepare('INSERT INTO visitor_stats_week_totals VALUES (?,1,5,50,0)')->execute([$previousMonday]);
    $pdo->prepare('INSERT INTO visitor_stats_day_totals VALUES (?,3,27,0)')->execute([$previousSunday]);
    $pdo->prepare("INSERT INTO lot_images (lot_id,path,sort_order)
        SELECT id,'assets/voorbeeld-elise-van-acker-werk-01.webp',2 FROM lots WHERE lot_number=990101")->execute();
    $pdo->prepare("INSERT INTO lot_images (lot_id,path,sort_order)
        SELECT id,'assets/voorbeeld-elise-van-acker-werk-02.webp',1 FROM lots WHERE lot_number=990101")->execute();
    $pdo->prepare('INSERT INTO visitor_stats_week_lot_totals (week_start,lot_id,visitor_days,views)
        SELECT ?,id,1,7 FROM lots WHERE lot_number IN (990101,990102)')->execute([$previousMonday]);
    $pdo->prepare('INSERT INTO visitor_stats_week_lot_totals (week_start,lot_id,visitor_days,views)
        SELECT ?,id,1,100 FROM lots WHERE lot_number=990102')->execute([$historicalMonday]);
    try {
        catalog_popularity_refresh($pdo);
        [$statsStatus, $stats] = preview_request('/admin/statistieken-overzicht.php');
        preg_match('~aria-labelledby="visitor-chart-daily">(.*?)</section>~s', $stats, $dayGraph);
        preg_match('~aria-labelledby="visitor-chart-weekly">(.*?)</section>~s', $stats, $weekGraph);
        preg_match_all('~aria-label="(\d{2}/\d{2}/\d{4}) · Unieke bezoekers:~', $dayGraph[1] ?? '', $dates);
        $utcToday = new DateTimeImmutable('today', new DateTimeZone('UTC'));
        $expectedDates = [];
        for ($offset = 13; $offset >= 0; --$offset) {
            $expectedDates[] = $utcToday->modify("-$offset days")->format('d/m/Y');
        }
        preview_check($statsStatus === 200 && $dates[1] === $expectedDates
            && str_contains($stats, 'id="visitor-chart-daily">Bezoekers per dag — laatste 14 dagen</h2>'),
            'Daily line chart displays fourteen UTC dates in chronological order');
        preview_check(str_contains($dayGraph[1] ?? '', 'visitor-chart-axis-visitors" x="55"')
            && str_contains($dayGraph[1] ?? '', 'visitor-chart-axis-views" x="629"')
            && !str_contains($dayGraph[1] ?? '', '<details'),
            'Visitor counts are on the left and views per visitor are on the right, with values on the chart');
        preview_check(substr_count($weekGraph[1] ?? '', 'class="visitor-chart-period"') === 8
            && substr_count($weekGraph[1] ?? '', '<path class="visitor-chart-line"') === 2
            && str_contains($weekGraph[1] ?? '', $statsMonday->modify('-1 week')->format('d/m/Y')
                . ' – ' . $statsMonday->modify('-1 day')->format('d/m/Y')
                . ' · Bezoekersdagen: 8 · Paginaweergaven per bezoeker: 9,63')
            && !str_contains($weekGraph[1] ?? '', $statsMonday->format('d/m/Y') . ' – '),
            'Weekly tooltip combines both sources and excludes the current week');
        foreach ([4 => 4, 30 => 30, 3 => 8, 31 => 8] as $requestedWeeks => $shownWeeks) {
            [$filteredStatus, $filteredStats] = preview_request('/admin/statistieken-overzicht.php?weken='.$requestedWeeks);
            preg_match('~aria-labelledby="visitor-chart-weekly">(.*?)</section>~s', $filteredStats, $filteredWeek);
            preview_check($filteredStatus === 200
                && substr_count($filteredWeek[1] ?? '', 'class="visitor-chart-period"') === $shownWeeks,
                'Weekly statistics enforce the 4 to 30 week filter: '.$requestedWeeks);
        }
        preview_check(str_contains($stats, 'id="popular-lots-title">Populaire kavels over de laatste 7 dagen</h2>'),
            'The popular lots title shows the default seven-day window');
        preg_match('~Top 10 meest bekeken kavels aller tijden</h2>(.*?)</section>~s', $stats, $topTable);
        preview_check(str_contains($topTable[1] ?? '', 'src="/assets/voorbeeld-elise-van-acker-werk-02.webp"')
            && !str_contains($topTable[1] ?? '', 'voorbeeld-elise-van-acker-werk-01.webp')
            && str_contains($topTable[1] ?? '', 'aria-label="Geen foto"'),
            'Top ten uses the first sorted lot photo and shows a placeholder for a lot without photos');
        preg_match_all('~<tr>\s*<td>(\d+)</td>\s*<td>\d+</td>~', $topTable[1] ?? '', $positions);
        preview_check(str_contains($topTable[1] ?? '', '<th>Positie</th>') && count($positions[1]) >= 2
            && array_map('intval', $positions[1]) === range(1, count($positions[1])),
            'Top ten positions run consecutively in ranking order');
        preview_check(preg_match('~<tr>\s*<td>1</td>\s*<td>990102</td>.*?<td>107</td>\s*</tr>~s', $topTable[1] ?? '') === 1,
            'All-time top ten adds archived views from before the former cutoff and sorts by the combined total');
        [$configStatus, $config] = preview_request('/admin/statistieken.php');
        preview_check($configStatus === 200
            && str_contains($config, 'href="/admin/statistieken.php" aria-current="page">Statistieken config</a><a href="/admin/statistieken-overzicht.php">Statistieken</a>')
            && !str_contains($config, 'id="visitor-chart-weekly"')
            && !str_contains($config, 'id="popular-lots-results"')
            && !str_contains($config, 'class="dashboard-stats"')
            && !str_contains($config, 'Volledige veilingcampagne'),
            'Configuration stays separate and administrator navigation shows configuration followed by reports');
        $periodAction = ['action'=>'set_popularity_period', 'days'=>'14'];
        [$denied] = preview_request('/admin/statistieken.php', ['csrf'=>'invalid']+$periodAction);
        [$stored, , $redirectHeaders] = preview_request('/admin/statistieken.php', ['csrf'=>preview_csrf($config)]+$periodAction);
        [, $config] = preview_request('/admin/statistieken.php');
        preview_check($denied === 403 && $stored === 303
            && str_ends_with($redirectHeaders['location'][0] ?? '', 'statistieken.php#popular-lots-title')
            && str_contains($config, 'value="14" aria-pressed="true"')
            && (int)$pdo->query('SELECT days FROM visitor_stats_popularity_state WHERE id=1')->fetchColumn() === 14,
            'Popularity configuration requires CSRF and persists for the public catalogue');

        [, $previousSelection] = preview_request('/admin/statistieken-overzicht.php');
        preview_check(str_contains($previousSelection, 'Populaire kavels over de laatste 7 dagen</h2>'),
            'The saved selection retains the previous period until a successful refresh');
        catalog_popularity_refresh($pdo);

        foreach (['administrator', 'veilingmeester', 'assistant'] as $role) {
            [, $switchForm] = preview_request('/admin/rol-wissel.php');
            [$switched] = preview_request('/admin/rol-wissel.php', ['csrf'=>preview_csrf($switchForm), 'role'=>$role]);
            [$readStatus, $report] = preview_request('/admin/statistieken-overzicht.php');
            [$writeStatus] = preview_request('/admin/statistieken-overzicht.php', [
                'csrf'=>preview_csrf($report), 'action'=>'set_popularity_period', 'days'=>'7',
            ]);
            [$configStatus] = preview_request('/admin/statistieken.php');
            [$systemStatus, $systemPage] = preview_request('/admin/systeemcheck.php');
            $canViewSystemCheck = $role !== 'assistant';
            preview_check($systemStatus === ($canViewSystemCheck ? 200 : 403)
                && str_contains($report, '>Systeemcheck</a>') === $canViewSystemCheck
                && str_contains($systemPage, '<h1>Systeemcontrole OVHcloud</h1>') === $canViewSystemCheck,
                'System check route and navigation match the effective role: '.$role);
            preview_check($switched === 303 && $readStatus === 200 && $writeStatus === 405
                && $configStatus === ($role === 'administrator' ? 200 : 403)
                && str_contains($report, 'href="/admin/statistieken-overzicht.php" aria-current="page">Statistieken</a>')
                && str_contains($report, 'id="visitor-chart-daily"') && str_contains($report, 'id="visitor-chart-weekly"')
                && str_contains($report, 'id="popular-lots-results"')
                && str_contains($report, 'id="popular-lots-title">Populaire kavels over de laatste 14 dagen</h2>')
                && str_contains($report, 'Top 10 meest bekeken kavels')
                && !str_contains($report, 'name="days"') && !str_contains($report, 'id="ip-exclusion-title"')
                && str_contains($report, '>Statistieken config</a>') === ($role === 'administrator')
                && (int)$pdo->query('SELECT days FROM visitor_stats_popularity_state WHERE id=1')->fetchColumn() === 14,
                'Statistics are read-only and settings remain administrator-only for role: '.$role);
        }
        [, $switchForm] = preview_request('/admin/rol-wissel.php');
        [$restored] = preview_request('/admin/rol-wissel.php', ['csrf'=>preview_csrf($switchForm), 'role'=>'administrator']);
        preview_check($restored === 303, 'Administrator role restored');
        [, $dashboard] = preview_request('/admin/index.php');
        $csrf = preview_csrf($dashboard);
    } finally {
        $pdo->exec('UPDATE visitor_stats_popularity_state SET days=7 WHERE id=1');
        $pdo->prepare('DELETE FROM visitor_stats_week_totals WHERE week_start=?')->execute([$previousMonday]);
        $pdo->prepare('DELETE FROM visitor_stats_week_lot_totals WHERE week_start=? AND lot_id IN
            (SELECT id FROM lots WHERE lot_number IN (990101,990102))')->execute([$previousMonday]);
        $pdo->prepare('DELETE FROM visitor_stats_week_lot_totals WHERE week_start=? AND lot_id IN
            (SELECT id FROM lots WHERE lot_number=990102)')->execute([$historicalMonday]);
        $pdo->prepare('DELETE FROM visitor_stats_day_totals WHERE visit_date=?')->execute([$previousSunday]);
    }
    [$status,$body] = preview_request('/index.php?admin_preview_action=start');
    preview_check($status === 200 && !str_contains($body,'ADMINVOORBEELD') && !str_contains($body,'Preview fixture'), 'Login alone or GET flag cannot enter preview');
    $before = preview_views();
    preview_check($before === 1, 'Only the public home page counts before admin preview');
    [$status] = preview_request('/index.php', ['admin_preview_action'=>'start','csrf'=>'invalid']);
    preview_check($status === 403, 'Missing valid CSRF blocks preview activation');
    [$status] = preview_request('/index.php', ['admin_preview_action'=>'start','csrf'=>$csrf]);
    preview_check($status === 303, 'Valid authenticated CSRF POST starts preview');
    [$status,$body,$headers] = preview_request('/kavels.php');
    preview_check($status === 200 && str_contains($body,'ADMINVOORBEELD')
        && str_contains($body,'Preview fixture published') && str_contains($body,'Preview fixture sold')
        && !str_contains($body,'Preview fixture draft'), 'Preview overrides global toggle but never exposes drafts');
    preview_check(str_contains(implode(' ', $headers['cache-control'] ?? []),'no-store')
        && str_contains(implode(' ', $headers['cache-control'] ?? []),'private')
        && str_contains(implode(' ', $headers['vary'] ?? []),'Cookie')
        && str_contains(implode(' ', $headers['x-robots-tag'] ?? []),'noindex'), 'Preview is private, non-cacheable and non-indexable');
    preview_check(strpos($body,'ADMINVOORBEELD') < strpos($body,'class="site-header'), 'Banner precedes public header');
    $closeCsrf = preview_csrf($body);
    foreach (['/kavel.php?nr=990101','/kavel.php?nr=990102','/privacy.php','/vorige-editie.php',
              '/kavels.php?zoek=Preview&categorie=Preview%20CI','/kavels.php?favorieten=1&nummers=990101'] as $path) {
        [$status,$body] = preview_request($path);
        preview_check($status === 200 && str_contains($body,'ADMINVOORBEELD'), 'Preview survives detail/filter/favorites/privacy navigation');
    }
    [$status] = preview_request('/kavel.php?nr=990103');
    preview_check($status === 404, 'Preview direct draft URL stays forbidden');
    preview_check(preview_views() === $before, 'Preview home/detail/navigation produces no statistics writes');
    preview_check((int)settings()['is_published'] === 0, 'Preview does not publish global settings');
    [$status,$body] = preview_request('/kavels.php', null, true);
    preview_check($status === 200 && !str_contains($body,'ADMINVOORBEELD') && !str_contains($body,'Preview fixture'), 'Concurrent public session remains unaffected');
    preview_check(preview_views() === $before, 'Another session at the same admin IP is also excluded');
    $before = preview_views();
    [$status] = preview_request('/index.php', ['admin_preview_action'=>'stop','csrf'=>'invalid']);
    preview_check($status === 403, 'CSRF also protects closing preview');
    $pdo->exec('UPDATE settings SET is_site_online=0 WHERE id=1');
    [$status,$body] = preview_request('/index.php');
    preview_check($status === 503 && str_contains($body,'Binnenkort online'), 'Preview never bypasses website-offline gate');
    $pdo->exec('UPDATE settings SET is_site_online=1 WHERE id=1');
    [$status] = preview_request('/index.php', ['admin_preview_action'=>'stop','csrf'=>$closeCsrf]);
    preview_check($status === 303, 'Preview can be closed explicitly');
    [$status,$body] = preview_request('/index.php');
    preview_check($status === 200 && !str_contains($body,'ADMINVOORBEELD') && !str_contains($body,'Preview fixture'), 'Closing restores normal public visibility');
    preview_check(preview_views() === $before, 'Closed preview session stays excluded from statistics');

    foreach (['administrator','assistant','veilingmeester'] as $role) {
        $pdo->prepare('UPDATE admins SET role=? WHERE id=?')->execute([$role,$accountBefore['id']]);
        [, $admin] = preview_request('/admin/index.php');
        [$status] = preview_request('/index.php', ['admin_preview_action'=>'start','csrf'=>preview_csrf($admin)]);
        [$viewStatus,$body] = preview_request('/index.php');
        preview_check($status === 303 && $viewStatus === 200 && str_contains($body,'ADMINVOORBEELD'), 'Existing allowed admin role can preview');
    }
    $pdo->prepare("UPDATE admins SET role='administrator',is_active=0 WHERE id=?")->execute([$accountBefore['id']]);
    [$status,$body] = preview_request('/index.php');
    preview_check($status === 303 && !str_contains($body,'Preview fixture'), 'Disabled account immediately loses preview access');
    $pdo->prepare('UPDATE admins SET is_active=1 WHERE id=?')->execute([$accountBefore['id']]);
    $csrf = preview_login();
    preview_request('/index.php', ['admin_preview_action'=>'start','csrf'=>$csrf]);
    $pdo->prepare('UPDATE admins SET password_hash=? WHERE id=?')->execute([password_hash('another-ci-only-password',PASSWORD_DEFAULT),$accountBefore['id']]);
    [$status,$body] = preview_request('/index.php');
    preview_check($status === 303 && !str_contains($body,'Preview fixture'), 'Password revocation invalidates preview credential proof');
    $pdo->prepare('UPDATE admins SET password_hash=? WHERE id=?')->execute([$accountBefore['password_hash'],$accountBefore['id']]);
    $csrf = preview_login();
    preview_request('/index.php', ['admin_preview_action'=>'start','csrf'=>$csrf]);
    [$status] = preview_request('/admin/logout.php', ['csrf'=>$csrf]);
    preview_check($status === 303, 'Logout destroys the preview session');
    $before = preview_views();
    [$status,$body] = preview_request('/index.php');
    preview_check($status === 200 && !str_contains($body,'ADMINVOORBEELD') && preview_views() === $before, 'After logout the stored admin IP remains excluded');
} finally {
    $pdo->prepare('UPDATE settings SET is_published=?,is_site_online=? WHERE id=1')->execute([$settingsBefore['is_published'],$settingsBefore['is_site_online'] ?? 1]);
    $pdo->prepare('UPDATE admins SET password_hash=?,is_active=?,role=? WHERE id=?')->execute([$accountBefore['password_hash'],$accountBefore['is_active'],$accountBefore['role'],$accountBefore['id']]);
    $pdo->exec('DELETE FROM lots WHERE lot_number IN (990101,990102,990103)');
    set_analytics_collection_enabled($wasEnabled);
    foreach ([$jar,$guestJar] as $file) if (is_string($file) && is_file($file)) unlink($file);
}
echo "PASS $checks isolated admin preview HTTP/session/analytics checks\n";
