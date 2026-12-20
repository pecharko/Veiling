<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$lotEditor=file_get_contents($root.'/catalogus-public/admin/kavel.php');
$lotAudit=file_get_contents($root.'/private/lot_audit.php');
$lotMigration=file_get_contents($root.'/database/migrations/20261111_lot_audit.sql');
$lotForm=file_get_contents($root.'/private/lot_form.php');
$auction=file_get_contents($root.'/private/auction_organisation.php');
$auctionPage=file_get_contents($root.'/catalogus-public/admin/veiling-organisatie.php');
$sellerLib=file_get_contents($root.'/private/lot_sellers.php');
$sellerList=file_get_contents($root.'/catalogus-public/admin/verkopers.php');
$sellerEditor=file_get_contents($root.'/catalogus-public/admin/verkoper.php');
$roles=file_get_contents($root.'/catalogus-public/admin/rollen.php');
$snapshot=file_get_contents($root.'/private/snapshots.php');
$preview=file_get_contents($root.'/dev/preview/seed.php');
foreach(compact('lotEditor','lotAudit','lotMigration','lotForm','auction','auctionPage','sellerLib','sellerList','sellerEditor','roles','snapshot','preview') as $name=>$source)
  if(!is_string($source)) throw new RuntimeException('Missing source: '.$name);
foreach(['ADD COLUMN last_edited_by_admin_id','ADD COLUMN last_edited_at'] as $term)
  if(!str_contains($lotMigration,$term))throw new RuntimeException('Lot audit migration missing '.$term);
foreach(['last_edited_by_admin_id','last_edited_at','41lokeren-v13-catalog-only'] as $term)
  if(!str_contains($snapshot,$term))throw new RuntimeException('Snapshot missing '.$term);
foreach(['lot_effective_fields_changed($lot,$values)','lot_audit_touch($pdo,$id',
  'Laatste wijziging:','Aangemaakt door:','lot_audit_label('] as $term)
  if(!str_contains($lotEditor,$term))throw new RuntimeException('Lot audit UI/write missing '.$term);
if(!str_contains($lotForm,'function lot_effective_fields_changed('))
  throw new RuntimeException('No-op comparison missing');
if(!str_contains($auction,'function auction_apply_order(PDO $pdo, array $ids, int $actorId)')
  || !str_contains($auction,'lot_audit_touch($pdo,(int)$id,$actorId)')
  || !str_contains($auctionPage,"auction_apply_order(\$pdo, \$ordered, (int)\$_SESSION['admin_id'])"))
  throw new RuntimeException('Changed auction numbers must record an authenticated last editor');
if(!str_contains($lotAudit,'UTC_TIMESTAMP()'))
  throw new RuntimeException('Explicit audit timestamp missing');
if(!str_contains($preview,'20261111_lot_audit.sql'))
  throw new RuntimeException('Isolated preview lot audit migration missing');
foreach(['function seller_can_edit(','seller_require_edit','seller_can_edit($role,$actorId,$current)',
  'seller_can_delete_as_owner($role,$actorId,$record)'] as $term)
  if(!str_contains($sellerLib,$term))throw new RuntimeException('Seller ownership protection missing '.$term);
foreach(['seller_require_edit($pdo','seller_can_edit(effective_admin_role()'] as $term)
  if(!str_contains($sellerEditor.$sellerList,$term)) throw new RuntimeException('Seller view/write guard missing '.$term);
foreach(['Eigen aangemaakte verkopers','Verkopers van andere gebruikers bewerken of verwijderen'] as $term)
  if(!str_contains($roles,$term))throw new RuntimeException('Role documentation missing '.$term);
require_once $root.'/private/lot_sellers.php';
$other=['created_by_admin_id'=>20];
if(seller_can_edit('assistant',10,$other)
  || !seller_can_edit('assistant',20,$other)
  || !seller_can_edit('veilingmeester',10,$other)
  || !seller_can_edit('administrator',10,$other))
  throw new RuntimeException('Seller ownership helper gave incorrect permission');

$assignedArtist=['seller_type'=>'kunstenaar','created_by_admin_id'=>20,'buddy_admin_id'=>30,'artist_published'=>2];
if (!seller_can_edit('assistant',20,$assignedArtist) || !seller_can_edit('assistant',30,$assignedArtist)
  || seller_can_edit('assistant',40,$assignedArtist) || seller_can_delete_as_owner('assistant',30,$assignedArtist))
  throw new RuntimeException('Buddy did not add limited edit access alongside the maker');
$assignedArtist['artist_published']=1;
if (!seller_can_edit('assistant',30,$assignedArtist) || seller_can_edit_artist_fields('assistant',$assignedArtist)
  || !seller_can_edit_artist_fields('veilingmeester',$assignedArtist))
  throw new RuntimeException('Published artist field access is incorrect');
require_once $root.'/private/lot_permissions.php';
$linkedLot=['status'=>'draft','seller_id'=>1,'created_by_admin_id'=>20,'buddy_admin_id'=>40,'effective_buddy_id'=>30];
if (!lot_can_edit('assistant',20,$linkedLot) || !lot_can_edit('assistant',30,$linkedLot)
  || !lot_can_delete('assistant',20,$linkedLot) || lot_can_delete('assistant',30,$linkedLot)
  || lot_can_edit('assistant',40,$linkedLot) || lot_can_edit('assistant',30,['status'=>'published']+$linkedLot))
  throw new RuntimeException('Linked lot access did not respect the maker, inherited buddy and publication status');
$linkedLot['effective_buddy_id']=null;
if (lot_can_edit('assistant',40,$linkedLot))
  throw new RuntimeException('Linked lot without a buddy must not inherit a stale standalone assignment');
echo "PASS lot audit, maker ownership and buddy permissions.\n";
