<?php
declare(strict_types=1);

require dirname(__DIR__) . '/private/settings_cache.php';

$directory = sys_get_temp_dir() . '/veiling-cache-test-' . bin2hex(random_bytes(6));
if (!mkdir($directory, 0700)) throw new RuntimeException('Cache test directory unavailable.');
function cfg(string $key): mixed {
    return $key === 'settings_cache_dir' ? $GLOBALS['directory'] : null;
}
function cache_check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: $message\n";
}

$file = $directory . '/settings-v1.json';
$readCount = 0;
$published = 1;
$read = static function () use (&$readCount, &$published): array {
    $readCount++;
    return ['id'=>1, 'is_published'=>$published];
};
try {
    cache_check(settings_cached_read($read)['is_published'] === 1 && $readCount === 1, 'Cold request reads MySQL');
    $timestamp = json_decode(file_get_contents($file), true)['time'];
    settings_cached_read($read);
    cache_check($readCount === 1 && json_decode(file_get_contents($file), true)['time'] === $timestamp,
        'Warm hit avoids MySQL and does not extend expiry');

    $lock = settings_cache_begin_change();
    try {
        cache_check(settings_cached_read($read)['is_published'] === 1 && filesize($file) === 0,
            'Concurrent read falls back without refilling while the writer holds the lock');
        $published = 0;
    } finally {
        settings_cache_end_change($lock);
    }
    cache_check(settings_cached_read($read)['is_published'] === 0 && $readCount === 3,
        'First request after the commit reads the new publication switch');

    settings_cache_end_change(settings_cache_begin_change());
    cache_check(settings_cached_read($read)['is_published'] === 0, 'Invalidation followed by rollback reads the committed value');

    file_put_contents($file, json_encode(['time'=>microtime(true)-60, 'settings'=>['id'=>1, 'is_published'=>0]]));
    $published = 1;
    cache_check(settings_cached_read($read)['is_published'] === 1, 'Expired cache reads the latest value');

    file_put_contents($file, '{');
    cache_check(settings_cached_read($read)['is_published'] === 1 && $readCount === 6,
        'Unreadable cache content falls back to MySQL');
} finally {
    if (is_file($file)) unlink($file);
    rmdir($directory);
}
