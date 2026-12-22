<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/catalog_popularity_refresh.php';

try {
    catalog_popularity_refresh(db());
    fwrite(STDOUT, "Populair bijgewerkt.\n");
} catch (Throwable $error) {
    fwrite(STDERR, "Berekening van Populair mislukt. Controleer Systeemcheck.\n");
    exit(1);
}
