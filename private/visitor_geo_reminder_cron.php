<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/visitor_geo_update.php';

if (getenv('LOCAL_PREVIEW_ISOLATED') === '1' || getenv('GITHUB_ACTIONS') === 'true'
    || in_array(cfg('setup_key'), ['local-preview-only-nonproduction', 'ci-test-only-nonproduction'], true)) {
    fwrite(STDOUT, "geo_reminder_disabled_in_test_environment\n");
    exit;
}

try {
    $directory = __DIR__ . '/geoip';
    $configPath = $directory . '/update-config.php';
    if (is_link($directory) || is_link($configPath) || !is_readable($configPath)) {
        throw new RuntimeException('configuration');
    }
    $config = require $configPath;
    $email = $config['reminder_email'] ?? '';
    if (!is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('recipient');
    }
    $now = time();
    [, $build] = geo_update_database_status($directory, $now);
    $slot = geo_update_reminder_slot($build, $now);
    if ($slot === null) {
        fwrite(STDOUT, "geo_reminder_not_due\n");
        exit;
    }
    $admin = db()->prepare("SELECT 1 FROM admins WHERE email=? AND role='administrator' AND is_active=1 LIMIT 1");
    $admin->execute([$email]);
    if (!$admin->fetchColumn()) throw new RuntimeException('recipient');
    if (!geo_update_claim_reminder($directory, $slot)) {
        fwrite(STDOUT, "geo_reminder_already_reserved\n");
        exit;
    }
    if (!mail($email, '41 Lokeren - GeoLite2 bijwerken', geo_update_reminder_message($build), [
        'From' => '41 Lokeren <noreply@41lokeren.be>',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Auto-Submitted' => 'auto-generated',
    ])) throw new RuntimeException('mail');
    fwrite(STDOUT, "geo_reminder_mail_accepted\n");
} catch (Throwable $error) {
    $reason = in_array($error->getMessage(), ['configuration', 'recipient', 'reminder_state', 'mail'], true)
        ? $error->getMessage() : 'unavailable';
    fwrite(STDERR, "geo_reminder_failed reason=$reason\n");
    exit(1);
}
