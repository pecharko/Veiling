<?php
declare(strict_types=1);

/** Resolve the authenticated actor against DB data, never from POST input. */
function seller_actor_name(PDO $pdo,int $actorId): string {
  if ($actorId<=0) throw new InvalidArgumentException('Ongeldige ingelogde beheerder.');
  $st=$pdo->prepare('SELECT name,email FROM admins WHERE id=?');
  $st->execute([$actorId]);
  $actor=$st->fetch(PDO::FETCH_ASSOC);
  if (!$actor) throw new InvalidArgumentException('Ingelogde beheerder niet gevonden.');
  $name=trim((string)($actor['name']??''));
  return $name!=='' ? $name : (string)$actor['email'];
}

/** Store the latest actual transition within the caller's status transaction. */
function seller_record_artist_status_change(PDO $pdo,int $sellerId,int $previous,int $status,string $actorName): void {
  $st=$pdo->prepare('INSERT INTO artist_status_audit (seller_id,previous_status,new_status,changed_by_name,changed_at)
    VALUES (?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE previous_status=?,new_status=?,changed_by_name=?,changed_at=UTC_TIMESTAMP()');
  $st->execute([$sellerId,$previous,$status,$actorName,$previous,$status,$actorName]);
}
