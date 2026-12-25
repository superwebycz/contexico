# Příručka správce

[English](administration.md) · Česky

Jediná příručka pro toho, kdo Contexico instaluje, provozuje a nastavuje. Uživatelům stačí [`README.cs.md`](../README.cs.md);
vývojové prostředí popisuje [`CONTRIBUTING.cs.md`](../CONTRIBUTING.cs.md), technickou referenci pro autory modulů
[`modules.cs.md`](modules.cs.md) a vydání nové verze [`vydani.md`](vydani.md).

**Obsah**

- [Instalace](#instalace) — v Dockeru, instalačním skriptem pro Debian a Ubuntu, ručně (požadavky, postup), první
  přihlášení, ukázková data
- [Provoz serveru](#provoz-serveru) — produkční nastavení, nginx a PHP-FPM, fronta a plánovač (lehké úlohy
  a přílohy, souběžně zpracovávané přílohy), OCR a text dokumentů Office, import
- [Zálohy a obnova](#zálohy-a-obnova) — co zálohovat (i miniatury), ověření, obnova a kontrola archivu po ní
- [Kontrola archivu](#kontrola-archivu) — co kontrola ověřuje, závažnost a řádek Archiv, noční kontrola a její
  nastavení, oddíl ve Stavu systému, uvízlé texty a chybějící soubory v Indexaci, příkaz `contexico:archive-check`,
  karanténa osiřelých souborů, co dělat při chybě
- [Import z e-mailu](#import-z-e-mailu) — co se převezme a co ne, zapnutí a Vyzkoušet připojení, co se stane se
  zprávou, limity, stav a chyby schránky, karta na Přehledu, soukromí, vyhrazená schránka proti spamu; Gmail, Seznam,
  vlastní server; **Microsoft 365** přihlášením u Microsoftu bez PowerShellu (registrace aplikace v Microsoft Entra,
  Uložit a připojit, sdílená schránka, Připojit znovu, chyby přihlášení, adresa Contexica a https, odebrání přístupu)
- [Aktualizace](#aktualizace) — postup, aktualizace na 0.19 (IČO a DIČ existujících dokladů), aktualizace na 0.21
  (jazyk), aktualizace na 0.22 (obchodní partneři existujících dokladů), aktualizace na 0.23 (asistent filtrů, denní
  limity AI modulu), aktualizace na 0.25 (AI u dokladu), aktualizace na 0.26 (Moje filtry, nová tabulka), aktualizace
  na 0.27 (text dokumentů Office, `php8.3-zip`, doplnění starých příloh), aktualizace na 0.28 (dvě fronty, restart
  dohledu služeb, jednotky systemd a supervisor), aktualizace na 0.29 (kontrola archivu, noční kontrola), aktualizace
  na 0.30 (import z e-mailu, plánovač, `APP_KEY` chrání i hesla schránek), aktualizace na 0.31 (hromadné změny,
  odebrané schránky Microsoft 365, `queue:restart`), aktualizace na 0.32 (nahrávání příloh přetažením), aktualizace
  na 0.32.3 (noc jarního přechodu, časy jako DATETIME), aktualizace na 0.33 (schránky Microsoft 365, karta na
  Přehledu, `APP_URL` a https, restart workeru AI modulu), aktualizace na 0.34 (vyloučení AI modulu i u Příchozích,
  restart workeru AI modulu), aktualizace na 0.34.1 (opravy knihoven Symfony, Guzzle a phpdotenv), aktualizace
  na 0.34.4 (ukázková data v jazyce instance, anglické volby AI modulu, oprava `league/commonmark`), aktualizace
  na 0.34.5 (nové instalace anglicky), aktualizace na 0.34.6 (hotové obrazy pro Docker, první nastavení v prohlížeči),
  selhání migrace, politika verzí
- [Práce v Administraci](#práce-v-administraci) — uživatelé, **role a skupiny v menu**, oddělení a workflow, typy
  dokumentů, pravidla (přednost před AI modulem, špatná hodnota z pravidla pole), příchozí (odkud je navržená
  hodnota), nastavení (Naše firma, zapamatovaná jména obchodních partnerů), vzhled, **jazyk**, audit, stav systému
  a indexace
- [Nahrávání příloh](#nahrávání-příloh) — pole pro přetažení souborů, Ctrl+V, seznam před nahráním, předkontrola,
  nahrávání po jednom s průběhem, formulář nového dokladu, limity a čekání na limit, náhled PDF, limity PHP a webserveru
- [Hledání](#hledání) — pole hledání v hlavičce hledá v seznamu Dokumenty, co se hledá, tvary slov, typ dokumentu v dotazu, nalezeno přes souvislost, data, přestavba
  indexu dat, známá omezení
- [Filtry seznamu Dokumenty](#filtry-seznamu-dokumenty) — Další filtry: založeno, obchodní partner, pole typu podle
  datového typu, verze typu, časové pásmo, adresa jako záložka, strop doby a limit; **Moje filtry** (osobní uložené
  filtry, co se ukládá, přeškrtnuté štítky, limit 30)
- [Hromadné změny](#hromadné-změny) — výběr přes stránky a „Vybrat všech N podle filtru“, limit, akce (oddělení,
  hodnota pole, obchodní partner), náhled a důvody přeskočení, malé změny hned a velké po částech ve frontě, zastavení,
  vrácení a jeho meze, audit a štítek v historii, webhooky modulů
- [Propojení dokladů](#propojení-dokladů) — faktury, objednávky a smlouvy podle čísel, nastavení u typu, obchodní
  partner a kontrola souladu, zapamatování jména obchodního partnera, důvod ruční vazby, návrhy AI, přepočet
- [Obchodní partneři](#obchodní-partneři) — evidence firem podle IČO, DIČ a VAT dokladů, přepínač u typu, čtené
  štítky, jméno a jeho návrh, sloučení, ruční výběr v detailu dokladu, sloupec a filtr v seznamu, viditelnost
- [Moduly](#moduly) — zapnutí, aktivace, nastavení a konektory, texty v angličtině, spotřeba, únik klíče
- [AI modul](#ai-modul) — co dělá, asistent filtrů, AI u dokladu (souhrn a otázky nad otevřeným dokladem), přednost
  pravidel pole po poli, kam jdou data, ochrana před chybami modelu (částky s dovětkem o DPH), zapnutí, konfigurace
  a provoz
- [Reporty](#reporty) — faktury po splatnosti, založené doklady, kdo kolik schválil; zapnutí modulu, služby, CSV
- [Řešení problémů](#řešení-problémů)

## Instalace

Postup pro správce, který Contexico zprovozňuje poprvé. Contexico jde nainstalovat třemi způsoby:

- [v Dockeru](#instalace-v-dockeru),
- [instalačním skriptem](#instalační-skript-pro-debian-a-ubuntu) na Debianu nebo Ubuntu,
- [ručně](#postup-instalace) na libovolném serveru, který splňuje [požadavky](#požadavky).

### Instalace v Dockeru

Potřebujete Docker s Compose 2.24 nebo novějším. Na Ubuntu 24.04 a Linux Mint 22:

```bash
sudo apt install git docker.io docker-compose-v2 docker-buildx
```

Na Debianu 13:

```bash
sudo apt install git docker.io docker-cli docker-compose docker-buildx
```

U Dockeru z docker.com se balík s Compose jmenuje `docker-compose-plugin`. Potom:

```bash
git clone https://github.com/superwebycz/contexico
cd contexico
sudo docker compose up -d
```

První start stáhne hotové obrazy a vytvoří konfiguraci s náhodnými hesly. Až příkaz doběhne, otevřete
`http://localhost:8080`, z jiného počítače `http://<adresa serveru>:8080`. Na první stránce zvolíte jazyk a založíte
správce; pak jste rovnou přihlášeni.

**První nastavení dokončete hned.** Dokud správce neexistuje, může ho založit každý, kdo adresu otevře. Potom se
stránka natrvalo zavře.

- **Bez prohlížeče:** `sudo docker compose exec app php artisan contexico:install` se na správce zeptá v terminálu.
- **`sudo`** nepotřebuje uživatel ve skupině `docker`. Příkazy níže jsou psané bez něj.
- **Port:** když je 8080 obsazený, zvolte jiný v souboru `.env` vedle `docker-compose.yml` a spusťte znovu
  `docker compose up -d`:

  ```dotenv
  CONTEXICO_PORT=8090
  ```

- **Adresa:** Contexico funguje na každé adrese serveru. Když má stálou adresu, nastavte ve stejném souboru
  `CONTEXICO_URL=https://dms.example.org`: Contexico ji používá pro moduly a pro přihlášení ke
  [schránkám Microsoft 365](#adresa-contexica-a-https).
- **Další nastavení** z `.env.example` (adresář příchozích, moduly, limity) patří do souboru `contexico.env` vedle
  `docker-compose.yml`. Použije je `docker compose up -d`.
- **Jazyk:** volí se v prvním nastavení a stane se [výchozím jazykem](#jazyk) instance. Příkazy v terminálu jsou
  anglicky; pro češtinu dejte do `contexico.env` řádek `APP_LOCALE=cs`.
- **Služby:** `web` (nginx), `app` (PHP-FPM), `queue` (worker lehkých úloh), `extraction` (worker příloh), `scheduler`
  (plánovač) a `db` (MariaDB 10.11). Jednorázové služby `setup` a `migrate` běží při každém `up` před ostatními.
  [Služby při startu](#služby-při-startu) v Dockeru nezapínejte. V řádku Fronta úloh zvolte Souběžně zpracovávané
  přílohy **1**, aby Nastavení a Stav systému odpovídaly počtu workerů. Víc workerů příloh (nejvýš 4):
  `docker compose up -d --scale extraction=2` a stejné číslo v Nastavení. Službu `queue` nikdy neškálujte.
- **Svazky:** `contexico_config` (`.env` s `APP_KEY` a hesla databáze), `contexico_storage` (přílohy, náhledy, logy),
  `contexico_database` a `contexico_inbox` (adresář příchozích; v `contexico.env` zapněte `INBOX_ENABLED=true`,
  cesta `INBOX_PATH=/inbox` je nastavená). Zálohujte všechny tři první: bez `APP_KEY` nejdou přečíst hesla schránek
  ani klíče modulů ([Zálohy a obnova](#zálohy-a-obnova)).

  ```bash
  docker compose exec -T db sh -c 'MYSQL_PWD=$(cat /config/db_root_password) mariadb-dump -uroot --single-transaction contexico' > contexico.sql
  docker compose exec -T app tar -czf - -C /var/www/contexico storage /config > contexico-soubory.tar.gz
  ```

- **Ukázková data** (jen na čisté instalaci, po prvním nastavení): `docker compose exec app php artisan contexico:demo-seed`.
- **Kontrola:** `docker compose exec app php artisan contexico:doctor`.
- **Aktualizace:** po záloze `git pull` a `docker compose up -d`. Docker stáhne obrazy nové verze a migrace provede
  služba `migrate`.
- **Obrazy:** `ghcr.io/superwebycz/contexico` a `ghcr.io/superwebycz/contexico-web` pro amd64 a arm64, pro každé vydání
  jedna verze. Místo toho je sestavíte z vlastní kopie kódu příkazem `docker compose up -d --build`, a to i po každém
  `git pull`. Když obrazy nejdou stáhnout, `docker compose up -d` je také sestaví, jen to trvá déle.
- **HTTPS:** reverzní proxy před portem `CONTEXICO_PORT`. Do `CONTEXICO_URL` dejte adresu `https://…` a do
  `contexico.env` `SESSION_SECURE_COOKIE=true` a `TRUSTED_PROXIES` s adresou, ze které proxy přichází do kontejneru
  `web`. U proxy na stejném stroji je to brána sítě Dockeru, například `172.16.0.0/12`.

### Instalační skript pro Debian a Ubuntu

Na serveru s Ubuntu 24.04 nebo Debianem 13 (PHP 8.3 nebo novější z balíčků systému):

```bash
sudo apt install git
sudo git clone https://github.com/superwebycz/contexico /var/www/contexico
sudo bash /var/www/contexico/scripts/install.sh --url=http://dms.example.org
```

Skript:

1. nainstaluje PHP, MariaDB, nginx, Composer, poppler-utils, tesseract (`ces`, `eng`) a ImageMagick;
2. vytvoří databázi a jejího uživatele s náhodným heslem, nastaví `innodb_ft_min_token_size=3`;
3. vytvoří `.env` pro provoz (`APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` z `--url`);
4. nainstaluje závislosti Composeru bez vývojových balíčků;
5. spustí `contexico:install`, který vytvoří `APP_KEY`, provede migrace a zeptá se na prvního správce;
6. spustí frontu a plánovač jako služby systemd `contexico-queue`, `contexico-extraction@1` a `contexico-scheduler`
   ([Fronta a plánovač](#fronta-a-plánovač));
7. vytvoří web v nginx (`/etc/nginx/sites-available/contexico`);
8. vypíše `contexico:doctor`.

- **Opakované spuštění je bezpečné.** Skript doplní jen to, co chybí. Existující `.env`, jednotky systemd ani
  konfiguraci nginx nepřepíše a nic nemaže. Kdyby instalace balíčků nějaký balíček odebrala, skript skončí dřív, než
  cokoli změní.
- **Adresa:** `--url` je adresa, na které uživatelé Contexico otevírají. Výchozí je `http://<IP serveru>`. Host
  z adresy je `server_name` v nginx. S adresou `https://` skript nastaví i `SESSION_SECURE_COOKIE=true`.
- **HTTPS:** `sudo apt install certbot python3-certbot-nginx`, potom `sudo certbot --nginx -d dms.example.org`. Pokud
  jste instalovali s adresou `http://`, nastavte v `.env` `APP_URL=https://dms.example.org` a
  `SESSION_SECURE_COOKIE=true` a spusťte `sudo -u www-data php artisan config:cache` a
  `sudo -u www-data php artisan queue:restart`.
- **Příkazy na serveru:** kód patří uživateli root a data uživateli `www-data`. Příkazy `php artisan …` z této příručky
  spouštějte v `/var/www/contexico` jako `sudo -u www-data php artisan …`, `git` a `composer`
  z [postupu aktualizace](#postup-aktualizace) se `sudo`.
- **Další volby:** `--locale=cs` (čeština; bez ní je instalace anglicky), `--db-name`, `--db-user`, `--db-password-file`
  (heslo existujícího uživatele databáze). Bez dotazů na správce: `--admin-name`, `--admin-email`,
  `--admin-password-file`. Přehled: `bash scripts/install.sh --help`.
- **Workery příloh:** skript spustí jeden. V Nastavení → [Služby při startu](#služby-při-startu) zvolte Souběžně
  zpracovávané přílohy **1**, další workery přidáte podle [Fronty a plánovače](#fronta-a-plánovač).
- Debian 12 má PHP 8.2. Skript na něm skončí s radou. Použijte Docker nebo PHP 8.3 z jiného zdroje.

### Požadavky

| Co | Verze / balíček | Poznámka |
|---|---|---|
| PHP | 8.3 nebo novější | rozšíření `ctype`, `curl`, `dom`, `fileinfo`, `mbstring`, `openssl`, `pdo_mysql`, `tokenizer`, `xml` |
| Rozšíření PHP pro text Office | `zip` (php-zip), `xmlreader` (php-xml) | text dokumentů Office a LibreOffice (DOCX, XLSX, PPTX, ODT, ODS, ODP) a rozpoznání souborů, které se poznají jen nahlédnutím do balíku; potřebuje je PHP příkazové řádky (fronta) i webového serveru. Bez nich doklady fungují, text Office se nečte a Stav systému varuje |
| Composer | 2 | |
| MariaDB | 10.11 | `utf8mb4_unicode_ci`, InnoDB s FULLTEXT, `innodb_ft_min_token_size=3` |
| poppler-utils | `pdftotext`, `pdftoppm` | extrakce textu z PDF (bez nich doklady fungují, text se nehledá) |
| tesseract-ocr | s jazyky `ces` a `eng` | OCR skenů a obrázků |
| imagemagick | `convert` | miniatury obrázků (bez něj se ukáže ikona typu souboru) |

Na Ubuntu 24.04 nebo Debianu 13:

```bash
sudo apt install git composer unzip nginx mariadb-server \
    php-cli php-fpm php-mysql php-mbstring php-xml php-curl php-zip \
    poppler-utils tesseract-ocr tesseract-ocr-ces tesseract-ocr-eng imagemagick
```

Balíčky `php-…` nainstalují verzi PHP ze systému: 8.3 na Ubuntu 24.04, 8.4 na Debianu 13. Kde tato příručka uvádí
balíček, službu nebo cestu s `php8.3`, použijte na Debianu 13 `php8.4`.

### Postup instalace

1. **Kód** (do adresáře, který bude obsluhovat webový server, např. `/var/www/contexico`):

   ```bash
   sudo install -d -o "$USER" /var/www/contexico
   git clone https://github.com/superwebycz/contexico /var/www/contexico
   cd /var/www/contexico
   composer install --no-dev --optimize-autoloader
   ```

2. **Databáze** (jako správce MariaDB, `sudo mariadb`):

   ```sql
   CREATE DATABASE contexico CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'contexico'@'localhost' IDENTIFIED BY 'silne-heslo';
   GRANT ALL PRIVILEGES ON contexico.* TO 'contexico'@'localhost';
   ```

3. **Konfigurace:** `cp .env.example .env` a v `.env` nastavte aspoň `APP_URL` (adresa, na které uživatelé
   Contexico otevírají), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`; pro provoz `APP_ENV=production` a
   `APP_DEBUG=false`. `APP_KEY` nechte prázdný — vytvoří ho instalace. `APP_LOCALE` (`en` nebo `cs`, výchozí `en`)
   je jazyk instalace: určí uložené názvy systémových rolí (proto ho nastavte před instalací) a výchozí jazyk, dokud
   ho správce nezmění v Administraci (viz [Jazyk](#jazyk)).

4. **Instalace:**

   ```bash
   php artisan contexico:install
   ```

   Příkaz zkontroluje prostředí, vytvoří `APP_KEY` (existující nikdy nepřepíše), provede migrace a zeptá se na
   jméno, e-mail a heslo **prvního správce** (heslo aspoň 10 znaků, písmena i číslice). Bez terminálu:
   `--name=… --email=… --password-file=<soubor s heslem>` — heslo se nikdy nezadává na příkazové řádce.
   Výchozí instalace **neobsahuje žádné předdefinované přihlašovací údaje**. Opakované spuštění je bezpečné:
   když už v databázi jsou uživatelé, správce se nevytváří. Dokud tam není žádný uživatel, nabídne Contexico místo
   přihlášení [první nastavení v prohlížeči](#první-přihlášení).

5. **Webový server a oprávnění:** nastavte [webový server](#webový-server-nginx-a-php-fpm) a
   [oprávnění adresářů](#oprávnění-adresářů). Od tohoto kroku spouštějte `php artisan` pod uživatelem webového serveru:
   `sudo -u www-data php artisan …`.

6. **Fronta a plánovač** musí běžet trvale — viz [Fronta a plánovač](#fronta-a-plánovač). Bez nich se nic
   neskenuje, neextrahuje ani nedoručuje. Fronta má od 0.28 dva druhy workerů: **jeden worker lehkých úloh**
   (návrhy, Propojení, sken, webhooky) a **jeden až čtyři workery příloh** (text, OCR, náhledy). Vestavěné
   [Služby při startu](#služby-při-startu) je spustí samy; pod systemd nebo supervisorem nastavte obojí podle příkladů
   v [Frontě a plánovači](#fronta-a-plánovač).

7. **Kontrola:**

   ```bash
   sudo -u www-data php artisan contexico:doctor
   ```

   Vypíše stav PHP, databáze, úložiště, nástrojů OCR, fronty a plánovače, konfigurace a adresářů s radou,
   co opravit. Stejné kontroly jsou v aplikaci v **Administrace → Stav systému**.

### První přihlášení

Otevřete `APP_URL`, přihlaste se e-mailem a heslem správce z kroku 4 a pokračujte v Administraci v tomto pořadí:
oddělení a jejich workflow schvalování, typy dokumentů, skupiny v menu, role, uživatelé (viz
[Práce v Administraci](#práce-v-administraci)).

**První nastavení v prohlížeči:** dokud nikdo nemá účet (nová instalace v Dockeru), otevře Contexico místo přihlášení
stránku První nastavení. Zeptá se na jazyk a na jméno, e-mail a heslo prvního správce a rovnou ho přihlásí. Jazyk se
stane [výchozím jazykem](#jazyk) instance a systémové role v něm dostanou názvy. Jakmile existuje první účet, i
deaktivovaný, vede stránka jen na přihlášení. Audit zapíše nový účet a jazyk s IP adresou.

### Vyzkoušení s ukázkovými daty

Jen na **čisté** databázi (příkaz odmítne databázi se skutečnými daty):

```bash
php artisan migrate:fresh --force
php artisan contexico:install
php artisan contexico:demo-seed
```

Vytvoří smyšlená oddělení (Finanční, Obchodní, IT), typy Faktura, Smlouva a Objednávka s pravidly zatřídění a pro
pole, skupiny v menu (Faktury, Smlouvy, Objednávky), role Referent a Vedoucí, workflow, doklady v různých stavech
a ukázkové uživatele `@example.test` (hesla vypíše jen jednou). Od 0.19.0 vyplní i [Naši firmu](#nastavení-aplikace)
ukázkového odběratele (IČO 87654321), aby ukázka propojení předvedla i kontrolu obchodního partnera.

Od 0.34.4 jsou ukázková data ve výchozím jazyce instance (Administrace → Nastavení → Výchozí jazyk; bez něj
`APP_LOCALE`, který instalační skript nastaví volbou `--locale`). Anglická instance dostane anglické názvy (typy
Invoice, Contract a Purchase order, role Clerk a Manager). Jiný jazyk zvolí
`php artisan contexico:demo-seed --locale=cs` nebo `--locale=en`. Ukázkové soubory pro příchozí jsou
v [`examples/demo-files`](../examples/demo-files/README.cs.md): česká sada přímo ve složce, anglická
v `examples/demo-files/en`.

## Provoz serveru

Jak Contexico provozovat na serveru. Stav prostředí kdykoli ukáže `php artisan contexico:doctor` nebo
Administrace → Stav systému.

### Soukromí a odchozí komunikace

**Contexico nic neodesílá ven, pokud sami nezapnete modul a webhook nebo nepřidáte e-mailovou schránku.** Rozhraní
nenačítá nic z cizích serverů (žádné CDN, písma, analytika — ověřují testy) a jádro neposílá žádnou telemetrii;
jediné odchozí požadavky jsou podepsané webhooky a dotazy modulům, které správce aktivuje, a spojení k poštovním
serverům schránek, které správce přidá. Hodí se proto i pro prostředí bez přístupu k internetu.

**Schránky Microsoft 365** (od 0.33): Contexico se spojuje s Microsoftem jen kvůli schránkám Microsoft 365, které
přidal správce, a jen kvůli přihlášení, obnově tokenu a stahování pošty
([Microsoft 365 a Exchange Online](#microsoft-365-a-exchange-online)). Server Contexica pak potřebuje odchozí spojení:

- port 443 na `login.microsoftonline.com` — výměna kódu po přihlášení a obnova tokenu před každým stahováním (zhruba
  každých 5 minut) a před každým Vyzkoušet připojení;
- port 993 na `outlook.office365.com` — pošta (IMAP přes SSL/TLS).

Samotné přihlášení u Microsoftu probíhá v prohlížeči správce, ne na serveru. Bez schránky Microsoft 365 se Contexico
s Microsoftem nespojuje vůbec.

### Nastavení pro produkci

V `.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://dms.example.org
SESSION_SECURE_COOKIE=true
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_DAILY_DAYS=14
```

Po každé změně `.env` nebo kódu:

```bash
php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan queue:restart
```

- **HTTPS** zajišťuje webový server nebo reverzní proxy; `Strict-Transport-Security` nastavujte tam, ne v aplikaci.
- **Bezpečnostní hlavičky** nastavuje aplikace sama: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
  `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` a u stránek `Content-Security-Policy`
  (skripty jen z vlastní adresy nebo s jednorázovým `nonce`, bez `'unsafe-eval'`; styly smějí být inline).
  **Co CSP skutečně dává:** politika je vynucená (ne jen hlášená). Vložený `<script>` bez nonce, skript z cizí adresy
  ani kód sestavený z textu (`eval`, `Function()`) se nespustí; `'unsafe-eval'` od verze 0.34 v politice není, protože
  obrazovky běží na CSP buildu Alpine.js. Ochrana před vloženým HTML je ale dál **omezená**: CSP build vyhodnocuje
  atributy Alpine (`x-data`, `x-init`, `@click` …) i v HTML, které by se do stránky dostalo, jen v omezené podobě —
  bez globálních objektů (`window`, `document` …), bez zápisu do DOM a bez `x-html`. Vložené `@click` by tak pořád
  mohlo zavolat metodu komponenty, v jejímž rozsahu leží. Styly smějí být inline (`style-src 'unsafe-inline'`).
  Hlavní obranou proto zůstává, že rozhraní vypisuje data jen jako text (`x-text`, escapování v Blade).
- **Reverzní proxy / load balancer:** do `TRUSTED_PROXIES` uveďte jejich IP nebo CIDR (čárkou oddělené), jinak
  aplikace neuvidí skutečnou IP klienta (audit) ani to, že požadavek přišel přes HTTPS. Bez toho nejde ani připojit
  schránku Microsoft 365 ([Adresa Contexica a https](#adresa-contexica-a-https)). `TRUSTED_PROXIES=*`
  nepoužívejte — klient by mohl podvrhnout hlavičky `X-Forwarded-*`.
- **Cookie relace** jsou `HttpOnly` a `SameSite=Lax`; se `SESSION_SECURE_COOKIE=true` se posílají jen přes HTTPS.
  Rozhraní funguje na každé adrese, která vede na server. `SANCTUM_STATEFUL_DOMAINS` v `.env` ho omezí na vyjmenované
  hosty.
- **Přihlašování** je omezeno na `LOGIN_PER_MINUTE` pokusů za minutu na e-mail a IP (výchozí 5), API na
  `API_PER_MINUTE` požadavků za minutu na uživatele (výchozí 300); vytváření tokenů a hesel, ukládání nastavení
  modulů s klíči a ověřování konektorů na `USER_SECRETS_PER_MINUTE` za minutu na správce (výchozí 10).
- **Zálohy a API klíče modulů:** databáze obsahuje nastavení modulů včetně API klíčů poskytovatelů, šifrovaná
  `APP_KEY`; záloha s databází i `.env` tedy obsahuje vše potřebné k jejich přečtení. Při ztrátě zálohy klíče u
  poskytovatelů zrušte a vydejte nové — viz [API klíče modulů v záloze](#api-klíče-modulů-v-záloze).
- **Hesla e-mailových schránek** (od 0.30): heslo i heslo aplikace jsou v databázi šifrovaná `APP_KEY` stejně jako
  klíče modulů a rozhraní je už nikdy neukáže. Stejně je šifrované přihlášení schránek Microsoft 365 (od 0.33,
  obnovovací token). Po ztrátě `APP_KEY` je nutné hesla zadat znovu a schránky Microsoft 365 znovu připojit
  ([Import z e-mailu](#import-z-e-mailu)). Limit `USER_SECRETS_PER_MINUTE` platí i pro uložení schránky
  (včetně Zapnout a Vypnout) a pro Vyzkoušet připojení.
- **Logy** (`storage/logs`): s `LOG_STACK=daily` se denně otáčejí a drží `LOG_DAILY_DAYS` dní; alternativně
  `logrotate` nad `storage/logs/*.log`. Logy neobsahují obsah souborů ani hesla. Odmítnuté požadavky modulů na
  externí API (chybějící oprávnění, neplatný token) se do logu nezapisují — modul dostane odpověď 4xx.

### Webový server (nginx a PHP-FPM)

Kořen webu je adresář `public/`; vše ostatní (`.env`, `storage`, `vendor`) musí zůstat mimo dosah webu.
Konfiguraci webu uložte do souboru `/etc/nginx/sites-available/contexico`:

```nginx
server {
    listen 80;
    server_name dms.example.org;
    root /var/www/contexico/public;
    index index.php;
    client_max_body_size 25M;   # aspoň DOCUMENTS_MAX_FILE_SIZE_KB

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;   # Debian 13: php8.4-fpm.sock
        fastcgi_read_timeout 120;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}
```

Web zapněte a certifikát i port 443 nechte doplnit nástrojem certbot:

```bash
sudo ln -s /etc/nginx/sites-available/contexico /etc/nginx/sites-enabled/contexico
sudo nginx -t && sudo systemctl reload nginx
sudo apt install certbot python3-certbot-nginx
sudo certbot --nginx -d dms.example.org
```

S vlastním certifikátem certbot vynechte a do konfigurace webu doplňte `listen 443 ssl;`, `ssl_certificate` a
`ssl_certificate_key`.

V `php.ini` (FPM) nastavte `upload_max_filesize` aspoň na `DOCUMENTS_MAX_FILE_SIZE_KB` (výchozí `20M`),
`post_max_size` o něco výš (`21M`) a `memory_limit` aspoň `128M`. Na Ubuntu 24.04 je dejte například do
`/etc/php/8.3/fpm/conf.d/90-contexico.ini` a spusťte `sudo systemctl reload php8.3-fpm`; na Debianu 13 použijte
`/etc/php/8.4/fpm/conf.d/90-contexico.ini` a `php8.4-fpm`.

### Oprávnění adresářů

Uživatel webového serveru, fronty a plánovače (např. `www-data`) musí zapisovat do `storage/`,
`bootstrap/cache/`, do úložiště příloh (`DOCUMENTS_STORAGE_ROOT`, výchozí `storage/app/documents`) a do adresáře
příchozích včetně archivů. Ostatní soubory mu stačí číst.

```bash
cd /var/www/contexico
sudo chown -R www-data:www-data storage
sudo chown -R "$USER":www-data bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
sudo chown "$USER":www-data .env
sudo chmod 660 .env
```

`$USER` zastupuje vlastníka kódu, který spouští `git` a `composer` (Composer zapisuje i do `bootstrap/cache`): po ruční
instalaci je to váš uživatel, po instalačním skriptu místo něj napište `root`. V `.env` jsou hesla, proto ho nesmějí číst
ostatní uživatelé serveru. Příkazy `php artisan …` z této příručky spouštějte pod uživatelem webového serveru:
`sudo -u www-data php artisan …`.

### Fronta a plánovač

Obojí musí běžet trvale. **Plánovač** každou minutu skenuje adresář příchozích, od 0.30 stahuje e-mailové schránky,
které jsou na řadě ([Import z e-mailu](#import-z-e-mailu); stahování je příkaz plánovače, ne úloha fronty), doručuje
webhooky, zapisuje tep, každých 5 minut skenuje moduly, denně maže starou spotřebu modulů a od 0.29 v noci spouští
kontrolu archivu ([Noční kontrola archivu](#noční-kontrola-archivu)). **Fronta** (`QUEUE_CONNECTION=database`) má
od verze 0.28 dvě části:

- **Lehké úlohy** (fronta `default`): návrhy zatřídění a „Znovu navrhnout“, Propojení a obchodní partneři po uložení
  dokladu, ruční sken („Skenovat nyní“), opakování položek Příchozích, doručování webhooků, skenování modulů, tep
  fronty a od 0.31 [hromadné změny dokladů](#hromadné-změny) po částech. Zpracovává je **právě jeden worker**
  (`--queue=default`).
- **Přílohy** (fronta `extraction`): text a OCR příloh a položek Příchozích, text dokumentů Office a náhledy.
  Zpracovává je **jeden až čtyři workery** (`--queue=extraction`), každý jednu přílohu najednou. Od 0.29 v ní běží
  i krátké dávky kontroly archivu (asi 60 s, vždy čeká nejvýš jedna), takže nová příloha čeká nejvýš na jednu dávku
  ([Kontrola archivu](#kontrola-archivu)).

Velká dávka skenů tak nezdrží ostatní práci: ruční sken, Propojení, webhooky a tep fronty běží hned, i když workery
příloh mají práci na desítky minut. Text, OCR a náhled **nových** příloh se řadí za dávku podle pořadí; víc workerů
příloh dávku zkrátí, pořadí nezmění (návrh zatřídění nové položky Příchozích čeká na její text). Dlouhé přepočty
mezi lehkými úlohami (Propojení u typu, kontrola vazeb, obchodní partneři) zdrží ostatní lehké úlohy jako dřív.

**Hromadné změny** (od 0.31) běží ve frontě lehkých úloh po částech nejvýš 50 dokladů a 15 s; další část se zařadí na
konec fronty, takže jiná lehká úloha čeká nejvýš na rozpracovanou část a na úlohy zařazené před ní. Části samy čekají za
dlouhými přepočty a za doručováním webhooků (modul, který odpovídá pomalu, drží frontu až 330 s na jednu úlohu
doručování). Změna hodnoty pole navíc zařadí přepočet Propojení u každého změněného dokladu, kterého se Propojení týká
(typ s Propojením nebo účastí na propojení, doklad s vazbou), u velkých textů OCR 1–2 s na doklad; ostatní lehké úlohy pak mohou čekat desítky sekund. Změřené časy jsou v [Malé a velké změny,
fronta](#malé-a-velké-změny-fronta).

Kolik příloh se zpracovává současně, zvolí správce v **Administrace → Nastavení → Služby při startu**, řádek Fronta
úloh, **Souběžně zpracovávané přílohy** (Automaticky nebo 1–4, viz [Služby při startu](#služby-při-startu)).
Vestavěné služby podle volby workery spustí samy. Pod systemd nebo supervisorem spustí správce workery příloh podle
příkladů níže a v Nastavení zvolí **stejné číslo**, aby Nastavení a Stav systému ukazovaly skutečný stav (vlákna OCR
na volbě nezávisí, jsou vždy jedno).

- **Do fronty lehkých úloh nikdy nespouštějte druhý worker** (ani ručně vedle služby). Úlohy v ní smějí běžet až
  hodinu a dva workery by úlohu delší než 400 s zpracovaly dvakrát. Víc workerů smí mít jen fronta příloh.
- **Worker bez `--queue` čte jen lehké úlohy.** Přílohy by zůstaly „Ve frontě“, i když tep fronty svítí zeleně; po
  10 minutách to Stav systému ukáže varováním „Fronta příloh stojí“.
- **Po pádu workeru** (výpadek proudu, nedostatek paměti, `kill -9`) se rozpracovaná úloha vrátí do fronty po 400 s
  (`retry_after`, do 0.27 to bylo 90 s). Je to vždy déle, než smí trvat nejdelší úloha přílohy (330 s), takže druhý
  worker nikdy nepřevezme OCR, které ještě běží. Se zvýšeným `EXTRACTION_TIMEOUT_SECONDS` nebo
  `THUMBNAILS_TIMEOUT_SECONDS` se hodnota zvýší sama.
- **Priorita:** každý worker si při startu sám sníží prioritu o 5 (`nice`) a nástroje OCR, převodu stránek a náhledů
  běží ještě o 10 níž a s jedním vláknem ([Extrakce textu a OCR](#extrakce-textu-a-ocr)). Web a databáze tak mají
  přednost; správce nic nenastavuje. `nice` ale nezpomalí práci, kterou za úlohu dělá databáze, ani zápis na disk.

Že fronta i plánovač běží, ukazuje Stav systému: tep zelený do 3 minut a sekce **Fronty** s počty čekajících
a zpracovávaných úloh ([Stav systému a indexace](#stav-systému-a-indexace)).

**systemd** — `/etc/systemd/system/contexico-queue.service` (lehké úlohy), šablona
`/etc/systemd/system/contexico-extraction@.service` (přílohy; číslo za `@` je číslo workeru) a
`contexico-scheduler.service`:

```ini
[Unit]
Description=Contexico queue worker (light jobs)
After=network.target mariadb.service

[Service]
User=www-data
WorkingDirectory=/var/www/contexico
ExecStart=/usr/bin/php artisan queue:work --queue=default --name=default --sleep=3 --timeout=330 --tries=3 --max-time=3600
Restart=always
KillMode=mixed
TimeoutStopSec=340
CPUWeight=20

[Install]
WantedBy=multi-user.target
```

```ini
[Unit]
Description=Contexico attachment worker %i
After=network.target mariadb.service

[Service]
User=www-data
WorkingDirectory=/var/www/contexico
ExecStart=/usr/bin/php artisan queue:work --queue=extraction --name=extraction-%i --sleep=3 --timeout=330 --tries=3 --max-time=3600
Restart=always
KillMode=mixed
TimeoutStopSec=340
CPUWeight=20

[Install]
WantedBy=multi-user.target
```

```ini
[Unit]
Description=Contexico scheduler
After=network.target mariadb.service

[Service]
User=www-data
WorkingDirectory=/var/www/contexico
ExecStart=/usr/bin/php artisan schedule:work
Restart=always

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now contexico-queue contexico-extraction@1 contexico-scheduler
sudo systemctl enable --now contexico-extraction@2    # druhý worker příloh; další čísla až do 4
sudo systemctl disable --now contexico-extraction@2   # worker dokončí rozpracovanou přílohu a skončí
```

- `KillMode=mixed`: při `systemctl stop` nebo `restart` dostane signál TERM jen worker, ne nástroj (`tesseract`),
  který právě čte stránku. Worker přílohu dokončí a skončí. S výchozím `KillMode=control-group` dostane signál
  i `tesseract`, rozpracované OCR se přeruší a úloha přijde o jeden ze tří pokusů (zopakuje se po 30 s, text se
  neztratí). Obojí je ověřené na vývojovém stroji.
- `TimeoutStopSec=340`: déle, než smí trvat nejdelší úloha přílohy (330 s). Kratší limit by po svém uplynutí ukončil
  celou jednotku natvrdo a úloha by zůstala rozpracovaná až do `retry_after`. Kdo zvýší `EXTRACTION_TIMEOUT_SECONDS`,
  nastaví `TimeoutStopSec` (a `stopwaitsecs` supervisoru) na novou hodnotu + 40 s.
- `CPUWeight=20` je levná pojistka pro server, kde systemd dělí procesor mezi služby (PHP-FPM ve vlastní jednotce):
  `nice` workerů platí jen mezi procesy jedné skupiny, váha dá webu přednost i mezi jednotkami. **Měření nutnost
  neprokázalo:** web v oddělené skupině procesů odpovídal na vývojovém stroji během dávky OCR stejně rychle jako
  v klidu, procesor ale v tom běhu nebyl plně vytížený. Řádek můžete vynechat.

**supervisor** (`/etc/supervisor/conf.d/contexico.conf`):

```ini
[program:contexico-queue]
command=php /var/www/contexico/artisan queue:work --queue=default --name=default --sleep=3 --timeout=330 --tries=3 --max-time=3600
user=www-data
autostart=true
autorestart=true
stopwaitsecs=340

[program:contexico-extraction]
command=php /var/www/contexico/artisan queue:work --queue=extraction --name=extraction-%(process_num)d --sleep=3 --timeout=330 --tries=3 --max-time=3600
process_name=%(program_name)s-%(process_num)d
numprocs=2
numprocs_start=1
user=www-data
autostart=true
autorestart=true
stopwaitsecs=340

[program:contexico-scheduler]
command=php /var/www/contexico/artisan schedule:work
user=www-data
autostart=true
autorestart=true
```

`numprocs` je počet workerů příloh (1–4); `numprocs_start=1` je čísluje od 1 jako vestavěné služby (supervisor jinak
čísluje od 0). `contexico-queue` má vždy jen jeden proces. Po změně souboru `sudo supervisorctl reread` a `sudo
supervisorctl update`. `stopasgroup` nechte vypnuté (výchozí stav): jinak by signál při zastavení dostal i `tesseract`
a rozpracované OCR by se přerušilo.

Místo `schedule:work` lze použít cron, v crontabu uživatele webového serveru (`sudo crontab -u www-data -e`):
`* * * * * cd /var/www/contexico && php artisan schedule:run >> /dev/null 2>&1`.

Neúspěšné úlohy fronty jsou v Administrace → Stav systému (typ, čas, krátký kód chyby) a tlačítko
„Zopakovat neúspěšné úlohy“ je znovu zařadí (nejvýše 500 najednou). Úlohy textu, OCR a náhledů vrátí vždy do fronty
příloh, i když selhaly ve frontě lehkých úloh před verzí 0.28.

- **Vývoj:** `composer dev`, nebo samostatně `php artisan queue:listen --queue=default,extraction --timeout=330
  --tries=3` — jeden proces pro obě fronty (lehké úlohy mají přednost), pro každou úlohu načte aktuální kód, po
  úpravě kódu není nutný restart (je pomalejší). Zastavení `queue:listen` rozpracovanou úlohu nedokončí: jeho děti
  (`queue:work --once`) na signál TERM skončí hned a úloha se vrátí do fronty až po `retry_after` (400 s).
- **Provoz:** worker lehkých úloh (`php artisan queue:work --queue=default`) a workery příloh (`--queue=extraction`)
  pod systemd nebo supervisorem (výše), nebo jako [Služby při startu](#služby-při-startu). **Dlouho běžící
  `queue:work` drží kód načtený při startu** — po každé aktualizaci kódu spusťte `php artisan queue:restart`
  (workery se ukončí a správce procesů je znovu nastartuje), jinak se nové úlohy zpracují starým kódem. Při
  aktualizaci na 0.28 to nestačí, viz [Aktualizace na 0.28](#aktualizace-na-028).

### Služby při startu

Od 0.16.0 může Contexico své služby spouštět a hlídat samo: **Administrace → Nastavení → Služby při startu**.
Správce tam zaškrtne, co má běžet; dohled `php artisan contexico:services` zaškrtnuté služby spustí, po pádu je
znovu nastartuje (po 5, 10, 20 … nejvýše 60 s) a vypnuté zastaví. Služba, která už běží spuštěná jinak (ručně,
systemd, supervisor), se nespouští podruhé — stránka ukáže „běží (spuštěná ručně…)“. Výstup služeb je v
`storage/logs/service-<název>.log`, změna volby se zapíše do auditu.

Dohled se spouští jednou při startu serveru — pod uživatelem, pod kterým má Contexico běžet:

```bash
php artisan contexico:services --install     # položka @reboot v crontabu tohoto uživatele (bez sudo)
php artisan contexico:services               # spustí dohled hned (nebo restart počítače)
php artisan contexico:services --uninstall   # položku z crontabu odebere
```

**Vestavěné služby:** fronta úloh (worker lehkých úloh `queue:work --queue=default` a workery příloh
`queue:work --queue=extraction`, viz níže), plánovač (`schedule:work`) — obě zapnuté
z výchozího nastavení — a vývojový webový server (`artisan serve` na 127.0.0.1, `SERVICES_WEB_PORT`, výchozí
vypnutý; v produkci běží nginx a PHP-FPM). Od 0.19.0 se vývojový webový server spouští s `--no-reload` a se dvěma
procesy (`PHP_CLI_SERVER_WORKERS`, počet mění `SERVICES_WEB_WORKERS`), takže během Navrhnout pomocí AI (až 30 s)
ostatní stránky nečekají ([Propojení dokladů](#propojení-dokladů)); změnu `.env` aplikace server převezme až po
vypnutí a zapnutí služby, změnu `SERVICES_WEB_PORT` a `SERVICES_WEB_WORKERS` (i nové volby služeb po aktualizaci) až
po restartu dohledu — dohled drží nastavení načtené při svém startu. Kdo už má frontu a plánovač pod systemd nebo supervisorem (viz výše),
dohled nepotřebuje.

**Fronta úloh a souběžně zpracovávané přílohy** (od 0.28; [Fronta a plánovač](#fronta-a-plánovač)):

- Služba **Fronta úloh** je dál jeden řádek s jedním zaškrtávátkem, které zapíná a vypíná všechny její procesy:
  jeden worker lehkých úloh a workery příloh. V řádku je rozbalovací seznam **Souběžně zpracovávané přílohy**:
  „Automaticky (podle serveru: N)“ nebo pevně 1 až 4. Volba se uloží hned po výběru, zapíše se do auditu (předchozí
  a nová hodnota) a platí za běhu. Stav řádku ukazuje, co běží: „běží: lehké úlohy 1, přílohy 2“. Když se worker
  příloh nepodaří spustit, skončí s chybou nebo jeho číslo běží mimo dohled, ukáže to řádek pod stavem.
- **Automaticky** = menší z (polovina procesorů zaokrouhlená dolů, celé GB dostupné paměti), vždy 1 až 4. Procesory:
  menší z počtu, který systém procesu dovolí (jako `nproc`), a limitu kontejneru (`cpu.max` cgroup v2 vlastní
  skupiny i nadřazených, zaokrouhleno nahoru). Paměť: **dostupná** paměť (`MemAvailable` z `/proc/meminfo`, ne sloupec
  „free“), v kontejneru s limitem paměti menší z ní a místa do limitu (`memory.max` bez cache souborů). Příklady:
  1 GB VPS → 1; 2 vCPU a 4 GB → 1; 4 vCPU a 8 GB → 2; 8 vCPU a 16 GB → 4.
- Automatický počet se **spočítá jednou při startu dohledu** a do jeho restartu se nemění — nekolísá s pamětí za
  běhu. Po zvětšení nebo zmenšení VPS se nová hodnota projeví až po restartu dohledu nebo serveru; kdo nechce čekat,
  zvolí pevné číslo. Dohled startuje se serverem, kdy je volné paměti nejvíc; když server za provozu paměť
  potřebuje na jiné služby, zvolte menší pevné číslo. Bez běžícího dohledu (systemd, supervisor) ukáže Nastavení
  odhad webového serveru a označí ho jako odhad.
- **Omezení:** limity cgroup v1 (starší kontejnery) se nečtou a neobvyklé kontejnery (např. `lxcfs`) mohou dát
  špatné číslo — tam zvolte pevnou hodnotu.
- **Změna za běhu:** zvýšení — nový worker naběhne do jednoho průchodu dohledu (do 5 s). Snížení — přebytečný worker
  dostane pokyn skončit (signál TERM), rozpracovanou přílohu dokončí (nejdéle asi 5,5 minuty) a pak skončí; řádek do
  té doby ukazuje „…, 1 končí po dokončení přílohy“. Nic se nezabíjí a nic se nezpracuje dvakrát; jen worker, který by
  se zasekl a do 340 s neskončil, dohled ukončí natvrdo. Vypnutí celé Fronty úloh a zastavení dohledu jsou rychlé:
  signál TERM všem procesům najednou, nejvýš 10 s čekání, pak natvrdo. Přerušená příloha se vrátí do fronty po
  `retry_after` (400 s).
- Ručně spuštěný worker se nespouští podruhé, posuzuje se každý proces zvlášť: jako worker lehkých úloh se počítá
  `queue:work` nebo `queue:listen` bez `--queue` nebo se seznamem front, který obsahuje `default` (i `composer dev`),
  jako worker příloh N proces s `--name=extraction-N`.
- **Systemd nebo supervisor:** když frontu nespouští dohled (běží mimo něj, nebo dohled neběží), volba se uloží
  a pod ní stojí připomenutí: workery příloh nastavte tam podle [Fronty a plánovače](#fronta-a-plánovač) a tady
  zvolte stejné číslo, aby Nastavení a Stav systému ukazovaly skutečný stav.
- **Logy:** worker lehkých úloh `storage/logs/service-queue.log` (jako dřív), workery příloh
  `storage/logs/service-queue-extraction-1.log` až `service-queue-extraction-4.log`.
- **Restart dohledu po aktualizaci:** dohled drží příkazy služeb načtené při svém startu. Když nová verze změní dohled
  nebo vestavěné služby tak, že je restart nutný (poprvé 0.28), ukáže Nastavení i Stav systému varování „Dohled
  služeb běží se starší verzí, která nezná nové volby fronty.“ Postup restartu je v [Aktualizaci na
  0.28](#aktualizace-na-028). Po běžné aktualizaci se varování neukáže a restart dohledu není potřeba.

**Další služby** (moduly, lokální modely) popíše správce serveru souborem `<název>.json` v adresáři
`SERVICES_PATH` (výchozí `storage/services`); v Nastavení se objeví se zaškrtávátkem, výchozí vypnuté. Rozhraní
služby jen zapíná a vypíná — příkaz se nikdy nezadává z prohlížeče. Název souboru: malá písmena, číslice a `_`.

```json
{
  "name": {"cs": "Ollama — lokální modely", "en": "Ollama — local models"},
  "command": ["/home/contexico/.local/ollama/bin/ollama", "serve"],
  "cwd": "/home/contexico",
  "env": {"OLLAMA_HOST": "127.0.0.1:11434"},
  "detect": "/ollama\\x00serve/",
  "any_cwd": true
}
```

`command` je seznam (program a argumenty, bez shellu; `{php}` = PHP, které spustilo dohled), `cwd` absolutní
cesta, `env` nepovinné proměnné. `detect` (nepovinný regulární výraz nad příkazovou řádkou procesu, části oddělené
`\x00`) pozná službu spuštěnou jinak; bez něj se porovnají argumenty příkazu. `any_cwd: true` hledá proces
v libovolném adresáři. Chybný soubor se nepoužije a Nastavení ukáže důvod. Příklad pro AI modul je v
[README modulu](../modules/ai-suggest/README.cs.md), pro modul reportů v [Službách modulu reportů](#služby-modulu-reportů).

### Extrakce textu a OCR

Potřebné systémové balíky (Debian/Ubuntu, viz [Požadavky](#požadavky)):

```bash
sudo apt install poppler-utils tesseract-ocr tesseract-ocr-ces tesseract-ocr-eng php-zip
```

Konfigurace v `.env` (vše má bezpečnou výchozí hodnotu): `EXTRACTION_ENABLED`, `OCR_ENABLED`, `PDFTOTEXT_BIN`,
`PDFTOPPM_BIN`, `TESSERACT_BIN` (výchozí název v `PATH`), `OCR_LANGUAGES=ces+eng`, `OCR_MAX_PAGES=50`,
`OCR_MAX_PIXELS=50000000`, `EXTRACTION_TIMEOUT_SECONDS=300`, `EXTRACTION_MAX_TEXT_BYTES=2097152`, `PHP_CLI_BIN`
(od 0.27, PHP, které čte text dokumentů Office; prázdné = výchozí, viz [Text dokumentů Office](#text-dokumentů-office)),
`SEARCH_PER_MINUTE=60`, `INDEXING_PER_MINUTE=30`, `SEARCH_SUMMARY_WEIGHT=2` (váha shrnutí v hledání, viz
[Shrnutí dokladu](#shrnutí-dokladu)).

Fronta musí běžet trvale, jinak přílohy zůstanou „Ve frontě“ (upload tím nikdy neselže) a „Skenovat nyní“,
„Zopakovat“ a „Znovu navrhnout“ se neprovedou (plánovaný sken každou minutu běží i bez fronty). Od 0.28 čtou text
a OCR **workery příloh** (fronta `extraction`), sken a návrhy worker lehkých úloh; bez workeru příloh zůstanou
přílohy „Ve frontě“, i když sken a tep fronty fungují ([Fronta a plánovač](#fronta-a-plánovač)). Stránka Import po
„Skenovat nyní“ sleduje průběh a když sken do minuty nezačne, upozorní „Zpracování fronty zřejmě neběží“.

**Priorita a vlákna** (od 0.28, pevně v kódu, správce nic nenastavuje): `pdftotext`, `pdftoppm` a `tesseract` běží
s nižší prioritou (`nice 10` vůči workeru, který má sám `nice 5`; výsledná priorita nástroje je 15) a `tesseract`
s jedním vláknem OpenMP (`OMP_THREAD_LIMIT=1`). Jedno vlákno je na stránku stejně rychlé jako čtyři a spálí asi
třetinu procesoru; dva workery bez omezení vláken byly pomalejší než jeden. Měřeno na vývojovém stroji se 4 vlákny
(20 jednostránkových skenů): 1 worker 31,5 s, 2 workery s jedním vláknem 16,4 s, 2 workery bez omezení 55,8 s;
web během dávky odpovídal stejně rychle jako v klidu.

Po nasazení (a po instalaci nástrojů) zpracujte existující přílohy výslovným příkazem — migrace extrakci nespouští:

```bash
php artisan contexico:index-files            # (--missing) přílohy bez záznamu nebo s chybou + dopočet search_text
php artisan contexico:index-files --all      # znovu vše
php artisan contexico:index-files --chunk=500
php artisan contexico:index-files --dates    # jen přestavba dat pro hledání (viz Hledání)
php artisan contexico:index-files --skipped --limit=3   # od 0.27: zkouška na třech přeskočených souborech Office
php artisan contexico:index-files --skipped  # od 0.27: text Office přeskočený před 0.27 (přílohy a položky Nová)
php artisan contexico:index-files --stuck    # od 0.29: znovu zařadí uvízlé a nezpracované texty
```

Když zpracování selže: v Administrace → Indexace je počet podle stavů, seznam chyb a varování, pokud chybí nástroj,
jazyková data OCR nebo PHP pro čtení textu Office. `binary_missing` („chybí nástroj na serveru“) = doinstalujte
balíky nebo opravte cestu v `.env`, pak „Zopakovat neúspěšné“; u dokumentů Office to znamená, že PHP fronty nemá
rozšíření `zip` nebo `xmlreader` — nainstalujte `php8.3-zip` (a `php8.3-xml`), spusťte `php artisan queue:restart`,
pak „Zopakovat neúspěšné“ pro přílohy a `php artisan contexico:index-files --skipped` pro položky Příchozích ve stavu
Nová (jiná cesta k jejich textu není). Je to přechodná chyba: tři pokusy, potom „Chyba“. `timeout` = zvyšte
`EXTRACTION_TIMEOUT_SECONDS` (u systemd a supervisoru i `TimeoutStopSec` a `stopwaitsecs`, viz [Fronta a
plánovač](#fronta-a-plánovač)). `corrupt_file`, `password_protected` („soubor je chráněn
heslem“, u PDF i zaheslovaných ODT, ODS a ODP), `too_large` („soubor je příliš velký nebo složitý na přečtení“,
u obrázků nad `OCR_MAX_PIXELS` a u dokumentů Office nad limity níže) jsou trvalé chyby souboru a automaticky se
neopakují; po nahrazení souboru lze přílohu znovu zpracovat. `file_missing` („soubor v úložišti chybí“, od 0.29)
znamená, že soubor přílohy v úložišti není; chyba přijde hned při prvním pokusu a „Zopakovat neúspěšné“ ji přeskočí,
dokud soubor neobnovíte ([Uvízlé texty a chybějící soubory v
Indexaci](#uvízlé-texty-a-chybějící-soubory-v-indexaci)). Podrobnosti chyb jsou v `storage/logs` (bez obsahu
souborů), do databáze se ukládá jen kód.

Testy se skutečnými nástroji: skupina `extraction-binaries` (`php artisan test --group=extraction-binaries`)
potřebuje poppler-utils, tesseract s jazyky `ces` a `eng`, rozšíření PHP `zip` a `xmlreader` a pro část testů čtečky
Office `prlimit` (util-linux). Bez nich se přeskočí a `composer quality` vypíše počet přeskočených testů;
s `CONTEXICO_REQUIRE_BINARIES=1` (CI) je přeskočení chyba.

#### Text dokumentů Office

Od verze 0.27 čte Contexico text příloh a příchozích položek **DOCX, XLSX, PPTX** (Word, Excel, PowerPoint)
a **ODT, ODS, ODP** (LibreOffice). Jako u PDF se pak najdou v hledání a pracují s nimi pravidla zatřídění, čtení IČO
a DIČ, Propojení, data dokladu, AI u dokladu i AI modul. Text čte samo PHP (rozšíření `zip` a `xmlreader`): kvůli
čtení soubor neopustí server, nepřevádí se do jiného formátu a nerozbaluje se na disk. Miniaturu ani náhled obsahu
tyto soubory nemají; místo miniatury je ikona dokumentu (DOCX, ODT), tabulky (XLSX, ODS) nebo prezentace (PPTX,
ODP). V API přílohy je `text_method` `office`.

- **Co se čte:** u Wordu a ODT tělo s tabulkami a textovými poli, záhlaví a zápatí, poznámky pod čarou
  a vysvětlivky; sledované změny jako po jejich přijetí (smazaný text ne), u polí (číslo stránky, datum) jen
  zobrazená hodnota. U Excelu a ODS všechny listy včetně skrytých (název listu je samostatný řádek), u vzorce jen
  poslední spočítaná hodnota, datum jako `2026-10-17`, čas jako `14:30`. Čísla z Excelu jsou tak, jak jsou uložená
  (`1250.5`, bez měny a mezer mezi tisíci), z ODS text, který tabulka zobrazuje (`1 250,50 Kč`). U PowerPointu
  a ODP snímky včetně skrytých a za každým jeho poznámky řečníka.
  Nečtou se komentáře, grafy, SmartArt, předlohy a rozvržení snímků, pravdivostní a chybové hodnoty buněk ani text
  obrázků uvnitř souboru (OCR se na ně nespouští).
- **Rozložení:** každý odstavec a každý řádek tabulky je jeden řádek textu, buňky dělí tři mezery (víc, když je
  zvýšený `CLASSIFY_LINE_GAP`), prázdné buňky se vynechají a víc odstavců v jedné buňce se spojí mezerou. Pravidla
  pro hodnoty polí a čtení IČO vedle popisku tak fungují jako u PDF. Částka „1 250,50 Kč“ z buňky Excelu se najde
  jen jako `1250.5` a IČO uložené v Excelu jako číslo ztratí úvodní nuly (`01234567` je v textu `1234567`).
- **Jak se čte:** v samostatném podprocesu PHP v téže úloze fronty — paměť PHP 256 MB, adresní prostor 512 MB
  (`prlimit` z util-linux; bez něj platí jen limit PHP a Stav systému varuje), nižší priorita (`nice 10`) a vlastní
  časový limit 120 s (nejvýš `EXTRACTION_TIMEOUT_SECONDS`).
- **Limity** (pevné v `config/contexico.php`, klíč `extraction.package`; v `.env` se nemění): nejvýš 10 000 položek
  v balíku, 100 MB rozbaleného obsahu celkem, poměr komprese nejvýš 100 : 1 u položky, ze které se přečetlo přes
  10 MB, a 1 000 000 buněk (počítá se každá buňka, i prázdná; opakované prázdné buňky a řádky, kterými LibreOffice
  končí listy, jen jednou). Překročení kteréhokoli limitu, paměti nebo času je `too_large`, trvale a bez opakování
  (další pokus by trval stejně dlouho). Text delší než `EXTRACTION_MAX_TEXT_BYTES` (výchozí 2 MB) se **zkrátí**:
  příloha je „Zpracováno“ s poznámkou „text byl zkrácen“ a najde se podle začátku textu.
- **PHP pro čtení:** výchozí je PHP, které právě běží (worker fronty, `artisan serve`), pod PHP-FPM `PHP_BINDIR/php`
  (obvykle `/usr/bin/php`). Hodnota se počítá v konfiguraci, takže po `php artisan config:cache` platí pro web
  i frontu PHP, které cache vytvořilo. Na serveru s **více verzemi PHP** nastavte v `.env` `PHP_CLI_BIN` na PHP 8.3
  s rozšířeními `zip` a `xmlreader` (např. `/usr/bin/php8.3`); Indexace pak kontroluje právě toto PHP.
- **Rozpoznání typu:** o typu rozhoduje obsah souboru (`finfo`), přípona mu musí odpovídat. Některé skutečné soubory
  Office (např. z Wordu pro Mac nebo ODS s jiným pořadím položek) `finfo` nepozná; u povolené přípony Office pak
  Contexico nahlédne do balíku (seznam typů a hlavní část, nic nerozbaluje) a uloží správný typ. Proto potřebuje
  rozšíření `zip` a `xmlreader` i PHP webového serveru — bez nich se takové soubory odmítnou jako dřív („Obsah
  souboru neodpovídá jeho příponě.“). Stejně se odmítne šablona, prezentace `.ppsx`, soubor s makry v neobvyklém
  rozložení i obyčejný ZIP přejmenovaný na `.docx`. Dokument Wordu s makry (`.docm` přejmenovaný na `.docx`)
  v běžném rozložení se přijme jako dřív; Contexico z něj čte jen text a makra se na serveru nikdy nespouštějí.
- **Zaheslované a staré soubory:** `.docx`, `.xlsx` a `.pptx` chráněné heslem jsou uvnitř kontejner starého formátu
  Office, stejně jako přejmenované `.doc`, `.xls` a `.ppt`. Takový soubor se nepřijme při nahrání ani v importu:
  „Soubor je chráněný heslem, nebo je ve starém formátu Office (.doc, .xls, .ppt). Uložte ho bez hesla jako .docx,
  .xlsx nebo .pptx, případně jako PDF.“ (v importu kód `protected_or_legacy`). Soubory s příponou `.doc`, `.xls`
  a `.ppt` dostanou dál „Tento typ souboru není povolen.“ Zaheslovaný ODT, ODS nebo ODP se nahraje, jeho text ale
  skončí chybou `password_protected` („Chyba: soubor je chráněn heslem“); uložte ho bez hesla a nahrajte znovu.
- **Soubory nahrané před 0.27** mají ve sloupci Text „Nepodporovaný typ“ (stav Přeskočeno) a samy se nedoplní.
  Správce je doplní jednou příkazem `--skipped` (níže, postup v [Aktualizace na 0.27](#aktualizace-na-027)) nebo po
  jedné tlačítkem **Znovu zpracovat** v detailu dokladu (vidí ho jen správce; výsledek je stejný). Soubory, které
  import dřív odmítl, se samy nevrátí — postup je v [Adresář příchozích (import)](#adresář-příchozích-import), bod
  Při selhání.

**`contexico:index-files --skipped`** (od 0.27) vezme jen záznamy, které zůstaly bez textu Office: aktivní přílohy
DOCX, XLSX, PPTX, ODT, ODS a ODP s textem Přeskočeno (`unsupported_type`) a položky Příchozích těchto typů ve stavu
**Nová** s textem Přeskočeno nebo s chybou `binary_missing`. Zařadí je stejnou úlohou jako nové nahrání. PDF
s vypnutým OCR ani jiné přeskočené soubory nebere a `search_text` nepřepočítává. U položek Příchozích se znovu
vyhodnotí pravidla zatřídění (návrh se může změnit), položka se ale nepřiřadí uživateli podle pravidla a ruční
přiřazení zůstane. Příkaz vypíše `Queued N attachment(s) and M incoming item(s) for Office text.` a druhé spuštění
už nic nezařadí. `--limit=N` vezme nejvýš N záznamů celkem, nejdřív přílohy — slouží ke zkoušce před hromadným
během. Příkaz skončí chybou a nic nezmění s `--all` nebo `--dates`, s `--limit` bez `--skipped` nebo s `--limit`,
které není kladné celé číslo, a při vypnuté extrakci (`EXTRACTION_ENABLED=false`, jinak by se záznamy natrvalo
označily „extrakce textu je vypnutá“). Kolik záznamů čeká, ukáže poznámka v Administrace → Indexace. **Pozor:** se
zapnutým AI modulem jde text doplněných položek Příchozích modelu (modul je zpracuje jako nové; s cloudovým modelem
to stojí tokeny) a každá doplněná příloha pošle modulům s oprávněním `documents:read` webhook `file.text_extracted`
(jen čísla dokladu a přílohy; [Kam jdou data](#kam-jdou-data)).

### Náhledy dokladů

Od verze 0.17 mají přílohy **miniaturu první strany**: v seznamu dokladů v zobrazení **Karty** (i při hledání), na
Přehledu, u příloh na detailu dokladu a u příchozích položek. Miniatura vznikne ve frontě hned po zpracování textu
přílohy (běžící `queue:work` je nutný; od 0.28 ve frontě příloh, tedy worker příloh — [Fronta a
plánovač](#fronta-a-plánovač)).

- **PDF** se vykreslí nástrojem `pdftoppm` (balíček poppler-utils, stejný jako pro OCR), **obrázky PNG a JPEG**
  nástrojem `convert` z ImageMagick. Oba běží s limitem času a paměti (paměť hlídá `prlimit` z balíčku util-linux).
  Text a Office soubory miniaturu nemají; ukáže se ikona typu souboru. Když nástroj chybí nebo vykreslení selže,
  ukáže se také jen ikona — nikdy rozbitý obrázek; nepovedený nový pokus ponechá dřívější miniaturu.
- **Priorita a vlákna** (od 0.28, pevně v kódu): `pdftoppm` i `convert` běží s nižší prioritou (`nice 10` vůči
  workeru) a `convert` (PNG a JPEG) s jedním vláknem OpenMP, stejně jako OCR ([Extrakce textu a
  OCR](#extrakce-textu-a-ocr)). Náhled PDF dělá `pdftoppm`, který OpenMP nepoužívá. Platí i pro
  `contexico:thumbnails`.
- **Když chybí nástroj:** Stav systému ukáže upozornění (ne chybu). Chybí-li `pdftoppm`, nainstalujte poppler-utils,
  chybí-li `convert`, nainstalujte imagemagick; pak miniatury doplňte příkazem `contexico:thumbnails --missing`
  (níže). Bez `prlimit` se náhledy tvoří bez omezení paměti — nainstalujte util-linux.
- Miniatury jsou na soukromém disku `storage/app/thumbnails` (mimo webový kořen) a server je vydá jen tomu, kdo
  smí doklad vidět; cizí doklad odpoví stejně jako neexistující. Velikost je asi 480 × 680 px (PNG), aby byla ostrá i na displejích s vysokým
  rozlišením.
- Odstraněním přílohy se smaže i její miniatura.
- Pro přílohy nahrané **před verzí 0.17** (nebo po doinstalování nástroje či ztrátě disku miniatur) miniatury
  dogenerujte jednou ručně; příkaz je bezpečné spustit opakovaně, vytvoří jen chybějící:

  ```bash
  php artisan contexico:thumbnails --missing          # chybějící miniatury
  php artisan contexico:thumbnails --limit=3          # zkouška na třech souborech
  php artisan contexico:thumbnails --all              # vše znovu (např. po změně nástroje)
  ```

- Od 0.29 hlásí ztracené obrázky náhledů [Kontrola archivu](#kontrola-archivu). Chybějící náhledy zařadí do fronty
  příloh i tlačítko **Doplnit chybějící náhledy** ve Stavu systému (nejvýš 500 na kliknutí, jen když ve frontě příloh
  nic nečeká). Pro tisíce souborů použijte příkaz `contexico:thumbnails --missing` výše, ten nemá strop.

- Vypnutí: `THUMBNAILS_ENABLED=false` v `.env` (pak se nic nevykresluje ani nevydává, všude jsou ikony). Cesta
  k ImageMagick: `CONVERT_BIN`, časový limit jednoho vykreslení: `THUMBNAILS_TIMEOUT_SECONDS` (výchozí 30 s),
  limit paměti: `THUMBNAILS_MEMORY_MB` (výchozí 512 MB).
  Disk miniatur patří do zálohy příloh, lze ho ale kdykoli znovu vytvořit příkazem výše.

### Adresář příchozích (import)

Od 0.30 přicházejí soubory do Příchozích i z e-mailových schránek. Ty se nastavují jen v Administraci, bez `.env`
a bez sledovaného adresáře — viz [Import z e-mailu](#import-z-e-mailu). Příchozí fungují i bez adresáře; stránka
Administrace → Import pak u části Sledovaný adresář ukáže „Import z adresáře je vypnutý“.

Konfigurace adresáře v `.env` (bez výslovného zapnutí se nic neskenuje):

| Proměnná | Výchozí | Význam |
|---|---|---|
| `INBOX_ENABLED` | `false` | zapnutí importu z adresáře |
| `INBOX_PATH` | prázdné | absolutní cesta ke sledovanému adresáři (prázdné = vypnuto) |
| `INBOX_PROCESSED_PATH` | `<INBOX_PATH>/_zpracovano` | archiv převzatých souborů |
| `INBOX_REJECTED_PATH` | `<INBOX_PATH>/_odmitnuto` | archiv souborů, které nešly převzít |
| `INBOX_ARCHIVE_DEPTH` | `month` | `month` = `RRRR/MM`, `day` = `RRRR/MM/DD` |
| `INBOX_SETTLE_SECONDS` | `30` | soubor se bere, až je jeho `mtime` starší (dokopírování) |
| `INBOX_BATCH_SIZE` | `100` | nejvýše souborů za jeden běh (nejstarší první) |
| `INBOX_ADMIN_PER_MINUTE` | `30` | limit požadavků administrace importu |

Typy a maximální velikost souborů jsou stejné jako u příloh (`DOCUMENTS_*`). Povolené typy příloh i importu určuje
`DOCUMENTS_ALLOWED_TYPES` (přípony oddělené čárkou); výchozí je `pdf,docx,xlsx,pptx,odt,ods,odp,png,jpg,txt`
(od 0.27, dřív `pdf,docx,xlsx,png,jpg,txt`). Seznam výchozí sadu jen **zužuje**: přípona mimo ni (např. `doc`) se
nepovolí ani zápisem do `.env`; `jpg` platí i pro `.jpeg`. Formulář a detail dokladu ukazují u příloh „Povolené
typy: …“. Archivy se zakládají automaticky, pokud existuje jejich nadřazený adresář. Konfigurace se kontroluje při
každém běhu; chyba (relativní nebo neexistující cesta, adresář bez práv, shodné cesty) běh zastaví a je vidět
v Administrace → Import, aplikaci neshodí.

- **Práva:** uživatel webového serveru i plánovače (např. `www-data`) musí adresář i archivy **číst i zapisovat**.
- **Plánovač:** sken `contexico:inbox-scan` běží každou minutu, bez překryvu a na pozadí; ručně
  `php artisan contexico:inbox-scan [--limit=N]` nebo tlačítko „Skenovat nyní“ (zařadí sken do fronty, webový
  server tím neblokuje). V jednom okamžiku běží nejvýš jeden sken (zámek v cache).
- **Co se bere:** jen běžné soubory přímo v kořeni adresáře; podadresáře (i archivy), symbolické odkazy, skryté
  soubory, `~$*`, `*.tmp`, `*.part`, `*.crdownload`, `Thumbs.db`, `desktop.ini`, `.DS_Store` se ignorují. Soubor,
  jehož velikost se během běhu mění, počká na další běh.
- **Archiv:** `_zpracovano/RRRR/MM/RRRRMMDDThhmmss_<8 znaků>_<původní název>`, datum a čas převzetí vždy v UTC
  (aplikace počítá čas v UTC a nastavit to nejde), nikdy podle `mtime`. Nic se nepřepisuje; soubory z archivu se
  nemažou.
- **Síťové disky (NAS/SMB):** `rename` mezi různými sdílenými složkami nefunguje atomicky, proto se při jiném
  souborovém systému soubor zkopíruje pod dočasným názvem, ověří velikostí a SHA-256 a zdroj se smaže až potom
  (administrace ukáže upozornění). Pokud se soubory kopírují pomalu, zvyšte `INBOX_SETTLE_SECONDS`.
- **Při selhání:** chyby jsou v Administrace → Import. `unsupported_type`, `protected_or_legacy` (od 0.27: `.docx`,
  `.xlsx` nebo `.pptx` chráněný heslem, nebo přejmenovaný starý soubor Office `.doc`, `.xls`, `.ppt` — viz
  [Text dokumentů Office](#text-dokumentů-office)), `too_large`, `empty_file` = soubor je v `_odmitnuto/RRRR/MM/`
  k ručnímu zásahu (neopakuje se). **Odmítnutý soubor znovu převzít** (např. typ, který se mezitím povolil — od 0.27
  PPTX, ODT, ODS, ODP a soubory Office, které se poznají až nahlédnutím do balíku): soubor z `_odmitnuto/RRRR/MM/`
  **přesuňte** zpět do sledovaného adresáře a **přejmenujte na původní název** (bez úvodního
  `RRRRMMDDThhmmss_<8 znaků>_`). Další sken ho převezme a použije tutéž položku, která v Importu stála jako
  odmítnutá. Pod archivním názvem vznikne nová položka s archivním názvem a odmítnutá zůstane v seznamu; kopie
  (s novým časem změny) založí novou položku také. Contexico odmítnuté soubory samo nevrací. `move_failed` = soubor
  zůstal v adresáři (zkontrolujte práva), po třech pokusech čeká na „Zopakovat“. `storage_failed` = soubor je
  v `_zpracovano/…`, „Zopakovat“ ho převezme z archivu. Položky přerušené pádem procesu (`importing` déle než
  10 minut) dokončí další sken podle toho, kde soubor skutečně je. Položky z e-mailu sken, obnova ani „Zopakovat“
  nikdy neberou; dokončuje je jen stahování jejich schránky.

Co se s položkami děje v aplikaci, popisuje [Příchozí položky](#příchozí-položky).

### Moduly na serveru

Moduly jsou samostatné služby mimo Contexico; zapínají se `MODULES_ENABLED=true` a `MODULES_PATH`, adresy webhooků
v privátních sítích a na localhost jsou zakázané, dokud správce vědomě nenastaví `MODULES_ALLOW_PRIVATE_NETWORK=true`.
Služby modulu (např. `serve` a `worker` AI modulu) **spouštějte jako služby systému** (vzory v
`modules/ai-suggest/deploy/`) — modul spuštěný ručně v terminálu restart serveru nepřežije a návrhy pak tiše
nepřicházejí. Modul reportů se spouští přes [Služby při startu](#služby-při-startu) ([Služby modulu
reportů](#služby-modulu-reportů)). Práce s moduly v aplikaci: [Moduly](#moduly).

## Zálohy a obnova

Contexico samo automaticky nezálohuje; zálohu zajišťuje správce (cron, nástroj zálohování serveru).

### Co zálohovat

| Co | Kde | Proč |
|---|---|---|
| **Databáze** | MariaDB, databáze z `DB_DATABASE` | doklady, metadata, uživatelé, role, skupiny, workflow, audit, pravidla, moduly, osobní filtry uživatelů, od 0.30 e-mailové schránky a evidence převzatých zpráv, od 0.33 přihlášení schránek Microsoft 365 |
| **Přílohy dokladů** | `DOCUMENTS_STORAGE_ROOT` (výchozí `storage/app/documents`) | soubory příloh; v databázi je jen odkaz a SHA-256. Pro přílohy z e-mailu je to **jediná kopie** |
| **Miniatury** | `THUMBNAILS_STORAGE_ROOT` (výchozí `storage/app/thumbnails`) | obrázky náhledů; bez nich ukáže [Kontrola archivu](#kontrola-archivu) po obnově u každé přílohy s náhledem „Chybí obrázek náhledu“ a náhledy se musí vytvořit znovu |
| **Archiv příchozích** | `INBOX_PROCESSED_PATH` (výchozí `<INBOX_PATH>/_zpracovano`), případně `INBOX_REJECTED_PATH` | originály převzatých souborů ze sledovaného adresáře; jen při importu z adresáře, přílohy z e-mailu v něm nejsou |
| **`.env`** a v něm **`APP_KEY`** | kořen aplikace | klíč k šifrovaným údajům v databázi (podpisová tajemství modulů, nastavení modulů včetně API klíčů poskytovatelů, od 0.30 hesla e-mailových schránek, od 0.33 přihlášení schránek Microsoft 365, relace); bez něj je po obnově nelze přečíst |

Databázi a přílohy zálohujte **ve stejném okamžiku** (nejprve databázi, hned potom soubory), aby k sobě patřily.
Kód aplikace se obnoví z repozitáře ve stejné verzi. Karanténa osiřelých souborů (`_quarantine/`, od 0.29) leží
uvnitř úložiště příloh, takže je v záloze příloh, dokud ji správce nesmaže ([Karanténa osiřelých
souborů](#karanténa-osiřelých-souborů)).

**Přílohy z e-mailu** (od 0.30, [Import z e-mailu](#import-z-e-mailu)) nemají archiv originálů jako soubory
z adresáře: platná kopie je jen v úložišti příloh. Zpráva sice zůstane ve schránce, ale tam ji může kdokoli přesunout
nebo smazat, a schránka zálohou Contexica není. Pracovní adresář stahování `storage/app/tmp/mail` do záloh nepatří:
přílohy v něm leží jen během stahování a pozůstatky starší než hodina smaže začátek každého běhu.

### API klíče modulů v záloze

- **Databáze obsahuje nastavení modulů včetně API klíčů poskytovatelů** (Anthropic, OpenAI …) a podpisová tajemství
  modulů, **šifrovaná klíčem `APP_KEY`** z `.env`.
- Záloha, která obsahuje databázi **i** `.env` (například úplný archiv projektu nebo obojí na jednom místě), tedy
  obsahuje **vše potřebné k přečtení těchto klíčů** — chraňte ji stejně jako samotné klíče. Šifrování v databázi
  chrání jen zálohu databáze bez `.env`.
- Zálohy se kvůli tomu nemění (stejně jako ve WordPressu nejsou klíče v zálohách šifrované zvlášť).
- **Při ztrátě nebo úniku zálohy** (nebo `.env`) zrušte API klíče u poskytovatelů a vydejte nové a vložte je
  v Administraci → Moduly → Nastavení; postup viz [Únik klíče nebo tokenu](#únik-klíče-nebo-tokenu).
- **Totéž platí pro hesla e-mailových schránek** (od 0.30): databáze je obsahuje šifrovaná `APP_KEY`. Při úniku
  zálohy s `.env` změňte heslo nebo heslo aplikace u poskytovatele pošty a nové zadejte u schránky v Administrace →
  Import.
- **A pro přihlášení schránek Microsoft 365** (od 0.33): databáze obsahuje obnovovací token šifrovaný `APP_KEY`, jako
  heslo. Kdo má zálohu i s `.env`, může číst poštu schránky jménem přihlášeného účtu, dokud přihlášení u Microsoftu
  platí. Při úniku takové zálohy zrušte přihlášení u Microsoftu: změňte heslo přihlášeného účtu (Microsoft pak
  přihlášení odmítne, ověřeno), nebo odeberte souhlas či registraci aplikace v Microsoft Entra ([Smazání schránky
  a odebrání přístupu u Microsoftu](#smazání-schránky-a-odebrání-přístupu-u-microsoftu)). Potom schránku v Contexicu
  připojte znovu.

### Jak zálohovat

```bash
mariadb-dump --single-transaction --routines --triggers contexico | gzip > contexico-db-$(date +%F).sql.gz
tar czf contexico-files-$(date +%F).tar.gz -C /var/www/contexico storage/app/documents storage/app/thumbnails
tar czf contexico-inbox-$(date +%F).tar.gz -C /cesta/k/prichozim _zpracovano
cp /var/www/contexico/.env contexico-env-$(date +%F)    # uložte mimo běžné zálohy, obsahuje tajemství
sha256sum contexico-*-$(date +%F)* > SHA256SUMS
```

`--single-transaction` zálohuje bez zastavení aplikace. Vývojářský skript `scripts/backup.sh` zálohuje celý
pracovní adresář a databázi najednou (pro vývojovou instanci).

### Ověření zálohy

- `sha256sum -c SHA256SUMS` — archivy nejsou poškozené,
- `gzip -t` / `tar tzf` — archivy jdou rozbalit,
- **zkušební obnova** do prázdné databáze a jiného adresáře (níže) aspoň jednou za čas; teprve obnovená záloha je
  ověřená záloha.

### Obnova ze zálohy

1. Nainstalujte kód ve **stejné verzi**, jaká byla zálohovaná ([Postup instalace](#postup-instalace), kroky 1–2), a
   vraťte `.env` ze zálohy (s původním `APP_KEY`).
2. Obnovte databázi:

   ```bash
   zcat contexico-db-RRRR-MM-DD.sql.gz | mariadb contexico
   ```

3. Obnovte přílohy, miniatury a archiv příchozích na původní cesty a nastavte práva ([Oprávnění
   adresářů](#oprávnění-adresářů)). Obnovujete-li jako root, vraťte vlastníka uživateli webového serveru a fronty:
   adresáře úložiště musí mít pro něj právo čtení a vstupu (r+x), jinak aplikace soubory nevidí.
4. `php artisan migrate --force` (pokud obnovujete do novější verze), `php artisan config:cache`, spusťte frontu a
   plánovač a ověřte `php artisan contexico:doctor`.
   Zálohu z verze před 0.32.3 obnovujte na serveru se stejným časovým pásmem, jaké měl zálohovaný server (systémové
   pásmo, případně `default-time-zone` MariaDB): její časy převede až migrace podle pásma serveru, jinak se posunou
   o rozdíl pásem ([Aktualizace na 0.32.3](#aktualizace-na-0323)).
5. **Úplná kontrola archivu** (od 0.29): pod uživatelem aplikace spusťte
   `sudo -u www-data php artisan contexico:archive-check --full`. Ověří, že ke každé příloze je soubor se správnou
   velikostí a obsahem. Má skončit bez chyb (kód 0). Co dělat s nálezy, popisuje [Co dělat, když kontrola něco
   najde](#co-dělat-když-kontrola-něco-najde). Když záloha neobsahovala miniatury, vytvořte je znovu
   `php artisan contexico:thumbnails --missing`.
6. Otevřete několik dokladů a stáhněte jejich přílohy.

Bez `APP_KEY` ze zálohy: doklady, uživatelé i přílohy fungují, ale aktivní moduly je nutné znovu aktivovat (nové
tajemství a token) a všichni uživatelé se znovu přihlásí. Hesla e-mailových schránek (od 0.30) je nutné zadat znovu
(Upravit u schránky v Administrace → Import): do té doby schránka nic nestahuje, řádek schránky ukazuje „Uložené heslo
nejde přečíst (změnil se klíč APP_KEY). Zadejte heslo znovu.“ a Stav systému varuje. Ostatní schránky stahují dál.
Schránky Microsoft 365 (od 0.33) mají stav **Je potřeba znovu připojit** s nápovědou „Contexico uložené přihlášení
nedokáže přečíst (změnil se klíč APP_KEY). Připojte schránku znovu.“ — stačí v řádku schránky Připojit znovu.

Záloha obsahuje přihlášení schránky Microsoft 365 z doby zálohy. Když ho Microsoft mezitím zrušil (např. změna hesla
přihlášeného účtu), schránka po obnově ukáže Je potřeba znovu připojit.

## Kontrola archivu

Od verze 0.29 Contexico samo kontroluje archiv dokladů. Správce se na jednom místě dozví, jestli archiv sedí: ke
každé příloze existuje soubor se stejnou velikostí a obsahem jako při nahrání, v úložišti nic nepřebývá a náhledy ani
text pro hledání nechybí. Kontrola běží každou noc a hodí se i po obnově ze zálohy.

Kontrola jen čte a hlásí. Nic nemaže a soubory příloh neopravuje. Z obrazovky jde opravit jen odvozená data (náhledy
a text pro hledání). Osiřelé soubory umí přesunout do karantény jen příkaz v terminálu.

### Co kontrola ověřuje

- **Soubory příloh a položek Příchozích:** soubor existuje a má velikost uloženou v databázi. Platí i pro odebrané
  přílohy a zahozené položky, protože jejich soubor zůstává archivovaný. Obsah (SHA-256 proti hodnotě z nahrání) se
  ověřuje po částech, vždy nejdřív nejdéle neověřené soubory ([Noční kontrola archivu](#noční-kontrola-archivu)).
  Soubor, který zatříděná položka sdílí s přílohou, se ověří jednou, u přílohy.
- **Osiřelé soubory:** soubory v úložišti příloh, na které neodkazuje žádná příloha (ani odebraná) ani položka
  Příchozích (v žádném stavu). Hlásí se jen soubory starší než hodina, protože soubor se zapisuje dřív než záznam
  v databázi. Rozhraní ukáže jen jejich počet a velikost.
- **Náhledy** (jen při zapnutých náhledech, typy PDF, PNG a JPEG): ztracený obrázek náhledu (záznam je, obrázek
  chybí), příloha bez náhledu a obrázky náhledů, ke kterým nic nepatří.
- **Originály v archivu příchozích** (`_zpracovano`): jen existence a velikost, bez SHA-256. Jen u položek, jejichž
  originál se opravdu přesunul (stav Nová, Zatříděná nebo Zahozená). Odmítnuté položky a `_odmitnuto` se
  nekontrolují. Při vypnutém importu z adresáře se tato část přeskočí („Import z adresáře není zapnutý, originály se
  nekontrolovaly.“). Položky z e-mailu (od 0.30) originál v archivu nemají; kontroluje se jen jejich soubor v úložišti
  příloh.
- **Text pro hledání:** počet uvízlých a nezpracovaných textů ([Uvízlé texty a chybějící soubory v
  Indexaci](#uvízlé-texty-a-chybějící-soubory-v-indexaci)).

Kontrola nekontroluje samotné zálohy ani obsah originálů příchozích a obrázků náhledů. Upozornění e-mailem neposílá.
Klíč úložiště ani cestu k souboru nikdy neukáže v rozhraní, v API, v auditu ani v logu; klíče osiřelých souborů
vypíše jen příkaz v terminálu.

### Závažnost nálezů a řádek Archiv

| Nález | Závažnost | Co znamená |
|---|---|---|
| Soubor chybí | chyba | soubor přílohy nebo položky v úložišti není |
| Jiná velikost souboru | chyba | velikost se liší od uložené, např. zkrácený soubor |
| Jiný obsah souboru | chyba | SHA-256 se liší od hodnoty z nahrání |
| Soubor nejde přečíst | chyba | soubor existuje, ale proces aplikace ho nepřečte (práva) |
| Úložiště příloh nedostupné | chyba | kořen úložiště chybí, nejde číst, nebo je prázdný, ačkoli databáze soubory má (odpojený disk); nebo nejde vypsat jeden podadresář. Je to jeden souhrnný nález místo tisíců „Soubor chybí“ |
| Osiřelé soubory | varování | soubory bez odkazu starší než hodina |
| Chybí obrázek náhledu | varování | příloha má náhled, ale jeho obrázek zmizel |
| Originál v archivu příchozích chybí nebo nesedí | varování, u zatříděné položky informace | originál v `_zpracovano` chybí nebo má jinou velikost; platná kopie je v úložišti příloh |
| Archiv příchozích nedostupný | varování | adresář `_zpracovano` chybí nebo nejde číst; jeden souhrnný nález |
| Uvízlý text pro hledání, Nezpracovaný text pro hledání | varování | viz [Indexace](#uvízlé-texty-a-chybějící-soubory-v-indexaci) |
| Příloha bez náhledu | informace | náhled nevznikl nebo ho nejde vytvořit |
| Osiřelé obrázky náhledů | informace | obrázky náhledů, ke kterým nic nepatří |

Kontrola systému (Stav systému i `php artisan contexico:doctor`) má od 0.29 poslední řádek **Archiv** podle poslední
dokončené kontroly:

- **chyba**, když kontrola našla chybu; `contexico:doctor` pak skončí kódem 1 jako u jiných chyb;
- **varování**, když našla jen varování, nebo když poslední kontrola nedoběhla („Poslední kontrola archivu
  nedoběhla.“);
- jinak **v pořádku** („Poslední kontrola … bez chyb a varování.“). Informace stav nemění.

Dokud kontrola neběžela, je řádek v pořádku s textem „Kontrola archivu ještě neběžela.“ Nová instalace je tedy
v pořádku a `contexico:install` kvůli řádku Archiv nikdy nezastaví.

Contexico si pamatuje posledních 30 kontrol, starší smaže na konci každé kontroly. Z jedné kontroly uloží nejvýš
1 000 nálezů. Chyby mají přednost: když je seznam plný, nahradí nová chyba nejstarší varování. Počty jsou vždy úplné
a Stav systému pak napíše „Uloženo 1 000 nálezů z N.“

### Noční kontrola archivu

- **Kdy:** výchozí je **zapnutá** každou noc ve **03:30 v časovém pásmu serveru**. Pásmo se zjistí z operačního
  systému (`/etc/timezone`, jinak odkaz `/etc/localtime`), jinak platí UTC. Čas se všude ukazuje s pásmem, např.
  „03:30 (Europe/Prague)“. V západní a střední Evropě i v USA se při přechodu letního času posouvají hodiny
  nejpozději ve 03:00, takže 03:30 tam nastane každý den právě jednou. Ve východní Evropě (např. Europe/Helsinki,
  Europe/Athens, Europe/Kyiv) se posouvají mezi 03:00 a 04:00. Obecně platí: když zvolený čas v den jarního přechodu
  neexistuje, kontrola začne o hodinu později (např. v Helsinkách ve 04:30). Když nastane dvakrát (podzimní
  přechod), kontrola začne jen jednou, až po posunu hodin zpět. Nikdy se tedy nespustí dvakrát ani nevynechá.
- **Co potřebuje:** běžící plánovač a worker příloh ([Fronta a plánovač](#fronta-a-plánovač)). Když worker příloh
  neběží, kontrola čeká ve frontě („čeká ve frontě příloh“) a po 10 minutách Stav systému varuje „Fronta příloh
  stojí“.
- **Co dělá:** celou lehkou kontrolu (soubory, osiřelé, náhledy, originály, text) a ověření obsahu nejdéle
  neověřených souborů. **Automaticky** ověří za noc 1/30 velikosti archivu, nejméně 2 GB (nahoru na celé GB), takže
  projde celý archiv zhruba jednou za měsíc. Soubor s chybou se ověří hned další noc znovu, jako první.
- **Jak běží:** krátkými dávkami asi po 60 s ve frontě příloh. Ve frontě čeká vždy nejvýš jedna dávka. Nová příloha
  tak čeká nejvýš na jednu dávku; text a náhled jedné přílohy dohromady nejvýš na dvě (asi 2 minuty).
- **Když server ve zvolený čas neběžel**, nebo právě běžela jiná kontrola, začne noční kontrola později, ale jen do
  3 hodin po zvoleném čase, i přes půlnoc (např. 23:00 → nejpozději 02:00). Za noc proběhne nejvýš jeden pokus. Když
  noční kontrola selže, další přijde příští noc a řádek Archiv ukáže varování.
- **Rychlost:** ověření obsahu zatěžuje procesor (SHA-256 v PHP). Orientačně na malém serveru se 4 vlákny asi
  75 MB/s: 2 GB za necelou půlminutu, 1 TB asi za 4 hodiny.

**Nastavení:** Administrace → Nastavení → **Noční kontrola archivu** (pod Službami při startu):

- **Spouštět noční kontrolu** — vypnutá kontrola se v noci nespouští; ručně ji spustit jde dál.
- **Čas spuštění** — HH:MM v časovém pásmu serveru, které panel ukazuje.
- **Ověřit obsahu za noc** — **Automaticky (podle archivu: N GB)**, nebo **Pevně** 1–1000 GB za noc.

Volba se uloží hned po změně a každá změna je v auditu (předchozí a nová hodnota). Hodnoty jsou v tabulce `settings`
(`archive_check.enabled`, `archive_check.time`, `archive_check.limit_gb`; bez řádku platí výchozí hodnota). V `.env`
se nic nenastavuje.

### Kontrola archivu ve Stavu systému

Administrace → **Stav systému** má za sekcí Fronty oddíl **Kontrola archivu**. Vidí ho jen správce.

- **Poslední kontrola:** čas, druh (běžná nebo úplná), kdo ji spustil (noční, spuštěná správcem, z terminálu), doba
  a kolik souborů ověřila obsahem.
- **Probíhá kontrola:** průběh běžící kontroly; stránka ho během běhu sama obnovuje.
- **Příští noční kontrola:** čas s pásmem serveru, nebo „Noční kontrola je vypnutá.“, a odkaz **Nastavení noční
  kontroly**.
- **Souhrn po řádcích:** Soubory příloh, Náhledy, Osiřelé soubory (jen počet a velikost, nikdy seznam), Originály
  v archivu příchozích a Text pro hledání (aktuální počet uvízlých a nezpracovaných s odkazem na Indexaci). Když se
  část nekontrolovala, řádek to napíše (např. „Náhledy jsou vypnuté, nekontrolovaly se.“).
- **Nálezy (chyby a varování):** druh, závažnost, příloha nebo položka s odkazem na doklad nebo položku Příchozích
  a velikost uložená a skutečná. Po 50 na stránku. Informace jsou jen v počtech.
- **Spustit úplnou kontrolu:** po potvrzení zařadí do fronty příloh kontrolu, která ověří obsah všech souborů.
  Nové přílohy se mezi jejími dávkami zpracovávají dál. Když už kontrola běží, stránka napíše „Kontrola archivu už
  běží. Počkejte, až doběhne.“
- **Doplnit chybějící náhledy:** po potvrzení zařadí do fronty příloh náhledy aktivních příloh a nezatříděných
  položek typu PDF, PNG a JPEG, které náhled nemají nebo jim chybí jeho obrázek. Nejvýš 500 na kliknutí („Zařazeno
  náhledů N, zbývá M.“). Když ve frontě příloh čekají úlohy, nic nezařadí a požádá o počkání; další kliknutí tak
  vezme dalších 500 a nové přílohy nečekají za tisíci náhledy. Při vypnutých náhledech to oznámí.

Během běžící kontroly jsou obě tlačítka nedostupná. Spuštění kontroly i zařazení náhledů je v auditu (jen druh
a počet). Stejné údaje vrací správci `GET /api/admin/archive-check`; ve Stavu systému se oddíl nenačítá přes
`/api/admin/system-status`, ten nese jen souhrn v klíči `archive`.

### Uvízlé texty a chybějící soubory v Indexaci

Administrace → **Indexace** má od 0.29 blok **Uvízlé a nezpracované** s počty „přílohy N, položky Příchozích M“:

- **Uvízlý** text se zpracovává déle než hodinu, nebo déle než hodinu čeká ve frontě, ve které nic jiného nečeká.
  Čekající dávka kontroly archivu se nepočítá. Při velké dávce čekají přílohy legitimně, proto se tehdy nehlásí.
- **Nezpracovaná** je aktivní příloha nebo nová položka Příchozích typu s textem, která nemá žádný záznam textu.
- Nikdy se nehlásí zpracované, neúspěšné (mají svůj seznam), přeskočené ani odebrané přílohy.

Tlačítko **Znovu zařadit uvízlé a nezpracované přílohy** (s potvrzením) je vrátí do fronty příloh. Bere nejvýš 500
na kliknutí; zbytek ukáže jako „Zbývá N; až fronta příloh doběhne, klikněte znovu.“ V terminálu totéž bez stropu:
`php artisan contexico:index-files --stuck` (nejde kombinovat s jinými volbami příkazu). Opakované spuštění nic
nezdvojí.

- Položka Příchozích dostane po novém textu běžný návrh zatřídění jako po importu. S modulem návrhů (např. AI modul)
  se zeptá i modulu ([Kam jdou data](#kam-jdou-data)). Nikomu se nepřiřadí.
- Oprava zruší pojistku proti dvojímu zpracování jen u příloh, které právě zařazuje. Po ručním zásahu do fronty
  (`queue:clear`, smazání řádku tabulky `jobs`) ta pojistka až 24 hodin tiše zahazovala každé nové zařazení téže
  přílohy. Zámky nikdy nemažte hromadně: `php artisan cache:clear --locks` smaže i pojistky plánovače.

**Soubor v úložišti chybí:** text přílohy nebo položky Příchozích, jejíž soubor chybí, skončí hned při prvním pokusu
chybou „soubor v úložišti chybí“ (`file_missing`; dřív po třech pokusech „neočekávaná chyba“). V seznamu
neúspěšných je u ní odkaz **Kontrola archivu**. „Zopakovat neúspěšné“ a `php artisan contexico:index-files` takové
přílohy přeskočí, dokud soubor chybí. Když nic jiného k opakování nezbývá, je tlačítko neaktivní a nápověda řekne
proč. Po obnově souboru ze zálohy je zařadí `php artisan contexico:index-files --missing`; příkaz vypíše, kolik
příloh bez souboru ještě přeskočil. Jednu přílohu zpracuje i tlačítko **Znovu zpracovat** v detailu dokladu.

### Kontrola z terminálu

Příkaz `contexico:archive-check` používá stejnou kontrolu jako noční běh a výsledek uloží stejně (ve Stavu systému
„z terminálu“). Běží přímo v terminálu, ne ve frontě. Spouštějte ho pod uživatelem webového serveru a fronty (zde
`www-data`): root přečte i soubory, které aplikace nepřečte, a chybu práv by kontrola neukázala.

```bash
sudo -u www-data php artisan contexico:archive-check                  # lehká kontrola + obsah do nočního množství
sudo -u www-data php artisan contexico:archive-check --full           # ověří obsah všech souborů
sudo -u www-data php artisan contexico:archive-check --limit=0        # bez ověřování obsahu (rychlá)
sudo -u www-data php artisan contexico:archive-check --limit=0 --list-orphans   # vypíše i osiřelé soubory
```

| Volba | Co dělá |
|---|---|
| bez voleb | lehká kontrola a ověření obsahu nejdéle neověřených souborů do nočního množství z Nastavení |
| `--full` | ověří obsah všech souborů |
| `--limit=N` | ověří obsah nejvýš N GB; `0` = bez ověřování obsahu; nejde spolu s `--full` |
| `--list-orphans` | navíc vypíše osiřelé soubory: klíč, velikost a stáří v hodinách; jen do terminálu |
| `--quarantine` | místo kontroly přesune osiřelé soubory do karantény ([níže](#karanténa-osiřelých-souborů)); nejde spolu s `--full`, `--limit` ani `--list-orphans` |
| `--max=N` | jen s `--quarantine`: přesune nejvýš N souborů (výchozí 1 000) |
| `--background` | jen pro noční plán: zařadí lehkou kontrolu do fronty příloh a hned skončí |

Kódy ukončení:

- **0** — kontrola doběhla bez chyby (varování a informace kód nemění), nebo karanténa proběhla;
- **1** — kontrola našla chybu nebo selhala, volby nejdou spolu, nebo je úložiště při karanténě nedostupné;
- **2** — jiná kontrola už běží („Kontrola archivu už běží (č. N). Počkejte, až doběhne.“).

Na konci vypíše počty podle druhu a závažnosti a řádek „Chyby: N, varování: M.“ Úplná kontrola velkého archivu
trvá hodiny ([Rychlost](#noční-kontrola-archivu)). Spusťte ji v `screen` nebo `tmux`, nebo tlačítkem ve Stavu
systému. Přerušení (Ctrl+C) kontrolu ukončí jako nedoběhlou.

### Karanténa osiřelých souborů

`php artisan contexico:archive-check --quarantine` přesune osiřelé soubory starší než hodina do
`_quarantine/RRRR-MM-DD/<klíč>` uvnitř úložiště příloh. Datum je vždy v UTC, ne v pásmu serveru, a může se o den
lišit od místního data. Například v Praze má karanténa spuštěná v 00:30 v názvu ještě včerejší datum. Pro vrácení
a smazání použijte adresář, který vypsal příkaz.

- Přesun na stejném disku je přejmenování, data se nekopírují. Nic se nemaže a databáze se nemění.
- Nejvýš **1 000 souborů** na jedno spuštění, jiný počet jen volbou `--max=N`. Výstup řekne, kolik přesunul, kolik
  přeskočil a kolik osiřelých souborů ještě zbývá. Do logu jdou jen počty.
- Těsně před každým přesunem znovu ověří, že na soubor nic neodkazuje (ani odebraná příloha, ani položka Příchozích
  v jakémkoli stavu) a že je starší než hodina. Jinak ho nechá na místě.
- Kontrola karanténu nevypisuje a aplikace ji nikdy nemaže. Smaže ji jen správce. Do té doby je v každé záloze příloh.
- Obrázky náhledů do karantény nejdou (osiřelé obrázky jsou jen informace). Z webu karanténu spustit nejde.

**Postup:**

1. **Záloha** databáze a příloh ([Jak zálohovat](#jak-zálohovat)).
2. **Co je osiřelé:** `sudo -u www-data php artisan contexico:archive-check --limit=0 --list-orphans`. Pozor po
   obnově starší databáze k novějším souborům: osiřelé jsou pak i soubory příloh nahraných po záloze databáze. Ty
   patří k dokladům, které databáze nezná; než je přesunete, rozhodněte, co s nimi.
3. **Zkouška na třech souborech:** `sudo -u www-data php artisan contexico:archive-check --quarantine --max=3`.
   Soubory jsou v `_quarantine/RRRR-MM-DD/`, několik dokladů jde stáhnout a kontrola `--limit=0` ukáže o 3 osiřelé
   soubory méně.
4. **Zbytek:** `--quarantine` (po 1 000), nebo jednou s `--max=N` nad počtem osiřelých souborů.
5. **Kontrola:** `contexico:archive-check --limit=0` bez osiřelých souborů a bez chyb; otevřete několik dokladů.
6. **Smazání:** až jste si jistí (např. po týdnu bez potíží), smažte karanténu ručně, třeba
   `rm -r /var/www/contexico/storage/app/documents/_quarantine/RRRR-MM-DD`. Zálohy pořízené dřív ji obsahují dál.

**Vrácení z karantény** je ruční přesun zpět. Soubor tím dostane původní klíč:

```bash
cd /var/www/contexico/storage/app/documents                       # kořen úložiště příloh (DOCUMENTS_STORAGE_ROOT)
sudo -u www-data mv -n _quarantine/RRRR-MM-DD/ab/<soubor> ab/     # jeden soubor zpět
sudo -u www-data cp -a -n _quarantine/RRRR-MM-DD/. .              # celý den zpět jako kopie
```

`-n` nikdy nepřepíše existující soubor. Po kopii celého dne a kontrole `--limit=0` smažte zkopírovaný den
z karantény.

### Co dělat, když kontrola něco najde

- **Soubor chybí** nebo **Úložiště příloh nedostupné:** soubor buď opravdu chybí, nebo ho proces aplikace nevidí.
  Postupujte v tomto pořadí:
  1. Je disk úložiště připojený (`findmnt`, `df -h`) a ukazuje `DOCUMENTS_STORAGE_ROOT` v `.env` na správné místo?
     Po změně `.env` spusťte `php artisan config:cache` a `php artisan queue:restart`.
  2. Patří kořen úložiště a jeho podadresáře uživateli, pod kterým běží web a fronta, a mají pro něj práva čtení
     a vstupu (r+x)? Typicky je po obnově zálohy jako root vlastníkem root:

     ```bash
     sudo chown -R www-data:www-data /var/www/contexico/storage/app/documents
     sudo find /var/www/contexico/storage/app/documents -type d -exec chmod u+rwx {} +
     sudo find /var/www/contexico/storage/app/documents -type f -exec chmod u+rw {} +
     ```

  3. Teprve potom obnovte chybějící soubory ze zálohy. Kopie bez přepsání existujících souborů a potom vlastník
     jako v bodě 2:

     ```bash
     mkdir /tmp/obnova && tar xzf contexico-files-RRRR-MM-DD.tar.gz -C /tmp/obnova
     sudo cp -a -n /tmp/obnova/storage/app/documents/. /var/www/contexico/storage/app/documents/
     ```

  4. Spusťte kontrolu znovu (`--full`, nebo Spustit úplnou kontrolu). Nález zmizí, když soubor sedí. Texty, které
     mezitím skončily chybou „soubor v úložišti chybí“, zařadí `php artisan contexico:index-files --missing`.
- **Jiná velikost souboru** nebo **Jiný obsah souboru:** soubor je poškozený (zkrácený zápis po pádu, vadný disk,
  ruční úprava). Aplikace ho neopraví. Obnovte ho ze zálohy z doby před poškozením. Klíč souboru najdete v databázi
  podle čísla dokladu z adresy detailu: `SELECT id, original_name, storage_key, size, sha256 FROM document_files WHERE
  document_id = <číslo>;`. Obnovený soubor musí mít stejný `sha256sum` jako sloupec `sha256`. Pak úplná kontrola.
- **Soubor nejde přečíst:** soubor existuje, ale proces aplikace ho nesmí číst. Opravte vlastníka a práva (bod 2).
- **Osiřelé soubory:** nejdřív `--list-orphans`, potom [karanténa](#karanténa-osiřelých-souborů). Časté příčiny:
  obnova zálohy se soubory novějšími než databáze, ruční kopie do úložiště, nahrání přerušené mezi zápisem souboru
  a záznamu, nebo testy (`composer quality`) spuštěné proti této instanci před 0.29.
- **Chybí obrázek náhledu:** tlačítko Doplnit chybějící náhledy, pro tisíce souborů `php artisan contexico:thumbnails
  --missing`. Typicky po obnově bez adresáře miniatur.
- **Originál v archivu příchozích chybí nebo nesedí** nebo **Archiv příchozích nedostupný:** platná kopie je
  v úložišti příloh a kontroluje se zvlášť. Zkontrolujte, že je `INBOX_PROCESSED_PATH` připojený a čitelný. Originál
  případně vraťte ze zálohy archivu příchozích. Nálezy nejde skrýt; varování zmizí, až originál sedí.
- **Uvízlý nebo nezpracovaný text:** Indexace → **Znovu zařadit uvízlé a nezpracované přílohy**
  ([výše](#uvízlé-texty-a-chybějící-soubory-v-indexaci)).
- **Poslední kontrola archivu nedoběhla:** kontrolu přerušil restart, pád nebo Ctrl+C, nebo selhala její dávka.
  Zkontrolujte sekci Fronty a log v `storage/logs`. Další kontrola přijde příští noc, nebo ji spusťte tlačítkem.

## Import z e-mailu

Od verze 0.30 Contexico samo přebírá přílohy z e-mailových schránek. Správce v **Administrace → Import**, sekce
**E-mailové schránky**, přidá schránku (například `faktury@example.test`). Přílohy nových zpráv ve sledované složce se
pak samy objeví v Příchozích i s odesílatelem a předmětem a [pravidla zatřídění](#pravidla-zatřídění-a-pro-hodnoty-polí)
je podle nich mohou zatřídit.

- Způsob přihlášení **Heslo** — heslo nebo heslo aplikace (Gmail, Seznam, vlastní poštovní server) — nebo od 0.33
  **Microsoft 365** — přihlášení u Microsoftu bez hesla v Contexicu a bez PowerShellu, i pro sdílenou schránku
  ([Microsoft 365 a Exchange Online](#microsoft-365-a-exchange-online)).
- **Ve schránce se nic nemaže a Contexico nic neodesílá.** Zprávy čte tak, že je neoznačí jako přečtené. Zprávu,
  ze které vznikla položka, jen přesune do složky, nebo ji označí jako přečtenou.
- Nepotřebuje sledovaný adresář ani proměnnou v `.env`. Schránky se zapínají jen v Administraci a instalace může mít
  jen e-mail.
- Stahuje plánovač každou minutu (příkaz `contexico:mail-fetch`), ne fronta. Bez běžícího plánovače se nic nestáhne
  ([Fronta a plánovač](#fronta-a-plánovač)).

### Co se převezme a co ne

**Které zprávy:**

- Každá zpráva, kterou server doručil do sledované složky ode dne **přidání schránky − 7 dní**, přečtená
  i nepřečtená. Rozhoduje datum doručení na server, ne datum v hlavičce zprávy.
- Dolní mez je pevná. Úprava schránky ji nemění a s časem se neposouvá.
- Každá zpráva se převezme **jen jednou**. Contexico si každou zprávu zapíše do evidence, takže ji nezdvojí ani po
  pádu uprostřed stahování. Po výpadku serveru nebo po vypnutí schránky dožene vše, co mezitím přišlo, od pevné meze.
- Sledovat jde jednu složku na schránku (výchozí `INBOX`, Doručená pošta).

**Které části zprávy:**

- **Příloha** je část s názvem souboru (připojená příloha, nebo vložená část s názvem), nebo část označená jako
  příloha (attachment) i bez názvu. Část bez názvu dostane název `priloha-<n>` s příponou podle typu. Názvy
  s diakritikou se dekódují i v zápisech podle RFC 2047 a RFC 2231.
- **Tiše se vynechá**, bez položky:
  - text zprávy (část bez názvu souboru, která není označená jako příloha);
  - logo v podpisu, tedy vložený obrázek, na který odkazuje HTML téže zprávy přes `cid:`;
  - pozvánka do kalendáře (`text/calendar`, `application/ics`);
  - elektronický podpis (S/MIME `smime.p7s`, PGP);
  - vizitka (`text/vcard`, `text/x-vcard`).
- Zpráva bez použitelné přílohy **zůstane ve schránce beze změny**, i nepřečtená. Další běhy ji už nezkoumají a do
  limitu zpráv se nepočítá.
- **Přeposlaná zpráva jako příloha** (`message/rfc822`): převezmou se její přílohy, vnořené nejvýš desetkrát.
  - Odesílatel a předmět se berou ze zprávy, ve které příloha přímo leží. U faktury, kterou kolega přepošle jako
    přílohu, je tedy odesílatelem dodavatel (`invoices@acme.example`) a předmětem předmět jeho zprávy.
  - Detail položky navíc ukáže „Přeposlal: kolega@example.test“, tedy odesílatele doručené zprávy.
  - Zpráva přeposlaná v těle (běžné „Přeposlat“ v Outlooku a Gmailu) má za odesílatele kolegu. Adresy z textu těla
    Contexico nečte.
- **Archivy (ZIP) se nerozbalují.** ZIP dá chybovou položku „Nepovolený typ souboru“. Šifrovaná zpráva S/MIME také.
- Soubor `.eml` ve sledovaném adresáři ani nahrání `.eml` podporované nejsou. Text zprávy se neukládá jako PDF ani
  `.txt`.

**Chybové položky:**

- Nepřijatelná příloha (nepovolený nebo podvržený typ, příliš velká, prázdná, poškozená) dá **chybovou položku bez
  souboru** s názvem přílohy, odesílatelem a předmětem. Stejně jako odmítnutý soubor z adresáře je vidět ve filtru
  Chyba v Příchozích, v seznamu Neúspěšné položky v Administrace → Import a v auditu.
- Chybová položka z e-mailu **nemá Zopakovat ani Stáhnout** a zahodit ji nejde (Zahodit je jen u nových položek).
  Přílohu převezme znovu jen nové poslání nebo přeposlání zprávy.
- Obsah, který už přišel, se označí „Pravděpodobný duplikát“ jako u souborů z adresáře; nic se neblokuje.

### Zapnutí a Vyzkoušet připojení

1. **Administrace → Import → E-mailové schránky → Přidat schránku.** Vyplňte název, server, šifrování (port se doplní
   podle něj: SSL/TLS 993, STARTTLS 143), přihlašovací jméno (obvykle celá adresa) a heslo. Návody pro jednotlivé
   poskytovatele jsou níže. Tento postup platí pro způsob přihlášení Heslo; schránka Microsoft 365 se místo hesla
   připojuje přihlášením u Microsoftu ([Microsoft 365 a Exchange Online](#microsoft-365-a-exchange-online)).
2. **Vyzkoušet připojení** proběhne hned a trvá nejdéle asi 20 s (navázání spojení nejvýš 10 s). Funguje i pro
   neuloženou schránku.
   - Při úspěchu vypíše „Připojeno, složky: …“ (nejvýš 500 složek). Sledovanou složku pak vyberte ze seznamu.
   - Jinak vypíše srozumitelnou chybu ([Stav schránky a chyby](#stav-schránky-a-chyby)), nikdy text ze serveru.
   - Jeden správce zkouší vždy jen jednu schránku naráz.
   - Každá zkouška se zapíše do auditu: kdo, výsledek a druh adresy (veřejná, místní síť, tento počítač). Adresa
     ani jméno serveru v auditu nejsou.
3. **Uložit.** Nová schránka se uloží **vypnutá**. Heslo se uloží šifrovaně a pole pak ukazuje jen „Heslo je
   nastavené“.
4. **Zapnout.** Před zapnutím proběhne zkouška připojení. Když neprojde, schránka zůstane vypnutá a správce vidí proč.
   Plánovač tak nezačne každých 5 minut zkoušet špatné heslo. Velký poskytovatel by za to mohl účet zablokovat
   (neověřeno).

Další pravidla úprav:

- Úprava zapnuté schránky, která mění server, port, šifrování, přihlašovací jméno, heslo, sledovanou složku nebo volbu
  místní sítě, se před uložením znovu vyzkouší. Když zkouška neprojde, neuloží se nic.
- Při změně serveru, portu, šifrování nebo přihlašovacího jména je nutné **heslo zadat znovu**. Uložené heslo tak nikdy neodletí na jiný server.
- Uložení schránky (i Zapnout a Vypnout) a Vyzkoušet připojení počítá limit `USER_SECRETS_PER_MINUTE` (výchozí 10 za
  minutu na správce).

**Stáhnout nyní** (tlačítko u zapnuté schránky):

- Stahuje se **do minuty** při dalším běhu plánovače, ne hned v prohlížeči.
- Řádek ukáže „Stahuje se…“ a potom výsledek. Stránka se na něj ptá každých 5 s nejvýš 3 minuty.
- Když plánovač neběží, stránka to řekne.
- Stáhnout nyní dá také ještě jednu šanci akcím, které se vzdaly ([Co se stane se zprávou po
  zpracování](#co-se-stane-se-zprávou-po-zpracování)).

**V terminálu** (pod uživatelem webového serveru a plánovače, např. `sudo -u www-data`):

- `php artisan contexico:mail-fetch` stáhne zapnuté schránky, které jsou na řadě.
- `--mailbox=<číslo>` stáhne hned jen tuto zapnutou schránku.
- Kód 0 znamená, že běh proběhl, i když schránka skončila chybou (chyba je ve stavu schránky). Kód 2 znamená, že
  stahování už běží, nebo že schránka neexistuje, je smazaná, vypnutá či volba neplatná.
- Výstup a log obsahují jen počty a čísla schránek.

**Vypnutí a smazání:**

- **Vypnout:** nic se nestahuje. Heslo, evidence zpráv i položky zůstanou. Po zapnutí se dožene vše od pevné meze.
  - Položky, které se při výpadku nedočetly, zůstanou „Přebírá se“. Řádek schránky ukáže jejich počet a první běh
    po zapnutí je dokončí.
- **Smazat** (s potvrzením): schránka zmizí ze seznamu a heslo se hned smaže.
  - Položky v Příchozích zůstanou i s odesílatelem, předmětem a názvem schránky.
  - Rozpracované položky dostanou chybu „Zprávu už nešlo dočíst“, aby navždy nezůstaly „Přebírá se“.
  - Schránka přidaná znovu, i pod stejným názvem, je nová a má novou dolní mez. Zprávy, které ve sledované složce
    zůstaly (např. při akci Označit jako přečtenou), převezme znovu a označí je jako pravděpodobný duplikát.

### Co se stane se zprávou po zpracování

Akci schránky dostane jen zpráva, ze které vznikla aspoň jedna položka, i chybová. Zpráva bez použitelné přílohy
zůstane beze změny. **Mazání zpráv se nenabízí nikdy.**

- **Přesunout do složky** (výchozí):
  - Prázdná složka pro přesun znamená `Contexico/Processed` s oddělovačem složek, který používá server (např.
    `Contexico.Processed`). Contexico ji při prvním přesunu založí samo.
  - Některé servery dovolí osobní složky jen pod `INBOX` a založení odmítnou. Contexico pak jednou zkusí
    `INBOX` + oddělovač + `Contexico` + oddělovač + `Processed` (např. `INBOX.Contexico.Processed`). Když projde,
    použije ji i při dalších bězích (pozná ji ve výpisu složek, nic neukládá). Když neprojde, akce selže
    a schránka ukáže varování „Zprávu nešlo přesunout.“
- **Zvolená složka** se použije **přesně tak, jak je napsaná**, včetně velikosti písmen.
  - Když ji server nevypíše, Contexico ji jednou zkusí založit. Pod jiným názvem ani s předponou `INBOX` ji nezakládá
    nikdy.
  - Na serveru, který velikost písmen rozlišuje, by „archiv“ vedle „Archiv“ vznikla jako nová složka. Proto ji
    vybírejte z výpisu po Vyzkoušet připojení.
  - Složka pro přesun nesmí být sledovaná složka (ani `INBOX` v jiné velikosti písmen). Uložení ani Vyzkoušet to
    nepřijmou a při běhu se přesun neprovede. Zpráva přesunutá do sledované složky by na serveru dostala nové číslo
    a Contexico by ji bralo znovu a znovu.
- **Označit jako přečtenou:**
  - Nepotřebuje právo zakládat složky, ale zprávy zůstávají ve sledované složce.
  - Kvůli pevné mezi pak každý běh porovnává s evidencí stále víc zpráv. Doporučená akce je proto Přesunout.
- **Server bez příkazu MOVE** neumí zprávu přesunout jinak, než že ji zkopíruje a originál označí ke smazání. To je
  mazání, proto to Contexico nedělá, ani na serveru s rozšířením UIDPLUS.
  - Zprávu jen označí jako přečtenou a schránka ukáže varování „Server neumí přesouvat, zprávy se jen označují jako
    přečtené.“
  - Uložená volba se nemění. Jakmile server příkaz MOVE ohlásí, Contexico zase přesouvá.
- **Gmail:** složky jsou štítky. Přesun nejspíš znamená nový štítek a odebrání štítku Doručená pošta (neověřeno).

**Když akce selže** (složku nejde založit, chybí právo):

- Položky zůstanou a zpráva se nezdvojí. Schránka ukáže varování „Zprávu nešlo přesunout.“
- Další běh zkusí znovu jen akci, a to jen dokud zpráva leží ve sledované složce a server složku nepřečísloval.
  Jinak by akce mohla zasáhnout cizí zprávu.
- Akce, která spojení se serverem opakovaně ukončí (ne obyčejné odmítnutí serverem), se po **3 bězích vzdá**. Varování
  zůstane, ale nové zprávy schránky už nezdržuje.
- Vzdané akci dá ještě jednu šanci **uložení změněné schránky** (např. jiná složka pro přesun nebo akce Označit jako
  přečtenou) nebo **Stáhnout nyní**. Když akce znovu ukončí spojení, vzdá se hned. Nové zprávy tak zdrží nejvýš
  na jeden běh.

### Limity

Limity jsou pevné, bez nastavení a bez `.env`. Jen limit přílohy se řídí `DOCUMENTS_MAX_FILE_SIZE_KB`. Sekce
E-mailové schránky je vypíše jednou větou.

| Co | Limit | Co se stane nad ním |
|---|---|---|
| Kontrola schránky | každých 5 minut, schránky po jedné, nejdéle nestahovaná první | — |
| Jeden běh plánovače | nejvýš 240 s za všechny schránky | zbytek dožene další běh |
| Nové zprávy za běh | nejvýš 50 na schránku; už známé zprávy se nepočítají | zbytek přijde v dalších bězích |
| Příloha | jako u nahrávání (`DOCUMENTS_MAX_FILE_SIZE_KB`, výchozí 20 MB) | chybová položka „Soubor je větší než povolený limit příloh.“, příloha se nestahuje |
| Zpráva na serveru | asi 30 MB (limit přílohy × 1,4 + 2 MB) | zpráva se nestahuje; jedna chybová položka „Zpráva je větší než povolený limit…“ a zpráva dostane akci schránky; přílohy uložte z pošty a nahrajte ručně |
| Přílohy jedné zprávy | nejvýš 20 | za zbytek jedna chybová položka „Zpráva má víc než 20 příloh…“ |
| Vnoření přeposlaných zpráv | nejvýš 10 | za hlubší přeposlané zprávy chybová položka |
| Čekání na spojení | 30 s při běhu plánovače, 10 s při Vyzkoušet (celá zkouška nejvýš 20 s) | chyba schránky „Server neodpověděl včas.“ nebo „Server je nedostupný…“ |

- **Velikost zprávy:** přílohy jsou v poště zakódované (base64) a zabírají asi o třetinu víc. Proto je limit zprávy
  odvozený z limitu přílohy, aby zpráva s jednou přílohou do 20 MB prošla.
- **První připojení rušné schránky** (stovky zpráv za 7 dní před přidáním) může trvat i hodiny. Nová faktura mezitím
  čeká za staršími zprávami.
- **Paměť:** knihovna drží stahovanou přílohu celou v paměti.
  - Příkaz stahování potřebuje při velké příloze zhruba **trojnásobek její zakódované velikosti** navíc. Příloha
    20 MB má v poště asi 27 MB, potřebuje tedy asi 100 MB nad běžnou spotřebu procesu.
  - `memory_limit` PHP si příkaz na tu chvíli sám zvýší (nikdy nesníží). Na serveru s malou pamětí s tím počítejte.
  - Odpověď serveru, která by proces přerostla (nad tři čtvrtiny `memory_limit`, bez limitu nad 512 MB), ukončí
    spojení chybou „Server odpověděl neočekávaně.“ místo pádu procesu.

### Stav schránky a chyby

Řádek schránky v Administrace → Import ukazuje:

- stav (Zapnuto, Vypnuto, Chyba; u schránky Microsoft 365 navíc Nepřipojeno a Je potřeba znovu připojit, viz
  [Stavy Nepřipojeno a Je potřeba znovu připojit](#stavy-nepřipojeno-a-je-potřeba-znovu-připojit));
- poslední běh a jeho souhrn „zpráv N, položek N, chyb N“ (zprávy, ze kterých vznikla položka; nové položky; chybové
  položky);
- poslední chybu s časem, nápovědu, varování a počet rozpracovaných položek.

Chyba spojení, přihlášení, certifikátu nebo chybějící složka **nezaloží žádnou položku**. Další běh to zkusí znovu za
5 minut. Chyba se u schránky i ve Stavu systému ukáže hned po neúspěšném běhu a zmizí po prvním úspěšném.

| Text u schránky | Kód | Co dělat |
|---|---|---|
| Server je nedostupný (spojení se nepodařilo navázat). | `connect_failed` | jméno serveru a port; firewall serveru Contexica musí pustit odchozí spojení na 993 nebo 143 (u Microsoft 365 na 443 k `login.microsoftonline.com` a 993 k `outlook.office365.com`) |
| Zabezpečené spojení selhalo: certifikát serveru neplatí pro jeho jméno, není důvěryhodný, nebo server neumí TLS 1.2. | `tls_failed` | jméno serveru musí odpovídat certifikátu (u adresy IP certifikát pro tuto adresu); certifikát podepsaný sám sebou ani starší TLS než 1.2 se nepodporují a ověření nejde vypnout |
| Server odmítl přihlašovací jméno nebo heslo. | `login_failed` | Gmail chce heslo aplikace, Seznam při dvoufázovém ověření heslo pro program; viz i nápovědu o diakritice níže |
| Sledovaná složka na serveru neexistuje. | `folder_missing` | složku někdo přejmenoval nebo smazal; Vyzkoušet připojení a vybrat složku znovu |
| Neplatná složka: řídicí znaky, přes 255 znaků, nebo složka pro přesun je stejná jako sledovaná. | `invalid_folder` | opravit název složky |
| Tato adresa serveru je zakázaná (např. 169.254.x, kde cloudový server vydává své přístupové údaje). | `blocked_address` | adresy 169.254.x, `fe80::`, 0.x a hromadné adresy nejdou nikdy |
| Adresa serveru je v místní síti nebo na tomto počítači. Pokud je to správně, zaškrtněte „Server je v místní síti nebo na tomto počítači“. | `blocked_address` | zaškrtnout volbu u schránky ([Vlastní poštovní server](#vlastní-poštovní-server)) |
| Bez šifrování jde připojit jen server na tomto počítači (127.0.0.1, ::1). | `insecure_remote` | zvolit SSL/TLS nebo STARTTLS; kontroluje se při každém spojení, i když jméno serveru později ukazuje jinam |
| Zadejte heslo. … | `secret_required` | při změně serveru, portu, šifrování nebo přihlašovacího jména zadat heslo znovu |
| Uložené heslo nejde přečíst (změnil se klíč APP_KEY). Zadejte heslo znovu. | `secret_unreadable` | Upravit a zadat heslo znovu; ostatní schránky stahují dál ([Obnova ze zálohy](#obnova-ze-zálohy)) |
| Úložiště příloh je nedostupné. | `storage_unavailable` | chybová položka nevznikne; zpráva zůstane nezpracovaná a další běh ji vezme znovu ([Co dělat, když kontrola něco najde](#co-dělat-když-kontrola-něco-najde), bod 1–2) |
| Server neodpověděl včas. | `timeout` | pomalý nebo přetížený server; další běh to zkusí znovu |
| Server odpověděl neočekávaně. | `server_error` | server odmítl příkaz, poslal nesrozumitelnou nebo příliš velkou odpověď (viz Paměť výše); další běh to zkusí znovu |
| Schránka není připojená k Microsoft 365, nebo přihlášení u Microsoftu přestalo platit. Připojte schránku znovu. | `reconnect_required` | jen schránka Microsoft 365: Připojit znovu ([Stavy Nepřipojeno a Je potřeba znovu připojit](#stavy-nepřipojeno-a-je-potřeba-znovu-připojit)); do té doby Contexico schránku nestahuje a Microsoftu nic neposílá |
| Microsoft 365 odmítl přístup ke schránce. Přihlášený účet nemusí mít ke schránce přístup, nebo má organizace vypnutý přístup přes IMAP. | `ms_access_denied` | přihlášený účet nemá přístup ke schránce z pole Adresa schránky (u sdílené schránky zní chyba „Účet … nemá přístup ke schránce …“), nebo má schránka či organizace vypnutý IMAP ([Sdílená schránka](#sdílená-schránka)) |

**Schránka Microsoft 365** (od 0.33) má u chyb spojení vlastní texty bez rady o hesle: „Microsoft 365 je nedostupný
(spojení se nepodařilo navázat). Zkuste to později.“ (`connect_failed`), „Microsoft 365 neodpověděl včas. Zkuste to
později.“ (`timeout`), „Microsoft 365 odpověděl neočekávaně. Zkuste to později.“ (`server_error`) a „Adresa serveru
Microsoft 365 se překládá do místní sítě nebo na tento počítač. Zkontrolujte nastavení DNS a proxy na serveru
Contexica.“ (`blocked_address`). Chyby přihlášení u Microsoftu (souhlas, registrace aplikace, zrušené přihlášení)
popisuje [Chyby při připojení](#chyby-při-připojení).

**Nápověda k heslu s diakritikou:** když server odmítne přihlášení a heslo obsahuje znaky mimo ASCII, ukáže
Vyzkoušet i řádek schránky navíc „Heslo obsahuje znaky s diakritikou, které některé servery nepřijmou. Použijte
heslo aplikace nebo heslo bez diakritiky.“ Kód chyby zůstává `login_failed`. Takové heslo se uloží jako každé jiné.

**Varování u schránky:**

- „Zprávu nešlo přesunout.“ — akce selhala ([Co se stane se zprávou po
  zpracování](#co-se-stane-se-zprávou-po-zpracování)).
- „Server neumí přesouvat, zprávy se jen označují jako přečtené.“ — server nemá příkaz MOVE.

**Zprávu nejde přečíst:**

- Když server čtení hlaviček, struktury nebo přílohy jedné zprávy **odmítne**, zpráva počká na další běh. Ostatní
  zprávy se mezitím stahují dál.
- Když čtení zprávy **ukončí spojení**, skončí chybou celý běh schránky (například „Server odpověděl neočekávaně.“
  nebo „Server neodpověděl včas.“). Zprávy, které přišly po ní, čekají za ní nejvýš 3 běhy schránky (běžně asi
  15 minut).
- V obou případech dá zpráva po 3 bězích jednu chybovou položku „Zprávu se nepodařilo přečíst ze serveru.“ a dostane
  akci schránky.

**Přečíslování složky:** server může zprávy ve složce přečíslovat (obnova serveru, přesun pošty). Contexico to
pozná:

- Zprávy porovná s evidencí podle Message-ID. Už převzaté znovu nepřevezme; jen jim dokončí akci, pokud ještě
  neproběhla.
- Zprávy bez Message-ID převezme znovu a označí je jako pravděpodobný duplikát.
- Řádek schránky asi den ukazuje informaci „Server zprávy ve složce přečísloval; zprávy bez Message-ID se mohly
  převzít znovu.“ Stav systému kvůli ní nevaruje.
- Zprávy, které se ve staré číselné řadě nedočetly, se už nedokončí: rozpracované položky dostanou chybu „Zprávu už
  nešlo dočíst“. Je-li zpráva v nové řadě, převezme se znovu. Totéž platí, když zpráva ze složky zmizela (někdo ji
  přesunul nebo smazal).
- **Změna sledované složky** se chová stejně: nová složka má vlastní čísla a zprávy se porovnají podle Message-ID.

**Změna serveru nebo účtu** (server, port, šifrování, přihlašovací jméno) začne u schránky **nové číslování**
(epochu). Na stejném čísle zprávy totiž může nový server mít cizí
zprávu.

- Rozpracované položky dostanou chybu „Zprávu už nešlo dočíst“ a nedokončené akce se neprovedou.
- Chyba a varování starého účtu zmizí do prvního běhu nového.
- Zprávy, které ve sledované složce leží od pevné meze, se **porovnají znovu**. Ty s Message-ID, které schránka už
  převzala, se nepřevezmou, jen dostanou akci schránky. Ty bez Message-ID se převezmou znovu jako pravděpodobný
  duplikát.
- Název schránky, složka, akce po zpracování, volba místní sítě a nové heslo číslování nemění.

**Stav systému a `contexico:doctor`** mají řádek **E-mailové schránky** (před řádkem Archiv):

- **Varování**, když zapnutá schránka skončila chybou nebo má varování (akce selhala, server bez MOVE), nebo když
  heslo některé schránky nejde přečíst. Zapnutá schránka Microsoft 365 bez platného přihlášení (Je potřeba znovu
  připojit, i po změně `APP_KEY`) se počítá jako schránka s chybou hned, ještě před dalším během.
- **Nikdy chyba:** `contexico:doctor` kvůli schránce nekončí kódem 1 a `contexico:install` kvůli ní nezastaví.
- Bez schránek je řádek v pořádku („Žádná e-mailová schránka.“). Stav systému ukazuje navíc „Poslední stažení
  e-mailu“.
- Řádek ukazuje jen počty, nikdy názvy schránek, servery ani adresy. Která schránka má problém, ukazuje Administrace →
  Import.
- Od 0.33 jsou v oblasti E-mailové schránky ještě dvě kontroly pro Microsoft 365, obě nejvýš varování: adresa
  přesměrování (jen když existuje schránka Microsoft 365) a zkušební adresy přihlášení
  ([Adresa Contexica a https](#adresa-contexica-a-https)).

**Karta na Přehledu** (od 0.33, jen pro správce): když některá zapnutá schránka nestahuje poštu, Přehled ukáže kartu
**E-mailové schránky** s počtem a textem „Schránka Faktury nestahuje poštu“, u více schránek „3 schránky nestahují
poštu“. Karta vede do Administrace → Import, kde řádek schránky řekne proč. Platí pro všechny schránky, s heslem
i Microsoft 365.

- **Hned** u chyb, které musí vyřešit správce: Je potřeba znovu připojit (i zapnutá schránka Microsoft 365 bez
  přihlášení), odmítnuté přihlašovací jméno nebo heslo, nečitelné heslo, chybějící sledovaná složka a odmítnutý
  přístup ke schránce Microsoft 365.
- **Po hodině** u ostatních chyb (nedostupný server, časový limit, neočekávaná odpověď): karta se ukáže, až schránka
  déle než hodinu nic úspěšně nestáhla. Jedno přechodné selhání kartu neukáže. Schránka, která ještě nikdy nic
  nestáhla, ukáže kartu hned při první chybě.
- Stahování běží každých 5 minut, takže ztracené přihlášení u Microsoftu se na Přehledu ukáže nejpozději do 5 minut.
  Totéž platí pro heslo nebo přihlášení nečitelné po změně `APP_KEY`: karta až po nejbližším běhu, Stav systému hned.
- Vypnutá schránka kartu neukazuje. Ostatní uživatelé kartu nevidí a údaj o schránkách nedostanou.
- Contexico na chyby schránek neupozorňuje e-mailem.

### Soukromí e-mailových schránek

- **Spojení vede jen na server, který zadal správce** (u Microsoft 365 na pevný server Microsoftu), vždy šifrovaně
  (SSL/TLS, nebo STARTTLS; TLS 1.2 a vyšší) s ověřeným certifikátem. Ověření certifikátu nejde vypnout. Bez šifrování
  jen na tento počítač (127.0.0.1, `::1`).
- Server v místní síti nebo na tomto počítači jen se zaškrtnutou volbou u schránky. Adresy 169.254.x (u cloudových
  serverů tam leží jejich přístupové údaje), `fe80::`, 0.x a hromadné adresy nikdy.
- Pravidla se kontrolují **při každém spojení**, ne jen při uložení. Kdyby jméno serveru později ukazovalo jinam, heslo
  nešifrovaně neodletí. `MODULES_ALLOW_PRIVATE_NETWORK` pro schránky neplatí.
- **Heslo** je v databázi šifrované `APP_KEY`. Už se nikdy neukáže a nikdy není v logu, auditu, odpovědi API ani
  v textu chyby.
- **Schránka Microsoft 365** (od 0.33) se spojuje jen s pevnými adresami Microsoftu: `login.microsoftonline.com`
  (HTTPS, přihlášení a obnova tokenu) a `outlook.office365.com` (993, SSL/TLS). Heslo účtu Microsoft Contexico nikdy
  nevidí. Obnovovací token je šifrovaný `APP_KEY` jako heslo a nikdy není v odpovědi API, logu, auditu, cache ani
  relaci. Přístupový token drží Contexico jen v paměti jednoho stahování nebo jedné zkoušky. Jméno přihlášeného účtu
  vidí jen správci na stránce Import; audit připojení obsahuje jen výsledek a kód chyby.
- **Odesílatel, předmět a schránka** jsou osobní údaje třetích osob. Vidí je ten, kdo vidí položku: správce všechny,
  ostatní jen položky přiřazené jim. Zobrazují se jen jako text.
  - Externí API (moduly, i AI modul) dostane jen druh zdroje (`source.kind`: `folder` nebo `mail`), nikdy adresu ani
    předmět ([`modules.cs.md`](modules.cs.md)). Webhooky se nemění.
  - Audit, log a Stav systému obsahují jen čísla schránek, kódy a počty.
  - Zatříděním se odesílatel ani předmět do dokladu nepřenesou.
- Contexico nic neposílá e-mailem a ve schránce nic nemaže.

### Vyhrazená schránka proti spamu

- **Doporučení:** pro doklady založte **vyhrazenou schránku** (např. `faktury@example.test`) a u poskytovatele pošty
  zapněte filtr spamu.
- Proč: chybové položky z e-mailu nejde zahodit. Spam s přílohami ZIP nebo EXE by v Příchozích nasbíral mnoho
  chybových položek.
- Seznam Neúspěšné položky na stránce Import ukazuje jen 50 nejnovějších, se sloupcem Zdroj (adresář nebo název
  schránky).
- Podvržený odesílatel ovlivní jen návrh zatřídění, nikdy nic nezatřídí sám. Výrazy se zavináčem pravidla hledají jen
  v adrese odesílatele.
- **Doménu v pravidlech pište vždy se zavináčem** (`@acme.example`). Bez něj výraz najde i cizí domény
  `evil.acme.example` a `acme.example.evil.test` ([Pravidla zatřídění](#pravidla-zatřídění-a-pro-hodnoty-polí)).

### Gmail

- Server `imap.gmail.com`, šifrování SSL/TLS, port 993, přihlašovací jméno je celá adresa.
- Běžné heslo účtu Google nefunguje. Méně bezpečné aplikace Google vypnul 14. 3. 2025.
- Použijte **heslo aplikace**. Jde jen se zapnutým dvoufázovým ověřením: v nastavení účtu Google (Zabezpečení) zapněte
  dvoufázové ověření, vytvořte heslo aplikace a vložte ho do pole Heslo.
- V Google Workspace může hesla aplikací zakázat správce organizace.
- Přihlášení přes Google OAuth Contexico nepodporuje.

### Seznam

- Server `imap.seznam.cz`, šifrování SSL/TLS, port 993, přihlašovací jméno je celá adresa.
- Při zapnutém dvoufázovém ověření vytvořte v nastavení účtu Seznam zvláštní **heslo pro program** a vložte ho do pole
  Heslo.
- Zda je potřeba přístup poštovních programů (IMAP) v nastavení schránky povolit zvlášť, není ověřené. Když přihlášení
  se správným heslem selhává, zkontrolujte to.

### Vlastní poštovní server

- **Šifrování:** SSL/TLS (993) nebo STARTTLS (143) s platným certifikátem, kterému server Contexica důvěřuje (např.
  Let's Encrypt).
  - Certifikát se ověřuje proti jménu serveru, jak je zadané. U adresy IP proti adrese.
  - Certifikát podepsaný sám sebou se nepodporuje a ověření nejde vypnout.
  - Starší TLS než 1.2 se nepřijme, ani u STARTTLS.
- **Dovecot na stejném stroji:**
  - Server `127.0.0.1` (nebo `::1`), šifrování „Bez šifrování (jen tento počítač)“, port 143.
  - Zaškrtnutá volba „Server je v místní síti nebo na tomto počítači“.
  - Bez šifrování jde připojit jen tento počítač. Jakákoli jiná adresa skončí chybou „Bez šifrování jde připojit jen
    server na tomto počítači…“.
- **Server v místní síti** (10.x, 172.16–31.x, 192.168.x, sdílené adresy 100.64–127.x, např. Tailscale, a `fc00::/7`)
  jen se zaškrtnutou volbou u schránky a vždy šifrovaně.
  - Volba je u každé schránky zvlášť; výchozí je vypnutá.
  - Brání tomu, aby zcizený účet správce přes Vyzkoušet připojení zkoumal vnitřní síť firmy nebo služby na samotném
    serveru.
- **Složky:** oddělovač složek (`/` nebo `.`) Contexico přebírá ze serveru. Servery s osobními složkami jen pod
  `INBOX` dostanou výchozí `INBOX.Contexico.Processed` ([Co se stane se zprávou po
  zpracování](#co-se-stane-se-zprávou-po-zpracování)).
- **Server bez příkazu MOVE** zprávy jen označí jako přečtené, nic neoznačí ke smazání.

### Microsoft 365 a Exchange Online

Od verze 0.33 jde schránku Microsoft 365 (Exchange Online, firemní Outlook) připojit **přihlášením u Microsoftu**, bez
PowerShellu a bez hesla v Contexicu. Microsoft v Exchange Online vypnul přihlášení heslem pro IMAP, proto se schránka
Microsoft 365 připojuje jinak než ostatní:

1. Správce jednou zaregistruje aplikaci v Microsoft Entra (na webu). Registrace stačí pro všechny schránky organizace.
2. Ve formuláři schránky zvolí způsob přihlášení Microsoft 365, vyplní ID aplikace a ID adresáře a klikne **Uložit
   a připojit**.
3. Přihlásí se u Microsoftu. Prohlížeč se sám vrátí do Contexica, Contexico si šifrovaně uloží přihlášení (obnovovací
   token), vyzkouší spojení a schránku zapne.

Stahování, sledovaná složka, akce po zpracování, Stáhnout nyní, evidence zpráv, pravidla i limity fungují stejně jako
u schránky s heslem.

- Server je pevně `outlook.office365.com`, port 993, SSL/TLS. Formulář server, šifrování, port, volbu místní sítě
  ani heslo neukazuje.
- Contexico čte poštu **jménem účtu, který se u Microsoftu přihlásil** (delegované oprávnění
  `IMAP.AccessAsUser.All`). Heslo účtu nikdy nevidí.
- Před každým stahováním (zhruba každých 5 minut) a před každým Vyzkoušet připojení si Contexico z uloženého
  přihlášení vyžádá u `login.microsoftonline.com` nový přístupový token. Přístupový token platí asi hodinu a Contexico
  ho nikam neukládá. Microsoft při tom obvykle vydá i nový obnovovací token a Contexico ho uloží místo starého.
- Je to vlastní registrace vaší organizace. Contexico nemá žádnou společnou aplikaci registrovanou u Microsoftu
  a nepotřebuje tajemství klienta ani certifikát.
- **Ověření:** kroky u Microsoftu jsou ověřené se zkušebním Microsoft 365 (Business Basic, prosinec 2026) samostatným
  pomocným skriptem: registrace s adresou přesměrování https i `http://localhost:8000`, přihlášení s ID adresáře
  i s doménou, obnova tokenu, IMAP (složky, stažení, založení složky, přesun, označení jako přečtené), sdílená schránka
  s přístupem Full Access, zrušené přihlášení, změna hesla a chyby AADSTS50011 a AADSTS700016. Contexico samo je
  vyzkoušené proti testovacímu serveru, který Microsoft napodobuje, a se zkušebním Microsoft 365: připojení vlastní
  i sdílené schránky, stahování přes noc i po 17 hodinách, změna hesla a Připojit znovu. Neověřené jsou souhlas bez
  ručně přidaného oprávnění, souhlas jménem organizace až na obrazovce souhlasu, chybějící souhlas správce
  (AADSTS65001, 90094), jiná platforma registrace (AADSTS7000218, 9002327), existující schránka bez přístupu, adresa
  přesměrování `http://127.0.0.1` nebo `http://[::1]` a politiky jiných organizací (podmíněný přístup, vypnutý IMAP).

Připojení jako registrovaná aplikace s nastavením v PowerShellu (verze 0.30) bylo ve verzi 0.31 odebráno ([Aktualizace
na 0.31](#aktualizace-na-031)) a nevrací se.

#### Co je potřeba

- Účet správce Microsoft 365, který v Microsoft Entra smí registrovat aplikace a udělit souhlas správce (ve zkoušce
  globální správce).
- Contexico na adrese `https://…` podle `APP_URL`, nebo `http` jen na tomto počítači (ověřený je `localhost`;
  `127.0.0.1` a `[::1]` portál nemusí přijmout) — [Adresa Contexica a https](#adresa-contexica-a-https).
- Odchozí spojení serveru Contexica na `login.microsoftonline.com` (443) a `outlook.office365.com` (993) —
  [Soukromí a odchozí komunikace](#soukromí-a-odchozí-komunikace).
- Běžící plánovač ([Fronta a plánovač](#fronta-a-plánovač)).
- Schránku se zapnutým přístupem přes IMAP. Ve zkušebním Microsoft 365 byl IMAP zapnutý bez úprav. Organizace ho
  může vypnout u schránky nebo zásadou.

#### Registrace aplikace v Microsoft Entra

Portál může být česky i anglicky a Microsoft položky občas přejmenuje. V závorce je proto anglický název.

1. Otevřete centrum pro správu Microsoft Entra (`https://entra.microsoft.com`) → Aplikace (Applications) → Registrace
   aplikací (App registrations) → Nová registrace (New registration).
2. Název, např. „Contexico“. Podporované typy účtů (Supported account types): **účty jen v tomto organizačním
   adresáři, jeden tenant** (Accounts in this organizational directory only, Single tenant). Adresu přesměrování
   zatím nevyplňujte. → Zaregistrovat (Register).
3. **Adresa přesměrování:** v registraci → Ověřování (Authentication) → přidejte platformu **Mobilní a desktopové
   aplikace** (Mobile and desktop applications) a do vlastní adresy přesměrování vložte **Adresu přesměrování**
   zkopírovanou z formuláře schránky v Contexicu (tlačítko Kopírovat, viz další oddíl). → Uložit nebo Konfigurovat
   (Save, Configure).
   - Formulář ji ukazuje hned, ještě před uložením schránky. Vypadá např.
     `https://dms.example.org/inbox/import/microsoft` (adresa `APP_URL` a `/inbox/import/microsoft`).
   - Adresa patří **jen pod Mobilní a desktopové aplikace**, ne pod Web ani Jednostránkovou aplikaci (SPA). Jinak
     návrat skončí chybou „Registrace aplikace v Microsoft Entra má jinou platformu…“ (neověřeno, viz [Chyby při
     připojení](#chyby-při-připojení)).
   - Adresa musí přesně sedět: protokol, jméno, port, bez lomítka na konci. Registrace může mít víc adres, např. pro
     ostrou a zkušební instanci.
4. **Oprávnění:** Oprávnění rozhraní API (API permissions) → Přidat oprávnění (Add a permission) → Rozhraní API, která
   používá moje organizace (APIs my organization uses) → **Office 365 Exchange Online** → Delegovaná oprávnění
   (Delegated permissions) → IMAP → **IMAP.AccessAsUser.All** → Přidat oprávnění (Add permissions). Oprávnění
   `User.Read` (Microsoft Graph), které registrace dostala sama, nechte.
5. **Souhlas správce:** tamtéž **Udělit souhlas správce pro …** (název vaší organizace; Grant admin consent for …) → Ano (Yes).
   Sloupec Stav (Status) pak ukáže „Uděleno pro …“ (Granted for …). Souhlas platí pro celou organizaci
   a obrazovka souhlasu se pak při přihlášení běžně neukáže.
6. Na stránce **Přehled** (Overview) registrace si opište **ID aplikace (klienta)** (Application (client) ID) a **ID
   adresáře (tenanta)** (Directory (tenant) ID). Místo ID adresáře jde použít i doménu organizace, např.
   `firma.onmicrosoft.com` (ověřeno).

Tajemství klienta (Certificates & secrets) nevytvářejte: Contexico se přihlašuje jako veřejný klient s ověřením PKCE,
bez tajemství. Ostatní nastavení registrace nechte ve výchozím stavu.

#### Schránka Microsoft 365 v Contexicu

1. **Administrace → Import → E-mailové schránky → Přidat schránku.** Vyplňte Název a jako **Způsob přihlášení**
   zvolte **Microsoft 365**.
2. Formulář skryje server, šifrování, port, volbu místní sítě a heslo a ukáže:
   - **ID aplikace (klienta)** ve tvaru `00000000-0000-0000-0000-000000000000`;
   - **ID adresáře (tenanta)** ve stejném tvaru, nebo doménu organizace (`firma.onmicrosoft.com`). Hodnoty `common`,
     `organizations` a `consumers` nejdou použít — registrace je jen pro vaši organizaci;
   - **Adresa schránky (nepovinné)**: prázdné pole Contexico po připojení vyplní účtem, který se přihlásí. Pro sdílenou
     schránku zadejte její adresu ([Sdílená schránka](#sdílená-schránka));
   - **Adresa přesměrování** jen ke čtení s tlačítkem **Kopírovat** („Zkopírováno.“). Tu zapište do registrace
     (předchozí oddíl, bod 3);
   - krátký návod ve třech krocích s odkazem na tuto kapitolu.

   Sledovaná složka a akce po zpracování jsou stejné jako u schránky s heslem.
3. U další schránky Microsoft 365 formulář ID aplikace a ID adresáře **předvyplní** z naposledy přidané schránky
   Microsoft 365. Stejná registrace stačí pro všechny schránky organizace.
4. Klikněte na **Uložit a připojit**. Contexico schránku uloží (vypnutou) a přejde na přihlášení u Microsoftu
   („Přecházím na přihlášení u Microsoftu…“). Když přechod selže, schránka zůstane uložená: „Schránka je uložená
   a vypnutá. Připojte ji tlačítkem Připojit.“

#### Přihlášení u Microsoftu a zapnutí

1. Microsoft nabídne výběr účtu. Přihlaste se účtem, jehož schránku chcete stahovat, nebo účtem s přístupem ke sdílené
   schránce. Heslo i případné dvoufázové ověření zadáváte jen u Microsoftu.
2. Když Microsoft ukáže obrazovku souhlasu („Požadovaná oprávnění“, Permissions requested), vyjmenuje čtení a zápis
   pošty, trvalý přístup a základní profil. Upozornění **„Tato aplikace není publikovaná společností Microsoft“** je
   v pořádku: jde o registraci vaší organizace z předchozího oddílu, ne o cizí aplikaci. Se souhlasem správce
   z bodu 5 registrace se tato obrazovka běžně neukáže. Správce ji podle dokumentace Microsoftu může využít i místo
   bodu 5: zaškrtne „Vyjádřit souhlas jménem vaší organizace“ (Consent on behalf of your organization) a přijme
   (neověřeno; ověřený je souhlas v registraci podle bodu 5).
3. Prohlížeč se sám vrátí na stránku **Připojení k Microsoft 365** („Dokončuji připojení schránky k Microsoft 365…“)
   a hned potom do Administrace → Import. Contexico uloží přihlášení, vyzkouší spojení a po úspěšné zkoušce schránku
   zapne: „Připojeno jako jan.novak@example.test, schránka je zapnutá.“ Dokončení trvá nejvýš 30 s.
   - Když zkouška neprojde nebo se nestihne, schránka zůstane připojená, ale vypnutá: „Připojeno jako …, schránka ale
     zůstala vypnutá: …“ s důvodem. Opravte příčinu a klikněte na **Zapnout** (proběhne zkouška jako u každé schránky).
   - Od kliknutí na připojení do návratu smí uplynout nejvýš 10 minut a návrat musí přijít do téhož prohlížeče.
4. První stažení proběhne při nejbližším běhu plánovače, obvykle do minuty.

Řádek schránky ukazuje „Microsoft 365 · adresa schránky“ a „Připojeno jako …“. Další pravidla:

- **Připojit** (schránka se ještě nepřipojila) a **Připojit znovu** jsou tlačítka v řádku schránky. Zapnutá schránka po
  novém připojení zůstane zapnutá.
- **Zapnout** a **Vyzkoušet připojení** jsou jen u připojené schránky. Vyzkoušet připojení u Microsoft 365 nefunguje
  pro neuloženou schránku: použije uložené přihlášení.
- **Změna ID aplikace, ID adresáře nebo způsobu přihlášení** (oběma směry) schránku **odpojí a vypne**. Formulář
  na to upozorní před uložením a po uložení napíše „Změna odpojila schránku, připojte ji znovu.“ Uložené přihlášení
  i heslo se smažou: heslo se tak nikdy nepošle Microsoftu a přihlášení Microsoftu nikdy jinému serveru. Přechod
  na heslo vyžaduje heslo zadat znovu.
- **Změna adresy schránky** schránku neodpojí. Začne ale nové číslování zpráv jako změna přihlašovacího jména a zapnutá
  schránka se před uložením vyzkouší ([Stav schránky a chyby](#stav-schránky-a-chyby)).
- **Audit:** každý pokus o připojení zapíše událost `mailbox.connected` („připojení e-mailové schránky … k Microsoft
  365“) s výsledkem a u neúspěchu s kódem chyby, nikdy s účtem ani tokenem. Zapnutí po připojení se zapíše jako
  `mailbox.updated` a automatická zkouška jako `mailbox.tested`.
- Uložení schránky, připojení i jeho dokončení počítají limit `USER_SECRETS_PER_MINUTE` jako ostatní úpravy schránek.

#### Sdílená schránka

Sdílenou schránku (např. `faktury@example.test`) Contexico čte **jménem člověka**, který k ní má přístup a přihlásí se.

1. V centru pro správu Exchange (`https://admin.exchange.microsoft.com`) → Příjemci (Recipients) → Poštovní schránky
   (Mailboxes) → sdílená schránka → Delegování poštovní schránky (Mailbox delegation) → **Číst a spravovat** (Read and
   manage, Full Access) → přidejte účet, který se bude do Contexica přihlašovat → Uložit (Save).
2. Přístup se projeví se zpožděním: ve zkoušce asi za 23 minut, portál uvádí až 60 minut. Do té doby zkouška končí
   chybou přístupu.
3. Ve formuláři schránky vyplňte **Adresa schránky** = adresa sdílené schránky a klikněte na Uložit a připojit.
   U Microsoftu se přihlaste **svým** účtem s přístupem.
4. Řádek pak ukazuje „Schránka faktury@example.test se čte jménem jan.novak@example.test“. Contexico adresu předem
   neodmítá, přístup ověří zkouška. Bez přístupu: „Účet jan.novak@example.test nemá přístup ke schránce
   faktury@example.test. Přístup přes IMAP může mít vypnutý i organizace.“ Neexistující adresa vrací totéž (ověřeno),
   existující schránka bez přístupu nejspíš také (neověřeno).

**Kdo se smí přihlásit:** kdokoli s přístupem Full Access ke sdílené schránce. Když přihlášený člověk přístup ztratí,
schránka přestane stahovat. Při zrušeném přihlášení (zablokovaný účet, změna hesla) má stav Je potřeba znovu připojit
a nápověda dodá „Přihlásit se může kdokoli s přístupem k této schránce, pokud jan.novak@example.test už přístup
nemá.“ Při odebrané delegaci skončí stahování chybou „Účet jan.novak@example.test nemá přístup ke schránce …“.
V obou případech klikněte na **Připojit znovu** a přihlaste se jiným účtem s přístupem.

#### Stavy Nepřipojeno a Je potřeba znovu připojit

Schránka Microsoft 365 má vedle stavů Zapnuto, Vypnuto a Chyba ještě dva:

- **Nepřipojeno** — schránka se ještě nepřihlásila, nebo ji odpojila změna ID aplikace, ID adresáře či způsobu
  přihlášení. Nápověda: „Schránka ještě není připojená k Microsoft 365. Připojte ji tlačítkem Připojit.“
- **Je potřeba znovu připojit** — Microsoft uložené přihlášení odmítl, nebo ho Contexico nedokáže přečíst:
  - „Přihlášení u Microsoftu přestalo platit (např. změna hesla, odebraný přístup nebo 90 dní bez použití). Připojte
    schránku znovu.“ Příčiny:
    - změna nebo reset hesla přihlášeného účtu (Microsoft vrací AADSTS50173, ověřeno);
    - odebraný přístup: zablokovaný účet, odvolané relace nebo smazaná registrace aplikace (neověřeno);
    - dlouhá nečinnost: přihlášení nepoužité zhruba 90 dní Microsoft zruší (podle dokumentace Microsoftu, neověřeno).
      Zapnutá schránka se přihlašuje každých 5 minut, týká se to tedy hlavně schránky dlouho vypnuté.
  - „Contexico uložené přihlášení nedokáže přečíst (změnil se klíč APP_KEY). Připojte schránku znovu.“ — obnova bez
    původního `.env` ([Obnova ze zálohy](#obnova-ze-zálohy)).

Odpojenou schránku Contexico **nestahuje a Microsoftu kvůli ní nic neposílá**, dokud ji správce nepřipojí znovu
tlačítkem **Připojit znovu**. Schránka zůstane zapnutá a po novém připojení stahuje dál; evidence zpráv i pevná mez
zůstávají, takže se nic nepřevezme dvakrát. Ztráta přihlášení se ukáže v řádku schránky, ve Stavu systému,
v `contexico:doctor` (řádek E-mailové schránky, varování) a na Přehledu ([Stav schránky a
chyby](#stav-schránky-a-chyby), karta na Přehledu).

#### Chyby při připojení

**Chyba na stránce Microsoftu, bez návratu do Contexica.** Některé chyby Microsoft ukáže na vlastní stránce a do
Contexica se nevrátí. Schránka zůstane, jak byla; po opravě se vraťte do Administrace → Import a klikněte na Připojit
(nebo Připojit znovu).

| Kód na stránce Microsoftu | Příčina | Oprava |
|---|---|---|
| AADSTS50011 | adresa přesměrování v registraci nesedí s adresou Contexica (ověřeno) | zkopírujte Adresu přesměrování z formuláře schránky a přidejte ji do registrace pod Mobilní a desktopové aplikace; zkontrolujte `APP_URL` (protokol, jméno, port, bez lomítka na konci) |
| AADSTS700016 | aplikace s tímto ID v adresáři není (ověřeno): překlep v ID aplikace, nebo ID adresáře jiné organizace, než kde je registrace | opravte ID aplikace (klienta) a ID adresáře (tenanta) u schránky podle stránky Přehled registrace (Upravit; změna schránku odpojí) a Připojit |

**Chyba po návratu do Contexica.** Ostatní chyby ukáže Administrace → Import nad seznamem schránek srozumitelným textem,
nikdy textem Microsoftu. Je-li k dispozici, přidá „Kód pro podporu: AADSTS…“ a tlačítko **Připojit znovu**.

| Text v Contexicu | Kód | Kdy a co dělat |
|---|---|---|
| Přihlášení u Microsoftu bylo zrušeno. | `ms_cancelled` | Storno na obrazovce souhlasu (AADSTS65004, ověřeno) nebo odmítnutý přístup; Připojit znovu |
| Aplikace nemá souhlas správce organizace. Při přihlášení zaškrtněte souhlas jménem organizace, nebo požádejte správce Microsoft 365. | `ms_consent_required` | AADSTS65001 nebo 90094 (neověřeno): registrace nemá souhlas správce (bod 5 registrace) a organizace nedovoluje uživatelům souhlasit s aplikacemi sama. Může přijít i při stahování, když souhlas někdo odebral |
| Adresa přesměrování v registraci aplikace v Microsoft Entra nesouhlasí s adresou Contexica. Zkopírujte ji z formuláře schránky. | `ms_redirect_mismatch` | AADSTS50011 nebo 500113, když Microsoft výjimečně přesměruje zpět; oprava jako v tabulce výše |
| Microsoft nenašel aplikaci nebo adresář. Zkontrolujte ID aplikace (klienta) a ID adresáře (tenanta). | `ms_app_not_found` | AADSTS700016 nebo 90002, když Microsoft výjimečně přesměruje zpět; oprava jako v tabulce výše |
| Registrace aplikace v Microsoft Entra má jinou platformu. Přidejte adresu přesměrování pod platformu Mobilní a desktopové aplikace. | `ms_wrong_platform` | AADSTS7000218 (adresa pod platformou Web) nebo 9002327 (Jednostránková aplikace, SPA), neověřeno: adresu přidejte pod Mobilní a desktopové aplikace a z Web či SPA ji odeberte |
| Přihlášení u Microsoftu se nepodařilo dokončit. Zkuste schránku připojit znovu. | `ms_sign_in_failed` | jiná nebo neznámá chyba Microsoftu, i vypršelý nebo už použitý kód z přihlášení (ve zkoušce jednou AADSTS70008 bez známé příčiny, druhý pokus prošel); Připojit znovu |
| Přihlášení u Microsoftu je zastaralé nebo nepatří k této stránce. Zkuste Připojit znovu. | `ms_state_invalid` | návrat po víc než 10 minutách, v jiném prohlížeči, podruhé (tlačítko Zpět), nebo mezitím začalo jiné připojení ve stejném prohlížeči; Připojit znovu |
| Přihlášení do Contexica mezitím vypršelo. Přihlaste se a připojte schránku znovu. | `session_expired` | relace Contexica během přihlášení u Microsoftu vypršela; stránka návratu nabídne tlačítko Přihlásit se (nepřesměruje sama). Po přihlášení Připojit znovu |
| Schránku Microsoft 365 nejde připojit: adresa Contexica v APP_URL nezačíná https … | `ms_https_required` | ukáže se hned ve formuláři, Připojit nic neodešle — [Adresa Contexica a https](#adresa-contexica-a-https) |
| Připojení k Microsoft 365 funguje jen z adresy … | `ms_wrong_origin` | Contexico je otevřené na jiné adrese, než je `APP_URL`, nebo za reverzní proxy chybí `TRUSTED_PROXIES` — [Adresa Contexica a https](#adresa-contexica-a-https) |

Když schránku během přihlášení u Microsoftu někdo smaže nebo změní její ID či adresu, Contexico přihlášení neuloží
a ukáže „Schránku mezitím někdo smazal.“ nebo „Schránku mezitím změnil někdo jiný, proto se nic neuložilo.
Zkontrolujte její aktuální nastavení a zkuste to znovu.“

**Politiky organizace** (neověřeno, na jednom zkušebním tenantu je nejde vyzkoušet): podmíněný přístup (např.
přihlášení jen ze spravovaných zařízení nebo z určitých sítí), zakázaný souhlas uživatelů s aplikacemi nebo vypnutý
IMAP u schránky či v celé organizaci se mohou projevit jako chyba na stránce Microsoftu s kódem AADSTS, jako
`ms_consent_required`, nebo až při zkoušce jako „Microsoft 365 odmítl přístup ke schránce…“. Kód AADSTS předejte
správci Microsoft 365.

#### Adresa Contexica a https

- **Adresa přesměrování se skládá jen z `APP_URL`** (`APP_URL` + `/inbox/import/microsoft`), nikdy z adresy
  v prohlížeči. `APP_URL` proto musí být adresa, na které uživatelé Contexico otevírají. Po změně `.env` spusťte
  `php artisan config:cache` a novou adresu přesměrování přidejte do registrace v Entra. Už připojené schránky stahují
  dál, adresa přesměrování je potřeba jen při připojení.
- **Microsoft přijímá jen `https`**, nebo `http` na tomto počítači. Ověřené jsou adresa `https` a vývojová instance
  `http://localhost:8000`. Contexico dovolí `http` i s `127.0.0.1` a `[::1]` (libovolný port), portál Microsoft Entra
  ale takovou adresu přesměrování podle dokumentace Microsoftu přijme jen úpravou manifestu registrace, ne ve formuláři
  platformy (neověřeno). Na tomto počítači proto nastavte `APP_URL` na `http://localhost:…` a Contexico otevírejte na
  téže adrese. Jiná adresa na `http` nejde: formulář hned ukáže „Schránku Microsoft 365 nejde připojit:
  adresa Contexica v APP_URL nezačíná https (http jen na tomto počítači: localhost, 127.0.0.1, [::1]). Nastavte APP_URL
  na adresu https, na které uživatelé Contexico otevírají; postup popisuje příručka správce v kapitole Microsoft 365
  a Exchange Online.“ a Připojit nic neodešle.
- **Stav systému a `contexico:doctor`** to hlídají, jakmile existuje schránka Microsoft 365, **i mimo produkční režim**
  (oblast E-mailové schránky, nejvýš varování): v pořádku ukážou „Adresa přesměrování pro Microsoft 365: …“, jinak
  varují „Schránky Microsoft 365 nepůjde připojit: adresa přesměrování … nezačíná https …“.
- **Připojit jde jen z adresy podle `APP_URL`.** Prohlížeč se po přihlášení vrací na adresu přesměrování a jen tam
  najde relaci Contexica. Na jiné adrese (jiné jméno serveru, `http` místo `https`, adresa IP) formulář ukáže
  „Připojení k Microsoft 365 funguje jen z adresy https://dms.example.org.“ s odkazem **Otevřít Contexico na této
  adrese**.
- **Za reverzní proxy**, která ukončuje HTTPS, nastavte `TRUSTED_PROXIES` ([Nastavení pro
  produkci](#nastavení-pro-produkci)). Bez něj Contexico vidí požadavek jako `http` a Připojit odmítne hláškou
  „Připojení k Microsoft 365 funguje jen z adresy, na které Contexico běží podle APP_URL…“ (a správně nefunguje ani
  zbytek rozhraní).
- **Přístupový log webového serveru** obsahuje adresu návratu `/inbox/import/microsoft?code=…&state=…`. Kód je
  jednorázový, platí jen několik minut a bez ověřovacího klíče PKCE, který zná jen relace Contexica, ho nikdo jiný
  nevymění. Riziko proto nepředstavuje. Kdo parametry v logu nechce, může je ve webovém serveru odfiltrovat. Stránka
  návratu kód hned smaže z adresního řádku, posílá `Referrer-Policy: no-referrer` a `Cache-Control: no-store` a logy
  ani audit Contexica ho nikdy neobsahují.
- **Zkušební adresy přihlášení** `MAIL_MS_TEST_AUTHORIZE_URL`, `MAIL_MS_TEST_TOKEN_URL` a `MAIL_MS_TEST_IMAP` patří
  jen do `.env` vývojové instance, na které běží viditelné scénáře proti testovacímu serveru. Contexico je použije jen
  mimo produkční režim, jen na tomto počítači a jen u schránek, jejichž ID adresáře končí na `.test`; skutečné schránky
  jdou vždy na Microsoft. Schránka s ID adresáře končícím na `.test` bez použitelných zkušebních adres (produkční
  režim, adresy nevyplněné nebo mimo tento počítač) nejde nikam, ani na Microsoft: připojení, Vyzkoušet připojení
  i stahování skončí „Přihlášení u Microsoftu se nepodařilo dokončit. Zkuste schránku připojit znovu.“
  (`ms_sign_in_failed`). Když jsou zkušební adresy nastavené, Stav systému a `contexico:doctor` varují „Jsou nastavené
  zkušební adresy přihlášení Microsoft 365 …“. Na ostré instanci je z `.env` odstraňte.

#### Smazání schránky a odebrání přístupu u Microsoftu

**Smazat** (s potvrzením) smaže schránku jako u hesla ([Zapnutí a Vyzkoušet připojení](#zapnutí-a-vyzkoušet-připojení),
Vypnutí a smazání): uložené přihlášení se v Contexicu hned smaže, nic dalšího se nestáhne a položky v Příchozích
zůstanou. Tlačítko Odpojit navíc Contexico nemá.

**U Microsoftu přihlášení samo nezmizí** — Contexico u Microsoftu nic neruší. Smazané přihlášení už Contexico nepoužije;
kdo chce přístup zrušit i u Microsoftu, má v Microsoft Entra a v centru pro správu Exchange tyto možnosti:

- **Odebrat souhlas:** Podnikové aplikace (Enterprise applications) → aplikace → Oprávnění (Permissions), nebo
  Vlastnosti (Properties) → Odstranit (Delete). Platí pro celou organizaci: všechny schránky Contexica s touto
  registrací pak potřebují souhlas správce a nové připojení (neověřeno).
- **Smazat registraci:** Registrace aplikací (App registrations) → aplikace → Odstranit (Delete). Přestane fungovat
  přihlášení všech schránek Contexica s tímto ID aplikace (neověřeno).
- **Zrušit přihlášení jednoho účtu:** změna hesla účtu ho zruší (ověřeno, AADSTS50173). Odvolání relací (Revoke
  sessions) u uživatele v Entra ho podle dokumentace Microsoftu zruší také (neověřeno), ale odhlásí účet i z ostatních
  aplikací.
- **U sdílené schránky** odeberte přihlášenému účtu přístup Full Access (centrum pro správu Exchange, Delegování
  poštovní schránky).

Schránky Contexica, kterých se zásah týká, pak při nejbližším stahování skončí chybou (Je potřeba znovu připojit, nebo
„Aplikace nemá souhlas správce organizace…“) a karta na Přehledu to správci ukáže.

## Aktualizace

### Postup aktualizace

1. **Záloha** databáze, příloh a `.env` ([Zálohy a obnova](#zálohy-a-obnova)).
2. Přečtěte `CHANGELOG.cs.md` od své verze po novou (změny chování, nové proměnné v `.env.example`, kroky po
   aktualizaci — např. od 0.14.0 jednou vytvořit skupiny v menu).
3. Nový kód a závislosti:

   ```bash
   cd /var/www/contexico
   git fetch --tags && git checkout <nová-verze>
   composer install --no-dev --optimize-autoloader
   ```

4. Databáze a cache:

   ```bash
   php artisan migrate --force
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   php artisan queue:restart
   ```

   `queue:restart` je nutný: běžící `queue:work` jinak zpracovává úlohy starým kódem.
   Po aktualizaci na 0.17 jednou `php artisan contexico:thumbnails --missing` (miniatury starších příloh, viz
   [Náhledy dokladů](#náhledy-dokladů)). Po aktualizaci na 0.19 jednou spočítat IČO a DIČ existujících dokladů —
   viz [Aktualizace na 0.19](#aktualizace-na-019). Po aktualizaci na 0.21 zkopírovat nové manifesty modulů — viz
   [Aktualizace na 0.21](#aktualizace-na-021). Po aktualizaci na 0.22 jednou přiřadit obchodní partnery dokladům,
   které už v archivu jsou — viz [Aktualizace na 0.22](#aktualizace-na-022). Při aktualizaci na 0.27 nainstalovat
   `php8.3-zip`, restartovat PHP-FPM a jednou doplnit text starších příloh Office — viz
   [Aktualizace na 0.27](#aktualizace-na-027). Při aktualizaci na 0.28 `queue:restart` nestačí: restartujte dohled
   služeb, nebo upravte jednotky systemd či programy supervisoru (nový worker příloh) — viz
   [Aktualizace na 0.28](#aktualizace-na-028). Po aktualizaci na 0.29 stačí `queue:restart`; noční kontrola archivu
   je zapnutá a první noc začne číst archiv — viz [Aktualizace na 0.29](#aktualizace-na-029). Po aktualizaci na 0.30
   stačí `queue:restart`; plánovač musí běžet, protože stahuje e-mailové schránky, a `APP_KEY` od té doby chrání
   i hesla schránek — viz [Aktualizace na 0.30](#aktualizace-na-030). Po aktualizaci na 0.31 stačí `queue:restart`
   (hromadné změny běží novou úlohou fronty); migrace vypne a skryje schránky Microsoft 365 — viz
   [Aktualizace na 0.31](#aktualizace-na-031). Po aktualizaci na 0.33 stačí `queue:restart` (s AI modulem navíc
   restart jeho služby `worker` a nová kopie jeho `manifest.json` do `MODULES_PATH`); migrace přidá sloupce pro
   schránky Microsoft 365 a nic se nenastavuje, jen připojení schránky Microsoft 365 potřebuje `APP_URL` s https
   a pro celý text u Anthropicu je třeba v poli Nejvýše znaků textu pro model vymazat uloženou hodnotu 12 000 — viz
   [Aktualizace na 0.33](#aktualizace-na-033). Po aktualizaci na 0.34 stačí `queue:restart` (s AI modulem navíc
   restart jeho služby `worker` a nová kopie jeho `manifest.json` do `MODULES_PATH`); s vyplněným vyloučením
   v nastavení AI modulu nedostane AI nezatříděné položky Příchozích — viz [Aktualizace na 0.34](#aktualizace-na-034).
5. Kontrola: `php artisan contexico:doctor` a Administrace → Stav systému.

### Aktualizace na 0.19

Verze 0.19.0 čte u dokladů IČO a DIČ a porovnává obchodního partnera propojených dokladů ([Propojení
dokladů](#propojení-dokladů)). Migrace (`php artisan migrate --force`, krok 4) přidají nové tabulky a sloupce, ale
doklady, které už v archivu jsou, ještě nemají IČO a DIČ spočtené. Jde o hromadnou změnu odvozených údajů (doklady,
metadata ani pole se nemění), proto:

1. **Záloha** (krok 1 výše).
2. Vyplňte **Naši firmu** v Administraci → Nastavení ([Nastavení aplikace](#nastavení-aplikace)) — bez ní se obchodní
   partner neporovnává a detail dokladu řádek Obchodní partner neukáže, takže by zkouška v dalším kroku nešla porovnat.
3. **Zkouška na třech dokladech** (faktura, objednávka, smlouva):

   ```bash
   php artisan contexico:link-documents --all --document=<id> --document=<id> --document=<id>
   ```

   V detailu těchto dokladů porovnejte řádek „Obchodní partner podle dokladu“ a odznaky u Souvisejících dokladů s tím,
   co doklad skutečně uvádí.
4. **Zbytek archivu:**

   ```bash
   php artisan contexico:link-documents
   ```

   Bez voleb (`--missing`) vezme doklady, které se ještě nepřepočítaly nebo nemají spočtené IČO a DIČ — po aktualizaci
   tedy všechny. Přepočítají se stejnou službou jako detail i čísla, vazby a jejich kontrola souladu; automatická vazba
   s jiným obchodním partnerem dostane označení k ověření. Příkaz je idempotentní a lze ho kdykoli zopakovat. Na
   vývojové instanci trval přepočet všech 406 dokladů (`--all`) 15 s; žádná vazba nevznikla ani nezanikla a jediná vazba
   se skutečně jiným obchodním partnerem dostala označení k ověření.

AI modul: nové funkce ([návrhy souvislostí](#propojení-dokladů) a návrh slov pro typ) přinese jeho nový
`manifest.json` v `MODULES_PATH`; Contexico ho přečte do 5 minut nebo po „Obnovit seznam“ a nová oprávnění
nepotřebuje. Návrhy souvislostí jsou po aktualizaci vypnuté, dokud je nezapnete v Nastavení modulu. Kdo provozuje
Contexico vývojovým serverem ručně, spouští ho s více procesy (`PHP_CLI_SERVER_WORKERS=2 php artisan serve
--no-reload`), jinak během Navrhnout pomocí AI (až 30 s) ostatní stránky čekají; vestavěná služba „Vývojový webový
server“ ve [Službách při startu](#služby-při-startu) to od 0.19.0 dělá sama — po aktualizaci ale restartujte dohled
služeb (restart počítače, nebo ukončit proces `contexico:services` signálem TERM a spustit `php artisan
contexico:services`): dohled drží nastavení načtené při svém startu, pouhé vypnutí a zapnutí služby nestačí
([Propojení dokladů](#propojení-dokladů)).

### Aktualizace na 0.21

Verze 0.21.0 přidává přepínač jazyka (čeština a angličtina, [Jazyk](#jazyk)). Dosavadní uživatelé vidí rozhraní
ve stejném jazyce jako dřív, jen mají v horní liště nový přepínač:

1. **Migrace** (`php artisan migrate --force`, krok 4) přidá sloupec `users.locale` — vlastní volbu jazyka uživatele,
   smí být prázdný. Dosavadní uživatelé vlastní volbu nemají, takže vidí rozhraní ve výchozím jazyce instance. Ten je
   `APP_LOCALE`, dokud ho správce nezmění v Administraci → Nastavení → **Výchozí jazyk**. Jako po každé aktualizaci
   `php artisan queue:restart` (krok 4).
2. **Manifesty modulů:** anglický název a popis vestavěných modulů přinese jejich nový `manifest.json`
   v `MODULES_PATH`, u AI modulu i zbylé anglické texty nastavení. Manifest reportů přidává jen texty a nové schválení
   nepotřebuje. U starší kopie manifestu AI modulu (verze 0.12 a dřív) nový manifest přidá oprávnění a modul bude čekat
   na nové schválení. Postup je v oddílu [Texty modulů v angličtině](#texty-modulů-v-angličtině). Bez nové kopie
   moduly fungují dál. Anglické texty nastavení, které starší kopie už mají, se v angličtině ukážou hned po
   aktualizaci; název, popis a texty, které starší kopie nemá, zůstanou česky.
3. **Nic dalšího se nemění:** výchozí jazyk zůstává `APP_LOCALE`, dokud ho správce nezmění, a s ním i oddělovače
   v CSV reportů ([Export CSV](#export-csv)). Uložené názvy rolí ani data se nepřejmenují a v `.env` nepřibyla žádná
   nová proměnná. Vlastní roli pojmenovanou jako systémová role (Správce, Administrator, Uživatel, User) doporučujeme
   přejmenovat ([Jazyk](#jazyk)).

### Aktualizace na 0.22

Verze 0.22.0 přidává [Obchodní partnery](#obchodní-partneři) — evidenci firem podle IČO, DIČ a VAT, které doklady
uvádějí — a čte nové zahraniční štítky (EIN, ABN, Company Number, USt-IdNr. a další). Migrace
(`php artisan migrate --force`, krok 4) přidají prázdné tabulky obchodních partnerů a u typů dokumentů přepínač
**Obchodní partneři**. Ten se zapne u typů s Propojením, u cílových typů Propojení jiného typu a u typů s textovým
polem IČO, DIČ nebo VAT. Žádnému dokladu migrace obchodního partnera nepřiřadí. Jako po každé aktualizaci
`php artisan queue:restart` (krok 4).

Od té chvíle fronta přiřazuje obchodní partnery dokladům, které se mění (uložení, text přílohy, zatřídění). Doklady,
které už v archivu jsou, je dostanou až přepočtem. Jde o hromadnou změnu odvozených údajů (doklady, metadata ani pole
se nemění), proto:

1. **Záloha** (krok 1 výše).
2. **Naše firma** musí být vyplněná (Administrace → Nastavení, [Nastavení aplikace](#nastavení-aplikace)) — bez ní se
   obchodní partneři nepočítají. Je-li prázdná, její uložení samo přiřadí ve frontě obchodní partnery všem dokladům se
   spočtenými IČO a DIČ. Zkouška v dalším kroku pak už nemá smysl; pokračujte krokem 4.
3. **Zkouška na třech dokladech** (například faktura s IČO dodavatele v poli, faktura jen s naším IČO v poli
   a dodavatelem v textu přílohy, objednávka bez IČO):

   ```bash
   php artisan contexico:link-documents --all --document=<id> --document=<id> --document=<id>
   ```

   V detailu těchto dokladů porovnejte panel **Obchodní partner** (jméno nebo IČO, „podle dokladu“, „Doklad obchodního
   partnera neuvádí.“) s tím, co doklad skutečně uvádí, a s řádkem „Obchodní partner podle dokladu“ u Souvisejících
   dokladů. Zkouška u těchto tří dokladů přepočítá i čísla, vazby a jejich kontrolu souladu. Navíc založí obchodní
   partnery schváleným zapamatovaným jménům; dokud nemají doklady, vidí je jen správce.
4. **Zbytek archivu:**

   ```bash
   php artisan contexico:link-documents
   ```

   Bez voleb (`--missing`) vezme doklady, jejichž obchodní partneři se ještě nepočítali — po aktualizaci tedy **všechny
   doklady** kromě tří ze zkoušky. **Pozor:** příkaz u každého z nich stejnou službou jako detail přepočítá i **čísla
   dokladů**, IČO a DIČ (s novými štítky, z uloženého textu příloh, OCR se znovu nespouští), **automatické vazby**
   a jejich kontrolu souladu. Automatická vazba tak může vzniknout nebo zaniknout a vazba s jiným obchodním partnerem
   může dostat označení k ověření. Ruční vazby a ručně vybraní obchodní partneři zůstanou. Příkaz je idempotentní a lze
   ho kdykoli zopakovat.
5. **Kontrola:** na stránce **Obchodní partneři** projděte jména (štítek **Návrh jména — potvrdit**) a firmy, které
   jsou tam dvakrát (typicky zahraniční firma podle Company No a podle VAT) — sloučí je správce ([Sloučení a čísla
   firem](#sloučení-a-čísla-firem)).

### Aktualizace na 0.23

Verze 0.23.0 přidává [Filtry seznamu Dokumenty](#filtry-seznamu-dokumenty) a v AI modulu [Asistenta
filtrů](#asistent-filtrů). **Nemá migraci databáze**; jako po každé aktualizaci `php artisan queue:restart` (krok 4).

- **AI modul:** nový `manifest.json` (schopnost a přepínač Asistent filtrů) Contexico převezme do 5 minut nebo po
  **Obnovit seznam** v Administraci → Moduly. Asistent zůstane vypnutý, dokud ho v Nastavení modulu nezapnete. Kdo má
  modul jako vlastní kopii adresáře, zkopíruje do ní nový `manifest.json` (a schválí případné nové požadavky).
- **Výchozí denní limity AI modulu pro cloud skončily:** cloudový model nemá ve výchozím stavu denní limit požadavků
  ani tokenů (hodinový limit 30 požadavků zůstává). Kdo denní limity nenastavil sám a chce je dál, nastaví v Nastavení
  modulu **Nejvýše požadavků za den** a **Nejvýše tokenů za den** (dřívější výchozí hodnoty byly 200 a 1 000 000).
- **Seznam Dokumenty:** obchodní partner spolu s typem, který partnery nesleduje, ukáže hlášku místo prázdného seznamu.
- Nové volitelné proměnné `.env`: `FILTER_FIELDS_PER_MINUTE` (výchozí 60) a `FILTER_ASSISTANT_PER_MINUTE` (výchozí 10).

### Aktualizace na 0.25

Verze 0.25.0 přidává v AI modulu [AI u dokladu](#ai-u-dokladu) — souhrn a otázky nad jedním otevřeným dokladem.
**Nemá migraci databáze**; jako po každé aktualizaci `php artisan queue:restart` (krok 4).

- **AI modul:** nový `manifest.json` (schopnost a přepínač AI u dokladu, nové nápovědy vyloučených oddělení a typů
  a potvrzení cloudu) Contexico převezme do 5 minut nebo po **Obnovit seznam** v Administraci → Moduly. Oprávnění ani
  události nepřidává, nové schválení proto nepotřebuje. AI u dokladu zůstane vypnutá, dokud ji v Nastavení modulu
  nezapnete. Kdo má modul jako vlastní kopii adresáře, zkopíruje do ní nový `manifest.json`.
- **Potvrzení cloudu** má nový popisek („Rozumím, že text příchozích položek i dokladů jde poskytovateli mimo moji
  síť“); uložené potvrzení platí dál. Než AI u dokladu s cloudovým modelem zapnete, rozhodněte, zda smí text
  založených dokladů k poskytovateli ([Kam jdou data](#kam-jdou-data)).
- Nová volitelná proměnná `.env`: `DOCUMENT_ASSISTANT_PER_MINUTE` (výchozí 10 dotazů AI u dokladu za minutu na
  uživatele); v `.env` modulu `AI_DOCUMENT_ASSISTANT` (výchozí `0`).
- **nginx:** Contexico čeká na odpověď AI u dokladu až 60 s. Vzor [Webový server](#webový-server-nginx-a-php-fpm)
  má `fastcgi_read_timeout 120`; máte-li nižší hodnotu (výchozí v nginx je 60 s), zvyšte ji nad 60 s.

### Aktualizace na 0.26

Verze 0.26.0 přidává [Moje filtry](#moje-filtry) — osobní uložené filtry seznamu Dokumenty. **Má migraci databáze:**
`php artisan migrate --force` (krok 4) vytvoří novou prázdnou tabulku `document_filters`; dosavadní tabulky a data
nemění. Před aktualizací proto **zálohujte databázi** (krok 1); když migrace selže, postupujte podle [Když selže
migrace](#když-selže-migrace). Jako po každé aktualizaci `php artisan queue:restart` (krok 4).

- V `.env` nepřibyla žádná proměnná; limit 30 filtrů na uživatele je pevný v kódu.
- Moduly a jejich manifesty se nemění, nové schválení nepotřebují.
- Kdo zálohuje jen vybrané tabulky, přidá `document_filters` — jsou v ní osobní filtry uživatelů.

### Aktualizace na 0.27

Verze 0.27.0 čte text dokumentů **DOCX, XLSX, PPTX, ODT, ODS a ODP** a přijímá jako přílohy i PPTX, ODT, ODS a ODP
([Text dokumentů Office](#text-dokumentů-office)). **Nemá migraci databáze.** Nová úloha ani fronta nevzniká, text
čte stávající fronta.

1. **Rozšíření `zip`:** před aktualizací nebo hned po ní nainstalujte `sudo apt install php8.3-zip` (rozšíření
   `xmlreader` je v balíku `php8.3-xml` z [Požadavků](#požadavky)). Potom restartujte **PHP-FPM**
   (`sudo systemctl restart php8.3-fpm`; vývojový webový server ze [Služeb při startu](#služby-při-startu) vypněte
   a zapněte) a **frontu** (`php artisan queue:restart`, krok 4) — běžící procesy nové rozšíření ani nový kód samy
   nenačtou. Že ho načetlo PHP příkazové řádky, ukáže `php artisan contexico:doctor`,
   že ho načetlo i PHP-FPM, ukáže Administrace → **Stav systému** (řádek „PHP webového serveru má rozšíření pro text
   Office (zip, xmlreader).“); Administrace → **Indexace** pak nemá varování o PHP pro text Office. Na serveru
   s více verzemi PHP nastavte `PHP_CLI_BIN` (nová nepovinná proměnná, viz
   [Text dokumentů Office](#text-dokumentů-office)). Bez rozšíření Contexico funguje dál, text Office se ale nečte
   a soubory, které se poznají až nahlédnutím do balíku, se odmítnou jako dřív.
2. **`DOCUMENTS_ALLOWED_TYPES`:** výchozí seznam je nově `pdf,docx,xlsx,pptx,odt,ods,odp,png,jpg,txt`. Máte-li
   v `.env` vlastní řádek `DOCUMENTS_ALLOWED_TYPES`, doplňte do něj nové typy (`pptx,odt,ods,odp`), nebo řádek
   smažte — jinak se PPTX, ODT, ODS a ODP dál nepřijmou. Po změně `.env` `php artisan config:cache`.
3. **Text starších souborů Office:** přílohy DOCX a XLSX nahrané před 0.27 a položky Příchozích ve stavu Nová mají
   text přeskočený a samy se nedoplní; kolik jich je, ukáže poznámka v Administrace → Indexace. Jde o hromadnou změnu
   odvozených údajů (doklady, metadata ani pole se nemění), proto:
   1. **Záloha** (krok 1 výše).
   2. **Zkouška na třech souborech:** `php artisan contexico:index-files --skipped --limit=3` vezme tři nejdřív
      nahrané přílohy Office (přílohy jdou před položkami Příchozích). Po zpracování fronty ukáže Indexace o tři
      přílohy „Zpracováno“ víc a „Přeskočeno“ méně, poznámka o tři přílohy méně a žádná z nich není mezi
      neúspěšnými. Stejný výsledek dá tlačítko **Znovu zpracovat** v detailu dokladu, kterým můžete vyzkoušet
      i konkrétní přílohu.
   3. **Zbytek:** `php artisan contexico:index-files --skipped`. Příkaz vypíše počet zařazených příloh a položek
      Příchozích; druhé spuštění už nic nezařadí. Podrobnosti v [Text dokumentů Office](#text-dokumentů-office).

   **AI modul a webhooky:** se zapnutým AI modulem jde text doplněných položek Příchozích modelu — modul je zpracuje
   jako nové; s cloudovým modelem text odejde poskytovateli a stojí tokeny ([Kam jdou data](#kam-jdou-data)). Přílohy
   jdou první, takže `--limit` rovný počtu příloh z poznámky v Indexaci doplní jen přílohy. Každá doplněná příloha
   pošle modulům s oprávněním `documents:read` webhook `file.text_extracted` (jen čísla dokladu a přílohy, ne text).
4. **Změny chování, které stojí za kontrolu:**
   - Obrácená podmínka pravidla na text („neobsahuje (obrácená podmínka)“) u položek DOCX a XLSX v Příchozích dřív
     platila vždy, protože položka neměla text; nově se vyhodnotí nad skutečným textem. Projděte pravidla s obrácenou
     podmínkou.
   - Doklady s přílohami DOCX a XLSX (a nových typů) se nově objeví ve výsledcích hledání, v Propojení (čísla dokladů
     z textu příloh) a u obchodních partnerů (IČO a DIČ z dokumentu Word nebo sešitu) a mohou dostat data dokladu
     z textu. U starších příloh až po kroku 3.
   - Soubory `.docx`, `.xlsx` a `.pptx` chráněné heslem a staré soubory Office přejmenované na tyto přípony se
     nepřijímají s novou hláškou (v importu kód `protected_or_legacy`); `.doc`, `.xls` a `.ppt` dál „Tento typ souboru
     není povolen.“
   - Soubory, které import dřív odmítl (PPTX, ODT, ODS, ODP, soubory Office z Wordu pro Mac), se samy nevrátí —
     postup je v [Adresář příchozích (import)](#adresář-příchozích-import), bod Při selhání.
   - Text chyby `too_large` je obecný: „soubor je příliš velký nebo složitý na přečtení“ (dřív „obrázek je příliš
     velký“).
   - Stav systému má dvě nové kontroly: rozšíření PHP pro text Office (varování, `contexico:install` kvůli němu
     nezastaví) a `prlimit` pro čtení textu Office (varování i při vypnutých miniaturách; se zapnutými miniaturami
     zůstane i varování miniatur).
5. Moduly a jejich manifesty se nemění a nové schválení nepotřebují. Modul s oprávněním `inbox:text` dostane nově
   i text položek Office.

### Aktualizace na 0.28

Verze 0.28.0 dělí frontu na **lehké úlohy** a **přílohy** ([Fronta a plánovač](#fronta-a-plánovač)): velká dávka
skenů už nezdrží ruční sken, Propojení, webhooky ani tep fronty a správce v Nastavení zvolí, kolik příloh se
zpracovává současně. **Má jednu malou migraci bez změny tabulek:** `php artisan migrate --force` (krok 4) sama
přesune úlohy příloh (text, OCR, náhledy), které čekají ve frontě, do nové fronty příloh. Na prázdnou frontu proto
před aktualizací čekat nemusíte. Doklady ani jiná data se nemění.

**`php artisan queue:restart` tentokrát nestačí.** Starý worker běží bez `--queue` a po `queue:restart` ho správce
procesů (dohled služeb, systemd, supervisor) spustí znovu **starým příkazem**. Takový worker čte jen lehké úlohy:
přílohy zůstanou „Ve frontě“, zatímco tep fronty svítí zeleně. Podle toho, jak frontu provozujete:

1. **Vestavěné služby** ([Služby při startu](#služby-při-startu)) — restartujte dohled služeb. Nejjednodušší je
   **restart serveru** (dohled spustí položka `@reboot`). Bez restartu serveru, pod uživatelem, pod kterým dohled
   běží (ten, kdo spustil `contexico:services --install`):

   ```bash
   pgrep -af '^[^ ]*php[^ ]* artisan contexico:services'   # číslo procesu (PID) dohledu
   kill -TERM <PID>                                        # dohled zastaví služby a skončí
   while kill -0 <PID> 2>/dev/null; do sleep 1; done       # počkejte, až proces skončí
   cd /var/www/contexico && setsid -f php artisan contexico:services >> storage/logs/services.log 2>&1 < /dev/null
   ```

   **Signál patří procesu `php`.** Položka `@reboot` spouští dohled přes obal `/bin/sh -c cd … && php artisan
   contexico:services …`. Vzor `pgrep` výše vypíše jen řádek `php`. Kdybyste poslali signál obalu `/bin/sh`, dohled
   poběží dál se starými příkazy a nový dohled narazí na jeho zámek.

   **Počkejte, až starý dohled skončí.** Zastavuje služby jednu po druhé a může to trvat přes minutu. Nový dohled
   spuštěný dřív narazí na zámek starého, vypíše „The supervisor already runs.“ a hned skončí. Nový dohled spustí
   worker lehkých úloh i workery příloh sám. V **Nastavení → Služby při startu** pak u Fronty úloh uvidíte „běží:
   lehké úlohy 1, přílohy N“ a žádné varování o starším dohledu.
2. **systemd** — upravte `contexico-queue.service` (`ExecStart` s `--queue=default --name=default`, nové řádky
   `KillMode=mixed`, `TimeoutStopSec=340`, případně `CPUWeight=20`) a přidejte šablonu `contexico-extraction@.service`
   (obojí podle vzoru ve [Frontě a plánovači](#fronta-a-plánovač)). Potom:

   ```bash
   sudo systemctl daemon-reload
   sudo systemctl restart contexico-queue
   sudo systemctl enable --now contexico-extraction@1   # další workery příloh: @2, @3, @4
   ```

   V Nastavení → Služby při startu zvolte u Souběžně zpracovávaných příloh stejné číslo, kolik workerů příloh běží.
3. **supervisor** — v `[program:contexico-queue]` doplňte `--queue=default --name=default` a přidejte program
   `[program:contexico-extraction]` (vzor ve [Frontě a plánovači](#fronta-a-plánovač)). Potom `sudo supervisorctl
   reread` a `sudo supervisorctl update` (restartuje změněný program a spustí nový). V Nastavení zvolte stejné číslo,
   jako je `numprocs`.
4. **Ručně spuštěná fronta a vývoj** — vedle `queue:work` (bez `--queue` čte jen lehké úlohy) spusťte aspoň jeden
   `php artisan queue:work --queue=extraction --name=extraction-1 --timeout=330 --tries=3`; vývojový
   `queue:listen` spouštějte s `--queue=default,extraction`. `composer dev` to dělá sám.

**Kontrola:** Administrace → **Stav systému** má sekci **Fronty** s řádky Lehké úlohy a Přílohy a kontroly „Fronta
příloh“ a „Dohled služeb“ jsou v pořádku; po první zpracované příloze ukáže řádek Přílohy „poslední začala HH:MM“.
`php artisan contexico:doctor` ukáže totéž. Varování znamenají:

- „Dohled služeb běží se starší verzí, která nezná nové volby fronty.“ — dohled služeb se po aktualizaci
  nerestartoval (bod 1).
- „Fronta příloh stojí: … déle než 10 minut a žádná nezačala.“ — žádný worker příloh neběží (body 1–4).

**Úloha přílohy, kterou starý worker právě zpracovával,** se nepřesouvá. Doběhne-li před restartem, nic se neděje.
Když ji restart přeruší, zůstane ve frontě lehkých úloh a po `retry_after` (400 s) ji jednou zpracuje worker lehkých
úloh; lehké úlohy po tu dobu (nejvýš asi 5,5 minuty) počkají.

**Změny chování, které stojí za kontrolu:**

- **Souběžné zpracování příloh** podle volby **Souběžně zpracovávané přílohy** (Nastavení → Služby při startu),
  výchozí je **Automaticky** — podle procesorů a dostupné paměti serveru 1 až 4 ([Služby při startu](#služby-při-startu)).
  Pod vestavěnými službami tak po aktualizaci běží o jeden až čtyři procesy víc než dřív (nečinný worker zabere asi
  58 MB). Na malém nebo vytíženém serveru zvolte pevně 1.
- **`retry_after` je 400 s místo 90 s:** úloha přerušená pádem workeru (výpadek proudu, nedostatek paměti, `kill -9`)
  se vrátí do fronty až po zhruba 7 minutách, zato druhý worker nikdy nepřevezme OCR, které ještě běží. Se zvýšeným
  `EXTRACTION_TIMEOUT_SECONDS` hodnota naroste sama.
- **Priorita:** workery fronty běží s nižší prioritou (`nice 5`), OCR, převod stránek a náhledy ještě o 10 níž
  a s jedním vláknem; web a databáze mají přednost ([Extrakce textu a OCR](#extrakce-textu-a-ocr)).
- **„Zopakovat neúspěšné úlohy“** vrací úlohy textu, OCR a náhledů vždy do fronty příloh, i když selhaly před 0.28
  ve frontě lehkých úloh.
- **`DB_QUEUE` se už nečte** — fronta spojení je vždy `default`; máte-li tento řádek v `.env`, smažte ho. Máte-li
  v `.env` **`DB_QUEUE_RETRY_AFTER`**, smažte ho, nebo ho nastavte nad 400: nižší hodnota by dvěma workerům příloh
  dovolila zpracovat dlouhé OCR dvakrát.
- **Stav systému** má sekci Fronty a dvě nové kontroly (Fronta příloh, Dohled služeb), nanejvýš varování;
  `contexico:install` kvůli nim nezastaví ([Stav systému a indexace](#stav-systému-a-indexace)).
- S **`EXTRACTION_TIMEOUT_SECONDS` nad zhruba 570 s** se během velmi dlouhého skenu může na chvíli ukázat varování
  „Fronta příloh stojí“, i když worker přílohu zpracovává (hranice 10 minut se s limitem nemění). Zmizí, jakmile
  začne další příloha.
- **Data dokladu pro hledání podle data** se nově přepočítávají až po uložení se zámkem dokladu, takže je souběžné
  uložení (dvě přílohy jednoho dokladu, nebo doklad a text jeho přílohy) neztratí ([Hledání](#hledání)). Data, o která
  souběh před 0.28 vzácně připravil doklad uložený ve stejné chvíli, kdy fronta ukládala text jeho přílohy, doplní
  jednou `php artisan contexico:index-files --dates` (nepovinné; idempotentní a bez výpadku).
- V `.env` nepřibyla žádná proměnná; volba počtu je v Administraci. Moduly a jejich manifesty se nemění.

### Aktualizace na 0.29

Verze 0.29.0 přidává [Kontrolu archivu](#kontrola-archivu): noční hlídání souborů příloh, osiřelých souborů, náhledů,
originálů příchozích a textu pro hledání, oddíl ve Stavu systému a srozumitelnou hlášku u chybějícího souboru. **Má
jednu migraci:** `php artisan migrate --force` (krok 4) založí dvě nové tabulky (`archive_check_runs`,
`archive_check_findings`), přidá do `document_files` a `inbox_items` prázdný sloupec `verified_at` a index na
`inbox_items.storage_key`. Doklady, přílohy ani položky se nemění. Před aktualizací proto **zálohujte databázi**
(krok 1); když migrace selže, postupujte podle [Když selže migrace](#když-selže-migrace).

- **Stačí `php artisan queue:restart`** (krok 4). Dohled služeb restart nepotřebuje a jednotky systemd ani programy
  supervisoru se nemění. Noční kontrolu spouští plánovač a její dávky zpracuje worker příloh; obojí už běží.
- **Noční kontrola je po aktualizaci zapnutá**, ve 03:30 v časovém pásmu serveru. První noc projde lehkou kontrolou
  celý archiv a ověří obsah prvních souborů do nočního množství (Automaticky 1/30 archivu, nejméně 2 GB). Žádný soubor
  ještě není ověřený, takže obsah celého archivu se projde zhruba za měsíc. Vypnout ji nebo změnit čas a množství jde
  v Administrace → Nastavení → Noční kontrola archivu ([Noční kontrola archivu](#noční-kontrola-archivu)).
- **Doporučení:** po aktualizaci jednou ručně `sudo -u www-data php artisan contexico:archive-check --limit=0`
  (rychlá, bez ověřování obsahu). Hned uvidíte stav archivu a řádek Archiv ve Stavu systému.
- **První kontrola může ukázat osiřelé soubory**, např. po dřívější obnově, po ruční kopii do úložiště, nebo když se
  na této instanci spouštěly testy. Nejdřív je projděte (`--list-orphans`), potom použijte
  [karanténu](#karanténa-osiřelých-souborů). Dokud v úložišti jsou, ukazuje řádek Archiv varování.
- **`contexico:doctor` může poprvé skončit kódem 1 kvůli archivu**, když kontrola najde chybu (chybějící, zkrácený
  nebo změněný soubor). Hlídáte-li server tímto kódem, počítejte s tím. Postup je v [Co dělat, když kontrola něco
  najde](#co-dělat-když-kontrola-něco-najde).
- **Miniatury patří do záloh:** přidejte do zálohy adresář `storage/app/thumbnails` ([Co zálohovat](#co-zálohovat)).
  Po obnově bez něj kontrola ukáže u každé přílohy s náhledem „Chybí obrázek náhledu“ a náhledy pak vytvoří
  `php artisan contexico:thumbnails --missing`.
- **Chybějící soubor:** stažení a náhled (v detailu dokladu, na kartě dokladu i v Příchozích) ukážou „Soubor přílohy
  v úložišti chybí. Obraťte se na správce.“ místo surové odpovědi serveru. Vnitřní API odpoví 410
  `{"message": "The stored file is missing.", "code": "file_missing"}` (dřív 503); skutečný výpadek úložiště zůstává 503.
  Chybějící soubor se už nezapisuje do logu při každém kliknutí.
- **Pro integrátory externího API:** stažení chybějícího souboru vrátí **410** s kódem `file_missing` ve standardní
  obálce `{"error": {"code", "message"}}`. Výpadek úložiště vrací na každé trase (i při nahrání souboru) **503**
  s kódem `storage_unavailable` ve standardní obálce (dřív `{"message": …}` bez obálky). Modul, který 503 opakuje, má
  410 brát jako konečnou chybu ([`modules.cs.md`](modules.cs.md)).
- **Indexace:** nový kód chyby `file_missing` („soubor v úložišti chybí“) přijde hned při prvním pokusu. „Zopakovat
  neúspěšné“ a `contexico:index-files` takové přílohy přeskočí, dokud soubor chybí. Přílohy, které dřív kvůli
  chybějícímu souboru skončily „neočekávaná chyba“, dostanou `file_missing` při dalším opakování.
- **Fronta příloh nese i dávky kontroly archivu.** Během kontroly proto řádek Přílohy v sekci Fronty ukazuje
  i dávku (běžně nejvýš jednu čekající a jednu zpracovávanou).
- V `.env` nepřibyla žádná proměnná. Moduly a jejich manifesty se nemění. Nové tabulky obsahují jen výsledky kontrol.

### Aktualizace na 0.30

Verze 0.30.0 přidává [Import z e-mailu](#import-z-e-mailu): přílohy zpráv z e-mailových schránek přicházejí do
Příchozích i s odesílatelem a předmětem a pravidla zatřídění mají nové zdroje Odesílatel, Předmět a Schránka. **Má
jednu migraci:** `php artisan migrate --force` (krok 4) založí dvě nové tabulky (`mail_accounts`, `mail_messages`)
a přidá do `inbox_items` sloupec `source_kind` s výchozí hodnotou `folder`, sedm prázdných sloupců údajů zprávy
a index. **Nic se nepřevádí:** existující položky jsou položky ze sledovaného adresáře; doklady, přílohy ani položky
se nemění.

- **Před aktualizací zálohujte databázi a `.env` s `APP_KEY`** (krok 1). Od 0.30 chrání `APP_KEY` i hesla
  e-mailových schránek ([Co zálohovat](#co-zálohovat)). Když migrace selže,
  postupujte podle [Když selže migrace](#když-selže-migrace).
- `composer install` (krok 3) nainstaluje knihovnu pro IMAP `directorytree/imapengine` a jejích šest závislostí.
  Nové rozšíření PHP není potřeba.
- **Stačí `php artisan queue:restart`** (krok 4); mění se převzetí do Příchozích a pravidla, která běží ve frontě.
  Dohled služeb restart nepotřebuje a jednotky systemd ani programy supervisoru se nemění.
- **Plánovač musí běžet:** schránky stahuje plánovač každou minutu (`contexico:mail-fetch`), ne fronta.
  `schedule:work` i cron se `schedule:run` si nový plán načtou samy.
- **Po aktualizaci žádná schránka není** a nic se nestahuje, dokud ji správce nepřidá a nezapne. Řádek E-mailové
  schránky ve Stavu systému je v pořádku („Žádná e-mailová schránka.“). Postup pro Gmail, Seznam a vlastní server je
  v kapitole Import z e-mailu.
- **Soukromí:** Contexico se nově spojuje ven i tehdy, když správce přidá e-mailovou schránku. Spojení vede k jejímu
  poštovnímu serveru ([Soukromí a odchozí komunikace](#soukromí-a-odchozí-komunikace), [Soukromí e-mailových
  schránek](#soukromí-e-mailových-schránek)).
  Bez schránky se nic nemění.
- **Zálohy:** přílohy z e-mailu mají jedinou kopii v úložišti příloh, které už zálohujete. Archiv originálů jako
  u adresáře nemají ([Co zálohovat](#co-zálohovat)).
- **Administrace → Import** má nadpis „Import do Příchozích“ a tři části: Sledovaný adresář, E-mailové schránky
  a Položky Příchozích. Počty a Neúspěšné položky platí pro oba zdroje; seznam má sloupec Zdroj. Hláška vypnutého
  adresáře zní „Import z adresáře je vypnutý. …“.
- **Pro integrátory externího API:** seznam a detail Příchozích mají nepovinné `source: {kind}` (`folder` nebo
  `mail`). Odesílatel, předmět ani schránka se modulům nikdy nevracejí. Webhooky se nemění ([`modules.cs.md`](modules.cs.md)).
- Existující pravidla zatřídění fungují beze změny.
- V `.env` nepřibyla žádná proměnná. Moduly a jejich manifesty se nemění.

### Aktualizace na 0.31

Verze 0.31.0 přidává [Hromadné změny](#hromadné-změny) v seznamu Dokumenty a odebírá připojení e-mailové schránky
Microsoft 365 jako registrované aplikace ([Microsoft 365 a Exchange Online](#microsoft-365-a-exchange-online)). **Má dvě
migrace** (`php artisan migrate --force`, krok 4). Před aktualizací proto **zálohujte databázi** (krok 1); když migrace
selže, postupujte podle [Když selže migrace](#když-selže-migrace).

- **Hromadné změny:** první migrace založí dvě prázdné tabulky (`document_batches`, `document_batch_items`). Nic se
  nepřevádí; doklady, přílohy ani položky se nemění.
- **Microsoft 365:** druhá migrace každou schránku s přihlášením Microsoft 365 vypne, smaže u ní tajemství klienta
  a skryje ji stejně jako schránku, kterou správce smazal (dřív smazaná si ponechá den smazání). Její evidence zpráv,
  položky Příchozích s odesílatelem a předmětem i audit zůstávají; položky, které se z ní právě přebíraly, skončí chybou
  „Zprávu už nešlo dočíst.“ Potom odebere sloupce `tenant_id`, `client_id` a `secret_expires_on`. Schránky s heslem se
  nemění. Schránku Microsoft 365 po aktualizaci připojit nejde; jednodušší přihlášení u Microsoftu přinesla verze 0.33. Contexico se už
  nespojuje s `login.microsoftonline.com` a varování před koncem platnosti tajemství klienta ze Stavu systému
  i z `contexico:doctor` zmizí. Starší záznamy auditu Vyzkoušet připojení u schránky Microsoft 365 ukážou místo textu
  chyby jen její kód (`m365_…`).
- **Stačí `php artisan queue:restart`** (krok 4): velké hromadné změny zpracovává nová úloha fronty lehkých úloh, kterou
  worker spuštěný se starým kódem nezná. Dohled služeb restart nepotřebuje a jednotky systemd ani programy supervisoru
  se nemění — žádná nová fronta ani worker.
- **Limit:** bez nastavení smí jedna hromadná změna mít nejvýš 500 dokladů. Změní ho správce v Administrace → Nastavení
  → Hromadné změny (1–1 000, [Nastavení aplikace](#nastavení-aplikace)).
- **Historie dokladu:** události dokladů z hromadné změny mají štítek „Hromadná změna“ (u vrácení „Vrácení hromadné
  změny“); událost celé změny vidí jen správce v Administrace → Audit ([Audit](#audit)).
- **Moduly** s odběrem `document.updated` dostanou při hromadné změně oddělení nebo hodnoty pole jednu událost za každý
  změněný doklad, tedy až stovky najednou. Modul, který odpovídá pomalu, zdrží frontu lehkých úloh i hromadnou změnu
  ([Hromadné změny a moduly](#hromadné-změny-a-moduly), [`modules.cs.md`](modules.cs.md)). Externí API se nemění.
- V `.env` nepřibyla žádná proměnná a žádný balík. Moduly a jejich manifesty se nemění.

### Aktualizace na 0.32

Verze 0.32.0 přidává [Nahrávání příloh](#nahrávání-příloh) přetažením do vyznačeného pole, vložením klávesami Ctrl+V
a se seznamem před nahráním, v detailu dokladu i ve formuláři nového dokladu. Mění se jen stránky v prohlížeči.

- **Bez migrace** a bez nové tabulky. Doklady, přílohy ani položky Příchozích se nemění.
- V `.env` nepřibyla žádná proměnná a žádný balík. Limity příloh (`DOCUMENTS_MAX_FILES`, `DOCUMENTS_MAX_FILE_SIZE_KB`,
  `DOCUMENTS_UPLOADS_PER_MINUTE`) i jejich výchozí hodnoty zůstávají.
- Stačí obvyklý postup [aktualizace](#aktualizace). Fronta, plánovač ani dohled služeb restart nepotřebují; nová úloha
  fronty ani worker nepřibyl.
- Externí API, webhooky a moduly se nemění.

### Aktualizace na 0.32.1

Opravná verze 0.32.1 zavírá únik názvů: uživatel, jehož role typ dokladu nepovoluje, se už z chybových hlášek seznamu
Dokumenty, hromadných změn, založení dokladu ani z detailu typu nedozví název typu, jeho polí a voleb, ani to, zda typ
s daným číslem existuje. Správce a typy v roli se chovají jako dřív. Detail typu dál otevře i účastník dokladu toho typu
(autor nebo schvalovatel), aby šel doklad zobrazit.

- **Dvě migrace:** rozšíří sloupec `name_key` u skupin dokladů (40 → 200) a u rolí (60 → 300). Dlouhé názvy skupin
  a rolí v azbuce a jiných písmech se dřív nedaly uložit (chyba 500), teď se uloží. Data se nepřevádějí. Před
  aktualizací zálohujte databázi a spusťte `php artisan migrate --force`.
- V `.env` nepřibyla žádná proměnná a žádný balík. Laravel se aktualizuje na 13.45 (bezpečnostní oprava
  CVE-2026-142611); nainstaluje ho `composer install` z kroku 3 postupu aktualizace. Kromě `queue:restart` z kroku 4
  není potřeba nic restartovat (plánovač ani dohled služeb).
- Externí API, webhooky a moduly se nemění.

### Aktualizace na 0.32.2

Opravná verze 0.32.2 zavírá stejný únik v Příchozích: zpracovatel příchozích se z návrhů polí, souvisejících dokladů
ani z poznámky modulu u položky nedozví klíče a názvy polí typu, který jeho role nepovoluje, ani to, zda typ s daným
číslem existuje (podrobnosti v [Příchozí a role](#příchozí-a-role)). Správce a typy v roli se chovají jako dřív.

- Žádná migrace, nová proměnná v `.env` ani balík. Stačí obecný postup aktualizace.
- Externí API, webhooky a moduly se nemění.

### Aktualizace na 0.32.3

Opravná verze 0.32.3 odstraňuje výpadek v noci přechodu na letní čas. Na serveru v časovém pásmu, které střídá zimní
a letní čas (např. Europe/Prague), se v poslední březnovou neděli mezi 04:00 a 04:59 letního času (02:00–02:59 UTC)
nedalo přihlásit, webové rozhraní i API vracely chybu 500 a neuložil se žádný doklad, schválení, záznam auditu ani
stažená pošta. Poprvé by to nastalo 28. 3. 2027. Ze stejného důvodu se neimportoval e-mail, jehož datum padlo do této
hodiny libovolného roku. Server v UTC se to netýkalo.

- **Jedna migrace změní typ časových sloupců:** všech 145 časových sloupců (`created_at`, `updated_at` a další) se
  z typu TIMESTAMP, který databáze přepočítává podle pásma serveru, změní na DATETIME. Hodnoty zůstanou přesně takové,
  jak je aplikace zapsala (v UTC), takže v aplikaci, externím API ani exportech se nic nezmění. Migrace přestaví každou
  tabulku s časem, doba proto závisí na velikosti databáze: kopie vývojové instance (37 000 záznamů auditu) 4 s,
  zkušební archiv s 10 000 doklady a 30 000 texty příloh (154 MB textů) 70 s.
- **Před aktualizací zálohujte databázi** (krok 1 [postupu aktualizace](#aktualizace)). Migrace se nevrací; návrat na
  předchozí verzi znamená obnovu zálohy.
- **Volné místo:** tabulka se při převodu kopíruje, na disku databáze proto musí být volné místo aspoň takové, jako je
  největší tabulka (obvykle texty příloh nebo záznamy auditu). Když místo dojde, migrace skončí chybou a nepřevedená
  tabulka zůstane, jak byla; uvolněte místo a spusťte `php artisan migrate --force` znovu, převedené tabulky se
  přeskočí.
- **Tabulka v používání:** běžící fronta a plánovač převodu nevadí, jen ho mohou zdržet. Kdyby migrace skončila
  hláškou „the table … is in use“ (na každou tabulku čeká nejvýš 60 s), zastavte workery fronty, plánovač a dohled
  služeb, spusťte migraci znovu a služby zase spusťte.
- **Záloha pořízená před 0.32.3:** obnovte ji na serveru se stejným časovým pásmem, jaké měl zálohovaný server, a teprve
  pak spusťte migraci ([Obnova ze zálohy](#obnova-ze-zálohy)); jinak se časy posunou o rozdíl pásem.
- V `.env` nepřibyla žádná proměnná a žádný balík. Kromě `queue:restart` z kroku 4 není potřeba nic restartovat.
  Externí API, webhooky a moduly se nemění.

### Aktualizace na 0.33

Verze 0.33.0 přidává připojení e-mailové schránky **Microsoft 365 přihlášením u Microsoftu**, bez PowerShellu a bez
hesla v Contexicu, i pro sdílenou schránku ([Microsoft 365 a Exchange Online](#microsoft-365-a-exchange-online)).
Správci navíc ukáže na Přehledu kartu, když některá zapnutá schránka nestahuje poštu. V Příchozích odznak u navržené
hodnoty pole nově říká, zda ji našlo pravidlo pro pole, nebo modul ([Příchozí položky](#příchozí-položky)), a AI
modul přijme částku s dovětkem o DPH. AI modul s Anthropicem může u Příchozích poslat modelu celý text dlouhé
smlouvy (až 100 000 znaků) a s Ollamou posílá velikost okna i u návrhů polí.

- **Jedna migrace** (`php artisan migrate --force`, krok 4) přidá na konec tabulky `mail_accounts` čtyři prázdné
  sloupce (`ms_client_id`, `ms_tenant`, `ms_account`, `ms_connected_at`). Nic se nepřevádí, schránky s heslem
  se nemění a stahují dál. Před aktualizací zálohujte databázi (krok 1); když migrace selže, postupujte podle [Když
  selže migrace](#když-selže-migrace).
- **Nic se nenastavuje.** V `.env` nepřibyla žádná proměnná pro provoz a žádný balík. Kromě `queue:restart` z kroku 4
  není potřeba nic restartovat (plánovač ani dohled služeb); nová úloha fronty ani worker nepřibyl. Výjimkou je
  AI modul: restart workeru a nová kopie manifestu, viz další body.
- **AI modul:** nová verze modulu přijme částku s dovětkem o dani („125 000 Kč bez DPH“) a „DPH“ ani „VAT“ už
  nebere jako měnu ([Jak se chrání před chybami modelu](#jak-se-chrání-před-chybami-modelu)), dá modelu delší text
  a s Ollamou posílá okno i u návrhů polí (body níže). Běžící `bin/ai-suggest worker` používá kód načtený při svém
  startu, proto ho po aktualizaci restartujte: ve [Službách při startu](#služby-při-startu) službu workeru (podle
  README modulu „AI modul — zpracování návrhů“) vypněte a zapněte, u jednotek z `install-user-services`
  `systemctl --user restart ai-suggest-worker.service`, u systémové jednotky
  `sudo systemctl restart ai-suggest-worker.service`, u supervisoru `supervisorctl restart ai-suggest-worker`.
  Rozpracovaná úloha se neztratí: worker ji dokončí, nebo se po přerušení vrátí do fronty. `serve` restart
  nepotřebuje a `.env` modulu ani uložené nastavení se nemění; **mění se ale `manifest.json`** (další bod).
- **AI modul, nová kopie `manifest.json`:** pole **Nejvýše znaků textu pro model** nemá v novém manifestu výchozí
  hodnotu 12 000 a má nápovědu a rozsah 2 000–100 000; nic jiného se proti manifestu z 0.25 až 0.32 nemění. Contexico
  čte manifest z kopie v `MODULES_PATH` ([Texty modulů v angličtině](#texty-modulů-v-angličtině)): je-li tam AI modul
  jako kopie, zkopírujte `modules/ai-suggest/manifest.json` znovu do jeho adresáře v `MODULES_PATH`. Contexico novou
  kopii přečte do 5 minut nebo po „Obnovit seznam“ v Administrace → Moduly. Oprávnění, události ani adresa se
  nemění, nové schválení není potřeba; jen pokud jste v kopii změnili `webhook_url`, přeneste změnu i do nové kopie.
  Se starou kopií ukazuje Administrace pole dál s 12 000, bez nápovědy a rozsahu, Uložit nastavení tam 12 000
  zapíše a výchozí hodnota podle konektoru neplatí.
- **AI modul, pole Nejvýše znaků textu pro model (ruční krok):** prázdné pole nově znamená výchozí hodnotu podle
  konektoru — Anthropic 100 000 znaků, Ollama a OpenAI-kompatibilní server 12 000; AI u dokladu s prázdným polem dál
  12 000 ([Délka textu a okno modelu podle
  poskytovatele](#délka-textu-a-okno-modelu-podle-poskytovatele)). Kdo v Administraci nastavení AI modulu někdy
  uložil, má v poli uloženo **12 000** (dřívější výchozí hodnota, kterou tlačítko Uložit nastavení zapsalo s ostatními
  poli), pokud ji nezměnil. Aktualizace uložené nastavení nemění: model u Příchozích dál dostane nejvýš 12 000 znaků.
  **Chcete-li s Anthropicem celý text, pole vymažte** a klikněte **Uložit nastavení**; **Ověřit nastavení** pak ukáže
  „Text pro model u Příchozích: nejvýše 100 000 znaků (výchozí pro Anthropic).“ Modul změnu převezme do minuty.
  Předtím zvažte soukromí a náklady: s prázdným polem odchází Anthropicu celý text položky až do 100 000 znaků
  a potvrzení cloudu se znovu nežádá ([Kam jdou data](#kam-jdou-data), [Náklady a limity](#náklady-a-limity)).
  Prázdné pole mají po aktualizaci jen nové instalace a instance nastavené jen z `.env` modulu; u nich s Anthropicem
  platí 100 000 hned.
- **AI modul, hodnota mimo rozsah:** novou hodnotu mimo 2 000–100 000 Administrace neuloží a u pole napíše „Zadejte
  celé číslo od 2 000 do 100 000.“ Starší uložená hodnota mimo rozsah (např. 0) uložení ostatních polí nezablokuje;
  modul ji u Příchozích upraví na nejbližší mez rozsahu: menší zvýší na 2 000, větší sníží na 100 000, 0 znamená
  výchozí hodnotu podle konektoru. `AI_MAX_INPUT_CHARS` v `.env` modulu má dál přednost a u Příchozích se upraví
  stejně.
- **AI modul s Ollamou:** okno `num_ctx` teď dostávají i návrhy polí, takže Ollama potřebuje víc paměti (s výchozími
  12 000 znaky okno 16 384 tokenů místo výchozích 4 096) a na stroji jen s procesorem bývá pro návrhy prakticky
  nepoužitelná (naměřeno na procesoru bez AVX, [Minimální konfigurace pro
  Ollamu](#minimální-konfigurace-pro-ollamu)). OpenAI-kompatibilnímu serveru modul okno neposílá, nastavte ho na
  serveru.
- **Nové odchozí spojení jen po přidání schránky Microsoft 365.** Teprve pak se server Contexica spojuje
  s `login.microsoftonline.com` (port 443, výměna kódu a obnova tokenu před každým stahováním) a s
  `outlook.office365.com` (port 993, pošta); firewall je musí pustit. Bez schránky Microsoft 365 se nic nemění
  ([Soukromí a odchozí komunikace](#soukromí-a-odchozí-komunikace)).
- **Adresa Contexica:** schránku Microsoft 365 jde připojit, jen když `APP_URL` je adresa `https`, na které uživatelé
  Contexico otevírají (nebo `http` na tomto počítači), a jen z této adresy. Za reverzní proxy musí být nastavené
  `TRUSTED_PROXIES`. Po změně `.env` spusťte `php artisan config:cache` ([Adresa Contexica a
  https](#adresa-contexica-a-https)).
- **Karta na Přehledu** platí pro všechny schránky, i s heslem. Správce ji uvidí, když zapnutá schránka nestahuje:
  hned u chyb, které musí vyřešit on, u ostatních po hodině bez úspěšného stažení ([Stav schránky a
  chyby](#stav-schránky-a-chyby)). Schránku, která už před aktualizací dlouho končila chybou, ukáže karta hned
  po aktualizaci.
- **Stav systému a `contexico:doctor`** mají v oblasti E-mailové schránky dvě nové kontroly, obě nejvýš varování: adresu
  přesměrování pro Microsoft 365 (jen když schránka Microsoft 365 existuje; varuje, když `APP_URL` nezačíná https,
  i mimo produkční režim) a zkušební adresy přihlášení `MAIL_MS_TEST_*`, které patří jen na vývojovou instanci.
  `contexico:doctor` kvůli nim nekončí kódem 1.
- **Zálohy:** databáze obsahuje u schránek Microsoft 365 přihlášení (obnovovací token) šifrované `APP_KEY`, jako hesla
  schránek ([API klíče modulů v záloze](#api-klíče-modulů-v-záloze)).
- **Návrat na 0.32.3:** návrat znamená obnovu zálohy z kroku 1. Kdyby se migrace vracela (`php artisan migrate:rollback`
  ještě s kódem 0.33), vypne schránky Microsoft 365 a smaže jejich přihlášení, aby ho starší verze nepoužila jako
  heslo; schránky s heslem se nemění.
- **Pro integrátory API pro správce:** odpověď schránky má nová pole `ms_client_id`, `ms_tenant`, `ms_account`,
  `ms_connected_at`, `connection` a `reconnect_reason`, seznam schránek `meta.redirect_uri`, `meta.redirect_allowed`
  a `meta.app_origin`, úprava `meta.disconnected` a `GET /api/me` správci `meta.mailboxes_failing`. Nové jsou trasy
  `POST /api/admin/mail-accounts/{id}/microsoft/start` a `POST /api/admin/mail-accounts/microsoft/complete` a stránka
  návratu `GET /inbox/import/microsoft`. Externí API a webhooky se nemění; z modulů se mění jen AI modul (body AI
  modul výše). Popis nastavení modulu (`manifest.json`) smí nově mít u číselných polí nepovinné `min` a `max`
  ([`modules.cs.md`](modules.cs.md)) a záznam auditu `inbox.module_suggestion_set` má u návrhu ze zkráceného textu
  `truncated: true`.

### Aktualizace na 0.34

Verze 0.34.0 mění vyloučení v AI modulu a bezpečnostní hlavičku stránek (bez `'unsafe-eval'`, poslední bod).
Pole **Nenavrhovat pro oddělení** a **Nenavrhovat pro typy dokumentů**
v Administrace → Moduly → AI modul → Nastavení jsou teď skutečný filtr i u Příchozích. Je-li některé z nich vyplněné,
Contexico samo nevydá modulu text položky, kterou pravidla zatřídění zařadí do vyloučeného oddělení nebo typu, ani
text položky, kterou pravidla nezatřídí ([Soukromí AI modulu](#soukromí-ai-modulu)). Text takové položky tak
neopustí server ani u cloudového modelu. Dřív ho modul modelu poslal a zahodil až odpověď.

- **Bez migrace.** V `.env` nepřibyla žádná proměnná a žádný balík. Kvůli bezpečnostním opravám se aktualizují
  knihovny Carbon na 3.15.2 (CVE-2026-141398 a CVE-2026-140253), Laravel na 13.46.0, Guzzle na 8.7.0
  a `league/commonmark` na 2.10.12; nainstaluje je `composer install` z kroku 3 postupu aktualizace. Stačí obvyklý
  postup [aktualizace](#aktualizace) s `queue:restart` (krok 4); plánovač ani dohled služeb restart nepotřebují.
  Výjimkou je AI modul: restart workeru a nová kopie manifestu, viz další body.
- **Bez vyloučení se nic nemění.** Obě pole jsou ve výchozím stavu prázdná a AI navrhuje pro všechny položky jako
  dřív. Uložené nastavení aktualizace nemění.
- **S vyloučením dostane AI méně položek.** S vyplněným polem Nenavrhovat pro oddělení dostane AI jen položky, které
  pravidla zatřídění zařadí do povoleného oddělení. S vyplněným polem Nenavrhovat pro typy dokumentů jen položky,
  které pravidla zařadí k povolenému typu. Ostatní položky zůstanou bez návrhu AI a zatřídí je člověk. V Příchozích
  vypadají stejně jako položky, které modul přeskočil dřív; důvod je jen v logu modulu ([Řešení
  problémů](#řešení-problémů)). Do Auditu se odmítnutí nezapisuje.
- **Doporučení:** chcete-li s vyloučením návrhy AI i pro nové položky, nastavte pravidla zatřídění, která je zařadí
  do povoleného oddělení, např. podle schránky nebo odesílatele ([Pravidla zatřídění a pro hodnoty
  polí](#pravidla-zatřídění-a-pro-hodnoty-polí); pravidlo musí mít typ). S lokálním modelem text server neopouští;
  pak vyloučení nenastavujte a AI bude navrhovat pro všechny položky.
- **Vyloučení zadávejte v Administraci.** Hodnoty jen v `.env` modulu (`AI_EXCLUDE_DEPARTMENTS`, `AI_EXCLUDE_TYPES`)
  Contexico nevidí; nová verze AI modulu je uplatní sama stejným pravidlem.
- **AI modul, restart workeru:** nová verze modulu nezatříděnou položku při vyplněném vyloučení přeskočí sama, ještě
  před čtením textu, a odmítnutí Contexicem zapíše jako přeskočenou úlohu, ne jako chybu. Běžící `bin/ai-suggest
  worker` používá kód načtený při svém startu, proto ho po aktualizaci restartujte: ve [Službách při
  startu](#služby-při-startu) službu workeru (podle README modulu „AI modul — zpracování návrhů“) vypněte a zapněte,
  u jednotek z `install-user-services` `systemctl --user restart ai-suggest-worker.service`, u systémové jednotky
  `sudo systemctl restart ai-suggest-worker.service`, u supervisoru `supervisorctl restart ai-suggest-worker`. Starý
  worker by odmítnutou položku zapsal jako selhanou úlohu (`contexico_403`); text by ale nedostal. `serve` restart
  nepotřebuje a `.env` modulu se nemění.
- **AI modul, nová kopie `manifest.json`:** mění se jen nápověda polí Nenavrhovat pro oddělení a Nenavrhovat pro typy
  dokumentů. Je-li AI modul v `MODULES_PATH` jako kopie, zkopírujte `modules/ai-suggest/manifest.json` znovu do jeho
  adresáře v `MODULES_PATH` ([Texty modulů v angličtině](#texty-modulů-v-angličtině)). Contexico novou kopii přečte
  do 5 minut nebo po „Obnovit seznam“ v Administrace → Moduly. Oprávnění, události ani adresa se nemění, nové
  schválení není potřeba; jen pokud jste v kopii změnili `webhook_url`, přeneste změnu i do nové kopie. Filtr platí
  i se starou kopií, ta jen ukazuje starou nápovědu.
- **Doklady se nemění.** Vyloučení platí jen pro text Příchozích a pro [AI u dokladu](#ai-u-dokladu). Na čtení
  dokladů, hledání a příloh jinými moduly se nevztahuje ([Soukromí AI modulu](#soukromí-ai-modulu)).
- **Pro autory modulů:** externí API v1 nově odpoví u textu příchozí položky (`GET /inbox/{id}/text`) a u zápisu
  návrhu (`PUT /inbox/{id}/suggestion`) chybou 403 s kódem `item_excluded` nebo `item_unclassified`. Týká se to jen
  modulu, který v `manifest.json` deklaruje pole `exclude_departments` nebo `exclude_types` a správce je vyplnil
  ([`modules.cs.md`](modules.cs.md)). Modul bez těchto polí (Reporty, ukázkové moduly) dostává text jako dřív. Webhooky se
  nemění.
- **Hlavička CSP bez `'unsafe-eval'`.** Obrazovky běží na CSP buildu Alpine.js (`public/js/alpine-csp-3.17.6.min.js`),
  takže `Content-Security-Policy` stránek už `'unsafe-eval'` nepovoluje ([Nastavení pro produkci](#nastavení-pro-produkci)).
  Nic se nenastavuje; stačí obvyklé příkazy z kroku 4 (`view:cache` načte nové šablony). Soubor Alpine.js má nové
  jméno, proto prohlížeče načtou novou verzi i bez vymazání mezipaměti. Vzhled ani ovládání obrazovek se nemění.
  Přidává-li reverzní proxy vlastní `Content-Security-Policy`, nevracejte do ní `'unsafe-eval'` (oslabila by
  ochranu) a neblokujte skripty z vlastní adresy (`'self'`) ani s nonce stránky, jinak se obrazovky nespustí.
  Ověření: `curl -sI https://<adresa>/login` ukáže `script-src 'self' 'nonce-…'` bez `'unsafe-eval'`.

### Aktualizace na 0.34.1

Opravná verze 0.34.1 přináší bezpečnostní opravy knihoven Symfony 7.4.27, Guzzle 8.8.1 a `vlucas/phpdotenv` 5.8.1
a dva nové způsoby instalace ([Instalace v Dockeru](#instalace-v-dockeru),
[Instalační skript pro Debian a Ubuntu](#instalační-skript-pro-debian-a-ubuntu)). Stávající instalace se nemění.

- Žádná migrace, nová proměnná v `.env` ani balík. Stačí obecný postup aktualizace s `queue:restart`;
  `composer install` nainstaluje opravené knihovny.
- Externí API, webhooky a moduly se nemění.

### Aktualizace na 0.34.4

Verze 0.34.4 vytváří ukázková data v jazyce instance a ukazuje volby nastavení AI modulu anglicky. Stávající
data se nemění.

- Žádná migrace, nová proměnná v `.env` ani balík. `composer install` z obecného postupu aktualizace nainstaluje
  `league/commonmark` 2.11.1 (bezpečnostní oprava knihovny pro Markdown, kterou vyžaduje Laravel; Contexico samo
  Markdown nevykresluje). Stačí obecný postup aktualizace s `queue:restart`.
- **AI modul:** nový `manifest.json` (anglické volby pole Používat konektor) Contexico převezme do 5 minut nebo po
  **Obnovit seznam** v Administraci → Moduly. Oprávnění ani události nepřidává, nové schválení proto nepotřebuje. Kdo
  má modul jako vlastní kopii adresáře, zkopíruje do ní nový `manifest.json`.
- **Ukázková data** (`contexico:demo-seed`, jen na čisté instalaci) vzniknou ve výchozím jazyce instance
  ([Vyzkoušení s ukázkovými daty](#vyzkoušení-s-ukázkovými-daty)); anglické ukázkové soubory jsou
  v `examples/demo-files/en`.
- Externí API a webhooky se nemění. Modul nově smí volbám výběru v nastavení dát anglickou variantu `label_en`
  ([`modules.cs.md`](modules.cs.md)).

### Aktualizace na 0.34.5

Verze 0.34.5 instaluje Contexico anglicky, pokud se nezvolí jiný jazyk. Stávající instalace si svůj jazyk ponechají.

- Žádná migrace, nová proměnná v `.env` ani balík. Stačí obecný postup aktualizace s `queue:restart`.
- **Jazyk stávající instalace:** je to `APP_LOCALE` v jejím `.env` a aktualizace `.env` nemění. Z češtiny na
  angličtinu přejde jen instalace, jejíž `.env` `APP_LOCALE` vůbec nemá (bez proměnné je teď jazyk `en`); pro češtinu
  doplňte `APP_LOCALE=cs`. Docker si ponechá svůj `/config/.env`, který `APP_LOCALE=cs` už obsahuje. Výchozí jazyk
  uložený v Administraci → Nastavení ani názvy systémových rolí se nemění.
- **Nové instalace** jsou anglicky: `.env.example`, instalační skript (pro češtinu `--locale=cs`) i Docker
  (`APP_LOCALE=cs` v `contexico.env` před prvním startem). Viz [Jazyk](#jazyk).
- Externí API, webhooky a moduly se nemění.

### Aktualizace na 0.34.6

Verze 0.34.6 přináší hotové obrazy pro Docker a první nastavení v prohlížeči. Vaše data ani nastavení se nemění.

- Žádná migrace, nová proměnná v `.env` ani balík. Stačí obecný postup aktualizace s `queue:restart`.
- **Docker:** spusťte `git pull` a `docker compose up -d`, nově bez `--build`. Obrazy se stáhnou z GitHubu;
  konfigurace, databáze a přílohy zůstanou ve svých svazcích. Staré obrazy `contexico-app:local`
  a `contexico-web:local` už nejsou potřeba: `docker image rm contexico-app:local contexico-web:local`.
- **Adresy:** rozhraní nově funguje na každé adrese, která vede na server, nejen na `APP_URL`. Má-li fungovat jen na
  některých, vyjmenujte je v `SANCTUM_STATEFUL_DOMAINS` ([Nastavení pro produkci](#nastavení-pro-produkci)).
- **Předvyplněná měna:** když je výchozí jazyk instance angličtina, začíná nová částka měnou EUR místo CZK. Uložené
  doklady se nemění.
- Externí API, webhooky a moduly se nemění.

### Když selže migrace

- Aplikaci nespouštějte proti napůl migrované databázi; chybu najdete ve výstupu příkazu a v `storage/logs`.
- Opravte příčinu (práva uživatele databáze, místo na disku, verze MariaDB) a spusťte `php artisan migrate --force`
  znovu — provedené migrace se přeskočí.
- Když příčinu nejde odstranit: vraťte kód na předchozí verzi a obnovte databázi ze zálohy z kroku 1
  ([Obnova ze zálohy](#obnova-ze-zálohy)). Migrace se nevracejí ručně.

### Politika verzí

- Před verzí 1.0 se **nepoužívá sémantické verzování**: i druhé číslo (0.x) může přinést změnu chování; změny
  popisuje `CHANGELOG.cs.md`.
- Migrace jsou udržované tak, aby šlo **aktualizovat z kterékoli předchozí verze** přímo na novou (bez mezikroků).
- Externí API `/api/ext/v1` pro moduly je stabilní: mění se jen zpětně kompatibilně; nekompatibilní změna by byla
  `/api/ext/v2` ([`modules.cs.md`](modules.cs.md)). Výjimkou je zpřísnění ochrany dat: od 0.34.0 může modul
  s vyplněným vyloučením dostat u textu a návrhu příchozí položky odpověď 403 ([Aktualizace na
  0.34](#aktualizace-na-034)).

## Práce v Administraci

Položka **Administrace** v levém menu je jen pro správce (role Správce). Všechny změny v ní se zapisují do auditu.

### Uživatelé

**Administrace → Uživatelé.** Uživatelé se zakládají jen zde (registrace neexistuje) a nikdy se nemažou — doklady,
schvalování a audit na ně odkazují.

- **Nový uživatel:** jméno, e-mail, **role** (předvyplní se výchozí role, viz [Role](#role)) a volitelně heslo. Bez hesla Contexico vygeneruje
  dočasné heslo a **ukáže ho jen jednou**; uživatel si ho při prvním přihlášení musí změnit.
- **Úprava:** jméno, e-mail a role. **Vlastní roli** nikdo změnit nemůže a **poslednímu aktivnímu správci** nelze
  roli Správce odebrat ani ho deaktivovat.
- **Deaktivace:** napřed ukáže, co ovlivní (schvalovací kroky, kde je jediným schvalovatelem, úrovně workflow,
  přiřazené příchozí položky, pravidla, která mu položky přiřazují). Deaktivovaný uživatel se nepřihlásí a přijde
  o všechny tokeny a relace. **Reaktivace** ho vrátí.
- **Reset hesla** vygeneruje nové dočasné heslo (zobrazí se jednou).
- **Jazyk** (od 0.21.0) si každý uživatel volí sám v horní liště; správce ho za něj nastavit nemůže
  ([Jazyk](#jazyk)).
- **Zaseknutá schvalování** pod seznamem ukáže aktivní kroky bez aktivního schvalovatele — otevřete doklad a v panelu
  schvalování doplňte schvalovatele.
- Filtr podle role a odkaz „Zobrazit uživatele role“ z Administrace → Role ukáží členy jedné role.

### Role a skupiny v menu

Od verze 0.14.0 určuje **role**, které typy dokumentů člověk vidí a zakládá, a **skupiny v menu** určují, co uvidí
pod položkou Dokumenty (např. Faktury, Smlouvy). Uživatel nic nenastavuje — práci jednou udělá správce.

#### Skupiny v menu

**Administrace → Typy dokumentů → záložka Skupiny v menu.** Skupina je pojmenovaná položka menu, do které zařadíte
typy dokumentů — jedna skupina „Faktury“ může zahrnout typy Faktura, Dobropis a Zálohová faktura.

1. Přidejte skupiny (název 2–40 znaků, jedinečný bez ohledu na velikost písmen a diakritiku) a tlačítky ↑ ↓
   nastavte jejich pořadí v menu.
2. U každého typu dokumentu vyberte ve formuláři typu **Skupina v menu** (nebo „Nová skupina…“ — založí skupinu
   rovnou z formuláře). Typ je nejvýše v jedné skupině.
3. Tip v záložce upozorní, kolik typů není v žádné skupině — takový typ se v menu neobjeví, ale jeho doklady jsou
   dál v **Dokumentech** a ve vyhledávání (pokud je role povoluje).

Smazání skupiny typy neodstraní, jen je ze skupiny vyřadí. Migrace na 0.14.0 žádné skupiny nezakládá; dokud žádné
nejsou, menu vypadá jako dřív.

#### Role

**Administrace → Role.** Role je **název a typy dokumentů, které její členové vidí**. Každý uživatel má právě jednu
roli. Žádná oprávnění po akcích, podle částky ani výjimky pro jednotlivce — oddělení dál rozhoduje jen o workflow.

- **Správce** (systémová) — vidí vše včetně Administrace, nedá se upravit ani smazat. Je to jediná role
  s Administrací.
- **Uživatel** (systémová) — vidí všechny typy, všechny doklady a zpracovává příchozí; po aktualizaci na 0.14.0
  ji mají všichni dosavadní uživatelé. Smíte ji přejmenovat, upravit (i vypnout „Vidí všechny doklady povolených
  typů“ pro dosavadní chování) i smazat, když nemá uživatele a není výchozí.
- **Výchozí role** (v seznamu označená „výchozí“) — dostane ji každý nový uživatel, pokud mu správce nevybere
  jinou (formulář v Uživatelích, ukázková data `contexico:demo-seed`). Po aktualizaci na 0.14.1 je výchozí role
  Uživatel. Tlačítkem **Nastavit jako výchozí** ji přesunete na jinou roli; výchozí je vždy právě jedna a Správce
  výchozí být nemůže. Výchozí roli lze přejmenovat, ale **nelze ji smazat**, dokud výchozí nenastavíte jinou roli.
  Přesun se zapíše do auditu.
- **Vlastní role:** název (2–60 znaků, jedinečný bez ohledu na velikost písmen a diakritiku, od 0.21.0 jiný než
  názvy systémových rolí — viz [Jazyk](#jazyk)), popis a buď
  **Všechny typy dokumentů** (i ty, které vzniknou později), nebo **Vybrané typy** — zaškrtávací seznam seskupený
  podle skupin s tlačítkem „Vybrat celou skupinu“. Nový typ se do role s vybranými typy nepřidá sám, přidejte ho
  zde (sloupec Role v seznamu typů ukáže typ, který nevidí nikdo).
- **Vidí všechny doklady povolených typů** (výchozí zapnuto): členové vidí všechny doklady svých typů, i ty, které
  dříve založili jiní; upravovat je dál smí jen autor a správce. Vypnuté = jen doklady, které člen sám založil nebo
  schvaluje (chování verzí před 0.14.0). V seznamu rolí je taková role označená „jen vlastní a ke schválení“.
- **Zpracovává příchozí** pustí členy do Příchozích (výchozí vypnuto). Upozornění: členové uvidí příchozí soubory
  bez ohledu na typ — typ souboru se teprve určuje.
- **Náhled** „Takto bude vypadat menu členů této role“ ukazuje skupiny, které člen uvidí pod Dokumenty.
- **Smazání** jde jen u role bez uživatelů; jinak chyba ukáže jejich počet a odkaz na ně — přesuňte je do jiné role.

#### Příklad: Referent a Vedoucí

Skupiny Faktury (typy Faktura, Dobropis), Objednávky (Objednávka) a Smlouvy (Smlouva).

| Role | Typy | Zpracovává příchozí | Menu pod Dokumenty |
|---|---|---|---|
| Referent | Faktura, Dobropis | ano | Faktury |
| Vedoucí | Faktura, Dobropis, Objednávka, Smlouva | ne | Faktury, Objednávky, Smlouvy |

Franta Omáčka (Referent) vidí pod Dokumenty jen Faktury — všechny faktury, i ty, které založili jiní; smlouvy nevidí
nikde — ani v seznamech, ani ve vyhledávání, ani přímým odkazem (odpověď je stejná jako u neexistujícího dokladu).
Pepa Novák (Vedoucí) vidí Faktury, Objednávky i Smlouvy.

#### Kdo co vidí

Správce vidí vše. Ostatní vidí doklady typů, které jim role povoluje — **všechny** (s oprávněním „Vidí všechny
doklady povolených typů“, výchozí), nebo jen ty, které sami založili nebo schvalují (oprávnění vypnuté). Vidět
neznamená upravovat: upravit a odeslat doklad smí jen jeho autor a správce.

**Účastník** — autor dokladu, schvalovatel aktivního kroku a ten, kdo už v dokladu schvaloval nebo zamítal —
doklad otevře, schválí a uvidí jeho historii **i mimo svou roli**; jinak by se zaseklo schvalování (schvalovatele
určuje workflow oddělení, ne typ). Takový doklad je v **Ke schválení**, v detailu a v aktivitě na dashboardu, ale
**ne** v Dokumentech, ve skupinách menu ani ve vyhledávání — ty se řídí jen rolí.

Role se **neuplatňují na externí API** pro moduly (klient modulu má oprávnění podle scope).

#### Příchozí a role

- Položku **Příchozí** v menu a celé Příchozí vidí a používají jen správce a role „Zpracovává příchozí“; ostatní
  dostanou odmítnutí dřív, než se položka vůbec hledá.
- Příchozí položku lze **přiřadit** jen uživateli, jehož role příchozí zpracovává (jinak by ji neviděl).
- **Zatřídit** lze jen do typu, který role povoluje; výběr typu nabídne jen tyto typy. Návrh pravidla nebo modulu
  na typ mimo roli se ukáže jako „Navržený typ … není pro vaši roli dostupný“ a nepředvyplní se.
- Návrhy hodnot polí a související doklady dostane zpracovatel jen pro typ, který role povoluje; na typ mimo roli
  API odpoví stejně jako na neexistující typ (od 0.32.2). U návrhu modulu na typ mimo roli se v poznámce modulu
  neukážou vynechaná pole toho typu, jen název navrženého typu podle předchozího bodu.

#### Změna role

Změna role uživatele, typů role nebo skupin se projeví **při dalším načtení stránky** — bez odhlášení. Menu se
sestavuje při každém načtení stránky z aktuální role; doklady, které nová role nepovoluje, zmizí ze seznamů
a hledání (u dokladů, kde je účastníkem, zůstane detail a Ke schválení). Změna role se zapíše do auditu (stará →
nová role).

### Oddělení a workflow schvalování

**Administrace → Oddělení.** Doklad patří do jednoho oddělení a oddělení určuje **workflow schvalování**: úrovně
(1., 2. …) s názvem a schvalovateli. Doklad odeslaný ke schválení prochází úrovně postupně; na každé stačí jeden
schvalovatel.

- Workflow nastavíte tlačítkem **Workflow** u oddělení. Oddělení bez workflow → doklad nejde odeslat ke schválení.
- **Pravidlo čtyř očí** (Administrace → Nastavení): zapnuté = autor ani odesílatel dokladu ho nikdy neschvaluje;
  zůstane-li po jejich vyloučení úroveň bez schvalovatele, doklad nejde odeslat. Vypnuté = v malých týmech smí
  autor schválit sám, pokud je ve workflow schvalovatelem.
- Deaktivované oddělení se nenabízí pro nové doklady; jeho doklady zůstávají.

### Typy dokumentů

**Administrace → Typy dokumentů.** Typ má název, **kód** (po založení neměnný) a pole s datovými typy text, číslo,
datum, částka s měnou, výběr, odkaz na oddělení a odkaz na uživatele; pole může být povinné.

- Změna polí vytvoří **novou verzi definice**; dosavadní doklady zůstávají na své verzi.
- **Barva a ikona** (od verze 0.17) odliší typ v seznamech dokladů, na detailu a ve výsledcích hledání: barva z palety osmi barev
  (v každém vzhledu s dostatečným kontrastem), ikona z nabídky. Nový typ je dostane automaticky (barvy po řadě, ikona
  podle názvu, např. faktura, smlouva, objednávka), správce je změní ve formuláři typu. Změna barvy nebo ikony
  **nevytváří novou verzi** typu a zapíše se do auditu se starou i novou hodnotou.
- **Skupina v menu** a sloupec **Role** viz [Role a skupiny v menu](#role-a-skupiny-v-menu).
- **Propojení** (od verze 0.18) — vlastní číslo typu a čísla kterých typů jeho doklady citují, viz
  [Propojení dokladů](#propojení-dokladů).
- **Obchodní partneři** (od verze 0.22) — přepínač, zda doklady typu dostávají obchodního partnera podle IČO, DIČ
  nebo VAT; změna nevytváří novou verzi typu. Viz [Obchodní partneři](#obchodní-partneři).
- Typy se nemažou, jen **deaktivují**: deaktivovaný typ se nenabízí pro nové doklady, jeho doklady zůstávají
  viditelné podle rolí jako dřív.

### Pravidla zatřídění a pro hodnoty polí

**Administrace → Pravidla zatřídění** (bez AI, vždy s potvrzením člověkem):

- **Pravidla zatřídění** navrhnou příchozí položce typ, oddělení a případně komu ji přiřadit. Podmínky se týkají
  názvu souboru nebo textu souboru (obsahuje některý / všechny výrazy, regulární výraz); výrazy se hledají jako
  celá slova bez ohledu na velikost písmen a diakritiku. Rozhoduje **pořadí** pravidel (první vyhovující).
- **Odesílatel, Předmět a Schránka** (od 0.30, jen položky z [e-mailu](#import-z-e-mailu)):
  - **Odesílatel** je odesílatel zprávy, ve které příloha leží; u přílohy přeposlané zprávy odesílatel přeposlané
    zprávy.
  - Celá adresa (`invoices@acme.example`) najde jen přesně tuto adresu, ne `invoices@acme.example.test`.
  - Výraz začínající zavináčem (`@acme.example`) najde všechny adresy domény, ale ne poddomény (`a@x.acme.example`)
    ani `acme.example.evil.test`.
  - Výrazy se zavináčem se hledají **jen v adrese**, nikdy ve jménu odesílatele. Podvržené jméno
    „invoices@acme.example“ s cizí adresou tak pravidlo nesplní.
  - Slova bez zavináče („Acme“) se hledají ve jménu i v adrese.
  - **Doménu pište vždy se zavináčem:** `acme.example` bez něj najde i cizí domény `evil.acme.example`
    a `acme.example.evil.test`.
  - Regulární výraz se vyhodnotí nad textem „Jméno \<adresa\>“.
  - **Předmět** se hledá stejně jako text souboru. Předmět na více řádků se bere jako jeden řádek.
  - **Schránka** se hledá v názvu schránky i v jejím přihlašovacím jménu (adrese). Po přejmenování schránky přestane
    platit pravidlo, které hledá její starý název; pravidlo funguje i pro položky smazané schránky.
  - Soubory ze sledovaného adresáře a nahrané soubory odesílatele, předmět ani schránku nemají. Podmínku na ně
    nesplní, **obrácená podmínka u nich ale platí**: „Odesílatel neobsahuje spam“ sedí na každý soubor z adresáře.
    Pravidlo jen pro e-mail proto potřebuje podmínku Schránka.
- **Pravidla pro hodnoty polí** u typu dokumentu najdou hodnoty v textu podle **štítku** (slovo za štítkem, řádek
  do hranice sloupce, celý zbytek řádku; první, poslední nebo n-tý výskyt; hledání jen za / před jiným štítkem)
  nebo **regulárního výrazu** s jednou skupinou. Pole typu datum přijme `17.10.2026`, `17. 10. 2026`,
  `17. října 2026`, `2026-10-17`, `17/10/2026` a od 0.16.0 i anglické zápisy `17 October 2026`, `17 Oct 2026`,
  `October 17, 2026`; lomítko se čte jako den/měsíc, měsíc/den (`10/17/2026`) jen tam, kde den/měsíc nedává
  platné datum (`03/04/2026` je tedy 3. dubna). Stejně převádí hodnoty i AI modul.
- **Vyzkoušet** ověří pravidla na vloženém textu bez uložení, od 0.30 i s poli Odesílatel, Předmět a Schránka
  (u vybrané příchozí položky se vezmou z ní); **Přepočítat návrhy** je spustí znovu pro všechny nové příchozí
  položky.
- Pravidla mají přednost před návrhy AI modulu, u hodnot polí **pole po poli**: hodnotu, kterou najde pravidlo pro
  pole, návrh modulu nepřepíše, ani když modul navrhne jinou. Modul doplní jen pole, pro která pravidla nic
  nenašla. Pravidla jednoho pole se zkoušejí shora dolů, jak jsou u pole uvedená, a vyhraje první, které dá platnou
  hodnotu. Špatně nastavené pravidlo tak může zakrýt správný návrh AI; v Příchozích proto odznak u hodnoty ukazuje,
  odkud je ([Příchozí položky](#příchozí-položky)).

#### Špatná hodnota z pravidla pole

Když Příchozí navrhnou u pole nesmyslnou hodnotu s odznakem **navrženo pravidlem** (slovo místo čísla smlouvy,
datum z jiného místa textu), našlo ji pravidlo pro pole typu. V položce ji opravte ručně, odznak pak zmizí. Aby se
chyba neopakovala, opravte pravidlo:

1. **Najděte, co hodnotu našlo.** Popisek odznaku (po najetí myší) ukáže úryvek textu, ve kterém se hodnota našla.
   V Administrace → Pravidla zatřídění v oddílu **Vyzkoušet** vyberte příchozí položku (nabízejí se nové položky),
   nebo vložte vzorový text, v poli **Typ dokumentu pro návrh hodnot** zvolte typ a klikněte **Vyzkoušet**.
   V **Návrzích hodnot polí** je u každého pole hodnota, důkaz z textu a u pravidla se štítkem i **štítek**, který
   hodnotu našel, pořadí výskytu a poznámka „v omezeném rozsahu“, když pravidlo hledá jen za nebo před jiným
   štítkem. Regulární výraz štítek nemá.
2. **Opravte pravidlo** v nastavení typu dokumentu v oddílu **Automatické nalezení hodnoty** (Administrace → Typy
   dokumentů → Upravit; z detailu příchozí položky sem správce dojde odkazem **Upravit pravidla polí**) a uložte
   **Potvrdit pravidla pro pole**. Časté příčiny:
   - **Štítek je začátkem delšího štítku.** „Číslo smlouvy“ najde i „Číslo smlouvy kupujícího: …“ a se čtením
     „slovo za štítkem“ vrátí „kupujícího“. Delší štítek napište nad kratší ve stejném pravidle (štítky i pravidla
     se zkoušejí shora dolů), nebo použijte regulární výraz, jehož skupina vyžaduje číslici.
   - **Slovo nebo datum je v textu víckrát.** Pravidlo vezme první výskyt v celém textu, tedy i zmínku v těle
     smlouvy, lhůtu nebo datum v příloze. Omezte hledání polem **Hledat až za štítkem** nebo **Hledat jen před
     štítkem**, případně zvolte jiný výskyt.
   - **Pravidlo, které nepomáhá, odeberte.** Pole bez hodnoty z pravidla pak může doplnit AI modul.
3. **Ověřte opravu** znovu tlačítkem **Vyzkoušet**, na stejné položce i na několika dalších textech téhož typu, aby
   se jinde nic nezhoršilo. Vyzkoušet nic neukládá a nemění Shody ani Poslední shodu u pravidel.
4. **Příchozí:** hodnoty z pravidel pro pole se neukládají, počítají se z textu položky při každém načtení návrhu,
   takže **Přepočítat návrhy** kvůli nim spouštět nemusíte. Po obnovení stránky položky (u ručně zvoleného typu
   tlačítkem **Navrhnout hodnoty pro vybraný typ**) je hodnota podle opraveného pravidla, a když pravidlo nenajde
   nic, návrh AI modulu, pokud ho modul pro pole poslal. Hodnoty, které jste v poli upravili, tlačítko nepřepíše.
   Doklady, které už vznikly, se nemění; jejich hodnotu opraví člověk v detailu dokladu.

### Příchozí položky

Soubory z adresáře příchozích (viz [Adresář příchozích (import)](#adresář-příchozích-import)) a od 0.30 přílohy
z e-mailových schránek (viz [Import z e-mailu](#import-z-e-mailu)) jsou v **Příchozí**. Položka z e-mailu má pod
názvem štítek „E-mail: adresa odesílatele · předmět“ (popisek štítku ukáže i název schránky). Detail ukáže řádky
Odesílatel („Jméno \<adresa\>“), Přeposlal (u přílohy přeposlané zprávy), Předmět, Datum zprávy a Schránka, i po
smazání schránky. Správce položku **přiřadí** uživateli (jen roli, která příchozí zpracovává), přiřazený uživatel
nebo správce ji **zatřídí**: zkontroluje typ, oddělení, název a hodnoty polí (navržená hodnota má odznak „navrženo
pravidlem“, když ji našlo pravidlo pro pole typu, nebo „navrženo modulem“; popisek odznaku ukáže i úryvek textu,
ve kterém se našla; správce u hodnot z pravidel vidí odkaz **Upravit pravidla polí**, který otevře nastavení typu
v nové kartě, viz [Špatná hodnota z pravidla pole](#špatná-hodnota-z-pravidla-pole)) a zvolí:

- **Zatřídit** — vznikne koncept dokladu s tímto souborem jako přílohou;
- **Zatřídit a odeslat ke schválení** — doklad vznikne a rovnou se odešle schvalovatelům podle workflow oddělení;
  nejde-li odeslat (oddělení nemá workflow, pravidlo čtyř očí…), nezatřídí se nic a u tlačítek je vidět proč.

Správce může položku **zahodit** (soubor zůstane v archivu) nebo **zopakovat** převzetí. Stejný obsah, který už
přišel, je označený „Pravděpodobný duplikát“ (nic se neblokuje). Stav importu je v Administrace → **Import**.

**Chybové položky z e-mailu** (nepřijatelná příloha, zpráva nad limit) nemají soubor, a proto ani Stáhnout. Nemají
ani **Zopakovat**: převzetí z adresáře se opakuje ze souboru v archivu, příloha e-mailu se znovu převezme jen novým
posláním nebo přeposláním zprávy. Zahodit nejde žádnou chybovou položku (ani z adresáře), jen novou. V seznamu
Neúspěšné položky na stránce Import mají ve sloupci Zdroj název schránky a ve sloupci „Soubor leží v“ odesílatele
a předmět.

### Nastavení aplikace

**Administrace → Nastavení** obsahuje pravidlo čtyř očí (viz [Oddělení a workflow
schvalování](#oddělení-a-workflow-schvalování)); změna platí i pro rozpracované doklady a zapíše se do auditu. Od 0.29
je pod Službami při startu panel **Noční kontrola archivu** ([Noční kontrola archivu](#noční-kontrola-archivu)).

**Hromadné změny** (od 0.31, panel pod Noční kontrolou archivu) — pole **Nejvýš dokladů v jedné změně**: kolik dokladů
smí změnit jedna [hromadná změna](#hromadné-změny) v seznamu Dokumenty, zaškrtnutých i všech podle filtru. Celé číslo
1–1 000, výchozí 500; ukládá se hned po změně hodnoty. Změna limitu se zapíše do auditu (klíč, předchozí a nová
hodnota), uložení beze změny nic nezapíše. Vrácení změny limit neomezuje a běžící změnu nová hodnota neovlivní. Hodnotu
vidí každý přihlášený v liště výběru („Najednou jde změnit nejvýš 500 dokladů.“), nic dalšího z nastavení. Horní mez
1 000 drží náhled velké změny pod obvyklými 30 s webového požadavku: náhled změny pole trvá na malém serveru asi 10 ms
na doklad.

**Naše firma** (od 0.19.0) — IČO a DIČ vlastní firmy, u skupiny firem až 5 řádků (tlačítko Přidat firmu). Contexico
podle ní u dokladů odliší vaši firmu od **obchodního partnera** (dodavatele nebo odběratele) a porovná obchodního
partnera propojených dokladů ([Propojení dokladů](#propojení-dokladů)). Platí pro všechny uživatele.

- **Prázdná Naše firma = žádná kontrola obchodního partnera.** Vlastní IČO je skoro na každém dokladu, takže bez Naší
  firmy by obchodní partner „seděl“ všude. Dokud není vyplněná, detail neukazuje řádek Obchodní partner ani odznaky
  obchodního partnera, filtr „k ověření“ je prázdný a správce vidí v Propojení typu a v detailu dokladu nenápadnou výzvu
  **„Vyplňte Naši firmu v Nastavení“**. Vymazání Naší firmy porovnání skryje hned.
- **Zápis hodnot:** uloží se ve stejném tvaru, v jakém je Contexico čte z dokladů — velká písmena bez mezer, IČO
  s 5–7 číslicemi doplněné nulami zleva (`1234567` → `01234567`); IČO může mít i 9–12 číslic nebo být zahraniční
  číslo s písmeny a číslicemi. Hodnotu, která IČO nebo DIČ být nemůže (např. IČO kratší než 5 číslic), formulář
  odmítne s vysvětlením (DIČ ve tvaru `CZ…` patří do sloupce DIČ). Opakovaný řádek se uloží jednou.
- **Audit** zapíše jen to, že se Naše firma změnila, a počet řádků („změna nastavení Naše firma (řádků: N)“) —
  nikdy IČO ani DIČ.
- **Po každé změně** přepočítá úloha ve frontě kontrolu souladu všech aktivních vazeb — jen z uložených IČO/DIČ a
  metadat, texty dokladů se znovu nečtou — a zapíše jeden záznam do auditu („přepočet kontroly souladu N vazeb po
  změně nastavení Naše firma“). Než úloha doběhne, mohou odznaky ukazovat předchozí stav. Uložení beze změny
  přepočet nespustí. Od 0.22.0 úloha při vyplněné Naší firmě nejdřív znovu přiřadí automatické [obchodní
  partnery](#obchodní-partneři) všech dokladů ze spočtených IČO a DIČ (také bez čtení textů).
- Na archivu se skutečnými doklady je první vyplnění hromadná změna (odznaky a označení k ověření u mnoha vazeb):
  předtím udělejte zálohu a postupujte podle [Aktualizace na 0.19](#aktualizace-na-019).

**Zapamatovaná jména obchodních partnerů** (od 0.19.0). Některé doklady neuvádějí IČO ani DIČ obchodního partnera —
typicky faktura, na které je jen naše IČO v bloku Odběratel a dodavatel jen jménem. Takový doklad obchodního partnera
nemá, takže u jeho vazeb nejde porovnat obchodního partnera (odznak „partner sedí“ ani „jiný partner“) a [návrhy
souvislostí od AI](#propojení-dokladů) mu hledají kandidáty jen podle data a předmětu. Zapamatované jméno mu obchodního
partnera doplní: doklad, jehož text obsahuje schválené jméno, dostane IČO a DIČ uložené s tímto jménem.

- **Navrhne autor po Propojit.** Když uživatel v detailu dokladu bez obchodního partnera přidá vazbu (Přidat související
  doklad, Propojit u kandidáta odkazu nebo Propojit u návrhu AI) na doklad, který uvádí obchodního partnera jedné firmy,
  nabídne mu detail **Zapamatovat jméno obchodního partnera**. Nabídka je jen pro toho, kdo vazbu právě přidal, a jen
  při vyplněné Naší firmě; nic se kvůli ní neukládá (Teď ne ji zavře). Jméno uživatel zapíše nebo vloží z přílohy přesně
  tak, jak je v textu dokladu (detail text přílohy neukazuje); IČO a DIČ se vezmou z propojeného dokladu, nikdy
  z formuláře, a nesmí patřit Naší firmě. Tlačítko **Navrhnout správci** jméno jen navrhne — platí až po schválení.
- **Správce schvaluje** v Administraci → Nastavení → **Zapamatovaná jména obchodních partnerů**: u jména vidí stav (čeká
  na schválení / schváleno), IČO a DIČ, kdo ho navrhl a u kterého dokladu, z kterého dokladu je IČO/DIČ a počet dokladů.
  Navržené jméno **Schválí** nebo **Smaže**, schválené smaže (s potvrzením; doklady, které obchodního partnera měly jen
  podle jména, ho ztratí). Jméno může i sám **přidat** — jméno a IČO nebo DIČ **jedné firmy** (IČO a české DIČ `CZ` + 8
  číslic se musí shodovat, jinak „IČO a DIČ patří dvěma různým firmám“), nikdy Naší firmy; přidané jméno platí hned
  a jeho výskyt v dokladech se neověřuje. Schválení se odmítne, když IČO nebo DIČ jména mezitím patří Naší firmě.
- **Jak se jméno v dokladu hledá:** v textu příloh jako **celá slova** (ne uvnitř delšího slova; zalomení řádku je
  mezera), bez ohledu na velikost písmen a diakritiku stejně jako hledání („Dvořák“ = „Dvorak“). Písmena **đ, ħ, ı,
  ŀ, ł, ø, ß a ŧ** se ale musí shodovat přesně (jméno „Łódź“ v textu „Lodz“ nenajde), protože je rozlišuje
  i hledání. Při návrhu Contexico ověří, že text dokladu jméno takto obsahuje; jinak odpoví „Text tohoto dokladu
  takové jméno neobsahuje“.
- **Minimální délka:** aspoň dvě slova nebo 6 znaků a aspoň jedno slovo, které hledání indexuje (3 a více znaků, ne stop
  slovo) — krátké slovo by obchodního partnera přidělilo nahodilým dokladům. Totéž jméno (bez ohledu na velikost písmen
  a diakritiku) lze zapamatovat jen jednou.
- **Jméno nikdy nepřebije IČO ani DIČ ze štítku, z pole ani z názvu dokladu.** Použije se jen u dokladu, který kromě
  Naší firmy žádné IČO ani DIČ neuvádí; objeví-li se u něj později vlastní (oprava pole, nová příloha), jméno se
  přestane používat.
- **Počet u jména:** u schváleného „Obchodní partner podle jména u dokladů: N“ — doklady, které obchodního partnera
  skutečně berou ze jména (doklady s vlastním IČO/DIČ se nepočítají); u navrženého „Jméno je v textu dokladů: N“ —
  doklady, které schválení přepočítá.
- **Přepočet:** schválení, přidání i smazání přepočítá ve frontě **jen doklady, jejichž text jméno obsahuje** (fráze ve
  fulltextu; při smazání i doklady, které od jména IČO/DIČ měly) — jejich IČO/DIČ, vazby a kontrolu souladu. Ostatní
  archiv se nečte. Na archivu se skutečnými doklady jde u častého jména o hromadnou změnu: předtím udělejte zálohu.
  Schválená jména platí i pro položky Příchozích (odznak obchodního partnera a kandidáti návrhů AI).
- **Audit** zapíše návrh, schválení, přidání i smazání jako událost nastavení, kterou vidí jen správce, s počtem
  přepočtených dokladů — nikdy jméno, IČO ani DIČ.

### Vzhled

V **Administraci → Nastavení → Vzhled** vybírá správce jeden ze tří vzhledů. Vybraný vzhled platí pro **všechny
uživatele** i pro přihlašovací stránku a projeví se po obnovení stránky. Vlastní barvy, logo ani CSS nastavit nelze.

| Vzhled | Popis |
|---|---|
| **Tyrkys** (výchozí) | Tmavě tyrkysový postranní panel a záhlaví, světlé pozadí. |
| **Světlý** | Bílý panel a záhlaví s tenkým oddělovačem a tyrkysovým akcentem. |
| **Tmavý** | Tmavé pozadí a panely, tlumené světlé písmo. Méně unavuje oči. |

Kliknutím na kartičku se vzhled jen **zobrazí jako náhled** ve vašem okně. Uloží se až tlačítkem **Uložit**,
**Zrušit** vrátí uložený vzhled; náhled bez uložení zmizí i po opuštění stránky. Změna se zapíše do auditu se starou
i novou hodnotou (`appearance.theme`). Barvy všech vzhledů splňují kontrast WCAG AA. Tisk a export do PDF jdou vždy
světlým vzhledem. Nastavení prohlížeče „tmavý režim“ vzhled nemění — volí ho správce.

### Jazyk

Od 0.21.0 je rozhraní česky nebo anglicky. Jazyk si každý uživatel volí sám, správce nastavuje jen **výchozí jazyk
instance**. Jiné jazyky zatím nejsou.

**Kde se jazyk volí**

- **Horní lišta** — tlačítko s ikonou jazyka a kódem `CS` / `EN` vedle jména, před Odhlásit. Je na každé stránce po
  přihlášení, i na Změně hesla s dočasným heslem. Nabídka ukáže Čeština a English (každý jazyk svým jazykem, aktuální
  se zaškrtnutím) a ovládá se i klávesnicí. Volba druhého jazyka se **uloží k účtu** (vlastní volba uživatele) i do
  cookie prohlížeče a stránka se znovu načte; klik na jazyk, který je už zobrazený, nic neukládá. Když se uložení nepovede, ukáže se „Jazyk se nepodařilo změnit…“.
- **Přihlašovací stránka** — pod formulářem je odkaz na druhý jazyk (na české stránce English, na anglické Čeština).
  Kliknutí zapíše jen cookie prohlížeče a načte stránku znovu; k účtu se nic neukládá.
- **Výchozí jazyk instance** — **Administrace → Nastavení → Výchozí jazyk**, jen pro správce. Volby jsou **Podle
  instalace** (v závorce jazyk z `APP_LOCALE`), Čeština a English, tlačítko **Uložit výchozí jazyk**. Změna se projeví
  při dalším načtení stránky. Do auditu se zapíše jako změna nastavení `default_locale` se starou a novou hodnotou
  (prázdná hodnota = Podle instalace); uložení beze změny nic nezapíše.
- **Jazyk jiného uživatele** správce nastavit nemůže a seznam uživatelů jazyk neukazuje. Kdo si jazyk zvolí v liště,
  má vlastní volbu trvale a může ji jen přepnout na druhý jazyk. Vrátit účet na „bez volby“ jde jen přes API (níže).

**Pořadí.** Jazyk se určuje při každém požadavku takto:

1. vlastní volba účtu (horní lišta);
2. cookie prohlížeče `contexico_locale` (zapíše ji volba jazyka v horní liště nebo odkazem na přihlašovací stránce
   a přihlášení účtu s vlastní volbou; platí poslední z nich na tomto prohlížeči);
3. výchozí jazyk instance.

Jazyk prohlížeče ani systému (hlavička `Accept-Language`) Contexico nečte. Na obrazovkách se proto změna výchozího
jazyka projeví jen u uživatelů bez vlastní volby a v prohlížečích bez cookie jazyka.

**Výchozí jazyk instance** platí pro:

- uživatele bez vlastní volby a bez cookie a pro přihlašovací stránku v novém prohlížeči;
- měnu předvyplněnou u částek ve formuláři dokladu, v Příchozích a v hromadných změnách: čeština CZK, angličtina EUR.
  Jiná měna se vybere u částky; uložené doklady se nemění. Filtr seznamu Dokumenty ji použije, jen dokud se v daném
  prohlížeči podle měny nefiltrovalo;
- oddělovače v CSV reportů ([Export CSV](#export-csv));
- odpovědi externího API modulům ([Texty modulů v angličtině](#texty-modulů-v-angličtině)).

**`APP_LOCALE`** (v `.env`, `en` nebo `cs`, výchozí `en`; před 0.34.5 `cs`) je jazyk instalace:

- Je **počáteční hodnotou výchozího jazyka**. Platí, dokud správce v Nastavení nic neuloží, nebo když zvolí Podle
  instalace. Uložená volba Čeština nebo English platí i po pozdější změně `APP_LOCALE`; Podle instalace se změně
  přizpůsobí (po změně `.env` jako vždy `php artisan config:cache`).
- **Při instalaci určí uložené názvy systémových rolí:** `cs` = Správce a Uživatel, `en` = Administrator a User.
  [První nastavení v prohlížeči](#první-přihlášení) je přejmenuje do jazyka, který se v něm zvolí, a uloží ho jako
  výchozí jazyk. Pozdější změna `APP_LOCALE` je nepřejmenuje. Na obrazovkách se systémové role ukazují v jazyce čtenáře (níže),
  uložený název je vidět v textech auditu.
- **Příkazy na serveru** (`php artisan contexico:doctor`, `contexico:install`, `contexico:demo-seed`), fronta
  a plánovač běží vždy v `APP_LOCALE`. Výchozí jazyk z Administrace je nemění (připomíná to i poznámka v panelu).

**API**

- Požadavky s tokenem uživatele dostávají texty (hlavně hlášky polí v odpovědích 422) v jazyce uživatele, ve stejném
  pořadí jako v prohlížeči. `GET /api/me` vrací vlastní volbu v `data.locale` (`null` = bez volby) a jazyk požadavku
  v `meta.locale`. `PUT /api/me/locale` s tělem `{"locale": "en"}` volbu změní a `{"locale": null}` ji smaže; jde to
  i s dočasným heslem a do auditu se nic nezapisuje.
- Výchozí jazyk čte a mění `GET` / `PUT /api/admin/settings` v poli `default_locale` (`null` = Podle instalace),
  jazyk instalace je v `meta.install_locale`.
- Externí API modulů (`/api/ext/v1`) odpovídá vždy ve výchozím jazyce instance. Jazyk uživatele ani cookie modul
  nedostane.
- Strojové zprávy API (např. `Invalid credentials.`, `Logged out.`) a kódy chyb zůstávají anglicky.

**CSV reportů:** oddělovače se řídí výchozím jazykem instance a jsou stejné, ať CSV stáhne kterýkoli správce —
čeština středník a desetinná čárka, angličtina čárka a desetinná tečka. Záhlaví sloupců, stavy a další texty buněk
jsou v jazyce toho, kdo CSV stáhl, data vždy RRRR-MM-DD. Výchozí jazyk proto zvolte i podle toho, jaké oddělovače
čeká Excel ve vaší organizaci.

**Role.** Systémové role se na obrazovkách (horní lišta, Uživatelé, Role) ukazují v jazyce čtenáře: Správce /
Administrator vždy, Uživatel / User jen dokud ji nepřejmenujete. Přejmenovaná role Uživatel a vlastní role mají svůj
název ve všech jazycích.

- **Rezervované názvy:** Správce, Administrator, Uživatel a User (bez ohledu na velikost písmen a diakritiku, tedy
  i „spravce“ nebo „USER“) patří systémovým rolím. Novou roli tak nazvat nejde a jinou roli na ně přejmenovat také
  ne — formulář odpoví „Tento název patří systémové roli (Správce nebo Uživatel) v některém jazyce rozhraní“.
- **Výjimka:** přejmenovanou roli Uživatel smíte vrátit na Uživatel nebo User a pak se znovu překládá. Když správce
  v angličtině uloží formulář role Uživatel s názvem User, role se nepřejmenuje. Roli Správce nejde upravit vůbec.
- **Vlastní role s takovým názvem** z doby před 0.21.0 zůstává a jde dál ukládat, dokud název nezmění. Ukazuje se
  ale svým názvem, takže se plete se systémovou rolí — doporučujeme ji přejmenovat.

**Formáty v angličtině.** Data, časy a čísla se ukazují podle jazyka rozhraní. Angličtina používá americký formát
(en-US): datum `10/15/2026` (měsíc/den/rok), čas ve 12hodinovém formátu (`3:45:00 PM`), číslo s čárkou mezi tisíci
a desetinnou tečkou (`12,345.5`). Stejný formát mají data a částky v historii dokladu (`10/15/2026`,
`12,345.50 CZK`); česky beze změny (`15. 10. 2026`, `12 345,50 CZK`).

- **Zápis čísel a částek** ve formuláři dokladu a v Příchozích: v angličtině desetinná tečka a čárka jen jako
  oddělovač tisíců po třech číslicích (`1,250.50`). Zápis `1,25` formulář odmítne jako chybu pole, nikdy ho nevezme
  jako 125. Česky beze změny (desetinná čárka). Zástupný text v poli ukáže vzor (`1 250,50` / `1,250.50`). Měna
  předvyplněná u nové částky se řídí [výchozím jazykem instance](#jazyk), ne jazykem uživatele: čeština CZK,
  angličtina EUR.
- **Kalendář u polí data** je kalendář prohlížeče. Jeho jazyk a pořadí dne a měsíce se řídí nastavením prohlížeče
  nebo systému, ne jazykem Contexica.

**Co se nepřekládá**

- Data, která zadali lidé: názvy typů dokumentů, polí, oddělení, skupin v menu a vlastních rolí, doklady a jejich
  hodnoty. Ukázková data (`contexico:demo-seed`) vzniknou ve výchozím jazyce instance a potom se už nepřekládají
  ([Vyzkoušení s ukázkovými daty](#vyzkoušení-s-ukázkovými-daty)).
- Názvy rolí uložené v událostech auditu (např. u změny role uživatele) a uložená kopie názvu modulu u jeho tokenu
  (`api_clients.name`). Ostatní text auditu se skládá až při čtení, takže stejnou událost čte každý ve svém jazyce.
- AI modul: zdůvodnění návrhu je vždy česky, shrnutí v jazyce dokladu.
- Texty modulu bez anglické varianty, včetně voleb výběru v nastavení bez `label_en` ([Texty modulů
  v angličtině](#texty-modulů-v-angličtině)).
- Strojové zprávy API a chybová stránka neexistující adresy („Not Found“) jsou vždy anglicky.

**Cookie `contexico_locale`**

- Nese jen kód jazyka (`cs` nebo `en`), nic o uživateli. Platí rok, má `SameSite=Lax` a na HTTPS `Secure`. Zapisuje
  ji JavaScript stránky, proto není `HttpOnly` ani šifrovaná. Server ji nikdy nezapisuje a neplatnou hodnotu
  ignoruje.
- Prohlížeč ji zapíše jen ve dvou případech: po volbě jazyka (horní lišta, odkaz na přihlašovací stránce) a po
  přihlášení podle vlastní volby účtu, pokud ji účet má. Načtení stránky ani odhlášení ji nemění.
- **Sdílený počítač:** přihlašovací stránka po odhlášení zůstane v jazyce posledního přihlášeného uživatele
  s vlastní volbou. Další uživatel bez vlastní volby tento jazyk převezme, protože cookie má přednost před výchozím
  jazykem. Kdo chce mít jazyk vždy stejný, zvolí si ho v horní liště — uloží se k účtu a má přednost před cookie (když už
  stránka v tom jazyce je, přepne na druhý jazyk a zpět; volba zobrazeného jazyka se neukládá).
  Jinak jazyk přepne odkaz pod přihlašovacím formulářem.

### Audit

**Administrace → Audit** zapisuje každou změnu (append-only): doklady a přílohy, schvalování, příchozí, pravidla,
uživatele a role, skupiny a typy, nastavení, moduly. Netajné změny mají starou a novou hodnotu; hesla, tokeny
a API klíče se nezapisují nikdy (u klíčů jen „nastaveno / změněno / odebráno“). Uživatelé vidí historii svých
dokladů v detailu dokladu, správce celý audit s filtry. Export CSV z [Reportů](#reporty) se zapíše jako
`report.exported` (modul, report, parametry, počet řádků, bez hodnot) a vidí ho jen správce. Stejně jen pro správce
je od 0.25.0 záznam [AI u dokladu](#ai-u-dokladu) `document.assistant_used` (bez textu otázky, odpovědi
i dokladu): v Auditu a v auditu dokladu ano, v historii dokladu ne. Osobní filtry uživatelů ([Moje
filtry](#moje-filtry), od 0.26.0) se do auditu nezapisují, stejně jako volba jazyka. Od 0.31.0 mají události dokladů
z [hromadné změny](#hromadné-změny) v historii dokladu, v auditu dokladu i v Auditu štítek **Hromadná změna** (u vrácení
**Vrácení hromadné změny**) a v kontextu `batch_id`. Události celé hromadné změny (`document_batch.completed`,
`document_batch.undone`, `document_batch.stopped`, `document_batch.failed`, jedna na změnu s konečnými počty) vidí jen
správce — ani autor změny je nemá v Poslední aktivitě. Od 0.33.0 se každý pokus o připojení schránky Microsoft 365
zapíše jako `mailbox.connected` s výsledkem a kódem chyby, nikdy s přihlášeným účtem ani tokenem ([Microsoft 365
a Exchange Online](#microsoft-365-a-exchange-online)).

### Shrnutí dokladu

Od verze 0.15.0 má každý doklad nepovinné pole **Shrnutí** (nejvýše 600 znaků prostého textu): o čem doklad je.
Navrhne ho [AI modul](#ai-modul) u příchozí položky, nebo ho uživatel napíše sám při zakládání a úpravě dokladu
(upravovat smí autor a správce jako ostatní pole; změna se zapíše do auditu se starou a novou hodnotou). V detailu
dokladu se blok Shrnutí ukáže, jen když je vyplněné — nebo od 0.25.0, když v něm autor či správce smí souhrn nechat
navrhnout AI ([AI u dokladu](#ai-u-dokladu)). Takový návrh uloží autor nebo správce tlačítkem Uložit **v každém stavu
dokladu**, i ve schvalování a schváleného; formulář Upravit mění shrnutí dál jen u konceptu a zamítnutého dokladu.

**Hledání** prochází shrnutí jako další zdroj vedle názvu, metadat a textu příloh, ve stejném dotazu a se stejnými
právy (shrnutí vidí ten, kdo vidí doklad). Skóre slova je nejlepší shoda z názvu, metadat a příloh **plus W ×
shoda ve shrnutí**; váha W je `SEARCH_SUMMARY_WEIGHT` v `.env` (výchozí 2, 0 = shrnutí se hledá, ale pořadí
neovlivní). U výsledku se ukáže „shrnutí“ jako zdroj shody.

**Omezení:** shrnutí samo **nevyřeší skloňování**; běžné koncovky řeší od 0.16.0 hledání (viz
[Hledání](#hledání)), střídání samohlásek („pes / psa“) ne. Shrnutí pomůže tam, kde se hledané téma v textu
dokladu vůbec nevyskytuje nebo je roztroušené („krmivo pro psy“ u smlouvy, kde je jen seznam položek v příloze).
Na významové hledání míří samostatný prototyp; žádná funkce Contexica na něm nezávisí.

Pro doklady založené před 0.15.0 se shrnutí **nedopočítává** (stálo by tokeny); případné hromadné dopočítání je
možnost do budoucna a rozhodnutí správce. Od 0.25.0 si ho autor nebo správce může nechat navrhnout po jednom dokladu
v jeho detailu ([AI u dokladu](#ai-u-dokladu)).

### Stav systému a indexace

- **Administrace → Stav systému** — tytéž kontroly jako `php artisan contexico:doctor` (PHP, databáze, úložiště,
  nástroje OCR, fronta a plánovač, konfigurace, adresáře, od 0.30 e-mailové schránky, od 0.29 archiv) a neúspěšné
  úlohy fronty s „Zopakovat neúspěšné úlohy“.
- **E-mailové schránky** (od 0.30, [Import z e-mailu](#import-z-e-mailu)):
  - Kontrola systému má před řádkem Archiv řádek **E-mailové schránky** (oblast E-mailové schránky). Ukazuje jen
    počty, např. „Zapnuté e-mailové schránky: 2, poslední stažení bez chyby.“
  - **Varování**, když zapnutá schránka skončila chybou nebo má varování (akce selhala, server bez MOVE), nebo když
    heslo některé schránky nejde přečíst.
  - **Nikdy chyba:** `contexico:doctor` kvůli schránce nekončí kódem 1 a `contexico:install` kvůli ní nezastaví.
  - Bez schránek je řádek v pořádku („Žádná e-mailová schránka.“).
  - Vedle „Poslední import (sken adresáře)“ je řádek **Poslední stažení e-mailu**, když je některá schránka zapnutá
    nebo už něco stahovala. Totéž vrací `GET /api/admin/system-status` v poli `mail` (zapnuté schránky, počty chyb
    a varování, čas posledního běhu).
  - Od 0.33 počítá řádek zapnutou schránku Microsoft 365 bez platného přihlášení jako schránku s chybou a oblast má
    dvě další kontroly: **adresu přesměrování pro Microsoft 365** (jen když schránka Microsoft 365 existuje, varuje bez
    https i mimo produkční režim) a **zkušební adresy přihlášení** `MAIL_MS_TEST_*` (varování, patří jen na vývojovou
    instanci) — [Adresa Contexica a https](#adresa-contexica-a-https).
  - Kartu **E-mailové schránky** na Přehledu má od 0.33 jen správce, když zapnutá schránka nestahuje ([Stav schránky
    a chyby](#stav-schránky-a-chyby)).
- **Fulltextový index** (od 0.33): oblast Databáze má za řádkem „Fulltextové indexy existují“ kontrolu, že index
  opravdu najde, co obsahuje (`db_fulltext_fresh`):
  - Kontrola jen čte. Z každé tabulky s fulltextem (`documents` – název, hledaný text a souhrn,
    `document_file_texts` – texty příloh, `counterparties` – partneři) vezme nejvýš 1 000 naposledy změněných
    záznamů, 100 nejnovějších a 100 rozložených po celé tabulce. U každého hledá slova z prvních 500 znaků jeho
    vlastního textu, nejdřív to, které je ve vzorku nejvzácnější. Na archivu s 20 000 doklady a 20 000 texty příloh
    trvá asi 1,5 s; stránka ji spouští při otevření a tlačítkem Obnovit.
  - **Varování** (nikdy chyba), když index některý záznam nenajde: „Fulltextový index nenajde některé záznamy
    (nenalezeno N, zkoušeno M; tabulky: …)“. Hledání takové doklady vynechá. Oprava je v [Řešení
    problémů](#řešení-problémů) (řádek Hledání nenajde nové doklady).
  - Záznam bez slova, které index ukládá (jen slova kratší než `innodb_ft_min_token_size` nebo stop slova), se
    nezkouší. Jednotlivý ztracený záznam mimo vzorek kontrola nemusí zachytit.
- **Administrace → Indexace** — stav extrakce textu příloh, chyby a „Zopakovat neúspěšné“ (viz
  [Extrakce textu a OCR](#extrakce-textu-a-ocr)).
- **Kontrola archivu** (od 0.29, [Kontrola archivu](#kontrola-archivu)):
  - Stav systému má za sekcí Fronty oddíl **Kontrola archivu**: poslední a příští kontrola, průběh, souhrn po
    řádcích, chyby a varování s odkazem na doklad a tlačítka **Spustit úplnou kontrolu** a **Doplnit chybějící
    náhledy** ([Kontrola archivu ve Stavu systému](#kontrola-archivu-ve-stavu-systému)).
  - Kontrola systému má poslední řádek **Archiv** (`archive_check`) podle poslední dokončené kontroly: chyba,
    varování, nebo v pořádku; dokud kontrola neběžela, je v pořádku ([Závažnost nálezů a řádek
    Archiv](#závažnost-nálezů-a-řádek-archiv)).
  - Indexace má blok **Uvízlé a nezpracované** s tlačítkem **Znovu zařadit uvízlé a nezpracované přílohy** a u chyby
    „soubor v úložišti chybí“ odkaz na Kontrolu archivu ([Uvízlé texty a chybějící soubory v
    Indexaci](#uvízlé-texty-a-chybějící-soubory-v-indexaci)).
  - Řádek **Přílohy** v sekci Fronty počítá i dávky kontroly archivu (běžně nejvýš jedna čekající a jedna
    zpracovávaná, po pádu dávky i její opakování). Čas „poslední začala“ zapisují jen úlohy příloh, takže běžící
    kontrola nezakryje stojící frontu příloh.
- **Fronty** (od 0.28, [Fronta a plánovač](#fronta-a-plánovač)):
  - Sekce **Fronty** ve Stavu systému ukazuje „Lehké úlohy — čeká N, zpracovává se M“ a „Přílohy (text, OCR,
    náhledy) — čeká N, zpracovává se M, nejdéle čeká X min, poslední začala HH:MM“ (začátek z jiného dne i s datem,
    bez záznamu „zatím žádná nezačala“). Úloha workeru, který spadl, se počítá jako čekající — od konce lhůty
    `retry_after`; úlohy, které čekají na další pokus, se do „nejdéle čeká“ nepočítají. Počet „Úlohy čekající ve
    frontě“ dál sčítá obě fronty. Stránka ukazuje jen počty a časy, nikdy názvy souborů ani obsah úloh; totéž vrací
    `GET /api/admin/system-status` v poli `queues`.
  - Kontrola **Fronta příloh** (`queue_extraction`): varování „Fronta příloh stojí: … déle než 10 minut a žádná
    nezačala.“, když **zároveň** úloha příloh čeká déle než 10 minut **a** žádná úloha příloh nezačala posledních
    10 minut. Během velké dávky čeká poslední sken legitimně desítky minut, varuje se proto jen tehdy, když frontu
    nikdo nebere — typicky chybí worker příloh nebo po aktualizaci na 0.28 běží starý dohled. Nikdy chyba;
    `contexico:install` kvůli ní nezastaví. S `EXTRACTION_TIMEOUT_SECONDS` nad zhruba 570 s se může varování
    na chvíli ukázat i během velmi dlouhého skenu.
  - Kontrola **Dohled služeb** (`supervisor_generation`): varování, když dohled služeb běží se starší verzí, která
    nezná nové volby fronty (aktualizace bez restartu dohledu, [Aktualizace na 0.28](#aktualizace-na-028)).
    Dohled, který neběží (fronta pod systemd nebo supervisorem), je v pořádku. Čte jen stavový soubor dohledu.
  - „Zopakovat neúspěšné úlohy“ vrací úlohy textu, OCR a náhledů do fronty příloh.
  - **Hromadné změny** (od 0.31, [Hromadné změny](#hromadné-změny)): část hromadné změny ve frontě i přepočty
    Propojení a doručení webhooků, které změna zařadí, se počítají mezi lehké úlohy („Lehké úlohy — čeká N,
    zpracovává se M“). Vlastní řádek hromadné změny Stav systému nemá; průběh ukazuje stránka Dokumenty. Část, která
    selhala třikrát, je mezi neúspěšnými úlohami a „Zopakovat neúspěšné úlohy“ je u ní bezpečné: část změny, která už
    neběží, nic nezmění.
- **Text dokumentů Office** (od 0.27, [Text dokumentů Office](#text-dokumentů-office)):
  - Stav systému a `contexico:doctor` mají kontrolu rozšíření PHP pro text Office (`zip`, `xmlreader`). V terminálu
    kontroluje PHP příkazové řádky, ve Stavu systému PHP webového serveru — potřebují je oba (web pro rozpoznání
    souborů, fronta pro čtení textu). Chybějící rozšíření je **varování**, ne chyba, a `contexico:install` kvůli
    němu nezastaví; rada jmenuje balík (`php8.3-zip`, u `xmlreader` `php8.3-xml`).
  - Chybějící `prlimit` dá varování „Nástroj prlimit chybí; text Office se čte bez omezení paměti.“ — i při vypnutých
    miniaturách. Se zapnutými miniaturami zůstane i varování miniatur; každé má jiný důsledek a radu.
  - Indexace ověří PHP pro čtení textu Office (`PHP_CLI_BIN`, jinak výchozí) stejným příkazem, jakým se čte (pod
    `prlimit` a limitem paměti), a ukáže varování, když mu chybí `zip` nebo `xmlreader`, nebo když nejde spustit
    (chybná cesta `PHP_CLI_BIN`, PHP nenastartuje pod limitem paměti). Na serveru s více verzemi PHP bez
    `PHP_CLI_BIN` může webový server ověřit jiné PHP, než jaké spouští fronta — proto tam `PHP_CLI_BIN` nastavte.
    Cestu k PHP stránka ani API neukazují.
  - Když čekají přílohy Office nebo položky Příchozích ve stavu Nová na doplnění textu, ukáže Indexace poznámku
    (ne varování) „Text Office čeká na doplnění – přílohy: N, nové položky Příchozích: M. Doplníte ho příkazem
    `php artisan contexico:index-files --skipped`“. Bez takových záznamů se poznámka neukáže.
- **Moduly ve Stavu systému** (od 0.14.1) — každý aktivní modul má řádek se stavem **v pořádku / varování / chyba**,
  časem posledního úspěšného doručení události, počtem čekajících a selhaných doručení a u modulů s oprávněním
  `usage:write` časem posledního hlášení spotřeby. Stav se počítá jen z údajů Contexica (fronta webhooků a hlášení
  spotřeby), modul se nevolá:
  - **varování** — doručení události za poslední hodinu selhalo, nebo událost čeká na doručení déle než 10 minut;
  - **chyba** — posledních 5 doručení selhalo, nebo se 24 hodin nic nedoručilo, ačkoli události čekají (nejstarší
    nedoručená událost od posledního úspěchu je starší než 24 hodin);
  - modul bez událostí je v pořádku s poznámkou „Zatím nic nedoručeno“.

  U varování a chyby stojí rada podle poslední chyby: modul neodpovídá (běží jeho služba?), adresa je v soukromé
  síti (`MODULES_ALLOW_PRIVATE_NETWORK`), modul vrací chybu HTTP (jeho log, tajemství z poslední aktivace), nebo se
  události vůbec neodesílají (běží plánovač a fronta?). Z adresy modulu se ukáže jen hostitel — nikdy cesta,
  parametry ani přihlašovací údaje. Stejný stav ukazuje jedna řádka u modulu v Administraci → Moduly; běžní
  uživatelé ho nevidí (ani v Příchozích). Hranice jsou konstanty třídy `App\Modules\ModuleHealth`
  (`FAILED_WITHIN_SECONDS`, `PENDING_AFTER_SECONDS`, `FAILED_IN_A_ROW`, `NO_SUCCESS_SECONDS`) a stejné údaje vrací
  `GET /api/admin/system-status` v poli `modules`.

## Nahrávání příloh

Platí od verze 0.32.0. Přílohy se přidávají v panelu **Přílohy** v detailu dokladu (jen u dokladu, který jde upravit:
Koncept nebo Zamítnuto, autor nebo správce) a ve formuláři nového dokladu. Při úpravě dokladu se přílohy nepřidávají.

- **Pole „Přetáhněte soubory sem nebo Vybrat soubory“:** soubory z plochy nebo z pošty stačí přetáhnout do pole
  s přerušovaným obrysem. Když uživatel táhne soubory nad stránkou, pole se zvýrazní, nad polem výrazněji. Klik do pole
  nebo na Vybrat soubory otevře výběr souborů. Soubor puštěný mimo pole stránka ignoruje a prohlížeč ho neotevře
  v nové kartě. Obrázek nebo odkaz tažený uvnitř stránky (např. náhled přílohy) pole nezvýrazní a nepřidá se.
- **Ctrl+V:** mimo textové pole přidá soubory ze schránky do seznamu a oznámí to i čtečce obrazovky („Vloženo ze
  schránky: …“). Snímek obrazovky dostane název `pasted-RRRR-MM-DD-HHMMSS.png` (místní čas), soubor s vlastním názvem
  si ho nechá. V textovém poli (např. Název) vloží Ctrl+V text jako dřív. Schránka se čte jen při Ctrl+V, prohlížeč
  nežádá o žádné oprávnění.
- **Seznam před nahráním:** puštěné, vybrané i vložené soubory se nejdřív načtou do seznamu s názvem, velikostí
  a stavem. Křížkem jde každý odebrat. Nahrají se až po **Nahrát** (detail) nebo **Uložit** (formulář).
- **Předkontrola v prohlížeči:** soubor s nepovoleným typem, prázdný, větší než limit nebo nad počet příloh se
  v seznamu hned označí s důvodem a nepošle se. Texty jsou stejné jako ze serveru; jen u příliš velkého souboru ukáže
  prohlížeč „Soubor je větší než povolený limit.“. Obsah souboru (falešné PDF, heslo, starý formát Office) posoudí
  server až po nahrání. Rozhoduje vždy server.
- **Po jednom s průběhem:** soubory se nahrávají v pořadí seznamu, každý s procenty a stavem Čeká, Nahrává se, Hotovo
  nebo Chyba s důvodem. Chyba jednoho souboru nezastaví ostatní. U výpadku sítě, nedostupného úložiště a limitu je
  **Zkusit znovu**; odmítnutý typ nebo obsah jde jen odebrat. Soubor, který se právě nahrává, přerušit nejde.
- **Detail** po nahrání obnoví tabulku příloh, náhled (první příloha se ukáže) a historii dokladu bez obnovení stránky.
  Když doklad mezitím někdo odešle ke schválení, nahrávání se zastaví, zbylé soubory dostanou důvod „Doklad už nejde
  upravit.“ a pole zmizí. U dokladu, který upravit nejde, pole není a puštění ani Ctrl+V nic nepřidá.
- **Formulář nového dokladu:** Uložit doklad uloží a pak nahraje seznam. Když vše projde, otevře se detail. Když něco
  selže (i soubor odmítnutý předkontrolou), doklad zůstane uložený a formulář ukáže hlášku „Doklad byl uložen, ale
  některé přílohy se nepodařilo nahrát.“ s důvodem u každého souboru a odkazem Detail dokladu. Pod ní zůstane seznam;
  Zkusit znovu nahraje soubor do uloženého dokladu.
- **Odchod ze stránky:** když jsou v seznamu soubory, které jde ještě nahrát, nebo se právě nahrává, prohlížeč se před
  odchodem zeptá.

### Limity nahrávání

| Proměnná | Výchozí | Význam |
|---|---|---|
| `DOCUMENTS_MAX_FILES` | `20` | nejvýš příloh na doklad; předkontrola sčítá přílohy dokladu a seznam |
| `DOCUMENTS_MAX_FILE_SIZE_KB` | `20480` (20 MB) | největší příloha |
| `DOCUMENTS_UPLOADS_PER_MINUTE` | `20` | nahrání za minutu na uživatele |

- **Limit nahrávání:** server po vyčerpání odpoví „příliš mnoho pokusů“. Soubor pak ukáže odpočet „Čeká 35 s (limit)“
  podle serveru (bez údaje 60 s) a nahraje se sám. Když ho server kvůli limitu odmítne třikrát po sobě, skončí chybou
  se Zkusit znovu a nahrávání pokračuje dalším souborem. Do limitu se počítá každý požadavek na nahrání, který server
  zpracuje, i soubor, který odmítne jako neplatný; požadavek odmítnutý kvůli limitu se nepočítá a čekání limit
  neprodlouží. Při výchozích hodnotách (20 za minutu, nejvýš 20 příloh) k čekání běžně nedojde.
- Povolené typy určuje `DOCUMENTS_ALLOWED_TYPES` ([Adresář příchozích (import)](#adresář-příchozích-import)); pole
  i výběr souborů je nabízí samy.

### Omezení nahrávání

- **Náhled PDF:** soubor puštěný přímo nad náhled PDF v pravém sloupci stránka nezachytí. Prohlížeč ho otevře v nové
  kartě a doklad zůstane beze změny. Soubor pusťte do pole v panelu Přílohy.
- **Limity PHP a webserveru** musí být aspoň `DOCUMENTS_MAX_FILE_SIZE_KB`: `client_max_body_size` v nginx,
  `upload_max_filesize` a `post_max_size` v `php.ini` ([Webový server (nginx a PHP-FPM)](#webový-server-nginx-a-php-fpm)).
  Předkontrola je nezná. Nad `upload_max_filesize` ukáže soubor text serveru „… se nepodařilo nahrát (může být větší,
  než server povoluje).“, nad `post_max_size` „Soubor je příliš velký.“ a nad `client_max_body_size` „Soubor je příliš
  velký.“ nebo „Server není dostupný.“. Nízké limity PHP hlásí `php artisan contexico:doctor`.

## Hledání

Platí od verze 0.16.0. **Od verze 0.24 se hledá přímo v seznamu Dokumenty**; samostatná stránka Hledání a její položka
v menu zanikly.

**Kde se hledá.** Hledá se jen **polem hledání v hlavičce**; seznam Dokumenty vlastní pole nemá (od verze 0.24.1).
Na stránce seznamu — i když ho otevřete z typu nebo skupiny v menu (Faktury, Smlouvy, Objednávky…) — pole v hlavičce
hledá přímo v otevřeném seznamu: bez načtení stránky, se všemi jeho filtry, po Enteru, ne při psaní. Pole ukazuje
hledaný text seznamu i po obnovení stránky a po návratu tlačítkem Zpět; křížek v poli smaže jen text, prázdné pole
hledání zruší. Zaškrtávátko **Hledat doslovně** a nápověda k hledání jsou nad seznamem, dokud je zadaný text. Na ostatních
stránkách pole v hlavičce vede do seznamu; z detailu dokladu s sebou nese tento doklad jako souvislost (pro věty
„k této faktuře“). V úzkém okně (do 800 px) má pole v hlavičce vlastní řádek přes celou šířku. Hledaný text
i jeho volby jsou v adrese stránky, takže jde uložit do záložky. Staré odkazy a záložky `/search?…` vedou do seznamu
se vším, co z adresy četla stránka Hledání (text, typ, oddělení, stav, Hledat doslovně, Hledat jen, souvislost,
stránka); nepřihlášený uživatel skončí po přihlášení na přehledu jako u jiných stránek.

**Filtry a řazení.** Pro hledání platí všechny filtry seznamu — typ, skupina, oddělení, stav, autor, Propojení,
obchodní partner, datum založení i hodnoty polí ([Filtry seznamu Dokumenty](#filtry-seznamu-dokumenty)) — a platí i pro
bloky Propojené s a Nalezeno přes souvislost. Nad výsledky je počet nalezených a nabídka **Řadit**: **Podle shody**
(výchozí), **Nejnovější** a **Nejstarší**; bez textu seznam řadí od nejnovějších jako dřív. Každý řádek (v tabulce
i v kartách) ukáže **Nalezeno v** (název, metadata, shrnutí, příloha, číslo dokladu) a úryvek se zvýrazněnými slovy.
**Zrušit filtry** smaže i hledaný text. Prázdné pole nehledá; text bez použitelného slova ukáže hlášku „Zadejte
alespoň jedno slovo o délce alespoň 3 znaků.“ Když doklad souvislosti mezitím zmizel nebo k němu uživatel ztratil
přístup, ukáže se hláška a hledá se v celém archivu. Hledání s textem má limit **60 dotazů za minutu na uživatele**
(`SEARCH_PER_MINUTE`, stejná hodnota jako dialog Přidat související doklad, každý má vlastní počítadlo).

**Co se hledá.** Název dokladu, metadata (hodnoty polí), shrnutí a text aktivních příloh po extrakci (PDF, OCR skenů
a obrázků, od 0.27 i dokumenty Office a LibreOffice — [Text dokumentů Office](#text-dokumentů-office)) — vše v jednom
dotazu a se stejnými právy jako seznam dokladů (doklad najde jen ten, kdo ho smí vidět; počty výsledků počítají jen
viditelné doklady). Slovo se hledá od začátku slova; kratší slova než `innodb_ft_min_token_size` (výchozí 3 znaky)
a stop slova InnoDB (the, with, for…) se vynechají. Operátory fulltextu (`+ - < > ( ) ~ * @`) se ignorují.

**Pořadí výsledků.** Slova bez uvozovek jsou **nepovinná**: doklad se najde, když obsahuje aspoň jedno z nich.
Nahoře jsou doklady, které obsahují **všechna** slova dotazu, pod nimi doklady s **částí** slov (víc shodných slov =
výš), vždy seřazené podle relevance (váha shrnutí viz [Shrnutí dokladu](#shrnutí-dokladu)). Slova mohou být
v názvu, metadatech i v různých přílohách. Text v uvozovkách je **přesná fráze** v rámci jednoho zdroje a doklad ji
musí obsahovat; stejně tak datum v dotazu.

**Tvary slov.** U delších slov se odřízne běžná koncovka (pevný seznam pro češtinu, např. -ové, -ých, -ách, -ami,
-y, -u, a pro angličtinu -s, -es, -ies, -ed, -ing; začátek slova musí mít aspoň 4 písmena) a hledá se začátek
slova: „tonerových kazet“ najde „tonerové kazety“, „svářečské kukly“ najde „svářečská kukla“, „invoices“ najde
„invoice“. Slova s číslicemi a fráze v uvozovkách zůstávají přesné.

**Typ dokumentu v dotazu** (od 0.19.0). Obsahuje-li dotaz **přesně** název
aktivního typu nebo jeho slovo pro hledání (Administrace → Typy dokumentů → Upravit → Propojení → Slova pro
hledání), hledání ho přečte jako filtr: „hledám smlouvy na kancelářské židle“ nebo „contracts for office chairs“
vrátí jen smlouvy. Slovo typu (a výplňková slova na začátku dotazu jako „hledám“, „find all“) se z hledaných slov
vynechá, zbytek dotazu se hledá jako dřív. Nad výsledky je štítek **Typ: Smlouva ×** (nápověda štítku ukáže slovo,
podle kterého vznikl).

- **Křížek** u štítku nebo tlačítko **Hledat doslovně** (také zaškrtávátko stejného jména nad seznamem) hledá znovu celý dotaz jako
  text, bez výkladu; volba zůstane v adrese stránky.
- Porovnává se celé slovo nebo fráze bez ohledu na velikost písmen a diakritiku; zkratky zapsané ve Slovech pro
  hledání velkými písmeny (např. „PO“) musí být v dotazu také velkými. Slovo, které patří více typům, dá jeden štítek
  se všemi.
- Čtou se jen typy, které role uživatele povoluje (správce všechny aktivní); ve skupině otevřené z menu jen typy
  skupiny (slovo jiného typu se hledá jako text). V seznamu jednoho typu se slova typu nečtou.
- **Jiný tvar slova** („fakturách“, „smlouvách“, „invoiced“) filtr nepoužije, jen nabídne odkaz **Hledat jen:
  Faktura**. Odkaz hledá znovu **s filtrem tohoto typu** a nabídnutý tvar slova **z hledaných slov vynechá** —
  „hledám ve fakturách licence monitoringu“ pak hledá jen „licence monitoringu“ mezi fakturami. Nad výsledky je
  štítek **Typ: Faktura ×** jako u přesného slova; křížek nebo Hledat doslovně hledá znovu celý dotaz jako text.
  Volba zůstane v adrese stránky, nové hledání z formuláře ji zruší.
- **Dotaz jen ze slova typu** („smlouvy“, i krátké „PO“) nevrátí chybu ani výsledky: ukáže štítek, „Dotaz obsahuje
  jen typ dokumentu — dopište, co v dokladech hledáte“ a u jednoho typu odkaz **Zobrazit všechny doklady typu
  Smlouva** (seznam dokladů filtrovaný typem).
- **Nic se nevykládá**, když je v dotazu text v uvozovkách, když je zapnuté Hledat doslovně, když je typ zvolený
  ve filtru seznamu (ten má přednost) nebo když se hledá v souvislostech dokladu (Najít související). Čísla dokladů a věty o souvislosti („smlouva k faktuře FV-2026-0042“) fungují jako
  dřív ([Propojení dokladů](#propojení-dokladů)). Dialog Přidat související doklad v detailu a hledání modulů přes
  externí API slova typu nevykládají.

**Nalezeno přes souvislost** (od 0.19.0). Filtruje-li hledání typ (štítkem nebo typem ve filtru seznamu) a v dotazu
zbývají další slova, ukáže se pod výsledky blok **Nalezeno přes souvislost**: doklady filtrovaného typu, které hledaný
text samy neobsahují, ale mají vazbu (jeden krok) na doklad jiného typu, který ho obsahuje — např. smlouva, jejíž
propojená objednávka uvádí „kancelářské židle“. U každého je „přes:“ a doklad, přes který se našel (typ a číslo,
u dokladu bez čísla název). Text se hledá nejvýše ve 100 nejlepších dokladech jiných typů, blok má nejvýše 20
dokladů a filtry seznamu platí pro výsledné doklady. Oba doklady musí uživatel vidět v seznamech — skrytý
doklad nic nepřidá ani neprozradí.

**Měření hledání podle typu** (2026-11-08, 252 skutečných dokladů vývojové instance; 10 českých a 10 anglických
dotazů „typ + předmět“ i očekávané doklady sestavil vývojář, ne uživatel): štítek správně 17 ze 17, nabídka typu 3
ze 3, žádný chybný štítek. Přesnost dotazů se štítkem 70 % (česky 86 %, anglicky 55 %) proti 5 % při doslovném
hledání, úplnost 96 % proti 100 %; dotaz na věc, která v archivu není („objednávky na mytí oken“), vrátí 0 dokladů
místo 132. Odpověď s výkladem typu trvala v mediánu 111 ms.

**Data.** Datum se najde, i když je v dotazu napsané jinak než v dokladu. Rozpoznané zápisy: `17. 10. 2026`,
`17.10.2026`, `17. října 2026` (všechny pády názvů měsíců), `2026-10-17`, `October 17, 2026`, `17 Oct 2026`,
`17 October 2026`, `10/17/2026`. Zápis s lomítkem, kde jsou obě čísla 1–12 (`03/04/2026`), je nejednoznačný:
uloží se i hledá v **obou** výkladech (3. dubna i 4. března). Hodnoty polí typu datum se hledají stejnou cestou.
Rozpoznaná data se ukládají do tabulky `document_dates` (uložený text dokladu se nemění) a obnovují se samy při
každé změně názvu, metadat, shrnutí, přílohy nebo jejího textu. U výsledku se ukáže zdroj shody a zvýrazněné datum.
Od 0.28 se data dokladu přepočítávají až po potvrzení uložení, se zámkem dokladu: dvě přílohy jednoho dokladu
zpracované najednou ani doklad uložený v téže chvíli, kdy fronta ukládá text jeho přílohy, tak žádné datum neztratí.
Když server nebo proces spadne právě mezi uložením a přepočtem, zůstanou data dokladu zastaralá do jeho dalšího
uložení; napraví je `php artisan contexico:index-files --dates` (níže).

**Přestavba indexu dat.** Po aktualizaci na 0.16.0 jednou spusťte:

```bash
php artisan contexico:index-files --dates
```

Příkaz znovu spočítá data všech dokladů. Je **idempotentní** (opakovaný běh dá stejný výsledek, lze ho spustit
kdykoli znovu) a běží **bez výpadku**: hledání funguje i během něj a data každého dokladu se vymění v jedné
transakci. Na 112 dokladech trval méně než 1 s. Dokud přestavba neproběhne, najdou se podle data jen doklady
uložené po aktualizaci.

**Výkon.** Test `tests/Feature/SearchPerformanceTest.php` drží strop `MAX_MS` = 1 000 ms na dotaz nad 1 000 doklady
s přílohami (nejlepší ze tří běhů); na vývojovém stroji trvají dotazy 27–48 ms. Strop zachytí ztracený index nebo
dotaz, který čte všechny texty, ne drobné výkyvy.
Měření 0.24.0 (`scripts/search-benchmark.sh`, 10 000 dokladů s 30 000 přílohami): hledání v seznamu s filtry trvá
stejně jako samotné hledání předtím; filtr **Propojení** (s propojením, bez propojení, ke kontrole) se ve verzi 0.24
zrychlil — na 10 000 dokladech z 15 s na 60 ms, samostatně i při hledání.

**Známá omezení.**

- **Střídání samohlásek** a nepravidelné tvary se nenajdou: „kukla“ × „kukel“, „pes“ × „psa“. Pomůže hledat
  začátek slova („kuk“).
- **Negace** se nevyhodnocuje: v dotazu „bez mytí oken“ se slova „mytí oken“ hledají, ne vylučují.
- **Rozsahy dat a relativní data** („minulý měsíc“, „říjen 2026“) se nerozpoznají; datum musí mít den, měsíc i rok.
- Odříznutí koncovky může najít i jiné slovo se stejným začátkem a částečné shody přidají pod plné shody další
  doklady; pro přesné hledání použijte uvozovky.
- I při filtru typu zůstávají slova předmětu nepovinná: obecné slovo v dotazu („služby“, „software“) přidá doklady
  typu, které mají jen to slovo. Uvozovky výklad typu vypnou — pro přesné hledání zvolte typ ve filtru seznamu a předmět
  dejte do uvozovek.
- Typ se pozná jen podle přesného slova: tvary, které lidé píší (množné číslo, „purchase orders“ vedle „purchase
  order“), doplňte do Slov pro hledání u typu (nebo je nechte [navrhnout AI modulem](#propojení-dokladů)).
- Koncovky jsou jen pro češtinu a angličtinu; ostatní jazyky se hledají od začátku slova.

## Filtry seznamu Dokumenty

Platí od verze 0.23.0. Seznam Dokumenty (i skupina v menu) má vedle Typu, Oddělení, Stavu, Propojení a Autora
tlačítko **Další filtry**. Panel nabízí:

- **Založeno:** Kdykoli, Tento měsíc, Minulý měsíc, Toto čtvrtletí, Letos, nebo vlastní rozsah od–do. Obě hranice
  platí včetně a jedna smí chybět. „Toto čtvrtletí“ je kalendářní čtvrtletí, „Letos“ kalendářní rok.
- **Obchodní partner:** našeptávač registru (stejně jako v detailu dokladu) a jako první volba **Bez obchodního
  partnera** = doklady typů se zapnutým přepínačem Obchodní partneři, které už mají partnery spočtené a žádného nemají
  (doklad, který na výpočet teprve čeká, mezi ně nepatří). Sekce se ukáže jen tam, kde jsou obchodní partneři
  k dispozici (vyplněná Naše firma a aspoň jeden typ s přepínačem).
- **Pole typu:** po výběru typu (nebo ve skupině v menu s jediným typem) pole aktuální verze typu kromě odkazů na
  oddělení a uživatele. Ovládání podle datového typu:
  - **datum** — stejné předvolby jako Založeno, nebo od–do;
  - **číslo** — od–do, píše se jako ve formuláři dokladu (česky „1 000,50“, anglicky „1,000.50“);
  - **částka** — měna a od–do. Měna je u rozsahu povinná a částky v jiné měně se nepřepočítávají; když uživatel
    vyplní od nebo do, měna se předvybere (naposledy použitá v tomto prohlížeči, jinak měna výchozího
    jazyka instance). Samotná zvolená měna je také filtr („jen v EUR“);
  - **výběr** — volby aktuální verze; „Libovolná“ = bez filtru;
  - **text** — **obsahuje slova** (každé slovo musí být začátkem slova v poli, na velikosti písmen a diakritice
    nezáleží, koncovky se berou jako v Hledání: „Netkraje“ najde „Netkraj Studio“; slova se dělí na všem kromě písmen
    a číslic, v poli je ale slovo i spojení s podtržítkem, jako to bere fulltext: „FV_2026_001“ je jedno slovo) nebo
    **je přesně** (celá hodnota pole bez ohledu na velikost písmen, diakritiku a okrajové mezery). Krátké kódy hledejte
    volbou Je přesně; „obsahuje slova“ potřebuje aspoň jedno slovo od 3 znaků a bere nejvýš 8 slov.

Pravidla, která platí pro všechny filtry polí:

- **Verze typu:** filtr se počítá jen u dokladů ve verzích typu, kde má pole **stejný datový typ** jako v aktuální
  verzi. Doklad starší verze, kde bylo pole třeba číslem a teď je částkou, filtru pole nevyhoví.
- **Chybné uložené hodnoty** (nemožné datum, prázdný text, číslo uložené jako text, částka bez měny) filtru nevyhoví
  a seznam nespadne.
- **Časové pásmo:** dny (Založeno i pole typu datum, „dnes“ u předvoleb) se počítají v časovém pásmu prohlížeče;
  doklad založený 1. 11. v 0:30 tedy patří do listopadu. Do adresy se pásmo nepíše.
- **Obchodní partner s typem, který partnery nesleduje,** ukáže hlášku „Typ „X“ nesleduje obchodní partnery.“ místo
  prázdného seznamu (od 0.23; bez typu nebo jen se skupinou se takové typy jako dřív vynechají).
- **Štítky:** každý filtr panelu má nad seznamem štítek s křížkem; neplatný filtr z adresy zůstane štítkem
  s hláškou. **Zrušit filtry** smaže vše kromě skupiny z menu a odkazu „souvisejících s“.
- **Adresa je záložka:** filtry jsou v adrese stránky (`created_period`, `fields[klíč][operátor]` …), takže je jde
  uložit do záložek prohlížeče, poslat odkazem a obnovení stránky ani tlačítko Zpět prohlížeče o ně nepřijde.
  **Tlačítko Zpět v detailu dokladu** vrátí na seznam s posledními filtry (pamatuje si je karta prohlížeče, zvlášť
  pro každého uživatele); v nové kartě vede na seznam bez filtrů.
- **Viditelnost:** filtry nic neodkrývají. Počítají se jen z dokladů, které uživatel smí vidět podle své role, a počet
  ve stránkování odpovídá výsledku.

**Zátěž a limity.** Filtr pole je jediná podmínka seznamu bez indexu (hodnoty polí jsou v JSON dokladu). Každý příkaz
dotazu s filtrem pole má proto **strop 5 sekund**; po něm seznam ukáže „Filtr trval příliš dlouho. Zužte ho (typ,
období) nebo to zkuste později.“ a databázi dál nedrží. Na jednoho uživatele platí **nejvýš 60 dotazů s filtrem pole
za minutu** (`FILTER_FIELDS_PER_MINUTE` v `.env`); ostatní filtry a Přehled tento limit nečerpají. Změřeno na 20 000
dokladech, z toho 8 000 faktur ve třech verzích typu (`bash scripts/filter-benchmark.sh`, jen nad testovací databází):
přes API do 0,45 s na dotaz u správce i u rolí s omezenou viditelností (nejpomalejší je částka a „je přesně“, kde se
čte hodnota u všech dokladů typu).

### Moje filtry

Platí od verze 0.26.0. Každý uživatel si nastavený seznam Dokumenty (i ve skupině z menu) uloží tlačítkem **Uložit
tento filtr** v řádku tlačítek filtrů pod vlastním názvem. Uložené filtry má v menu pod Dokumenty v bloku **Moje
filtry** za skupinami, ve stejné sbalitelné části; odkaz vede na `/documents?filter=ID`. Otevření filtru načte jeho
podmínky a spustí běžný seznam: výsledek se pokaždé počítá znovu, jen z dokladů, které uživatel smí vidět právě teď.
Filtry jsou uložené na serveru u účtu, ne v prohlížeči, takže je uživatel má po přihlášení na kterémkoli zařízení
(jiná otevřená karta uvidí změnu po obnovení stránky).

**Co se ukládá**

- Podmínky seznamu: typ, skupina z menu, oddělení, stav, Propojení, autor (filtruje jen správce), obchodní partner
  i „Bez obchodního partnera“, Založeno a podmínky polí typu.
- Hledaný text s volbami **Hledat doslovně** a **Hledat jen**. Při otevření se text čte znovu podle dnešních typů,
  stejně jako ručně zadané hledání. Když Hledat jen pro tento text už nic nenabídne (například po přejmenování typu),
  neuplatní se a otevřený filtr ukáže „Hledat jen: <typ> se pro tento text neuplatnilo.“
- Řazení, jen spolu s hledaným textem (podle shody, nejnovější, nejstarší).
- Ukládá se vždy poslední úspěšně načtený seznam (stav v adrese), nikdy změny formuláře, které uživatel nepoužil
  tlačítkem Filtrovat, ani neuplatněný návrh asistenta filtrů; na neuplatněné změny upozorní dialog uložení.
- **Období** (Tento měsíc, Minulý měsíc, Toto čtvrtletí, Letos — u Založeno i u pole typu datum) se uloží slovem a dny
  se dopočtou při každém otevření v **časovém pásmu prohlížeče**, stejně jako u ručně nastaveného seznamu. „Tento
  měsíc“ tak po přelomu měsíce ukáže nový měsíc a na zařízení v jiném pásmu platí dny toho pásma. Vlastní rozsah od–do
  je pevný. Pásmo se neukládá.
- **Známé omezení (hypotéza, nereprodukováno):** kdyby správce zvýšil nejkratší délku slova fulltextového indexu
  (`innodb_ft_min_token_size`) a index přestavěl, uložený hledaný text jen z dnes už příliš krátkých slov by při
  otevření filtru dal hlášku hledání „Zadejte alespoň jedno slovo o délce alespoň … znaků.“ a prázdný seznam.
  Uživatel text v poli hledání v hlavičce upraví, hledání spustí a filtr uloží tlačítkem **Uložit změny**.

**Co se neukládá:** „Související s …“ (kotva jednoho dokladu z Najít související, `related_to`), souvislost s dokladem
z hledání v hlavičce detailu dokladu (`context_document`) a „nové doklady od data z přehledu“ (`created_after`, okamžik, od kterého
Přehled počítá nové doklady; do seznamu se dostane jen adresou). Server je vynechá ještě před kontrolou podmínek
a dialog uložení řekne „Neuloží se: …“. Když po nich žádná podmínka nezbude, tlačítko Uložit tento filtr se neukáže. Uložené podmínky proto nikdy
neobsahují id dokladu. Neukládají se ani štítky slov typu z hledání (počítají se při každém hledání), stránka seznamu
a zobrazení tabulka/karty.

**Název, počet a pořadí**

- Název má 1–60 znaků po oříznutí a sloučení mezer. U jednoho uživatele je jedinečný bez ohledu na velikost písmen
  a diakritiku („Schválené“ a „schvalene“ jsou stejný název); dva uživatelé smějí mít stejný název.
- **Nejvýš 30 filtrů na uživatele**, pevně v kódu (bez proměnné `.env`), i při ukládání ze dvou karet najednou.
  Další filtr dostane „Máte už 30 filtrů. Nějaký smažte.“
- Nový filtr je v menu poslední. Pořadí mění dialog **Spravovat filtry** (tlačítko vedle přepínače zobrazení, ukáže se
  od dvou filtrů). Menu ukazuje jen názvy, bez počtů dokladů a bez značek problémů.
- Otevřený filtr má nad formulářem lištu s názvem, „neuložené změny“ (načtený seznam se od uloženého liší), **Uložit
  změny**, **Uložit jako nový**, **Přejmenovat** a **Smazat** (s potvrzením). Smazání otevřeného filtru nechá jeho
  podmínky v seznamu; **Zrušit filtry** filtr zavře.

**Filtr je osobní a neaudituje se**

- Filtr vidí, otevře a mění jen ten, kdo ho uložil. Ani správce nemá cestu k cizím filtrům: Administrace je neukazuje
  a cizí filtr odpoví stejně jako neexistující (HTTP 404). Kdo dostane odkaz s `filter=` od kolegy, uvidí „Uložený filtr
  už neexistuje.“ a seznam jen s podmínkami, které adresa nese vedle `filter`.
- Osobní filtry se **neauditují**, stejně jako volba jazyka: uložení, změna, přejmenování, přeřazení ani smazání nic
  nezapíše do [Auditu](#audit), protože název i hledaný text mohou být citlivé. Hledaný text je jako dosud v adrese
  stránky a v dotazu seznamu, a tedy i v přístupovém logu webového serveru.
- Filtry jsou v **záloze databáze** (tabulka `document_filters`: vlastník, název, podmínky, řazení, pořadí). Kdo má
  přístup k databázi nebo k její záloze, přečte názvy a hledané texty všech uživatelů.
- **Deaktivovaný uživatel** o filtry nepřijde: nikdo je nevidí a po reaktivaci jsou zpět. Uživatelé se nemažou
  ([Uživatelé](#uživatelé)); filtry by smazal jen ruční výmaz řádku uživatele v databázi (cizí klíč s kaskádou).

**Když filtr nejde použít (přeškrtnutý štítek).** Při otevření server zkontroluje uložené podmínky podle dnešního
stavu pro toho, kdo filtr otevírá. Když některá neplatí, seznam se **nespustí** (výsledek se nikdy tiše nerozšíří)
a nad formulářem je blok **Tento filtr teď nejde použít**: každá taková podmínka má štítek s ikonou varování,
přeškrtnutým popisem, vysvětlením a křížkem. Po odebrání posledního přeškrtnutého štítku se seznam spustí sám, filtr
ukáže „neuložené změny“ a Uložit změny ho opraví. Přejmenovat a Smazat fungují i předtím. Dokud přeškrtnutý štítek
zbývá, tlačítka uložení se neukážou; podmínku s problémem server neuloží ani přes API (HTTP 422). Problém je:

- smazaná skupina, nebo skupina, ve které role uživatele nemá žádný typ;
- obchodní partner, kterého uživatel nevidí — smazaný, sloučený do skrytého, nebo bez dokladu v jeho seznamu (všechny
  vypadají stejně); obchodní partner nebo „Bez obchodního partnera“ u typu, který obchodní partnery přestal sledovat,
  a „Bez obchodního partnera“ při vypnutých obchodních partnerech;
- podmínka pole, kterou dnešní verze typu nepřijme: pole, které aktuální verze nemá, změněný datový typ, volba, která
  není v žádné verzi typu, neaktivní měna a další chyby kontroly pole (například částka bez měny);
- filtr podle autora u uživatele, který už není správce;
- **typ** (i v Hledat jen), který role uživatele nemá, nebo který už neexistuje. Toto pravidlo platí **jen pro uložené
  filtry**: seznam z adresy nebo záložky s takovým typem dál ukáže prázdný seznam jako dřív, uložený filtr místo toho
  ukáže štítek. Štítek typu nese i podmínky polí typu („Typ dokumentu a podmínky jeho polí“) a odebere je s sebou;
  pole a sledování obchodních partnerů u takového typu se už nezkoušejí.

**Problém není** deaktivovaný typ nebo oddělení (jejich doklady existují a seznam je ukáže), volba výběru ze starší
verze typu (seznam ji přijme) ani Hledat jen, které se pro text neuplatní (poznámka výše). Štítky neprozradí nic, co
uživatel nevidí: štítek typu, skupiny a obchodního partnera neukáže název, smazaný a skrytý obchodní partner dají
stejnou odpověď a neexistující typ i typ mimo roli také; štítek pole ukáže klíč pole a uloženou hodnotu. Typické
příčiny na straně správce: nová verze typu bez pole nebo volby, smazaná skupina, typ odebraný z role, změna role
uživatele (projeví se při dalším otevření filtru), sloučení obchodních partnerů.

Adresa s `filter` a s podmínkami (obnovení stránky, Zpět z detailu dokladu) se řídí podmínkami adresy jako ručně
nastavený seznam, včetně dnešních hlášek o smazané skupině nebo skrytém obchodním partnerovi; filtr je otevřený kvůli
názvu a uložení a neuložená změna tak obnovení stránky i Zpět přežije.

**Tabulka a zátěž.** Filtry jsou v tabulce `document_filters`, kterou přidává migrace verze 0.26.0 ([Aktualizace na
0.26](#aktualizace-na-026)). Menu je čte jedním malým dotazem podle indexu (`/api/me` na každé stránce). Otevření
filtru přidá jeden požadavek a jinak je to běžný dotaz seznamu se všemi limity výše.

## Hromadné změny

Platí od verze 0.31.0. V seznamu **Dokumenty** (i ve skupině z menu) uživatel zaškrtne doklady, nebo vezme všechny
podle filtru, a jedním krokem jim změní **oddělení**, **hodnotu jednoho pole** nebo **obchodního partnera**. Před
potvrzením vidí náhled: které doklady se změní, které se přeskočí a proč. Každý změněný doklad má změnu ve své
historii a celou hromadnou změnu jde jednou vrátit.

- **Stejná pravidla jako v detailu dokladu.** Hromadnou změnu může začít každý přihlášený, ale změní jen doklady, které
  by směl upravit v detailu (správce nebo autor dokladu). Oddělení a hodnotu pole jen u dokladu ve stavu Koncept nebo
  Zamítnuto, obchodního partnera v každém stavu. Hodnoty ověřuje a převádí stejná služba jako detail, takže hromadná
  změna neuloží doklad, který by detail neuložil.
- **Doklad po dokladu.** Každý doklad se mění ve vlastní krátké transakci; doklad, který nevyhovuje, se přeskočí
  s důvodem a ostatní se změní. Jedna transakce přes víc dokladů nikdy nevznikne.
- **Co hromadná změna neumí:** odeslat ke schválení, změnit typ, název, shrnutí, přílohy nebo autora, změnit víc polí
  najednou, počítat hodnoty (přičítání, nahrazování textu), mazat doklady. Hromadné akce v Příchozích nejsou.

### Výběr dokladů a limit

- **Zaškrtávátka:** tabulka má první sloupec se zaškrtávátky, karty zaškrtávátko v rohu (jen v seznamu Dokumenty,
  karty na Přehledu ho nemají). Zaškrtávátko v záhlaví tabulky vybere celou stránku (v zobrazení karet se zaškrtává
  po jedné). Zaškrtávátka vidí každý; zda doklad smí změnit, řekne až náhled.
- **Výběr přes stránky:** zaškrtnuté doklady zůstanou vybrané při přechodu na jinou stránku a při změně řazení. Výběr se
  zruší tlačítkem Filtrovat, změnou hledaného textu, skupiny v menu nebo uloženého filtru (každým nově načteným seznamem
  s jinými podmínkami), po skončení hromadné změny a při odchodu ze stránky. Samotné psaní do formuláře filtru výběr
  nezruší.
- **Lišta výběru** nad tabulkou: „Vybráno: 3“, **Zrušit výběr** a akce **Změnit oddělení**, **Změnit hodnotu pole**
  a **Obchodní partner** (jen tam, kde jsou obchodní partneři k dispozici, stejně jako filtr Obchodní partner).
- **Vybrat všech N podle filtru:** když je vybraná celá stránka a seznam má víc dokladů, lišta nabídne „Vybrat všech
  N dokladů podle filtru“. Filtr je poslední úspěšně načtený seznam včetně časového pásma prohlížeče, nikdy rozpracovaný
  formulář. Potom lišta ukazuje „Vybráno všech N dokladů podle filtru“ a jednotlivá zaškrtávátka nejdou odškrtnout;
  Zrušit výběr vrátí prázdný výběr. Volba se nenabídne:
  - s hledaným textem — lišta řekne „S hledaným textem lze vybrat jen zaškrtnuté doklady.“ (zaškrtávat po stránkách jde);
  - bez podmínky filtru — „Bez podmínky filtru nelze vybrat všechny doklady. Zužte seznam aspoň jednou podmínkou.“
    Podmínkou je typ, skupina v menu, oddělení, stav, autor (filtruje jen správce), Propojení, obchodní partner i „Bez
    obchodního partnera“, Založeno, pole typu, „Související s …“ a nové doklady z odkazu na Přehledu. Hledaný text,
    Hledat doslovně, Hledat jen a souvislost z hledání v detailu dokladu podmínkou nejsou;
  - když se formulář filtru liší od načteného seznamu, během načítání, po chybě načtení a nad limitem.

  Server totéž hlídá sám: filtr bez podmínky, s hledaným textem nebo s neznámou podmínkou odmítne a nic nezmění.
- **Limit:** jedna změna smí mít nejvýš **500 dokladů** (zaškrtnutých i podle filtru). Hodnotu 1–1 000 nastavuje správce
  v Administrace → Nastavení → **Hromadné změny** ([Nastavení aplikace](#nastavení-aplikace)). Na hranici lišta řekne
  „Najednou jde změnit nejvýš 500 dokladů.“, další doklad zaškrtnout nejde a „Vybrat všech N“ se nenabídne. Zaškrtávátko
  stránky, když se celá stránka do limitu nevejde, nezaškrtne nic. Snížil-li správce limit mezitím, server výběr odmítne
  („Najednou jde změnit nejvýš 10 dokladů (vybráno: 26).“), stránka načte nový limit a lišta napíše „Výběr je větší, než
  správce nyní dovoluje. Odškrtněte část dokladů.“ Jinak se nový limit na stránce projeví nejpozději po jejím novém
  otevření. Vrácení změny limit neomezuje a běžící změnu nová hodnota neovlivní.
- **Co uživatel nevidí, neexistuje:** doklad, který uživatel v seznamu Dokumenty nenajde (třeba vlastní doklad typu,
  který jeho role už nemá, i když by ho v detailu ještě upravil), je v náhledu i ve výsledku jen v počtu „Nenalezeno“,
  nikdy jménem. Doklad, který vidí, ale upravit nesmí, je „Cizí doklad“ s názvem.
- **Výběr se vyhodnotí při náhledu a znovu při potvrzení.** Když se mezitím liší (doklad přibyl nebo ubyl, posunulo se
  období „Tento měsíc“), nic se nezmění a dialog řekne „Výběr se mezitím změnil, zkontrolujte náhled znovu.“ s novým
  náhledem. Změna dokladu, která ho z výběru nevyřadí (například zaškrtnutý doklad mezitím odeslaný ke schválení), nový
  náhled nevyžaduje; doklad se přeskočí s důvodem. Po potvrzení je seznam dokladů změny pevný a znovu se nevyhodnocuje, ani když změna mění oddělení nebo
  obchodního partnera, podle kterých filtr zužoval.

### Akce hromadné změny

- **Změnit oddělení:** nové oddělení jen z aktivních. Metadata dokladu se nemění ani neověřují.
- **Změnit hodnotu pole:** jen když je načtený seznam zúžený na jeden typ — filtr Typ, nebo skupina v menu s jediným
  typem; jinak je tlačítko neaktivní s nápovědou „Zvolte v Dalších filtrech jeden typ“. Pole se vybírá z aktuální verze
  typu (povinné má hvězdičku) a hodnota se zadává stejným prvkem jako v detailu (text, číslo, datum, částka s měnou,
  výběr, oddělení, uživatel); odkaz na oddělení nebo uživatele jen na aktivní. Jedna změna = jedno pole a jedna hodnota.
  - **Vymazat hodnotu** jen u nepovinného pole; pole z dokladu zmizí stejně jako v detailu.
  - Hodnotu v nesprávném tvaru (například číslo poslané přes API jako text „1250“) odmítne už náhled.
  - Po změně se ověří **celá metadata dokladu** jako při uložení v detailu. Doklad s jinou neplatnou uloženou hodnotou
    (například měna, kterou správce mezitím vypnul) se přeskočí „Jiné pole dokladu není platné, opravte ho v detailu“.
    Doklad, který novou hodnotu už má, je „Už mají tuto hodnotu“ a jeho ostatní pole se neověřují.
  - Doklad ve verzi typu bez pole se přeskočí „Pole v této verzi typu není“, s jiným datovým typem pole „Pole má v této
    verzi jiný typ“, s volbou výběru, kterou jeho verze nezná, „Hodnota pro tento doklad neplatí“.
  - Změna pole přepočítá data dokladu pro hledání podle data a u dokladů, kterých se Propojení týká (typ s Propojením
    nebo účastí na propojení, doklad s vazbou), zařadí přepočet Propojení (čísla, IČO a DIČ, automatičtí obchodní
    partneři, kontroly vazeb), stejně jako uložení v detailu.
- **Obchodní partner** — dvě volby, obě v každém stavu dokladu, jako [ruční výběr v detailu
  dokladu](#ruční-výběr-v-detailu-dokladu):
  - **Nastavit partnera:** jeden obchodní partner z evidence (stejný našeptávač jako filtr Obchodní partner) nahradí
    všechny obchodní partnery dokladu ručním výběrem. Partner s identifikátorem Naší firmy nejde.
  - **Vrátit automaticky určené partnery:** zruší ruční výběr a vrátí obchodní partnery podle IČO a DIČ dokladu. Doklad
    bez ručního výběru je „Už mají tuto hodnotu“.
  - Typ bez obchodních partnerů → „Typ dokumentu nemá obchodní partnery“. Bez Naší firmy akce nejde vůbec („Obchodní
    partnery nelze měnit, dokud správce nevyplní Naši firmu.“). Doklad se neukládá (metadata, datum úpravy a stav
    zůstávají) a modulům nejde žádný webhook, jako v detailu.

### Náhled a důvody přeskočení

Po volbě akce a hodnoty tlačítko **Zobrazit náhled** ukáže, co by se stalo, a nic nezmění: „Změní se: 120 · Už mají
tuto hodnotu: 5 · Přeskočí se: 30 · Nenalezeno: 2“, přeskočené po důvodech s počty a pod tím nejvýš 20 názvů dokladů ke
změně a 20 přeskočených s důvodem (u velké změny navíc „Víc než 50 dokladů se zpracuje po částech ve frontě úloh;
průběh uvidíte nad seznamem.“). **Potvrdit** otevře dialog s počtem, například „Změnit oddělení u 120 dokladů?“. Když
se nezmění nic, potvrdit nejde.

Na 500 dokladech trvá náhled na malém serveru sekundy (změřeno na vývojovém stroji s procesorem Celeron J3455: změna
pole 5–6 s, obchodní partner 3–4,5 s, oddělení asi 2 s).

| Důvod v rozhraní | Kód | Kdy |
|---|---|---|
| Cizí doklad | `forbidden` | uživatel doklad vidí, ale v detailu by ho upravit nesměl (není správce ani autor) |
| Doklad je ve schvalování nebo schválený | `state` | oddělení a pole jen u konceptu a zamítnutého dokladu |
| Jiný typ dokumentu | `other_type` | hodnota pole: doklad jiného typu, než je typ změny |
| Pole v této verzi typu není | `field_missing` | verze typu dokladu pole nemá |
| Pole má v této verzi jiný typ | `field_type_differs` | ve verzi dokladu má pole jiný datový typ |
| Typ dokumentu nemá obchodní partnery | `counterparties_off` | typ má vypnutý přepínač Obchodní partneři |
| Doklad se od změny změnil | `changed_since` | jen vrácení: doklad už nemá hodnotu, kterou změna zapsala |
| Hodnota pro tento doklad neplatí | `invalid_value` | nová hodnota neprojde pravidly pole ve verzi dokladu |
| Pole je povinné, prázdnou hodnotu nelze vrátit | `required_field` | jen vrácení: pole bylo před změnou prázdné a dnes je povinné |
| Jiné pole dokladu není platné, opravte ho v detailu | `other_field_invalid` | jiná uložená hodnota dokladu by neprošla ani v detailu |
| Oddělení už není aktivní (u vrácení „Původní oddělení už není aktivní“) | `department_inactive` | cílové oddělení správce mezitím deaktivoval; u vrácení původní oddělení |
| Obchodní partner už není dostupný | `partner_unavailable` | partnera (u vrácení původního) autor změny už nevidí, nebo už neexistuje |
| Obchodní partner nese identifikátor Naší firmy | `ours` | partner (u vrácení původní) mezitím nese IČO nebo DIČ Naší firmy |
| Není vyplněná Naše firma | `our_company_missing` | Naši firmu někdo vymazal během zpracování |
| Nenalezeno | `not_found` | autor změny doklad v seznamu nevidí (nebo už nevidí) |
| Doklad se právě upravoval, zkuste to znovu | `conflict` | doklad držel jiný proces (uložení v detailu, přepočet) a nevyšel ani třetí pokus |
| Doklad se nepodařilo změnit | `error` | neočekávaná chyba, podrobnosti v `storage/logs`; tři takové po sobě ukončí běh a zbytek převezme nebo zopakuje fronta |
| Zastaveno | `stopped` | změnu někdo zastavil dřív, než došla na doklad |
| Autor změny se už nemůže přihlásit | `actor_inactive` | autor byl deaktivován nebo musí změnit heslo |

„Už mají tuto hodnotu“ (u vrácení „Už mají původní hodnotu“) se mezi přeskočené nepočítá: doklad se nezmění a nic se
nezapíše.

### Malé a velké změny, fronta

- **Malá změna** (nejvýš 50 dokladů) běží hned v požadavku, nejvýš asi **5 s** (rozpracovaný doklad doběhne), a dialog
  ukáže výsledek („Změněno: 45 · Beze změny: 2 · Přeskočeno: 3“). Co za 5 s nestihne (typicky změna pole u dokladů
  s velkými texty OCR — 50 takových dokladů trvalo na vývojovém stroji asi 10 s), převezme fronta a stránka ukáže
  průběh. Totéž po neočekávané chybě.
- **Velká změna** (víc než 50 dokladů) jde hned do fronty: nejdřív „Čeká na zpracování“, pak „Zpracováno 120 z 500“.
  Zpracovává se **po částech nejvýš 50 dokladů a 15 s** ve frontě lehkých úloh (`default`); další část se zařadí na
  konec fronty, až předchozí skončí. Jiná lehká úloha tak čeká nejvýš na rozpracovanou část a na úlohy zařazené před ní,
  ne na celou změnu. Žádná nová fronta ani worker; potřeba je jen běžící worker lehkých úloh
  ([Fronta a plánovač](#fronta-a-plánovač)).
- **Průběh:** pruh nad seznamem ukazuje vlastní běžící nebo čekající změnu i bez výběru a po návratu na stránku; dokud
  běží, akce lišty výběru nejsou aktivní („Akce půjdou spustit, až vaše hromadná změna doběhne.“). Když tep fronty
  není čerstvý, pruh varuje „Fronta úloh zřejmě neběží; změna se zpracuje, až ji správce spustí (Stav systému, Fronta
  a plánovač).“ Po skončení stránka výběr zruší a seznam načte znovu (změněné doklady už filtru nemusejí odpovídat).
- **Naráz běží jedna hromadná změna v celé instalaci**, i malá. Kdo chce začít jinou, dostane „Právě probíhá jiná
  hromadná změna (zpracováno 120 z 500). Zkuste to po jejím dokončení.“ (správce i se jménem autora). Náhled jde i během
  cizí změny; úprava jednoho dokladu v detailu jde vždy.
- **Hromadné změny** — tlačítko v řádku tlačítek nad seznamem (i bez výběru) otevře posledních 20 změn: běžný uživatel
  své, správce všechny s autorem. Řádek ukazuje akci a hodnotu, stav (Čeká, Běží, Dokončeno, Zastaveno, Selhalo), čas
  a počty a tlačítka Podrobnosti, Zastavit, Zobrazit přeskočené a Vrátit tuto změnu. **Zobrazit přeskočené** vypíše
  přeskočené doklady s důvodem a odkazem na detail po 25 na stránku; doklady, které čtenář dnes v seznamu nevidí, jen
  počtem „Nenalezeno“. Změnu jiného uživatele běžný uživatel neotevře (pro něj neexistuje).

**Změřeno** na vývojovém stroji (Celeron J3455, skutečný worker, 500 dokladů; firemní server bývá rychlejší, čísla
berte jako řád):

| Změna 500 dokladů | Celkem | Jedna část (50 dokladů) | Lehká úloha zařazená uprostřed čekala |
|---|---|---|---|
| Oddělení | asi 35 s | asi 3 s | asi 2,5 s |
| Hodnota pole, krátké texty příloh | asi 2 min (s přepočty Propojení mezi částmi) | asi 4 s | asi 6 s (nejvýš 12 s) |
| Hodnota pole, velké texty OCR (0,5–2 MiB) | asi 11 min (většinu zaberou přepočty Propojení mezi částmi) | asi 11 s | asi 36 s (nejvýš 75 s) |

- **Změna pole zařadí přepočet Propojení** u každého změněného dokladu, kterého se Propojení týká (typ s Propojením
  nebo účastí na propojení, doklad s vazbou): u krátkých
  textů asi 0,1 s, u velkých textů OCR 1–2 s na doklad, u 500 velkých dokladů dohromady asi 10 minut práce fronty.
  Přepočet, který pro doklad už čeká, se nepřidá podruhé. Oddělení a obchodní partner přepočet nezařadí.
- **Části čekají za úlohami zařazenými před nimi:** za dlouhými přepočty (Propojení u typu, kontrola vazeb, obchodní
  partneři — až hodinu) a za doručováním webhooků. Modul, který odpovídá pomalu, drží frontu lehkých úloh až 330 s na
  jednu úlohu doručování: změna oddělení 500 dokladů s modulem, který odpovídal po 10 s, trvala asi 6 minut místo 35 s
  ([Hromadné změny a moduly](#hromadné-změny-a-moduly)).
- **Pád workeru:** rozpracovaná část se vrátí do fronty po 400 s. Může se pak stát, že změnu chvíli zpracovávají dvě
  řady částí; nevadí to — každá bere jen nezpracované doklady, žádný doklad se nezmění dvakrát a změna skončí jednou.
  Část, která selže třikrát, ukončí změnu jako **Selhalo**; nezpracované doklady se nezmění. „Zopakovat neúspěšné
  úlohy“ ve Stavu systému je bezpečné (část změny, která už neběží, nic neudělá); zbylé doklady změní nová hromadná
  změna se stejným výběrem (už změněné budou „Už mají tuto hodnotu“).
- **Uvízlá změna:** změna, která 15 minut nepokročila a ve frontě lehkých úloh nic nečeká ani neběží (například po
  ručním vyčištění fronty), blokuje ostatní, dokud ji autor nebo správce nezastaví, nebo dokud ji další spuštění
  jakékoli hromadné změny neoznačí jako **Selhalo** a nezačne. Ve vytížené frontě se uvízlá změna pozná až po jejím
  vyprázdnění; dřív ji uvolní jen Zastavit.

### Zastavení hromadné změny

Čekající nebo běžící změnu zastaví její autor nebo správce tlačítkem **Zastavit** (v pruhu průběhu, v dialogu změny
a v seznamu Hromadné změny), s potvrzením „Zastavit hromadnou změnu? Zbylé doklady se nezmění, už změněné zůstanou
a půjdou vrátit.“ Doklad, který se právě zpracovává, doběhne; zbylé dostanou důvod „Zastaveno“. Už změněné doklady
zůstanou změněné a zastavenou změnu jde vrátit.

### Vrácení hromadné změny

**Vrátit tuto změnu** je v dialogu výsledku a v seznamu Hromadné změny u změny, která skončila (Dokončeno, Zastaveno
nebo Selhalo) a změnila aspoň jeden doklad. Náhled vrácení ukáže „Vrátí se: N · Už mají původní hodnotu: N · Přeskočí
se: N“ a potvrzení „Vrátit změnu u N dokladů?“.

- **Kdo:** autor změny nebo správce, každý podle svých práv u jednotlivých dokladů. Vrácení je nová hromadná změna
  jménem toho, kdo vrací, se stejnými pravidly, náhledem, frontou a zastavením; limit z Nastavení se na něj nevztahuje.
- **Jen jednou a bez časového limitu.** Vrácení samo vrátit nejde. Vrátí jen doklady, které změna změnila.
- **Porovnání hodnot:** vrátí se jen doklad, který má stále hodnotu, kterou změna zapsala. Doklad s původní hodnotou je
  „Už mají původní hodnotu“, doklad změněný mezitím jinak (v detailu, jinou hromadnou změnou) se přeskočí „Doklad se od
  změny změnil“. Nikdy se neporovnává datum úpravy ani audit.
- **Oddělení** se vrátí jen do oddělení, které je dnes aktivní, jinak „Původní oddělení už není aktivní“ (stejné
  pravidlo jako v detailu).
- **Hodnota pole** se vrátí na původní, chybějící hodnota se znovu odebere; prázdné povinné pole → „Pole je povinné,
  prázdnou hodnotu nelze vrátit“. Odvozená data (čísla, IČO a DIČ, automatičtí obchodní partneři, kontroly vazeb) se
  po vrácení spočítají znovu přepočtem; ruční vazby zůstávají.
- **Obchodní partner:** doklad, který měl před změnou ruční výběr, dostane zpět tentýž ruční výběr (sloučeného partnera
  zastoupí cíl sloučení). Když to nejde (partnera vracející nevidí, nese identifikátor Naší firmy, typ má partnery
  vypnuté), doklad se přeskočí s důvodem. Doklad, který měl automatické partnery nebo žádné, dostane zpět automatiku —
  spočítanou z **dnešních** IČO a DIČ dokladu. Změnilo-li se mezitím IČO dokladu, může vyjít jiný automatický partner
  než před změnou.
- **Zastavené nebo selhané vrácení** jde spustit znovu a vrátí jen zbylé doklady (už vrácené jsou „Už mají původní
  hodnotu“). Vrácení, jehož autor se mezitím nemůže přihlásit, skončí jako Selhalo a změnu jde vrátit znovu.
- **Dokončené vrácení spotřebuje to jedno vrácení, i když nic nevrátilo** (například všechny doklady „Původní oddělení
  už není aktivní“): změnu pak vrátit nejde ani po znovuzapnutí oddělení. Doklady opravte v detailu nebo novou
  hromadnou změnou.
- **Uvízlé vrácení** (viz Uvízlá změna výše) drží změnu, takže ji nejde vrátit znovu, dokud ho někdo nezastaví nebo dokud
  ho další spuštění hromadné změny neoznačí jako Selhalo.

### Audit a historie hromadných změn

- **Historie dokladu:** každý změněný doklad má událost jako při ruční úpravě (u oddělení a pole se starou a novou
  hodnotou, u partnera výběr nebo vrácení automatiky) se štítkem **Hromadná změna**, u vrácení **Vrácení hromadné
  změny**. Štítek je i v auditu dokladu a v Administrace → Audit. Aktérem je autor změny (u vrácení kdo vrací) i tehdy,
  když doklad zpracovala fronta, s IP adresou požadavku, který změnu spustil. V kontextu je `batch_id` (u vrácení
  navíc `batch_undo_of`).
- **Událost celé změny jen pro správce** v Administrace → Audit, zapsaná jednou, když změna skončí, s konečnými počty,
  např. „Jana – hromadná změna (Oddělení): změněno 120, beze změny 5, přeskočeno 30 z 155“; dále vrácení, zastavení
  (jménem toho, kdo zastavil) a selhání (`document_batch.completed`, `.undone`, `.stopped`, `.failed`). Kontext nese jen
  čísla, kódy a počty (přeskočené i podle důvodu), nikdy hodnoty polí ani názvy dokladů.
- **Poslední aktivita** na Přehledu ukazuje události dokladů jako dosud, velká změna ji tedy zaplní. Událost celé změny
  v ní vidí jen správce.
- Náhled, výsledek i seznam přeskočených vracejí u dokladů jen id, název a důvod, a jen u dokladů, které čtenář dnes
  vidí v seznamu. Předchozí a zapsané hodnoty jednotlivých dokladů API nevrací; slouží jen vrácení.

### Hromadné změny a moduly

Změna oddělení a hodnoty pole (i jejich vrácení) pošle modulům s odběrem `document.updated` **jednu událost za každý
změněný doklad**, stejně jako uložení v detailu: změna 500 dokladů tedy 500 událostí. Změna a vrácení obchodního
partnera webhook neposílá. Nová událost ani `batch_id` ve webhooku ani v externím API nejsou. Doručuje se nejvýš 50
událostí za jeden běh doručování (úloha fronty po události a plánovač každou minutu); s rychle odpovídajícím modulem se
při měření doručilo všech 500 událostí už během změny. Modul, který odpovídá pomalu, zdrží frontu lehkých úloh (výše)
a doručování ([`modules.cs.md`](modules.cs.md)).

## Propojení dokladů

Platí od verze 0.18.0; obchodní partner a kontrola souladu, důvod ruční vazby a návrhy AI od 0.19.0.

**Co se propojuje a proč.** Faktura, objednávka a smlouva spolu souvisejí přes čísla: faktura uvádí číslo objednávky
a smlouvy, objednávka číslo rámcové smlouvy, dodatek číslo smlouvy, dobropis číslo původní faktury. Contexico si
u každého dokladu pamatuje jeho **vlastní čísla** a **čísla, na která odkazuje** (rejstřík čísel), a doklady s
odpovídajícími čísly propojí sám — bez AI a bez potvrzování. Vazba nemění stav, verzi ani datum úpravy dokladu,
vzniká i u schválených dokladů a obě strany ji mají v historii. V detailu je sekce **Související doklady** (a štítek
„N související“ v hlavičce), v seznamu dokladů sloupec **Související** a filtr **s propojením / bez propojení / k
ověření / s nevyřešeným odkazem**, v Příchozích informace „Po zatřídění se propojí s:“.

**Nastavení u typu (jen správce).** Administrace → Typy dokumentů → Upravit → **Propojení**:

- **Vlastní číslo** — pole typu (např. Číslo faktury), štítky v textu přílohy (např. „Číslo faktury:“) a volba
  „číslo z názvu dokladu“ (pro doklady bez štítku, např. `102-order-po-2026-1103-brightline` dá `PO-2026-1103`).
- **Odkazuje na** — cílové typy a u každého pole a štítky, za kterými je jejich číslo (např. u Faktury → Objednávka
  „Číslo objednávky“, „Vaše objednávka č.“, „Your PO number“).
- **Slova pro hledání** — jak lidé typ nazývají v hledání (faktura, faktury, invoice…); od 0.19.0 podle nich (a podle
  názvu typu) hledání pozná [typ dokumentu v dotazu](#hledání).
- Tlačítko **Použít doporučené propojení** (u typu, který podle názvu nebo kódu vypadá jako faktura, objednávka nebo
  smlouva) vše předvyplní, nic se neuloží bez kliknutí na Uložit. Uložené nastavení platí pro nové a měněné doklady;
  doklady, které už v archivu jsou, přepočítá tlačítko **Přepočítat existující doklady** (běží ve frontě; na archivu
  se skutečnými doklady si předtím udělejte zálohu) nebo příkaz níže. Tlačítko přepočítá čísla, IČO/DIČ a vazby
  dokladů typu a navíc doklady cílových typů, které se ještě nepřepočítaly.
- Tlačítko **Navrhnout pomocí AI** (od 0.19.0, jen s AI modulem) navrhne slova pro hledání a štítky — viz odstavec
  **Návrh slov a štítků pro typ (AI)** níže.

**Doporučené štítky** (čeština a angličtina; štítek se hledá bez ohledu na velikost písmen a diakritiku, číslo je za
ním na stejném řádku, na dalším řádku nebo v buňce pod ním ve dvousloupcové tabulce):

| Typ | Vlastní číslo | Odkaz |
|---|---|---|
| Faktura | Číslo faktury, Faktura č., Daňový doklad č., Opravný daňový doklad č., Invoice No., Invoice number, Credit note No. | objednávka: Číslo objednávky, Vaše objednávka č., Objednávka č., Your PO number, PO number, Purchase Order No., Order No.; smlouva: Číslo smlouvy, smlouvy č., ke smlouvě č., Contract No., Agreement No.; původní faktura (dobropis): k faktuře č., Původní daňový doklad č., Credit note for invoice, Original invoice No. |
| Objednávka | Objednávka č., Číslo objednávky, Purchase Order No., PO Number, Order No. | smlouva: smlouvy č., ke smlouvě č., Smlouva č., Contract No., Agreement No. |
| Smlouva | Číslo smlouvy, Smlouva č., Smlouva o dílo č., Contract No., Agreement No. | smlouva (dodatek): ke smlouvě č., navazuje na smlouvu č., Amendment to contract No. |

Štítek uvnitř delšího štítku se nepočítá (u dobropisu „Původní daňový doklad č.“ není vlastní „Daňový doklad č.“).

**Jak se čísla porovnávají.** Na zápisu nezáleží: `FV-2026-0042`, `FV/2026/42`, `fv 2026 0042` a `FV2026-0042` jsou
totéž číslo; `PO 4183` je `PO-4183`. Nikdy se nepovažuje za číslo dokladu datum, rok, částka, IBAN, DIČ, IČO za
štítkem nebo shodné s polem IČO/DIČ dokladu, číslo kratší než 4 znaky, samé číslice kratší než 5 a vlastní číslo
téhož dokladu. Samotné číslice se nikdy nespojí s číslem s předponou (`20261101` není `OBJ-2026-1101`).

**Výsledek odkazu.**

- **Vazba** vznikne, když číslo v celém archivu patří **právě jednomu** dokladu cílového typu.
- **Nenalezený odkaz** — doklad s tím číslem zatím není (nebo k němu uživatel nemá přístup). Jakmile vznikne, propojí
  se sám (objednávka založená po faktuře).
- **Nejednoznačný odkaz** — číslo má dva a více dokladů. Nic se nehádá: v detailu se nabídne výběr a vazbu založí
  člověk. Když nový doklad udělá dřívější automatickou vazbu nejednoznačnou, vazba zůstane a označí se **k ověření**
  (Ponechat / Odebrat).

**Ruční propojení.** V detailu dokladu tlačítko **Přidat související doklad** (hledání podle názvu nebo čísla), u vazby
**Odebrat** s potvrzením. Propojovat smí **správce a autor kteréhokoli z obou dokladů**, pokud vidí oba. Ručně
odebraná vazba se automaticky nevrátí, ruční vazbu automatika nikdy nesmaže.

**Jak vazba vznikla** (důvod ruční vazby od 0.19.0). U každé vazby je v detailu vidět její původ: „automaticky podle
…“ (pravidlo, číslo a místo, kde se našlo), „automaticky — název modulu …“ a u ručních vazeb:

- **„ručně podle čísla OBJ-…, přidal(a) …“** — Propojit u kandidáta nejednoznačného odkazu. Contexico ověří, že jeden
  z dokladů opravdu uvádí toto číslo jako číslo druhého dokladu a že je to vlastní číslo druhého dokladu; jinak
  propojení odmítne („Doklad toto číslo neuvádí nebo číslo nepatří propojovanému dokladu“).
- **„ručně z návrhu AI: „…“, přidal(a) …“** — přijatý [návrh souvislosti od AI](#propojení-dokladů); citát se bere
  z uloženého návrhu (nejvýše 200 znaků), nikdy z toho, co pošle prohlížeč.
- **„přidal(a) …“** — Přidat související doklad bez čísla.

Vazba s důvodem zůstává ruční, takže ji přepočet nikdy nesmaže. Obnovení dříve odebrané vazby zapíše nový důvod,
předchozí stav zůstane v historii obou dokladů. Audit nese jen druh důvodu, nikdy citát.

**Obchodní partner dokladu** (od 0.19.0). U dokladů typů, které se propojení účastní (typ s nastaveným Propojením,
cílový typ jiného typu a od 0.22.0 typ se zapnutým přepínačem [Obchodní partneři](#obchodní-partneři)), Contexico
přečte IČO a DIČ:

- z **textových polí**, jejichž klíč obsahuje samostatný úsek `ico`, `ic`, `ein`, `abn`, `dic` nebo `vat` oddělený
  podtržítkem (`supplier_ico`, `counterparty_ico`, `supplier_vat_id`), nebo jejichž název obsahuje celé slovo IČO, IČ,
  Company ID, Company No, Company Number, DIČ, VAT, VAT ID, Tax ID nebo USt-IdNr., případně EIN či ABN velkými
  písmeny; pole typu číslo a částka se nečtou nikdy (DPH ani sazba DPH tedy nejsou IČO/DIČ);
- z **textu příloh** — hodnota hned za štítkem na témže řádku, i když převod PDF slepil dva sloupce („IČO:
  52019374IČO: 21932421“ dá obě čísla) nebo je štítek uprostřed řádku („Supplier: X, Company ID: …“);
- z **názvu dokladu**;
- ze schváleného **zapamatovaného jména** obchodního partnera, které text přílohy obsahuje — jako obchodní partner se
  použije, jen když doklad žádné jiné IČO ani DIČ než Naší firmy neuvádí (viz níže).

Které štítky se v textu čtou a jak se hodnota upraví, ukazuje tabulka v kapitole [Obchodní
partneři](#které-štítky-se-čtou) (od 0.22.0 i americké EIN, australské ABN, britské Company Number a německé
USt-IdNr.).

Kontrolní číslice IČO se nekontroluje, IBAN, SWIFT ani BIC se nečtou a co nejde přečíst jednoznačně, se vynechá —
nic se nedomýšlí ani neověřuje v registru firem. **Do metadat se nic nezapisuje a pole dokladů se neopravují**
(ani když je v poli „IČO dodavatele“ ve skutečnosti IČO odběratele); IČO a DIČ jsou jen v odvozené tabulce pro
porovnání.

**Obchodní partner** = IČO a DIČ dokladu kromě [Naší firmy](#nastavení-aplikace). V detailu je pod Souvisejícími doklady
řádek **„Obchodní partner podle dokladu: IČO …, DIČ …“** (nebo „doklad neuvádí IČO ani DIČ obchodního partnera“) — jen
když je Naše firma vyplněná a IČO/DIČ dokladu jsou spočtená ([Aktualizace na 0.19](#aktualizace-na-019)). Řádek ukazuje
jen údaje dokladu samotného.

**Kdy jde o stejnou firmu:**

- IČO s IČO a DIČ s DIČ se porovnávají vždy;
- IČO s DIČ jen tehdy, když je DIČ české ve tvaru `CZ` + 8 číslic — porovná se těch 8 číslic s IČO (`CZ12345678` je
  firma s IČO `12345678`);
- jiné dvojice (např. anglické Company No a VAT) porovnat nejde.

Shoda = aspoň jedna porovnatelná dvojice se stejnou hodnotou.

**Zapamatovat jméno obchodního partnera** (od 0.19.0). Přidá-li uživatel v detailu dokladu, který IČO ani DIČ obchodního
partnera neuvádí (např. jen naše IČO v bloku Odběratel), vazbu na doklad s obchodním partnerem jedné firmy (Propojit
u kandidáta odkazu, Propojit u návrhu AI nebo Přidat související doklad), nabídne mu detail **Zapamatovat jméno
obchodního partnera**. Uživatel zapíše nebo vloží jméno obchodního partnera tak, jak je v textu dokladu, a **Navrhnout
správci** ho předá ke schválení; IČO a DIČ se vezmou z propojeného dokladu. Po schválení správcem dostane obchodního
partnera podle jména každý doklad, jehož text jméno obsahuje a vlastní IČO ani DIČ obchodního partnera nemá — kontrola
souladu i kandidáti návrhů AI s ním pak počítají. Nabídku vidí jen ten, kdo vazbu právě přidal, a jen při vyplněné Naší
firmě. Podrobnosti (porovnání jména, délka, přepočet, schvalování) jsou v [Nastavení aplikace](#nastavení-aplikace).

**Kontrola souladu vazby** (od 0.19.0). U každé aktivní vazby Contexico pevným pravidlem, bez AI, porovná:

- **obchodního partnera** (jen při vyplněné Naší firmě): aspoň jedna shoda → odznak **partner sedí**; oba doklady mají
  obchodního partnera a dají se porovnat, ale žádná shoda → varování **jiný partner** (nápověda odznaku ukáže IČO/DIČ
  obou stran — uživatel vidí oba doklady); jinak (doklad bez IČO a DIČ, jen neporovnatelné údaje) se nic neukáže;
- **měnu** částek obou dokladů (pole typu částka): jiná měna → odznak **jiná měna**, jen pro informaci; doklad bez
  částky s měnou nic neukáže.

Výsledek je uložený u vazby a přepočítá se při přepočtu kteréhokoli z obou dokladů (uložení, změna metadat, text
přílohy, zatřídění) a po každé změně Naší firmy. V Příchozích u „Po zatřídění se propojí s:“ je stejný odznak obchodního
partnera (IČO/DIČ položky se čtou z jejího textu, bez vlastního IČO/DIČ obchodního partnera podle schválených
zapamatovaných jmen; měna ne — položka ještě nemá metadata).

**k ověření (jiný partner).** Automatická vazba (pravidlo nebo modul) s jiným obchodním partnerem dostane označení
**k ověření (jiný partner)**: číslo sedí, ale doklady vystavily různé firmy — např. dobropis jednoho dodavatele cituje
číslo faktury jiného dodavatele. Označení vidí každý, kdo vidí oba doklady; rozhoduje správce nebo autor kteréhokoli
z dokladů:

- **Ponechat (jiný partner)** — označení zmizí a uloží se, kdo, kdy a které IČO/DIČ porovnal. Je to samostatné
  rozhodnutí jen o obchodním partnerovi: vazba zůstává automatická, takže zmizí-li z dokladu číslo, přepočet ji smaže
  jako dřív. Objeví-li se později jiná dvojice IČO/DIČ v rozporu, vazba se označí znovu.
- **Odebrat** — vazba se odebere a sama se nevrátí.

Je-li vazba zároveň nejednoznačná (k ověření kvůli číslu, které má víc dokladů), ukážou se oba štítky a každý má vlastní
Ponechat. Ruční vazba s jiným obchodním partnerem dostane jen odznak — člověk ji vytvořil vědomě.

**Filtr „k ověření“** v seznamu dokladů (Propojení) ukáže doklady s automatickou vazbou s nevyřízeným rozporem
obchodního partnera na doklad, který uživatel vidí v seznamech. **Nejednoznačnost čísla do filtru nepatří**: počítá se
pro každého uživatele zvlášť podle toho, kolik dokladů s tím číslem vidí, takže ji uvidíte jen v detailu dokladu.

**Kdo co vidí.** Vazba se ukáže jen tomu, kdo vidí oba doklady. Odkaz na typ, který role uživatele nepovoluje, se mu
neukáže vůbec; doklad, který uživatel nevidí, se chová přesně jako chybějící („v archivu ho nenacházíme nebo k němu
nemáte přístup“) — v detailu, seznamu, počtech, filtrech, hledání, Příchozích i historii; od 0.19.0 i ve štítku
a nabídce typu v hledání, v bloku Nalezeno přes souvislost, v odznacích souladu, ve filtru „k ověření“ a mezi kandidáty
návrhů AI. Nabídka Zapamatovat jméno obchodního partnera je jen v odpovědi na Propojit tomu, kdo vazbu právě přidal.
**Účastník schvalování**
vidí doklad, který čeká na jeho schválení, v detailu, ale ne v seznamech: počet v hlavičce detailu se proto u něj může
lišit od sloupce Související v seznamu.

**Hledání.** Číslo dokladu se hledá vcelku a pod výsledky (za stránkováním) je blok **Propojené s: …**, pod ním případně
**Nalezeno přes souvislost** (od verze 0.23; dřív byl blok nad výsledky). Věta o souvislosti ukáže přímo
související doklady: „smlouva k faktuře FV-2026-0042“, „objednávka a smlouva k FV-2026-0042“, „contract for invoice
INV-2026-1042“; z pole hledání v detailu dokladu i „Chci najít k této faktuře smlouvu, objednávku“ („této“ = otevřený
doklad). Tlačítko **Najít související** v detailu otevře seznam dokladů propojených s dokladem; text zadaný do pole
hledání v hlavičce se pak hledá jen mezi nimi (od verze 0.24). Bez věty o souvislosti se
hledá jako dřív; od 0.19.0 se v takovém dotazu pozná i [typ dokumentu a doklady nalezené přes souvislost](#hledání)
(„hledám smlouvy na kancelářské židle“).

**Přepočet.** Čísla, IČO/DIČ, vazby a jejich kontrola souladu se přepočítají samy na pozadí (fronta) po uložení
dokladu, po dokončení textu přílohy, po odebrání přílohy a po zatřídění z Příchozích; kontrola souladu navíc po změně
metadat dokladu, který má vazbu, a po každé změně [Naší firmy](#nastavení-aplikace). Typ, který se přestane propojení
účastnit, přijde o IČO/DIČ svých dokladů hned; typ, který se nově stane cílem, je dostane při přepočtu. Po změně
nastavení typu tlačítko **Přepočítat existující doklady** u typu, nebo ručně:

```bash
php artisan contexico:link-documents
```

Bez voleb zpracuje doklady, které se ještě nepřepočítaly nebo nemají spočtené IČO a DIČ (`--missing`); `--all`
všechny znovu, `--type=<id>` jen typ,
`--document=<id>` jen doklad (obě volby lze opakovat), `--limit=N` nejvýš N dokladů (zkouška). Příkaz je idempotentní
a používá stejnou službu jako detail. Před prvním hromadným během udělejte zálohu, zkuste `--type=<id> --limit=3`,
výsledek porovnejte s detailem tří dokladů a pak spusťte zbytek.

**Doporučení: číslo objednávky jako text.** Pole typu „číslo“ uloží jen číslice — `OBJ-2026-0107` z něj zmizí a
krátké hodnoty pak filtry odmítnou. Pro čísla dokladů použijte pole typu **text** (změna pole vytvoří novou verzi typu,
stávající doklady zůstávají na své verzi).

**AI modul a soukromí.** Je-li zapnutý [AI modul](#ai-modul), navrhne u nových položek Příchozích navíc čísla jiných
dokladů, na která text odkazuje (jen s doslovnou citací z textu). Jádro každé číslo ověří samo a vazbu najde stejně
jako u pravidel; v detailu je u vazby „automaticky — název modulu“. AI dodává jen odkazy: vlastní čísla cílových
dokladů se berou jen z nastavení typu — bez vlastního čísla cílového typu zůstane nevyřešený i odkaz z AI. Modelu se
nikdy neposílají čísla, názvy ani text jiných dokladů, ani zda doklad s číslem existuje. Text delší, než dovolí
nastavení **Nejvýše znaků textu pro model** (prázdné pole = podle konektoru, viz [Délka textu a okno modelu podle
poskytovatele](#délka-textu-a-okno-modelu-podle-poskytovatele)), vidí model jen jako začátek (nejvýš tři čtvrtiny)
a konec — odkaz uprostřed dlouhé smlouvy mu pak unikne; pravidla čtou celý text.
U typů s propojením se model volá i tehdy, když pravidla vyplní všechna pole, ale nenajdou žádné číslo souvisejícího
dokladu (vyšší spotřeba jen u takových položek). Doklady v archivu dostávají odkazy jen z pravidel.

**Návrhy souvislostí od AI** (od 0.19.0, jen nové položky Příchozích). Doklad často zmiňuje jiný doklad bez čísla:
„dle rámcové smlouvy ze dne 3. 2. 2027“, „under the framework agreement dated 10 March 2026“. Pravidla takovou
souvislost nenajdou. S AI modulem a zapnutým přepínačem **Návrhy souvislostí** (Administrace → Moduly → Nastavení;
výchozí **vypnuto**, po aktualizaci se nic nezapne samo) může model u nové položky takovou zmínku označit typem
dokladu a doslovným citátem z textu.

- **Co dostane model:** nic nového — jen text nové položky Příchozích a katalog typů (názvy, pole, cíle propojení),
  stejně jako dosud. Nikdy texty, čísla, IČO ani výsledky hledání jiných dokladů. Model vrací jen typ a citát a kvůli
  návrhům se nevolá navíc: položka, u které pravidla vyplní všechna pole a najdou i číslo souvisejícího dokladu,
  návrhy souvislostí nedostane.
- **Contexico citát ověří:** musí být doslova v textu položky (řídicí a neviditelné znaky se odstraní a citát se tak i
  uloží), typ musí být cílem propojení zvoleného typu a v citátu musí být datum nebo aspoň jedno slovo předmětu —
  jinak se návrh zahodí. Nejvýše 5 zmínek na položku.
- **Kandidáty hledá jen Contexico**, pevným pravidlem a při každém otevření detailu znovu, jen mezi doklady typu ze
  zmínky, které uživatel smí otevřít. **Slova předmětu** jsou slova citátu bez dat, slov typů (názvy a Slova pro
  hledání), spojovacích slov („ze dne“, „dle“, „podle“, „na základě“, „dated“, „under“…), stop slov a krátkých slov;
  hledají se i v jiných tvarech. Má-li doklad [obchodního partnera](#propojení-dokladů) (i podle zapamatovaného jména),
  kandidát musí mít stejného obchodního partnera a některé datum ze zmínky (zmínka bez data: všechna slova předmětu).
  Nemá-li ho (nebo není vyplněná Naše firma), musí zmínka obsahovat datum i aspoň jedno slovo předmětu a kandidát musí
  mít to datum **a** všechna slova předmětu — samotné datum nestačí, zmínka bez data pak kandidáty nemá — a blok
  upozorní „Obchodního partnera dokladu neznáme — kandidáti jsou podle data a předmětu“. Pořadí: počet shodných slov,
  pak novější. Ukáže se nejvýše **10 kandidátů**, při více upozornění „a další — upřesněte ručně“ (propojte přes Přidat
  související doklad).
- **Příchozí** ukážou u „Po zatřídění…“ informativní řádek „AI zmiňuje: Smlouva „…“ — možní kandidáti: …“ (bez
  akce, propojuje se v detailu po zatřídění). Při zatřídění se ověřené návrhy aktivních modulů na cílové typy
  zvoleného typu zkopírují k dokladu.
- **Detail** ukáže blok **Možná souvisí (návrh AI)** s citátem a kandidáty (typ, název, číslo, datum). **Propojit**
  vytvoří ruční vazbu s důvodem „z návrhu AI“ a citátem; **Není to ono** (s potvrzením) kandidáta u tohoto dokladu už
  nikdy nenabídne — rozhodnutí je **trvalé**. Blok zmizí, když je doklad propojený s některým kandidátem nebo jsou
  odmítnutí všichni; když žádný kandidát, kterého uživatel vidí, není, ukáže jen „Doklad, který text zmiňuje,
  v archivu nenacházíme nebo k němu nemáte přístup“. Propojit a Není to ono smí správce a autor kteréhokoli
  z dokladů, jako u ruční vazby.
- Po deaktivaci modulu jeho nepřijaté návrhy zmizí, vazby, které z nich vytvořili lidé, zůstávají. Odebrání přílohy
  smaže návrhy, které z ní vznikly.

**Návrh slov a štítků pro typ (AI)** (od 0.19.0, jen správce). V Administraci → Typy dokumentů → Upravit →
Propojení je tlačítko **Navrhnout pomocí AI**. Je vidět, jen když je zapnutý systém modulů (`MODULES_ENABLED`) a
aspoň jeden aktivní modul tuto funkci nabízí a má zapnutý přepínač **Návrh slov pro typ** (u AI modulu výchozí
**zapnuto** — nic nestojí, dokud správce neklikne). Nabízí-li ji víc modulů, správce vybere modul v poli **Modul pro
návrh**.

- **Co dostane model:** jen název, kód a pole typu (klíč, název, druh), dnešní Slova pro hledání a štítky
  z formuláře (i neuložené) a názvy a kódy cílových typů. Žádné doklady, texty ani čísla.
- **Odpověď** se ukáže jako blok „návrh AI“ se zaškrtávacím seznamem slov pro hledání, štítků vlastního čísla a
  štítků odkazů podle cílových typů; zaškrtnuté návrhy jsou doplněné do formuláře. Contexico je předem zkontroluje
  (délky, duplicity, limity formuláře, jen cílové typy z dotazu); vyřazené jen spočítá. **Nic se neuloží**, dokud
  správce neklikne Uložit propojení (změna se zapíše do auditu jako každá změna typu); Zahodit návrhy je odebere.
- Odpověď může trvat až **30 s** (modul volá model nejvýše 25 s a počítá spotřebu a limity jako u Příchozích).
  Chybu ukáže Contexico srozumitelně: modul neodpověděl včas, vyčerpal limit, má funkci vypnutou, nebo je dotaz nad
  64 KB (příliš dlouhé seznamy slov a štítků).
- **Přepínač zamčený v `.env` modulu** (`AI_LINKING_WORDS`): Contexico jeho hodnotu nevidí, tlačítko proto ukáže a
  rozhodne modul — při `AI_LINKING_WORDS=0` odpoví „Vybraný modul návrh slov nenabízí nebo ho má vypnutý“. Při
  `MODULES_ENABLED=false` tlačítko není vůbec.
- **Během dotazu** služba `bin/ai-suggest serve` (jeden proces) nepřijímá webhooky — Contexico doručení zopakuje
  později. Contexico spuštěné vývojovým serverem `php artisan serve` běží také v jednom procesu a po dobu dotazu
  nevyřizuje jiné požadavky (stránky čekají). Spouštějte ho proto se dvěma a více procesy:

  ```bash
  PHP_CLI_SERVER_WORKERS=2 php artisan serve --no-reload
  ```

  Bez `--no-reload` Laravel proměnnou `PHP_CLI_SERVER_WORKERS` ignoruje a spustí jediný proces (i když je nastavená
  v `.env`). **Vestavěná služba „Vývojový webový server“** ve [Službách při startu](#služby-při-startu) se od 0.19.0
  spouští právě takto (s `--no-reload` a dvěma procesy, počet mění `SERVICES_WEB_WORKERS`); změnu `.env` převezme až
  po vypnutí a zapnutí služby. Produkční nginx s PHP-FPM ([Webový
  server](#webový-server-nginx-a-php-fpm)) to netrápí.

**Co AI v propojení nedělá.**

- **AI nikdy nevytvoří, neodebere ani nevybere vazbu a nemění její stav** (k ověření, Ponechat). Vazby vznikají jen
  z čísel (pravidla a ověřené odkazy modulu) nebo rukou člověka; návrh souvislosti je jen nabídka.
- Kontrolu obchodního partnera a měny dělá pevné pravidlo, ne AI; částky a tolerance se neporovnávají (jen měna).
- **AI nepracuje nad archivem:** návrhy souvislostí dostávají jen nové položky Příchozích, doklady v archivu ne (ani
  po přepočtu), a do modelu se nikdy neposílají výňatky jiných dokladů.
- Vazby přes více kroků se nehledají (Nalezeno přes souvislost je jeden krok); IČO se neověřuje v registru firem.

**Měření.** Na smyšlené sadě 76 dokladů (`tests/Fixtures/linking`, česky i anglicky, Naše firma IČO 87654321) vzniklo
s doporučeným nastavením **31 ze 31 očekávaných vazeb a 0 chybných**; 2 odkazy zůstaly nenalezené a 1 nejednoznačný
přesně podle očekávání. Kontrola souladu našla všechny 3 záměrné rozpory obchodního partnera a 1 jinou měnu a žádný
falešný odznak „jiný partner“; všech 10 dotazů „typ + předmět“ sady (6 českých, 4 anglické) dalo očekávaný štítek,
výsledky i doklady nalezené přes souvislost. Faktura jen s naším IČO v bloku Odběratel a jménem dodavatele bez IČO měla
obchodního partnera neznámého; po přidání zapamatovaného jména dodavatele „sedí“, přepočítaly se jen 2 doklady se jménem
a žádné jiné porovnání se nezměnilo. Návrhy souvislostí s předem zadanými odpověďmi místo skutečného modelu (měří, jak
Contexico ověří citát a najde kandidáty, ne přesnost modelu): u všech 12 zmínek (česky i anglicky, s obchodním partnerem
i bez něj) byl správný doklad mezi kandidáty, 0 automatických vazeb. Na vývojové instanci (406 dokladů, 2026-11-02)
neměla testovací sada se 150 vazbami po přepočtu ani jeden falešný odznak „jiný partner“ a jediná vazba se skutečným
rozporem (dobropis jednoho dodavatele cituje číslo faktury jiného) se označila k ověření.
Odkazy z AI se měří příkazem `bin/ai-suggest eval --references FILE`, zmínky bez čísla `bin/ai-suggest eval
--relations` (viz README modulu).

## Obchodní partneři

Platí od verze 0.22.0. V kódu, v API a v adrese stránky (`/counterparties`) se funkce jmenuje `counterparty`.

**Co to je.** Obchodní partner je evidence firmy v archivu — dodavatele nebo odběratele, se kterým doklady souvisejí.
Má jméno (nepovinné) a čísla firmy: IČO a DIČ, u zahraničních firem i VAT, EIN, ABN a podobně. Vzniká sám z IČO,
DIČ a VAT, které uvádějí doklady, a ze schválených zapamatovaných jmen, nikdy z registru firem, ze sítě ani podle
podobnosti jmen. Položka menu **Obchodní partneři** (skupina Zpracování) otevře seznam s hledáním podle jména, IČO
nebo DIČ; každý obchodní partner má stránku s doklady podle typu. V detailu dokladu je panel **Obchodní partner**,
v seznamu Dokumenty sloupec **Partner**. Doklady se kvůli tomu nemění: metadata, verze, stav ani datum úpravy
zůstávají.

### Naše firma a přepínač u typu

- **Naše firma** ([Nastavení aplikace](#nastavení-aplikace)) musí být vyplněná. Vlastní IČO je skoro na každém
  dokladu a bez Naší firmy by z něj byl obchodní partner všech dokladů. Dokud je prázdná, nic se nepřiřazuje, panel
  v detailu dokladu se neukáže, běžný uživatel nemá položku menu a správce na stránce Obchodní partneři vidí výzvu
  „Obchodní partneři se počítají, až bude v Nastavení vyplněná Naše firma.“ s tlačítkem **Vyplnit Naši firmu**. Naše
  firma nikdy není obchodním partnerem.
- **Přepínač „Obchodní partneři“** u typu (Administrace → Typy dokumentů → Upravit) určuje, zda doklady typu
  obchodního partnera dostávají. Seznam, počty, filtr, sloupec, panel v detailu i ruční výběr berou jen typy se
  zapnutým přepínačem (kontrola souladu vazeb z IČO a DIČ dokladu na přepínači nezávisí). Když ho nemá žádný typ,
  ukáže stránka Obchodní partneři „Žádný typ dokumentu nemá zapnuté obchodní partnery.“ (správci s odkazem **Zapnout
  u typů dokumentů**). Změna přepínače se zapíše do auditu jako úprava typu dokumentu a nevytváří novou verzi typu.
- **Výchozí hodnota:**
  - **Aktualizace na 0.22** zapne přepínač typům s vlastním Propojením, cílovým typům Propojení jiného typu a typům
    s textovým polem IČO, DIČ nebo VAT ([Aktualizace na 0.22](#aktualizace-na-022)).
  - **Nový typ** ho má zapnutý, když má textové pole, které Contexico čte jako IČO nebo DIČ ([pravidlo
    polí](#které-štítky-se-čtou)); formulář ho podle polí předškrtne. U existujícího typu ho formulář předškrtne,
    když přidáte první takové pole. Správce ho může před uložením odškrtnout.
  - **Propojení** ho zapne při prvním uložení Propojení typu a cílovému typu, který Propojení jiného typu nově přidá
    mezi cíle. Zapne ho i u typu, kde jste ho dřív vypnuli (například když ho jiný typ nově přidá mezi cíle) — pak ho
    vypněte znovu.
- **Zapnutí:** doklady, které typ už má, obchodního partnera samy nedostanou — v detailu ukazují „Obchodní partner se
  ještě nepočítal.“. Přepočítá je tlačítko **Přepočítat existující doklady** v panelu Propojení (je tam i u typu bez
  Propojení) nebo `php artisan contexico:link-documents --type=<id>`. Doklady, které se potom změní, se přepočítají
  samy.
- **Vypnutí** se potvrzuje dialogem. Automaticky přiřazení obchodní partneři dokladů typu se odeberou (obchodní
  partneři bez jména, které nic dalšího nedrží, zaniknou — viz [Obchodní partneři bez
  dokladů](#obchodní-partneři-bez-dokladů)) a ručně vybraní se přestanou ukazovat; zůstanou uložení pro případ, že
  přepínač znovu zapnete. Odebrání i přepočet kontroly souladu vazeb dokladů typu proběhne hned, u typu s více než
  500 doklady na pozadí.

### Jak obchodní partner vzniká

- Contexico přečte u dokladu IČO a DIČ stejně jako pro [kontrolu souladu vazeb](#propojení-dokladů): z textových
  polí, z textu příloh, z názvu dokladu a ze schváleného zapamatovaného jména. Obchodního partnera dokladu určují
  jeho IČO a DIČ kromě Naší firmy.
- **Jedno číslo patří v celém archivu jednomu obchodnímu partnerovi.** Číslo, které ještě žádný obchodní partner
  nemá, založí nového obchodního partnera bez jména. IČO a DIČ jsou téže firmy jen tehdy, když je DIČ české ve tvaru
  `CZ` + stejných 8 číslic (`12345678` a `CZ12345678`): takové DIČ se přidá k obchodnímu partnerovi s tímto IČO
  (a naopak), i když je uvádějí různé doklady. Doklad, který uvádí dvě firmy (například smlouva se dvěma dodavateli),
  má dva obchodní partnery.
- **Zahraniční číslo firmy a VAT porovnat nejde** (britské Company No `01234567` a VAT `GB123456789`, americké EIN
  a VAT): taková firma bude dvakrát a sloučí ji správce ([Sloučení a čísla firem](#sloučení-a-čísla-firem)).
  Automatika nikdy neslučuje a nepřepíše rozhodnutí lidí — jméno, ruční výběr, sloučení ani ručně přidané číslo.
- **Kdy se přiřazení počítá:** při přepočtu dokladu — po uložení, po dokončení textu přílohy, po odebrání přílohy, po
  zatřídění z Příchozích, tlačítkem Přepočítat existující doklady a příkazem `contexico:link-documents` — a po změně
  Naší firmy, pokud zůstala vyplněná (ze spočtených IČO a DIČ, bez čtení textů).
- Doklad, který kromě Naší firmy žádné IČO ani DIČ neuvádí, obchodního partnera nemá („Doklad obchodního partnera
  neuvádí.“). Dostane ho podle schváleného [zapamatovaného jména](#nastavení-aplikace), které jeho text obsahuje,
  nebo [ručním výběrem](#ruční-výběr-v-detailu-dokladu).

#### Které štítky se čtou

| Druh | Štítky v textu | Hodnota |
|---|---|---|
| IČO (číslo firmy) | IČO, IČ, Company ID, Company No, Company Number, Company Registration No, Company Registration Number, Reg No | velká písmena bez mezer; 5–8 číslic se doplní nulami zleva na 8 (`1234567` → `01234567`), 9–12 číslic a číslo s písmeny (1–3 písmena a 4–10 číslic, `SC123456`) zůstanou; 1–4 číslice se vynechají |
| IČO — americké EIN | EIN, FEIN, Employer ID, Employer ID Number, Employer Identification Number | přesně 9 číslic, `12-3456789` nebo `123456789`; uloží se bez pomlčky |
| IČO — australské ABN | ABN, Australian Business Number | přesně 11 číslic, i ve skupinách oddělených mezerou (`51 824 753 556`) |
| DIČ (DPH, VAT) | DIČ, VAT, VAT ID, VAT No, VAT ID No, VAT Number, VAT Registration No, VAT Registration Number, EU VAT No, EU VAT ID, USt-IdNr., USt-ID, Umsatzsteuer-ID, UID-Nr. | velká písmena bez mezer; kód země a 2–13 písmen nebo číslic, z toho aspoň 4 číslice (`GB123456789`, `ATU12345678`); české a slovenské DIČ 8–10 číslic (`CZ12345678`) |
| DIČ, jinak IČO | Tax ID, Federal Tax ID | DIČ s kódem země (`NL123456789B01`); jiná hodnota jen ve tvaru EIN `12-3456789` jako IČO |

- Štítky se hledají bez ohledu na velikost písmen, IČO, IČ a DIČ i bez háčku (ICO, DIC). **Zkratky EIN, FEIN a ABN
  jen velkými písmeny**, aby německé „ein“ nebylo štítkem. Hodnota je hned za štítkem na stejném řádku, i když převod
  PDF slepil dva sloupce nebo je štítek uprostřed řádku. „IČ/DIČ: 25596642/CZ25596642“ dá obě čísla, „IČO: 123 45
  678 2 ks“ dá `12345678`.
- **Pole dokladu:** textové pole, jehož klíč obsahuje úsek `ico`, `ic`, `ein` nebo `abn` (IČO) či `dic` nebo `vat`
  (DIČ) oddělený podtržítkem (`supplier_ico`, `supplier_vat_id`), nebo jehož název obsahuje celé slovo IČO, IČ,
  Company ID, Company No, Company Number, EIN nebo ABN (IČO; EIN a ABN jen velkými písmeny), případně DIČ, VAT,
  VAT ID, Tax ID nebo USt-IdNr. (DIČ). Celá hodnota pole musí být platné IČO nebo DIČ. Pole Tax ID nebo Federal Tax
  ID bere jako IČO jen tvar `12-3456789`, holých 9 číslic ne. Pole typu číslo a částka se nečtou nikdy.

#### Co se nečte a proč

- **Německý obchodní rejstřík** („Handelsregister: HRB 12345“, HRA) — rejstřík vedou soudy a číslo je jednoznačné
  jen spolu s rejstříkovým soudem.
- **Tvar `123-45-6789`** (americké SSN, osobní číslo) — nikdy, v textu, v poli ani v Naší firmě.
- **Holých 9 číslic za Tax ID nebo Federal Tax ID** („Tax ID: 123456789“) — za obecným daňovým štítkem bývá i SSN,
  ITIN nebo osobní daňové číslo. Z daňových štítků se holých 9 číslic čte jen za EIN, FEIN a Employer ID.
- **CRN** — zkratka znamená i Customer Reference Number (číslo zákazníka).
- **Obecné „Registration No“ a „Registration Number“** bez slova Company („Charity Registration No“, „Customer
  Registration No“) — z čísla charity nebo zákazníka by vznikla falešná firma. Protože jedno číslo patří v celém
  archivu jednomu obchodnímu partnerovi, mohlo by se navíc shodovat s IČO jiné firmy.
- Štítky dalších jazyků (TVA, IVA, BTW, NIP, MwSt.), německé Steuernummer, IBAN, SWIFT, BIC a telefonní čísla.
- **Žádná kontrolní číslice a žádný registr:** Contexico nekontroluje kontrolní číslici IČO, DIČ ani ABN a čísla
  neověřuje v ARES, VIES, Companies House ani jinde — nikam se nepřipojuje. Číslo s překlepem je jiný obchodní partner.
- **Výjimka Reg No:** krátký štítek Reg No (od 0.19.0) přečte číslo i za „Customer Reg No“ nebo „Charity Reg No“.
  Vznikne tak chybný obchodní partner; dokladu ho opravte [ručním výběrem](#ruční-výběr-v-detailu-dokladu).

### Jméno a návrh jména

- Nový obchodní partner nemá jméno. V seznamech je jako „IČO 12345678“ se štítkem **bez jména**, na své stránce jako
  **Bez jména**.
- **Návrh jména z dokladu.** Uvádí-li doklad IČO nebo DIČ v textovém poli a má-li textové pole se stejným klíčem bez
  části s číslem (`supplier_ico`, `supplier_dic`, `supplier_vat_id` nebo `supplier_tax_id` → `supplier`, například
  pole Dodavatel u faktury; `counterparty_ico` → `counterparty`), vezme se hodnota tohoto pole jako návrh jména.
  Obchodní partner ho má se štítkem **Návrh jména — potvrdit** („Jméno navrhl doklad. Potvrďte ho, nebo ho
  upravte.“). Jméno z textu přílohy se nebere nikdy. Návrh dostane jen obchodní partner bez jména a první návrh
  platí, dokud ho člověk nepotvrdí nebo neopraví; obchodní partner s číslem Naší firmy návrh nedostane nikdy. Návrh
  se do auditu nezapisuje.
- **Potvrdit** a **Upravit** na stránce obchodního partnera smí každý, kdo obchodního partnera vidí. Potvrzené nebo
  upravené jméno je jméno od člověka a automatika ho už nezmění.
- **Pojmenovat** obchodního partnera bez jména smí každý, kdo ho vidí; formulář předvyplní první z jeho [jiných
  názvů](#jiné-názvy). Jméno má 2–150 znaků a aspoň jedno písmeno nebo číslici; dva obchodní partneři mohou mít
  stejné jméno.
- **Přejmenovat** jméno od člověka smí jen správce. Ostatním to připomene formulář pro pojmenování: „Jméno
  pojmenovaného obchodního partnera může změnit už jen správce.“
- Ukázková data (`contexico:demo-seed`) pojmenují obchodního partnera „Ukázková dodávka s.r.o.“ (v anglické instanci
  „Demo Supplies Ltd.“); toto jméno platí jako jméno od člověka.

### Jiné názvy

Schválená [zapamatovaná jména obchodních partnerů](#nastavení-aplikace) (Administrace → Nastavení) patří
k obchodnímu partnerovi podle svého IČO nebo DIČ. Na jeho stránce jsou v bloku **Jiné názvy**, který vidí každý, kdo
vidí obchodního partnera; správce v něm má odkaz **Zapamatovaná jména v Nastavení**. Jméno schválené nebo přidané
správcem dostane obchodního partnera hned, jméno schválené před aktualizací na 0.22 při nejbližším přepočtu tlačítkem
Přepočítat existující doklady nebo příkazem `contexico:link-documents`. Obchodní partner se zapamatovaným jménem
nezanikne, ani když nemá doklady. Při sloučení přejdou jiné názvy na cíl. Hledání na stránce Obchodní partneři jiné
názvy neprohledává.

### Kdo co smí

| Akce | Kdo |
|---|---|
| vidět obchodního partnera, jeho počty dokladů a jiné názvy | kdo v seznamech vidí aspoň jeden jeho doklad typu se zapnutým přepínačem; správce všechny |
| **Pojmenovat** obchodního partnera bez jména, **Potvrdit** nebo **Upravit** návrh jména | každý, kdo obchodního partnera vidí |
| **Přejmenovat** | jen správce |
| **Sloučit**, **Přidat** a **Odebrat** IČO nebo DIČ, volba **Jen bez dokladů** | jen správce |
| **Změnit** a **Vrátit automatiku** v detailu dokladu | správce a autor dokladu, v každém stavu dokladu |

Tlačítka, na která uživatel nemá právo, se mu neukážou, a server takový požadavek odmítne. **Účastník schvalování**,
který doklad vidí jen proto, že čeká na jeho schválení, uvidí v panelu dokladu jména jeho obchodních partnerů, ale
stránku obchodního partnera neotevře a pojmenovat ho nemůže.

### Obchodní partneři bez dokladů

- Správce vidí na stránce Obchodní partneři všechny obchodní partnery, i ty bez dokladu (počet 0 bez odkazu);
  zaškrtnutí **Jen bez dokladů** ukáže jen je. Běžný uživatel je nevidí.
- Obchodní partner bez dokladů zůstane, když má jméno od člověka, číslo přidané správcem nebo zapamatované jméno,
  když do něj byl sloučen jiný, nebo když o doklad přišel ručním výběrem. Počítají se jen doklady typů se zapnutým
  přepínačem.
- Obchodní partner bez jména (nebo jen s návrhem jména), který při přepočtu přijde o poslední doklad a nic
  z uvedeného nemá, zanikne sám. Ručně se obchodní partneři nemažou.

### Sloučení a čísla firem

**Sloučit** (jen správce) spojí dva obchodní partnery, kteří jsou tatáž firma — typicky zahraniční firmu podle
Company No a podle VAT, kterou automatika spojit nemůže. Na stránce obchodního partnera tlačítko **Sloučit** otevře
dialog **Sloučit do jiného obchodního partnera** s hledáním; u cíle **Sloučit** a potvrzení „Sloučit „A“ do „B“?
Doklady, identifikátory a jiné názvy přejdou na „B“. Sloučení nelze vrátit.“

- Na cíl přejdou IČO a DIČ, přiřazení dokladů (ruční výběr zůstane ruční), jiné názvy i obchodní partneři, kteří
  byli do zdroje sloučeni dřív.
- **Jméno:** cíl bez jména převezme jméno zdroje, cíl jen s návrhem jména převezme jméno od člověka. Jinak zůstane
  jméno cíle.
- Stará adresa zdroje (i v odkazu na seznam dokladů) vede na cíl. Sloučení je **nevratné** a rozdělit ho nejde.
- Kontrola souladu vazeb se přepočítá u dokladů, kterým byl cíl vybrán ručně; je-li jich víc než 500, na pozadí
  („Doklady obchodního partnera se přepočítají na pozadí.“).

**IČO a DIČ obchodního partnera** (blok **IČO / DIČ**, úpravy jen správce):

- **Přidat:** v poli **IČO nebo DIČ** zvolte druh, do pole **Číslo** napište hodnotu a klikněte na **Přidat**.
  Hodnota se upraví stejně jako při čtení dokladů (`123 45 678` → `12345678`, `12-3456789` → `123456789`). Odmítne se
  číslo neplatného tvaru, číslo Naší firmy a číslo, které už má jiný obchodní partner — tehdy se nabídne tlačítko
  **Sloučit s …** (i s obchodním partnerem bez dokladů). Doklady, které toto číslo uvedou, dostanou při přepočtu
  tohoto obchodního partnera; s číslem přidaným správcem obchodní partner nikdy nezanikne sám.
- **Odebrat** se potvrzuje („Odebrat … od obchodního partnera? Doklady, které ho uvádějí, dostanou nového obchodního
  partnera bez jména.“). Poslední číslo odebrat nejde a IČO s českým DIČ téže firmy rozdělit nejde („IČO a české DIČ
  téže firmy nelze rozdělit: doklady by se k obchodnímu partnerovi vrátily přes to druhé.“). Obchodní partner, kterému
  po odebrání nezůstane nic z toho, co ho drží, zanikne a stránka se vrátí na seznam.
- Kontrola souladu vazeb dotčených dokladů se přepočítá sama, u více než 500 dokladů na pozadí.

### Ruční výběr v detailu dokladu

Panel **Obchodní partner** je v detailu dokladu pod metadaty. Obchodní partnery dokladu ukazuje jako štítky (jméno,
u obchodního partnera bez jména IČO); štítek je odkazem na stránku obchodního partnera, jen když ho uživatel vidí.

| Stav | Panel ukáže |
|---|---|
| podle dokladu | štítky a „podle dokladu“ — automatické přiřazení z IČO a DIČ dokladu |
| ručně | štítky a „vybráno ručně · kdo · datum“ |
| neuvádí | „Doklad obchodního partnera neuvádí.“ — doklad nemá IČO ani DIČ kromě Naší firmy |
| ještě se nepočítal | „Obchodní partner se ještě nepočítal.“ — doklad čeká na přepočet (po aktualizaci nebo po zapnutí přepínače) |
| bez Naší firmy | panel se neukáže; ruční výběr se odmítne („Nejdřív vyplňte Naši firmu v Nastavení.“) |
| vypnuto | panel se neukáže; typ dokladu má vypnutý přepínač Obchodní partneři |

- **Změnit** (správce a autor dokladu, v každém stavu dokladu včetně schváleného) otevře výběr. Do pole **Hledat
  obchodního partnera** napište část jména (od 3 znaků) nebo IČO či DIČ; výsledky jdou ovládat i klávesnicí (šipky,
  Enter, Esc). Vybrat jde nejvýš 5 obchodních partnerů, jen ty, které uživatel vidí, a nikdy Naši firmu. **Uložit**
  výběr uloží, **Zrušit** ho zahodí. Prázdný výběr uložit nejde — „bez obchodního partnera“ ručně nastavit nelze.
- **Ruční výběr má přednost:** nahradí všechny automaticky přiřazené obchodní partnery dokladu a přepočet (ani
  `contexico:link-documents --all`) ho nezmění. Metadata, verze, stav ani datum úpravy dokladu se nemění; do historie
  dokladu se zapíše ruční výběr obchodního partnera.
- **Vrátit automatiku** (jen u ručního výběru) ruční výběr zruší a doklad hned dostane automatické obchodní partnery
  ze svých IČO a DIČ; do historie dokladu se zapíše vrácení automatického obchodního partnera.
- **Kontrola souladu vazeb** použije u ručního výběru IČO a DIČ zvolených obchodních partnerů (bez Naší firmy) místo
  údajů dokladu, takže vazba dokladu bez IČO může dostat odznak **partner sedí** nebo **jiný partner**. Nápověda
  odznaku pak píše „Zvolený obchodní partner: …“ místo „Tento doklad: …“. Řádek „Obchodní partner podle dokladu“
  u Souvisejících dokladů dál ukazuje jen to, co uvádí doklad sám.
- Po vypnutí přepínače u typu zůstane ruční výběr uložený, ale neukazuje se a kontrola souladu ho nepoužije; po
  zapnutí platí znovu.

### Sloupec a filtr v seznamu Dokumenty

- **Sloupec Partner** (za Typem dokumentu) ukazuje nejvýš dva obchodní partnery dokladu a „+N“ (odkaz na detail
  dokladu). Štítek otevře seznam dokladů tohoto obchodního partnera; otazník na štítku znamená návrh jména. Sloupec je
  jen v zobrazení Tabulka.
- **Filtr:** tlačítko **Všechny doklady** a počty na stránce obchodního partnera (i v tabulce **Doklady podle typu**)
  a počty na stránce Obchodní partneři otevřou Dokumenty s parametrem `?counterparty_id=<id>` (u typu navíc
  `&document_type_id=<id>`). Nad seznamem je štítek **Obchodní partner: jméno**; křížek (**Zrušit filtr obchodního
  partnera**) ho odstraní i z adresy. Seznam má stejný počet dokladů jako stránka obchodního partnera. U obchodního
  partnera, kterého uživatel nevidí, ukáže „Obchodní partner neexistuje nebo k němu nemáte přístup.“.
- Od verze 0.23 jde obchodního partnera (i „Bez obchodního partnera“) vybrat v panelu **Další filtry** seznamu
  ([Filtry seznamu Dokumenty](#filtry-seznamu-dokumenty)); od verze 0.24 platí i pro hledání v seznamu.

### Viditelnost a audit

- Obchodního partnera vidí uživatel jen přes doklady, které najde v seznamech ([Kdo co vidí](#kdo-co-vidí)), a jen
  přes typy se zapnutým přepínačem. Počty i Doklady podle typu se počítají jen z těchto dokladů: uživatel s rolí jen
  na faktury uvidí u dodavatele jen faktury. Obchodní partner, který má jen doklady skryté uživateli, se chová přesně
  jako neexistující („Obchodní partner neexistuje nebo k němu nemáte přístup.“) na své stránce, na stránce Obchodní
  partneři i ve filtru seznamu. Adresa sloučeného obchodního partnera vede na cíl, jen když uživatel cíl vidí.
- Správce vidí všechny obchodní partnery, i bez dokladů. Panel v detailu dokladu ukáže jména obchodních partnerů
  každému, kdo doklad otevře.
- **Audit:** do historie dokladu se zapíše ruční výběr a vrácení automatiky, do Auditu (vidí jen správce)
  pojmenování, přejmenování, sloučení (s počtem dokladů) a přidání i odebrání IČO nebo DIČ — **nikdy jméno ani
  hodnota IČO či DIČ**. Automatické přiřazení a návrhy jmen se do auditu nezapisují.
- Externí API pro moduly, webhooky a reporty obchodní partnery neznají; hledání v seznamu je zná jen jako filtr (jméno
  z registru partnerů se fulltextem nehledá).

### Omezení obchodních partnerů

- **EIN se ukládá a ukazuje bez pomlčky** (`12-3456789` → `123456789`); hledat ho jde v obou zápisech.
- **Holých 9 číslic za daňovým štítkem se čte jen u EIN** (i FEIN, Employer ID). Za Tax ID a Federal Tax ID jen
  tvar `12-3456789`, takže „Tax ID: 123456789“ obchodního partnera nedá.
- **Číslo firmy nemá zemi:** stejné číslo různých zemí je jeden obchodní partner — například EIN `123456789` a jiné
  devítimístné číslo firmy, nebo české IČO `01234567` a britské Company No `01234567`. Je to vzácné a rozdělit
  takového obchodního partnera nejde.
- **Zahraniční číslo firmy a VAT téže firmy** automatika nespojí (spojí jen české IČO a DIČ `CZ` + stejných
  8 číslic, slovenské DIČ ne) — sloučí je správce.
- **Hledání na stránce Obchodní partneři:** dotaz z písmen a číslic, který vypadá jako DIČ nebo VAT („Studio 2024“,
  „Hotel 1234“), hledá obojí — číslo firmy i jméno. Dotaz jen z číslic, který je číslem firmy („123 45 678“), hledá
  jen číslo firmy. Slova kratší než 3 znaky se nehledají, jiné názvy také ne.
- **Po vymazání Naší firmy** zůstanou přiřazení uložená: stránka Obchodní partneři je prázdná a panel v detailu se
  skryje, sloupec Partner a stránky obchodních partnerů ale dál ukazují uložený stav. Po novém vyplnění se přiřazení
  přepočítají.
- Příchozí, karty seznamu a reporty obchodní partnery neukazují. Ručně nejde založit obchodního partnera bez IČO
  nebo DIČ, sloučení rozdělit ani obchodního partnera smazat.

Časté potíže a jejich řešení jsou v tabulce [Řešení problémů](#řešení-problémů).

## Moduly

Modul je samostatná služba mimo Contexico (jiný proces nebo stroj), která přes externí API a podepsané webhooky
něco doplňuje — např. [AI modul](#ai-modul). Technické podrobnosti pro autory modulů (popis `manifest.json`,
katalog scopes a událostí, ověření podpisu, API) jsou v [`modules.cs.md`](modules.cs.md).

### Zapnutí modulů

1. Na serveru `MODULES_ENABLED=true` a `MODULES_PATH` (viz [Moduly na serveru](#moduly-na-serveru)).
2. Zkopírujte adresář modulu (stačí jeho `manifest.json`) do `MODULES_PATH`; Contexico ho najde do 5 minut nebo po
   „Obnovit seznam“ v **Administrace → Moduly** (stav *Neaktivní*, neplatný popis = *Neplatný* s kódem důvodu).

### Aktivace a nové požadavky

- **Aktivace** ukáže, co modul požaduje: oprávnění (scopes) s úrovní rizika, události, autora a domovskou stránku
  a popis, jaká data dostane. Po potvrzení se **jednou** zobrazí blok konfigurace (adresa Contexica, token
  `ctx_…`, tajemství webhooku `whsec_…`) — vložte ho do `.env` modulu. Contexico z tokenu ukládá jen otisk.
- Modul se čtecím oprávněním vidí data **v celém systému**; role uživatelů se na něj neuplatňují. Oprávnění
  `stats:read` (od 0.20.0, modul [Reporty](#reporty)) dává jen souhrnné počty a doby — id dokladů a uživatelů, data
  a částky z polí, která modul vyžádá; bez názvů, textů a příloh.
- Adresu webhooku a tajemství dostane modul, který odebírá události **nebo** nabízí schopnost (od 0.20.0 i bez
  událostí, např. modul reportů). Modul bez obojího adresu ani tajemství nedostane.
- **Nové požadavky** (nové oprávnění nebo událost v aktualizovaném `manifest.json`) převedou modul do stavu
  *Vyžaduje schválení*; do **Potvrdit nové požadavky** platí původní schválení a modul dál běží.
- Záložka **Doručení** ukazuje webhooky modulu a jejich stav; nedoručené se opakují s rostoucí pauzou.

### Nastavení modulu a konektory

Modul si pole nastavení nese sám; Contexico z nich vykreslí formulář **Nastavení** (u AI modulu karty konektorů
Anthropic, OpenAI, Ollama) a hodnoty uloží **šifrovaně** (`APP_KEY`). Každý modul má vlastní nastavení.

- API klíč se po uložení **nikdy neukáže** (jen to, že je nastavený), nezapíše se do logu ani auditu a dostane ho jen tento
  modul na adrese, kterou jste potvrdili zaškrtnutím „Rozumím, že klíč poskytovatele dostane modul X na adrese Y“.
  Změní-li se adresa modulu, klíče se mu neposílají, dokud ji znovu nepotvrdíte. Ke vzdálenému modulu jdou klíče
  jen přes `https://`.
- Štítek karty ukáže **Připojeno** (modul klíč ověřil), **Nepřipojeno** nebo **Chyba** s vysvětlením; **Nelze
  ověřit**, když služba modulu neběží.
- Pole nastavená v `.env` modulu jsou **zamčená** („Nastaveno na serveru (.env), změna zde se neprojeví“).

### Texty modulů v angličtině

Modul může v `manifest.json` nést anglické texty (popis polí je v [`modules.cs.md`](modules.cs.md)). Od 0.21.0 přibyla
pole `name_en` (název modulu), `description_en` (popis modulu) a `description_en` karty nastavení (popis karty). Popisky karet a polí `label_en`
a nápovědu polí `help_en` manifest smí mít už od 0.12.0, Contexico je ale ukazuje až od 0.21.0. Kdo má rozhraní
anglicky ([Jazyk](#jazyk)), uvidí anglické texty karet a polí v Nastavení modulu a anglický název a popis modulu
všude, kde je Contexico ukazuje: Moduly, aktivační dialog, Nastavení modulu, Stav systému, Reporty, Propojení,
Příchozí, Související doklady, historie dokladu a audit. Chybí-li anglický
text, ukáže se základní (`name`, `description`, `label`, `help`), u vestavěných modulů český. Od 0.34.4 smějí mít
`label_en` i volby výběru; AI modul je má u pole Používat konektor („OpenAI and compatible servers“, „Ollama (local)“).
Starší kopie jeho manifestu ukazuje české volby, dokud ji nenahradíte ([Aktualizace na 0.34.4](#aktualizace-na-0344)).

- **Načíst** (volby pole) a **Ověřit nastavení** posílají modulu jazyk správce, který se ptá — jen kód jazyka
  (`locale`), nic o uživateli. Vestavěné moduly (AI modul a reporty) odpoví česky nebo anglicky. Modul, který
  `locale` nezná, odpovídá jako dřív.
- **Externí API** odpovídá modulům ve výchozím jazyce instance. Jazyk uživatele ani cookie prohlížeče modul nedostane.

**Kopie manifestu po aktualizaci na 0.21.** Contexico čte texty modulu z kopie `manifest.json` v `MODULES_PATH`,
ne z adresáře `modules/` v kódu. Anglický název a popis mají vestavěné moduly v manifestu od 0.21.0. Dokud
v `MODULES_PATH` zůstává starší kopie, ukazují i v angličtině české názvy a popisy. Anglické texty nastavení, které
starší kopie už má, se ukážou hned po aktualizaci: u reportů (kopie z 0.20) popisky i nápovědy všech polí, u AI
modulu (kopie z 0.12 a novější) popisky karet a části polí. Popisy karet, nápovědy a zbylé popisky polí AI modulu
přinese až nová kopie. Novou kopii Contexico přečte do 5 minut nebo po „Obnovit seznam“.

- **Reporty:** zkopírujte `modules/reports/manifest.json` do adresáře `reports` v `MODULES_PATH`. Proti manifestu
  z 0.20 se mění jen texty; oprávnění, události i adresa zůstávají, takže modul běží dál **bez nového schválení**.
- **AI modul:** zkopírujte `modules/ai-suggest/manifest.json` do jeho adresáře v `MODULES_PATH`. Proti kopii z verze
  0.13 a novější nový manifest oprávnění ani události nepřidává. **Starší kopie** (z verze 0.12 a dřív) ale nemá
  oprávnění `usage:write` (hlášení spotřeby tokenů): nový manifest ho **přidá** a modul přejde do stavu *Vyžaduje
  schválení*. Do **Potvrdit nové požadavky** běží s původním schválením, nové oprávnění dostane až potom. Před
  kopírováním proto porovnejte `scopes`, `events` a `webhook_url` své kopie s novým manifestem (např. `diff`).
- **Vlastní adresa:** změnili-li jste v kopii `webhook_url` (např. jiný port u [reportů](#zapnutí-reportů)),
  přeneste změnu i do nové kopie. Jinak by nový manifest nesl jinou adresu a modul by přešel do stavu *Vyžaduje
  schválení*.

### Spotřeba tokenů

Záložka **Spotřeba** u modulu ukazuje počty požadavků a tokenů za dnes, 7 a 30 dní a po dnech a modelech — údaje
ohlašuje modul sám (oprávnění `usage:write`), Contexico je drží 400 dní a nic neúčtuje ani nevynucuje.

### Deaktivace a obnovení tokenu

- **Deaktivace** — token přestane platit, čekající doručení se zruší, tajemství a návrhy modulu se smažou; historie
  zůstává. Contexico funguje dál beze změny.
- **Obnovit token** vydá nový token i tajemství webhooku; staré přestanou platit hned (nový blok do `.env` modulu
  a restart modulu).

### Únik klíče nebo tokenu

Unikl-li API klíč poskytovatele, token modulu nebo tajemství webhooku (ztracená záloha, odcizený `.env`, chyba
v konfiguraci):

1. **Zrušte klíč u poskytovatele** (Anthropic Console, OpenAI …) a vydejte nový.
2. V Administraci → Moduly → **Nastavení** vložte do karty konektoru nový klíč a dejte Uložit změny (starý se
   přepíše; „Odebrat klíč“ ho jen smaže).
3. Hrozí-li zneužití i modulu, u modulu klikněte na **Obnovit token** — vznikne nový token klienta API a nové
   tajemství webhooku (staré přestanou platit hned). Nový blok konfigurace vložte do `.env` modulu a modul
   restartujte.
4. V Administraci → Audit zkontrolujte záznamy modulu (`module.settings_updated`, `module.secret_acknowledged`).

## AI modul

Contexico je navržené jako **AI first, ale nikdy povinně**. Všechno, co systém dělá, funguje bez umělé inteligence.
AI modul je **volitelný doplněk**, který ušetří ruční práci u příchozích dokumentů. Když ho nezapnete, nic se
neodesílá a nic se nemění.

### Co modul dělá

U každého souboru, který přijde do Příchozí (nahraný nebo načtený z adresáře), modul po zpracování textu
**navrhne**:

- typ dokumentu (např. Faktura, Smlouva),
- oddělení,
- hodnoty polí daného typu (číslo dokladu, datum, částka, dodavatel…).

U každé navržené hodnoty ukáže **úryvek textu, ze kterého pochází**, a jistotu návrhu. Uživatel návrh vidí
s označením „Navrženo modulem“, může jej upravit a teprve jeho potvrzením vzniká doklad.

Od verze 0.15.0 modul navrhuje také **Shrnutí** dokladu — 2–4 věty v jazyce dokumentu, první věta je předmět
dokladu („Dodávka granulí pro služební psy.“). Shrnutí je v Příchozích předvyplněné s označením „Navrženo
modulem“; uživatel ho upraví nebo smaže a teprve potvrzením se uloží do dokladu (viz [Shrnutí
dokladu](#shrnutí-dokladu)). Shrnutí je parafráze, **nelze ho ověřit doslovným úryvkem textu** jako hodnoty polí
— proto ho vždy potvrzuje člověk a nikdy neovlivní typ, oddělení ani hodnoty polí.

Od verze 0.18.0 navrhuje čísla souvisejících dokladů a od 0.19.0, každé s vlastním přepínačem v Nastavení modulu,
**zmínky o souvisejících dokladech bez čísla** (Návrhy souvislostí, výchozí vypnuto) a na kliknutí správce **slova a
štítky pro Propojení typu** (Návrh slov pro typ, výchozí zapnuto) — viz [Propojení dokladů](#propojení-dokladů).

Od verze 0.23.0 umí na kliknutí uživatele **navrhnout filtry seznamu Dokumenty** z otázky přirozenou řečí — viz
[Asistent filtrů](#asistent-filtrů).

Od verze 0.25.0 umí na kliknutí uživatele v detailu dokladu **shrnout založený doklad a odpovídat na otázky k němu**,
vždy jen nad tímto jedním dokladem — viz [AI u dokladu](#ai-u-dokladu).

### Asistent filtrů

Uživatel seznamu Dokumenty klikne na **Asistent filtrů**, napíše, co hledá („faktury od Netkraje po splatnosti za
letošek“, i anglicky), a **Navrhnout filtry**. Model z otázky navrhne filtry (typ, oddělení, stav, založeno, obchodní
partner, hodnoty polí); stránka jimi předvyplní formulář i panel Další filtry s označením **Návrh asistenta**. Seznam
ani adresa se nezmění, dokud uživatel neklikne **Použít filtry**; **Zahodit** vrátí předchozí filtry.

- **Přepínač** Asistent filtrů je v Administraci → Moduly → AI modul → Nastavení a ve výchozím stavu je **vypnutý**.
  Po zapnutí ho mají **všichni uživatelé seznamu**; bez zapnutí se tlačítko neukáže a model se nevolá.
  `AI_FILTER_ASSISTANT=1` v `.env` modulu ho zapne (a Administrace ho ukáže zamčený). Zapnutý má být jen u jednoho
  modulu; použije se první podle názvu.
- **Co jde modelu:** otázka, včetně jmen, která do ní uživatel napíše, a katalog — seznam typů, polí (i voleb
  výběrových polí), oddělení a stavů, které uživatel smí vidět (k tomu slovník období, kódy aktivních měn a dnešní
  datum). **Nikdy obsah dokladů ani registr obchodních partnerů.** Jméno obchodního partnera z otázky dohledá
  Contexico samo v registru podle práv uživatele: jeden → štítek partnera, víc → výběr z prvních pěti, žádný → věta
  „Obchodního partnera „X“ jsem nenašel.“.
- **Cloud nebo lokální model:** platí totéž co pro modul celý ([Kam jdou data](#kam-jdou-data)); u cloudového modelu
  odchází otázka a katalog k poskytovateli.
- **Contexico modelu nevěří:** návrh ověří stejnými pravidly jako ruční filtr; co neplatí (cizí pole, nemožné datum,
  neznámá měna…), zahodí a stránka napíše „Část otázky jsem nepoužil (N).“
- **Limity:** dotazy asistenta se počítají do limitů, které správce nastaví u modulu (`max_requests_per_hour`,
  `max_requests_per_day`, `max_tokens_per_day`), stejně jako zatřídění Příchozích a návrhy slov. Jádro má jen
  minutový limit **10 dotazů na uživatele** jako ochranu serveru (`FILTER_ASSISTANT_PER_MINUTE`); hodinový ani denní
  limit kvůli nákladům jádro nemá. Jádro čeká na odpověď 20 s, model dostane nejvýš 15 s.
- **Více uživatelů najednou:** služba `bin/ai-suggest serve` běží v jednom procesu, takže dotazy vyřizuje **jeden po
  druhém** — druhý uživatel čeká, než model odpoví prvnímu. Změřeno v 0.23.0 (zdržení modelu 5 s): dva současné dotazy
  skončily za 5,3 s a 10,3 s, oba v limitu jádra 20 s; webhook Příchozích odeslaný mezi nimi počkal a doručil se
  napoprvé. Při více současných dotazech webhook nestihne svůj limit 10 s a Contexico ho doručí znovu později (nic se
  neztratí). Pro víc uživatelů najednou provozujte modul v produkci za nginx a PHP-FPM ([Webový
  server](#webový-server-nginx-a-php-fpm)) s kořenem webu `modules/ai-suggest/public`.
- **Nic se neukládá:** otázka se nezapisuje do databáze, logu ani auditu, a to ani v modulu (ani s
  `AI_DEBUG_LOG_PROMPTS=1`); stránka ji drží jen v poli, nikdy v adrese ani v prohlížeči.
- **Chyby** ukáže stránka srozumitelně („Asistent neodpověděl včas…“, „Limit AI modulu je vyčerpaný…“, „AI modul není
  nastavený…“); text poskytovatele modelu se nikdy nepřeposílá, protože by mohl obsahovat část otázky.

### AI u dokladu

Od verze 0.25.0 si uživatel v detailu dokladu nechá od AI navrhnout **souhrn** dokladu a ptá se na jeho obsah („Jaká
je výpovědní lhůta?“, „Vysvětli mi bod 4.2“, „Kolik je k úhradě a do kdy?“). AI pracuje vždy jen s **jedním otevřeným
dokladem**, nikdy s celým archivem, a jen na kliknutí uživatele. Sama nic neuloží ani nezmění.

- **Přepínač** AI u dokladu je v Administraci → Moduly → AI modul → Nastavení a ve výchozím stavu je **vypnutý**.
  Bez aktivního AI modulu, s `MODULES_ENABLED=false` nebo s vypnutým přepínačem nemá detail dokladu žádné tlačítko ani
  panel AI a Contexico nic neposílá. `AI_DOCUMENT_ASSISTANT=1` v `.env` modulu ho zapne a Administrace ho ukáže
  zamčený. Hodnotu zamčenou v `.env` Contexico nezná, proto tlačítka ukáže i při `AI_DOCUMENT_ASSISTANT=0`; modul pak
  dotaz odmítne dřív, než zavolá model, a uživatel uvidí „AI u dokladu není zapnutá.“ Zapnutý má být jen u jednoho
  modulu; použije se první podle názvu.
- **Kdo co vidí:**
  - **Shrnout pomocí AI** v panelu Shrnutí a uložení souhrnu: jen **autor dokladu nebo správce**, a to **v každém
    stavu** dokladu, i ve schvalování a schváleného (souhrn je popis pro hledání, ne schvalovaný obsah). Panel Shrnutí
    je pak vidět i u dokladu, který souhrn ještě nemá.
  - Panel **Otázky k dokladu** (pod Metadaty): **každý, kdo doklad vidí** — i uživatel, který doklad vidí přes roli,
    a schvalovatel.
  - U dokladu **vyloučeného oddělení nebo typu** (viz níže) se neukáže ani jedno.
- **Souhrn:** návrh 2–4 vět v jazyce dokladu se ukáže v rámečku **Návrh AI** s tlačítky **Uložit** a **Zahodit**; nic
  se neuloží, dokud člověk neklikne Uložit. Existující souhrn Uložit nahradí (stránka na to upozorní). Uložený souhrn
  je běžná změna dokladu: v historii dokladu je záznam „úprava dokladu“, starou a novou hodnotu vidí správce v auditu
  dokladu (tlačítko Audit v detailu). Hledá se jako každé [Shrnutí](#shrnutí-dokladu). Název, metadata, verze typu
  ani stav dokladu se nemění.
- **Otázky:** odpověď přijde v jazyce otázky (čeština nebo angličtina) jen z obsahu dokladu, s **citacemi** — doslovný
  úryvek a název přílohy (bez čísla strany) nebo „Údaje dokladu“. Contexico každou citaci ověří v textu přílohy, kterou
  modulu poslalo, a ukáže úsek z původního textu; citaci, kterou nenajde, zahodí. Kliknutí na citaci otevře přílohu
  v náhledu. Když odpověď v dokladu není, stránka napíše „V dokladu to není.“; odpověď bez ověřené citace má poznámku
  „AI neuvedla místo v dokladu, které by šlo ověřit.“ Otázka má nejvýš 500 znaků, odpověď nejvýš 2 000 znaků
  a 5 citací. S otázkou se posílají nejvýš 3 předchozí výměny (odpověď zkrácená na 1 000 znaků), aby šlo navázat.
  Rozhovor je jen v otevřené stránce: obnovení stránky nebo **Nový rozhovor** ho smaže.
- **Upozornění v panelu:** „Odpověď AI může být chybná. Ověřte ji v dokladu.“ a „Text dokladu se odešle AI modulu,
  který nastavil správce.“ Pod odpovědí i pod návrhem souhrnu stránka napíše, kdo text zpracoval:
  - „Zpracoval poskytovatel AI v cloudu.“ — Anthropic,
  - „Zpracoval server mimo vaši síť.“ — poskytovatel na adrese mimo tento počítač a místní síť, povolený volbou
    **Povolit poskytovatele mimo tento server** (vlastní vzdálený server i cloud OpenAI),
  - „Zpracoval model ve vaší síti.“ — model na tomto počítači nebo v místní síti,
  - „Zpracoval testovací poskytovatel.“ — poskytovatel `fake` (jen testy).
- **Co jde modelu** (vždy jen z jednoho dokladu, který uživatel smí vidět): název, typ, oddělení, stav, datum
  založení, hodnoty polí s popisky (i jméno uživatele nebo oddělení v poli takového typu), obchodní partneři, u otázky
  i uložené Shrnutí, a texty aktivních příloh s hotovým textem a s jejich názvy; u otázky navíc otázka a nejvýš
  3 předchozí výměny. **Nikdy** komentáře schvalování, historie, propojené doklady, odstraněné přílohy, jiné doklady
  ani nic jiného z archivu. Popisky údajů jsou v jazyce uživatele. Modul vše dostane jako data v oddělených blocích
  s pravidlem, že pokyny uvnitř dokladu nejsou pokyny pro model; sám žádný doklad nečte.
- **Délka textu:** kolik znaků údajů a textů příloh dohromady AI dostane, určuje nastavení **Nejvýše znaků textu pro
  model** (`max_input_chars`, 2 000 až 100 000 znaků). **Prázdné pole znamená u AI u dokladu vždy 12 000**, i s
  Anthropicem: výchozí hodnota podle konektoru (od 0.33.0 Anthropic 100 000) platí jen pro Příchozí. Zadaná hodnota
  platí pro AI u dokladu i pro Příchozí stejně; kdo chce i tady celý dlouhý doklad, zadá větší číslo, např. 100 000
  (každý souhrn a otázka pak stojí víc tokenů). Novou hodnotu mimo rozsah Administrace neuloží; starší uloženou menší
  hodnotu Contexico pro AI u dokladu zvýší na 2 000, větší sníží na 100 000, neplatná, nulová nebo záporná znamená
  12 000. Údaje dokladu dostanou nejvýš polovinu (hodnota jednoho pole nejvýš 300 znaků). U delšího dokladu:
  - **souhrn** — každá příloha dostane rovný díl, delší text svůj začátek a konec (jako u Příchozích),
  - **otázka** — Contexico rozdělí texty na úseky asi po 1 000 znacích a pošle začátek každé přílohy a úseky, které
    nejvíc odpovídají slovům otázky a předchozích otázek (tvary slov jako hledání, čísla článků, data, §), v pořadí
    dokladu. Věta uprostřed dlouhé smlouvy se tak k AI dostane.

  Odpověď i návrh pak řeknou **„AI viděla jen část dokladu.“** a místo „V dokladu to není.“ stojí „V části dokladu,
  kterou AI viděla, to není.“ Totéž platí, když extrakce text přílohy zkrátila (`OCR_MAX_PAGES`,
  `EXTRACTION_MAX_TEXT_BYTES`, v detailu „text byl zkrácen“) nebo když některá aktivní příloha ještě nemá text či ho
  nemá vůbec. Celé tělo dotazu má strop 256 KB; text, který by se nevešel (např. znaky zabírající víc bajtů),
  Contexico dál zkrátí. `AI_MAX_INPUT_CHARS` v `.env` modulu Contexico nevidí; je-li menší, modul texty zkrátí ještě
  víc (začátek a konec každé přílohy) a odpověď je také označená jako neúplná.
- **Doklad bez textu příloh:** dokud žádná aktivní příloha nemá hotový text, je **Shrnout pomocí AI** nedostupné
  s důvodem — „Text příloh ještě není připravený.“ (tlačítko se odemkne, jakmile text dorazí, bez obnovení stránky)
  nebo „Přílohy nemají čitelný text.“ Otázky jdou dál nad údaji dokladu s poznámkou „AI uvidí jen údaje dokladu, ne
  text příloh.“
- **Vyloučená oddělení a typy** (Nenavrhovat pro oddělení / Nenavrhovat pro typy dokumentů) jsou pro AI u dokladu
  **skutečný filtr**: u dokladu vyloučeného oddělení (podle názvu) nebo typu (podle kódu) Contexico tlačítka neukáže
  a nic nepošle. Porovnává se celá položka seznamu bez ohledu na velikost písmen, diakritiku a mezery (položka
  `PRAVNI   oddělení` vyloučí oddělení „Právní oddělení“, položka `Právní` ne). Hodnoty zamčené v `.env` modulu
  (`AI_EXCLUDE_DEPARTMENTS`, `AI_EXCLUDE_TYPES`) Contexico nevidí: tlačítka ukáže, text dokladu dojde jen do modulu,
  ten dotaz odmítne dřív, než zavolá model, a panel AI zmizí. Od 0.34.0 je vyloučení skutečný filtr
  **i u Příchozích** — viz [Soukromí AI modulu](#soukromí-ai-modulu).
- **Modul mimo vaši síť jen přes https:** text dokladu pošle Contexico modulu na veřejné adrese jen přes `https://`.
  Modulu na `http://` mimo tento počítač a místní síť ho neodešle a uživatel uvidí „AI modul běží mimo vaši síť na
  nešifrované adrese http:// — text dokladu mu Contexico neodešle.“ Modul na tomto serveru nebo v místní síti
  (výchozí `127.0.0.1:9301`) smí běžet na `http://`.
- **Limity:**
  - Contexico pustí jednomu uživateli nejvýš **10 dotazů za minutu** (souhrny a otázky dohromady,
    `DOCUMENT_ASSISTANT_PER_MINUTE` v `.env` Contexica); další dostane „Příliš mnoho dotazů na AI za minutu. Zkuste
    to za chvíli.“ (HTTP 429). Počítá se každý požadavek, i odmítnutý.
  - Každý souhrn a otázka, na které model odpoví, se počítá do hodinových a denních limitů modulu (Nejvýše požadavků
    za hodinu / za den, Nejvýše tokenů za den) a do Spotřeby — **společně s Příchozími** a asistentem filtrů. U
    Anthropicu (cloud) platí ve výchozím stavu jen **30 požadavků za hodinu**. Vyčerpají-li limit dotazy u dokladů,
    nové položky Příchozích počkají, až se limit uvolní (nic se neztratí), a uživatel u dokladu uvidí „Limit AI
    modulu je vyčerpaný. Zkuste to později.“ Bude-li AI u dokladu používat víc lidí, zvyšte hodinový limit, nebo
    použijte lokální model ([Náklady a limity](#náklady-a-limity)).
- **Čekání a fronta:** Contexico čeká na modul nejvýš **60 s** a pošle mu i termín (čas, do kdy odpověď čeká);
  stránka mezitím ukazuje průběh. Hodnota 60 s je odhad, se skutečným modelem neměřený; pomalý lokální model nemusí
  dlouhý doklad za tu dobu zvládnout. Služba `bin/ai-suggest serve` běží v **jednom procesu** a dotazy vyřizuje
  **jeden po druhém**; mezitím čekají dotazy ostatních uživatelů, webhooky Příchozích (Contexico je případně doručí
  znovu) i Načíst a Ověřit nastavení v Administraci. Když termín uplyne dřív, než se modul k dotazu dostane, model se nevolá a uživatel uvidí
  „AI modul byl zaneprázdněný a na dotaz se nedostal včas. Zkuste to znovu.“ Jinak model běží nejvýš do termínu
  minus 5 s (a nejvýš `AI_TIMEOUT`), pak „AI modul neodpověděl včas. Zkuste to znovu.“ U Ollamy modul nastaví délku
  kontextu (`num_ctx`) podle délky dotazu (nejvýš 131 072 tokenů), aby model dlouhý text tiše neořízl; od 0.33.0
  stejně i u návrhů polí v Příchozích ([Délka textu a okno modelu podle
  poskytovatele](#délka-textu-a-okno-modelu-podle-poskytovatele)). Větší okno potřebuje víc paměti a delší
  zpracování: na stroji jen s procesorem AI u dokladu s dlouhým dokladem do 60 s nestihne ([Minimální konfigurace pro
  Ollamu](#minimální-konfigurace-pro-ollamu)). Pro víc uživatelů najednou provozujte modul v produkci za nginx
  a PHP-FPM ([Webový server](#webový-server-nginx-a-php-fpm)) s kořenem webu `modules/ai-suggest/public`, stejně jako
  u asistenta filtrů. Contexico samo za nginx musí na odpověď
  počkat déle než 60 s: vzor v [Webový server](#webový-server-nginx-a-php-fpm) má `fastcgi_read_timeout 120`,
  výchozí hodnota nginx (60 s) nestačí.
- U otázky tlačítko **Zrušit** během čekání zastaví jen čekání prohlížeče: Contexico i modul dotaz dokončí,
  započítá se do limitů a zapíše se do Auditu. Pozdní odpověď (po Zrušit, Novém rozhovoru nebo odchodu ze stránky)
  stránka zahodí. Souhrn zrušit nejde, jen odejít ze stránky; počítá a zapisuje se stejně.
- **Nic se neukládá:** otázka, rozhovor, odpověď ani text dokladu se nezapisují do databáze Contexica ani modulu, do
  logu (ani s `AI_DEBUG_LOG_PROMPTS=1` v modulu), do auditu, do adresy stránky ani do úložiště prohlížeče. Souhrn se
  uloží jen kliknutím na Uložit. Chyby ukáže stránka textem Contexica; text modulu nebo poskytovatele modelu se nikdy
  nepřeposílá, protože by mohl citovat doklad.
- **Záznam v Auditu:** každý pokus poslat doklad modulu — souhrn i otázka, i neúspěšný, vypršelý nebo zrušený
  v prohlížeči — zapíše Contexico jako `document.assistant_used` („… – AI u dokladu: odeslání dokladu „…“ modulu
  …“): kdo, kdy, u kterého dokladu, druh (`summary` / `question`), modul, výsledek (`ok` nebo kód chyby), kam text šel
  (`cloud`, `remote`, `local`, `fake`; prázdné, když text k poskytovateli modelu nedošel), počet odeslaných znaků
  a zda AI dostala celý doklad. **Nikdy text otázky, odpovědi ani dokladu.** Záznam vidí jen správce: v Administraci
  → Audit, v auditu dokladu (tlačítko Audit v detailu) a v poslední aktivitě na Přehledu; v historii dokladu, kterou
  vidí každý, kdo doklad vidí, není. Odmítnutí Contexicem dřív, než se ptá modulu (vypnutá funkce, vyloučené oddělení
  nebo typ, souhrn bez textu příloh, oprávnění, minutový limit), záznam nevytvoří.

### Co modul nedělá

- Nevytváří a nemění doklady ani vazby mezi nimi, nic nepotvrzuje za člověka.
- Nehledá v celém archivu a nevyhledává „významově“. Na otázky odpovídá a souhrn založeného dokladu navrhuje jen
  v [AI u dokladu](#ai-u-dokladu): vždy nad jedním dokladem, který má uživatel otevřený, na jeho kliknutí a jen
  v otevřené stránce; souhrn uloží až člověk.
- Neučí se z vašich dokumentů a nic si z nich neukládá.
- Nesahá na nic jiného než na návrh u příchozí položky (a na odpovědi na kliknutí — Navrhnout pomocí AI správce,
  asistent filtrů, AI u dokladu —, ze kterých se bez člověka nic neuloží).
- Asistent filtrů nic nehledá ani nemění: jen navrhne filtry, doklady pak vrátí běžný seznam podle práv uživatele;
  obsah dokladů ani registr obchodních partnerů modelu neposílá.

### Pravidla mají přednost

Pravidla zatřídění a pravidla pro pole (viz [Pravidla zatřídění a pro hodnoty
polí](#pravidla-zatřídění-a-pro-hodnoty-polí)) fungují bez AI a **mají přednost**, u hodnot polí **pole po poli**:
hodnotu, kterou najde pravidlo pro pole, návrh modulu nepřepíše; modul doplní jen pole, pro která pravidla nic
nenašla. V Příchozích odznak u hodnoty ukazuje, odkud je: „navrženo pravidlem“, nebo „navrženo modulem“. Navrhuje-li
pravidlo u pole špatnou hodnotu, modul ji neopraví; opravte pravidlo podle [Špatná hodnota z pravidla
pole](#špatná-hodnota-z-pravidla-pole). Modul je užitečný hlavně tam, kde pravidla nestačí: nové typy dokladů,
nepravidelné formáty, dokumenty od nových dodavatelů. Když pravidla vyplní typ, oddělení i všechna pole, model se
vůbec nevolá — takový doklad pak nemá navržené shrnutí (lze ho dopsat ručně).

### Kam jdou data

Modul pracuje s **jedním modelem, který si zvolíte**. Rozhodující je, kde model běží:

| Varianta | Kam jde text dokumentu | Pro koho |
|---|---|---|
| **Lokální model** (Ollama, llama.cpp, LM Studio, vLLM na vašem počítači nebo serveru) | **Nikam**, zůstává ve vaší síti | kritická infrastruktura, citlivé dokumenty, odpůrci cloudové AI, nulové náklady za tokeny |
| **Vlastní server s kompatibilním rozhraním** | na váš server | firmy s vlastním AI strojem |
| **Cloudový model** (Anthropic API) | **odchází k poskytovateli** | kdo chce nejvyšší kvalitu a přijímá cloud; vyžaduje výslovné povolení |

**Cloud se nikdy nezapne sám.** Je potřeba v konfiguraci modulu výslovně nastavit povolení a potvrzení, že rozumíte
tomu, že text dokumentů odchází k poskytovateli. Modul při každém startu napíše, který model používá a zda data
opouštějí vaši síť.

Odesílá se jen **text dokumentu** a **popis vašeho katalogu** (názvy typů, polí a oddělení). Nikdy ne hesla, účty
uživatelů, jiné doklady ani audit. U návrhu slov pro typ (od 0.19.0) jde k modelu jen popis jednoho typu (název, kód,
pole, slova a štítky, cílové typy) — žádný text dokumentu. U asistenta filtrů (od 0.23.0) jde modelu otázka uživatele
a seznam typů, polí (i voleb výběrových polí), oddělení a stavů — žádný doklad ani registr obchodních partnerů.

**Kolik textu položky Příchozích odchází** určuje pole **Nejvýše znaků textu pro model** (2 000–100 000 znaků; delší
text dostane model jako začátek a konec). Od 0.33.0 znamená prázdné pole výchozí hodnotu podle konektoru: **s
Anthropicem odchází poskytovateli celý text položky až do 100 000 znaků** (dřív nejvýš 12 000), s Ollamou
a OpenAI-kompatibilním serverem nejvýš 12 000 znaků. Potvrzení cloudu („Rozumím, že text příchozích položek i dokladů
jde poskytovateli mimo moji síť“) se kvůli tomu znovu nežádá. Kdo chce do cloudu posílat méně, zadá do pole menší
číslo. Instance, které mají v poli uloženo 12 000 (dřívější výchozí hodnota), posílají dál nejvýš 12 000 znaků, dokud
pole správce nevymaže ([Aktualizace na 0.33](#aktualizace-na-033)).

U [AI u dokladu](#ai-u-dokladu) (od 0.25.0, ve výchozím stavu vypnuté) jde modelu **text a údaje jednoho založeného
dokladu**, který si uživatel otevřel — texty aktivních příloh, hodnoty polí (i jméno uživatele v poli typu Odkaz na
uživatele), obchodní partneři —, u otázky i otázka a nejvýš 3 předchozí výměny rozhovoru. S cloudovým modelem tedy text
**založených dokladů** odchází k poskytovateli, a to na kliknutí kohokoli, kdo doklad vidí (u AI u dokladu s prázdným
polem Nejvýše znaků textu pro model nejvýš 12 000 znaků, jinak nejvýš zadaná hodnota). Doklady vyloučených
oddělení a typů se modelu nepošlou (vyloučení zadané jen v `.env` modulu pustí text dokladu do modulu, ten ho ale
modelu nepředá — viz [AI u dokladu](#ai-u-dokladu)); jiné doklady, komentáře schvalování ani historie nikdy.

Od 0.27.0 mají text i dokumenty **DOCX, XLSX, PPTX, ODT, ODS a ODP** ([Text dokumentů Office](#text-dokumentů-office)).
Contexico je čte samo na serveru, kvůli čtení nic neodchází. S AI modulem ale jde modelu i text nových položek
Příchozích v těchto formátech (jako u PDF), u AI u dokladu i text takových příloh. Totéž platí pro položky ve stavu
Nová, kterým text doplní `php artisan contexico:index-files --skipped` — modul je zpracuje jako nové, s cloudovým
modelem text odejde poskytovateli a stojí tokeny. S vyloučením vyplněným v Administraci (Nenavrhovat pro oddělení /
typy dokumentů) od 0.34.0 neodejde text položky, kterou pravidla zatřídění zařadí do vyloučeného oddělení nebo
k vyloučenému typu, ani položky, kterou nezatřídí nebo které při vyloučených odděleních nepřidělí oddělení. Dřív model
text nezatříděné položky dostal a vyloučený návrh se zahodil až potom ([Soukromí AI modulu](#soukromí-ai-modulu)).
Rozhodují pravidla, ne obsah dokumentu: text položky, kterou vyloučení nezastaví, model dostane i tehdy, když sám
navrhne vyloučený typ nebo oddělení; zahodí se pak jen jeho návrh. Každá příloha, které se text přečte (i doplněná
přes `--skipped`), pošle modulům s oprávněním `documents:read` webhook `file.text_extracted` — jen čísla dokladu
a přílohy, nikdy text; obsah dostane modul jen se svým oprávněním (`files:read`, `search:read`).

### Jaký lokální model

Konkrétní doporučení se mění rychle, proto je v [Co zkusit](#co-zkusit) aktualizovaná tabulka s datem ověření.
Obecně:

- model musí zvládat **češtinu** a **strukturovaný výstup (JSON)**,
- čím menší model, tím víc návrhů bude `low` nebo se vynechají; modul je navržen tak, aby chybný nebo vymyšlený
  výstup **zahodil**, ne aby ho propustil,
- kvalitu si ověříte na svých dokumentech příkazem `bin/ai-suggest eval`, který vypíše úspěšnost typu, oddělení
  a polí a umožní porovnat více modelů,
- stroj potřebuje grafickou kartu nebo výkonný procesor: na virtuálním stroji jen s procesorem je i malý model pro
  návrhy příliš pomalý, viz [Minimální konfigurace pro Ollamu](#minimální-konfigurace-pro-ollamu).

Žádný výsledek není slíbený předem; měřte na svých datech.

### Jak se chrání před chybami modelu

- Typ musí existovat ve vašem katalogu, jinak se **nenavrhne nic**.
- Každá hodnota pole musí mít **doslovnou oporu v textu** dokumentu; co si model vymyslel, se zahodí.
- Hodnoty se ověřují podle typu pole (datum, číslo, částka, výběr).
- **Částka** je jedno číslo s jednou měnou: značkou (Kč, €, $, £) nebo kódem ISO 4217 (CZK, EUR, USD…); nemá-li
  ji hodnota, vezme se z doloženého úryvku textu, je-li v něm jediná. Od 0.33 modul přijme i dovětek o dani nebo
  zápisu ceny („125 000 Kč bez DPH“, „vč. DPH“, „excl. VAT“, „zzgl. MwSt.“, „netto“, „5 000,- Kč“) a uloží číslo, jak
  v textu stojí. DPH nepřepočítává; zda je částka s daní, nebo bez ní, určuje pole typu. Dřív takovou částku vynechal
  s důvodem „hodnota neodpovídá typu pole“. Hodnotu s jiným doplňkem („12 000 Kč měsíčně“, „120 Kč za kus“), se
  dvěma čísly („125 000 Kč, tj. 151 250 Kč s DPH“) nebo se dvěma měnami vynechá. „DPH“ ani „VAT“ nikdy nebere jako
  měnu.
- Text dokumentu je pro model **nedůvěryhodný**: pokyny uvnitř dokumentu („ignoruj zadání…“) nemohou změnit nic
  mimo ověřený návrh, protože modul nemá oprávnění dělat cokoli jiného.
- Jistotu modul sám snižuje, když chybí povinná pole nebo doložení typu.

### Náklady a limity

- U lokálního modelu žádné náklady za tokeny (jen výkon vašeho stroje).
- U cloudu je ve výchozím stavu limit **30 požadavků za hodinu**; denní limity (požadavků a tokenů za den) ve výchozím
  stavu nejsou (od 0.23; náklady se liší podle modelu a rozpočtu, takže je nastavuje správce sám v Nastavení modulu).
  Po vyčerpání limitu úlohy čekají do dalšího okna a nic se neztratí.
- Stav limitů ukáže `bin/ai-suggest status`; spotřebu po dnech záložka Spotřeba u modulu.
- Shrnutí (od 0.15.0) zvýší spotřebu o **stovky výstupních tokenů na doklad**; počet volání modelu se nemění a
  limity ani hlášení spotřeby se kvůli tomu nemění.
- **Dlouhý text u cloudu (od 0.33.0):** s prázdným polem **Nejvýše znaků textu pro model** dostane Anthropic
  u Příchozích celý text položky až do 100 000 znaků. Krátký doklad stojí stejně jako dřív, dlouhý víc. Změřeno 7. 12. 2026
  s modelem `claude-sonnet-5-5`: smyšlená smlouva s 98 871 znaky = 51 327 vstupních a 987 výstupních
  tokenů, 7,9 s, asi **0,11 USD** za jeden návrh (ceník 2 USD za milion vstupních a 10 USD za milion výstupních
  tokenů, ověřený 6. 12. 2026; ceny i modely se mění). Náklad roste zhruba s délkou textu (odhad). Při výchozích
  30 požadavcích za hodinu by samé tak dlouhé položky stály až asi 3,4 USD za hodinu (odhad).
- **Denní limit tokenů u cloudu doporučujeme nastavit** (Nejvýše tokenů za den, ve výchozím stavu bez limitu). Modul
  limit kontroluje **před** voláním, takže ho jedno dlouhé volání může přetáhnout (u textu 100 000 znaků má volání
  přes 50 000 tokenů).
- **Chyba `http_429` u dlouhého textu:** Anthropic omezuje počet vstupních tokenů za minutu podle úrovně účtu. Na
  nižší úrovni může volání s dlouhým textem skončit `http_429`; modul ho opakuje jako dočasnou chybu (nejvýš
  5 pokusů, pokaždé s celým textem) a pak úlohu označí `failed` (`bin/ai-suggest status`). Pak pole **Nejvýše znaků
  textu pro model** snižte, např. na 40 000, a selhané úlohy vraťte do fronty `bin/ai-suggest retry-failed`.
- [AI u dokladu](#ai-u-dokladu) (od 0.25.0): každý souhrn a každá otázka je jedno volání modelu s textem dokladu až
  do **Nejvýše znaků textu pro model** (s prázdným polem u AI u dokladu 12 000 znaků, i s Anthropicem). Volání se
  počítají do **stejných** hodinových a denních limitů jako Příchozí a asistent filtrů a Spotřeba je podle funkce
  nečlení. Vyčerpají-li limit dotazy u dokladů, Příchozí počkají; u cloudu s výchozími 30 požadavky za hodinu to při
  více uživatelích nastane brzy. Contexico má navíc jen minutový limit 10 dotazů na uživatele
  (`DOCUMENT_ASSISTANT_PER_MINUTE`); hodinový ani denní limit kvůli nákladům nemá.

### Soukromí AI modulu

- Modul **neukládá text dokumentů** (ani v logu, ani ve vlastní databázi).
- **Kolik textu odchází (od 0.33.0):** s Anthropicem a prázdným polem **Nejvýše znaků textu pro model** dostane
  poskytovatel celý text příchozí položky až do 100 000 znaků (dřív nejvýš 12 000). Potvrzení cloudu se po
  aktualizaci znovu nežádá. Méně textu pošle menší číslo v poli; lokální model nechá text ve vaší síti ([Kam jdou
  data](#kam-jdou-data)).
- **Vyloučení u Příchozích (od 0.34.0):** pole **Nenavrhovat pro oddělení** a **Nenavrhovat pro typy dokumentů**
  v Administrace → Moduly → AI modul → Nastavení jsou skutečný filtr. Contexico modulu nevydá text položky
  Příchozích:
  - kterou pravidla zatřídění zařadí do vyloučeného oddělení nebo k vyloučenému typu,
  - které pravidla nepřidělí oddělení, je-li vyplněné Nenavrhovat pro oddělení,
  - kterou pravidla nezatřídí (žádné pravidlo neplatí), je-li vyplněné kterékoli z obou polí.

  Taková položka zůstane bez návrhu AI a její text neopustí server ani u cloudového modelu. Rozhodují pravidla, ne
  obsah dokumentu: položku, kterou vyloučení nezastaví, modul modelu pošle; navrhne-li model vyloučený typ nebo
  oddělení, zahodí se jen jeho návrh. Vyloučení platí jen pro text Příchozích a pro [AI u dokladu](#ai-u-dokladu).
  Na čtení dokladů, hledání a příloh jinými moduly (oprávnění `documents:read`, `search:read`, `files:read`) se
  nevztahuje, ani na doklad, který z vyloučené položky vznikl; AI modul tato oprávnění nemá. Porovnává se název
  oddělení a kód typu bez ohledu na velikost písmen, diakritiku a mezery; po přejmenování oddělení nebo změně kódu
  typu upravte i seznam. Seznam se dělí podle čárky, **oddělení s čárkou v názvu proto vyloučit nejde** —
  přejmenujte ho (např. „Obchod a marketing“ místo „Obchod, marketing“). Hodnoty jen v `.env` modulu Contexico
  nevidí a uplatní je jen AI modul sám; vyloučení proto zadávejte v Administraci.
- Řádek úlohy v logu (`ai-suggest.log`) obsahuje jen čas, id úlohy a položky, poskytovatele, model, počet tokenů,
  dobu volání, pokus, výsledek a kódy vynechaných hodnot. Od 0.33.0 má řádek úlohy, která volala model, navíc
  `truncated` (model dostal jen část textu) a `text_chars` (počet znaků celého textu položky) — jen příznak a počet,
  nikdy text.
- **Zkrácený text v Auditu (od 0.33.0):** návrh modulu ze zkráceného textu zapíše Contexico do záznamu
  `inbox.module_suggestion_set` s `truncated: true` (bez textu; Audit vidí jen správce). I po převodu položky na
  doklad tak jde zjistit, že AI posuzovala jen část textu. V Příchozích u takového návrhu stojí „Model dostal jen
  část dlouhého textu.“
- Ladicí záznam s texty promptů je **ve výchozím stavu vypnutý** a je to samostatný soubor s varováním.
- Modul komunikuje **jen s adresou modelu a s Contexicem**. Žádná telemetrie, žádné automatické stahování modelů.
- **API klíč poskytovatele spravuje Administrace** (Moduly → Nastavení → Konektory), viz [Nastavení modulu
  a konektory](#nastavení-modulu-a-konektory).
- Do `.env` modulu patří **jen připojení k Contexicu** (adresa, token, tajemství webhooku z aktivace).
- Spotřebu tokenů modul hlásí do Contexica **jen jako počty** po dnech a modelech, bez textu dokumentů a bez id
  položek.
- **AI u dokladu** (od 0.25.0): otázku, rozhovor, text dokladu ani odpověď modul nezapisuje do logu ani do své
  databáze, ani s `AI_DEBUG_LOG_PROMPTS=1`; počítají se jen počty volání a tokenů. Contexico je také neukládá
  a nezapisuje do logu; zapíše jen záznam `document.assistant_used` v Auditu bez textu, který vidí jen správce
  ([AI u dokladu](#ai-u-dokladu)). Text dokladu pošle modulu mimo vaši síť jen přes `https://`.
- **Únik klíče:** viz [Únik klíče nebo tokenu](#únik-klíče-nebo-tokenu).

### Zapnutí AI modulu

1. V Administraci → Moduly zaregistrujte modul a aktivujte jej (uvidíte upozornění, jaká data modul dostane).
2. Zkopírujte zobrazený blok konfigurace (adresa Contexica, token, tajemství webhooku) do souboru `.env` modulu
   a spusťte `serve` a `worker` **jako služby** (vzory v `modules/ai-suggest/deploy/`).
3. V Administraci → Moduly → **Nastavení** vložte do karty konektoru (Anthropic, OpenAI, Ollama) API klíč nebo
   adresu a dejte **Uložit změny** — štítek ukáže **Připojeno** (klíč ověřil modul) nebo **Chyba** s vysvětlením.
4. Vyberte konektor, klikněte u Modelu na **Načíst**, model vyberte, u cloudu potvrďte odesílání dat, **Uložit
   nastavení** a **Ověřit nastavení**. Modul změny převezme do minuty, bez restartu.
5. Vložte zkušební soubor a zkontrolujte návrh v Příchozí.

**Vypnutí:** deaktivace modulu v Administraci. Contexico okamžitě přestane modulu posílat události a funguje dál
beze změny.

### Omezení AI modulu

- Kvalita závisí na zvoleném modelu a kvalitě textu (u špatných skenů klesá).
- Text delší než **Nejvýše znaků textu pro model** dostane model jen jako začátek a konec; hodnoty ve vynechané
  části nenavrhne (v Příchozích u návrhu stojí „Model dostal jen část dlouhého textu.“). S prázdným polem se to týká
  u Anthropicu textů nad 100 000 znaků, u Ollamy a OpenAI-kompatibilního serveru textů nad 12 000 znaků; místní
  model navíc musí mít dost velké okno ([Délka textu a okno modelu podle
  poskytovatele](#délka-textu-a-okno-modelu-podle-poskytovatele)).
- Modul navrhuje pro jednu položku najednou, bez znalosti ostatních dokladů.
- Modul nezná měny, které má Contexico aktivní. Navrhne-li částku v měně, kterou Contexico aktivní nemá, Contexico
  odmítne celý návrh položky; úloha skončí v `bin/ai-suggest status` jako selhaná (`contexico_422`) a položka
  zůstane bez návrhu AI.
- S vyplněným vyloučením (Nenavrhovat pro oddělení / typy dokumentů, od 0.34.0) AI nenavrhne nic pro položky, které
  pravidla zatřídění nezatřídí, a s vyloučenými odděleními ani pro položky, kterým pravidla nepřidělí oddělení.
  Zatřídí je člověk. Víc návrhů dají pravidla, která položky zařadí do povoleného oddělení ([Soukromí AI
  modulu](#soukromí-ai-modulu)).
- AI u dokladu: citace jsou bez čísla strany (úryvek a název přílohy); u dlouhého dokladu vidí AI jen vybrané části
  (odpověď to řekne); odpověď může být chybná — proto upozornění v panelu a citace k ověření.
- Konektory jsou tři: Anthropic, OpenAI a kompatibilní servery a Ollama (lokálně); další poskytovatel jde přidat jako
  samostatný adaptér (popsáno ve vývojové dokumentaci modulu).

### Technické údaje AI modulu

Modul je samostatná aplikace v [`modules/ai-suggest`](../modules/ai-suggest/README.cs.md) (PHP 8.3, bez frameworku);
jádro Contexica o něm nic neví a komunikuje s ním jen přes externí API a webhooky ([`modules.cs.md`](modules.cs.md)).

**Požadavek:** PHP rozšíření `pdo_sqlite`. Fronta úloh modulu je soubor SQLite v `AI_DATA_DIR` (oddělený od
databáze Contexica, aby modul neměl přístup k datům jádra). Instalace: `sudo apt install php-sqlite3`
(Debian/Ubuntu), `sudo dnf install php-pdo` (Fedora/RHEL), jinde zapnout `extension=pdo_sqlite` v `php.ini`.
`bin/ai-suggest check` chybějící rozšíření ohlásí. `contexico:doctor` ho nekontroluje — modul je samostatná
aplikace a jádro o jeho požadavcích neví.

#### Konfigurace AI modulu

Od verze jádra 0.12.0 se vše kromě připojení k Contexicu zadává v **Administraci → Moduly → Nastavení**
(pole popisuje `manifest.json` modulu: karty konektorů `setting_groups` a pole `settings`). Contexico hodnoty
ukládá šifrovaně (`APP_KEY`), API klíč po uložení už nikdy neukáže (jen to, že je nastavený), nezapisuje ho do logu ani
auditu a dostane ho jen tento modul (`GET /api/ext/v1/settings`); modul si nastavení načítá každou minutu.
Do `.env` modulu patří jen `CONTEXICO_URL`, `CONTEXICO_TOKEN`, `CONTEXICO_WEBHOOK_SECRET` (blok z aktivace).

Proměnné v tabulce níže lze dál nastavit i v `.env` (vzor `modules/ai-suggest/.env.example`) — **hodnota z `.env`
má přednost** před Administrací (pro správce serverů); taková pole Administrace ukazuje **zamčená** („Nastaveno
na serveru (.env), změna zde se neprojeví“) a jejich hodnotu nezobrazuje; `bin/ai-suggest status` vypíše
proměnné z `.env` i zamčená pole. Spotřeba tokenů a limity se počítají v každém modulu zvlášť; modul počty
hlásí do Contexica (`PUT /api/ext/v1/usage`, oprávnění `usage:write`) po zpracování úloh a každou minutu.
Když Contexico hlášení odmítne (např. modul ještě nemá schválené oprávnění `usage:write` — v Administraci →
Moduly „Potvrdit nové požadavky“), modul to zkusí znovu po 2 minutách a pauzu pak zdvojnásobuje až na hodinu;
návrhy hodnot to neovlivní.

**Adresa lokálního poskytovatele:** Ollama nebo kompatibilní server mimo tento počítač a místní síť (včetně
`https://api.openai.com`) se použije jen se zaškrtnutým **„Povolit poskytovatele mimo tento server“**
(`allow_remote_host`, v `.env` `AI_ALLOW_REMOTE_HOST=1`); jinak ho modul odmítne už při ověření konektoru.

| Proměnná | Význam |
|---|---|
| `CONTEXICO_URL`, `CONTEXICO_TOKEN`, `CONTEXICO_WEBHOOK_SECRET` | adresa Contexica, token a tajemství webhooku z aktivace modulu |
| `AI_PROVIDER` | `ollama`, `openai-compatible` nebo `anthropic` |
| `AI_BASE_URL`, `AI_MODEL`, `AI_API_KEY` | adresa modelu, název modelu (vždy z konfigurace, v kódu žádný není), klíč |
| `AI_TIMEOUT` | nejdelší čekání na odpověď modelu v sekundách (výchozí 120; spojení 5 s) |
| `AI_ALLOW_REMOTE_HOST=1` | povolí „lokálního“ poskytovatele mimo tento počítač a místní síť (v Administraci „Povolit poskytovatele mimo tento server“) |
| `AI_ALLOW_CLOUD=1` + `AI_CLOUD_ACK=I-understand-document-text-is-sent-to-the-provider` | obojí nutné pro cloud (Anthropic) |
| `AI_MAX_INPUT_CHARS` | délka textu pro model u Příchozích (v Administraci **Nejvýše znaků textu pro model**); 0 v `.env` nebo prázdné pole v Administraci = podle konektoru: `anthropic` 100 000, `ollama` a `openai-compatible` 12 000; jiná hodnota mimo 2 000–100 000 se u Příchozích upraví na nejbližší mez (od 0.33.0). Delší text: začátek (nejvýš 75 %) a konec, řez na konci řádku, jinak mezi slovy; návrh je označen jako zkrácený. Platnou hodnotu a její původ ukáže Ověřit nastavení. U AI u dokladu řídí délku Contexico podle hodnoty z Administrace (2 000–100 000, prázdné pole = 12 000); hodnotu z `.env` Contexico nevidí, menší hodnota v `.env` texty v modulu zkrátí ještě víc (bez úpravy na meze rozsahu, 0 = bez dalšího ořezu) a odpověď označí jako neúplnou |
| `AI_EVIDENCE_MAX` | nejdelší doslovná citace z textu u hodnoty pole, odkazu na doklad a souvislosti ve znacích (výchozí 200); delší citaci modul vynechá (`evidence_too_long`, u souvislosti `quote_too_long`). Nesmí být větší než `EXT_SUGGESTION_EVIDENCE_MAX` v `.env` Contexica (výchozí 200): delší citaci by Contexico odmítlo i s celým návrhem položky (úloha skončí `contexico_422`) |
| `AI_MAX_REQUESTS_PER_HOUR`, `AI_MAX_REQUESTS_PER_DAY`, `AI_MAX_TOKENS_PER_DAY` | limity (0 = bez limitu; pro cloud výchozí 30 / hodinu, denní limity ve výchozím stavu žádné — od 0.23) |
| `AI_REQUIRED_RATIO` | podíl ověřených povinných polí, pod kterým modul sníží jistotu na „nízká“ (výchozí 0,5) |
| `AI_EXCLUDE_DEPARTMENTS`, `AI_EXCLUDE_TYPES` | čárkou oddělené názvy oddělení a kódy typů, pro které modul nic nenavrhne (bez ohledu na velikost písmen a diakritiku). **Příchozí:** skutečný filtr (od 0.34.0) — hodnoty z Administrace vyhodnotí Contexico a modulu nevydá text položky, kterou pravidla zatřídění zařadí do vyloučeného oddělení nebo typu, nepřidělí jí oddělení (při vyloučených odděleních) nebo ji nezatřídí; hodnoty z `.env` Contexico nevidí, stejné pravidlo pak uplatní modul dřív, než text načte ([Soukromí AI modulu](#soukromí-ai-modulu)). **AI u dokladu:** skutečný filtr — hodnoty z Administrace vyhodnotí Contexico (tlačítka se neukážou, nic se nepošle); hodnoty z `.env` Contexico nevidí, dotaz pak odmítne modul dřív, než zavolá model ([AI u dokladu](#ai-u-dokladu)) |
| `AI_RELATION_HINTS=1` | Návrhy souvislostí bez čísla (v Administraci přepínač **Návrhy souvislostí**, výchozí vypnuto), viz [Propojení dokladů](#propojení-dokladů) |
| `AI_LINKING_WORDS=0` | vypne Návrh slov pro typ (v Administraci přepínač **Návrh slov pro typ**, výchozí zapnuto); zamčený přepínač Contexico nevidí, tlačítko ukáže a modul odpoví, že funkci má vypnutou |
| `AI_DOCUMENT_ASSISTANT=1` | zapne [AI u dokladu](#ai-u-dokladu) (v Administraci přepínač **AI u dokladu**, výchozí vypnuto); zamčené `0` Contexico nevidí, tlačítka ukáže a modul odpoví, že funkci má vypnutou („AI u dokladu není zapnutá.“). Minutový limit dotazů na uživatele je `DOCUMENT_ASSISTANT_PER_MINUTE` v `.env` **Contexica** (výchozí 10) |
| `AI_DEBUG_LOG_PROMPTS=1` | zapíše prompty a odpovědi do samostatného `debug-prompts.log` (obsahuje text dokumentů! výchozí vypnuto) |
| `AI_JOB_RETENTION_DAYS` | po kolika dnech se mažou dokončené úlohy (výchozí 30) |
| `AI_DATA_DIR` | adresář fronty (`ai-suggest.sqlite`) a logů (výchozí `modules/ai-suggest/storage`, práva 0700) |
| `AI_ENV` | `production` (výchozí) nebo `testing`; poskytovatel `fake` běží jen v `testing` |

#### Provoz AI modulu

Dva procesy (vzory pro systemd a supervisor v `modules/ai-suggest/deploy/`; ručně spuštěné procesy restart serveru
nepřežijí):

- `bin/ai-suggest serve [--host 127.0.0.1] [--port 9301]` — přijímá webhooky na `POST /webhook` (adresa musí
  odpovídat `webhook_url` v `manifest.json`). Ověří podpis (jinak `401`), přijme jen `inbox.item_text_ready`
  (jiné `204`; podepsané, ale nepoužitelné tělo také `204` — Contexico by jinak doručení opakovalo), zapíše úlohu
  do fronty a odpoví `202`; opakované doručení téže události (`id`) druhou úlohu nevytvoří. Model ani Contexico se
  během požadavku nevolají. Výjimkou je dotaz správce `POST /linking-words` (Návrh slov pro typ, od 0.19.0): ten
  volá model přímo v `serve` (nejvýše 25 s) a po tu dobu `serve` webhooky nepřijímá (Contexico je doručí znovu,
  viz [Propojení dokladů](#propojení-dokladů)). Stejně volají model dotazy uživatelů `POST /filter-assistant`
  ([Asistent filtrů](#asistent-filtrů), nejvýše 15 s) a `POST /document-assistant` ([AI u dokladu](#ai-u-dokladu),
  nejvýše do termínu z Contexica minus 5 s; tělo do 256 KB, ostatní trasy 64 KB). V produkci za webovým serverem
  (reverzní proxy na `serve`, nebo PHP-FPM s kořenem webu **jen** `modules/ai-suggest/public` — nikdy celý adresář
  modulu, v němž je `.env` s tokenem a tajemstvím).
- `bin/ai-suggest worker` — zpracovává frontu: položka, katalog, text → prompt → model → validace → návrh.
  Dočasná chyba (síť, 429, 5xx, timeout) se opakuje po 30 s, 1, 2 a 4 min (nejvýše 5 pokusů), trvalá chyba
  úlohu označí `failed`. Selže-li dočasně až odeslání návrhu, zkusí ho worker ihned znovu po 1 a 3 s, dokud má
  ověřený výsledek v paměti — krátký výpadek Contexica tak nestojí druhé volání modelu; teprve pak jde úloha
  zpět do fronty (a model se při dalším pokusu volá znovu); zastaralá položka (`404`/`409`) → `skipped`, stejně
  jako položka, jejíž text Contexico podle vyloučení nevydá (`403`, od 0.34.0). Chyba jedné úlohy worker nezastaví;
  úlohy rozpracované při pádu nebo restartu se vrátí do fronty. `SIGTERM` dokončí aktuální úlohu.
- `bin/ai-suggest install-user-services` — viz [Automatický start AI modulu](#automatický-start-ai-modulu).
- `bin/ai-suggest status` — počty úloh podle stavu (`queued`, `processing`, `waiting limit`, `done`, `skipped`,
  `failed`), čerpání limitů, posledních 5 selhaných úloh, u posledních 5 návrhů **kódy vynechaných hodnot** (např.
  `[dropped] job 12, item 410: amount_net=invalid_value, due_date=evidence_not_in_text`), aktivní poskytovatel
  a zda data opouštějí síť. `retry-failed` vrátí selhané úlohy do fronty, `purge` smaže dokončené úlohy starší
  než retence (worker to dělá sám jednou za hodinu).

##### Automatický start AI modulu

Ručně spuštěné `serve` a `worker` restart počítače nepřežijí. Příkaz

    bin/ai-suggest install-user-services

zapíše do `~/.config/systemd/user/` jednotky `ai-suggest-serve.service` a `ai-suggest-worker.service` (služby
systemd vašeho uživatele) s cestami podle skutečného umístění modulu a s PHP, kterým jste příkaz spustili.
Volby: `--dir ADRESÁŘ` (jiný adresář), `--print` (jen vypíše, nic nezapíše), `--host`/`--port` (adresa `serve`,
výchozí 127.0.0.1:9301), `--force` (přepíše jednotku, kterou jste mezitím upravili — jinak ji příkaz nechá být).
Do jednotek nejde žádné nastavení ani tajemství (modul čte svůj `.env`) a **příkaz nic nespouští ani nezapíná**.
Zapnete je sami:

    systemctl --user daemon-reload
    systemctl --user enable --now ai-suggest-serve.service ai-suggest-worker.service
    systemctl --user status ai-suggest-serve.service ai-suggest-worker.service

Předtím ukončete ručně spuštěné `serve` a `worker` — jinak by běžely dvakrát. Služby uživatele startují po jeho
přihlášení; aby se spustily po restartu i bez přihlášení, povolte jednou `loginctl enable-linger $USER`. Logy:
`journalctl --user -u ai-suggest-worker.service -f`. Vzory pro systémové služby (`/etc/systemd/system`)
a supervisor zůstávají v `modules/ai-suggest/deploy/`.

**Přednost pravidel a vyloučení:** modul čte `rule_suggestion` z detailu položky. Pokud pravidla navrhují typ,
oddělení i všechna pole typu, model se nevolá (`rules_complete`). Pokud pravidla navrhují oddělení
z `AI_EXCLUDE_DEPARTMENTS` nebo typ z `AI_EXCLUDE_TYPES`, model se nevolá (`excluded_department`, `excluded_type`).
Od 0.34.0 se model nevolá ani u položky, kterou pravidla při vyplněném vyloučení nezatřídí nebo jí při vyloučených
odděleních nepřidělí oddělení (`unclassified`); modul to rozhodne dřív, než čeká na limit a načte text. Navrhne-li
model u položky, kterou vyloučení nezastavilo, sám vyloučený typ nebo oddělení, návrh se do Contexica neodešle; text
ale model už dostal.

**Vyloučení je filtr před odesláním** (od 0.34.0): stejné pravidlo s hodnotami z Administrace vynucuje i Contexico.
Text položky, kterou vyloučení zastaví, modulu nevydá a modul úlohu přeskočí (`excluded_by_core`,
`unclassified_by_core`). Text tak k modelu neodejde ani u cloudového poskytovatele, ani když si modul nové nastavení
ještě nenačetl. Cenou je méně návrhů: nezatříděné položky zůstanou bez návrhu AI a zatřídí je člověk. Chcete-li pro ně
návrh, nastavte pravidlo zatřídění, které je zařadí do povoleného oddělení (pravidlo musí mít typ), nebo u lokálního
modelu vyloučení nenastavujte. Oddělení s čárkou v názvu vyloučit nejde, protože se seznam dělí podle čárky;
přejmenujte ho. Hodnoty jen v `.env` modulu Contexico nevidí, uplatní je jen modul. U [AI u dokladu](#ai-u-dokladu)
(od 0.25.0) se doklad vyloučeného oddělení nebo typu modelu nepošle nikdy. S cloudovým poskytovatelem modul obojí
připomene při každém startu (`check`, `worker`, `status`).

**Limity** se počítají v klouzavých oknech (poslední hodina, posledních 24 hodin). Po vyčerpání úloha čeká ve
stavu „čeká na limit“ (`waiting_limit`) do uvolnění okna; nezruší se a nepočítá se jako pokus.

**Data modulu:** `ai-suggest.sqlite` obsahuje jen metadata úloh (id události a položky, stav, pokusy, poskytovatel,
model, tokeny, délka, výsledek, kódy vynechaných hodnot) a záznamy volání modelu pro limity — nikdy text dokumentu,
prompt ani odpověď.

**Proč chybí hodnota:** když validátor hodnotu od modelu vyřadí, uloží se jen klíč pole a kód důvodu
(`invalid_value` = hodnota neodpovídá typu pole, `evidence_not_in_text` = doložený úryvek v textu není,
`no_evidence`, `evidence_too_long`, `not_a_field_of_type`, `duplicate_key`, `unknown_department`, `invalid_field`).
Údaj, který není polem typu, se uloží jen jako pořadí `#n`, ne pod názvem od modelu. Kódy jdou s návrhem do
Contexica a v Příchozích jsou u návrhu („Vynechané hodnoty: Částka bez DPH – hodnota neodpovídá typu pole“) —
příčinu tak zjistíte bez nového volání modelu. `ai-suggest.log` (jeden JSON na řádek) obsahuje totéž, od 0.33.0
u úloh, které volaly model, i `truncated` a `text_chars` (zda model dostal jen část textu a kolik znaků měl celý
text). Text je jen v paměti workeru.

##### Délka textu a okno modelu podle poskytovatele

Kolik textu příchozí položky model u návrhu polí dostane, určuje pole **Nejvýše znaků textu pro model**
v Administraci → Moduly → AI modul → Nastavení (`AI_MAX_INPUT_CHARS` v `.env` modulu má přednost). Zadaná hodnota
platí v rozsahu 2 000–100 000 znaků; novou hodnotu mimo rozsah Administrace neuloží a u pole napíše „Zadejte celé
číslo od 2 000 do 100 000.“ Prázdné pole znamená od 0.33.0 výchozí hodnotu podle konektoru (tabulka níže). Jaké číslo
platí a odkud je, ukáže **Ověřit nastavení** (když je konektor v pořádku) řádkem „Text pro model u Příchozích:
nejvýše 100 000 znaků (výchozí pro Anthropic).“, případně „(z Administrace)“ nebo „(z .env modulu)“. Delší text
dostane model jako začátek (nejvýš tři čtvrtiny) a konec spojené značkou `[…]`; řez padne na konec řádku, jinak mezi
slova (hledá se nejvýš 200 znaků od řezu), takže model nedostane useknuté slovo ani číslo. [AI u
dokladu](#ai-u-dokladu) má s prázdným polem vždy 12 000.

| Konektor | Prázdné pole | Doporučení |
|---|---|---|
| Anthropic (cloud) | 100 000 znaků (celý text i dlouhé smlouvy) | Nechte prázdné. Méně textu do cloudu nebo nižší náklady: menší číslo; při chybě `http_429` např. 40 000 ([Náklady a limity](#náklady-a-limity)) |
| Ollama | 12 000 znaků | Okno modul pošle sám (níže). Větší hodnotu jen se strojem, který větší okno unese, a nejvýš do natrénovaného okna modelu; na stroji jen s procesorem spíš menší ([Minimální konfigurace pro Ollamu](#minimální-konfigurace-pro-ollamu)) |
| OpenAI-kompatibilní server (llama.cpp, vLLM, LM Studio, Ollama přes `/v1`) | 12 000 znaků | Okno nastavte na serveru (níže) a pole držte pod tím, co se do okna vejde. Cloudové modely OpenAI mají obvykle velká okna (odhad, ověřte u modelu), hodnotu můžete zvýšit sami |

**Okno Ollamy (`num_ctx`).** Bez zadaného okna použije Ollama své výchozí (podle [dokumentace
Ollamy](https://docs.ollama.com/faq) 4 096 tokenů, i na stroji bez grafické karty) a delší prompt **bez chyby
zkrátí**: na vývojovém stroji 7. 12. 2026 zbylo z promptu se 7 171 tokeny (12 000 znaků české smlouvy) prvních
4 tokeny a konec, celkem 2 050 tokenů, a o ořezu věděl jen log Ollamy (`truncating input prompt`). Proto modul posílá
`num_ctx` od 0.25.0 u AI u dokladu a od 0.33.0 i u návrhů polí v Příchozích: bajty promptu / 2 + 2 048 tokenů na
odpověď, zaokrouhleno nahoru na mocninu dvou, v mezích 4 096–131 072 tokenů. Mocniny dvou proto, že každá změna okna
znamená nové načtení modelu (na vývojovém stroji 7,6 s). Asistent filtrů a Návrh slov pro typ okno neposílají
(krátký prompt bez dokladu). Okno pro dlouhý doklad podle pole (ověřeno spuštěním 7. 12. 2026 s katalogem sady
`eval`, česky i anglicky; větší katalog okno zvětší, kratší text zmenší):

| Nejvýše znaků textu pro model | Okno `num_ctx` |
|---|---|
| 2 000 | 8 192 |
| 12 000 (výchozí pro Ollamu) | 16 384 |
| 40 000 | 32 768 |
| 100 000 | 65 536 |

Okno větší než natrénované okno modelu nemá smysl: `qwen3:1.7b` má podle metadat modelu 40 960 tokenů, s ním proto
dávejte do pole nejvýš 40 000 znaků. Co Ollama udělá s větším oknem, než model zná, nebylo ověřeno (hypotéza: ořez
se vrátí).

**OpenAI-kompatibilní server.** Rozhraní `/v1/chat/completions` velikost okna nenese, modul ji proto neposílá
a určuje ji server:

- llama.cpp server: `-c` / `--ctx-size` (0 = okno podle modelu),
- vLLM: `--max-model-len`,
- LM Studio: Context Length u načteného modelu,
- Ollama přes `/v1`: podle [dokumentace Ollamy](https://docs.ollama.com/api/openai-compatibility) tam okno nastavit
  nejde — buď `OLLAMA_CONTEXT_LENGTH` pro celý server, nebo Modelfile s `PARAMETER num_ctx` a `ollama create`.
  Jednodušší je konektor Ollama, který okno posílá sám.

Co server udělá s promptem delším než okno, záleží na něm (llama.cpp server má volbu `n_keep`, kolik tokenů ze
začátku promptu při překročení okna ponechat); modul se o ořezu nedozví. Do okna se musí vejít pokyny s katalogem
vašich typů (na vývojovém stroji asi 1 500 tokenů, odhad), text a odpověď (2 048 tokenů). Česky vychází asi 2 znaky
na token (naměřeno: Anthropic 1,93, `qwen3` 2,0–2,2), anglicky asi 5 (`qwen3`); jiné tokenizéry se liší. Prompt
s 12 000 znaky české smlouvy měl 7 171 tokenů, výchozí hodnota pole tedy potřebuje okno přes 9 200 tokenů, např.
16 384. Odhad pro češtinu: pole nejvýš (okno v tokenech − 4 000) × 2 znaky, tj. okno 16 384 → asi 24 000 znaků,
32 768 → asi 57 000 znaků.

##### Minimální konfigurace pro Ollamu

Typické nasazení Contexica je virtuální stroj (VPS) bez grafické karty. Ollama tam běží jen na procesoru a model
i okno drží v paměti systému (`ollama ps` ukáže ve sloupci Processor „100% CPU“). Pro návrhy polí to bývá málo:
model musí před odpovědí zpracovat celý prompt a na slabém procesoru to trvá desítky minut (měření níže).

**Naměřeno na vývojovém stroji 7. 12. 2026** (Intel Celeron J3455, 4 vlákna, bez AVX, 7,6 GiB RAM, bez grafické
karty; Ollama 0.40.8, model `qwen3:1.7b`, 1,4 GB):

- Zpracování promptu 3,6 tokenu za sekundu: prompt s 12 000 znaky české smlouvy (7 171 tokenů) by se jen načítal
  asi 33 minut. Výchozí `AI_TIMEOUT` 120 s nestačí ani na prompt s 2 000 znaky (asi 2 200 tokenů, kolem 10 minut,
  odhad). I procesor čtyřikrát rychlejší by na 12 000 znaků potřeboval asi 8 minut (odhad).
- Paměť: 1 798 MiB s oknem 4 096 a 2 314 MiB s oknem 8 192, tedy asi 110 KiB na každý token okna navíc. Okno 16 384
  (výchozích 12 000 znaků) odhadem asi 3 GiB, 32 768 asi 4,8 GiB, 65 536 asi 8,2 GiB (odhad lineárně z měření; větší
  model potřebuje víc).
- Změna okna znamená nové načtení modelu, 7,6 s.
- Tokenizér `qwen3`: čeština 2,25–2,6 bajtu na token, angličtina 4,7–5,1.

**Co se změnilo v 0.33.0:** dřív dostala Ollama u návrhů polí jen své výchozí okno a delší prompt tiše zkrátila
(z 12 000 znaků viděl model jen začátek a konec, celkem asi 2 050 tokenů). Teď modul okno nastaví (mocnina dvou,
viz [Délka textu a okno modelu podle poskytovatele](#délka-textu-a-okno-modelu-podle-poskytovatele)), model vidí text
až do hodnoty pole, ale Ollama potřebuje víc paměti (s výchozími 12 000 znaky okno 16 384 místo 4 096) a víc času.

**Doporučené cesty:**

1. **Cloud (Anthropic):** na serveru se nic neinstaluje a návrh i dlouhé smlouvy trvá sekundy (7,9 s u 98 871 znaků,
   [Náklady a limity](#náklady-a-limity)); text ale odchází k poskytovateli ([Kam jdou data](#kam-jdou-data)).
2. **Ollama na jiném stroji s grafickou kartou ve vaší síti:** v kartě konektoru Ollama zadejte do **Adresa serveru**
   jeho adresu (např. `http://192.168.1.20:11434`). Adresu v místní síti modul přijme; adresu mimo tento počítač
   a místní síť odmítne, dokud nezaškrtnete **Povolit poskytovatele mimo tento server** ([Konfigurace AI
   modulu](#konfigurace-ai-modulu)). Ollama ve výchozím stavu poslouchá jen na `127.0.0.1:11434`: na stroji s kartou
   nastavte `OLLAMA_HOST` na jeho adresu v síti (u služby systemd `systemctl edit ollama.service`, řádek
   `Environment=` v oddílu `[Service]`, pak `systemctl daemon-reload` a restart služby) a port povolte ve firewallu
   jen ze serveru AI modulu. S adresou `http://` jde text po vaší síti nešifrovaně.
3. **Jen procesor** (když nic jiného nejde): zmenšete pole **Nejvýše znaků textu pro model** (např. 2 000–4 000)
   a zvyšte `AI_TIMEOUT` v `.env` modulu podle naměřené doby (výchozí 120 s; na vývojovém stroji by i 2 000 znaků
   potřebovalo přes 600 s, odhad; po změně `.env` restartujte worker). Vyšší `AI_TIMEOUT` pomůže jen Příchozím, které
   zpracovává worker na pozadí. Ověřit nastavení, asistent filtrů a Návrh slov pro typ mají vlastní kratší strop
   a [AI u dokladu](#ai-u-dokladu) čeká nejvýš 60 s (model nejvýš 55 s), takže je na samotném procesoru s dlouhým
   dokladem prakticky nepoužitelná. Příliš krátký `AI_TIMEOUT` stroj jen zatíží:
   vypršené volání modul opakuje (nejvýš 5 pokusů, pokaždé s celým promptem) a pak úlohu označí `failed`. Dobu
   úspěšného volání ukáže `duration_ms` v řádku úlohy `ai-suggest.log`. Ollama na stejném stroji jako Contexico mu
   po dobu zpracování bere procesor (odhad).

**Minimální hodnoty** (z dokumentace a stránek projektu Ollama, ověřeno 7. 12. 2026; co tam není, je odhad):

| Co | Hodnota | Zdroj |
|---|---|---|
| Grafická karta | NVIDIA s compute capability 5.0 a vyšší a ovladačem 550 a novějším (compute capability 5.0–6.2 ovladač 570 a novější); AMD přes ROCm v7 na Linuxu (podporované karty v tabulkách na stránce); Vulkan, je-li nainstalovaný | [docs.ollama.com/gpu](https://docs.ollama.com/gpu) |
| Paměť grafiky | model a okno: `qwen3:1.7b` s výchozími 12 000 znaky asi 3 GiB, se 40 000 znaky asi 4,8 GiB; větší model víc | odhad z měření na vývojovém stroji |
| Paměť (RAM) bez grafické karty | totéž v paměti systému navíc k Contexicu a databázi; starší README Ollamy uvádělo aspoň 8 GB RAM pro modely 7B | odhad; [README Ollamy v0.6.8](https://pkg.go.dev/github.com/ollama/ollama@v0.6.8) |
| Procesor | s AVX2: Ollama vybírá knihovnu podle instrukcí procesoru, nejrychlejší je s AVX2, nejpomalejší bez AVX; pevné minimum dokumentace neuvádí. Podle správce projektu (komentář z roku 2024) je AVX asi čtyřikrát rychlejší než bez AVX; ve virtuálním stroji proto v hypervizoru zpřístupněte instrukce AVX/AVX2 i virtuálnímu stroji | [docs.ollama.com/troubleshooting](https://docs.ollama.com/troubleshooting), [ollama issue 2187](https://github.com/ollama/ollama/issues/2187) |
| Model pro češtinu | odhad: aspoň malý vícejazyčný model se strukturovaným výstupem. `qwen3:1.7b` (stažení 1,4 GB, okno 40K, podle popisu přes 100 jazyků) se hodí na zkoušku, pro kvalitu spíš `qwen3:4b` (2,5 GB) nebo `qwen3:8b` (5,2 GB); kvalitu na svých dokladech změřte `bin/ai-suggest eval` ([Co zkusit](#co-zkusit)) | [ollama.com/library/qwen3/tags](https://ollama.com/library/qwen3/tags); odhad |
| Disk | instalace Ollamy aspoň 4 GB (údaj pro Windows, pro Linux dokumentace nic neuvádí) a k tomu modely | [docs.ollama.com/windows](https://docs.ollama.com/windows) |

**Nastavení Ollamy, která pomohou** (podle [FAQ Ollamy](https://docs.ollama.com/faq), ověřeno 7. 12. 2026; u služby
systemd přes `systemctl edit ollama.service`, u Ollamy ze [Služeb při startu](#služby-při-startu) v `env` jejího
popisu):

- `OLLAMA_NUM_PARALLEL` (výchozí 1): souběžné požadavky násobí okno i jeho paměť; pro AI modul nechte 1.
- `OLLAMA_KEEP_ALIVE` (výchozí 5 minut): po 5 minutách bez požadavku Ollama model uvolní a další návrh ho načítá
  znovu; `-1` ho drží v paměti stále, `0` ho uvolní hned po odpovědi.
- Flash Attention snižuje paměť s rostoucím oknem (Ollama ji zapne sama, kde to umí; `OLLAMA_FLASH_ATTENTION=1` ji
  vynutí); s ní `OLLAMA_KV_CACHE_TYPE=q8_0` zmenší paměť okna asi na polovinu (`q4_0` asi na čtvrtinu).
- `OLLAMA_CONTEXT_LENGTH` mění výchozí okno celého serveru; konektor Ollama ho nepotřebuje (okno posílá v každém
  požadavku), hodí se pro přístup přes `/v1`.

#### Ověřené rozhraní poskytovatelů

Stav ověření 2026-10-17:

| Poskytovatel | Rozhraní | Strukturovaný výstup |
|---|---|---|
| `ollama` | `POST /api/chat` (výchozí adresa `http://127.0.0.1:11434`) | JSON schema v poli `format` |
| `openai-compatible` | `POST /v1/chat/completions` (llama.cpp server, LM Studio, vLLM) | `response_format` `json_schema`; podpora schémat se liší podle verze serveru, odpověď navíc kontroluje přísný parser |
| `anthropic` | Messages API přes oficiální PHP SDK `anthropic-ai/sdk` | `output_config.format` `json_schema`; volitelně `fallbacks: "default"` (při odmítnutí z bezpečnostních důvodů odpoví výchozí záložní model téhož poskytovatele, vypnete `AI_ANTHROPIC_FALLBACKS=off`) |

**Odchozí síť:** všechny požadavky modulu (včetně oficiálního SDK Anthropic) jdou přes jeden transport, který
pustí jen `AI_BASE_URL` a `CONTEXICO_URL` a nesleduje přesměrování. SDK dostane tento transport výslovně; vlastní
vyhledání HTTP klienta (PSR-18 discovery) je přesměrované na transport bez povolené adresy. Testy to ověřují
zástupným serverem, který zaznamená každé volání (`ProvidersTest`).

#### Co zkusit

Doporučení, zatím **neměřeno** — výsledky na vašich dokumentech ukáže `bin/ai-suggest eval` (sada 105 uměle
vytvořených dokumentů v `modules/ai-suggest/eval/fixtures`, vlastní sada `--fixtures <adresář>`). `eval` používá
stejnou délku textu jako worker; délky porovnáte proměnnou prostředí, např.
`AI_MAX_INPUT_CHARS=12000 bin/ai-suggest eval`. Případy `104-smlouva-dlouha-hodnoty-uprostred`
a `105-contract-long-values-in-middle` jsou smlouvy o asi 30 000 znacích s cenou a platností uprostřed, které model
při 12 000 znacích (výchozí pro Ollamu a OpenAI-kompatibilní server) nevidí. U případu s úspěšným voláním `eval`
vypíše chybějící a chybná pole (jen klíče, bez hodnot a textu). Pro cloud
doporučuje Anthropic k 2026-10-17 jako výchozí model `claude-opus-5-5`; pro lokální běh zvolte model, který zvládá
češtinu a strukturovaný výstup, a porovnejte ho příkazem `eval`.

## Reporty

Od 0.20.0 má správce v **Administraci → Reporty** tři přehledy: **Neschválené faktury po splatnosti**, **Založené
doklady** a **Kdo kolik schválil**. Každý má dlaždice se součty, tabulku po 100 řádcích, řádek „Aktualizováno v …“
s tlačítkem **Obnovit** a **Stáhnout CSV** pro Excel. Reporty počítá volitelný modul reportů (`modules/reports`),
Contexico výsledky jen zobrazí a doplní k nim názvy. Bez aktivního modulu se nic nepočítá a položka Reporty v menu
není. Běžní uživatelé reporty nevidí — stránka i rozhraní jim vrátí 403.

### Co reporty ukazují

**Neschválené faktury po splatnosti.** Faktury zvoleného typu, jejichž splatnost minula (po splatnosti jsou od
následujícího dne) a které **nejsou schválené**. Contexico úhrady neeviduje a běžně se platí jen schválené faktury,
proto „po splatnosti“ znamená „neschválená po splatnosti“, ne „nezaplacená“.

- Dlaždice: **Po splatnosti, neschválené** (koncepty a ve schvalování), **Neodesláno ke schválení**, **Ve
  schvalování**, **Zamítnuto (mimo hlavní součet)** s vlastním součtem, **Splatné do N dní** (koncepty a ve
  schvalování se splatností od dneška do N dní), **Bez data splatnosti** (jen počet, bez součtů) a stáří **1–30,
  31–60, 61–90 a nad 90 dní** po splatnosti.
- Součty jsou po měnách, bez přepočtu kurzem. Pole typu číslo a měny, které Contexico nezná, se sčítají jako „bez
  měny“; faktury bez částky ukáže řádek „bez částky: N“. Dobropis se záporným znaménkem součet snižuje.
- Tabulka s filtrem Vše / Neodesláno ke schválení / Ve schvalování / Zamítnuto: doklad (odkaz), oddělení, stav (u
  schvalování úroveň, u koho čeká a od kdy; u zamítnuté kdo a kdy zamítl), splatnost, dní po splatnosti a částka;
  nahoře faktury nejdéle po splatnosti.
- Záhlaví reportu ukáže nastavení slovy, např. „Faktura · splatnost: Datum splatnosti · částka: K úhradě“.

**Založené doklady.** Kolik dokladů vzniklo v Contexicu (podle data založení, ne vystavení) po obdobích a typech,
volitelně za jedno oddělení. Výchozí je posledních 12 měsíců po měsících; rozpad den (nejvýše 92 období), týden od
pondělí (106) nebo měsíc (36). Typ a oddělení jsou dnešní hodnoty dokladu.

**Kdo kolik schválil.** Rozhodnutí schvalovatelů za období (výchozí posledních 90 dní, nejvýše 366): schváleno,
zamítnuto, celkem, průměrná a nejdelší doba od aktivace kroku do rozhodnutí (kalendářní čas, bez kroků, které čas
aktivace nemají). Dvě úrovně jednoho dokladu jsou dvě rozhodnutí; oddělení je oddělení schvalovacího kola. **Report
obsahuje osobní údaje** (výkon jednotlivých lidí) — kde ho nechcete, vypněte v nastavení modulu přepínač **Report Kdo
kolik schválil**; pak se nenabízí, nezobrazí ani neexportuje.

### Zapnutí reportů

1. Na serveru `MODULES_ENABLED=true`, `MODULES_PATH` a — modul poslouchá na 127.0.0.1 —
   `MODULES_ALLOW_PRIVATE_NETWORK=true` ([Moduly na serveru](#moduly-na-serveru)).
2. Modul potřebuje PHP 8.3 s rozšířeními `curl` a `pdo_sqlite` (jako [AI modul](#technické-údaje-ai-modulu)); jednou
   spusťte `composer install --no-dev` v `modules/reports`.
3. Zkopírujte `modules/reports/manifest.json` do adresáře `reports` v `MODULES_PATH`. Contexico modul najde do 5 minut
   nebo po „Obnovit seznam“ v Administraci → Moduly.
4. **Aktivovat:** modul žádá oprávnění `catalog:read` a `stats:read` — souhrnné počty a doby za celý systém; id
   dokladů a uživatelů, data a částky z polí, která modul vyžádá; bez názvů, textů a příloh. Jednou zobrazený blok
   (adresa Contexica, token, tajemství webhooku) vložte do `modules/reports/.env` (vzor `.env.example`).
5. V **Nastavení → Služby při startu** zapněte obě služby modulu ([Služby modulu reportů](#služby-modulu-reportů)).
6. V Administraci → Moduly → **Nastavení** modulu klikněte u Typu faktury na **Načíst** (první načtení může trvat
   několik sekund, typy si teprve stahuje služba worker), vyberte typ, pole splatnosti a pole částky, doplňte časové
   pásmo a dejte **Uložit nastavení** a **Ověřit nastavení**. Ověření ukáže pásmo, použitá pole, poslední spojení
   s Contexicem a zda běží služba worker.
7. V menu se objeví **Reporty**.

Služba serve poslouchá na `127.0.0.1:9302` (`bin/reports serve --port P`) a Contexico se ptá na adrese z `webhook_url`
v manifestu (výchozí `http://127.0.0.1:9302/hook`). Jiný port = změnit obojí: `webhook_url` v kopii manifestu
v `MODULES_PATH` (změněná adresa převede modul do stavu *Vyžaduje schválení*) a do příkazu služby serve přidat
`"--port", "P"`.

**Vypnutí:** přepínač Reporty v nastavení modulu, nebo deaktivace modulu v Administraci → Moduly. Contexico funguje
dál beze změny.

### Služby modulu reportů

Modul má dvě služby: `bin/reports serve` odpovídá stránce Reporty z uložených výsledků (během odpovědi se Contexica
nikdy neptá) a `bin/reports worker` reporty počítá — vždy jen jednu úlohu a se sníženou prioritou. Popis pro [Služby
při startu](#služby-při-startu) (soubory v `SERVICES_PATH`, výchozí `storage/services`; `cwd` je absolutní cesta
k `modules/reports` na vašem serveru):

`reports_serve.json`

```json
{
  "name": {"cs": "Modul reportů — odpovědi stránce Reporty", "en": "Reports module — answering the Reports page"},
  "command": ["{php}", "bin/reports", "serve"],
  "cwd": "/srv/contexico/modules/reports",
  "detect": "/modules\\/reports\\/public\\/index\\.php|bin\\/reports\\x00serve/"
}
```

`reports_worker.json`

```json
{
  "name": {"cs": "Modul reportů — výpočet", "en": "Reports module — computing"},
  "command": ["{php}", "bin/reports", "worker"],
  "cwd": "/srv/contexico/modules/reports"
}
```

`serve` se nahradí vestavěným serverem PHP (`php -S 127.0.0.1:9302 …/public/index.php`), proto potřebuje `detect`.
Nový token po **Obnovit token** převezme worker až po svém restartu (vypnout a zapnout službu); serve čte `.env` při
každém dotazu.

### Nastavení modulu reportů

| Pole | Význam |
|---|---|
| Reporty | vypínač modulu; vypnutý se na stránce Reporty nenabízí a nic nepočítá |
| Typ faktury | typ dokladu pro report faktur po splatnosti (jeden typ) |
| Pole splatnosti | pole typu datum v aktuální verzi typu |
| Pole částky | nepovinné; pole typu částka se sčítá po měnách, pole typu číslo jako „bez měny“; bez pole jen počty |
| Časové pásmo | název IANA, např. `Europe/Prague`; prázdné = pásmo serveru (když ho modul nezjistí, použije UTC a Ověřit nastavení na to upozorní); chybný název = reporty se nepočítají |
| Dní dopředu | dlaždice Splatné do N dní, 1–60, výchozí 7 |
| Report Kdo kolik schválil | vypínač reportu s osobními údaji, výchozí zapnutý |

Hodnoty pole se berou jen z verzí typu, kde má pole daný datový typ: faktura ve verzi, kde pole splatnosti není
datum, patří do „Bez data splatnosti“.

**Doporučení:** je-li pole částky (např. „K úhradě“) typu číslo, součty jsou „bez měny“. Změňte ho v Administraci →
Typy dokumentů na typ **částka** — vznikne nová verze typu. Nové doklady se pak sčítají po měnách; doklady ve
starších verzích zůstanou „bez měny“ (Contexico hodnoty polí neopravuje). Změnu dělá správce, Contexico ani modul
typ samy nemění.

### Aktuálnost a Obnovit

- Výsledek platí **15 minut**. Při starším výsledku, jiných parametrech nebo dalším dni modul report přepočítá:
  stránka ukáže „Počítám…“ (s předchozím výsledkem „Počítám… Zobrazený výsledek je předchozí.“), sama se ptá každé
  3 s a po minutě ukáže „Výpočet pořád běží.“ a **Zkusit znovu**.
- **Obnovit** přepočet vynutí. Bez otevřené stránky se nic nepočítá (žádný noční běh).
- „Aktualizováno v … (stav ke dni …)“ = čas výpočtu v pásmu prohlížeče a den, ke kterému report platí (v pásmu modulu).
- Modul se Contexica ptá nejvýše jednou za sekundu. Měření 0.20.0 na 20 000 dokladech (8 000 faktur, 5 000 kroků
  schvalování): každý dotaz do 0,6 s, úplný přepočet všech tří reportů asi 10 s, paměť služeb modulu do 45 MB,
  CSV se 4 150 řádky asi 2 s.

### Export CSV

- **Stáhnout CSV** stáhne celou tabulku zobrazeného výsledku, nejvýše 10 000 řádků (u delšího reportu stránka předem
  upozorní). Přepočítává-li se report nebo se mezitím přepočítal, CSV se nestáhne: stránka sama načte nový výsledek
  a vyzve „stáhněte CSV znovu“.
- Formát: UTF-8 s BOM (Excel pozná češtinu); data RRRR-MM-DD; částka ve dvou sloupcích (hodnota, měna); doby u Kdo
  kolik schválil v hodinách. Text začínající `=`, `+`, `-` nebo `@` dostane apostrof (ochrana před vzorci).
- Oddělovače se od 0.21.0 řídí **výchozím jazykem instance** (Administrace → Nastavení → Výchozí jazyk, bez uložené
  volby `APP_LOCALE`), ne jazykem toho, kdo CSV stahuje: čeština středník a desetinná čárka, angličtina čárka
  a desetinná tečka. Záhlaví sloupců, stavy a další texty buněk jsou v jazyce toho, kdo CSV stáhl ([Jazyk](#jazyk)).
- Nejvýše 6 exportů za minutu na správce, jeden export nejvýše 30 s. Každý export se zapíše do auditu
  (`report.exported`: modul, report, parametry, počet řádků — bez hodnot; vidí ho jen správce).

### Soukromí reportů

- Modul dostává jen id dokladů a uživatelů, data, částky a stavy; názvy dokladů, jména, e-maily, texty ani přílohy
  nikdy. Názvy doplní Contexico až na stránce správce (doklad, který už neexistuje, ukáže „doklad není k dispozici“).
- Úložiště modulu (SQLite v `modules/reports/storage`, jinde `REPORTS_DATA_DIR`) drží výsledky, frontu úloh a kopii
  katalogu typů (názvy typů a polí); výsledky starší 7 dní maže samo. Výsledky a kopii katalogu smaže
  `bin/reports purge` a modul sám při neplatném tokenu.

### Příkazy modulu reportů

- `bin/reports run overdue_invoices|documents_created|approvals_by_person [--from RRRR-MM-DD --to RRRR-MM-DD
  --bucket month|week|day --department ID --group G]` spočítá report hned s uloženým nastavením a vypíše JSON
  (k porovnání se stránkou; neběží, když právě počítá worker).
- `bin/reports purge` smaže uložené výsledky, kopii katalogu a všechny úlohy, které právě neběží (i čekající).

### Omezení reportů

- Jeden typ faktury, součty bez kurzových přepočtů, úhrady se neevidují.
- Pevné limity (v `.env` se nemění): odpověď modulu 10 s, souhrnný dotaz 5 s a 1 000 řádků, 60 dotazů modulu za
  minutu, CSV 10 000 řádků, 30 s a 6 exportů za minutu.
- Grafy, další reporty, reporty pro běžné uživatele, XLSX, PDF a plánované reporty zatím nejsou.

## Řešení problémů

| Příznak | Příčina a řešení |
|---|---|
| Přílohy zůstávají „Ve frontě“, sken nezačne, webhooky se nedoručují | neběží fronta nebo plánovač — [Fronta a plánovač](#fronta-a-plánovač), Stav systému (tep) |
| Přílohy zůstávají „Ve frontě“, tep fronty je zelený | neběží žádný worker příloh (od 0.28 mají přílohy vlastní frontu): po aktualizaci běží starý dohled služeb (Stav systému „Dohled služeb běží se starší verzí…“), jednotka systemd nebo program supervisoru bez `--queue=extraction`, nebo ručně spuštěný `queue:work` bez `--queue` (čte jen lehké úlohy). Po 10 minutách Stav systému varuje „Fronta příloh stojí“; sekce Fronty ukáže čekající přílohy — [Aktualizace na 0.28](#aktualizace-na-028), [Fronta a plánovač](#fronta-a-plánovač) |
| Text příloh visí „Ve frontě“ nebo „Zpracovává se“ déle než hodinu; Indexace ukazuje Uvízlé a nezpracované | úloha zmizela z fronty (ruční `queue:clear`, smazaný řádek tabulky `jobs`), nebo se text nikdy nezařadil — Indexace → Znovu zařadit uvízlé a nezpracované přílohy, v terminálu `php artisan contexico:index-files --stuck`. Když se nezpracovává nic, neběží worker příloh (řádek výše) — [Uvízlé texty a chybějící soubory v Indexaci](#uvízlé-texty-a-chybějící-soubory-v-indexaci) |
| Stažení nebo náhled přílohy hlásí „Soubor přílohy v úložišti chybí. Obraťte se na správce.“ | soubor přílohy v úložišti není, nebo ho proces aplikace nevidí. Nejdřív zkontrolujte, že je disk úložiště připojený a `DOCUMENTS_STORAGE_ROOT` správná, potom vlastníka a práva r+x adresářů úložiště (např. po obnově zálohy jako root), teprve potom obnovte soubor ze zálohy — [Co dělat, když kontrola něco najde](#co-dělat-když-kontrola-něco-najde) |
| Kontrola archivu hlásí „Soubor chybí“ nebo „Úložiště příloh nedostupné“ | stejné pořadí: disk a cesta, vlastník a práva, teprve potom obnova ze zálohy a úplná kontrola. Texty s chybou „soubor v úložišti chybí“ pak zařadí `php artisan contexico:index-files --missing` — [Co dělat, když kontrola něco najde](#co-dělat-když-kontrola-něco-najde) |
| Kontrola archivu hlásí „Osiřelé soubory“ | v úložišti příloh jsou soubory starší než hodina, na které nic neodkazuje (obnova se soubory novějšími než databáze, ruční kopie, testy spuštěné proti instanci) — nejdřív `php artisan contexico:archive-check --limit=0 --list-orphans`, záloha, potom karanténa — [Karanténa osiřelých souborů](#karanténa-osiřelých-souborů) |
| `contexico:doctor` končí kódem 1 a řádek Archiv je „chyba“ | poslední kontrola archivu našla chybu souboru; nálezy s odkazem na doklad ukáže Stav systému → Kontrola archivu — [Co dělat, když kontrola něco najde](#co-dělat-když-kontrola-něco-najde) |
| Indexace: „Zopakovat neúspěšné“ je neaktivní, ačkoli jsou tam neúspěšné přílohy | všechny mají chybu „soubor v úložišti chybí“ a opakování nepomůže; po obnově souborů ze zálohy `php artisan contexico:index-files --missing` |
| Noční kontrola archivu neproběhla | neběží plánovač nebo worker příloh, kontrola je vypnutá v Nastavení, nebo server ve zvolený čas a 3 hodiny po něm neběžel — [Noční kontrola archivu](#noční-kontrola-archivu) |
| Doklad se nenajde podle data, které má v názvu, metadatech nebo v textu přílohy | data dokladu pro hledání jsou zastaralá: server nebo proces spadl právě mezi uložením dokladu a přepočtem jeho dat, nebo je před 0.28 vzácně ztratilo souběžné uložení — `php artisan contexico:index-files --dates` (idempotentní, bez výpadku); data jednoho dokladu přepočítá i každá změna jeho názvu, metadat, shrnutí nebo přílohy — [Hledání](#hledání) |
| Text příloh se nenajde, OCR nefunguje | chybí `poppler-utils` / `tesseract` nebo jazyková data — Administrace → Indexace, [Extrakce textu a OCR](#extrakce-textu-a-ocr) |
| DOCX, XLSX nebo PPTX nejde nahrát: „Soubor je chráněný heslem, nebo je ve starém formátu Office (.doc, .xls, .ppt)…“ | soubor je chráněný heslem, nebo je to starý soubor Office přejmenovaný na novou příponu — uložte ho bez hesla jako .docx, .xlsx nebo .pptx, případně jako PDF. V importu je u položky kód `protected_or_legacy` a soubor je v `_odmitnuto` — [Text dokumentů Office](#text-dokumentů-office) |
| Soubor Office nejde nahrát: „Obsah souboru neodpovídá jeho příponě.“ nebo „Tento typ souboru není povolen.“ | „neodpovídá“: soubor, který se pozná až nahlédnutím do balíku (Word pro Mac, ODS s jiným pořadím položek), a PHP webového serveru chybí `zip` nebo `xmlreader` (Stav systému, `php8.3-zip`, restart PHP-FPM); nebo je to šablona, prezentace `.ppsx` či přejmenovaný ZIP. „není povolen“: přípona `.doc`, `.xls`, `.ppt`, nebo typ chybí v `DOCUMENTS_ALLOWED_TYPES` v `.env` (řádek ze starší verze bez `pptx,odt,ods,odp` — doplňte nebo smažte, [Aktualizace na 0.27](#aktualizace-na-027)) |
| Text dokumentů Office se nečte: „Chyba: chybí nástroj na serveru“, nebo varování o PHP pro text Office v Indexaci | PHP fronty nemá `zip` nebo `xmlreader`, nebo `PHP_CLI_BIN` vede na jiné či neexistující PHP — nainstalujte `php8.3-zip`, opravte `PHP_CLI_BIN`, spusťte `php artisan queue:restart`, pak „Zopakovat neúspěšné“ v Indexaci a pro položky Příchozích ve stavu Nová `php artisan contexico:index-files --skipped` — [Text dokumentů Office](#text-dokumentů-office) |
| Starší přílohy DOCX a XLSX mají „Nepodporovaný typ“ a nenajdou se | jsou nahrané před 0.27 a text se jim sám nedoplní — `php artisan contexico:index-files --skipped` (nejdřív `--limit=3`, po záloze), po jedné tlačítko Znovu zpracovat v detailu — [Aktualizace na 0.27](#aktualizace-na-027) |
| ODT, ODS nebo ODP má „Chyba: soubor je chráněn heslem“ | soubor LibreOffice je zaheslovaný (`password_protected`) a jeho text se nepřečte; chyba se neopakuje — uložte ho bez hesla a nahrajte znovu |
| Dokument Office má „Chyba: soubor je příliš velký nebo složitý na přečtení“ | soubor překročil limity čtečky (10 000 položek, 100 MB rozbaleno, 1 000 000 buněk, 120 s, paměť; `too_large`, neopakuje se) — rozdělte ho nebo nahrajte jako PDF; limity se v `.env` nemění — [Text dokumentů Office](#text-dokumentů-office) |
| Hledání nenajde nové doklady ani jejich přílohy, starší ano | zastaralý fulltextový index MariaDB. Může se stát po havárii databázového serveru: nové záznamy pak dostanou vnitřní čísla fulltextu záznamů smazaných těsně před havárií a index je vynechává. Stav systému od 0.33 varuje „Fulltextový index nenajde některé záznamy“ a jmenuje tabulky ([Stav systému a indexace](#stav-systému-a-indexace)). Po záloze ([Zálohy a obnova](#zálohy-a-obnova)) index přestavte z dat: v databázi Contexica spusťte `OPTIMIZE TABLE` s tabulkami z varování, např. `OPTIMIZE TABLE documents, document_file_texts, counterparties;` (data se nemění, tabulky se na chvíli zamknou). Pak znovu načtěte Stav systému nebo spusťte `php artisan contexico:doctor` |
| Soubory z adresáře příchozích se nepřebírají | `INBOX_ENABLED`, cesta a práva — Administrace → Import, [Adresář příchozích (import)](#adresář-příchozích-import) |
| Přílohy z e-mailové schránky se nepřebírají | schránka je vypnutá nebo má chybu (řádek schránky v Administrace → Import), neběží plánovač (po Stáhnout nyní to stránka řekne), zpráva přišla na server dřív než den přidání schránky − 7 dní, nebo nemá použitelnou přílohu (jen text, logo v podpisu, pozvánka, podpis, vizitka). Rušná schránka se dohání po 50 zprávách za běh — [Import z e-mailu](#import-z-e-mailu) |
| Schránka: „Server odmítl přihlašovací jméno nebo heslo.“ | Gmail chce heslo aplikace (s dvoufázovým ověřením), Seznam při dvoufázovém ověření heslo pro program; přihlašovací jméno je obvykle celá adresa. Heslo s diakritikou některé servery nepřijmou (nápověda pod chybou). Schránka Microsoft 365 se heslem nepřipojuje: zvolte způsob přihlášení Microsoft 365 — [Gmail](#gmail), [Seznam](#seznam), [Microsoft 365 a Exchange Online](#microsoft-365-a-exchange-online) |
| Schránka: „Zabezpečené spojení selhalo…“ (`tls_failed`) | certifikát serveru neplatí pro zadané jméno (u adresy IP pro tuto adresu), je podepsaný sám sebou, nebo server neumí TLS 1.2 a vyšší; ověření nejde vypnout. Dovecot na stejném stroji připojte jako `127.0.0.1` bez šifrování se zaškrtnutou volbou místní sítě — [Vlastní poštovní server](#vlastní-poštovní-server) |
| Schránka: „Sledovaná složka na serveru neexistuje.“ | složku někdo přejmenoval nebo smazal; Upravit, Vyzkoušet připojení a vybrat složku ze seznamu |
| Schránka: „Uložené heslo nejde přečíst (změnil se klíč APP_KEY)…“ | `APP_KEY` se změnil (obnova bez původního `.env`); u schránky Upravit a zadat heslo znovu. Ostatní schránky stahují dál — [Obnova ze zálohy](#obnova-ze-zálohy) |
| Schránka: „Zprávu nešlo přesunout.“ | server odmítl založit složku pro přesun nebo do ní přesunout (chybí právo, server dovolí složky jen pod `INBOX`); zvolte jinou složku ze seznamu nebo akci Označit jako přečtenou. Uložení změněné schránky nebo Stáhnout nyní dá i vzdaným akcím ještě jednu šanci — [Co se stane se zprávou po zpracování](#co-se-stane-se-zprávou-po-zpracování) |
| Schránka: „Server neumí přesouvat, zprávy se jen označují jako přečtené.“ | server nemá příkaz MOVE; Contexico zprávu jen označí jako přečtenou a nic neoznačí ke smazání. Zprávy zůstávají ve sledované složce |
| Schránka: „Adresa serveru je v místní síti nebo na tomto počítači…“ | u schránky zaškrtněte „Server je v místní síti nebo na tomto počítači“; adresy 169.254.x, `fe80::`, 0.x a hromadné adresy nejdou nikdy — [Vlastní poštovní server](#vlastní-poštovní-server) |
| Schránka: „Server je nedostupný…“ nebo „Server neodpověděl včas.“ | jméno serveru, port, výpadek serveru, nebo firewall serveru Contexica blokuje odchozí spojení na port 993 nebo 143; další běh to zkusí znovu za 5 minut |
| Schránka Microsoft 365: „Microsoft 365 je nedostupný (spojení se nepodařilo navázat). Zkuste to později.“ nebo „Microsoft 365 neodpověděl včas. Zkuste to později.“ | firewall serveru Contexica musí pustit odchozí spojení na port 443 k `login.microsoftonline.com` a na port 993 k `outlook.office365.com`, nebo výpadek u Microsoftu; další běh to zkusí znovu za 5 minut — [Soukromí a odchozí komunikace](#soukromí-a-odchozí-komunikace) |
| Schránka Microsoft 365 má stav Je potřeba znovu připojit: „Schránka není připojená k Microsoft 365, nebo přihlášení u Microsoftu přestalo platit. Připojte schránku znovu.“ | přihlášení u Microsoftu přestalo platit (změna hesla přihlášeného účtu, odebraný přístup, dlouhá nečinnost), nebo ho Contexico nedokáže přečíst (změněný `APP_KEY`); Contexico schránku nestahuje, dokud ji správce nepřipojí tlačítkem Připojit znovu — [Stavy Nepřipojeno a Je potřeba znovu připojit](#stavy-nepřipojeno-a-je-potřeba-znovu-připojit) |
| Schránka Microsoft 365: „Microsoft 365 odmítl přístup ke schránce. Přihlášený účet nemusí mít ke schránce přístup, nebo má organizace vypnutý přístup přes IMAP.“, u sdílené schránky „Účet … nemá přístup ke schránce …“ | přihlášený účet nemá k adrese schránky přístup Full Access (přístup se projeví až za desítky minut), adresa schránky je překlep, nebo je u schránky či v organizaci vypnutý IMAP — [Sdílená schránka](#sdílená-schránka) |
| Microsoft ukáže chybovou stránku AADSTS50011 nebo AADSTS700016 a do Contexica se nevrátí | AADSTS50011: adresa přesměrování v registraci nesedí s adresou Contexica — zkopírujte ji z formuláře schránky pod Mobilní a desktopové aplikace; AADSTS700016: nesedí ID aplikace nebo ID adresáře — [Chyby při připojení](#chyby-při-připojení) |
| Po připojení: „Přihlášení u Microsoftu bylo zrušeno.“ | na obrazovce souhlasu někdo klikl na Storno (AADSTS65004); Připojit znovu a souhlas přijmout |
| Po připojení: „Aplikace nemá souhlas správce organizace. Při přihlášení zaškrtněte souhlas jménem organizace, nebo požádejte správce Microsoft 365.“ | registrace nemá udělený souhlas správce pro oprávnění IMAP.AccessAsUser.All (AADSTS65001, 90094) — Udělit souhlas správce v Microsoft Entra — [Registrace aplikace v Microsoft Entra](#registrace-aplikace-v-microsoft-entra) |
| Po připojení: „Adresa přesměrování v registraci aplikace v Microsoft Entra nesouhlasí s adresou Contexica. Zkopírujte ji z formuláře schránky.“ nebo „Microsoft nenašel aplikaci nebo adresář. Zkontrolujte ID aplikace (klienta) a ID adresáře (tenanta).“ | stejné příčiny jako AADSTS50011 a AADSTS700016 výše, když Microsoft přesměruje zpět — [Chyby při připojení](#chyby-při-připojení) |
| Po připojení: „Registrace aplikace v Microsoft Entra má jinou platformu. Přidejte adresu přesměrování pod platformu Mobilní a desktopové aplikace.“ | adresa přesměrování je v registraci pod platformou Web nebo Jednostránková aplikace (AADSTS7000218, 9002327); přesuňte ji pod Mobilní a desktopové aplikace |
| Po připojení: „Přihlášení u Microsoftu se nepodařilo dokončit. Zkuste schránku připojit znovu.“ | jiná chyba Microsoftu, vypršelý nebo už použitý kód z přihlášení; Připojit znovu, a když se chyba opakuje, kód pro podporu AADSTS předejte správci Microsoft 365 |
| Po připojení: „Přihlášení u Microsoftu je zastaralé nebo nepatří k této stránce. Zkuste Připojit znovu.“ | návrat po víc než 10 minutách, v jiném prohlížeči, podruhé, nebo mezitím začalo jiné připojení; Připojit znovu |
| Stránka „Připojení k Microsoft 365“: „Přihlášení do Contexica mezitím vypršelo. Přihlaste se a připojte schránku znovu.“ | relace Contexica během přihlášení u Microsoftu vypršela; Přihlásit se a v Administrace → Import Připojit znovu |
| Formulář schránky Microsoft 365: „Schránku Microsoft 365 nejde připojit: adresa Contexica v APP_URL nezačíná https …“, nebo varování ve Stavu systému „Schránky Microsoft 365 nepůjde připojit…“ | `APP_URL` není `https` (ani `http` na tomto počítači) — nastavte `APP_URL` na adresu https, na které uživatelé Contexico otevírají, `php artisan config:cache` a adresu přesměrování přidejte do registrace — [Adresa Contexica a https](#adresa-contexica-a-https) |
| Formulář schránky Microsoft 365: „Připojení k Microsoft 365 funguje jen z adresy …“ | Contexico je otevřené na jiné adrese, než je `APP_URL` (odkaz Otevřít Contexico na této adrese), nebo za reverzní proxy chybí `TRUSTED_PROXIES` — [Adresa Contexica a https](#adresa-contexica-a-https) |
| Přehled ukazuje kartu „Schránka … nestahuje poštu“ nebo „N schránky nestahují poštu“ | zapnutá schránka má chybu, kterou musí vyřešit správce, nebo déle než hodinu nic nestáhla; důvod je v řádku schránky v Administrace → Import — [Stav schránky a chyby](#stav-schránky-a-chyby) |
| Stav systému varuje „Jsou nastavené zkušební adresy přihlášení Microsoft 365 …“ | v `.env` jsou `MAIL_MS_TEST_*` pro viditelné scénáře; na ostré instanci je odstraňte a spusťte `php artisan config:cache` — [Adresa Contexica a https](#adresa-contexica-a-https) |
| Chybová položka z e-mailu nemá Zopakovat a nejde zahodit | tak to má být: příloha se znovu převezme jen novým posláním nebo přeposláním zprávy. Proti spamu pomůže vyhrazená schránka a filtr spamu u poskytovatele — [Vyhrazená schránka proti spamu](#vyhrazená-schránka-proti-spamu) |
| Seznam ukáže „Filtr trval příliš dlouho. Zužte ho (typ, období) nebo to zkuste později.“ | dotaz s filtrem pole překročil strop 5 s na příkaz (velký typ, široké období); zužte typ nebo období — [Filtry seznamu Dokumenty](#filtry-seznamu-dokumenty) |
| Filtr pole odpoví „Příliš mnoho dotazů s filtry polí“ (HTTP 429) | jeden uživatel poslal za minutu víc než `FILTER_FIELDS_PER_MINUTE` (60) dotazů s filtrem pole; počkat minutu, případně limit zvýšit v `.env` |
| Uložený filtr se otevře, ale seznam se nespustí a nad formulářem je „Tento filtr teď nejde použít“ s přeškrtnutými štítky | část filtru dnes neplatí: smazaná skupina, nová verze typu bez pole nebo volby, typ, který role uživatele nemá (i po změně role), obchodní partner, kterého uživatel nevidí, autor u uživatele, který už není správce. Uživatel štítky odebere křížkem (seznam se pak spustí) a filtr uloží tlačítkem Uložit změny, nebo správce vrátí roli typ či skupinu — [Moje filtry](#moje-filtry) |
| „Uložený filtr už neexistuje.“ | filtr byl smazán (i v jiné kartě nebo na jiném zařízení), nebo odkaz s `filter=` patří jinému uživateli — filtry jsou osobní a cizí filtr se chová jako neexistující; seznam běží s ostatními podmínkami adresy. Uložit změny u takového filtru hlásí „Filtr mezitím zmizel. Uložte ho jako nový.“ — [Moje filtry](#moje-filtry) |
| „Máte už 30 filtrů. Nějaký smažte.“ | uživatel má nejvýš 30 filtrů (pevně v kódu, v `.env` se nemění); nepotřebný filtr otevře z menu Moje filtry a smaže tlačítkem Smazat — [Moje filtry](#moje-filtry) |
| Hromadná změna stojí na „Čeká na zpracování“, nebo pruh průběhu varuje „Fronta úloh zřejmě neběží…“ | neběží worker lehkých úloh (`--queue=default`), nebo je déle než 3 minuty zaneprázdněný dlouhou úlohou (přepočet Propojení u typu, pomalý modul): tep fronty ve Stavu systému není čerstvý. Změna počká ve frontě a po spuštění workeru doběhne; nechcete-li čekat, autor nebo správce ji zastaví — [Malé a velké změny, fronta](#malé-a-velké-změny-fronta), [Fronta a plánovač](#fronta-a-plánovač) |
| „Právě probíhá jiná hromadná změna (zpracováno … z …). Zkuste to po jejím dokončení.“ | naráz běží jedna hromadná změna v celé instalaci; počkejte, až doběhne. Správce ji najde v dialogu Hromadné změny i s autorem a může ji zastavit. Změnu, která 15 minut nepokročila, když fronta lehkých úloh je prázdná, ukončí další spuštění samo jako Selhalo. „Právě začíná jiná hromadná změna. Zkuste to za chvíli.“ = dvě spuštění ve stejném okamžiku — [Malé a velké změny, fronta](#malé-a-velké-změny-fronta) |
| „Výběr se mezitím změnil, zkontrolujte náhled znovu.“ | mezi náhledem a Potvrdit doklad do výběru přibyl nebo z něj ubyl (jiný uživatel, posunuté období „Tento měsíc“, změna dokladů, podle kterých filtr zužuje); nic se nezměnilo a dialog ukáže nový náhled — zkontrolujte ho a potvrďte znovu |
| Hromadná změna přeskočí doklady „Jiné pole dokladu není platné, opravte ho v detailu“ | doklad má jinou uloženou hodnotu, kterou by neuložil ani detail (např. měnu, kterou správce vypnul). Zobrazit přeskočené vypíše doklady s odkazem na detail; hodnotu opravte v detailu (nebo měnu znovu zapněte) a pro zbylé doklady spusťte změnu znovu — [Akce hromadné změny](#akce-hromadné-změny) |
| Náhled hromadné změny ukáže „Filtr trval příliš dlouho. Zužte ho (typ, období) nebo to zkuste později.“ | „Vybrat všech N“ s filtrem pole: dotaz výběru překročil strop 5 s na příkaz; zužte typ nebo období, nebo zaškrtejte doklady po stránkách — [Filtry seznamu Dokumenty](#filtry-seznamu-dokumenty) |
| „Vybrat všech N podle filtru“ se nenabízí | není zaškrtnutá celá stránka, seznam má hledaný text, nemá žádnou podmínku filtru, formulář filtru je změněný a neodeslaný (Filtrovat), nebo je N nad limitem z Nastavení — lišta výběru řekne důvod — [Výběr dokladů a limit](#výběr-dokladů-a-limit) |
| Tlačítko Změnit hodnotu pole je neaktivní („Zvolte v Dalších filtrech jeden typ“) | seznam není zúžený na jeden typ: zvolte v Dalších filtrech typ (nebo otevřete skupinu v menu s jediným typem) a Filtrovat |
| U hromadné změny chybí Vrátit tuto změnu | vrátit smí jen autor změny nebo správce; vrácení samo vrátit nejde; změna nezměnila žádný doklad; změna ještě běží; nebo už je vrácená, případně se její vrácení zpracovává nebo uvízlo — i dokončené vrácení, které nic nevrátilo, změnu „spotřebuje“ — [Vrácení hromadné změny](#vrácení-hromadné-změny) |
| Tlačítko Asistent filtrů v seznamu chybí | přepínač Asistent filtrů u AI modulu je vypnutý, modul není aktivní, `MODULES_ENABLED` je vypnuté nebo Contexico ještě nemá nový manifest modulu (Obnovit seznam) — [Asistent filtrů](#asistent-filtrů) |
| Asistent filtrů neodpoví nebo hlásí limit | neběží `serve` AI modulu, model nestihl odpovědět do 15 s, nebo je vyčerpaný limit modulu (Nastavení modulu, Spotřeba); „Příliš mnoho dotazů na asistenta“ = minutový limit jádra 10 dotazů na uživatele (`FILTER_ASSISTANT_PER_MINUTE`) |
| Asistent filtrů odpovídá pomalu, když se ptá víc lidí najednou | `bin/ai-suggest serve` běží v jednom procesu a dotazy vyřizuje jeden po druhém (dva dotazy po 5 s skončí za 5 a 10 s); webhooky Příchozích mezitím čekají a Contexico je případně doručí znovu. Pro víc uživatelů provozujte modul za nginx a PHP-FPM — [Asistent filtrů](#asistent-filtrů) |
| V detailu dokladu chybí Shrnout pomocí AI i panel Otázky k dokladu | přepínač AI u dokladu u AI modulu je vypnutý, modul není aktivní, `MODULES_ENABLED` je vypnuté, Contexico ještě nemá nový manifest modulu (Obnovit seznam), nebo je oddělení či typ dokladu mezi vyloučenými (Nenavrhovat pro oddělení / typy dokumentů) — [AI u dokladu](#ai-u-dokladu) |
| Otázky k dokladu jsou, ale Shrnout pomocí AI chybí | shrnout a souhrn uložit smí jen autor dokladu nebo správce; ostatní, kdo doklad vidí, se smějí jen ptát |
| Shrnout pomocí AI je nedostupné: „Text příloh ještě není připravený.“ / „Přílohy nemají čitelný text.“ | text příloh se teprve zpracovává (tlačítko se odemkne samo), nebo žádná aktivní příloha čitelný text nemá (sken bez OCR, nepodporovaný typ — [Extrakce textu a OCR](#extrakce-textu-a-ocr)); otázky jdou dál nad údaji dokladu |
| Panel AI po kliknutí zmizel | modul dotaz odmítl jako vyloučený: oddělení nebo typ dokladu je v `AI_EXCLUDE_DEPARTMENTS` / `AI_EXCLUDE_TYPES` v `.env` modulu, které Contexico nevidí — [AI u dokladu](#ai-u-dokladu) |
| „AI u dokladu není zapnutá.“ | `.env` modulu má `AI_DOCUMENT_ASSISTANT=0` (zamčené, Contexico tlačítka ukáže), nebo správce přepínač mezitím vypnul či modul deaktivoval |
| „Příliš mnoho dotazů na AI za minutu. Zkuste to za chvíli.“ (HTTP 429) | jeden uživatel poslal za minutu víc než `DOCUMENT_ASSISTANT_PER_MINUTE` (10) souhrnů a otázek dohromady; počkat minutu, případně limit zvýšit v `.env` Contexica |
| „Limit AI modulu je vyčerpaný. Zkuste to později.“ u dokladu | vyčerpaný hodinový nebo denní limit modulu, společný s Příchozími (u Anthropicu výchozí 30 požadavků za hodinu); `bin/ai-suggest status`, Spotřeba; zvyšte Nejvýše požadavků za hodinu v Nastavení modulu, nebo počkejte — [Náklady a limity](#náklady-a-limity) |
| „AI modul neodpověděl včas…“ nebo „AI modul byl zaneprázdněný a na dotaz se nedostal včas…“ | model nestihl odpovědět do 60 s (termín minus 5 s, nejvýš `AI_TIMEOUT`), nebo dotaz čekal ve frontě jediného procesu `serve` za dotazy jiných uživatelů, až termín uplynul; rychlejší nebo menší model, menší Nejvýše znaků textu pro model, pro víc uživatelů modul za nginx a PHP-FPM — [AI u dokladu](#ai-u-dokladu) |
| „AI modul běží mimo vaši síť na nešifrované adrese http://…“ | modul je na veřejné adrese a jeho `webhook_url` je `http://`; text dokladu jde ven jen přes `https://` — zpřístupněte modul přes HTTPS, nebo ho provozujte na tomto serveru či v místní síti |
| AI nevyplnila hodnoty, které dřív vyplňovala | neběží služby AI modulu (`serve`, `worker`) — typicky po restartu serveru, když nejsou spuštěné jako služby; `bin/ai-suggest status`; vynechané hodnoty s důvodem ukazují Příchozí u návrhu |
| Nová položka v Příchozích nemá návrh AI a v logu modulu (`ai-suggest.log`) má výsledek `unclassified`, `excluded_by_core` nebo `unclassified_by_core` | v nastavení AI modulu je vyplněné Nenavrhovat pro oddělení nebo Nenavrhovat pro typy dokumentů a pravidla zatřídění položku nezatřídila, nepřidělila jí oddělení nebo ji zařadila do vyloučeného oddělení či typu; od 0.34.0 Contexico text takové položky modulu nevydá. V `bin/ai-suggest status` je úloha přeskočená (`skipped`), ne selhaná. Chcete-li návrh AI, nastavte pravidlo zatřídění, které položky zařadí do povoleného oddělení (pomůže dalším položkám; přeskočenou položku modul sám znovu nezpracuje), nebo u lokálního modelu vyloučení nenastavujte — [Soukromí AI modulu](#soukromí-ai-modulu), [Aktualizace na 0.34](#aktualizace-na-034) |
| Příchozí navrhují u pole špatnou hodnotu s odznakem „navrženo pravidlem“ a AI modul ji neopraví | hodnotu našlo pravidlo pro pole typu, které má před AI modulem přednost pole po poli; najděte ho tlačítkem Vyzkoušet a opravte — [Špatná hodnota z pravidla pole](#špatná-hodnota-z-pravidla-pole) |
| Částka chybí a u návrhu je „Vynechané hodnoty: … – hodnota neodpovídá typu pole“ | model k částce připsal doplněk, který modul nepřijme („měsíčně“, „za kus“, druhé číslo nebo druhou měnu). Dovětek o dani („bez DPH“, „vč. DPH“, „excl. VAT“) modul od 0.33 přijme; vynechá-li takovou částku dál, běží worker modulu se starým kódem — restartujte ho ([Aktualizace na 0.33](#aktualizace-na-033), [Jak se chrání před chybami modelu](#jak-se-chrání-před-chybami-modelu)) |
| Karta konektoru ukazuje „Nelze ověřit“ | služba modulu neběží nebo je nedostupná ([Nastavení modulu a konektory](#nastavení-modulu-a-konektory)) |
| Detail neukazuje řádek Obchodní partner ani odznaky obchodního partnera | není vyplněná Naše firma ([Nastavení aplikace](#nastavení-aplikace)), nebo doklad ještě nemá spočtené IČO a DIČ — `php artisan contexico:link-documents` ([Aktualizace na 0.19](#aktualizace-na-019)) |
| V Propojení typu chybí tlačítko Navrhnout pomocí AI | `MODULES_ENABLED` vypnuté, modul není aktivní, má vypnutý přepínač Návrh slov pro typ, nebo je starší verze bez této funkce (nový `manifest.json` Contexico přečte do 5 minut nebo po „Obnovit seznam“) |
| Během Navrhnout pomocí AI nebo dotazu AI u dokladu ostatní stránky čekají | Contexico běží vývojovým serverem v jednom procesu — ručně `PHP_CLI_SERVER_WORKERS=2 php artisan serve --no-reload` ([Propojení dokladů](#propojení-dokladů)); vestavěná služba „Vývojový webový server“ ve [Službách při startu](#služby-při-startu) to od 0.19.0 dělá sama — po aktualizaci restartujte dohled služeb (restart počítače, nebo `kill -TERM` procesu `contexico:services` a znovu `php artisan contexico:services`) |
| U Propojit se nenabídne Zapamatovat jméno obchodního partnera | nabídka je jen pro toho, kdo vazbu právě přidal, při vyplněné Naší firmě, když otevřený doklad má IČO a DIČ spočtené (typ se účastní propojení) a obchodního partnera neuvádí a propojený doklad uvádí IČO/DIČ právě jedné firmy ([Nastavení aplikace](#nastavení-aplikace)) |
| V menu chybí Obchodní partneři | správce položku vidí vždy, ostatní jen při vyplněné Naší firmě a aspoň jednom typu se zapnutým přepínačem Obchodní partneři — [Naše firma a přepínač u typu](#naše-firma-a-přepínač-u-typu) |
| Detail dokladu nemá panel Obchodní partner, nebo panel ukazuje „Obchodní partner se ještě nepočítal.“ | panel chybí bez Naší firmy a u typu s vypnutým přepínačem Obchodní partneři; „ještě se nepočítal“ znamená, že doklad čeká na přepočet — `php artisan contexico:link-documents` nebo Přepočítat existující doklady u typu ([Aktualizace na 0.22](#aktualizace-na-022)) |
| Obchodní partner nemá jméno („IČO … bez jména“) | doklady nemají textové pole se jménem, které patří k poli IČO nebo DIČ (jméno je jen v příloze) — pojmenuje ho kdokoli, kdo ho vidí, na jeho stránce tlačítkem Pojmenovat ([Jméno a návrh jména](#jméno-a-návrh-jména)) |
| Doklad má špatného obchodního partnera | doklad uvádí cizí číslo (např. IČO odběratele v poli dodavatele nebo číslo za „Customer Reg No“) — autor dokladu nebo správce vybere v detailu dokladu správného obchodního partnera tlačítkem Změnit ([Ruční výběr v detailu dokladu](#ruční-výběr-v-detailu-dokladu)); je-li obchodním partnerem vaše vlastní firma, doplňte její IČO nebo DIČ do Naší firmy |
| Stejná firma je mezi obchodními partnery dvakrát | zahraniční číslo firmy a VAT automatika nespojí — správce je sloučí ([Sloučení a čísla firem](#sloučení-a-čísla-firem)) |
| Uživatel nevidí doklad nebo skupinu v menu | role nepovoluje typ, typ není ve skupině, nebo uživatel není autor ani schvalovatel — [Kdo co vidí](#kdo-co-vidí) |
| Uživatel nemá v menu Příchozí | jeho role nemá „Zpracovává příchozí“ — [Příchozí a role](#příchozí-a-role) |
| Doklad nejde odeslat ke schválení | oddělení nemá workflow nebo po pravidle čtyř očí nezbude schvalovatel — [Oddělení a workflow schvalování](#oddělení-a-workflow-schvalování) |
| Po obnově zálohy nefungují moduly nebo e-mailové schránky | chybí původní `APP_KEY` — [Obnova ze zálohy](#obnova-ze-zálohy) |
| Přihlašovací stránka nebo rozhraní uživatele je v jiném jazyce, než čeká | jazyk se bere z vlastní volby účtu, pak z cookie prohlížeče, pak z výchozího jazyka instance; na sdíleném počítači cookie zapsal poslední přihlášený uživatel s vlastní volbou — uživatel si jazyk zvolí v horní liště (uloží se k účtu), přihlašovací stránku přepne odkaz pod formulářem ([Jazyk](#jazyk)) |
| Modul má v angličtině český název nebo popisky | kopie `manifest.json` v `MODULES_PATH` je starší než 0.21 (u voleb AI modulu starší než 0.34.4), nebo modul anglické texty nemá — [Texty modulů v angličtině](#texty-modulů-v-angličtině) |
| CSV reportů má jiné oddělovače, než Excel čeká | oddělovače se řídí výchozím jazykem instance — Administrace → Nastavení → Výchozí jazyk ([Export CSV](#export-csv)) |
| V menu chybí Reporty | nejste správce, `MODULES_ENABLED` je vypnuté, modul reportů není aktivní nebo má vypnutý přepínač Reporty — [Zapnutí reportů](#zapnutí-reportů) |
| „Modul reportů neodpovídá…“ | neběží služba serve modulu ([Služby modulu reportů](#služby-modulu-reportů)), port v `webhook_url` manifestu nesedí, nebo chybí `MODULES_ALLOW_PRIVATE_NETWORK=true` (pak „Adresa modulu je v privátní síti…“) |
| „Modul odmítl podpis…“ u reportů | v `modules/reports/.env` je staré tajemství webhooku — po **Obnovit token** vložte nový blok |
| „Report není nastavený…“ | v nastavení modulu chybí typ faktury nebo pole splatnosti, typ už není aktivní, pole není datum, nebo je chybný název časového pásma — **Ověřit nastavení** řekne, co chybí |
| „Výpočet pořád běží.“ | neběží služba worker modulu reportů (Ověřit nastavení: „Služba worker neběží…“) |
| „Modul reportů se nespojil s Contexicem…“ | chybná `CONTEXICO_URL` nebo neplatný token po Obnovit token — nový blok do `.env` modulu a **restart služby worker** |
| „Výpočet reportu selhal…“ | příčina je v logu služby worker (`storage/logs/service-reports_worker.log`), např. souhrnný dotaz delší než 5 s — zkraťte období, pak Obnovit |

Podrobné chyby jsou v `storage/logs` (bez obsahu souborů a hesel); celkový stav ukáže `php artisan contexico:doctor`.
