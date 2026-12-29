<?php
declare(strict_types=1);

if (!isset($invitationForArtist)) {
    http_response_code(404);
    exit;
}
$invitationImage = $invitationForArtist
    ? 'schilderspenselen-illustratie.webp'
    : 'kunstwerk-op-schildersezel-illustratie.webp';
$invitationUrl = $invitationForArtist
    ? url('kunstenaar-interesse.php', ['van' => 'kunstenaars'])
    : url('kunstwerk-interesse.php');
?>
<article class="invitation-tile">
  <img src="<?=e(public_photo_url('assets/' . $invitationImage))?>" alt="" width="640" height="640" loading="lazy" decoding="async">
  <h2><?= $invitationForArtist ? 'Jouw naam en werk hier?' : 'Jouw kunstwerk hier?' ?></h2>
  <p><?= $invitationForArtist ? 'Ben jij kunstenaar of creatief maker?' : 'Heb je een kunstwerk of bijzonder object?' ?></p>
  <p><?= $invitationForArtist
      ? 'We vullen onze catalogus de komende maanden verder aan. Wil jij jouw kunst tentoonstellen en verkopen ten voordele van het goede doel?'
      : 'Geef je kunstwerk, antiek of vintage een tweede leven. Bied het aan voor de veiling en steun het goede doel.' ?></p>
  <a href="<?=e($invitationUrl)?>">
    <?= $invitationForArtist ? 'Ik wil deelnemen' : 'Werk aanbieden' ?> <span aria-hidden="true">→</span>
  </a>
  <p class="invitation-tile-note">Persoonlijke begeleiding door ons veilingteam
    <?php if ($invitationDeadline): ?><br>Deadline inzendingen: <time datetime="<?=e($invitationDeadline)?>"><?=e(date_nl($invitationDeadline))?></time><?php endif; ?>
  </p>
</article>
