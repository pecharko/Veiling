<?php
declare(strict_types=1);
require_once __DIR__.'/lot_form.php';
require_once __DIR__.'/lot_audit.php';
require_once __DIR__.'/admin_names.php';

require_once __DIR__.'/auction_organisation.php';

const MARKET_AVAILABLE = "l.status='published' AND l.auction_only=0";
const MARKET_SOLD = "l.status='sold'";
const MARKET_LISTED = '('.MARKET_SOLD.' OR ('.MARKET_AVAILABLE.'))';
const MARKET_ORDER = "l.market_position IS NULL, l.market_position, l.lot_number, l.id";

function marketplace_sales_enabled(PDO $pdo): ?bool {
    if (!$pdo->query("SHOW TABLES LIKE 'marketplace_access'")->fetchColumn()) return null;
    $enabled = $pdo->query('SELECT enabled FROM marketplace_access WHERE id=1')->fetchColumn();
    return $enabled === false ? null : (bool)$enabled;
}

function marketplace_requires_open_confirmation(?DateTimeImmutable $now = null): bool {
    $timeZone = new DateTimeZone('Europe/Brussels');
    $now = $now ?? new DateTimeImmutable('now',$timeZone);
    return $now < new DateTimeImmutable('2027-09-15',$timeZone);
}

function marketplace_order(PDO $pdo): array {
    $stmt = $pdo->query("SELECT l.id,l.market_position FROM lots l
        WHERE l.sale_location='markt' AND ".MARKET_LISTED." ORDER BY ".MARKET_ORDER);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

function marketplace_order_version(array $order): string {
    return hash('sha256',implode(',',array_keys($order)));
}

// The caller holds the catalog mutex and owns the transaction.
function marketplace_move(PDO $pdo, int $lot, int $position, mixed $version, int $actor): void {
    $current = marketplace_order($pdo);
    if (!is_string($version) || !hash_equals(marketplace_order_version($current),$version)) {
        throw new DomainException('De marktvolgorde is intussen gewijzigd. Vernieuw de pagina.');
    }
    if ($position < 1 || $position > count($current)) throw new InvalidArgumentException('Marktpositie buiten bereik.');
    $ids = auction_move_ids(array_keys($current),$lot,$position);
    if ($ids === array_map('intval',array_keys($current))) return;
    $update = $pdo->prepare('UPDATE lots SET market_position=? WHERE id=?');
    foreach ($ids as $index => $id) {
        $newPosition = $index+1;
        if ((int)$current[$id] === $newPosition) continue;
        $update->execute([$newPosition,$id]);
        lot_audit_touch($pdo,$id,$actor);
    }
}

function marketplace_latest_event(PDO $pdo, int $id): ?array {
    $stmt = $pdo->prepare('SELECT id,sale_price FROM marketplace_sale_events WHERE lot_id=? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

// The caller holds the catalog mutex and owns the transaction.
function marketplace_record(PDO $pdo, int $id, string $action, mixed $amount, mixed $version, int $actor): void {
    $stmt = $pdo->prepare("SELECT id, lot_number, status, auction_only FROM lots WHERE id=? AND sale_location='markt' FOR UPDATE");
    $stmt->execute([$id]);
    $lot = $stmt->fetch();
    if (!$lot || ($action === 'sale' && ($lot['status'] !== 'published' || $lot['auction_only']))
        || ($action !== 'sale' && $lot['status'] !== 'sold')) {
        throw new DomainException('Dit marktkavel is intussen gewijzigd of niet meer beschikbaar. Vernieuw de pagina.');
    }
    $last = marketplace_latest_event($pdo,$id);
    $previous = $last['sale_price'] ?? null;
    if ((string)($last['id'] ?? '0') !== $version || ($action === 'correction' && $previous === null)) {
        throw new DomainException('De verkoopgegevens zijn intussen gewijzigd of ontbreken. Vernieuw de pagina.');
    }
    $price = null;
    if ($action !== 'reversal') {
        if (!is_string($amount) || !lot_positive_whole_euro_valid($amount)) {
            throw new InvalidArgumentException('Vul een verkoopprijs in hele euro’s in, vanaf € 1.');
        }
        $price = (string)(int)$amount;
        if ($action === 'correction' && $price === (string)$previous) return;
    }
    $stmt = $pdo->prepare('SELECT name FROM admins WHERE id=?');
    $stmt->execute([$actor]);
    $name = $stmt->fetchColumn();
    $stmt = $pdo->prepare('INSERT INTO marketplace_sale_events
        (lot_id,lot_number,event_type,previous_price,sale_price,actor_id,actor_name,occurred_at)
        VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP())');
    $stmt->execute([$id,$lot['lot_number'],$action,$action === 'sale' ? null : $previous,$price,$actor,
        admin_name_label($name === false ? null : $name)]);
    if ($action !== 'correction') {
        $pdo->prepare('UPDATE lots SET status=? WHERE id=?')->execute([$action === 'sale' ? 'sold' : 'published',$id]);
    }
    lot_audit_touch($pdo,$id,$actor);
}
