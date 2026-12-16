<?php
declare(strict_types=1);
// Read-only source contract for the public portrait-led artists directory.
$root = dirname(__DIR__);
$page = file_get_contents($root.'/catalogus-public/kunstenaars.php');
$profile = file_get_contents($root.'/catalogus-public/kunstenaar.php');
$home = file_get_contents($root.'/catalogus-public/index.php');
$css = file_get_contents($root.'/catalogus-public/assets/catalogus.css');
if (!is_string($page) || !is_string($profile) || !is_string($home) || !is_string($css)) {
    throw new RuntimeException('Artist directory source missing');
}
$required = [
    'site online gate' => 'require_public_site_online()',
    'artist overview publication gate' => '($settings[\'show_artists_overview\'] ?? 1)',
    'artist type' => "s.seller_type='kunstenaar'",
    'artist publication guard' => 's.artist_published=1',
    'artist publication independent of lot publication' => 's.artist_published=1',
    'disabled overview does not query artists' => 'if ($artistsOverviewEnabled) {',
    'disabled overview displays coming-soon message' => 'Binnenkort vind je hier een overzicht van de deelnemende kunstenaars.',
    'one portrait per artist' => "si.image_kind='portrait' AND si.slot=1",
    'portrait link to profile' => 'url(\'kunstenaar.php\',[\'id\'=>(int)$artist[\'id\'], \'van\'=>\'kunstenaars\'])',
    'image URL escaped' => 'src="<?=e(public_photo_url(catalog_overview_photo_path($portrait, __DIR__), [\'kunstenaar\' => (int)$artist[\'id\']]))?>"',
    'artist name escaped' => '<?=e($name)?>',
    'safe live upload path' => 'uploads/[0-9]{4}/[0-9]{2}/[a-f0-9]{32}',
    'isolated fixture guard' => "getenv('LOCAL_PREVIEW_ISOLATED') === '1'",
    'preview configuration guard' => "cfg('setup_key') === 'local-preview-only-nonproduction'",
    'notice threshold' => '$artistsOverviewEnabled && count($artists) < 3',
    'notice for fewer than three artists' => 'Binnenkort worden er nog meer kunstenaars bekend gemaakt.',
    'responsive cards' => 'artists-overview-grid',
    'canonical' => 'https://41lokeren.be/kunstenaars.php',
];
foreach ($required as $label=>$needle) {
    if (!str_contains($page,$needle)) throw new RuntimeException('Artist directory missing '.$label);
}
if (str_contains($page, 'AND EXISTS (') || str_contains($page, "l.status IN ('published','sold')")) throw new RuntimeException('Artist directory must not require published lots');
if (preg_match('/SELECT\\s+s\\.\\*/i',$page)) throw new RuntimeException('Artist directory may not select seller private fields');
if (preg_match('/\\$artist\\[(?:\\x27|\\x22)(?:email|bank_account_iban|mobile_number|street|created_by_name)/i',$page)) {
    throw new RuntimeException('Artist directory must not expose seller private fields');
}
if (!str_contains($home,"url('kunstenaars.php')")) throw new RuntimeException('Artist directory missing from home navigation');
if (!str_contains($profile,'Kunstenaar niet gevonden.')) throw new RuntimeException('Artist profile gate missing');
if (!str_contains($css,'.artists-overview-card') || !str_contains($css,'@media(max-width:580px)')) {
    throw new RuntimeException('Artist directory layout missing mobile breakpoints');
}
if (!str_contains($css,'@media(max-width:1100px){.artists-overview-grid{grid-template-columns:repeat(3,minmax(0,1fr))}')) {
    throw new RuntimeException('Artist directory must show three columns on wider tablets');
}
echo "PASS public artist directory, portrait links, publication privacy and responsive layout.\n";
