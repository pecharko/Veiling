<?php
declare(strict_types=1);
require_once __DIR__.'/lot_form.php';
require_once __DIR__.'/lot_audit.php';
require_once __DIR__.'/admin_names.php';

function marketplace_access(PDO $pdo): ?array {
    if (!$pdo->query("SHOW TABLES LIKE 'marketplace_access'")->fetchColumn()) return null;
    $row = $pdo->query('SELECT enabled, assistant_ids FROM marketplace_access WHERE id=1')->fetch();
    return $row ? ['enabled'=>(bool)$row['enabled'], 'assistants'=>json_decode($row['assistant_ids'], true, 512, JSON_THROW_ON_ERROR)] : null;
}

function marketplace_can_access(?array $access, string $role, string $storedRole, int $actor): bool {
    return $access !== null && (in_array($role, ['administrator','veilingmeester'], true)
        || ($role === 'assistant' && $access['enabled']
            && (in_array($actor, $access['assistants'], true)
                || in_array('assistant', admin_role_switch_targets($storedRole), true))));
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
    $stmt = $pdo->prepare('SELECT id,sale_price FROM marketplace_sale_events WHERE lot_id=? ORDER BY id DESC LIMIT 1');
    $stmt->execute([$id]);
    $last = $stmt->fetch();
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
