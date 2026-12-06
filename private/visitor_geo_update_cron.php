<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }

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
            CURLOPT_TIMEOUT => 180,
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

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    ini_set('display_errors', '0');
    ini_set('log_errors', '0');
    umask(0077);
    $phase = 'prerequisites';
    try {
        $directory = __DIR__ . '/geoip';
        $configPath = $directory . '/update-config.php';
        if (!extension_loaded('curl') || !extension_loaded('phar') || !extension_loaded('zlib')
            || !extension_loaded('mbstring') || !is_readable($directory . '/vendor/autoload.php')
            || is_link($directory) || is_link($configPath) || !is_file($configPath)) {
            throw new RuntimeException('prerequisites');
        }
        require_once $directory . '/vendor/autoload.php';
        require_once __DIR__ . '/visitor_geo_lookup.php';
        $phase = 'credentials';
        $config = require $configPath;
        $account = $config['account_id'] ?? '';
        $key = $config['license_key'] ?? '';
        if (!is_string($account) || !preg_match('/\A[0-9]+\z/D', $account) || !is_string($key)
            || !preg_match('/\A[A-Za-z0-9_\-]{8,128}\z/D', $key)) throw new RuntimeException('credentials');
        $phase = 'update';
        [$result, $build] = geo_update_database($directory, static function (string $archive) use ($account, $key): void {
            geo_update_download($archive, $account, $key);
        });
        fwrite(STDOUT, "geo_update_$result build_utc=" . gmdate('Y-m-d', $build) . "\n");
    } catch (Throwable $error) {
        $known = ['download_file', 'download', 'staging_file', 'archive_size', 'gzip', 'archive_member',
            'database_type', 'directory', 'lock', 'already_running', 'active_file', 'staging_directory',
            'database_age', 'lookup', 'older_database', 'replace'];
        $reason = in_array($error->getMessage(), $known, true) ? $error->getMessage() : $phase;
        fwrite(STDERR, "geo_update_failed reason=$reason\n");
        exit(1);
    }
}
