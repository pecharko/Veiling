<?php
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Europe/Brussels');

// Fail closed on every PHP entry point after an interrupted restore.
// This checks only private filesystem markers; no DB/hosting credentials needed.
require_once __DIR__ . '/admin_idle_policy.php';
require_once __DIR__ . '/restore_journal.php';
restore_journal_gate_web();

$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
  http_response_code(503);
  exit('Installatie nog niet voltooid. Zie de OVHcloud-handleiding.');
}
$GLOBALS['catalog_cfg'] = require $configFile;

function cfg(string $key): mixed {
  return $GLOBALS['catalog_cfg'][$key] ?? null;
}
function url(string $path = '', array $params = []): string {
  $base = rtrim((string) (cfg('base_path') ?? ''), '/');
  $path = ltrim($path, '/');
  $out = $base . '/' . $path;
  return $out . ($params ? '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986) : '');
}
function e(mixed $text): string {
  return htmlspecialchars((string)($text ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function db(): PDO {
  static $pdo = null;
  if ($pdo === null) {
    $c = cfg('database');
    $dsn = 'mysql:host=' . $c['host'] . ';port=' . (int)($c['port'] ?? 3306) .
      ';dbname=' . $c['name'] . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $c['user'], $c['password'], [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES => false,
    ]);
  }
  return $pdo;
}
function settings(): array {
  $s = db()->query('SELECT * FROM settings WHERE id=1')->fetch();
  return $s ?: [];
}
/**
 * Public entry-point guard. An installation without the new column remains online
 * until the separately approved database migration is performed.
 */
function require_public_site_online(): void {
  header('Vary: Cookie', false);
  admin_preview_active(); // Validate preview identity before public output/tracking.
  $s = settings();
  if ((int)($s['is_site_online'] ?? 1) === 1) return;
  http_response_code(503);
  header('Cache-Control: no-store, max-age=0');
  header('X-Robots-Tag: noindex, nofollow');
  header('Retry-After: 3600');
  header('Content-Type: text/html; charset=utf-8');
  echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Binnenkort online · 41 Lokeren</title><link rel="icon" type="image/png" sizes="48x48" href="' . e(url('favicon.png', ['v' => 19])) . '"><style>body{margin:0;min-height:100vh;display:grid;place-items:center;font-family:system-ui,-apple-system,sans-serif;color:#29473e;background:#fff9f5;text-align:center}main{max-width:620px;padding:32px}h1{font-size:clamp(2rem,6vw,3.5rem);color:#850015}p{line-height:1.7}</style></head><body><main><p><strong>41 LOKEREN</strong></p><h1>Binnenkort online</h1><p>We bereiden onze veilingwebsite voor. Kom binnenkort opnieuw kijken.</p></main></body></html>';
  exit;
}

function money(mixed $amount): string {
  // Display whole euros without cents; preserve non-zero legacy cents until reviewed.
  $str = (string)$amount;
  $whole = preg_match('/\\A[0-9]+(?:\\.0{1,2})?\\z/D', $str) === 1;
  return '€ ' . number_format((float)$amount, $whole ? 0 : 2, ',', '.');
}
function estimate(array $lot): string {
  $market = $lot['market_price'] ?? null;
  $starting = $lot['starting_bid'] ?? null;
  if ($market === null && $starting === null) return 'Geen waardebepaling';
  $parts = [];
  if ($market !== null) $parts[] = 'Marktprijs: ' . money($market);
  if ($starting !== null) $parts[] = 'Startbod: ' . money($starting);
  return implode(' · ', $parts);
}
function date_nl(?string $date): string {
  if (!$date) return 'Nog te bepalen';
  $ts = strtotime($date);
  if ($ts === false) return 'Nog te bepalen';
  $months = [1 => 'januari', 'februari', 'maart', 'april', 'mei', 'juni', 'juli',
    'augustus', 'september', 'oktober', 'november', 'december'];
  return date('j', $ts) . ' ' . $months[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}
function is_post(): bool { return $_SERVER['REQUEST_METHOD'] === 'POST'; }
function redirect(string $path, array $params = []): never {
  header('Location: ' . url($path, $params), true, 303); exit;
}
function stored_admin_role(): string {
  $st = db()->prepare('SELECT role FROM admins WHERE id=?');
  $st->execute([$_SESSION['admin_id']]);
  return (string)$st->fetchColumn();
}
function admin_role_switch_targets(string $stored): array {
  return match ($stored) {
    'administrator' => ['administrator', 'assistant', 'veilingmeester'],
    'veilingmeester' => ['veilingmeester', 'assistant'],
    default => [],
  };
}
function effective_admin_role(): string {
  $stored = stored_admin_role();
  $override = $_SESSION['admin_view_role'] ?? $stored;
  return is_string($override) && in_array($override, admin_role_switch_targets($stored), true)
    ? $override : $stored;
}
function can_edit_auction(): bool {
  return in_array(effective_admin_role(), ['administrator', 'veilingmeester'], true);
}
/** Interactive admin inactivity limit (60 minutes); mail polling must not renew it. */
function admin_idle_expires_at(): int {
  $last = $_SESSION['admin_last_activity_at'] ?? null;
  return admin_idle_expiry(is_int($last) ? $last : null, time());
}
function admin_session_credentials_valid(int $adminId): bool {
  $st = db()->prepare('SELECT password_hash, is_active FROM admins WHERE id=?');
  $st->execute([$adminId]);
  $account = $st->fetch();
  $hash = $account['password_hash'] ?? null;
  $proof = (string)($_SESSION['admin_credential_hash'] ?? '');
  return is_string($hash) && (int)($account['is_active'] ?? 0) === 1 && $proof !== ''
    && hash_equals(hash('sha256', $hash), $proof);
}

function require_auth(bool $touchActivity = true): void {
  admin_session();
  if (!isset($_SESSION['admin_id']) || !is_int($_SESSION['admin_id'])) redirect('admin/login.php');
  if (!admin_session_credentials_valid($_SESSION['admin_id'])) {
    $_SESSION = [];
    session_regenerate_id(true);
    redirect('admin/login.php');
  }
  $now = time();
  $lastActivity = $_SESSION['admin_last_activity_at'] ?? null;
  if (admin_idle_expired(is_int($lastActivity) ? $lastActivity : null, $now)) {
    // Expired admin sessions cannot be restored by a background poll or a late POST.
    $_SESSION = [];
    session_regenerate_id(true);
    redirect('admin/login.php');
  }
  $role = effective_admin_role();
  if (!in_array($role, ['administrator', 'assistant', 'veilingmeester'], true)) {
    http_response_code(403);
    exit('Onbekende beheerdersrol.');
  }
  $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
  if (str_contains($script, '/admin/') && $role !== 'administrator') {
    $page = basename($script);
    $allowed = ['index.php', 'kavel.php', 'verkopers.php', 'verkoper.php', 'kunstenaars.php', 'kunstenaar-bewerken.php', 'seller-search.php', 'veiling-organisatie.php', 'marktplaats.php', 'statistieken-overzicht.php', 'rollen.php', 'mail-ongelezen.php', 'sessie-verlengen.php', 'logout.php'];
    // The original administrator or veilingmeester can always restore their role.
    if (admin_role_switch_targets(stored_admin_role()) !== []) $allowed[] = 'rol-wissel.php';
    if ($role === 'veilingmeester') array_push($allowed, 'categorieen.php', 'kunstenaarsmails.php', 'catalogus-volgorde.php', 'systeemcheck.php');
    if (!in_array($page, $allowed, true)) {
      http_response_code(403);
      exit('Geen toegang tot dit beheeronderdeel.');
    }
  }
  // Only authorized admin activity renews the idle timer. Background mail
  // polling and rejected role routes must not keep a forgotten session alive.
  if ($touchActivity && admin_idle_should_touch($script)) {
    $_SESSION['admin_last_activity_at'] = $now;
  }
}
function require_administrator(): void {
  // Do not count a forbidden administrator-only page as user activity.
  require_auth(false);
  if (effective_admin_role() !== 'administrator') {
    http_response_code(403);
    exit('Geen toegang tot dit beheeronderdeel.');
  }
  $_SESSION['admin_last_activity_at'] = time();
}
function admin_session(): void {
  if (session_status() !== PHP_SESSION_NONE) return;
  ini_set('session.use_strict_mode', '1');
  // The PHP default garbage-collection lifetime is commonly 24 minutes.
  // Keep the admin session storage eligible for at least the 60-minute
  // application idle policy; the application still rejects expired requests.
  ini_set('session.gc_maxlifetime', (string)ADMIN_IDLE_SECONDS);
  session_name('catalog_admin');
  session_set_cookie_params([
    'httponly' => true,
    'secure' => true, // beheerderscookies uitsluitend via HTTPS
    'samesite' => 'Lax',
    'path' => rtrim((string)(cfg('base_path') ?? ''), '/') . '/',
  ]);
  session_start();
}

/** Public visitors never receive a new admin session just to check preview. */
function admin_preview_session_present(): bool {
  if (session_status() === PHP_SESSION_ACTIVE) return session_name() === 'catalog_admin';
  if (session_status() !== PHP_SESSION_NONE || !is_string($_COOKIE['catalog_admin'] ?? null)
      || $_COOKIE['catalog_admin'] === '') return false;
  admin_session();
  return session_status() === PHP_SESSION_ACTIVE && session_name() === 'catalog_admin';
}

/** The flag is server-side only; every preview request revalidates the account. */
function admin_preview_active(): bool {
  static $verified = false;
  if (!admin_preview_session_present()) return false;
  $id = $_SESSION['admin_id'] ?? null;
  if (!is_int($id) || $id <= 0 || ($_SESSION['admin_catalog_preview'] ?? null) !== $id) return false;
  if (!$verified) {
    require_auth(); // Existing active-account, password-proof and role checks.
    require_no_index();
    $verified = true;
  }
  return true;
}

function admin_preview_banner(): void {
  if (!admin_preview_active()) return;
  require_once __DIR__ . '/catalog_preview_modes.php';
  $splitIsOn = catalog_split_active(settings());
  require_once __DIR__ . '/analytics_control.php';
  try { $excluded = analytics_ip_is_excluded(db()); }
  catch (Throwable $e) { $excluded = true; } // Tracker also fails closed on unavailable state.
  $statistics = $excluded ? 'Voor dit IP-adres worden geen bezoekersstatistieken verzameld.'
    : 'IP-uitsluiting staat uit of dit IP-adres is niet opgeslagen. Statistieken kunnen worden verzameld.';
  echo '<style>.admin-preview-banner{position:sticky;top:0;z-index:110}.admin-preview-banner~.site-header{top:var(--admin-preview-height,0px)!important}</style>'
    . '<aside class="admin-preview-banner" role="status" aria-label="Adminvoorbeeld" style="background:#fff3cc;color:#332900;padding:12px 20px;border-bottom:2px solid #9b7300;font:15px/1.5 system-ui;display:flex;gap:12px;align-items:center;justify-content:center;flex-wrap:wrap">'
    . '<strong>ADMINVOORBEELD</strong><span>Kavels zijn zichtbaar voor deze beheersessie. ' . e($statistics) . '</span>'
    . '<form method="post" action="' . e(url('index.php')) . '" style="display:inline-flex;gap:6px;align-items:center;margin:0">' . csrf_field()
    . '<button name="admin_preview_action" value="split_on" type="submit" style="font:inherit;padding:4px 10px;border:1px solid #634300;border-radius:5px;cursor:pointer;background:' . ($splitIsOn ? '#ead495' : '#fff') . '">Opsplitsing aan</button>'
    . '<button name="admin_preview_action" value="split_off" type="submit" style="font:inherit;padding:4px 10px;border:1px solid #634300;border-radius:5px;cursor:pointer;background:' . ($splitIsOn ? '#fff' : '#ead495') . '">Opsplitsing uit</button></form>'
    . '<a href="' . e(url('admin/index.php')) . '" style="color:inherit;text-decoration:underline">Terug naar beheer</a>'
    . '<form method="post" action="' . e(url('index.php')) . '" style="margin:0"><input type="hidden" name="admin_preview_action" value="stop">'
    . csrf_field() . '<button type="submit" style="font:inherit;color:inherit;background:transparent;border:1px solid currentColor;border-radius:4px;padding:4px 10px;cursor:pointer">Voorbeeld sluiten</button></form></aside>'
    . '<script>(()=>{const banner=document.querySelector(".admin-preview-banner");const size=()=>document.documentElement.style.setProperty("--admin-preview-height",banner.offsetHeight+"px");size();if(window.ResizeObserver)new ResizeObserver(size).observe(banner);else window.addEventListener("resize",size);})();</script>';
}
function csrf_token(): string {
  admin_session();
  if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));
  return (string)$_SESSION['csrf'];
}
function csrf_field(): string {
  return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}
function check_csrf(): void {
  admin_session();
  $received = (string)($_POST['csrf'] ?? '');
  if (!$received || !hash_equals(csrf_token(), $received)) {
    http_response_code(403); exit('Ongeldige formulierbeveiliging. Vernieuw de pagina.');
  }
}
function flash(string $message, string $type = 'success'): void {
  admin_session();
  $_SESSION['flash'] = ['message' => $message, 'type' => $type];
}
function take_flash(): ?array {
  admin_session();
  $f = $_SESSION['flash'] ?? null;
  unset($_SESSION['flash']);
  return $f;
}
function require_no_index(): void {
  header('X-Robots-Tag: noindex, nofollow');
  header('Cache-Control: no-store, private');
  header('Pragma: no-cache');
  header('X-Frame-Options: DENY');
  header('X-Content-Type-Options: nosniff');
}

function admin_top(string $title): void {
  require_no_index();
  $flash = take_flash();
  $home = e(url('admin/index.php'));
  $public = e(url('index.php'));
  $publicPreview = '<form method="post" action="' . $public . '" target="_blank" rel="noopener noreferrer" style="display:inline-flex;align-items:center;margin:0"><input type="hidden" name="admin_preview_action" value="start">' . csrf_field() . '<button class="admin-logout-button" type="submit">Bekijk website ↗</button></form>';
  $logout = e(url('admin/logout.php'));
  $activeRole = effective_admin_role();
  $isAdministrator = $activeRole === 'administrator';
  $storedRole = stored_admin_role();
  $canSwitchRole = admin_role_switch_targets($storedRole) !== [];
  $activePage = match ($page = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''))) {
    'kavel.php' => 'index.php',
    'kunstenaar-bewerken.php' => 'kunstenaars.php',
    'verkoper.php' => 'verkopers.php',
    default => $page,
  };
  $navLink = static function (string $route, string $label, array $params = []) use ($activePage): string {
    $page = basename($route);
    $isCurrent = $page === $activePage
      && ($page !== 'catalogus-volgorde.php'
        || (($params['type'] ?? '') === 'kunstenaars') === (($_GET['type'] ?? '') === 'kunstenaars'));
    return '<a href="' . e(url($route, $params)) . '"'
      . ($isCurrent ? ' aria-current="page"' : '') . '>' . e($label) . '</a>';
  };
  $nav = $navLink('admin/index.php', 'Kavels')
    . $navLink('admin/kunstenaars.php', 'Kunstenaars')
    . $navLink('admin/verkopers.php', 'Verkopers');
  $canEditAuction = can_edit_auction();
  if ($canEditAuction) {
    $nav .= $navLink('admin/catalogus-volgorde.php', 'Catalogusvolgorde');
  }
  $nav .= $navLink('admin/veiling-organisatie.php', 'Veiling organisatie');
  require_once __DIR__.'/marketplace.php';
  if (marketplace_sales_enabled(db()) !== null) {
    $nav .= $navLink('admin/marktplaats.php', 'Marktplaats organisatie');
  }
  if ($canEditAuction) {
    $nav .= $navLink('admin/catalogus-volgorde.php', 'Kunstenaarsvolgorde', ['type' => 'kunstenaars']);
  }
  if ($isAdministrator) {
    $nav .= $navLink('admin/instellingen.php', 'Veilinginfo');
  }
  if ($isAdministrator || $activeRole === 'veilingmeester') {
    $nav .= $navLink('admin/systeemcheck.php', 'Systeemcheck');
  }
  if ($isAdministrator) {
    $nav .= $navLink('admin/backup.php', 'Back-up & herstel')
      . $navLink('admin/statistieken.php', 'Statistieken config');
  }
  $nav .= $navLink('admin/statistieken-overzicht.php', 'Statistieken');
  if ($isAdministrator) {
    $nav .= $navLink('admin/gebruikers.php', 'Gebruikersbeheer');
  }
  $roleLabels = ['administrator' => 'Administrator', 'assistant' => 'Assistent', 'veilingmeester' => 'Veilingmeester'];
  $activeRoleLabel = e($roleLabels[$activeRole] ?? $activeRole);
  $roleIndicator = '<span class="admin-active-role" aria-label="Actieve rol: ' . $activeRoleLabel . '">Rol: ' . $activeRoleLabel . '</span>';
  $reportIssue = '<a class="admin-report-issue" href="https://github.com/pecharko/Veiling/issues/new/choose" target="_blank" rel="noopener noreferrer" aria-label="Probleem of verbetering melden op GitHub (opent in nieuw tabblad)">⚠ Probleem melden</a>';
  $roleSwitchNav = $canSwitchRole ? $navLink('admin/rol-wissel.php', 'Rol wisselen (' . $activeRole . ')') : '';
  // OVH OWA authenticates separately; this is only an outbound menu shortcut.
  // Use the effective session role so temporary Assistant view hides the link.
  $outlookNav = in_array($activeRole, ['administrator', 'veilingmeester'], true)
    ? '<a href="https://webmail.mail.ovh.ca/" target="_blank" rel="noopener noreferrer" aria-label="Mail openen via OVH (nieuw tabblad)" data-mail-unread-url="' . e(url('admin/mail-ongelezen.php')) . '">Mail ↗<span class="admin-mail-badge" aria-hidden="true" hidden></span></a>'
    : '';
  echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . e($title) . ' · Beheer veiling</title><link rel="icon" type="image/png" sizes="48x48" href="' . e(url('favicon.png', ['v' => 19])) . '"><link rel="stylesheet" href="' . e(url('admin/admin.css', ['v' => 1])) . '"></head><body><header class="admin-header"><div class="admin-brand-row"><a href="' . $home . '" class="admin-logo">Website Beheer</a>' . $roleIndicator . $reportIssue . '</div><nav>' . $nav . $publicPreview . $outlookNav . $navLink('admin/rollen.php', 'Rollen & rechten') . $roleSwitchNav . '<form class="admin-logout-form" method="post" action="' . $logout . '">' . csrf_field() . '<button class="admin-logout-button" type="submit">Uitloggen</button></form></nav></header><main class="admin-main"><div class="page-heading"><p class="eyebrow">VEILINGCATALOGUS · BEHEEROMGEVING</p><h1>' . e($title) . '</h1></div>';
  if ($flash) echo '<div class="alert ' . e($flash['type']) . '" role="status">' . e($flash['message']) . '</div>';
}
function admin_bottom(bool $showFooter=true): void {
  $sessionExpiry = admin_idle_expires_at();
  $renewUrl = e(url('admin/sessie-verlengen.php'));
  $csrf = e(csrf_token());
  echo '</main>'
    . ($showFooter ? '<footer class="admin-footer">Alleen bevoegde organisatoren hebben toegang. Maak regelmatig een back-up van de database en foto’s.</footer>' : '')
    . '<aside id="admin-session-warning" class="admin-session-warning" role="alert" hidden data-expires="' . $sessionExpiry . '" data-renew-url="' . $renewUrl . '" data-csrf="' . $csrf . '">'
    . '<span class="admin-session-warning-text">Je beheerderssessie verloopt binnenkort. Sla eventuele wijzigingen op of verleng je sessie.</span> '
    . '<button type="button" id="admin-session-renew">Sessie verlengen</button> '
    . '<a href="' . e(url('admin/login.php')) . '" id="admin-session-login" hidden>Opnieuw inloggen</a></aside>'
    . '<script src="' . e(url('admin/mail-unread.js')) . '" defer></script>'
    . '<script src="' . e(url('admin/session-idle.js')) . '" defer></script></body></html>';
}
