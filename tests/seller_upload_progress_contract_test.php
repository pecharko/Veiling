<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$list=file_get_contents($root.'/catalogus-public/admin/verkopers.php');
$editor=file_get_contents($root.'/catalogus-public/admin/verkoper.php');
$css=file_get_contents($root.'/catalogus-public/admin/admin.css');
if (!is_string($list) || !is_string($editor) || !is_string($css)) throw new RuntimeException('Missing seller sources.');
foreach (['Aangemaakt door / op','Laatst gewijzigd door / op','class="seller-audit"'] as $removed) {
  if (str_contains($list,$removed)) throw new RuntimeException('Audit column still visible in sellers overview: '.$removed);
}
if (!preg_match("~<thead><tr>.*?<\?php else:\s*\?>(.*?)<\?php endif;\s*\?>\s*</tr>~s", $list, $head)) {
  throw new RuntimeException('Private seller overview headers missing.');
}
preg_match_all('~<th scope="col">([^<]+)</th>~', $head[1], $columns);
if ($columns[1] !== ['Naam','Buddy','Kavels','Bank','Acties']) {
  throw new RuntimeException('Unexpected private seller overview columns.');
}
$sellerColumnCount = count($columns[1]);
if (!preg_match('~if \(!\$groupRows\): \?><tr><td colspan="<\?=\$groupType===\'kunstenaar\'\?\d+:(\d+)\?>"~', $list, $emptyRow)
    || (int)$emptyRow[1] !== $sellerColumnCount) {
  throw new RuntimeException('Empty seller row must span all private seller columns.');
}
foreach (['id="seller-manager-form"','id="seller-save-button"','id="seller-save-progress"','id="seller-upload-progress"','id="seller-save-error"','xhr.upload.addEventListener(\'progress\'','xhr.upload.addEventListener(\'load\'','xhr.setRequestHeader(\'X-Requested-With\'','xhr.responseType=\'json\'','xhr.status===422','saving=true','document.querySelectorAll(\'.seller-save-trigger\')','submits.forEach(button=>{button.disabled=true','submits.forEach(button=>{button.disabled=false','window.location.assign(target.href)','role="status"'] as $required) {
  if (!str_contains($editor,$required)) throw new RuntimeException('Seller upload indicator missing '.$required);
}
foreach (['$ajaxSave=is_post()','$ajaxReply(200','$ajaxReply(422','check_csrf()','seller_save($pdo,$editId,$_POST,$actorId,$actorRole,$artistStatus)'] as $required) {
  if (!str_contains($editor,$required)) throw new RuntimeException('Seller save behavior missing '.$required);
}
// A hidden <input name="action"> shadows HTMLFormElement.action in the DOM.
// The AJAX upload must read the actual action *attribute* or current page URL,
// never the named input object (which produces /[object%20HTMLInputElement]).
if (!str_contains($editor, 'name="action" value="save"')) throw new RuntimeException('Seller form action-name collision fixture missing.');
if (!str_contains($editor, "xhr.open('POST',form.getAttribute('action') || window.location.href);")) {
  throw new RuntimeException('Seller AJAX POST target must come from the form action attribute, not the shadowed DOM property.');
}
if (str_contains($editor, "xhr.open('POST',form.action")) throw new RuntimeException('Seller AJAX URL still uses shadowed form.action.');
if (!str_contains($editor,'class="seller-audit-summary"') || strpos($editor,'class="seller-audit-summary"')<strpos($editor,'class="seller-photo-delete-grid"')) throw new RuntimeException('Seller audit must remain at page bottom.');
if (!str_contains($css,'.seller-save-progress[hidden]')) throw new RuntimeException('Missing upload styling.');
echo "PASS seller list omits audit columns, editor tracks upload and keeps bottom audit.\n";
