<?php
declare(strict_types=1);

const PUBLIC_ORDER_LOTS = "l.status IN ('published','sold')";
const PUBLIC_ORDER_ARTISTS = "s.seller_type='kunstenaar' AND s.artist_published=1 AND s.artist_name<>''";

function public_order_lot_is_visible(?string $status): bool {
    return in_array($status, ['published', 'sold'], true);
}

function public_catalog_recently_published(?string $publishedAt): bool {
    if ($publishedAt === null) return false;
    $now = time();
    $timestamp = strtotime($publishedAt . ' UTC');
    return $timestamp !== false && $timestamp <= $now && $timestamp > $now - 7 * 86400;
}

function public_catalog_record_lot_publication(PDO $pdo, int $id): void {
    $pdo->prepare('UPDATE lots SET published_at=UTC_TIMESTAMP(), updated_at=updated_at WHERE id=?')->execute([$id]);
}

function public_lot_order_columns(bool $auctionView = false): array {
    $columns = ['public_position' => true];
    if ($auctionView) $columns['auction_number'] = true;
    return $columns + ['lot_number' => false, 'id' => false];
}

function public_artist_order_columns(): array {
    return ['public_position' => true, 'artist_name' => false, 'id' => false];
}

function public_catalog_order_terms(array $columns, string $alias, bool $nonNull = false): array {
    $terms = [];
    foreach ($columns as $column => $nullable) {
        $field = "$alias.$column";
        if ($nullable) $terms[] = "$field IS NULL";
        // When comparing tuples, the preceding null flag already distinguishes NULL from zero.
        $terms[] = $nullable && $nonNull ? "COALESCE($field, 0)" : $field;
    }
    return $terms;
}

function public_lot_order_sql(bool $auctionView = false): string {
    return implode(', ', public_catalog_order_terms(public_lot_order_columns($auctionView), 'l'));
}

function public_artist_order_sql(): string {
    return implode(', ', public_catalog_order_terms(public_artist_order_columns(), 's'));
}

/** SQL fragments are built only from the fixed catalog order columns and aliases. */
function public_catalog_neighbor_clause(array $columns, string $alias, string $anchor, bool $previous): string {
    $candidate = implode(', ', public_catalog_order_terms($columns, $alias, true));
    $current = implode(', ', public_catalog_order_terms($columns, $anchor, true));
    $operator = $previous ? '<' : '>';
    $order = public_catalog_order_terms($columns, $alias);
    if ($previous) $order = array_map(static fn(string $term): string => "$term DESC", $order);
    return "AND ($candidate) $operator ($current) ORDER BY " . implode(', ', $order) . ' LIMIT 1';
}

/** Caller holds the catalog lock and transaction, also during publication. */
function public_catalog_save_positions(PDO $pdo, bool $artists, array $ordered, array $previous): void {
    if (!$pdo->inTransaction()) throw new LogicException('Transactie vereist.');
    $save = $pdo->prepare($artists
        ? "UPDATE lot_sellers SET public_position=?, updated_at=updated_at WHERE id=? AND seller_type='kunstenaar'"
        : 'UPDATE lots SET public_position=?, updated_at=updated_at WHERE id=?');
    foreach ($ordered as $index => $id) {
        $position = $index + 1;
        if ((int)$previous[$id] !== $position) $save->execute([$position, $id]);
    }
}

/** Move a newly visible record ahead of the visible list, preserving existing relative order. */
function public_catalog_prepend(PDO $pdo, bool $artists, int $id): void {
    $select = $artists
        ? 'SELECT s.id,s.public_position FROM lot_sellers s WHERE ' . PUBLIC_ORDER_ARTISTS . ' ORDER BY ' . public_artist_order_sql()
        : 'SELECT l.id,l.public_position FROM lots l WHERE ' . PUBLIC_ORDER_LOTS . ' ORDER BY ' . public_lot_order_sql();
    $previous = $pdo->query($select)->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!array_key_exists($id, $previous)) return;
    $remaining = array_filter(array_keys($previous), static fn(int $currentId): bool => $currentId !== $id);
    public_catalog_save_positions($pdo, $artists, [$id, ...$remaining], $previous);
}
