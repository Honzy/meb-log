# Import historie z Tronity

[English](tronity.md) | **Česky** | [Deutsch](tronity.de.md) · [← Zpět na README](../README.cs.md)

MEB Log obsahuje oficiální importér historických nabíjení a jízd exportovaných z [Tronity](https://app.tronity.io/) (`.xlsx`) bez jakýchkoli externích knihoven. Převádí exporty přímo do nativních tabulek MEB Log (`<prefix>charge_sessions` a `<prefix>snapshots`), takže historický nájezd, náklady na nabíjení, kalendář, měsíční statistiky, grafy i AI JSON export fungují úplně stejně jako živá data z We Connect.

## 1. Export Excel souborů z Tronity

> **Důležité:** Před exportem přepni rozhraní Tronity do **angličtiny (English)**. Importér rozpoznává anglické popisky sloupců (např. `Start Date`, `End Date`, `Charged (kWh)`, `Start`, `End`, `Distance (km)`, `Odometer (km)`), takže export v jiném jazyce nebude rozpoznán.

1. Přihlas se na **[app.tronity.io](https://app.tronity.io/)** a ujisti se, že máš jazyk rozhraní nastavený na **English**.
2. Exportuj **jízdy (Trips)**:
   - Otevři **[app.tronity.io/trips](https://app.tronity.io/trips)**.
   - Nastav rozsah dat **From** / **To** pro celé období, které chceš importovat.
   - Klikni v liště na ikonu **Excel export (`X`)** (zakroužkovaná na obrázku níže) a stáhni `Trips.xlsx`.
3. Exportuj **nabíjení (Charges)**:
   - Otevři **[app.tronity.io/charges](https://app.tronity.io/charges)**.
   - Nastav stejný rozsah dat **From** / **To**.
   - Klikni na stejnou ikonu **Excel export (`X`)** a stáhni `Charges.xlsx`.

![Tlačítko Excel exportu na webu app.tronity.io](screenshots/tronity-export.jpg)

> **Soukromí:** Osobní sloupce z Tronity (`Start address`, `Destination address`, `Address`, `Charging point`, `Company`, `Reason for the trip`, `Tags`, `Comment`) se **ignorují** a nikdy se neukládají do databáze MEB Log.

## 2. Import přes webové rozhraní (`import.php`)

Ideální pro sdílený PHP hosting nebo rychlý import bez SSH:

1. Otevři `https://your-domain.example/import.php` a odemkni web pomocí `security.ui_password`.
2. Nahraj **`Charges.xlsx`** a/nebo **`Trips.xlsx`** (lze nahrát jeden nebo oba soubory najednou).
3. Vyber **Rozsah importu**:
   - **Jen záznamy starší než existující data (doporučeno, bezpečné):** automaticky zjistí nejstarší záznam v databázi a importuje pouze starší data. Pokud je databáze prázdná, naimportuje vše.
   - **Jen záznamy před konkrétním datem/časem:** ručně omezí import na záznamy před `YYYY-MM-DD` nebo `YYYY-MM-DD HH:MM`.
   - **Všechny neduplicitní záznamy:** importuje celý soubor bez časové hranice (hodí se pro doplnění mezer). Existující nabíjecí sessions (v okně ±2 minuty) a existující časová razítka snapshotů se i tak přeskočí a nikdy se nepřepíší.
4. *(Volitelně)* Zaškrtni **Importovat i teploty jízd z Tronity (`Weather (C)`)**, pokud chceš teploty z Tronity uložit jako přepisy do `<prefix>trip_temp_overrides`. Nech pole nezaškrtnuté, pokud preferuješ automatické hodinové teploty z Open-Meteo.
5. Nejdřív klikni na **Náhled (nanečisto)** — zkontroluješ přesné počty bez zápisu do databáze — a potom klikni na **Importovat do databáze**.

## 3. Import přes příkazovou řádku (`cron.php`)

Pro VPS / SSH přístup nebo skriptovaný import:

```bash
# Nejprve náhled nanečisto (nic nezapíše do databáze)
php cron.php --import-tronity \
  --charges=/cesta/k/Charges.xlsx \
  --trips=/cesta/k/Trips.xlsx \
  --dry-run

# Bezpečný import (automatická hranice před živými daty, u prázdné DB vše)
php cron.php --import-tronity \
  --charges=/cesta/k/Charges.xlsx \
  --trips=/cesta/k/Trips.xlsx
```

Dostupné CLI přepínače:

| Přepínač | Popis |
| --- | --- |
| `--charges=SOUBOR` | Cesta k souboru `Charges.xlsx` z Tronity (volitelné, pokud zadáš `--trips`). |
| `--trips=SOUBOR` | Cesta k souboru `Trips.xlsx` z Tronity (volitelné, pokud zadáš `--charges`). |
| `--dry-run` | Zpracuje soubory a vypíše JSON souhrn bez zápisu do databáze. |
| `--before=DATUM` | Importuje jen záznamy striktně před `YYYY-MM-DD` nebo `YYYY-MM-DD HH:MM`. |
| `--all` | Ignoruje automatickou hranici a vloží všechny neduplicitní záznamy (existující řádky nikdy nepřepíše). |
| `--import-weather` | Uloží i hodnoty `Weather (C)` z Tronity do `<prefix>trip_temp_overrides` (existující přepisy nepřepíše). |
| `--vin=VIN` | Ruční nastavení 17znakového VIN pro importované záznamy (jinak se vezme z `config.php` nebo z existující DB). |

## 4. Jak převod funguje uvnitř

- **Nabíjení → `<prefix>charge_sessions` + nabíjecí snapshoty:**
  - `Charged (kWh)` se uloží jako `energy_kwh_est` a `Charged total (kWh)` (pokud existuje) jako `energy_kwh_manual`, aby MEB Log používal přesné účtované kWh bez dvojitého započtení ztrát (`charging_loss_factor`).
  - `Charging rate` se parsuje nezávisle na měně a textu (např. `9`, `7.9`, `0 Kč`, `10kč`, `7.5 DC`, `0.39 EUR`, `0,35 €`, `$0.28`). Bezplatná nabíjení za `0` zůstanou `0.00`.
  - Libovolný sloupec `Costs (...)` (např. `Costs (CZK)`, `Costs (EUR)`, `Costs (USD)`) se uloží do sloupce `cost`.
  - Vytvoří se i počáteční (`+2 s`, `is_charging = 1`) a koncový (`+3 s`, `is_charging = 0`) snapshot nabíjení, aby seděla návaznost SoC a jízdy oddělené nabíjením se nikdy neslučovaly.
- **Jízdy → syntetické `<prefix>snapshots`:**
  - MEB Log skládá jízdy z po sobě jdoucích nárůstů tachometru v `<prefix>snapshots`.
  - Každá importovaná jízda zapíše počáteční snapshot (`odometer_km - distance_km`, `start_soc_pct`) a koncový snapshot (`odometer_km`, `end_soc_pct`).
  - Jízdy delší než 25 minut automaticky dostanou mezisnapshoty každých 20 minut s lineárně interpolovaným tachometrem a SoC, aby je rekonstrukce v kalendáři a grafech udržela pohromadě (pod limitem 30minutové mezery).
  - Nulové (0min) jízdy (`Start == End`) dostanou `+10 s` u koncového snapshotu, aby se ujetá vzdálenost zachovala.
- **Idempotence a bezpečnost:**
  - Všechny zápisy běží v jediné databázové transakci.
  - Opakované spuštění stejného exportu přeskočí již existující sessions (`started_at` v rozmezí ±2 min) i snapshoty (shodné `captured_at`).

## 5. Doplnění historického počasí po importu (volitelné)

Pokud používáš Open-Meteo (`weather.enabled = true`) a nechal jsi volbu **Importovat i teploty jízd z Tronity** nezaškrtnutou, dotáhni historické hodinové teploty pro celé naimportované období:

```bash
php cron.php --weather-sync --full
```

Nebo přes HTTP:

```text
https://your-domain.example/cron.php?token=YOUR_CRON_TOKEN&weather_sync=1&full=1
```
