<?php
declare(strict_types=1);
// Offline contract: character caps, preserved database columns, catalog overflow and detail field labels.
$root = dirname(__DIR__);
$editor = file_get_contents($root . '/catalogus-public/admin/kavel.php');
$sellerEditor = file_get_contents($root . '/catalogus-public/admin/verkoper.php');
$catalog = file_get_contents($root . '/catalogus-public/kavels.php');
$detail = file_get_contents($root . '/catalogus-public/kavel.php');
$css = file_get_contents($root . '/catalogus-public/assets/kavels.css');
$detailCss = file_get_contents($root . '/catalogus-public/assets/catalogus.css');
if (!is_string($editor) || !is_string($catalog) || !is_string($detail) || !is_string($css)) {
  throw new RuntimeException('Missing public/editor source');
}
function preview_assert(bool $valid, string $message): void {
  if (!$valid) throw new RuntimeException($message);
}
foreach (['title'=>50,'subtitle'=>50] as $field=>$limit) {
  preview_assert((bool)preg_match('~name="'.preg_quote($field,'~').'" value="[^\\n]*?" maxlength="'.$limit.'"~', $editor), "$field HTML limit");
}
foreach (['artist_name'=>50,'artist_url'=>2048] as $field=>$limit) {
  preview_assert((bool)preg_match('~name="'.preg_quote($field,'~').'" maxlength="'.$limit.'"~', $sellerEditor), "$field seller editor cap");
}
preview_assert(!str_contains($editor,'name="artist_name"') && !str_contains($editor,'name="artist_url"'),
  'Artist fields reside in seller registry');
preview_assert(str_contains($editor, '<select name="category">') && str_contains($editor, 'lot_category_exists($pdo,$category)'), 'Category select and server validation');
foreach (['description'=>250,'details'=>100] as $field=>$limit) {
  preview_assert((bool)preg_match('~<textarea\\b[^>]*\\bname="'.preg_quote($field,'~').'"[^>]*\\bmaxlength="'.$limit.'"~', $editor), "$field textarea HTML limit");
  preview_assert(str_contains($editor, 'elseif(mb_strlen($'.$field.')>'.$limit.')'), "$field server validation");
}
preview_assert(str_contains($editor, '<label class="lot-full">Ondertitel<input') && !str_contains($editor, 'Ondertitel / maker / materiaal'), 'Subtitle editor label');
preview_assert(!str_contains($editor, 'lot-subtitle-error') && !str_contains($editor, 'lot-title-error') && !str_contains($editor, 'lot-artist-error'), 'No redundant editor length errors');
preview_assert(str_contains($editor, 'str_replace(["\\r\\n", "\\r"], "\\n", (string)($_POST[\'description\']??\'\'))'), 'Description line endings normalized');
preview_assert(str_contains($editor, 'str_replace(["\\r\\n", "\\r"], "\\n", (string)($_POST[\'details\']??\'\'))'), 'Details line endings normalized');
preview_assert(str_contains($editor, "elseif(mb_strlen(\$subtitle)>50)"), 'Subtitle server length check');
preview_assert(str_contains($editor, 'UPDATE lots SET lot_number=?,title=?,subtitle=?') && str_contains($editor, 'INSERT INTO lots (lot_number,title,subtitle,'), 'Unchanged subtitle DB field');
preview_assert(str_contains($catalog, '<p><?=e($lot[\'subtitle\'])?></p>'), 'Full escaped subtitle');
preview_assert(str_contains($css, 'overflow-wrap: anywhere;'), 'No catalog subtitle overflow');
foreach (['description'=>'Beschrijving','details'=>'Details, afmetingen en staat'] as $field=>$label) {
  $container = $field === 'description' ? 'detail-description' : 'detail-specs';
  $markup = '<?php if($lot[\''.$field.'\']): ?><div class="'.$container.'"><span class="detail-field-label">'.$label.'</span><div class="detail-field-value"><?=nl2br(e($lot[\''.$field.'\']))?></div></div><?php endif; ?>';
  preview_assert(str_contains($detail, $markup), "Labeled and escaped $field");
}
preview_assert(is_string($detailCss) && str_contains($detailCss, '.detail-page-grid .detail-field-label{display:block;'), 'Visible detail field labels');
echo "PASS: editor limits, DB continuity, catalog subtitle wrap and detail labels.\n";
