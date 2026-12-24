# Contexico

[English](README.md) · Česky

Lehký open source **systém pro správu dokumentů (DMS)** pro malé a střední organizace: doklady s metadaty
a přílohami, schvalování, fulltextové hledání včetně OCR, import z adresáře a z e-mailu s návrhy zatřídění a audit.
Běží na vlastním serveru (PHP 8.3, Laravel, MariaDB) a **nepotřebuje žádnou cloudovou službu**.

> **Stav projektu:** před verzí 1.0 — funkční, ale rozhraní a chování se ještě mohou měnit. Změny popisuje
> [`CHANGELOG.cs.md`](CHANGELOG.cs.md).

## Soukromí

**Contexico nic neodesílá ven, pokud sami nezapnete modul a webhook nebo nepřidáte e-mailovou schránku.** Rozhraní nenačítá nic z cizích serverů (žádné CDN, písma, analytika — ověřují testy) a jádro neposílá žádnou telemetrii; jediné odchozí požadavky jsou podepsané webhooky a dotazy modulům, které správce aktivuje, a spojení k poštovním serverům schránek, které správce přidá (u schránky Microsoft 365 přihlášení a obnova tokenu u `login.microsoftonline.com` a pošta z `outlook.office365.com`). Otázku asistenta filtrů ani text dokladu pro AI u dokladu nedostane AI modul, dokud tyto funkce správce nezapne v nastavení modulu.

## Hlavní funkce

- **Doklady** podle typů dokumentů s vlastními poli (text, číslo, datum, částka s měnou, výběr, oddělení,
  uživatel) a verzováním definic; přílohy PDF, dokumenty Word, Excel a PowerPoint (DOCX, XLSX, PPTX), dokumenty
  LibreOffice (ODT, ODS, ODP), obrázky a text. Soubory Office chráněné heslem a staré formáty Office (.doc, .xls,
  .ppt) se nepřijímají — uložte je bez hesla jako .docx, .xlsx nebo .pptx, případně jako PDF. Zaheslovaný soubor
  LibreOffice (ODT, ODS, ODP) se nahraje, ale jeho text se nepřečte. Přílohy stačí přetáhnout z plochy nebo z pošty
  do vyznačeného pole v detailu dokladu i ve formuláři nového dokladu, nebo vložit klávesami Ctrl+V; nejdřív se
  načtou do seznamu, kde jde každou křížkem odebrat, a nahrají se po jedné s průběhem až po „Nahrát“ nebo „Uložit“.
- **Schvalování** podle workflow oddělení ve více úrovních, pravidlo čtyř očí, přehled „Ke schválení“.
- **Hledání** v názvech, metadatech, **shrnutí** i textu příloh (extrakce z PDF, OCR skenů v češtině a angličtině,
  od verze 0.27 i text dokumentů Office a LibreOffice — DOCX, XLSX, PPTX, ODT, ODS, ODP, čtený přímo na serveru bez
  převodu) polem v hlavičce přímo v seznamu Dokumenty — i ve skupině nebo typu otevřeném z menu a se všemi filtry
  seznamu; výsledky podle shody nebo od nejnovějších, u každého „Nalezeno v“ s úryvkem. Stejný text čtou i pravidla
  zatřídění v Příchozích, čtení IČO a DIČ, Propojení dokladů a AI modul. Velké dávky skenů nezdrží ostatní práci
  (sken Příchozích, návrhy, Propojení): přílohy se zpracovávají zvlášť a správce v Nastavení zvolí, kolik příloh se
  zpracovává současně ([`docs/administrace.md`](docs/administrace.md#fronta-a-plánovač)).
- **Shrnutí dokladu** — nepovinné pole „o čem doklad je“; navrhne ho AI modul, potvrdí nebo napíše člověk.
- **Propojení dokladů** — faktury, objednávky a smlouvy se samy propojí podle čísel, na která odkazují (bez AI,
  nejednoznačné se nehádá); souvislosti uvidíte v detailu, ve sloupci seznamu a najdete je i větou v hledání
  („smlouva k faktuře FV-2026-0042“). Hledání rozumí i typu dokumentu („hledám smlouvy na kancelářské židle“ ukáže
  jen smlouvy) a u propojených dokladů Contexico pevným pravidlem porovná obchodního partnera (IČO, DIČ; po vyplnění
  Naší firmy) a měnu — automatickou vazbu s jiným obchodním partnerem označí k ověření.
- **Filtry seznamu dokladů** — tlačítko **Další filtry**: datum založení (tento měsíc, minulý měsíc, toto čtvrtletí,
  letos nebo vlastní rozsah), obchodní partner i „Bez obchodního partnera“ a hodnoty polí typu (splatnost, částka
  v měně, dodavatel obsahuje slova nebo je přesně, volba výběru). Filtry jsou štítky nad seznamem a v adrese, takže je
  jde uložit do záložek; tlačítko Zpět z detailu dokladu se k nim vrátí.
- **Moje filtry** — nastavený seznam Dokumenty (filtry, hledaný text s Hledat doslovně a Hledat jen, řazení výsledků
  hledání) uložíte tlačítkem **Uložit tento filtr** pod vlastním názvem a otevřete ho jedním kliknutím z menu pod
  Dokumenty, blok **Moje filtry**, i na jiném počítači. Filtr je osobní: vidí ho jen ten, kdo ho uložil, a ukáže jen
  doklady, které smí vidět právě teď. Období jako „Tento měsíc“ se při každém otevření dopočítá; „Související s …“
  a souvislost s dokladem z hledání se neukládají. Otevřený filtr ukáže „neuložené změny“ a nabídne **Uložit změny**,
  **Uložit jako nový**, **Přejmenovat** a **Smazat**; pořadí v menu změníte v dialogu **Spravovat filtry**. Když část
  filtru přestane platit (smazaná skupina, typ, který vaše role už nemá, pole, které nová verze typu nemá), ukáže se
  jako přeškrtnutý štítek s vysvětlením a seznam se spustí, až ho odeberete. Nejvýš 30 filtrů na uživatele
  ([`docs/administrace.md`](docs/administrace.md#moje-filtry)).
- **Hromadné změny** — v seznamu Dokumenty zaškrtnete doklady (i přes víc stránek), nebo vezmete všechny podle filtru,
  a jedním krokem jim změníte oddělení, hodnotu jednoho pole nebo obchodního partnera. Platí stejná pravidla jako
  v detailu dokladu: změní se jen doklady, které smíte upravit. Náhled před potvrzením ukáže, kolik dokladů se změní
  a které se přeskočí a proč; velká změna běží po částech na pozadí a jde zastavit. V historii dokladu je změna se
  štítkem „Hromadná změna“ a celou změnu jde jednou vrátit — vrátí se jen doklady, které od ní nikdo jinak nezměnil.
  Najednou nejvýš 500 dokladů, limit nastavuje správce
  ([`docs/administrace.md`](docs/administrace.md#hromadné-změny)).
- **Obchodní partneři** — dodavatele a odběratele Contexico eviduje samo podle IČO, DIČ a VAT na dokladech (i podle
  zahraničních EIN, ABN nebo Company Number) a u každého ukáže jeho doklady, které smíte vidět; jméno navržené
  z dokladu potvrdí člověk a doklad bez IČO dostane obchodního partnera ručním výběrem.
- **Příchozí:** import souborů ze sledovaného adresáře a z e-mailu, **pravidla zatřídění** a **pravidla pro hodnoty
  polí** (bez AI) — člověk návrh vždy potvrdí; zatříděný doklad lze jedním tlačítkem rovnou **odeslat ke schválení**.
  U každé navržené hodnoty je vidět, odkud je: odznak „navrženo pravidlem“ (pravidlo pro pole, má přednost) nebo
  „navrženo modulem“ (např. AI modul), popisek ukáže úryvek textu, ve kterém se hodnota našla
  ([`docs/administrace.md`](docs/administrace.md#příchozí-položky)).
- **Import z e-mailu** — správce v Administraci přidá schránku (heslo nebo heslo aplikace, např. Gmail, Seznam nebo
  vlastní server) a přílohy nových zpráv se samy objeví v Příchozích i s odesílatelem a předmětem. Pravidla zatřídění
  podle nich navrhnou typ („Odesílatel obsahuje @acme.example“). Schránku **Microsoft 365** (i sdílenou) správce
  připojí bez PowerShellu: jednou zaregistruje aplikaci v Microsoft Entra, ve formuláři vyplní ID aplikace (klienta)
  a ID adresáře (tenanta), klikne **Uložit a připojit** a přihlásí se u Microsoftu; prohlížeč se sám vrátí do Contexica
  a po úspěšné zkoušce spojení se schránka zapne. Když přihlášení přestane platit, schránka ukáže „Je potřeba znovu
  připojit“ ([`docs/administrace.md`](docs/administrace.md#microsoft-365-a-exchange-online)).
  Ve schránce se nic nemaže: zpráva se po převzetí přesune do složky, nebo označí jako přečtená. Contexico nic
  neodesílá a heslo i přihlášení ukládá šifrovaně. Když některá zapnutá schránka nestahuje poštu, správce to uvidí
  na Přehledu ([`docs/administrace.md`](docs/administrace.md#import-z-e-mailu)).
- **Uživatelé a role** — role určuje, které typy dokumentů člověk vidí a zakládá, a pod Dokumenty se mu podle ní
  ukážou **skupiny v menu** (Faktury, Smlouvy…); změna a pravidla hesla, **audit** všech změn s historií dokladu.
- **Moduly** jako samostatné služby přes externí API a podepsané webhooky ([`docs/modules.cs.md`](docs/modules.cs.md)).
- **Reporty pro správce** — neschválené faktury po splatnosti, založené doklady a kdo kolik schválil, s dlaždicemi,
  tabulkou a exportem CSV pro Excel; počítá je volitelný modul reportů ([`docs/administrace.md`](docs/administrace.md#reporty)).
- **Přehledné rozhraní ve stylu Material Design:** tři vzhledy (Tyrkys, Světlý, Tmavý) volí správce, ikony,
  barevné štítky typů a stavů, seznam dokladů jako tabulka nebo karty s **miniaturou první strany** a Přehled
  se skutečnými počty a poslední aktivitou.
- **Čeština a angličtina:** jazyk rozhraní si každý uživatel zvolí v horní liště nebo na přihlašovací stránce;
  kdo si nevybral, vidí výchozí jazyk, který určí správce v Administraci → Nastavení.
- **Administrace → Stav systému** a příkaz `contexico:doctor` pro diagnostiku instalace.
- **Kontrola archivu** — každou noc ověří, že soubory příloh v úložišti jsou a sedí, a správce výsledek uvidí ve
  Stavu systému ([`docs/administrace.md`](docs/administrace.md#kontrola-archivu)). Když soubor přílohy chybí,
  stažení i náhled ukážou „Soubor přílohy v úložišti chybí. Obraťte se na správce.“

### AI modul — volitelný

Volitelný modul navrhuje typ, oddělení, hodnoty polí, shrnutí a čísla souvisejících dokladů příchozích dokumentů pomocí jazykového modelu, lokálního (data zůstanou ve vaší síti) nebo cloudového (jen po výslovném povolení). Když ho správce zapne, umí i **asistent filtrů**: popíšete, co hledáte („faktury od Netkraje po splatnosti za letošek“), a model navrhne filtry seznamu, které zkontrolujete a teprve potom použijete; modelu jde jen otázka a seznam typů, polí, oddělení a stavů, nikdy obsah dokladů. Po zapnutí správcem (ve výchozím stavu vypnuto) umí i **AI u dokladu**: v detailu otevřeného dokladu navrhne souhrn, který autor nebo správce uloží, nebo zahodí, a odpovídá na otázky k dokladu („Jaká je výpovědní lhůta?“) s citacemi míst v přílohách, které Contexico ověří a kliknutím otevře v náhledu; pracuje vždy jen s tímto jedním dokladem a rozhovor zmizí po obnovení stránky. Bez modulu funguje Contexico beze změny. Podrobnosti: [`docs/administrace.md`](docs/administrace.md#ai-modul).

## Co Contexico není

Není to účetní systém, spisová služba ani nástroj na spolupráci nad dokumenty. Nemá notifikace, zastupování,
mazání a retenci dokladů, oprávnění podle oddělení, MFA ani LDAP. Uživatelé se zakládají v Administraci.

## Rychlý start

**Docker** ([podrobně](docs/administrace.md#instalace-v-dockeru)), Contexico pak běží na `http://localhost:8080`:

```bash
git clone https://github.com/superwebycz/contexico contexico && cd contexico
echo APP_LOCALE=cs > contexico.env
docker compose up -d
docker compose exec app php artisan contexico:install
```

**Debian nebo Ubuntu** instalačním skriptem ([podrobně](docs/administrace.md#instalační-skript-pro-debian-a-ubuntu)):

```bash
sudo apt install git
sudo git clone https://github.com/superwebycz/contexico /var/www/contexico
sudo bash /var/www/contexico/scripts/install.sh --url=http://dms.example.org --locale=cs
```

**Ručně** na stroji s PHP 8.3, Composerem a MariaDB (podrobně v [`docs/administrace.md`](docs/administrace.md#instalace)):

```bash
git clone https://github.com/superwebycz/contexico contexico && cd contexico
composer install --no-dev
cp .env.example .env              # nastavte APP_URL, APP_LOCALE=cs a připojení k databázi
php artisan contexico:install     # klíč aplikace, migrace, první správce
php artisan serve                 # pro vyzkoušení; fronta a plánovač viz docs/administrace.md
```

Příkazy výše instalují česky. Bez `--locale=cs` u skriptu a bez `APP_LOCALE=cs` v `contexico.env` (Docker, před
prvním `docker compose up -d`) nebo v `.env` (ručně) je nová instalace anglicky.

Ukázková data na čisté instalaci: `php artisan contexico:demo-seed` (ve výchozím jazyce instance; jiný jazyk
zvolí `--locale=cs` nebo `--locale=en`; ukázkové soubory v [`examples/demo-files`](examples/demo-files/README.cs.md)).

## Dokumentace

| Dokument | Obsah |
|---|---|
| [`docs/administrace.md`](docs/administrace.md) | **příručka správce:** instalace, provoz serveru, zálohy a obnova, aktualizace, import z e-mailu, hromadné změny, práce v Administraci (uživatelé, role a skupiny v menu, workflow, typy, pravidla, příchozí, audit), moduly, AI modul, řešení problémů |
| [`docs/modules.cs.md`](docs/modules.cs.md) | pro autory modulů: popis modulu, externí API v1, webhooky a jejich bezpečnost |
| [`docs/vydani.md`](docs/vydani.md) | jak vydat verzi |
| [`docs/licenses.cs.md`](docs/licenses.cs.md) | licence závislostí (podklad) |
| [`CONTRIBUTING.cs.md`](CONTRIBUTING.cs.md) | vývojové prostředí, kontroly, konvence, přehled API |
| [`SECURITY.cs.md`](SECURITY.cs.md) | hlášení bezpečnostních chyb |

Dokumentace je česky i anglicky.

## Licence

Copyright (C) 2026 Miroslav Novotný

Contexico je svobodný software pod licencí **GNU Affero General Public License, verze 3 nebo novější**
(`AGPL-3.0-or-later`), plné znění je v [`LICENSE`](LICENSE). Kdo upravenou verzi Contexica šíří nebo ji
zpřístupňuje jiným jako službu přes síť, musí jim nabídnout i zdrojový kód svých úprav pod stejnou licencí.
Moduly komunikující s jádrem jen přes externí API a webhooky ([`docs/modules.cs.md`](docs/modules.cs.md)) jsou samostatné
programy. Licence použitých knihoven jsou v [`THIRD-PARTY-LICENSES.md`](THIRD-PARTY-LICENSES.md).
