<?php
declare(strict_types=1);
/** Actual HTTP, separate source IPs, auth/CSRF and isolated MySQL. */
require dirname(__DIR__).'/private/bootstrap.php';
require_once dirname(__DIR__) . '/private/catalog_popularity_refresh.php';
require_once dirname(__DIR__).'/private/analytics_control.php';
if (getenv('GITHUB_ACTIONS') !== 'true' || cfg('setup_key') !== 'ci-test-only-nonproduction'
    || (cfg('database')['host'] ?? '') !== '127.0.0.1'
    || db()->query('SELECT DATABASE()')->fetchColumn() !== 'auction_test') {
    throw new RuntimeException('Only disposable localhost CI permitted');
}
$pdo=db();$jars=[];$checks=0;
function ip_check(bool $ok,string $message): void {
    global $checks;if (!$ok) throw new RuntimeException($message);$checks++;echo "PASS $message\n";
}
function ip_http(string $path,?array $data=null,string $ip='127.0.0.2',string $session='admin'): array {
    global $jars;
    if (!isset($jars[$session])) $jars[$session]=tempnam(sys_get_temp_dir(),'ip-ci-');
    $ch=curl_init('http://127.0.0.1:8091'.$path);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_COOKIEFILE=>$jars[$session],CURLOPT_COOKIEJAR=>$jars[$session],CURLOPT_INTERFACE=>$ip,
        CURLOPT_USERAGENT=>'CI genuine browser',CURLOPT_TIMEOUT=>15,
        CURLOPT_HTTPHEADER=>['X-Forwarded-For: 203.0.113.44','X-Real-IP: 203.0.113.45']]);
    if ($data!==null) curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($data)]);
    $body=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
    if ($body===false) throw new RuntimeException('Local IP HTTP fixture unavailable');
    return [$status,(string)$body];
}
function ip_csrf(string $html): string {
    if (!preg_match('/name="csrf" value="([a-f0-9]+)"/',$html,$m)) throw new RuntimeException('Missing form CSRF');
    return $m[1];
}
function ip_login(string $ip='127.0.0.2',string $session='admin',string $email='ci-admin@example.invalid',string $password='ci-password-not-a-real-secret'): int {
    [, $form]=ip_http('/admin/login.php',null,$ip,$session);
    [$status]=ip_http('/admin/login.php',['csrf'=>ip_csrf($form),'email'=>$email,'password'=>$password],$ip,$session);
    return $status;
}
function ip_rows(): int {return (int)db()->query('SELECT COUNT(*) FROM visitor_stats_ip_exclusions')->fetchColumn();}
function ip_views(string $table='visitor_stats_daily'): int {return (int)db()->query('SELECT COALESCE(SUM(views),0) FROM '.$table)->fetchColumn();}
$oldPublished=settings()['is_published'];$enabledBefore=analytics_collection_enabled();
$adminId=(int)$pdo->query("SELECT id FROM admins WHERE email='ci-admin@example.invalid'")->fetchColumn();
$assistantId=0;$lotId=0;$extraLotIds=[];
try {
    set_analytics_collection_enabled(true);
    analytics_ip_set_exclusion($pdo,true);$pdo->exec('DELETE FROM visitor_stats_ip_exclusions');
    $pdo->exec('UPDATE settings SET is_published=1 WHERE id=1');
    $pdo->prepare("INSERT INTO lots(lot_number,title,category,description,details,status) VALUES (999111,'IP fixture','CI','','','published')")->execute();
    $lotId=(int)$pdo->lastInsertId();
    // With three published lots the visited fixture can qualify for one label.
    $addUnviewedLot=$pdo->prepare("INSERT INTO lots(lot_number,title,category,description,details,status) VALUES (?,'Unviewed IP fixture','CI','','','published')");
    foreach ([999112,999113] as $number) {
        $addUnviewedLot->execute([$number]);
        $extraLotIds[]=(int)$pdo->lastInsertId();
    }
    ip_check(analytics_ip_exclusion_enabled($pdo),'Exclusion enabled before first login');
    ip_check(ip_login('127.0.0.2','bad','ci-admin@example.invalid','wrong')===200 && ip_rows()===0,'Failed login never stores an IP/admin pair');
    ip_check(ip_login()===303 && ip_rows()===1,'Successful login immediately stores address before any preview click');
    $row=$pdo->query('SELECT ip_address,admin_id,created_at FROM visitor_stats_ip_exclusions')->fetch();
    ip_check($row['ip_address']===analytics_ip_key('127.0.0.2') && (int)$row['admin_id']===$adminId,'Stored address is server REMOTE_ADDR with correct admin ID; spoofed headers ignored');
    [, $page]=ip_http('/admin/index.php');$csrf=ip_csrf($page);
    ip_http('/admin/logout.php',['csrf'=>$csrf]);
    ip_check(ip_login()===303 && ip_rows()===1 && $pdo->query('SELECT created_at FROM visitor_stats_ip_exclusions')->fetchColumn()===$row['created_at'],'Repeated login leaves existing pair unchanged');
    ip_check(ip_login('127.0.0.4','moved')===303 && ip_rows()===2,'New IP for same administrator is added while old address remains');
    $pdo->prepare("INSERT INTO admins(name,email,password_hash,is_active,role) VALUES ('CI IP assistant','ci-ip-assistant@example.invalid',?,1,'assistant')")
        ->execute([password_hash('ci-password-not-a-real-secret',PASSWORD_DEFAULT)]);
    $assistantId=(int)$pdo->lastInsertId();
    ip_check(ip_login('127.0.0.2','assistant','ci-ip-assistant@example.invalid')===303 && ip_rows()===3,'Two administrators sharing one address retain separate admin IDs');
    $before=ip_views();
    ip_http('/index.php');ip_http('/kavel.php?nr=999111');
    ip_http('/index.php',null,'127.0.0.2','anonymous-same-ip');
    ip_check(ip_views()===$before,'Known IP suppresses home and lot views across anonymous sessions');
    ip_http('/index.php',null,'127.0.0.3','guest');
    ip_check(ip_views()===$before+1,'Unknown location does not block eligible public traffic');
    [$status]=ip_http('/admin/statistieken.php',['action'=>'toggle_ip_exclusion','enabled'=>'0','csrf'=>'invalid']);
    ip_check($status===403 && analytics_ip_exclusion_enabled($pdo),'CSRF blocks switch mutations');
    [$status]=ip_http('/admin/statistieken.php',['action'=>'toggle_ip_exclusion','enabled'=>'0','csrf'=>'invalid'],'127.0.0.2','assistant');
    ip_check($status===403 && analytics_ip_exclusion_enabled($pdo),'Assistant cannot change administrator statistics switch');
    [, $page]=ip_http('/admin/statistieken.php');$csrf=ip_csrf($page);
    ip_check(str_contains($page,'IP-adressen uitsluiten'),'Statistics module shows exclusion control');
    $extras=[];
    $add=$pdo->prepare('INSERT INTO visitor_stats_ip_exclusions (ip_address,admin_id) VALUES (?,?)');
    $missingId=(int)$pdo->query('SELECT COALESCE(MAX(id),0)+1 FROM admins')->fetchColumn();
    $missingAddress=analytics_ip_key('192.0.2.222');
    $names=$pdo->prepare('SELECT name FROM admins WHERE id=?');
    $names->execute([$adminId]);
    $adminName=trim((string)$names->fetchColumn()) ?: 'Naam nog niet ingevuld';
    try {
        for ($i=1; $i<=51; ++$i) {
            $address=analytics_ip_key('192.0.2.'.$i);
            $add->execute([$address,$adminId]);
            $extras[]=$address;
        }
        $add->execute([$missingAddress,$missingId]);
        [$status,$groupedPage]=ip_http('/admin/statistieken.php');
        preg_match_all('~<details>\s*<summary><strong>([^<]+)</strong>[^<]*</summary>\s*<ul>(.*?)</ul>\s*</details>~s',$groupedPage,$groups,PREG_SET_ORDER);
        $lists=array_column($groups,2,1);
        $owned=$lists[e($adminName)]??'';
        $shared=$lists['CI IP assistant']??'';
        ip_check($status===200 && count($lists)===2 && substr_count($owned,'<li>')===53
            && str_contains($owned,'<li>192.0.2.51</li>') && str_contains($owned,'<li>127.0.0.2</li>')
            && str_contains($owned,'<li>127.0.0.4</li>') && substr_count($shared,'<li>')===1
            && str_contains($shared,'<li>127.0.0.2</li>'),'Closed dropdowns show account names and all addresses, even beyond 50');
        $_SERVER['REMOTE_ADDR']='192.0.2.222';
        ip_check(!str_contains($groupedPage,'192.0.2.222') && !analytics_ip_is_excluded($pdo),
            'Legacy orphaned addresses are hidden and no longer exclude visitors');
        ip_check(!str_contains($groupedPage,'GeoLite2'), 'Statistics has no GeoLite2 controls');
    } finally {
        $remove=$pdo->prepare('DELETE FROM visitor_stats_ip_exclusions WHERE ip_address=? AND admin_id=?');
        foreach ($extras as $address) $remove->execute([$address,$adminId]);
        $remove->execute([$missingAddress,$missingId]);
    }
    [$status,$page]=ip_http('/admin/statistieken.php',['action'=>'toggle_ip_exclusion','enabled'=>['0'],'csrf'=>$csrf]);
    ip_check($status===200 && analytics_ip_exclusion_enabled($pdo) && str_contains($page,'Ongeldige keuze voor IP-uitsluiting'),'Malformed switch value cannot change state');
    [$status]=ip_http('/admin/statistieken.php',['action'=>'toggle_ip_exclusion','enabled'=>'0','csrf'=>$csrf]);
    ip_check($status===303 && !analytics_ip_exclusion_enabled($pdo) && ip_rows()===3,'Disabling preserves every address/admin pair');
    ip_http('/index.php',['admin_preview_action'=>'start','csrf'=>$csrf]);
    $before=ip_views();
    [, $page]=ip_http('/index.php');ip_http('/kavel.php?nr=999111');
    ip_check(ip_views()===$before && str_contains($page,'Statistieken kunnen worden verzameld'),'Active admin still excluded while the IP exclusion switch is off');
    [$status] = ip_http('/kavel.php?nr=999111', null, '127.0.0.2', 'anonymous-popularity-test');
    catalog_popularity_refresh($pdo);
    [$statsStatus, $statsPage] = ip_http('/admin/statistieken-overzicht.php');
    preg_match('~id="popular-lots-results">(.*?)</section>~s', $statsPage, $ranking);
    [, $statsConfig] = ip_http('/admin/statistieken.php');
    ip_check($status === 200 && ip_views() === $before + 1 && $statsStatus === 200
        && str_contains($ranking[1] ?? '', '<td>IP fixture</td>')
        && !str_contains($ranking[1] ?? '', 'kavel.php?nr=999111')
        && !str_contains($ranking[1] ?? '', '<th>Label</th>')
        && str_contains($ranking[1] ?? '', 'aria-label="Geen foto"')
        && str_contains($statsConfig, 'Bezoeken vanuit een aangemelde beheerderssessie tellen nooit mee.'),
        'With IP exclusion off, a signed-out visit from the same IP enters the seven-day ranking');
    $addPhoto = $pdo->prepare('INSERT INTO lot_images (lot_id,path,sort_order) VALUES (?,?,?)');
    $addPhoto->execute([$lotId, 'assets/voorbeeld-elise-van-acker-werk-01.webp', 2]);
    $addPhoto->execute([$lotId, 'assets/voorbeeld-elise-van-acker-werk-02.webp', 1]);
    [$statsStatus, $statsPage] = ip_http('/admin/statistieken-overzicht.php');
    preg_match('~id="popular-lots-results">(.*?)</section>~s', $statsPage, $ranking);
    ip_check($statsStatus === 200
        && str_contains($ranking[1] ?? '', 'src="/assets/voorbeeld-elise-van-acker-werk-02.webp"')
        && !str_contains($ranking[1] ?? '', 'voorbeeld-elise-van-acker-werk-01.webp'),
        'Popular lots display the first photo by sort order');
    ip_check(ip_login('127.0.0.5','off-login')===303 && ip_rows()===4,'Login continues registering addresses while exclusion is off');
    [$status]=ip_http('/admin/statistieken.php',['action'=>'toggle_ip_exclusion','enabled'=>'1','csrf'=>$csrf]);
    ip_check($status===303 && analytics_ip_exclusion_enabled($pdo) && ip_rows()===4,'Re-enabling reuses the complete preserved list');
    $before=ip_views();ip_http('/index.php');ip_http('/index.php',null,'127.0.0.5','off-login');
    ip_check(ip_views()===$before,'Re-enabled exclusions apply to both old and newly retained addresses');
    ip_http('/index.php',['admin_preview_action'=>'start','csrf'=>$csrf],'127.0.0.6');
    ip_check(ip_rows()===4,'Preview click from changed network never registers or changes an IP');
    $before=ip_views();ip_http('/index.php',null,'127.0.0.6');
    ip_check(ip_views()===$before,'Admin remains excluded on a new IP in an active preview session');
    ip_check(ip_login('127.0.0.8','assistant-moved','ci-ip-assistant@example.invalid')===303,
        'Assistant registers a second, unshared address');
    $add->execute([$missingAddress,$missingId]);
    [, $usersPage]=ip_http('/admin/gebruikers.php');
    [$status]=ip_http('/admin/gebruikers.php',['action'=>'delete','user_id'=>$assistantId,
        'csrf'=>ip_csrf($usersPage),'current_password'=>'ci-password-not-a-real-secret']);
    $remaining=$pdo->prepare('SELECT COUNT(*) FROM visitor_stats_ip_exclusions WHERE admin_id IN (?,?)');
    $remaining->execute([$assistantId,$missingId]);
    ip_check($status===303 && (int)$remaining->fetchColumn()===0 && ip_rows()===3,
        'Account deletion removes all its IP addresses and legacy orphans but preserves shared addresses');
    analytics_ip_register_login($pdo,$assistantId);
    ip_check(ip_rows()===3,'A login already in progress cannot reinsert an address for a deleted account');
    $_SERVER['REMOTE_ADDR']='127.0.0.2';
    ip_check(analytics_ip_is_excluded($pdo),'Shared IP remains excluded for the other administrator');
    $_SERVER['REMOTE_ADDR']='127.0.0.8';
    ip_check(!analytics_ip_is_excluded($pdo),'Unshared IP stops excluding visitors after deletion');
    ip_http('/admin/logout.php',['csrf'=>$csrf]);$before=ip_views();ip_http('/index.php');
    ip_check(ip_views()===$before,'Logout never removes the persistent IP exclusion');
    $pdo->exec('RENAME TABLE visitor_stats_ip_exclusions TO visitor_stats_ip_exclusions_ci_hidden');
    try {
        ip_check(ip_login('127.0.0.7','missing-table')===303,'Unavailable exclusion storage never locks an administrator out');
        $before=ip_views();ip_http('/index.php',null,'127.0.0.7','missing-table');
        ip_check(ip_views()===$before,'Unverifiable exclusion fails closed for analytics without breaking the public page');
        [$status,$page]=ip_http('/admin/statistieken.php',null,'127.0.0.7','missing-table');
        ip_check($status===200 && str_contains($page,'IP-uitsluiting is tijdelijk niet beschikbaar'),'Unavailable exclusion storage has a clear administrator status');
    } finally {
        $pdo->exec('RENAME TABLE visitor_stats_ip_exclusions_ci_hidden TO visitor_stats_ip_exclusions');
    }
} finally {
    $pdo->prepare('UPDATE settings SET is_published=? WHERE id=1')->execute([$oldPublished]);
    if ($assistantId) $pdo->prepare('DELETE FROM admins WHERE id=?')->execute([$assistantId]);
    $deleteLot=$pdo->prepare('DELETE FROM lots WHERE id=?');
    if ($lotId) $deleteLot->execute([$lotId]);
    foreach ($extraLotIds as $extraLotId) $deleteLot->execute([$extraLotId]);
    $pdo->exec('DELETE FROM visitor_stats_ip_exclusions');analytics_ip_set_exclusion($pdo,true);
    set_analytics_collection_enabled($enabledBefore);
    foreach ($jars as $jar) if (is_file($jar)) unlink($jar);
}
echo "PASS $checks isolated login/IP/admin/switch/visitor HTTP checks\n";
