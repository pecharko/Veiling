<?php
declare(strict_types=1);
$overview=file_get_contents(dirname(__DIR__).'/catalogus-public/admin/verkopers.php');
$editor=file_get_contents(dirname(__DIR__).'/catalogus-public/admin/verkoper.php');
$css=file_get_contents(dirname(__DIR__).'/catalogus-public/admin/admin.css');
if (!is_string($overview) || !is_string($editor) || !is_string($css)) throw new RuntimeException('Seller layout source missing.');
foreach ([
  'class="dashboard-modern seller-manager"',
  'class="dashboard-panel"',
  'class="dashboard-panel-heading"',
  'class="dashboard-filters seller-filters ',
  'class="dashboard-table seller-table"',
  'class="dashboard-edit"',
  'url($editorUrl)',
  'url($editorUrl,[\'id\'=>(int)$r[\'id\']])',
] as $required) {
  if (!str_contains($overview,$required)) throw new RuntimeException('Missing seller overview element: '.$required);
}
foreach ([
  'id="seller-form"',
  'class="seller-fields-grid"',
  'class="seller-form-actions"',
  'id="seller-artist-fields"',
  'name="bank_account_iban"',
  'seller_save($pdo,$editId,$_POST,$actorId,$actorRole,$artistStatus)',
  'Terug naar verkopers',
  'require_auth()',
] as $required) {
  if (!str_contains($editor,$required)) throw new RuntimeException('Missing seller editor element: '.$required);
}
foreach (['name','email','artist_name'] as $field) {
  if (!preg_match('/<input(?=[^>]*name="'.preg_quote($field,'/').'")(?=[^>]*\\brequired\\b)[^>]*>/s', $editor))
    throw new RuntimeException('Required seller input missing: '.$field);
}
foreach (['street','house_number','postal_code','municipality'] as $field) {
  if (str_contains($editor,'name="'.$field.'"'))
    throw new RuntimeException('Removed address field still appears: '.$field);
}
if (!str_contains($editor,'<textarea name="internal_comment"'))
  throw new RuntimeException('Seller editor is missing the private comment');
if (!str_contains($editor,"input.required=artist && input.name==='artist_name';") || !str_contains($editor,'input.disabled=!artist'))
  throw new RuntimeException('Artist required fields must toggle with seller type');
if (str_contains($overview,'id="seller-form"') || str_contains($overview,'name="bank_account_iban"')
    || str_contains($overview,'seller_save(')) throw new RuntimeException('Seller overview must not embed new/edit form.');
foreach (['Kunstenaars','Particuliere verkopers','foreach($groupRows as $r)','seller-list-<?=e($groupType)?>-heading'] as $required) {
  if (!str_contains($overview,$required)) throw new RuntimeException('Missing separate seller group: '.$required);
}
if (str_contains($overview, '<th scope="col">Type</th>'))
  throw new RuntimeException('Redundant seller type column must be absent from both grouped tables.');
if (!str_contains($overview, "<th scope=\"col\">Portret</th><th scope=\"col\">Kunstenaar</th>"))
  throw new RuntimeException('Artist table must show portrait and artist name instead of private name.');
if (!str_contains($overview, "<th scope=\"col\">Naam</th><th scope=\"col\">Buddy</th><th scope=\"col\">Kavels</th><th scope=\"col\">Bank</th><th scope=\"col\">Acties</th>"))
  throw new RuntimeException('Private-seller table must show name, buddy, lots, bank and actions.');
foreach (['seller_images', "image_kind='portrait' AND slot=1", 'seller_artist_has_portrait_path($portrait)', 'seller-portrait-thumb', 'seller-portrait-placeholder', '<?=e(url($portrait))?>', '$groupType===\'kunstenaar\'?10:5'] as $required) {
  if (!str_contains($overview,$required)) throw new RuntimeException('Artist portrait cell missing safety or rendering contract: '.$required);
}
if (!str_contains($css, '.seller-portrait-thumb') || !str_contains($css, '.seller-portrait-placeholder'))
  throw new RuntimeException('Missing compact portrait styles.');
if (!str_contains($overview,'require_auth()')) throw new RuntimeException('Seller overview must require an authenticated role.');
foreach (['.seller-fields-grid','.seller-artist-fields[hidden]','@media(max-width:650px)'] as $required) {
  if (!str_contains($css,$required)) throw new RuntimeException('Missing responsive seller styling: '.$required);
}
// Required marker and label must occupy one header row, so the two artist inputs align.
if (!str_contains($editor, '<span>Kunstenaarsnaam <span class="lot-required">*</span></span><input required name="artist_name"')) {
  throw new RuntimeException('Artist name label must keep required marker inline above input.');
}
// Artist status tiles keep their selection when the search form is submitted.
if (str_contains($overview, '<select name="status"')
    || !str_contains($overview, 'type="hidden" name="status" value="<?=e($filterStatus)?>"')
    || !str_contains($overview, "['unpublished'=>0,'published'=>1,'new'=>2,'refused'=>ARTIST_REFUSED][\$filterStatus]")
    || !str_contains($overview, "\$row['seller_type']==='kunstenaar'")
    || !str_contains($overview, "\$row['seller_type']!==\$sellerScreen")
    || str_contains($overview, 'name="type"')) {
  throw new RuntimeException('Publication status must filter artists only; seller type filter removed.');
}
$artistRoute=file_get_contents(dirname(__DIR__).'/catalogus-public/admin/kunstenaars.php');
$artistEditorRoute=file_get_contents(dirname(__DIR__).'/catalogus-public/admin/kunstenaar-bewerken.php');
if (!is_string($artistRoute) || !is_string($artistEditorRoute)
    || !str_contains($artistRoute, "\$sellerScreen='kunstenaar';")
    || !str_contains($artistEditorRoute, "\$sellerScreen='kunstenaar';")
    || !str_contains($overview, "\$sellerScreen=(\$sellerScreen??'particulier')")
    || !str_contains($editor, 'id="seller-type" value="<?=e($sellerScreen)?>"')
    || str_contains($editor, '<select name="seller_type"')) {
  throw new RuntimeException('Artist/private administration must be isolated and seller type fixed.');
}
echo "PASS split artist/private seller editor screens and fixed seller type.\n";
