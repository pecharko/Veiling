# Privéopslag van kunstenaarsfoto’s

Foto’s van kunstenaarsinzendingen blijven bereikbaar via hun bestaande
`kunstenaarsfoto.php?ref=…`-URL. De willekeurige referentie in `seller_images.path`
wijst naar een WebP in `private/artist-photos/`. Per nieuwe foto wordt een
nieuwe referentie uitgegeven. De opslagmap hoort buiten de documentroot en
blijft buiten Git en code-uitrollen. De normale uploadpaden voor kavels en
interne kunstenaars gebruiken hun bestaande opslag.

## Migratievolgorde

1. Controleer schrijfbaarheid, privétoegang en vrije schijfruimte. Maak en
   verifieer één samenhangende kopie van schema, data en foto’s. Plan een
   schrijfstop tijdens de omschakeling. De cataloguslock coördineert
   applicatiewrites. Rechtstreekse SQL- en SFTP-wijzigingen vallen daarbuiten.
2. Voer `php scripts/migrate_artist_photos.php --copy` uit voordat de
   nieuwe foto-runtime actief wordt. Dit kopieert WebP’s, behoudt de bestaande
   links en Base64-bron, en verifieert lengte en SHA-256. Bij herhaling
   accepteert de migratie reeds gekopieerde bestanden met exact dezelfde inhoud.
3. Activeer de samenhangende foto-runtime en snapshot v12. Controleer de
   bestaande links, toegangsrechten, downloads, nieuwe uploads en een nieuw
   herstelpunt. Houd de oude kolom tijdens deze verificatie aan.
4. Verwijder na acceptatie en aparte schema-autorisatie de Base64-kolom met
   `php scripts/migrate_artist_photos.php --drop-legacy-column`. Dit controleert
   **alle** privéverwijzingen opnieuw vóór het schema verandert.

Vóór nieuwe foto-writes kan de oude runtime met de bestaande Base64-data
worden hervat zolang de kolom beschikbaar is. Daarna vereist terugkeer een
gecontroleerde terugconversie uit de privébestanden of herstel van het
volledige eerdere back-uppunt. Houd bij herstel rekening met de wijzigingen
sinds dat back-uppunt.

## Snapshot en onderbrekingen

Snapshot v12 bevat de privéfoto’s als afzonderlijke ZIP-bestanden met hashes.
De database-JSON bevat fotoverwijzingen. Oudere snapshotformaten worden
geweigerd. De restore valideert de ZIP en installeert de onveranderlijke
privébestanden vóór de nieuwe databaseverwijzingen actief worden. De bestaande
hersteljournalprocedure blijft gelden voor de database en publieke fotomap.
Een fout kan ongebruikte privébestanden achterlaten. Ze zijn zonder
databasereferentie onbereikbaar. Verwijder zulke bestanden pas na een
vergelijking met de actuele fotoverwijzingen, onder de cataloguslock en met
een leeg hersteljournaal. Een bestand met afwijkende bytes onder dezelfde
referentie vereist onderzoek vóór de restore verder kan.

## Bestanden en bewijs voor PR #723

De [OVH-preflight voor negen bestanden](https://github.com/pecharko/Veiling/actions/runs/48170153346)
is uitgevoerd op `main` `7284eb9d12080911e39666354f0dc0bd3ab60432` met broncommit
`d6374b215ec5190b874ea821d92b1c3c7b95b12e`. Acht bestaande bestanden komen overeen met de
`main`-blobs. De nieuwe opslaghelper was afwezig.

1. De gedeelde release `kunstenaarsfotos-priveopslag-voorbereiding-20261208`
   plaatst uitsluitend `private/artist_photo_storage.php`. Deze helper
   wordt door de bestaande productiecode nog niet aangeroepen. Verifieer
   drift en readback met de gedeelde releaseworkflow.
2. Stage via de afzonderlijk geautoriseerde private SSH-route uitsluitend
   `scripts/migrate_artist_photos.php` uit dezelfde releasecommit. Controleer
   de doelmap buiten de documentroot en verifieer de stage met SHA-256
   `a8840d6d395674528dbfcad84bef9c68f13b29979204d1f31daac02e231a1520`.
   Dit CLI-bestand valt buiten de gedeelde uploader. Houd tijdens de kopie
   en omschakeling de catalogusschrijfstop aan. Start vervolgens alleen
   `--copy`, controleer aantallen, WebP-bytes en links, en houd de oude
   Base64-data beschikbaar. Bij een onzekere uitkomst eerst read-only
   reconciliëren.
3. De gedeelde release `kunstenaarsfotos-priveopslag-20261208` schakelt de
   acht resterende PHP-bestanden om. Gebruik de ingebouwde driftcontrole,
   bestandsback-up, rollback en readback. Houd snapshotbewerkingen stil
   totdat de bijpassende beschermde snapshotcode actief is.
4. Gebruik de bestaande beschermde éénbestandsroute voor
   `private/snapshots.php`. De laatst geverifieerde productiehash van v11
   is `8c9403ae7ed368e55c0e8260b8c5a6a3d2b10209d441499ec808918a09fc890e`.
   De kandidaat voor v12 heeft SHA-256
   `17f4831487d59d6b3b1e59fe6a97c29c2b5ed4cc3419123be7dd08d9bf849bf7`.
   Hercontroleer beide hashes op de definitieve releasecommit. De
   [productie-readback van v11](https://github.com/pecharko/Veiling/actions/runs/48112371468)
   hoort bij de beschermde route en staat los van de negenbestandenpreflight.

De v12-uitrol en de latere verwijdering van de Base64-kolom hebben afzonderlijke
autorisaties nodig. De code-uitrollen mogen geen fotobestanden in
`private/artist-photos/` overschrijven of verwijderen.
