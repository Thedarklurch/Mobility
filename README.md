# Mobility

Eine selbst gehostete Fahrplan-App (PWA) für mehrere Verkehrsbetriebe in einer Oberfläche:
**neu.sw** (Neubrandenburg), **BVG** (Berlin), **VBB** (Berlin und Brandenburg), **HVV** (Hamburg), **VVW** (Rostock und Umgebung) und **VRS** (Köln und Umgebung).
Dazu kommt eine **deutschlandweite** Suche für Fahrten zwischen den Städten.

- Verbindungssuche mit Echtzeit, Zwischenhalten, Umstiegszeiten („Knapper Umstieg“) und Ausweichfahrten
- Fußweg-Karte bei Umstiegen, mit Absprung zu Google Maps
- Störungsmeldungen direkt an Verbindungen und Abfahrten
- Abfahrtstafel mit Filter nach Verkehrsmittel, aktualisiert sich alle 30 Sekunden
- Suchoptionen: Umstiege begrenzen, entspannt umsteigen, Verkehrsmittel wählen, stufenfreie Wege
- Umschalter „Vor Ort | Deutschlandweit“ im Menü: vor Ort nur Haltestellen im Gebiet des Betriebs, deutschlandweit überall (inkl. Fernverkehr, soweit Transitous ihn kennt)
- Fahrten merken (Lesezeichen), „Gemerkte Fahrten“ im Menü, „Deine nächste Fahrt“ auf der Startseite, Fortschritt unterwegs (Gefahrenes grau)
- Benachrichtigungen (Web Push) für gemerkte Fahrten: Erinnerung vor der Abfahrt, Störungen (Ausfall, Verspätung, Gleiswechsel, gefährdeter Umstieg), Um- und Aussteige-Hinweise („Noch 3 Stationen“). Braucht einen Cronjob, siehe unten
- Einstellungen: Start-Betrieb und -Ansicht, Hell/Dunkel, Schriftgröße, Abfahrtszeit als Minuten oder Uhrzeit, Favoriten sichern, Verlauf leeren
- Favoriten pro Verkehrsbetrieb und für „Deutschlandweit“, nur auf dem Gerät gespeichert (Export/Import als Datei)
- Farben und Logos je Verkehrsbetrieb, Hell/Dunkel, installierbar auf dem Homescreen
- „Was ist neu“: nach einem Update einmal ein Fenster mit den Neuerungen (abschaltbar), ganzer Verlauf im Menü. Die Einträge stehen in `public/changelog.json`, die neueste Version oben.
- Zugang nur mit Zugangscode, ein Code pro Person, einzeln sperrbar
- Admin-Panel: Statistiken, Codeverwaltung, eigene Haltestellennamen, eigene Bussteige je Linie (z. B. A–E in Neubrandenburg), Logos, Status der Datenquellen

## Datenquellen

| Betrieb | Quelle | Ersatz bei Ausfall |
|---|---|---|
| neu.sw, VVW, VRS, Deutschlandweit | [Transitous](https://transitous.org) | – |
| BVG | [v6.bvg.transport.rest](https://v6.bvg.transport.rest) | Transitous |
| VBB | [v6.vbb.transport.rest](https://v6.vbb.transport.rest) | Transitous |
| HVV | Transitous, später Geofox (wenn Zugangsdaten eingetragen) | Transitous |

Transitous darf nur von Open-Source-Projekten ohne kommerziellen Zweck und mit wenig Last genutzt werden
([Nutzungsrichtlinie](https://transitous.org/api/)). Jede Anfrage nennt App-Name, Quellcode-Adresse und
Kontakt-E-Mail aus `config.php`. Antworten werden in der Datenbank zwischengespeichert.

Alle Angaben ohne Gewähr. Fahrkarten verkauft die App nicht.

## Voraussetzungen

- Webhosting mit PHP 8.2 oder neuer (läuft auf 8.5), Erweiterungen `curl`, `pdo_mysql`, `mbstring`
- Eine MySQL- oder MariaDB-Datenbank
- HTTPS (z. B. Let's Encrypt)

## Einrichtung (Beispiel: Netcup Webhosting mit Plesk)

1. **Dateien hochladen:** Den Inhalt des Repositorys in den Ordner der (Sub-)Domain legen, z. B. `httpdocs`.
   Es entstehen die Ordner `config`, `public`, `src`, `tests`.
2. **Dokumentstamm auf `public` setzen:** *Hosting und DNS → Hosting* → Dokumentstamm z. B.
   `meinedomain.de/httpdocs/public`. So sind `config` und `src` von außen nicht erreichbar.
3. **PHP darf eine Ebene höher lesen:** Unter *PHP* die Einstellung `open_basedir` auf
   `{WEBSPACEROOT}{/}{:}{TMP}{/}{:}{/}var{/}lib{/}php{/}sessions` stellen (in Plesk auswählbar).
   Sonst findet `public/api.php` den Code in `src` nicht (Fehler 500, im Protokoll „open_basedir restriction“).
4. **SSL** aktivieren (Let's Encrypt) und eine aktuelle PHP-8-Version wählen.
5. **Datenbank anlegen:** *Datenbanken → Datenbank hinzufügen*, mit eigenem Benutzer.
   Liegt der Datenbankserver auf einem anderen Rechner (bei Netcup eine IP-Adresse), beim Datenbankbenutzer
   *Remoteverbindungen zulassen von* die Adresse des Webservers eintragen. Welche das ist, zeigt `install.php`
   bei einem Verbindungsfehler an („Access denied for user …@'10.x.x.x'“).
6. **Konfiguration:** `config/config.example.php` nach `config/config.php` kopieren und die mit `>>>`
   markierten Stellen ausfüllen (E-Mail, Datenbank).
7. **Installieren:** `https://deine-domain/install.php` aufrufen. Die Seite prüft den Server, legt die Tabellen an
   und fragt nach dem Admin-Code (mindestens 12 Buchstaben oder Ziffern). Danach sperrt sie sich selbst.
8. **Anmelden** und im Admin-Bereich Codes für Freunde anlegen, Logos hochladen, Haltestellen umbenennen.
9. **Aufs Handy:** im Browser „App installieren“ bzw. „Zum Startbildschirm hinzufügen“.
10. **Cronjob für Benachrichtigungen** einrichten (siehe nächster Abschnitt).

### Cronjob für Benachrichtigungen

Benachrichtigungen verschickt `cron.php`. Die Datei liegt neben `public`, also nicht im Web erreichbar, und läuft
nur auf der Kommandozeile. Bei Netcup im Kundenpanel bzw. in Plesk unter *Geplante Aufgaben* (Cronjobs):

- **Art:** PHP-Skript ausführen (oder Befehl: `php /pfad/zum/webspace/httpdocs/cron.php`)
- **Skript:** `httpdocs/cron.php` (der Ordner, in dem auch `public` und `src` liegen)
- **PHP-Version:** dieselbe wie für die Seite
- **Ausführen:** jede Minute (Cron-Stil `* * * * *`)

Ohne gemerkte Fahrten mit Benachrichtigungen ist ein Lauf nach wenigen Millisekunden fertig. Ein Lauf dauert höchstens
20 Sekunden und fragt höchstens 25 Fahrten ab; zwei Läufe gleichzeitig verhindert eine Sperrdatei.
Abgefragt wird sparsam: ab 2 Stunden vor der Abfahrt alle 15 Minuten, ab 30 Minuten vorher alle 3 Minuten, bis zur
Ankunft. Gleiche Fahrten mehrerer Geräte werden nur einmal abgefragt. Ob der Cronjob läuft, zeigt das Admin-Panel
unter „Benachrichtigungen“. Zum Ausprobieren auf der Kommandozeile: `php cron.php -v`.

Für Web Push erzeugt die App beim ersten Bedarf ein eigenes Schlüsselpaar (VAPID) und legt es in der Datenbank ab.
Die Benachrichtigungen gehen nur an die Push-Dienste von Google, Mozilla, Apple und Microsoft.

### Stolpersteine

- **Nie einen Ordner `icons` im Webroot verwenden:** Viele Apache-Server leiten `/icons/` auf ihre eigenen
  Symbole um. Die App nutzt deshalb `app-icons`.
- **Kartenkacheln:** Standard ist OpenStreetMap (`map_tiles` in `config.php`). Bei einem anderen Anbieter
  auch `img-src` in `public/.htaccess` anpassen. OpenStreetMap erlaubt nur geringe Nutzung.

## Updates einspielen

Neue Version herunterladen und alle Dateien über die alten kopieren (z. B. mit FileZilla).
`config/config.php` und hochgeladene Logos (`public/logos/`) sind nie im Repository und bleiben erhalten.
Neue Datenbanktabellen legt die App beim ersten Aufruf selbst an.

## HVV Geofox später aktivieren

Sobald der HVV Zugangsdaten schickt, in `config.php` bei `geofox` `user` und `password` eintragen.
Dann fragt die App für Hamburg zuerst Geofox und nutzt Transitous als Ersatz.
Der Geofox-Adapter ist ohne Zugang ungetestet.

## Entwicklung und Tests

```
php tests/run.php
```

Die Tests laufen ohne Internet und ohne MySQL (SQLite und nachgebaute Antworten der Datenquellen).
Für eine lokale Vorschau: `config.php` mit `'db' => ['driver' => 'sqlite', ...]` und `'dev_fake' => true`
anlegen und `php -S 127.0.0.1:8099 -t public` starten.

## Datenschutz

Favoriten und Einstellungen bleiben im Browser. Der Server protokolliert pro Anfrage: Zugangscode, Zeit,
Betrieb, Art der Abfrage, Datenquelle, Antwortzeit und den Namen der Start- bzw. Abfahrtshaltestelle
(für die Statistik). Einträge werden nach 90 Tagen gelöscht (`log_retention_days`). IP-Adressen werden nur
gehasht und höchstens 24 Stunden zum Schutz vor dem Durchprobieren von Codes gespeichert.

Wer Benachrichtigungen einschaltet, gibt dem Server zusätzlich: eine zufällige Gerätekennung, die Push-Adresse des
Browsers, die gewählten Einstellungen und die gemerkten Fahrten (Start, Ziel, Verbindung). Fahrten werden 15 Minuten
nach der Ankunft gelöscht, Geräte nach 60 Tagen ohne Nutzung, beim Ausschalten der Benachrichtigungen und beim Abmelden sofort.

## Lizenz

MIT, siehe `LICENSE`. Schrift Inter unter SIL Open Font License (`public/fonts/OFL-Inter.txt`),
Leaflet unter BSD-2-Clause (`public/vendor/leaflet/LICENSE`).
Mobility ist ein privates Projekt und keine offizielle App der genannten Verkehrsbetriebe. Namen und Logos der
Verkehrsbetriebe sind Marken der jeweiligen Unternehmen und nicht Teil dieses Repositorys.
