<?php
declare(strict_types=1);

namespace GeoIp2\Database {
    final class Reader {
        private array $fixture;
        public function __construct(string $path) {
            $this->fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        }
        public function metadata(): object {
            return (object)['databaseType' => $this->fixture['type'], 'buildEpoch' => $this->fixture['build']];
        }
        public function city(string $ip): object {
            return (object)['country' => (object)['isoCode' => $this->fixture['country']]];
        }
        public function close(): void {}
    }
}

namespace {
    require dirname(__DIR__) . '/private/visitor_geo_lookup.php';
    require dirname(__DIR__) . '/private/visitor_geo_update.php';

    function check(bool $result, string $message): void {
        if (!$result) throw new RuntimeException($message);
    }
    function rejects(callable $run, string $reason): void {
        try { $run(); }
        catch (RuntimeException $error) { check($error->getMessage() === $reason, 'Unexpected failure'); return; }
        throw new RuntimeException('Unexpected success: ' . $reason);
    }
    function fixture(int $build, string $country = 'US', string $type = 'GeoLite2-City'): string {
        return json_encode(['build' => $build, 'country' => $country, 'type' => $type], JSON_THROW_ON_ERROR);
    }
    function archive_fixture(string $mmdb): Closure {
        return static function (string $destination) use ($mmdb): void {
            $tar = substr($destination, 0, -3);
            $archive = new PharData($tar);
            $archive->addFromString('GeoLite2-City_fixture/GeoLite2-City.mmdb', $mmdb);
            $gzip = gzencode(file_get_contents($tar));
            check($gzip !== false && file_put_contents($destination, $gzip) !== false, 'Fixture archive creation');
            unlink($tar);
        };
    }

    $directory = sys_get_temp_dir() . '/geo-update-test-' . bin2hex(random_bytes(12));
    check(mkdir($directory, 0700), 'Fixture directory creation');
    $active = $directory . '/GeoLite2-City.mmdb';
    $now = time();
    try {
        $day = 86400;
        $build = strtotime('2026-01-01T00:00:00Z');
        check(geo_update_reminder_slot($build, $build + 7 * $day - 1) === null, 'No reminder before day 7');
        $first = geo_update_reminder_slot($build, $build + 7 * $day);
        check($first === geo_update_reminder_slot($build, $build + 14 * $day - 1), 'First weekly slot');
        $second = geo_update_reminder_slot($build, $build + 14 * $day);
        check($second !== $first && $second === geo_update_reminder_slot($build, $build + 21 * $day - 1), 'Second weekly slot');
        $daily = geo_update_reminder_slot($build, $build + 21 * $day);
        check($daily !== $second && $daily === geo_update_reminder_slot($build, $build + 22 * $day - 1), 'Third week starts daily');
        check($daily !== geo_update_reminder_slot($build, $build + 22 * $day), 'Next UTC day opens a slot');
        check($daily !== geo_update_reminder_slot(null, $build + 21 * $day), 'Missing database has separate slot');
        check(geo_update_reminder_slot($build + 22 * $day, $build + 22 * $day) === null, 'New build resets reminders');
        check(geo_update_claim_reminder($directory, $first) && !geo_update_claim_reminder($directory, $first)
            && geo_update_claim_reminder($directory, $second), 'One reservation per slot');
        check(str_contains(geo_update_reminder_message($build), 'https://41lokeren.be/admin/statistieken.php'), 'Statistics link in reminder');
        check(geo_update_database_status($directory, $now) === ['missing', null, null], 'Missing database status');
        file_put_contents($active, 'broken');
        check(geo_update_database_status($directory, $now) === ['unreadable', null, null], 'Unreadable database status');
        file_put_contents($active, fixture($now + 1));
        check(geo_update_database_status($directory, $now) === ['invalid_date', null, null], 'Future build status');
        file_put_contents($active, fixture($now - 30 * $day - 1));
        check(geo_update_database_status($directory, $now) === ['expired', $now - 30 * $day - 1, null], 'Expired database status');
        file_put_contents($active, fixture($now - 30 * $day));
        check(geo_update_database_status($directory, $now) === ['current', $now - 30 * $day, 0], 'Exact expiry boundary');
        unlink($active);
        $current = fixture($now - 86400);
        check(geo_update_database($directory, archive_fixture($current)) === ['updated', $now - 86400], 'First installation');
        check(file_get_contents($active) === $current, 'Installed bytes');
        check(geo_update_database_status($directory, $now) === ['current', $now - $day, 29], 'Readable database days left');
        check(geo_update_database($directory, archive_fixture($current))[0] === 'unchanged', 'Identical download');
        foreach ([
            'database_age' => fixture($now - 31 * 86400),
            'older_database' => fixture($now - 2 * 86400),
            'database_type' => fixture($now, 'US', 'GeoLite2-Country'),
            'lookup' => fixture($now, 'ZZ'),
        ] as $reason => $data) {
            rejects(fn() => geo_update_database($directory, archive_fixture($data)), $reason);
            check(file_get_contents($active) === $current, 'Active database changed after failure');
        }
        rejects(fn() => geo_update_database($directory, static function (): never {
            throw new RuntimeException('download');
        }), 'download');
        rejects(fn() => geo_update_database($directory, static function (string $path): void {
            $archive = new PharData(substr($path, 0, -3));
            $archive->addFromString('README.txt', 'No database in this archive.');
            file_put_contents($path, gzencode(file_get_contents(substr($path, 0, -3))));
            unlink(substr($path, 0, -3));
        }), 'archive_member');
        $lock = fopen($directory . '/update.lock', 'r+');
        check(flock($lock, LOCK_EX | LOCK_NB), 'Fixture lock');
        try { rejects(fn() => geo_update_database($directory, archive_fixture($current)), 'already_running'); }
        finally { fclose($lock); }
        check(file_get_contents($active) === $current, 'Failed download or concurrent run changed active bytes');
        $new = fixture($now);
        check(geo_update_database($directory, archive_fixture($new)) === ['updated', $now], 'New build installed');
        check(file_get_contents($active) === $new && glob($directory . '/update-*', GLOB_ONLYDIR) === [], 'Install or staging cleanup failed');
    } finally {
        foreach ([$active, $directory . '/update.lock', $directory . '/update-reminder'] as $path) if (is_file($path)) unlink($path);
        rmdir($directory);
    }
    echo "PASS GeoLite2 archive, installation, freshness, failure preservation, locking and reminder schedule\n";
}
