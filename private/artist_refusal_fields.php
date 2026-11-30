<?php declare(strict_types=1); ?>
<?=csrf_field()?>
<input type="hidden" name="action" value="refuse">
<input type="hidden" name="seller_id" value="<?=(int)$refusalId?>">
<?php if ($refusalExternal): ?>
  <label><input type="checkbox" name="notify" value="1"> Wil je de kunstenaar via e-mail verwittigen?</label>
  <label>Bericht van noreply@41lokeren.be
    <textarea name="message" maxlength="2000" rows="8"><?=e(artist_refusal_message($refusalName))?></textarea>
  </label>
<?php endif; ?>
<button class="secondary seller-delete" type="submit">Weigering bevestigen</button>
