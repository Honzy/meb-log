# MEB Log

[![CI](https://github.com/Honzy/meb-log/actions/workflows/ci.yml/badge.svg)](https://github.com/Honzy/meb-log/actions/workflows/ci.yml)

[English](README.md) | [Česky](README.cs.md) | **Deutsch**

Self-hosted PHP-8.3-Logger für Ladevorgänge, Fahrten und Verbrauch von Volkswagen-Elektrofahrzeugen (MEB / We Connect). Entwickelt mit reinem PHP und MySQL/MariaDB — ohne Framework und ohne Laufzeit-Abhängigkeiten (Composer optional), ausgelegt für reibungslosen Betrieb auf normalem Shared-PHP-Hosting oder einem VPS.

## Funktionen

- **Automatische Abfrage (`cron.php`)**: ruft Batterieladestand (SoC), Reichweite, Ladestatus/-leistung und Kilometerstand über den authproxy des Volkswagen-Portals ab (Cookie-Sitzung mit Keep-Alive + E-Mail-OTP-Anmeldung).
- **Übersicht (`index.php`)**: aktueller Fahrzeugstatus, Fahrten des letzten Fahrtages (ein Klick öffnet den Tag im Kalender) sowie die letzten 5 Ladevorgänge.
- **Ladevorgänge (`sessions.php`)**: vollständige, seitenweise Historie aller Ladevorgänge — erkennt Ladesessions automatisch, schätzt die abgerechnete Energie aus `ΔSoC × battery_capacity_kwh × (1 + charging_loss_factor)` und erlaubt das manuelle Überschreiben von exakten Ladesäulen-kWh und Strompreis pro Ladevorgang.
- **Monatsstatistiken (`stats.php`)**: SoC-korrigierter Verbrauch ab Steckdose (`kWh/100 km`), durchschnittlicher Ladepreis, Gesamtkosten, gefahrene Kilometer und gewichtete Fahrttemperatur.
- **Interaktive Diagramme (`trips.php`)**: Jahres-, Monats- und Tagesdiagramme mit Chart.js — gefahrene Strecke, Verbrauch vs. Temperatur, Verbrauch nach Streckenlänge (`≤ 15 km` vs. `16–50 km`) und Temperaturband, Kosten pro 100 km, Ladeausgaben sowie gestapelte Preisstufen-Aufschlüsselung.
- **Kalenderansicht (`calendar.php`)**: monatliche Markierungen für Fahr- und Ladetage mit anklickbarer Tagesaufschlüsselung der Fahrten und Ladevorgänge.
- **Stündliche Wettersynchronisation**: lädt historische und aktuelle Stundentemperaturen automatisch von [Open-Meteo](https://open-meteo.com/) für den konfigurierten Standort.
- **Schreibgeschützter KI-JSON-Export (`export.php`)**: per Token geschützter JSON-Feed (Zusammenfassung, Monatsstatistiken, zusammengefasste Fahrten, Ladevorgänge) ohne FIN/VIN und GPS zur Auswertung mit KI-Assistenten.
- **Trennungsbenachrichtigungen**: optionale SMTP-E-Mail-Benachrichtigung (einmal pro Ausfall), wenn die We-Connect-Sitzung eine erneute Anmeldung erfordert.
- **Tronity-Historienimport (`import.php` / CLI)**: abhängigkeitsfreier `.xlsx`-Import historischer Tronity-Ladevorgänge und -Fahrten (siehe [`doc/tronity.de.md`](doc/tronity.de.md)).
- **Mehrsprachige Oberfläche**: Englisch (`en`), Tschechisch (`cs`) und Deutsch (`de`) in `app/lang/`, konfigurierbar über `config.php`.

## Screenshots

| Übersicht | Diagramme |
| --- | --- |
| ![Übersicht](doc/screenshots/overview.jpg) | ![Diagramme](doc/screenshots/charts.jpg) |

| Kalender | Monatsstatistiken |
| --- | --- |
| ![Kalender](doc/screenshots/calendar.jpg) | ![Monatsstatistiken](doc/screenshots/stats.jpg) |

## Voraussetzungen

- PHP 8.3+ mit den Erweiterungen `mysqli` und `curl`
- MySQL 8+ oder MariaDB 10.5+
- **Apache** (funktioniert direkt über `.htaccess`) oder **nginx** mit PHP-FPM (siehe [`doc/nginx.conf.example`](doc/nginx.conf.example) für die entsprechenden Sicherheitsregeln zum Sperren von `config*.php`, `composer.json`, `app/`, `data/`, `doc/`, `logs/` sowie `*.md` / `*.sql` / `*.log` / `*.pem`)

## Schnellstart

1. **Projekt installieren** (keine Composer-Laufzeitabhängigkeiten — wähle eine der beiden Optionen):
   - **Direkter Download / Git:** in das Webroot klonen oder entpacken und anschließend die Konfigurationsvorlage kopieren:
     ```bash
     cp config.example.php config.php
     ```
   - **Composer (optional, legt `config.php` nach Veröffentlichung auf Packagist automatisch an):**
     ```bash
     composer create-project honzy/meb-log
     ```
2. **`config.php` bearbeiten:**
   - `lang` (`'en'`, `'cs'` oder `'de'`), `app` (`name`, `vehicle_name`, `timezone`, `currency`) und die Koordinaten unter `weather` festlegen.
   - Datenbank-Zugangsdaten unter `db`, Fahrzeugparameter unter `weconnect` (`battery_capacity_kwh`, `default_price_per_kwh`), starke Zufallswerte unter `security` (`ui_password`, `cron_token`, `ai_token`) sowie optional SMTP-Einstellungen unter `mail` eintragen.
   - `weconnect.email` und `weconnect.password` sind **optional**: leer lassen, um die Zugangsdaten bei Bedarf interaktiv in `login.php` einzugeben (werden niemals auf der Festplatte gespeichert), oder eintragen für 1-Klick-Anmeldung und automatische stille Sitzungsverlängerung.
3. **In das Webroot hochladen** (alle Tabellen werden beim ersten Start automatisch über `meb_ensure_schema()` angelegt — siehe [`doc/database.md`](doc/database.md)).
4. **Bei We Connect anmelden:**
   - `https://your-domain.example/login.php` öffnen, mit `security.ui_password` entsperren, We-Connect-Zugangsdaten eingeben falls sie in `config.php` leer geblieben sind (oder direkt auf **Bei We Connect anmelden** klicken, wenn sie hinterlegt sind) und bei Bedarf den E-Mail-OTP-Code eingeben.
   - Alternativ per CLI (erfordert `weconnect.email`/`password` in `config.php`):
     ```bash
     php cron.php --login
     php cron.php --otp 123456
     ```
5. **Cronjob einrichten (alle 5 Minuten):**
   ```cron
   */5 * * * * /usr/bin/php /path/to/meb-log/cron.php >> /path/to/meb-log/logs/cron.log 2>&1
   ```
   Alternativ lässt sich `https://your-domain.example/cron.php?token=YOUR_CRON_TOKEN` per HTTP GET auslösen.

## CLI-Befehle

```bash
php cron.php --self-test            # Offline-Prüfung von Syntax, Logik und Übersetzungen (funktioniert mit config.example.php)
php cron.php --login                # We-Connect-Anmeldung starten (kann E-Mail-OTP auslösen)
php cron.php --otp 123456           # E-Mail-OTP-Verifizierung abschließen
php cron.php                        # Einen Fahrzeugabruf + periodische Wettersynchronisation ausführen
php cron.php --weather-sync         # Inkrementelle Open-Meteo-Synchronisation
php cron.php --weather-sync --full  # Vollständiger historischer Wetter-Abruf
php cron.php --import-tronity --charges=Charges.xlsx --trips=Trips.xlsx --dry-run
```

## Import der Historie aus Tronity

Historische Ladevorgänge und Fahrten aus Tronity (`.xlsx`) lassen sich sicher über die Weboberfläche (`import.php`) oder die CLI (`cron.php --import-tronity`) importieren, ohne bestehende Live-Daten zu überschreiben. Eine detaillierte Anleitung findest du in [`doc/tronity.de.md`](doc/tronity.de.md).

## Wetter & Außentemperatur (optional)

Die von `meb-log` genutzte API des Volkswagen-Webportals liefert **weder** die GPS-Position des Fahrzeugs noch die Außentemperatur zurück. Um den Stromverbrauch dennoch mit dem Wetter in Beziehung setzen zu können, nutzt `meb-log` eine schlanke Lösung:

- **Heimatkoordinaten + Open-Meteo:** `cron.php` ruft regelmäßig (alle 3 Stunden) historische und aktuelle Stundentemperaturen von [Open-Meteo](https://open-meteo.com/) (kostenlos, ohne API-Schlüssel) für die in `config.php` unter `weather` konfigurierten Koordinaten ab.
- **Vollständig optional:** Die Wettererfassung ist für Ladeprotokolle, Kilometerstand, Kosten oder Kalender nicht erforderlich. Wenn du keine Temperaturauswertungen brauchst, setze in `config.php` `'weather' => ['enabled' => false]` — `cron.php` überspringt dann Open-Meteo-Abrufe und temperaturabhängige Diagramme bleiben ausgeblendet.
- **Manuelle Korrektur pro Fahrt:** Da das Heimatwetter bei weiter entfernten Fahrten (z. B. Gebirge oder Urlaub) oder beim Start aus einer beheizten Garage abweichen kann, lässt sich die Temperatur (`°C`) für jede einzelne Fahrt in `calendar.php` manuell überschreiben. Durch Leeren des Feldes gilt wieder der Open-Meteo-Wert. Manuelle Korrekturen fließen automatisch in die monatlichen Durchschnittstemperaturen, zusammengefasste Fahrten (Pausen `< 15 min`), die Verbrauchsdiagramme in `trips.php` und den JSON-Export in `export.php` ein.

## KI-JSON-Export

Geschützt durch `security.ai_token` über `?token=...` oder `Authorization: Bearer ...`:

- `export.php?token=...` — vollständiger Datensatz (Zusammenfassung + Monatswerte + Distanz/Temperatur-Matrix + Ladevorgänge + zusammengefasste Fahrten)
- `export.php?token=...&year=2026` — nach Jahr filtern
- `export.php?token=...&section=summary|trips|charges|all` — nur einen einzelnen Abschnitt abrufen
- `export.php?token=...&download=1` — als `.json`-Datei herunterladen

## Weitere Sprache hinzufügen

1. [`app/lang/en.php`](app/lang/en.php) nach `app/lang/<code>.php` kopieren (z. B. `app/lang/fr.php`).
2. Alle Werte übersetzen und dabei sämtliche Schlüssel sowie `{placeholder}`-Platzhalter unverändert lassen.
3. Den Sprachcode in `meb_supported_langs()` in `meb_lib.php` ergänzen und mit `php cron.php --self-test` prüfen.
4. `'lang' => '<code>'` in `config.php` setzen.

## Sicherheitshinweise

- Dashboard und Export-Endpunkt immer über **HTTPS** betreiben.
- Niemals `config.php`, `data/tokens/`, `data/sessions/` oder `logs/*.log` committen.
- Prüfen, dass direkte HTTP-Anfragen an `/config.php`, `/app/lang/en.php`, `/data/`, `/doc/` und `/logs/` mit **HTTP 403** beantwortet werden.

## Haftungsausschluss

Dies ist ein inoffizielles, unabhängiges Self-Hosted-Projekt für Volkswagen-We-Connect-Fahrzeuge und steht in keiner Verbindung zur Volkswagen AG und wird von dieser nicht unterstützt. Nutzung auf eigene Gefahr.

## Lizenz

Veröffentlicht unter der [MIT-Lizenz](LICENSE).
