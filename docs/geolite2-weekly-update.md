# Wekelijkse GeoLite2 City-update

OVH Managed Web Hosting ondersteunt een wekelijkse PHP-taak in de Cron-tab. Voor deze site is PHP-cron al in gebruik voor bezoekersarchivering. GeoLite2 krijgt een eigen taak met PHP 8.5 en pad `private/visitor_geo_update_cron.php` vanaf de hostingroot. De bestaande archivering gebruikt een ander script. De precieze planning volgt de tijdzone in OVHcloud Manager. [OVH-handleiding voor geplande taken](https://docs.ovhcloud.com/en/guides/web-cloud/web-hosting/cron-tasks)

## Voorbereiding

- Gebruik de bestaande private map `private/geoip` met de Composer-reader uit `dependencies/geoip/composer.lock`. PHP CLI heeft cURL, Phar, zlib en mbstring nodig. Controleer beschikbare schrijfruimte voor het huidige bestand én de tijdelijke download, uitgepakte tar en kandidaat. Zorg dat PHP-web en de PHP-cron de geïnstalleerde database kunnen lezen.
- Geef de cronaccount schrijfrechten in `private/geoip`. Voor de download is TLS-toegang nodig tot `download.maxmind.com` en MaxMinds gedocumenteerde downloadhost. Controleer ook een vrije plaats in de OVH Cron-tab. [MaxMind-downloadvoorwaarden](https://dev.maxmind.com/geoip/updating-databases/)
- Maak pas na toestemming voor productie `private/geoip/update-config.php` buiten de publieke map, leesbaar voor de cronaccount. Het bestand staat buiten Git. Bewaar de MaxMind-downloadgegevens uitsluitend daar.

```php
<?php
return [
    'account_id' => 'VUL_IN',
    'license_key' => 'VUL_IN',
];
```

## Activeren en verifiëren

Maak de wekelijkse taak pas aan na afzonderlijke toestemming. OVH activeert een taak onmiddellijk bij aanmaak. Selecteer een wekelijkse uitvoering en stel een beheeradres voor foutrapporten in. OVH kan het taakrapport pas na tien mislukte uitvoeringen versturen. Controleer daarom het cronlog na de eerste uitvoering en tijdens de veiling wekelijks. [OVH-handleiding voor geplande taken](https://docs.ovhcloud.com/en/guides/web-cloud/web-hosting/cron-tasks)

Een succesvolle taak logt `geo_update_updated` of `geo_update_unchanged` met de UTC-bouwdatum. Controleer daarna `GeoLite2 City op OVH` in de geauthenticeerde systeemcheck en bekijk na nieuwe bezoeken de Belgische tellingen in Statistieken. Gebruik het aantal bestaande bezoekersdagen als referentie.

De updater accepteert een werkende GeoLite2 City-database met een geldige bouwdatum van maximaal 30 dagen oud. Het tijdelijke bestand staat op hetzelfde bestandssysteem en vervangt het actieve bestand pas na validatie. Een mislukte download, corrupte database of oudere build laat het huidige bestand staan. Los fouten op voordat dat bestand de leeftijdslimiet bereikt. De updater gebruikt geen databaseverbinding en schrijft geen bezoekersgegevens. Stop de update door uitsluitend de afzonderlijke GeoLite2-taak uit te schakelen.
