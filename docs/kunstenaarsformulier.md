# Kunstenaarsformulier

Op de interessepagina opent **Maak je kunstenaarspagina** de invulweergave. Een nog niet verstuurd voorstel blijft in het geopende browservenster. Inzendingen komen als **extern** en **Nieuw** of **duplicate** in Beheer → Kunstenaars. Het team beoordeelt ze daar. De bestaande publicatiehandeling met portret en de bestaande publicatiemail blijven van toepassing.

## Configuratie

Stel voor de website in de private PHP-configuratie `artist_turnstile_sitekey`, `artist_turnstile_secret`, `artist_turnstile_hostname` en `artist_submission_hmac_key` in. Gebruik voor de laatste een aparte willekeurige sleutel van minstens 32 bytes en bewaar deze bij de databaseback-up. Deze sleutel moet stabiel blijven om historische blokkeringen te herkennen. Voor de geïsoleerde preview gebruikt het formulier Cloudflares openbare testsleutels. Ontvangst- en weigeringsmails zijn daar in Beheer → Kunstenaars → Lokale testmailbox voor kunstenaars te lezen.

De preview accepteert maximaal vier foto's van elk 1.500.000 bytes en 1.800 pixels aan de langste zijde. Controleer op OVH vóór ingebruikname de toegestane upload- en POST-grootte, het PHP-geheugen en een Siteverify-verzoek vanaf de host met de voor het domein ingerichte widget.

## Back-up en herstel

Snapshots van vóór de migratie worden na de upgrade niet ondersteund. Bewaar een volledige databaseback-up en een kopie van de foto’s uit hetzelfde herstelpunt voor het terugdraaien van de upgrade.

Het private veld `seller_images.submission_webp` bevat de opnieuw gecodeerde foto. Een catalogussnapshot van versie 9 bevat deze foto's, de herkomst van profielen en de tabel `artist_submission_refusals` met uitsluitend HMAC-afdrukken. Een weigering verwijdert het profiel en de bijbehorende fotogegevens in dezelfde transactie.

Herstel voegt blokkeringen uit het snapshot aan de aanwezige blokkeringen toe. Het stopt vóór het vervangen van bestanden of tabellen als een extern profiel uit het snapshot inmiddels is geweigerd. Kies dan een herstelpunt van na de weigering. Bewaar bij een volledige databaserestore de **actuele** lijst van afdrukken en de bijbehorende HMAC-sleutel afzonderlijk. Verifieer vóór heropening dat elke bewaarde blokkering aanwezig is en geen extern profiel met zo'n afdruk is teruggezet. Bij verlies van de actuele lijst kunnen weigeringen van ná een oud herstelpunt niet uit die back-up worden afgeleid.
