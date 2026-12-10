<?php
declare(strict_types=1);

function public_lot_order_sql(bool $auctionView = false): string {
    $default = $auctionView ? 'l.auction_number IS NULL, l.auction_number, ' : '';
    return 'l.public_position IS NULL, l.public_position, ' . $default . 'l.lot_number, l.id';
}

function public_artist_order_sql(): string {
    return 's.public_position IS NULL, s.public_position, s.artist_name, s.id';
}
