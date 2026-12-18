<?php
declare(strict_types=1);
require dirname(__DIR__, 2) . '/private/bootstrap.php';
require_auth();
admin_top('Rollen & rechten');
?>
<section class="dashboard-panel">
  <h2>Wie kan wat doen?</h2>
  <p>De actieve rol bepaalt welke acties toegestaan zijn. Assistenten mogen conceptkavels, verkopers en niet-gepubliceerde kunstenaars bewerken als ze maker of buddy zijn. Bij gepubliceerde kunstenaars kan een assistent die buddy is alleen de algemene en bankgegevens aanpassen. Veilingmeesters en administrators kunnen buddies toewijzen. De bestaande publicatie- en verwijderrechten gelden ook voor dossiers met een buddy. Kunstenaars en particuliere verkopers worden op afzonderlijke schermen beheerd. Het type kan na het aanmaken nooit worden gewijzigd, ook niet door de Administrator.</p><p>Publicatie op de Markt is verboden wanneer een kavel gemarkeerd is als uitsluitend bestemd voor de Veiling. De server weigert een conflicterende publicatie volledig.</p>
  <div class="table-wrap">
    <table>
      <thead><tr><th>Bevoegdheid</th><th>Administrator</th><th>Assistent</th><th>Veilingmeester</th></tr></thead>
      <tbody>
        <tr><td>Nieuw conceptkavel aanmaken</td><td>Ja</td><td>Ja</td><td>Ja</td></tr>
        <tr><td>Eigen conceptkavel bewerken of verwijderen</td><td>Ja</td><td>Ja</td><td>Ja</td></tr>
        <tr><td>Conceptkavel van een andere maker bewerken of verwijderen</td><td>Ja</td><td>Nee</td><td>Ja</td></tr>
        <tr><td>Kavel publiceren of publicatie terugdraaien</td><td>Ja</td><td>Nee</td><td>Ja</td></tr>
        <tr><td>Gepubliceerd kavel bewerken, foto's wijzigen of verwijderen</td><td>Ja</td><td>Nee</td><td>Ja</td></tr>
        <tr><td>Nieuwe verkopers en kunstenaars aanmaken</td><td>Ja</td><td>Ja</td><td>Ja</td></tr>
        <tr><td>Eigen aangemaakte verkopers bewerken of verwijderen (inclusief foto's en bankgegevens)</td><td>Ja</td><td>Ja</td><td>Ja</td></tr>
        <tr><td>Verkopers van andere gebruikers bewerken of verwijderen</td><td>Ja</td><td>Nee</td><td>Ja</td></tr>
        <tr><td>Gepubliceerde kunstenaar bewerken, foto's wijzigen of verwijderen</td><td>Ja</td><td>Nee</td><td>Ja</td></tr>
        <tr><td>Als buddy een conceptkavel, verkoper of niet-gepubliceerde kunstenaar bewerken</td><td>Ja</td><td>Ja</td><td>Ja</td></tr>
        <tr><td>Als buddy de algemene en bankgegevens van een gepubliceerde kunstenaar bewerken</td><td>Ja</td><td>Ja</td><td>Ja</td></tr>
        <tr><td>Buddy toewijzen</td><td>Ja</td><td>Nee</td><td>Ja</td></tr>
        <tr><td>Publicatiestatus van kunstenaars wijzigen</td><td>Ja</td><td>Nee</td><td>Ja</td></tr>
        <tr><td>Type kunstenaar/particulier wijzigen na aanmaak</td><td>Nee</td><td>Nee</td><td>Nee</td></tr>
        <tr><td>Veilingorganisatie bekijken</td><td>Ja</td><td>Ja</td><td>Ja</td></tr>
        <tr><td>Veilingvolgorde wijzigen</td><td>Ja</td><td>Nee</td><td>Ja</td></tr>
        <tr><td>Catalogus- en kunstenaarsvolgorde wijzigen</td><td>Ja</td><td>Nee</td><td>Ja</td></tr>
        <tr><td>Outlook Web App (OVH) openen</td><td>Ja</td><td>Nee</td><td>Ja</td></tr>
        <tr><td>Statistieken bekijken</td><td>Ja</td><td>Ja</td><td>Ja</td></tr>
        <tr><td>Systeemcheck bekijken</td><td>Ja</td><td>Nee</td><td>Ja</td></tr>
        <tr><td>Gebruikersbeheer, instellingen, statistiekenconfiguratie en back-ups</td><td>Ja</td><td>Nee</td><td>Nee</td></tr>
        <tr><td>Tijdelijk van rol wisselen</td><td>Ja, alle rollen</td><td>Nee</td><td>Assistent en terug naar Veilingmeester</td></tr>
      </tbody>
    </table>
  </div>
  <p>De Outlook-link opent OVH-webmail voor veiling@41lokeren.be in een nieuw tabblad. Toegang tot de mailbox wordt afzonderlijk door OVH gecontroleerd; er worden geen mailboxwachtwoorden in de beheermodule bewaard.</p>
</section>
<?php admin_bottom(); ?>
