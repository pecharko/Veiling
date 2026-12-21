<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__ . '/bootstrap.php';

try {
    $lock = settings_cache_begin_change();
    if ($lock === null) {
        fwrite(STDOUT, "Instellingencache is uitgeschakeld.\n");
        exit(0);
    }
    settings_cache_end_change($lock);
    fwrite(STDOUT, "Instellingencache ongeldig gemaakt.\n");
} catch (Throwable) {
    fwrite(STDERR, "Instellingencache kon niet ongeldig worden gemaakt.\n");
    exit(1);
}
