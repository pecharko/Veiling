<?php
declare(strict_types=1);

require_once __DIR__ . '/visitor_geo_lookup.php';

const GEO_UPDATE_LIMIT = 128 * 1024 * 1024;
const GEO_UPDATE_ARCHIVE_URL = 'https://download.maxmind.com/geoip/databases/GeoLite2-City/download?suffix=tar.gz';

function geo_update_download(string $archive, string $account, string $key): void
{
    $file = fopen($archive, 'xb');
    if ($file === false) throw new RuntimeException('download_file');
    $curl = curl_init(GEO_UPDATE_ARCHIVE_URL);
    try {
        $bytes = 0;
        if (!curl_setopt_array($curl, [
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERNAME => $account,
            CURLOPT_PASSWORD => $key,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_UNRESTRICTED_AUTH => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($file, &$bytes): int {
                $bytes += strlen($chunk);
                return $bytes <= GEO_UPDATE_LIMIT ? (int)fwrite($file, $chunk) : 0;
            },
        ])) throw new RuntimeException('download');
        if (curl_exec($curl) === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || $bytes === 0) {
            throw new RuntimeException('download');
        }
        if (!fflush($file)) throw new RuntimeException('download_file');
    } finally {
        fclose($file);
    }
}

function geo_update_copy($input, string $target, int $limit): int
{
    $output = fopen($target, 'xb');
    if ($output === false) throw new RuntimeException('staging_file');
    try {
        $size = stream_copy_to_stream($input, $output, $limit + 1);
        if ($size === false || $size < 1 || $size > $limit || !fflush($output)) {
            throw new RuntimeException('archive_size');
        }
        return $size;
    } finally {
        fclose($output);
    }
}

function geo_update_unpack(string $directory): string
{
    $gzip = fopen('compress.zlib://' . $directory . '/download.tar.gz', 'rb');
    if ($gzip === false) throw new RuntimeException('gzip');
    try {
        geo_update_copy($gzip, $directory . '/download.tar', GEO_UPDATE_LIMIT);
    } finally {
        fclose($gzip);
    }
    $archive = new PharData($directory . '/download.tar');
    $member = null;
    foreach (new RecursiveIteratorIterator($archive) as $entry) {
        if ($entry->getFilename() !== 'GeoLite2-City.mmdb') continue;
        if ($member !== null || !$entry->isFile() || $entry->isLink()) throw new RuntimeException('archive_member');
        $member = $entry;
    }
    if ($member === null) throw new RuntimeException('archive_member');
    $input = fopen($member->getPathname(), 'rb');
    if ($input === false) throw new RuntimeException('archive_member');
    $candidate = $directory . '/candidate.mmdb';
    try {
        if (geo_update_copy($input, $candidate, GEO_UPDATE_LIMIT) !== $member->getSize()) {
            throw new RuntimeException('archive_member');
        }
    } finally {
        fclose($input);
    }
    return $candidate;
}

function geo_update_build_epoch(string $path): int
{
    if (!geo_update_reader_available(dirname($path))) throw new RuntimeException('reader');
    $reader = new GeoIp2\Database\Reader($path);
    try {
        $metadata = $reader->metadata();
        if ($metadata->databaseType !== 'GeoLite2-City' || $metadata->buildEpoch <= 0) {
            throw new RuntimeException('database_type');
        }
        return $metadata->buildEpoch;
    } finally {
        $reader->close();
    }
}

function geo_update_database(string $directory, callable $download): array
{
    if (is_link($directory) || !is_dir($directory)) throw new RuntimeException('directory');
    $lockPath = $directory . '/update.lock';
    if (is_link($lockPath)) throw new RuntimeException('lock');
    $lock = fopen($lockPath, 'c');
    if ($lock === false) throw new RuntimeException('lock');
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('already_running');
        $active = $directory . '/GeoLite2-City.mmdb';
        if (is_link($active) || (file_exists($active) && !is_file($active))) throw new RuntimeException('active_file');
        $staging = $directory . '/update-' . bin2hex(random_bytes(12));
        if (!mkdir($staging, 0700)) throw new RuntimeException('staging_directory');
        try {
            $download($staging . '/download.tar.gz');
            $candidate = geo_update_unpack($staging);
            $build = geo_update_build_epoch($candidate);
            $now = time();
            if ($build > $now || $build < $now - 30 * 86400) throw new RuntimeException('database_age');
            if ((visitor_geo_resolve('8.8.8.8', $candidate)['country_code'] ?? '') !== 'US') {
                throw new RuntimeException('lookup');
            }
            $previous = 0;
            if (is_file($active)) {
                try { $previous = geo_update_build_epoch($active); }
                catch (Throwable) { /* A validated database may replace a damaged one. */ }
            }
            if ($previous > $build && $previous <= $now) throw new RuntimeException('older_database');
            if ($previous === $build && hash_file('sha256', $active) === hash_file('sha256', $candidate)) {
                return ['unchanged', $build];
            }
            if (!chmod($candidate, 0640) || !rename($candidate, $active)) throw new RuntimeException('replace');
            return ['updated', $build];
        } finally {
            foreach (['download.tar.gz', 'download.tar', 'candidate.mmdb'] as $name) {
                if (is_file($staging . '/' . $name)) unlink($staging . '/' . $name);
            }
            rmdir($staging);
        }
    } finally {
        fclose($lock);
    }
}

function geo_update_reader_available(string $directory): bool
{
    $autoload = $directory . '/vendor/autoload.php';
    if (!class_exists(GeoIp2\Database\Reader::class) && is_readable($autoload)) require_once $autoload;
    return class_exists(GeoIp2\Database\Reader::class);
}

function geo_update_database_status(string $directory, int $now): array
{
    $path = $directory . '/GeoLite2-City.mmdb';
    if (is_link($path)) return ['unreadable', null, null];
    if (!file_exists($path)) return ['missing', null, null];
    if (!is_file($path) || !is_readable($path)) return ['unreadable', null, null];
    try {
        if (!geo_update_reader_available($directory)) return ['reader', null, null];
    } catch (Throwable) {
        return ['reader', null, null];
    }
    try {
        $build = geo_update_build_epoch($path);
    } catch (Throwable) {
        return ['unreadable', null, null];
    }
    if ($build > $now) return ['invalid_date', null, null];
    $remaining = $build + 30 * 86400 - $now;
    if ($remaining < 0) return ['expired', $build, null];
    return ['current', $build, (int)ceil($remaining / 86400)];
}

function geo_update_reminder_slot(?int $build, int $now): ?string
{
    $day = gmdate('Y-m-d', $now);
    if ($build === null) return 'unavailable:' . $day;
    $age = $now - $build;
    if ($age < 7 * 86400) return null;
    if ($age < 14 * 86400) return $build . ':week1';
    if ($age < 21 * 86400) return $build . ':week2';
    return $build . ':' . $day;
}

/** Reserve the current slot before sending, including when a mail result is uncertain. */
function geo_update_claim_reminder(string $directory, string $slot): bool
{
    $path = $directory . '/update-reminder';
    if (is_link($directory) || is_link($path)) throw new RuntimeException('reminder_state');
    $state = @fopen($path, 'c+');
    if ($state === false) throw new RuntimeException('reminder_state');
    try {
        if (!flock($state, LOCK_EX | LOCK_NB)) return false;
        if (stream_get_contents($state, 64) === $slot) return false;
        if (!rewind($state) || !ftruncate($state, 0) || fwrite($state, $slot) !== strlen($slot) || !fflush($state)) {
            throw new RuntimeException('reminder_state');
        }
        return true;
    } finally {
        fclose($state);
    }
}

function geo_update_reminder_message(?int $build): string
{
    $status = $build === null
        ? 'De GeoLite2 City-database ontbreekt of kan niet worden gelezen.'
        : 'De GeoLite2 City-database heeft bouwdatum ' . gmdate('Y-m-d', $build) . ' (UTC) en moet worden bijgewerkt.';
    return $status . "\n\n"
        . "Open Beheer → Statistieken en kies ‘GeoLite2 bijwerken’:\n"
        . "https://41lokeren.be/admin/statistieken.php\n\n"
        . 'Met een ontbrekende of verouderde database kan de site geen nieuwe Belgische bezoeken bevestigen en tellen.';
}

function geo_update_configured(string $directory): bool
{
    $config = $directory . '/update-config.php';
    return extension_loaded('curl') && extension_loaded('phar') && extension_loaded('zlib')
        && extension_loaded('mbstring') && !is_link($directory) && is_writable($directory)
        && is_readable($directory . '/vendor/autoload.php')
        && !is_link($config) && is_file($config) && is_readable($config);
}

function geo_update_from_maxmind(string $directory): array
{
    if (!geo_update_configured($directory)) throw new RuntimeException('prerequisites');
    require_once $directory . '/vendor/autoload.php';
    $config = require $directory . '/update-config.php';
    $account = $config['account_id'] ?? '';
    $key = $config['license_key'] ?? '';
    if (!is_string($account) || !preg_match('/\A[0-9]+\z/D', $account) || !is_string($key)
        || !preg_match('/\A[A-Za-z0-9_\-]{8,128}\z/D', $key)) throw new RuntimeException('credentials');
    return geo_update_database($directory, static function (string $archive) use ($account, $key): void {
        geo_update_download($archive, $account, $key);
    });
}
