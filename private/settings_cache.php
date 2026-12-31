<?php
declare(strict_types=1);

const SETTINGS_CACHE_TTL = 60;

function settings_cache_log(string $event): void {
    $start = cfg('settings_cache_observe_from');
    if (!is_int($start) || $start <= 0) return;

    $now = time();
    if ($now >= $start && $now - $start < 86400) {
        @error_log('[settings-cache] ' . $event);
    }
}

function settings_cache_directory(): ?string {
    $directory = cfg('settings_cache_dir');
    if ($directory === null && getenv('LOCAL_PREVIEW_ISOLATED') === '1'
        && cfg('setup_key') === 'local-preview-only-nonproduction') {
        $directory = sys_get_temp_dir() . '/veiling-preview-settings';
        if (!is_dir($directory)) @mkdir($directory, 0700);
    }
    if ($directory === null) return null;
    $path = is_string($directory) && str_starts_with($directory, '/') ? realpath($directory) : false;
    $public = realpath(dirname(__DIR__) . '/catalogus-public');
    if ($path === false || $public === false || !is_dir($path)
        || $path === $public || str_starts_with($path, $public . '/')) {
        throw new RuntimeException('Instellingencache vereist een bestaande privémap.');
    }
    return $path;
}

/** All users of this file must keep the same inode and take the same lock. */
function settings_cache_lock(bool $wait) {
    $directory = settings_cache_directory();
    if ($directory === null) {
        if (!$wait) settings_cache_log('disabled');
        return null;
    }
    $file = $directory . '/settings-v1.json';
    if (is_link($file)) throw new RuntimeException('Ongeldig cachebestand.');
    $handle = @fopen($file, 'c+b');
    if ($handle === false) throw new RuntimeException('Instellingencache niet bereikbaar.');
    if (!flock($handle, LOCK_EX | ($wait ? 0 : LOCK_NB))) {
        fclose($handle);
        if ($wait) throw new RuntimeException('Instellingencache kan niet worden vergrendeld.');
        settings_cache_log('lock_unavailable');
        return null;
    }
    return $handle;
}

function settings_cache_begin_change() {
    $handle = settings_cache_lock(true);
    if ($handle !== null && (!ftruncate($handle, 0) || !fflush($handle))) {
        fclose($handle);
        throw new RuntimeException('Instellingencache kan niet worden gewist.');
    }
    if ($handle !== null) settings_cache_log('invalidated');
    return $handle;
}

function settings_cache_end_change($handle): void {
    if ($handle !== null) fclose($handle);
}

function settings_cached_read(callable $read): array {
    try {
        $handle = settings_cache_lock(false);
    } catch (RuntimeException) {
        settings_cache_log('cache_unavailable');
        return $read();
    }
    if ($handle === null) return $read();
    try {
        $cached = json_decode(stream_get_contents($handle, 65537) ?: '', true);
        $now = microtime(true);
        if (is_array($cached) && isset($cached['time'], $cached['settings'])
            && is_numeric($cached['time']) && is_array($cached['settings'])
            && (int)($cached['settings']['id'] ?? 0) === 1
            && $cached['time'] <= $now && $now - $cached['time'] < SETTINGS_CACHE_TTL) {
            settings_cache_log('hit');
            return $cached['settings'];
        }
        settings_cache_log('miss');
        $settings = $read();
        $encoded = json_encode(['time'=>$now, 'settings'=>$settings], JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded !== false && strlen($encoded) <= 65536 && rewind($handle) && ftruncate($handle, 0)) {
            if (@fwrite($handle, $encoded) !== strlen($encoded) || !@fflush($handle)) {
                settings_cache_log('refill_failed');
            }
        } else {
            settings_cache_log('refill_failed');
        }
        return $settings;
    } finally {
        fclose($handle);
    }
}
