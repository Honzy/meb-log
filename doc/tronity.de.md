# Historie aus Tronity importieren

[English](tronity.md) | [Česky](tronity.cs.md) | **Deutsch** · [← Zurück zum README](../README.de.md)

MEB Log enthält einen offiziellen, abhängigkeitsfreien Importer für historische Ladevorgänge und Fahrten aus [Tronity](https://app.tronity.io/) (`.xlsx`). Die Exporte werden direkt in die nativen MEB-Log-Tabellen (`<prefix>charge_sessions` und `<prefix>snapshots`) konvertiert, sodass historische Kilometerstände, Ladekosten, Kalendertage, Monatsstatistiken, Diagramme und der KI-JSON-Export genauso funktionieren wie Live-Daten aus We Connect.

## 1. Excel-Dateien aus Tronity exportieren

> **Wichtig:** Stelle die Sprache der Tronity-Weboberfläche vor dem Export auf **Englisch (English)** um. Der Importer erwartet die englischen Spaltenüberschriften (z. B. `Start Date`, `End Date`, `Charged (kWh)`, `Start`, `End`, `Distance (km)`, `Odometer (km)`); Exporte in anderen Sprachen werden nicht erkannt.

1. Bei **[app.tronity.io](https://app.tronity.io/)** anmelden und sicherstellen, dass als Sprache **English** eingestellt ist.
2. **Fahrten (Trips)** exportieren:
   - **[app.tronity.io/trips](https://app.tronity.io/trips)** öffnen.
   - Den Zeitraum **From** / **To** für die gewünschte Historie einstellen.
   - In der Werkzeugleiste auf das **Excel-Export-Symbol (`X`)** klicken (im Screenshot unten markiert) und `Trips.xlsx` herunterladen.
3. **Ladevorgänge (Charges)** exportieren:
   - **[app.tronity.io/charges](https://app.tronity.io/charges)** öffnen.
   - Denselben Zeitraum **From** / **To** einstellen.
   - Auf dasselbe **Excel-Export-Symbol (`X`)** klicken und `Charges.xlsx` herunterladen.

![Excel-Export-Schaltfläche auf app.tronity.io](screenshots/tronity-export.jpg)

> **Datenschutz:** Persönliche Spalten aus Tronity (`Start address`, `Destination address`, `Address`, `Charging point`, `Company`, `Reason for the trip`, `Tags`, `Comment`) werden **ignoriert** und niemals in der MEB-Log-Datenbank gespeichert.

## 2. Import über die Weboberfläche (`import.php`)

Ideal für Shared-PHP-Hosting oder einen schnellen Import ohne SSH:

1. `https://your-domain.example/import.php` öffnen und mit `security.ui_password` entsperren.
2. **`Charges.xlsx`** und/oder **`Trips.xlsx`** hochladen (eine oder beide Dateien gleichzeitig).
3. Den **Importumfang** wählen:
   - **Nur Einträge älter als vorhandene Daten (empfohlen, sicher):** erkennt automatisch den ältesten bereits vorhandenen Zeitstempel in der Datenbank und importiert nur ältere Einträge. Bei einer leeren Datenbank werden alle Zeilen importiert.
   - **Nur Einträge strikt vor einem Datum/Zeitpunkt:** beschränkt den Import manuell auf Einträge vor `YYYY-MM-DD` oder `YYYY-MM-DD HH:MM`.
   - **Alle nicht-doppelten Einträge:** importiert die gesamte Datei ohne Datumsgrenze (nützlich zum Schließen von Lücken). Vorhandene Ladevorgänge (innerhalb von ±2 Minuten) sowie vorhandene Snapshot-Zeitstempel werden weiterhin übersprungen und niemals überschrieben.
4. *(Optional)* **Auch Tronity-Fahrttemperaturen (`Weather (C)`) importieren** aktivieren, wenn die Tronity-Temperaturen pro Fahrt in `<prefix>trip_temp_overrides` gespeichert werden sollen. Deaktiviert lassen, wenn automatische Stundentemperaturen von Open-Meteo verwendet werden sollen.
5. Zuerst auf **Vorschau (Testlauf)** klicken, um alle Zähler ohne Datenbankänderungen zu prüfen, und danach auf **In Datenbank importieren**.

## 3. Import über die Kommandozeile (`cron.php`)

Für VPS-/SSH-Zugang oder skriptbasierte Importe:

```bash
# Zuerst Testlauf zur Vorschau (schreibt nichts in die Datenbank)
php cron.php --import-tronity \
  --charges=/pfad/zu/Charges.xlsx \
  --trips=/pfad/zu/Trips.xlsx \
  --dry-run

# Sicherer Import (automatische Grenze vor Live-Daten; bei leerer DB alles)
php cron.php --import-tronity \
  --charges=/pfad/zu/Charges.xlsx \
  --trips=/pfad/zu/Trips.xlsx
```

Verfügbare CLI-Optionen:

| Option | Beschreibung |
| --- | --- |
| `--charges=DATEI` | Pfad zur Tronity-Datei `Charges.xlsx` (optional, wenn `--trips` angegeben ist). |
| `--trips=DATEI` | Pfad zur Tronity-Datei `Trips.xlsx` (optional, wenn `--charges` angegeben ist). |
| `--dry-run` | Dateien auswerten und JSON-Übersicht ausgeben, ohne in die Datenbank zu schreiben. |
| `--before=DATUM` | Nur Einträge strikt vor `YYYY-MM-DD` oder `YYYY-MM-DD HH:MM` importieren. |
| `--all` | Automatische Grenze ignorieren und alle nicht-doppelten Einträge importieren (überschreibt nie bestehende Zeilen). |
| `--import-weather` | Zusätzlich Tronity-Werte aus `Weather (C)` in `<prefix>trip_temp_overrides` speichern (überschreibt keine bestehenden Korrekturen). |
| `--vin=VIN` | 17-stellige FIN/VIN für importierte Datensätze festlegen (sonst aus `config.php` oder bestehenden DB-Einträgen). |

## 4. Funktionsweise der Konvertierung

- **Ladevorgänge → `<prefix>charge_sessions` + Lade-Snapshots:**
  - `Charged (kWh)` wird als `energy_kwh_est` gespeichert und `Charged total (kWh)` (sofern vorhanden) als `energy_kwh_manual`, damit MEB Log die exakt abgerechneten kWh ohne doppelten Ladeverlust (`charging_loss_factor`) verwendet.
  - `Charging rate` wird währungsunabhängig geparst (z. B. `9`, `7.9`, `0 Kč`, `10kč`, `7.5 DC`, `0.39 EUR`, `0,35 €`, `$0.28`). Kostenlose Ladevorgänge mit `0` bleiben `0.00`.
  - Jede Kostenspalte im Format `Costs (...)` (z. B. `Costs (EUR)`, `Costs (CZK)`, `Costs (USD)`) wird in die Spalte `cost` übernommen.
  - Start- (`+2 s`, `is_charging = 1`) und End-Snapshots (`+3 s`, `is_charging = 0`) werden angelegt, damit die SoC-Kontinuität stimmt und durch Laden getrennte Fahrten nicht zusammengeführt werden.
- **Fahrten → synthetische `<prefix>snapshots`:**
  - MEB Log rekonstruiert Fahrten aus aufeinanderfolgenden Kilometerstand-Anstiegen in `<prefix>snapshots`.
  - Jede importierte Fahrt erzeugt einen Start-Snapshot (`odometer_km - distance_km`, `start_soc_pct`) und einen End-Snapshot (`odometer_km`, `end_soc_pct`).
  - Fahrten über 25 Minuten erhalten automatisch Zwischen-Snapshots alle 20 Minuten mit linear interpoliertem Kilometerstand und SoC, damit lange Fahrten bei der Rekonstruktion zusammenbleiben (unterhalb der 30-Minuten-Lückengrenze).
  - 0-Minuten-Fahrten (`Start == End`) verwenden `+10 s` am End-Snapshot, sodass die gefahrene Distanz erhalten bleibt.
- **Idempotenz & Sicherheit:**
  - Alle Schreibvorgänge laufen in einer einzigen Datenbanktransaktion.
  - Ein erneuter Import derselben Datei überspringt bereits vorhandene Ladevorgänge (`started_at` innerhalb von ±2 min) und Snapshots (gleicher `captured_at`).

## 5. Historische Wetterdaten nachladen (optional)

Wenn Open-Meteo aktiv ist (`weather.enabled = true`) und **Auch Tronity-Fahrttemperaturen importieren** deaktiviert blieb, lade danach die historischen Stundentemperaturen für den importierten Zeitraum nach:

```bash
php cron.php --weather-sync --full
```

Oder per HTTP:

```text
https://your-domain.example/cron.php?token=YOUR_CRON_TOKEN&weather_sync=1&full=1
```
