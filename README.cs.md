# MEB Log

[![CI](https://github.com/Honzy/meb-log/actions/workflows/ci.yml/badge.svg)](https://github.com/Honzy/meb-log/actions/workflows/ci.yml)

[English](README.md) | **Česky** | [Deutsch](README.de.md)

Self-hosted PHP 8.3 aplikace pro záznam nabíjení, jízd a spotřeby elektromobilů Volkswagen (MEB / We Connect). Napsáno v čistém PHP a MySQL/MariaDB — bez frameworku a bez runtime závislostí (Composer je volitelný), navrženo tak, aby bez problémů běželo na běžném sdíleném PHP hostingu i na VPS.

## Funkce

- **Automatické stahování stavu (`cron.php`)**: periodicky načítá stav baterie (SoC), dojezd, stav a výkon nabíjení i stav tachometru přes webový authproxy portálu Volkswagen (cookie session s obnovováním + přihlášení s e-mailovým OTP).
- **Přehled (`index.php`)**: aktuální stav vozidla, jízdy z posledního dne, kdy auto jelo (kliknutím se otevře detail dne v kalendáři), a posledních 5 nabíjecích sessions.
- **Nabíjecí sessions (`sessions.php`)**: kompletní stránkovaná historie nabíjení — automaticky rozpoznává nabíjecí sessions, odhaduje účtovanou energii ze vzorce `ΔSoC × battery_capacity_kwh × (1 + charging_loss_factor)` a umožňuje u každé session upravit přesné kWh z nabíječky i cenu elektřiny.
- **Měsíční statistiky (`stats.php`)**: spotřeba ze sítě korigovaná o rozdíl SoC (`kWh/100 km`), průměrná cena nabíjení, celkové náklady, ujeté kilometry a vážená průměrná teplota jízd.
- **Interaktivní grafy (`trips.php`)**: roční, měsíční i denní grafy v Chart.js — ujetá vzdálenost, spotřeba vs. teplota, spotřeba podle délky trasy (`≤ 15 km` vs. `16–50 km`) a teplotního pásma, náklady na 100 km, výdaje za nabíjení a rozpad podle cenových hladin.
- **Kalendář (`calendar.php`)**: měsíční přehled dní s jízdami a nabíjením včetně klikatelného detailu jízd a nabíjecích sessions pro každý den.
- **Hodinová synchronizace počasí**: automaticky stahuje historické i aktuální hodinové teploty z [Open-Meteo](https://open-meteo.com/) pro nastavenou lokalitu.
- **AI JSON export pouze pro čtení (`export.php`)**: tokenem chráněný JSON výstup (souhrn, měsíční statistiky, sloučené jízdy, nabíjecí sessions) bez VIN a GPS, připravený pro analýzu v AI asistentech.
- **Upozornění na odpojení**: volitelná e-mailová notifikace přes SMTP (odešle se jednou za výpadek), když session We Connect vyžaduje nové přihlášení.
- **Import historie z Tronity (`import.php` / CLI)**: import historických nabíjení a jízd z `.xlsx` bez externích knihoven (viz [`doc/tronity.cs.md`](doc/tronity.cs.md)).
- **Vícejazyčné rozhraní**: angličtina (`en`), čeština (`cs`) a němčina (`de`) v `app/lang/`, volí se v `config.php`.

## Ukázky obrazovek

| Přehled | Grafy |
| --- | --- |
| ![Přehled](doc/screenshots/overview.jpg) | ![Grafy](doc/screenshots/charts.jpg) |

| Kalendář | Měsíční statistiky |
| --- | --- |
| ![Kalendář](doc/screenshots/calendar.jpg) | ![Měsíční statistiky](doc/screenshots/stats.jpg) |

## Požadavky

- PHP 8.3+ s rozšířeními `mysqli` a `curl`
- MySQL 8+ nebo MariaDB 10.5+
- **Apache** (funguje ihned díky `.htaccess`) nebo **nginx** s PHP-FPM (ekvivalentní bezpečnostní pravidla blokující `config*.php`, `composer.json`, `app/`, `data/`, `doc/`, `logs/` a `*.md` / `*.sql` / `*.log` / `*.pem` najdeš v [`doc/nginx.conf.example`](doc/nginx.conf.example))

## Rychlý start

1. **Instalace projektu** (žádné runtime závislosti přes Composer — vyber jednu z možností):
   - **Přímé stažení / Git:** naklonuj nebo rozbal soubory do kořene webu a zkopíruj šablonu konfigurace:
     ```bash
     cp config.example.php config.php
     ```
   - **Composer (volitelně, vytvoří `config.php` automaticky po zveřejnění na Packagistu):**
     ```bash
     composer create-project honzy/meb-log
     ```
2. **Úprava `config.php`:**
   - Nastav `lang` (`'en'`, `'cs'` nebo `'de'`), `app` (`name`, `vehicle_name`, `timezone`, `currency`) a souřadnice v sekci `weather`.
   - Vyplň přihlašovací údaje `db`, parametry vozidla v `weconnect` (`battery_capacity_kwh`, `default_price_per_kwh`), silné náhodné hodnoty v `security` (`ui_password`, `cron_token`, `ai_token`) a volitelně SMTP nastavení v `mail`.
   - Položky `weconnect.email` a `weconnect.password` jsou **volitelné**: můžeš je nechat prázdné a zadávat přihlašovací údaje ručně v `login.php` (nikam na disk se neukládají), nebo je vyplnit pro přihlášení jedním klikem a automatické tiché obnovení session.
3. **Nahrání na web** (databázové tabulky se vytvoří automaticky při prvním spuštění pomocí `meb_ensure_schema()` — viz [`doc/database.md`](doc/database.md)).
4. **Přihlášení k We Connect:**
   - Otevři `https://your-domain.example/login.php`, odemkni web pomocí `security.ui_password`, zadej údaje k We Connect pokud zůstaly v `config.php` prázdné (nebo rovnou klikni na **Přihlásit k We Connect**, pokud jsou uložené) a případně vlož e-mailový OTP kód.
   - Nebo přes CLI (vyžaduje vyplněný `weconnect.email`/`password` v `config.php`):
     ```bash
     php cron.php --login
     php cron.php --otp 123456
     ```
5. **Nastavení cronu (každých 5 minut):**
   ```cron
   */5 * * * * /usr/bin/php /path/to/meb-log/cron.php >> /path/to/meb-log/logs/cron.log 2>&1
   ```
   Případně můžeš cron spouštět přes HTTP GET na `https://your-domain.example/cron.php?token=YOUR_CRON_TOKEN`.

## CLI příkazy

```bash
php cron.php --self-test            # Offline kontrola syntaxe, logiky a překladů (funguje i s config.example.php)
php cron.php --login                # Zahájení přihlášení k We Connect (může vyžádat e-mailové OTP)
php cron.php --otp 123456           # Dokončení ověření e-mailového OTP kódu
php cron.php                        # Jedno stažení stavu auta + periodická synchronizace počasí
php cron.php --weather-sync         # Přírůstková synchronizace počasí z Open-Meteo
php cron.php --weather-sync --full  # Kompletní zpětné stažení historie počasí
php cron.php --import-tronity --charges=Charges.xlsx --trips=Trips.xlsx --dry-run
```

## Import historie z Tronity

Historická nabíjení a jízdy exportované z Tronity (`.xlsx`) lze bezpečně naimportovat přes web (`import.php`) nebo CLI (`cron.php --import-tronity`) bez přepsání stávajících živých dat. Podrobný návod najdeš v [`doc/tronity.cs.md`](doc/tronity.cs.md).

## Počasí a venkovní teplota (volitelné)

Webové API portálu Volkswagen, které `meb-log` používá, **nevrací** GPS polohu vozidla ani venkovní teplotu. Aby šlo přesto sledovat závislost spotřeby elektromobilu na počasí, používá `meb-log` jednoduché a nenáročné řešení:

- **Domovské souřadnice + Open-Meteo:** `cron.php` pravidelně (každé 3 hodiny) stahuje historické i aktuální hodinové teploty z [Open-Meteo](https://open-meteo.com/) (zdarma, bez API klíče) pro souřadnice nastavené v sekci `weather` v `config.php`.
- **Zcela volitelné:** Sledování počasí není nutné pro logování nabíjení, nájezdu, nákladů ani kalendáře. Pokud teplotní statistiky nepotřebuješ, nastav v `config.php` `'weather' => ['enabled' => false]` — `cron.php` přestane volat Open-Meteo a grafy závislé na teplotě zůstanou skryté.
- **Ruční úprava teploty u jednotlivých jízd:** Protože počasí v domovské lokalitě nemusí odpovídat vzdáleným cestám (např. hory nebo dovolená) ani výjezdu z vyhřívané garáže, můžeš v `calendar.php` ručně přepsat teplotu (`°C`) u libovolné jízdy. Smazáním hodnoty se jízda vrátí zpět k teplotě z Open-Meteo. Ruční přepisy se automaticky promítají do měsíčních průměrných teplot jízd, sloučených jízd (pauzy `< 15 min`), grafů spotřeby v `trips.php` i JSON exportu v `export.php`.

## AI JSON export

Chráněno pomocí `security.ai_token` přes `?token=...` nebo hlavičku `Authorization: Bearer ...`:

- `export.php?token=...` — kompletní datová sada (souhrn + měsíce + matice délka/teplota + nabíjení + sloučené jízdy)
- `export.php?token=...&year=2026` — filtrování podle roku
- `export.php?token=...&section=summary|trips|charges|all` — pouze vybraná sekce
- `export.php?token=...&download=1` — stažení jako příloha `.json`

## Přidání dalšího jazyka

1. Zkopíruj [`app/lang/en.php`](app/lang/en.php) jako `app/lang/<code>.php` (např. `app/lang/fr.php`).
2. Přelož všechny hodnoty při zachování stejných klíčů a názvů `{placeholder}` zástupných symbolů.
3. Přidej kód jazyka do `meb_supported_langs()` v `meb_lib.php` a ověř pomocí `php cron.php --self-test`.
4. Nastav `'lang' => '<code>'` v `config.php`.

## Bezpečnostní poznámky

- Dashboard i export vždy provozuj přes **HTTPS**.
- Nikdy necommituj `config.php`, `data/tokens/`, `data/sessions/` ani `logs/*.log`.
- Ověř, že přímé HTTP požadavky na `/config.php`, `/app/lang/en.php`, `/data/`, `/doc/` a `/logs/` vracejí **HTTP 403**.

## Prohlášení

Toto je neoficiální, nezávislý self-hosted projekt pro vozidla Volkswagen We Connect a není nijak spojen se společností Volkswagen AG ani jí schválen. Použití na vlastní riziko.

## Licence

Vydáno pod licencí [MIT License](LICENSE).
