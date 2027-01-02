<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
$started = hrtime(true);
$runId = bin2hex(random_bytes(6));
$duration = static fn(): int => (int)round((hrtime(true) - $started) / 1e6);
fwrite(STDOUT, sprintf("[populair] start run=%s utc=%s\n", $runId, gmdate('Y-m-d\TH:i:s\Z')));

$phase = 'bootstrap';
try {
    require_once __DIR__ . '/bootstrap.php';
    require_once __DIR__ . '/catalog_popularity_refresh.php';
    $phase = 'database';
    $pdo = db();
    $phase = 'refresh';
    $counts = catalog_popularity_refresh($pdo);
    $sections = [];
    foreach ($counts as $section => $count) {
        $sections[] = "$section=$count";
    }
    fwrite(STDOUT, sprintf(
        "[populair] success run=%s duration_ms=%d labels=%d %s · Populair bijgewerkt.\n",
        $runId, $duration(), array_sum($counts), implode(' ', $sections)
    ));
} catch (Throwable) {
    fwrite(STDERR, sprintf(
        "[populair] failed run=%s duration_ms=%d phase=%s · Berekening van Populair mislukt. Controleer Systeemcheck.\n",
        $runId, $duration(), $phase
    ));
    exit(1);
}
