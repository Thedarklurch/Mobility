<?php
// =====================================================================
//  MOBILITY – EINSTELLUNGEN
//
//  Du musst nur die 5 Stellen ausfüllen, die mit  >>>  markiert sind.
//  Ersetze dabei nur den Text ZWISCHEN den Anführungszeichen ' '.
//  Anführungszeichen und Komma am Zeilenende bitte stehen lassen.
// =====================================================================

return [

    // ----- Allgemein (schon fertig ausgefüllt) -----
    'app_name' => 'Mobility',
    'base_url' => 'https://mobility.thedarklurch.de',

    // Öffentlicher Quellcode (wird an Transitous mitgeschickt und in der App verlinkt)
    'source_url' => 'https://github.com/Thedarklurch/Mobility',

    // >>> 1. Deine E-Mail-Adresse (wird als Kontakt an Transitous mitgeschickt)
    'contact_email' => 'HIER-DEINE-EMAIL@thedarklurch.de',


    // ----- Datenbank (steht alles im Netcup-Panel unter "Datenbanken") -----
    'db' => [
        'driver'   => 'mysql',      // nicht ändern
        'port'     => 3306,         // nicht ändern

        // >>> 2. Die IP-Adresse des Datenbankservers, OHNE ":3306"
        'host'     => 'HIER-DIE-IP-ADRESSE',

        // >>> 3. Der vollständige Datenbankname, mit Vorsilbe (z. B. ABC1234_mobility)
        'name'     => 'HIER-DER-DATENBANKNAME',

        // >>> 4. Der vollständige Benutzername, mit Vorsilbe (z. B. ABC1234_mobility_app)
        'user'     => 'HIER-DER-BENUTZERNAME',

        // >>> 5. Das Passwort des Datenbankbenutzers
        'password' => 'HIER-DAS-PASSWORT',

        'sqlite_path' => __DIR__ . '/../data/mobility.sqlite', // wird nicht genutzt
    ],


    // ----- HVV Geofox: erst ausfüllen, wenn der HVV die Zugangsdaten geschickt hat -----
    'geofox' => [
        'user'     => '',
        'password' => '',
        'base_url' => 'https://gti.geofox.de/gti/public',
    ],


    // ----- Echtzeit der Deutschen Bahn (freiwillig) -----
    // Gleiswechsel, Verspätungen und Ausfälle von Zügen direkt von der DB. Schlüssel kostenlos auf
    // developers.deutschebahn.com: Konto anlegen, Anwendung erstellen, „OpenBoards“ abonnieren (Free Plan).
    // Leer lassen = aus. Die Werte nur hier eintragen, nirgendwo sonst weitergeben.
    'db_client_id' => '',
    'db_api_key'   => '',


    // ----- Karte für Fußwege (kannst du so lassen) -----
    // Standard: OpenStreetMap. Bei einem anderen Anbieter auch public/.htaccess (img-src) anpassen.
    'map_tiles'       => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
    'map_attribution' => '© OpenStreetMap-Mitwirkende',


    // ----- Feineinstellungen (kannst du so lassen) -----
    'rate_limit_per_minute'   => 40,   // Anfragen pro Minute und Zugangscode
    'session_days'            => 180,  // so lange bleibt ein Gerät angemeldet
    'log_retention_days'      => 90,   // so lange bleibt die Statistik gespeichert
    'transitous_daily_budget' => 720,  // Richtwert von Transitous pro Tag
];
