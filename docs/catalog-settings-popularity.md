# Populair en website-instellingen

De selectie voor **Populair** wordt met `php private/catalog_popularity_cron.php` in één transactie berekend. Plan deze taak om de twee uur en controleer de eerste geslaagde run in **Systeemcheck**. Voer eerst `database/migrations/20261221_catalog_popularity_refresh.sql` uit. Na snapshotterugzetting of het wissen van alle statistieken maakt de volgende geslaagde run een nieuwe selectie. Zonder geslaagde run of na vier uur worden de labels verborgen.

Stel voor de gedeelde cache de optionele sleutel `settings_cache_dir` in op een bestaande absolute privémap buiten de documentroot. Controleer vóór activering op OVH dat alle webworkers en PHP CLI dezelfde map, inhoud en exclusieve `flock`-vergrendeling delen en dat onbevoegden geen schrijftoegang hebben. Zonder deze configuratie leest de website uit MySQL. Verwijder of vervang het cachebestand niet terwijl workers het gebruiken.

**Veilinginfo** en snapshotterugzetting veroorzaken automatisch invalidatie. Voer na het vastleggen van een handmatige wijziging in phpMyAdmin `php private/settings_cache_refresh_cli.php` uit met dezelfde configuratie als de webworkers. Een cachewaarde vervalt uiterlijk 60 seconden na het ophalen uit MySQL.

Zie issues [#774](https://github.com/pecharko/Veiling/issues/774) en [#775](https://github.com/pecharko/Veiling/issues/775).
