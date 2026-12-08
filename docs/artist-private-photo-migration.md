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
