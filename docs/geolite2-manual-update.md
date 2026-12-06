# GeoLite2 City handmatig bijwerken

Gebruik in **Beheer → Statistieken** de knop **GeoLite2 bijwerken**. Alleen een administrator kan de download starten. De knop gebruikt de bestaande PHP-runtime en de private GeoIP2-reader. De updater controleert het type, de bouwdatum en een proeflookup voordat hij de actieve database atomair vervangt. Bij een download- of validatiefout blijft het bestaande bestand beschikbaar. De updater wijzigt geen tellerstanden.

## Private configuratie

Installeer de GeoIP2-reader uit `dependencies/geoip/composer.lock`. PHP heeft cURL, Phar, zlib en mbstring nodig, uitgaand HTTPS naar MaxMind en schrijfruimte voor de bestaande database plus de tijdelijke download, tar en nieuwe database. Controleer vóór productiegebruik of de OVH-webruntime een download en verwerking van een GeoLite2 City-archief aankan. De OVH-cron hoeft dit archief niet te downloaden of te schrijven. [MaxMind-downloadvoorwaarden](https://dev.maxmind.com/geoip/updating-databases/)

Maak pas na toestemming voor productie `private/geoip/update-config.php` buiten de publieke map. Gebruik het e-mailadres van een actief Administrator-account. Houd dit bestand buiten Git en beperk de leesrechten tot de PHP-runtime.

```php
<?php
return [
    'account_id' => 'VUL_IN',
    'license_key' => 'VUL_IN',
    'reminder_email' => 'VUL_ADMINADRES_IN',
];
```

## Dagelijkse herinnering op OVH

Plan na afzonderlijke productieautorisatie één dagelijkse PHP 8.5-taak voor `private/visitor_geo_reminder_cron.php`. OVH activeert taken bij aanmaak. De taak leest de bouwdatum, controleert het actieve beheeraccount en stuurt een korte mail met een directe link naar Statistieken. De bestaande archivering gebruikt een apart script. [OVH-handleiding voor geplande taken](https://docs.ovhcloud.com/en/guides/web-cloud/web-hosting/cron-tasks)

- Eén eerste herinnering vanaf dag 7 en één tweede vanaf dag 14. De taak haalt een gemist tijdvak niet achteraf in.
- Vanaf dag 21 maximaal één mail per UTC-dag. Een ontbrekende of onleesbare database krijgt meteen maximaal één mail per UTC-dag.
- Een nieuwere bouwdatum start de cyclus opnieuw. Een ongewijzigd bestand verandert de bouwdatum niet.
- Gereserveerde mailpogingen worden binnen hetzelfde tijdvak niet automatisch herhaald. Controleer het cronlog en de mailbox na activering. Een succesregel betekent dat de mailtransportfunctie de mail heeft aangenomen.

Controleer na een update de bouwdatum in Statistieken en de GeoLite2-resultaatregel in de systeemcheck. Bevestig de nieuwe Belgische tellingen zodra er nieuwe bezoeken geregistreerd zijn.
