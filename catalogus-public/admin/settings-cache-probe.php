<?php
declare(strict_types=1);

const PROBE_LOCK_SECONDS = 90;
const PROBE_UNLOCKED_SECONDS = 45;

require dirname(__DIR__, 2) . '/private/bootstrap.php';

$isCli = PHP_SAPI === 'cli';
if (!$isCli) {
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    require_no_index();
    require_administrator();
    session_write_close();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        exit("METHOD_NOT_ALLOWED\n");
    }
}

$private = realpath(dirname(__DIR__, 2) . '/private');
if ($private === false) {
    http_response_code(503);
    exit("PRIVATE_DIRECTORY_UNAVAILABLE\n");
}
$directory = $private . '/settings-cache';
if (getenv('LOCAL_PREVIEW_ISOLATED') === '1' && cfg('setup_key') === 'local-preview-only-nonproduction') {
    // Match the native container filesystem that the actual preview cache uses.
    $directory = sys_get_temp_dir() . '/veiling-preview-settings';
}
$file = $directory . '/.flock-probe';

if ($isCli) {
    umask(0077);
    if (!is_dir($directory) && !@mkdir($directory, 0700)) {
        fwrite(STDERR, "PRIVATE_DIRECTORY_UNAVAILABLE\n");
        exit(1);
    }
}
if (realpath($directory) !== $directory || (fileperms($directory) & 0077) !== 0 || is_link($file)) {
    if ($isCli) {
        fwrite(STDERR, "PRIVATE_DIRECTORY_UNAVAILABLE\n");
        exit(1);
    }
    http_response_code(404);
    exit("NO_ACTIVE_PROBE\n");
}

if ($isCli) {
    $id = bin2hex(random_bytes(8));
    $marker = json_encode(['id' => $id, 'expires' => time() + PROBE_LOCK_SECONDS + PROBE_UNLOCKED_SECONDS], JSON_THROW_ON_ERROR);
    $handle = @fopen($file, 'x+b');
    if ($handle === false) {
        fwrite(STDERR, "PROBE_FILE_UNAVAILABLE_OR_ALREADY_EXISTS\n");
        exit(1);
    }
    try {
        if (!flock($handle, LOCK_EX | LOCK_NB) || fwrite($handle, $marker) !== strlen($marker) || !fflush($handle)) {
            throw new RuntimeException('CLI_LOCK_OR_WRITE_FAILED');
        }
        echo "LOCKED $id ($directory, " . PROBE_LOCK_SECONDS . " s)\n";
        sleep(PROBE_LOCK_SECONDS);
        if (!flock($handle, LOCK_UN)) {
            throw new RuntimeException('CLI_UNLOCK_FAILED');
        }
        echo "UNLOCKED $id (" . PROBE_UNLOCKED_SECONDS . " s)\n";
        sleep(PROBE_UNLOCKED_SECONDS);
    } finally {
        fclose($handle);
        if (!unlink($file)) {
            fwrite(STDERR, "PROBE_CLEANUP_FAILED\n");
            exit(1);
        }
    }
    echo "PROBE_REMOVED $id\n";
    exit;
}

// Open the same existing file in the same access mode as the cache. Never create it on a web request.
$handle = is_file($file) ? @fopen($file, 'r+b') : false;
if ($handle === false) {
    http_response_code(404);
    exit("NO_ACTIVE_PROBE\n");
}

try {
    $marker = json_decode(stream_get_contents($handle, 256) ?: '', true);
    if (!is_array($marker) || !is_string($marker['id'] ?? null)
        || !preg_match('/^[a-f0-9]{16}$/D', $marker['id'])
        || !is_int($marker['expires'] ?? null) || $marker['expires'] <= time()) {
        http_response_code(404);
        exit("NO_ACTIVE_PROBE\n");
    }
    $worker = substr(hash('sha256', gethostname() . ':' . getmypid()), 0, 12);
    if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
        echo "WEB_ACQUIRED {$marker['id']} worker=$worker\n";
    } elseif ($wouldBlock === 1) {
        echo "WEB_BLOCKED {$marker['id']} worker=$worker\n";
    } else {
        http_response_code(503);
        echo "WEB_LOCK_ERROR {$marker['id']} worker=$worker\n";
    }
} finally {
    fclose($handle);
}
