# Mobility

Eine private Fahrplan-App (PWA) für mehrere Verkehrsbetriebe in einer Oberfläche:
**neu.sw** (Neubrandenburg), **BVG** (Berlin), **HVV** (Hamburg), **RSAG** (Rostock) und **KVB** (Köln).

- Verbindungssuche mit Echtzeit, Zwischenhalten und Störungsmeldungen
- Abfahrtstafel mit Filter nach Verkehrsmittel, aktualisiert sich alle 30 Sekunden
- Favoriten pro Verkehrsbetrieb, gespeichert nur auf dem Gerät (Export/Import als Datei)
- Zugang nur mit Zugangscode, ein Code pro Person, einzeln sperrbar
- Admin-Panel mit Statistiken, Codeverwaltung und Status der Datenquellen
- Hell/Dunkel, installierbar auf dem Homescreen

## Datenquellen

| Betrieb | Quelle | Ersatz bei Ausfall |
|---|---|---|
| neu.sw, RSAG, KVB | [Transitous](https://transitous.org) | – |
| BVG | [v6.bvg.transport.rest](https://v6.bvg.transport.rest) | Transitous |
| HVV | Transitous, später Geofox (wenn Zugangsdaten eingetragen) | Transitous |

Transitous darf nur von Open-Source-Projekten ohne kommerziellen Zweck und mit wenig Last genutzt werden
([Nutzungsrichtlinie](https://transitous.org/api/)). Deshalb ist dieser Code öffentlich, und jede Anfrage
nennt App-Name und Kontakt-E-Mail aus `config.php`. Antworten werden in der Datenbank zwischengespeichert.

## Voraussetzungen

- Webhosting mit PHP 8.2 oder neuer (getestet mit 8.3, läuft auf 8.5), Erweiterungen `curl`, `pdo_mysql`, `mbstring`
- Eine MySQL- oder MariaDB-Datenbank
- HTTPS (z. B. Let's Encrypt)

## Einrichtung bei Netcup (Webhosting mit WCP/Plesk)

1. **Subdomain prüfen:** Im WCP unter *Websites & Domains* die Subdomain öffnen, SSL/TLS mit Let's Encrypt aktivieren
   und unter *PHP-Einstellungen* die neueste PHP-8-Version wählen.
2. **Dateien hochladen:** Mit dem *Dateimanager* das ZIP in den Ordner der Subdomain hochladen und dort entpacken
   (Rechtsklick → *Extrahieren*). Danach liegen dort die Ordner `config`, `public`, `src`, `tests`.
3. **Dokumentstamm setzen (empfohlen):** Unter *Hosting-Einstellungen* der Subdomain den Dokumentstamm auf den Unterordner
   `public` stellen. Dann sind `config` und `src` von außen gar nicht erreichbar.
   Geht das nicht, bleibt der Hauptordner; die mitgelieferte `.htaccess` leitet dann nach `public` um und sperrt den Rest.
4. **Datenbank anlegen:** Unter *Datenbanken* → *Datenbank hinzufügen*: Namen vergeben, Benutzer und Passwort anlegen.
   Notiere Datenbankname, Benutzer, Passwort und Server (meist `localhost`).
5. **Konfiguration:** Im Ordner `config` die Datei `config.example.php` kopieren und die Kopie in `config.php` umbenennen.
   Darin eintragen: `base_url` (z. B. `https://mobility.deinedomain.de`), `contact_email` und die Datenbank-Daten.
6. **Installieren:** `https://deine-subdomain/install.php` aufrufen. Die Seite prüft den Server, legt die Tabellen an
   und fragt nach deinem Admin-Code (mindestens 12 Buchstaben oder Ziffern). Danach sperrt sie sich selbst.
7. **Anmelden:** Die App öffnen, mit dem Admin-Code anmelden. Im Menü → *Admin-Bereich* legst du Codes für Freunde an.
8. **Aufs Handy:** Im Browser (Chrome: Menü → *Zum Startbildschirm hinzufügen*, Safari: Teilen → *Zum Home-Bildschirm*).

## HVV Geofox später aktivieren

Sobald der HVV die Zugangsdaten schickt, in `config.php` bei `geofox` `user` und `password` eintragen.
Ab dann fragt die App für Hamburg zuerst Geofox und nutzt Transitous nur noch als Ersatz.
Der Geofox-Adapter ist ohne Zugang ungetestet – beim ersten Einsatz einmal prüfen.

## Auf GitHub veröffentlichen

`config/config.php` steht in `.gitignore` und wird nie hochgeladen. Sonst ist nichts Geheimes im Code:
Zugangscodes liegen nur als Hash in der Datenbank.

## Lokal testen

```
php tests/run.php
```

Die Tests laufen ohne Internet und ohne MySQL (SQLite und nachgebaute Antworten der Datenquellen).
Für eine lokale Vorschau: eine `config.php` mit `'db' => ['driver' => 'sqlite', ...]` und `'dev_fake' => true`
anlegen und `php -S 127.0.0.1:8099 -t public` starten.

## Datenschutz

Favoriten und Einstellungen bleiben im Browser. Der Server protokolliert pro Anfrage: Zugangscode, Zeit,
Betrieb, Art der Abfrage, Datenquelle, Antwortzeit und den Namen der Start- bzw. Abfahrtshaltestelle (für die
Statistik). Einträge werden nach 90 Tagen gelöscht (`log_retention_days`). IP-Adressen werden nur gehasht
und nur 24 Stunden für den Schutz vor Durchprobieren von Codes gespeichert.

## Lizenz

MIT, siehe `LICENSE`. Schrift Inter unter SIL Open Font License (`public/fonts/OFL-Inter.txt`).
