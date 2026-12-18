<?php
declare(strict_types=1);
require_once __DIR__ . '/admin_names.php';

function buddy_can_assign(string $role): bool {
  return in_array($role, ['administrator','veilingmeester'], true);
}

/** Return a trusted account ID. Hold the account lock through the assignment. */
function buddy_active_account(PDO $pdo, mixed $value): ?int {
  $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if ($id===false) return null;
  $st=$pdo->prepare('SELECT id FROM admins WHERE id=? AND is_active=1 FOR SHARE');
  $st->execute([$id]);
  return $st->fetchColumn()===false ? null : (int)$id;
}

function buddy_require_active(PDO $pdo, mixed $value): int {
  return buddy_active_account($pdo,$value)
    ?? throw new InvalidArgumentException('Kies een actieve gebruiker als buddy.');
}

function buddy_choices(PDO $pdo): array {
  return $pdo->query("SELECT id, COALESCE(NULLIF(TRIM(name),''),email) AS label FROM admins WHERE is_active=1 ORDER BY label,id")
    ->fetchAll(PDO::FETCH_KEY_PAIR);
}

function buddy_label(PDO $pdo, mixed $value): string {
  if (!$value) return 'Zonder buddy';
  $st=$pdo->prepare("SELECT CONCAT(COALESCE(NULLIF(TRIM(name),''),email),IF(is_active=1,'',' (gedeactiveerd)')) FROM admins WHERE id=?");
  $st->execute([$value]);
  return (string)($st->fetchColumn() ?: 'Zonder buddy');
}

function lot_seller_buddy_text(array $seller): string {
  $type=$seller['seller_type']==='kunstenaar' ? 'kunstenaar' : 'verkoper';
  if ($seller['buddy_admin_id']===null) return 'Deze '.$type.' heeft nog geen buddy.';
  $name=admin_name_label($seller['buddy_name']);
  if (!(int)$seller['buddy_active']) $name.=' (gedeactiveerd)';
  return 'De buddy van de '.$type.' is '.$name.'.';
}

/** A linked lot resolves the seller's assignment instead of storing a copy. */
function lot_buddy_expression(): string {
  return 'CASE WHEN l.seller_id IS NULL THEN l.buddy_admin_id
    ELSE (SELECT buddy_admin_id FROM lot_sellers WHERE id=l.seller_id) END';
}
