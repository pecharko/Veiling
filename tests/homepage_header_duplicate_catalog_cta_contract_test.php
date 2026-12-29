<?php
declare(strict_types=1);

// The rightmost duplicate catalog CTA must be removed while preserving
// the primary catalog navigation.
$home = file_get_contents(dirname(__DIR__) . '/catalogus-public/index.php');
if (!is_string($home)) throw new RuntimeException('Homepage source unavailable.');
if (!str_contains($home, "require __DIR__ . '/public-header.php'")) {
    throw new RuntimeException('Shared navigation is missing.');
}
if (str_contains($home, 'class="front-hero-actions"')) {
    throw new RuntimeException('The homepage hero must avoid duplicate navigation.');
}
echo "PASS homepage navigation and hero links avoid duplicates.\n";
