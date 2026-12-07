<?php
declare(strict_types=1);
// Disposable CI MySQL only. No production credentials or paths.
$host=getenv('CI_DB_HOST') ?: '127.0.0.1';
$db=getenv('CI_DB_NAME') ?: 'auction_test';
if ($host!=='127.0.0.1' || $db!=='auction_test') throw new RuntimeException('Refusing non-isolated database');
$pdo=new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4",getenv('CI_DB_USER') ?: 'root',getenv('CI_DB_PASSWORD') ?: '',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
require dirname(__DIR__).'/private/catalog_reset.php';
require dirname(__DIR__).'/private/lot_form.php';
// Clear lots left by the preceding HTTP suite in this disposable database.
$pdo->exec('DELETE FROM lot_images');
$pdo->exec('DELETE FROM lots');
$pdo->exec('DELETE FROM issued_lot_numbers');

$sellerInsert=$pdo->prepare('INSERT INTO lot_sellers (seller_type,name,artist_published) VALUES (?,?,?)');
$sellerInsert->execute(['kunstenaar','Fictieve kunstenaar gekoppeld',1]);
$linkedArtist=(int)$pdo->lastInsertId();
$sellerInsert->execute(['particulier','Fictieve verkoper zonder kavels',0]);
$pdo->exec("INSERT INTO issued_lot_numbers (lot_number) VALUES (31),(32),(33)");
$st=$pdo->prepare("INSERT INTO lots (lot_number,title,description,details,status,sale_location,auction_number) VALUES (?,?,'','','draft',?,?)");
$st->execute([31,'one','veiling',1]);
$st->execute([32,'two','veiling',2]);
$st->execute([33,'three','veiling',3]);
$pdo->prepare('UPDATE lots SET seller_id=? WHERE lot_number=31')->execute([$linkedArtist]);
$artistPhoto='uploads/2026/10/'.str_repeat('b',32).'.webp';
$lotPhoto='uploads/2026/10/'.str_repeat('a',32).'.webp';
$pdo->prepare("INSERT INTO seller_images (seller_id,image_kind,slot,path) VALUES (?,'work',1,?)")
  ->execute([$linkedArtist,$artistPhoto]);
$lotImage=$pdo->prepare('INSERT INTO lot_images (lot_id,path,sort_order) SELECT id,?,? FROM lots WHERE lot_number=31');
$lotImage->execute([$lotPhoto,1]);
$lotImage->execute([$artistPhoto,2]);
$sellersBefore=$pdo->query('SELECT * FROM lot_sellers ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$photosBefore=$pdo->query('SELECT * FROM seller_images ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$res=reset_catalog_lots($pdo);
if($res!==['deleted'=>3,'paths'=>[$lotPhoto]]) throw new RuntimeException('Reset must only report deleted lots and lot-only photos');
foreach(['lots','lot_images','issued_lot_numbers'] as $table) {
  if((int)$pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn()!==0) throw new RuntimeException("Reset left rows in $table");
}
if($pdo->query('SELECT * FROM lot_sellers ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)!==$sellersBefore
  || $pdo->query('SELECT * FROM seller_images ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)!==$photosBefore) {
  throw new RuntimeException('Reset changed sellers, artists or artist photos');
}
$lotNumber=first_available_lot_number($pdo->query('SELECT lot_number FROM issued_lot_numbers')->fetchAll(PDO::FETCH_COLUMN));
$auctionNumber=next_auction_number($pdo);
if($lotNumber!==1 || $auctionNumber!==1) throw new RuntimeException('Both numbering sequences must restart at 1');
$pdo->prepare('INSERT INTO issued_lot_numbers (lot_number) VALUES (?)')->execute([$lotNumber]);
$st->execute([$lotNumber,'new','veiling',$auctionNumber]);
echo "PASS isolated MySQL reset removes lots and reservations and preserves artists, sellers and their photos\n";
