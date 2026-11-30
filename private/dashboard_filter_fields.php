<?php declare(strict_types=1); ?>
<div class="dashboard-filter-fields" data-dashboard-filter-part="facets">
  <?php foreach ($dashboardFacets as $name=>[$label,$allLabel,$options,$selected,$selectedLabel]): ?>
    <?php $unavailable=$selected!=='' && !array_key_exists($selected,$options); ?>
    <?php if (count($options)>1 || $unavailable): ?>
      <?php if ($unavailable): ?><input type="hidden" name="<?=e($name)?>" value="<?=e($selected)?>"><?php endif; ?>
      <label><span class="sr-only"><?=e($label)?></span><select name="<?=e($name)?>">
        <option value=""><?=e($allLabel)?></option>
        <?php if ($unavailable): ?><option disabled selected><?=e($selectedLabel)?> (geen resultaten)</option><?php endif; ?>
        <?php foreach ($options as $value=>$optionLabel): ?>
          <option value="<?=e((string)$value)?>" <?=$selected===(string)$value?'selected':''?>><?=e($optionLabel)?></option>
        <?php endforeach; ?>
      </select></label>
    <?php elseif ($selected!==''): ?>
      <input type="hidden" name="<?=e($name)?>" value="<?=e($selected)?>">
    <?php endif; ?>
  <?php endforeach; ?>
</div>
