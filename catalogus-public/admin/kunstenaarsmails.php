<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/bootstrap.php';
require_once dirname(__DIR__, 2) . '/private/catalog_mutex.php';
require_once dirname(__DIR__, 2) . '/private/lot_sellers.php';
require_auth();
$role = effective_admin_role();
if (!seller_can_publish_artist($role)) {
  http_response_code(403);
  exit('Alleen administrators en veilingmeesters hebben toegang tot de kunstenaarsmails.');
}
$canRemoveMail = $role === 'administrator';
header('Cache-Control: no-store, private');

$pdo = db();
if (is_post()) {
  if (!$canRemoveMail) {
    http_response_code(403);
    exit('Alleen administrators mogen mails uit de wachtrij verwijderen.');
  }
  check_csrf();
  $queueId = filter_var($_POST['queue_id'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
  if ($queueId === false) {
    http_response_code(400);
    exit('Ongeldig mailnummer.');
  }
  catalog_lock_for_request($pdo);
  $delete = $pdo->prepare('DELETE FROM artist_publication_mail_queue WHERE id=?');
  $delete->execute([$queueId]);
  if ($delete->rowCount() === 1) {
    flash('De mail is uit de wachtrij verwijderd.');
  } else {
    flash('Deze mail staat niet meer in de wachtrij.', 'warning');
  }
  redirect('admin/kunstenaarsmails.php');
}

$pending = $pdo->query('SELECT q.id, q.is_profile_update, q.profile_update_approved, s.artist_name, s.email
  FROM artist_publication_mail_queue q JOIN lot_sellers s ON s.id=q.seller_id
  ORDER BY q.id')->fetchAll();
$sent = $pdo->query('SELECT artist_name, is_profile_update, sent_at, mail_kind
  FROM artist_publication_mail_history ORDER BY id DESC LIMIT 10')->fetchAll();
$enabled = seller_artist_publication_mail_enabled($pdo);
$kindLabel = static fn(array $row): string => match ($row['mail_kind'] ?? null) {
  'receipt' => 'Ontvangstbevestiging',
  'refusal' => 'Weigering',
  default => (int)$row['is_profile_update'] === 1 ? 'Pagina bijgewerkt' : 'Publicatie',
};

admin_top('Kunstenaarsmails');
?>
<?php if ($role === 'administrator'): ?>
  <p><a class="secondary" href="<?=e(url('admin/instellingen.php'))?>">← Terug naar Veilinginfo</a></p>
<?php else: ?>
  <p><a class="secondary" href="<?=e(url('admin/kunstenaars.php'))?>">← Terug naar kunstenaars</a></p>
<?php endif; ?>
<div class="dashboard-modern">
  <section class="dashboard-panel" aria-labelledby="artist-mail-queue">
    <h2 id="artist-mail-queue">Wachtrij</h2>
    <p>Verzending van publicatie- en updatemails staat <strong><?=$enabled ? 'aan' : 'uit'?></strong>.</p>
    <?php if ($pending): ?>
      <div class="dashboard-table-scroll">
        <table class="dashboard-table">
          <thead><tr><th scope="col">Kunstenaar</th><th scope="col">E-mailadres</th><th scope="col">Melding</th><?php if ($canRemoveMail): ?><th scope="col">Actie</th><?php endif; ?></tr></thead>
          <tbody>
            <?php foreach ($pending as $mail): ?>
              <tr>
                <td><?=e($mail['artist_name'])?></td>
                <td><?=e($mail['email'])?></td>
                <td><?=e($kindLabel($mail))?>
                  <?php if ((int)$mail['is_profile_update']===1 && (int)$mail['profile_update_approved']===0): ?>
                    <br><small>Geen akkoord voor verzending</small>
                  <?php endif; ?>
                </td>
                <?php if ($canRemoveMail): ?>
                  <td>
                    <form method="post" onsubmit="return confirm('Deze mail uit de wachtrij verwijderen?');">
                      <?=csrf_field()?>
                      <input type="hidden" name="queue_id" value="<?=(int)$mail['id']?>">
                      <button class="secondary" type="submit" aria-label="<?=e('Verwijder mail voor '.$mail['artist_name'])?>">Verwijderen</button>
                    </form>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p>Er staan geen mails in de wachtrij.</p>
    <?php endif; ?>
  </section>
  <section class="dashboard-panel" aria-labelledby="artist-mail-history">
    <h2 id="artist-mail-history">10 laatst verzonden mails</h2>
    <p>Deze meldingen zijn aan de mailserver aangeboden.</p>
    <?php if ($sent): ?>
      <div class="dashboard-table-scroll">
        <table class="dashboard-table">
          <thead><tr><th scope="col">Kunstenaar</th><th scope="col">Melding</th><th scope="col">Verzonden (Brussel)</th></tr></thead>
          <tbody>
            <?php foreach ($sent as $mail): ?>
              <tr>
                <td><?=e($mail['artist_name'])?></td>
                <td><?=e($kindLabel($mail))?></td>
                <td><?=e(seller_audit_time($mail['sent_at']))?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p>Er zijn nog geen verzonden mails geregistreerd.</p>
    <?php endif; ?>
  </section>
  <section class="dashboard-panel" aria-labelledby="artist-mail-help">
    <h2 id="artist-mail-help">Wanneer krijgt een kunstenaar een mail?</h2>
    <dl>
      <dt><strong>Ontvangstbevestiging</strong></dt>
      <dd>Automatisch na een geslaagde inzending van het kunstenaarsformulier, ongeacht de publicatie- of mailinstellingen.</dd>
      <dt><strong>Publicatie</strong></dt>
      <dd>Als de administrator of veilingmeester een profiel publiceert. Bij het aanzetten van het kunstenaarsoverzicht kan de administrator ervoor kiezen om de al gepubliceerde kunstenaars te mailen.</dd>
      <dt><strong>Pagina bijgewerkt</strong></dt>
      <dd>Als de administrator of veilingmeester de publieke tekst, links of foto’s van een gepubliceerd profiel wijzigt en <strong>Mail de kunstenaar over deze wijziging</strong> aanvinkt.</dd>
      <dt><strong>Weigering</strong></dt>
      <dd>Als een veilingmeester of administrator een externe inzending weigert en ervoor kiest om de kunstenaar te verwittigen.</dd>
    </dl>
    <p>Publicatie- en updatemails vertrekken pas als de administrator de website online heeft gezet, het kunstenaarsoverzicht zichtbaar heeft gemaakt en de mailschakelaar heeft aangezet.</p>
  </section>
</div>
<?php admin_bottom(); ?>
