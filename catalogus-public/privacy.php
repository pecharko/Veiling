<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/bootstrap.php';
require_once dirname(__DIR__) . '/private/public_social_footer.php';
require_public_site_online();
?>
<!doctype html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Privacy · 41 Lokeren</title>
<link rel="icon" type="image/png" href="<?=e(url('favicon.png'))?>">
<link rel="stylesheet" href="<?=e(url('assets/catalogus.css'))?>">
  <link rel="stylesheet" href="<?=e(url('assets/public-buttons.css'))?>?v=5">
  <link rel="stylesheet" href="<?=e(url('assets/public-footer.css'))?>?v=1">
</head>
<body>
<?php admin_preview_banner(); ?>
<main class="shell public-privacy">
  <a class="back-link" href="<?=e(url('index.php'))?>#catalogus">← Terug naar de catalogus</a>
  <h1>Privacy en bezoekersstatistieken</h1>
  <p>Voor bezoekersstatistieken gebruiken we het IP-adres tijdens het bezoek om via een lokale geolocatiedatabase het vermoedelijke land te bepalen. Alleen bezoeken waarvan België (BE) wordt herkend, kunnen meetellen in bezoekersaantallen, kavelweergaven en geografische statistieken. Bezoeken uit andere landen en bezoeken met onbekende of niet-verifieerbare herkomst tellen niet mee. Er wordt geen locatieaanvraag naar een externe dienst gestuurd; de geschatte herkomst is geen exacte locatie of GPS-positie.</p>
  <p>Als geografische bezoekersregistratie is ingeschakeld, bewaren we voor de meegetelde Belgische bezoeken ook een geschatte provincie/regio en stad bij de dagelijkse gepseudonimiseerde bezoekerscode. Bevoegde beheerders zien samengevoegde cijfers en percentages; kleine groepen worden samengevoegd. De bestaande gegevens volgen dezelfde archivering, verwijdering en uiterste bewaartermijn als de overige bezoekersstatistieken. De nieuwe landfilter verwijdert geen eerder opgeslagen statistieken.</p>
  <p><strong>Verantwoordelijke organisatie:</strong> 41 Lokeren.</p>
  <p>De veilingwebsite van 41 Lokeren gebruikt eigen, cookievrije bezoekersstatistieken om paginaweergaven en belangstelling voor kavels te meten. Er worden hiervoor geen externe advertentie- of statistiekdiensten gebruikt.</p>
  <p>Bij een voor statistieken toegelaten Belgisch bezoek worden het IP-adres en de browserinformatie kort verwerkt om met een geheime sleutel een per UTC-dag wisselende, gepseudonimiseerde bezoekerscode te berekenen. De oorspronkelijke IP-adressen en browserinformatie worden niet in de statistiekentabel opgeslagen. Pseudonieme gegevens kunnen nog persoonsgegevens zijn.</p>
  <p>Na een geslaagde beheerderslogin bewaren we het IP-adres met het bijbehorende admin-ID in een afzonderlijke SQL-uitsluitingslijst, buiten snapshots. Deze lijst bevat geen browserinformatie. IP-uitsluiting staat standaard aan: bezoeken vanaf opgeslagen adressen tellen dan niet mee in bezoekers- en geostatistieken, ook na uitloggen. Bij uitschakeling blijven de adressen bewaard voor hergebruik. Wie hetzelfde internetadres deelt, valt onder dezelfde uitsluiting.</p>
  <p>De statistiekentabel bevat de bezoekdatum, de gepseudonimiseerde code, het paginatype, eventueel een interne kavel-ID en het aantal paginaweergaven. Een browser die een Do Not Track-signaal meestuurt, wordt niet door deze statistiekenmodule geregistreerd.</p>
  <p>Bezoekersstatistieken worden uitsluitend door bevoegde beheerders bekeken. De gepseudonimiseerde bezoekerscodes zijn nodig voor het berekenen van bezoekersdagen en kavelbelangstelling. Momenteel archiveren beheerders oudere gegevens handmatig. Na afzonderlijke activering van de geplande archivering worden gegevens van vóór de laatste drie volledige UTC-dagen dagelijks automatisch samengevat in dag- en kavelstatistieken; de bijbehorende bezoekerscodes worden pas na succesvolle samenvoeging verwijderd. Bij een fout blijven de niet-gearchiveerde detailgegevens bewaard. De geaggregeerde campagneresultaten worden uiterlijk tot en met 31 oktober 2027 bewaard en daarna handmatig verwijderd.</p>
  <p>41 Lokeren moet vóór activering de rechtsgrond en de proportionaliteit van de bewaartermijn juridisch beoordelen. Technische webserverlogs van de hosting vallen buiten deze statistiekenmodule.</p>
  <h2>Een kunstenaarspagina voorstellen</h2>
<p>Het veilingteam ontvangt je profielvoorstel, foto's en privé-e-mailadres om je aanvraag te beoordelen. Je privé-e-mailadres verschijnt niet op je kunstenaarspagina. Pas na publicatie kunnen bezoekers je profiel en foto's bekijken. Zolang je het formulier niet verstuurt, blijven je tekst en fotovoorbeelden in je browser.</p>
<p>Cloudflare Turnstile controleert of de inzending van een persoon komt. Voor die controle verwerkt Cloudflare technische browser- en verbindingsgegevens. Onze server stuurt alleen het verificatietoken en de verificatiesleutel naar Cloudflare. Bij weigering verwijderen we de aanvraag en bewaren we een beveiligde afdruk van het e-mailadres om herhaalde inzendingen te blokkeren.</p>
  <p>Voor vragen over privacy en je rechten kun je contact opnemen met 41 Lokeren via <a href="mailto:veiling@41lokeren.be">veiling@41lokeren.be</a>.</p>
</main>
<footer class="footer"><div class="shell footer-inner public-footer-inner"><span class="footer-brand"><strong>41 LOKEREN · VEILING 2027</strong></span><p class="footer-secondary-note">Geen online biedingen. Geen registratie vereist.</p><a href="<?=e(url('privacy.php'))?>">Privacy</a><a href="https://pecharko-website.pages.dev/">Designed by Pecharko</a><?php public_social_footer(); ?></div></footer>
</body>
</html>
