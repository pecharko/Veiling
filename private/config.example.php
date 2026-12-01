<?php
declare(strict_types=1);
// KOPIEER dit bestand naar private/config.php en pas de waarden aan.
// Deze map moet NAAST catalogus-public/ staan, nooit in de openbare catalogus-public/-map.
return [
  'database' => [
    'host' => 'JOUW-OVH-MYSQL-SERVER',
    'port' => 3306,
    'name' => 'JOUW_DATABASE',
    'user' => 'JOUW_GEBRUIKER',
    'password' => 'JOUW_DATABASE_WACHTWOORD',
  ],
  // Indien de catalogus op domein.be/catalogus staat: '/catalogus'.
  // Bij de domein-root: ''.
  'base_path' => '',
  // Enable only after OVH has confirmed the authenticated SMTP host for
  // these mailboxes. Store the two passwords in the hosting environment.
  // 'artist_smtp' => [
  //   'host' => 'smtp.mail.ovh.ca',
  //   'passwords' => [
  //     'noreply@41lokeren.be' => getenv('VEILING_ARTIST_SMTP_NOREPLY_PASSWORD'),
  //     'veiling@41lokeren.be' => getenv('VEILING_ARTIST_SMTP_VEILING_PASSWORD'),
  //   ],
  // ],
  // Minstens 24 unieke tekens. Nodig om de eerste beheerder aan te maken.
  'setup_key' => 'VERVANG_DIT_MET_EEN_WILLEKEURIGE_GEHEIME_SLEUTEL',
];
