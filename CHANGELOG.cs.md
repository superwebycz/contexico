# Changelog

[English](CHANGELOG.md) · Česky

## [0.34.6] - 2026-12-25

### Přidáno
- **Hotové obrazy pro Docker:** `docker compose up -d` stáhne Contexico z GitHubu (amd64 a arm64), místo aby ho
  sestavoval na vašem počítači.
- **První nastavení v prohlížeči:** nová instalace otevře stránku, kde zvolíte jazyk a založíte správce.
  `contexico:install` v terminálu funguje dál.

### Změněno
- **Libovolná adresa:** přihlásit se jde na každé adrese, která vede na server, například z jiného počítače v síti, bez
  předchozího nastavení `APP_URL`. Adresy omezí `SANCTUM_STATEFUL_DOMAINS`.
- **Kontrola instalace v obou jazycích:** `composer install-check` nainstaluje Contexico anglicky s jazykem
  z `.env.example`, česky a s prvním nastavením v prohlížeči a zkontroluje jazyk stránek, systémové role a ukázková
  data. `bash scripts/install-check.sh --locale=en` (nebo `--locale=cs`, `--browser`) spustí jen jednu z nich.

### Opraveno
- **Ukázková data bez správce:** `contexico:demo-seed` se zastaví a požádá, abyste nejdřív založili správce. Dřív
  ukázkoví uživatelé obsadili místo prvního účtu a instanci neměl kdo spravovat.
- **Instalace v příručce správce:** příkaz s balíčky funguje na Ubuntu 24.04 i Debianu 13 a nainstaluje i git,
  Composer, unzip, nginx a ImageMagick; adresář pro kód se zakládá se `sudo`; ruční postup obsahuje webový server
  a oprávnění; s ukázkovou konfigurací se nginx spustí i bez certifikátu a HTTPS doplní certbot. Příručka také říká, pod
  kterým uživatelem na serveru spouštět příkazy `php artisan`.
- **Předvyplněná měna v anglických instalacích:** nová částka začíná měnou EUR místo CZK ve formuláři dokladu,
  v Příchozích, v hromadných změnách a ve filtru seznamu Dokumenty. Rozhoduje výchozí jazyk instance (čeština CZK,
  angličtina EUR), ne jazyk uživatele; české instalace se nemění.

### Po aktualizaci
- Žádná migrace, nová proměnná v `.env` ani balík. V Dockeru stačí nově `git pull` a `docker compose up -d`, bez
  `--build` ([Aktualizace na 0.34.6](docs/administrace.md#aktualizace-na-0346)).

## [0.34.5] - 2026-12-22

### Změněno
- **Nové instalace jsou anglicky:** `.env.example` má `APP_LOCALE=en`, instalační skript bez `--locale` instaluje
  anglicky (pro češtinu `--locale=cs`) a Docker bere jazyk z `.env.example` (pro češtinu `APP_LOCALE=cs`
  v `contexico.env` před prvním startem). Bez `APP_LOCALE` v `.env` je jazyk angličtina; dřív to byla čeština.
- README popisuje, jak zvolit češtinu; příkazy v českém README instalují česky.

### Po aktualizaci
- Žádná migrace, nová proměnná v `.env` ani balík. Stávající instalace si ponechají jazyk z `APP_LOCALE` ve svém
  `.env`; kdo `APP_LOCALE` v `.env` nemá, doplní pro češtinu `APP_LOCALE=cs` ([Aktualizace na
  0.34.5](docs/administrace.md#aktualizace-na-0345)).

## [0.34.4] - 2026-12-22

### Přidáno
- **Anglické ukázkové soubory:** `examples/demo-files/en` obsahuje anglickou sadu sedmi PDF (faktury, objednávka,
  smlouva, rámcová smlouva a dobropis). Anglická ukázková pravidla je zatřídí a propojí stejně jako českou sadu
  ([`examples/demo-files`](examples/demo-files/README.cs.md)).
- **Volby nastavení modulů v angličtině:** pevné volby výběru v `manifest.json` smějí mít `label_en`, které Contexico
  ukáže v anglickém rozhraní ([`docs/modules.cs.md`](docs/modules.cs.md)). AI modul má anglické volby u pole Používat
  konektor („OpenAI and compatible servers“, „Ollama (local)“).

### Změněno
- **Ukázková data v jazyce instance:** `php artisan contexico:demo-seed` vytvoří ukázková data ve výchozím jazyce
  instance (Administrace → Nastavení → Výchozí jazyk, jinak `APP_LOCALE`). Anglická instance dostane anglická oddělení,
  typy dokumentů, skupiny v menu, role, uživatele, pravidla, doklady a obchodního partnera „Demo Supplies Ltd.“; česká
  instance stejná česká data jako dřív. Volba `--locale=cs` nebo `--locale=en` jazyk zvolí výslovně.
- Příručky už neuvádějí, že ukázková data a volby nastavení modulů zůstávají česky.
- `league/commonmark` 2.11.1 (knihovna pro Markdown, kterou vyžaduje Laravel): bezpečnostní oprava 1 hlášení
  zveřejněného 22. prosince (podvržený Markdown o velikosti asi 32 KB mohl vyčerpat limit paměti). Contexico samo
  Markdown nevykresluje.

### Po aktualizaci
- Žádná migrace, nová proměnná v `.env` ani balík; `composer install` z postupu aktualizace nainstaluje
  `league/commonmark` 2.11.1. Stačí obvyklý postup aktualizace.
- AI modul: nový `manifest.json` Contexico převezme do 5 minut nebo po Obnovit seznam v Administraci → Moduly; kdo má
  vlastní kopii adresáře modulu, zkopíruje do ní nový `manifest.json` ([Aktualizace na
  0.34.4](docs/administrace.md#aktualizace-na-0344)).

## [0.34.3] - 2026-12-21

### Změněno
- Dokumentace je anglicky i česky: README, `CONTRIBUTING`, `SECURITY`, CHANGELOG, příručka správce
  ([`docs/administrace.md`](docs/administrace.md)), průvodce autorem modulu, postup vydání, přehled licencí a README
  AI modulu a ukázek. Každý dokument má nahoře odkaz na druhou jazykovou verzi.
- České verze mají příponu `.cs.md` (např. `docs/modules.cs.md`); jen příručka správce (`docs/administrace.md`) a postup
  vydání (`docs/vydani.md`) si nechávají české názvy.
- Popis externího API ([`docs/api/ext-v1.yaml`](docs/api/ext-v1.yaml)) a `THIRD-PARTY-LICENSES.md` jsou anglicky.
  Samotné API se nemění.
- Anglické hlášky aplikace odkazují na anglickou příručku a její kapitoly.
- Česká příručka cituje několik popisků a hlášek přesně tak, jak je ukazuje aplikace.

### Po aktualizaci
- Bez migrace, bez nové proměnné v `.env` a bez nového balíku. Stačí obvyklý postup aktualizace.

## [0.34.2] - 2026-12-18

### Změněno
- README a `CONTRIBUTING.md` jsou anglicky. Příručka správce, průvodce moduly, postup vydání, přehled licencí, CHANGELOG a `SECURITY.md` zůstávají zatím česky; README to uvádí.
- README a `CONTRIBUTING.md` uvádějí autora a držitele autorských práv (Miroslav Novotný). `CONTRIBUTING.md`: příspěvky kódu se zatím nepřijímají, dokud nebude zveřejněna smlouva s přispěvateli; hlášení chyb a návrhy přes GitHub Issues.
- `composer.json`: balík `superwebycz/contexico` s popisem, autorem, domovskou stránkou a odkazy na hlášení chyb a bezpečnostní politiku; v `composer.lock` se změnil jen `content-hash`.
- `SECURITY.md`: zranitelnosti se hlásí soukromě formulářem GitHubu pro soukromé hlášení zranitelností.
- Brána kvality (QG-5): minimální počet testů je přímo ve `scripts/quality-gate.sh`.
- Testy, ukázka v příručce a komentář ve `CompanyIdentifiers.php` používají IČO bez platné kontrolní číslice; samotest `scripts/release-check.sh` potřebuje platné číslo a má takové, které podle ARES nikomu nepatří.
- Skript snímků obrazovky používá pro ukázkové schránky doménu `firma.example`.
- Interní (vývoj): `scripts/release-check.allow` má čtyři nové úzké výjimky pro falešné poplachy kontroly před zveřejněním (testovací konstanty, rezervované domény, ukázková cesta v příručce).

### Po aktualizaci
- Bez migrace, bez nové proměnné v `.env` a bez nového balíku. Stačí obvyklý postup aktualizace.

## [0.34.1] - 2026-12-17

### Přidáno
- **Instalace v Dockeru:** `Dockerfile` a `docker-compose.yml` se službami web (nginx), app (PHP-FPM), worker lehkých úloh, worker příloh, plánovač a MariaDB 10.11. První spuštění jsou dva příkazy: `docker compose up -d` a `docker compose exec app php artisan contexico:install`. `APP_KEY` a hesla databáze vzniknou při prvním startu ve svazku, do obrazu se nevkládají; obraz neobsahuje `.env`, přílohy, testy ani moduly. Trvalé svazky pro konfiguraci, přílohy, databázi a adresář příchozích. Adresa a port: `CONTEXICO_URL` a `CONTEXICO_PORT`, další nastavení v `contexico.env`.
- **Instalační skript pro Debian a Ubuntu** (`scripts/install.sh`): balíčky, databáze a její uživatel, `.env` pro provoz, závislosti Composeru, `contexico:install`, fronta a plánovač jako služby systemd a web v nginx. Opakované spuštění je bezpečné: doplní jen to, co chybí, nic nepřepíše ani nesmaže a skončí dřív, než by instalace balíčků nějaký balíček odebrala.
- Příručka správce: kapitoly Instalace v Dockeru a Instalační skript pro Debian a Ubuntu; README: rychlý start pro Docker a skript; adresa repozitáře `https://github.com/superwebycz/contexico` v návodech.

### Změněno
- Symfony 7.4.27 (`symfony/http-foundation`, `http-kernel`, `mime`, `routing`, `mailer`, `error-handler` a s nimi další komponenty Symfony 7.4), Guzzle 8.8.1 (`guzzlehttp/guzzle`, s ním `guzzlehttp/psr7` 3.7.0) a `vlucas/phpdotenv` 5.8.1: bezpečnostní opravy, 25 upozornění u Symfony, 1 u Guzzle a 2 u phpdotenv (zveřejněná 16. a 17. 12.). Laravel zůstává 13.46.0.

### Po aktualizaci
- Bez migrace, bez nové proměnné v `.env` a bez nového balíku; `composer install` z postupu aktualizace nainstaluje Symfony 7.4.27, Guzzle 8.8.1 a phpdotenv 5.8.1. Stačí obvyklý postup aktualizace s `queue:restart` (Příručka správce, oddíl Aktualizace na 0.34.1).

## [0.34.0] - 2026-12-14

### Přidáno
- **Externí API, nové kódy chyby 403 (pro autory modulů):** `GET /inbox/{id}/text` a `PUT /inbox/{id}/suggestion` vrátí 403 s kódem `item_excluded` („The item belongs to a department or type this module excludes.“) nebo `item_unclassified` („The rules do not place the item; with exclusions set, its text is not given out.“), když modul v `manifest.json` deklaruje pole `exclude_departments` nebo `exclude_types`, správce je vyplnil a položku podle pravidel zatřídění dostat nesmí. U textu přijde 403 až po 404 a 409 `text_not_ready`; u PUT hned po nalezení položky, před kontrolou těla, i když text ještě není hotový, a nic se neuloží. `GET /inbox/{id}` u takové položky vrací v `rule_suggestion` `fields` prázdné a `references` 0 (obojí se počítá z textu); typ a oddělení zůstávají, jak je určí pravidla (u nezatříděné položky je `rule_suggestion` `null`, u položky bez oddělení `department` `null`). Odpověď 403 nenese text ani názvy oddělení a typů. Jména polí `exclude_departments` a `exclude_types` jsou vyhrazená. Je to výjimka z pravidla, že v1 jen přidává: zpřísnění ochrany dat (podobně 0.29.0 změnil chybové odpovědi u souborů). Modul bez těchto polí (Reporty, ukázkové moduly) dostává text jako dřív; `GET /inbox`, mazání návrhu, webhooky, scopes ani trasy se nemění (`docs/modules.md`, `docs/api/ext-v1.yaml`).
- **AI modul, nové výsledky úlohy v `ai-suggest.log`:** `unclassified` (modul položku přeskočil sám, protože ji pravidla při vyplněném vyloučení nezatřídila nebo jí nepřidělila oddělení), `excluded_by_core` a `unclassified_by_core` (text odmítl Contexico). Všechny tři jsou přeskočené úlohy (`skipped`) bez volání modelu a bez opakování.
- Příručka správce: kapitola Aktualizace na 0.34 (i hlavička CSP) a řádek Řešení problémů „Nová položka v Příchozích nemá návrh AI“; odstavec „Co CSP skutečně dává“ v Nastavení pro produkci přepsaný. `SECURITY.md`: obejití CSP a spuštění výrazu Alpine z dat mezi oblastmi hlášení.

### Změněno
- **Bezpečnostní hlavička bez `'unsafe-eval'`:** obrazovky běží na CSP buildu Alpine.js, takže `Content-Security-Policy` stránek povoluje skripty jen z vlastní adresy nebo s jednorázovým nonce (`script-src 'self' 'nonce-…'`). Kód sestavený z textu (`eval`, `Function()`) se v prohlížeči nespustí. Vzhled ani ovládání obrazovek se nemění. Atributy Alpine v HTML, které by se do stránky dostalo, CSP build dál vyhodnocuje v omezené podobě (bez globálních objektů, zápisu do DOM a `x-html`); hlavní obranou zůstává výpis dat jako text (Příručka správce, Nastavení pro produkci).
- **AI modul: vyloučená oddělení a typy jsou skutečný filtr i v Příchozích.** Pole **Nenavrhovat pro oddělení** a **Nenavrhovat pro typy dokumentů** v Administrace → Moduly → AI modul → Nastavení dřív u Příchozích zastavila jen položku, kterou do vyloučeného oddělení nebo typu zařadila už pravidla zatřídění. Položku, kterou pravidla nezatřídila, modul poslal modelu (u Anthropicu mimo vaši síť) a zahodil až odpověď. Nově Contexico samo modulu nevydá text položky, kterou pravidla zařadí do vyloučeného oddělení nebo k vyloučenému typu, ani položky, kterou nezatřídí; s vyplněným polem Nenavrhovat pro oddělení ani položky, které pravidla nepřidělí oddělení. Text takové položky neopustí server ani u cloudového modelu, i když si modul nové nastavení ještě nenačetl. Položka zůstane bez návrhu AI a zatřídí ji člověk. Příchozí vypadají jako dřív a odmítnutí se nezapisuje do Auditu. Bez vyplněného vyloučení se nic nemění. Nápověda obou polí to říká.
  - **Méně návrhů AI:** s vyplněným polem Nenavrhovat pro oddělení dostane AI jen položky, které pravidla zatřídění zařadí do povoleného oddělení, s vyplněným polem Nenavrhovat pro typy dokumentů jen položky zařazené k povolenému typu. Kdo chce návrhy i pro ostatní položky, nastaví pravidla zatřídění s povoleným oddělením, nebo u lokálního modelu vyloučení nenastaví.
  - **Jen Příchozí a AI u dokladu:** na čtení dokladů, hledání, příloh a statistik jinými moduly se vyloučení nevztahuje, ani na doklad vzniklý z vyloučené položky; AI modul tato oprávnění nemá. Oddělení s čárkou v názvu vyloučit nejde (seznam se dělí podle čárky), je třeba ho přejmenovat.
  - **AI modul** nezatříděnou položku při vyplněném vyloučení přeskočí sám, dřív než čeká na limit a načte text, i s hodnotami jen v `.env` modulu (`AI_EXCLUDE_DEPARTMENTS`, `AI_EXCLUDE_TYPES`), které Contexico nevidí. Odmítnutí Contexicem vede jako přeskočenou úlohu, ne jako chybu; jiné 403 zůstávají chybou. Odpověď modelu s vyloučeným typem nebo oddělením dál zahodí. Nová nápověda polí v `manifest.json`, varování při startu, `.env.example` a README modulu popisují filtr.
- Carbon 3.15.2 (`nesbot/carbon`; bezpečnostní opravy CVE-2026-141398 a CVE-2026-140253: pomalé zpracování dlouhého formátu data a dlouhého zápisu doby).
- Laravel 13.46.0 (`laravel/framework`) a Guzzle 8.7.0 (`guzzlehttp/guzzle`, s ním `guzzlehttp/promises` 3.2.0 a `guzzlehttp/psr7` 3.6.1): bezpečnostní opravy, 6 upozornění u Laravelu a 5 u Guzzle. Contexica se týkají jen za určitého nastavení: dvě opravy Laravelu instalací s vyplněným `TRUSTED_PROXIES`, kde proxy nepřepíše hlavičku `X-Forwarded-Prefix` od klienta.
- `league/commonmark` 2.10.12 (bezpečnostní opravy, 3 upozornění: pomalé zpracování upraveného textu Markdown). Knihovnu vyžaduje Laravel, Contexico ji nepoužívá.
- Alpine.js 3.17.6 v CSP buildu (npm `@alpinejs/csp`, dřív standardní build 3.14.9), soubor `public/js/alpine-csp-3.17.6.min.js`; s ním vývojové balíky `@vue/reactivity` a `@vue/shared` 3.5.47, vývojový balík `alpinejs` je odebraný. Nové jméno souboru zajistí, že prohlížeče načtou novou verzi.
- Interní (vývoj): výrazy Alpine v šablonách zůstávají v rozsahu, který vyhodnotí CSP build bez `'unsafe-eval'` (vzor P-38). Logika navíc je v metodách komponent, pomocníci šablon jsou v `$dms` (samostatný objekt `dms.view`), všechny komponenty se registrují přes `dms.register` (`Alpine.data`) a náhled PDF má obal bez direktiv na `<iframe>`. Statická kontrola P-38 v testech pravidel projektu odmítne zakázaný zápis a nezaregistrovanou komponentu. Obrazovky vypadají a chovají se jako dřív.
- Interní (vývoj): scénářový soubor 45 (SC-227 až SC-232) projde obrazovky správce česky i anglicky a obrazovky uživatele a hlídá chyby Alpine, porušení CSP, chyby skriptů a odpovědi 5xx (`watchBrowser` v `tests/scenarios/support.ts`). Každá z 38 šablon s Alpine má hlídaný test, který ji načte, a šablona s obsluhou i test, který obsluhu použije (soupis v CP-241); e2e kontroluje hlavičku CSP bez `'unsafe-eval'` u všech obrazovek z PRIV-01 i u přihlášení. Scénář SC-83 po obnovení Stavu systému čeká na data, než přečte tep fronty a plánovače (dřív je četl hned po načtení stránky a s pomalejší odpovědí nenašel nic).
- Vývojový nástroj `laravel/pint` 1.32.3 v projektu i v obou modulech (bezpečnostní oprava: `cache-file` z cizího `pint.json` mohl zapsat soubor mimo projekt). Do instalace bez vývojových balíků se nedostane. Ostatní závislosti beze změny.
- Příručka správce: AI u dokladu, Kam jdou data, Soukromí AI modulu, Omezení AI modulu, Konfigurace a Provoz AI modulu (odstavec o přednosti pravidel a vyloučení přepsaný na popis filtru), Politika verzí; `docs/modules.md` (vyhrazené klíče v Nastavení modulu, Verze API), `docs/api/ext-v1.yaml`; README AI modulu.
- Interní (vývoj): rozhodnutí v jedné třídě `App\ExtApi\InboxExclusions` (porovnání jen `DocumentAssistantScope::listed()`), vítěz pravidel z `RuleSuggestionSummary::winner()` (detail vyhodnotí pravidla jednou), `ClientContext::module()`; Feature test `ExtInboxExclusionTest` (matice pravidel a vyloučení jako datová sada, dva moduly s různým vyloučením, detail, PUT s hotovým i nehotovým textem, mazání návrhu), architektonický test P-37 v `ProjectRulesTest`, rozšířený `AiModuleIntegrationTest` a testy AI modulu (`ProcessorTest`, `ContexicoApiTest`, `ApplicationTest`, `ModuleRulesTest`); architektonická kontrola kódů `item_excluded` a `item_unclassified` v `docs/api/ext-v1.yaml` (`ExtApiContractTest`); viditelný scénář SC-226 v souboru 16 (vyloučené oddělení: nezatříděná a vyloučená položka dostanou 403 a k modelu jde jen položka povoleného oddělení); nové pravidlo projektu P-37 a upravené P-22.

### Opraveno
- **E-mailové schránky: stahování přes šifrované spojení nezůstane viset.** Contexico při čtení odpovědi poštovního serveru přes SSL/TLS nebo STARTTLS čekalo na další data, i když konec odpovědi už mělo načtený. Běh pak stál až do časového limitu (asi 4,5 minuty), skončil chybou „Server neodpověděl včas“ a zprávu přesunul nebo označil až další běh; ostatní schránky mezitím čekaly. Příloha se převzala správně. Týká se schránek s heslem i Microsoft 365 od verze 0.30 a projeví se jen u serveru, který pošle konec přílohy i konec odpovědi najednou (ověřeno s Microsoft 365).
- **Spravovat filtry:** po přesunu filtru šipkou zůstane fokus na šipce i při rychlém opakovaném stisku Enter; dřív mohl druhý stisk přijít dřív, než se fokus po překreslení seznamu vrátil, a přesun se neprovedl.
- **Štítek hledání podle typu:** název typu se znakem `$` se vypíše přesně, například `Smlouva $$ a $&`; dřív se `$$` zobrazilo jako `$` a `$&` jako `:types`.
- Texty: hláška po vytvoření ukázkových dat jmenuje i typ Objednávka; prázdné Příchozí už neslibují soubory „po nahrání“ (nahrávat do Příchozích nejde); `CONTRIBUTING.md` uvádí, že token modulu platí jen na `/api/ext/v1`; příručka správce u omezení AI modulu jmenuje všechny tři konektory.
- Interní (vývoj): e2e po posledním testu nezůstanou viset. Laravel 13.46 spouští pracovní procesy `php artisan serve` ve vlastní skupině procesů a ukončí je jen při SIGTERM; Playwright server dřív zabíjel SIGKILL, procesy osiřely a Playwright čekal na jejich výstup. `webServer` v `playwright.config.ts` má teď `gracefulShutdown` se SIGTERM a limitem 10 s.
- Interní (vývoj): hlídač chyb v e2e zaznamená i varování „Alpine Expression Error“ a porušení CSP (posluchač `securitypolicyviolation`); PRIV-01 prochází i detail a úpravu dokladu, protistrany a detail protistrany, role, reporty, detail Příchozí, založení a úpravu typu a nový PRIV-02 přihlašovací stránku. Zástupná obsluha `/api/me` v testech reportů nespadne, když stránka odejde nebo test skončí dřív, než odpověď doručí (na 3.17.6 se to stávalo u RP-02).

### Po aktualizaci
- **Hlavička CSP:** nic se nenastavuje, stačí obvyklé příkazy cache z postupu aktualizace. Přidává-li reverzní proxy vlastní `Content-Security-Policy`, nevracejte do ní `'unsafe-eval'` a neblokujte skripty z vlastní adresy ani s nonce stránky (Příručka správce, Aktualizace na 0.34).
- Bez migrace, bez nové proměnné v `.env` a bez nového balíku; `composer install` z postupu aktualizace nainstaluje Carbon 3.15.2, Laravel 13.46.0, Guzzle 8.7.0 a `league/commonmark` 2.10.12. Stačí obvyklý postup aktualizace s `queue:restart`. Plánovač ani dohled služeb restart nepotřebují.
- **AI modul:** nové chování používá běžící `bin/ai-suggest worker` až po svém restartu (Služby při startu: službu workeru vypnout a zapnout; jinak `systemctl --user restart ai-suggest-worker.service`, `sudo systemctl restart ai-suggest-worker.service` nebo `supervisorctl restart ai-suggest-worker`). Starý worker by odmítnutou položku zapsal jako selhanou úlohu (`contexico_403`), text by ale nedostal. `.env` modulu se nemění. **`manifest.json` AI modulu se mění** (jen nápověda polí vyloučení): kde je modul v `MODULES_PATH` jako kopie, zkopírujte `modules/ai-suggest/manifest.json` znovu do adresáře `ai-suggest` v `MODULES_PATH`; Contexico ho převezme do 5 minut nebo po „Obnovit seznam“. Oprávnění, události ani adresa se nemění, nové schválení není potřeba (jen pokud jste v kopii změnili `webhook_url`, přeneste změnu i do nové kopie). Filtr v Contexicu platí i se starou kopií.
- **S vyplněným vyloučením** dostane AI od aktualizace méně položek: nezatříděné zůstanou bez návrhu. Uložené nastavení aktualizace nemění. Vyloučení zadávejte v Administraci; hodnoty jen v `.env` modulu Contexico nevidí.
- Integrátoři externího API: modul, který deklaruje pole `exclude_departments` nebo `exclude_types`, musí počítat s 403 `item_excluded` / `item_unclassified` u textu a návrhu příchozí položky a položku přeskočit. Postup je v Příručce správce, oddíl Aktualizace na 0.34.

## [0.33.0] - 2026-12-05

### Přidáno
- **Schránka Microsoft 365 bez PowerShellu:** schránku Microsoft 365 (Exchange Online, firemní Outlook) správce připojí přihlášením u Microsoftu, bez hesla v Contexicu, i jako sdílenou schránku. Stačí jednou zaregistrovat aplikaci v Microsoft Entra (na webu, jeden tenant, platforma Mobilní a desktopové aplikace, delegované oprávnění `IMAP.AccessAsUser.All` se souhlasem správce; bez tajemství klienta), ve formuláři schránky vyplnit ID aplikace a ID adresáře a kliknout **Uložit a připojit**. Prohlížeč se po přihlášení u Microsoftu sám vrátí do Contexica. Stahování, složky, akce po zpracování, pravidla a limity jsou stejné jako u schránky s heslem.
  - **Formulář schránky** v Administrace → Import má výběr **Způsob přihlášení** (Heslo / Microsoft 365). U Microsoft 365 skryje server, šifrování, port, volbu místní sítě a heslo (server je pevně `outlook.office365.com`, 993, SSL/TLS) a ukáže **ID aplikace (klienta)**, **ID adresáře (tenanta)** (GUID, nebo doména organizace, např. `firma.onmicrosoft.com`; `common`, `organizations` a `consumers` ne), nepovinnou **Adresu schránky**, jen ke čtení **Adresu přesměrování** s tlačítkem Kopírovat (skládá se z `APP_URL`) a návod ve třech krocích. ID aplikace a ID adresáře předvyplní z naposledy přidané schránky Microsoft 365.
  - **Uložit a připojit** schránku uloží (vypnutou) a přejde na přihlášení u Microsoftu; uložená schránka má v řádku **Připojit** nebo **Připojit znovu**. Po návratu Contexico šifrovaně uloží přihlášení (obnovovací token), hned vyzkouší spojení a po úspěšné zkoušce schránku zapne („Připojeno jako …, schránka je zapnutá.“). Když zkouška neprojde nebo se nestihne do 30 s, schránka zůstane připojená a vypnutá s důvodem. Zapnutá schránka po novém připojení zůstane zapnutá. Zapnout a Vyzkoušet připojení jsou jen u připojené schránky.
  - **Stahování a Vyzkoušet připojení** si před každým během z uloženého přihlášení vyžádají u Microsoftu přístupový token (platí asi hodinu, nikam se neukládá) a přihlásí se přes IMAP. Nový obnovovací token, který Microsoft při tom vydá, Contexico uloží místo starého; souběžné připojení nebo smazání schránky má přednost.
  - **Sdílená schránka:** v poli Adresa schránky adresa sdílené schránky, přihlásí se člověk s přístupem Full Access a Contexico čte schránku jeho jménem („Schránka … se čte jménem …“). Prázdné pole se po připojení vyplní přihlášeným účtem. Bez přístupu: „Účet … nemá přístup ke schránce …“.
  - **Stavy Nepřipojeno a Je potřeba znovu připojit** s nápovědou podle příčiny: přihlášení u Microsoftu přestalo platit (změna hesla, odebraný přístup, 90 dní bez použití), nebo ho Contexico nedokáže přečíst (změněný `APP_KEY`); u sdílené schránky navíc, že se přihlásit může kdokoli s přístupem. Odpojenou schránku Contexico nestahuje a Microsoftu kvůli ní nic neposílá, dokud ji správce nepřipojí znovu.
  - **Změna ID aplikace, ID adresáře nebo způsobu přihlášení** (oběma směry) schránku odpojí a vypne: formulář na to upozorní předem a po uložení napíše „Změna odpojila schránku, připojte ji znovu.“ Uložené přihlášení i heslo se smažou, heslo se tak nikdy nepošle Microsoftu. Změna samotné adresy schránky přihlášení nemaže.
  - **Chyby připojení** srozumitelně podle kódu Microsoftu, nikdy textem Microsoftu, s „Kód pro podporu: AADSTS…“: zrušené přihlášení, chybějící souhlas správce organizace, nesedící adresa přesměrování, nenalezená aplikace nebo adresář, jiná platforma registrace, neznámá chyba. Navíc zastaralé přihlášení („Zkuste Připojit znovu“) a vypršelá relace Contexica (stránka návratu nabídne Přihlásit se). Připojit jde jen z adresy podle `APP_URL` s https (nebo http na tomto počítači); jinak formulář hned řekne proč a nabídne odkaz na správnou adresu.
  - Nové kódy chyb schránky: `reconnect_required`, `ms_access_denied`, `ms_sign_in_failed`, `ms_consent_required`, `ms_redirect_mismatch`, `ms_app_not_found`, `ms_wrong_platform`, `ms_cancelled`, `ms_state_invalid`, `session_expired`; u schránky Microsoft 365 mají chyby spojení vlastní texty bez rady o hesle.
  - **Ověření:** kroky u Microsoftu (registrace s adresou přesměrování https i `http://localhost`, přihlášení s ID adresáře i s doménou, obnova tokenu, IMAP včetně přesunu a označení zprávy, sdílená schránka, zrušené přihlášení, změna hesla, chyby AADSTS50011 a AADSTS700016) jsou ověřené se zkušebním Microsoft 365 samostatným pomocným skriptem; Contexico samo je vyzkoušené proti testovacímu serveru, který Microsoft napodobuje. Neověřené jsou souhlas bez ručně přidaného oprávnění, souhlas jménem organizace až na obrazovce souhlasu, chybějící souhlas správce, jiná platforma registrace, existující schránka bez přístupu, adresa přesměrování `http://127.0.0.1` nebo `http://[::1]` a politiky jiných organizací.
- **Karta E-mailové schránky na Přehledu** (jen pro správce): „Schránka … nestahuje poštu“, nebo „N schránky nestahují poštu“, s odkazem do Administrace → Import. Platí pro všechny zapnuté schránky, i s heslem: hned u chyb, které musí vyřešit správce (je potřeba znovu připojit, odmítnuté jméno nebo heslo, nečitelné heslo, chybějící složka, odmítnutý přístup ke schránce Microsoft 365), u ostatních až po hodině bez úspěšného stažení; schránka, která ještě nic nestáhla, hned při první chybě. Ostatní uživatelé kartu nevidí. Contexico dál neposílá žádné e-maily.
- **Stav systému a `contexico:doctor`:** v oblasti E-mailové schránky kontrola adresy přesměrování pro Microsoft 365 (jen když schránka Microsoft 365 existuje; varuje, když `APP_URL` nezačíná https, i mimo produkční režim) a kontrola zkušebních adres přihlášení `MAIL_MS_TEST_*` (varování; patří jen na vývojovou instanci). Obě jsou nejvýš varování. Zapnutá schránka Microsoft 365 bez platného přihlášení se v řádku E-mailové schránky počítá jako schránka s chybou.
- **Stav systému a `contexico:doctor`: kontrola zastaralého fulltextového indexu.** Po havárii databázového serveru může MariaDB dát novým záznamům vnitřní čísla fulltextu záznamů smazaných těsně před havárií. Index je pak má za smazané a hledání nové doklady, jejich přílohy nebo partnery tiše vynechá. Nová kontrola v oblasti Databáze (jen čtení) vezme z každé tabulky s fulltextem nejvýš 1 000 naposledy změněných záznamů, 100 nejnovějších a 100 rozložených po tabulce a ověří, že je index najde podle slov z jejich vlastního textu. Když ne, varuje („Fulltextový index nenajde některé záznamy (nenalezeno N, zkoušeno M; tabulky: …)“) a radí po záloze přestavět index příkazem `OPTIMIZE TABLE` s vyjmenovanými tabulkami. Řádek Řešení problémů v Příručce správce teď radí `OPTIMIZE TABLE` pro všechny tři tabulky (dřív `ALTER TABLE … FORCE` jen pro dvě).
- **Audit:** `mailbox.connected` u každého pokusu o připojení schránky Microsoft 365 (výsledek a kód chyby, nikdy účet ani token); zapnutí po připojení se zapíše jako `mailbox.updated`, automatická zkouška jako `mailbox.tested`.
- API pro správce: `POST /api/admin/mail-accounts/{id}/microsoft/start` (adresa přihlášení u Microsoftu) a `POST /api/admin/mail-accounts/microsoft/complete` (dokončení po návratu), obě pod limitem `USER_SECRETS_PER_MINUTE`; webová stránka návratu `GET /inbox/import/microsoft`. Zpětně kompatibilně: schránka má pole `ms_client_id`, `ms_tenant`, `ms_account`, `ms_connected_at`, `connection` a `reconnect_reason` (token nikdy), seznam schránek `meta.redirect_uri`, `meta.redirect_allowed` a `meta.app_origin`, úprava schránky `meta.disconnected` a `GET /api/me` správci `meta.mailboxes_failing` (počet a název první schránky); nesprávce klíč nedostane.
- Příručka správce: kapitola Microsoft 365 a Exchange Online přepsaná na postup krok za krokem (registrace v Microsoft Entra, formulář, přihlášení, sdílená schránka, stavy, chyby a kódy AADSTS, adresa Contexica a https, smazání schránky a odebrání přístupu u Microsoftu), Aktualizace na 0.33, karta na Přehledu, zálohy, Soukromí a odchozí komunikace, Řešení problémů; README.
- **AI modul: Ověřit nastavení ukáže, kolik textu model dostane.** Když je nastavení konektoru platné, má kontrola v Nastavení AI modulu navíc řádek „Text pro model u Příchozích: nejvýše 100 000 znaků (výchozí pro Anthropic).“, „… (z Administrace)“ nebo „… (z .env modulu)“, česky i anglicky. Prázdné pole Nejvýše znaků textu pro model tak říká, jaké číslo platí.
- **Zkrácený text je dohledatelný:** řádek úlohy v logu AI modulu (`ai-suggest.log`) má u úloh, které volaly model, `truncated` (model dostal jen část textu) a `text_chars` (počet znaků celého textu položky), i u opakování a chyby po volání modelu. Záznam auditu `inbox.module_suggestion_set` má `truncated: true`, jen když byl návrh ze zkráceného textu; dřív se to po převodu položky na doklad nedalo zjistit. Log i audit nesou jen příznak a počet, nikdy text. Příchozí dál ukazují „Model dostal jen část dlouhého textu.“
- Externí API a moduly (zpětně kompatibilně): číselné pole nastavení v `manifest.json` smí mít nepovinné celé `min` a `max`; nový kód chyby popisu `settings_invalid_range` (mez není celé číslo nebo je v absolutní hodnotě větší než 999 999 999 999, `min` je nad `max`, výchozí hodnota leží mimo meze). Administrace neuloží změněnou hodnotu mimo meze a ukáže u pole „Zadejte celé číslo od … do …“ (čísla podle jazyka správce); hodnota rovná uložené projde, aby starší uložená hodnota nezablokovala ostatní pole, takže modul má hodnotu mimo meze sám upravit na nejbližší mez. Zamčené pole (přepsané v `.env` modulu) s odeslanou hodnotou mimo meze se ohlásí jako `ignored`. Formulář dostane atributy `min` a `max` (jen nápověda prohlížeče). Starší jádro klíče ignoruje; nové meze nevyžadují nové schválení modulu (`docs/modules.md`, Nastavení modulu v Administraci).

### Změněno
- **Soukromí:** Contexico se spojuje s Microsoftem jen u schránek Microsoft 365, které přidal správce: s `login.microsoftonline.com` (443, výměna kódu a obnova tokenu před každým stahováním) a s `outlook.office365.com` (993, pošta). Bez takové schránky se nic nemění (README, Příručka správce, `SECURITY.md`).
- Interní (vývoj): čtvrtá odchozí cesta `App\MailImport\MicrosoftSignIn` (pevný host, bez přesměrování, odpověď nejvýš 64 KB, časový limit 15 s) a hlídání v architektonických testech (`login.microsoftonline.com` jen v ní, `outlook.office365.com` jen v `MailboxTarget`); přepsaná pravidla projektu P-22 a P-31 a nové P-35. Testovací server `imapkit` s poskytovatelem OAuth na pevných portech pro e2e (`tests/e2e/microsoft-365.spec.ts`, M365-01..M365-14, česky i anglicky) a viditelné scénáře SC-215 až SC-223 (soubor 44, `RUN44`, přepsaný SC-199); zkušební adresy `MAIL_MS_TEST_*` platí jen mimo produkční režim, jen na tomto počítači a jen pro schránky s ID adresáře končícím na `.test`. Schránka s ID adresáře končícím na `.test` bez použitelných zkušebních adres (např. v produkčním režimu) nejde nikam, ani na Microsoft: připojení, zkouška i stahování skončí `ms_sign_in_failed`. Snímky vzhledu 121–129 (`M33_SCREENS=1`).
- Interní (vývoj): zpevněné testy, které občas padaly nebo se pokaždé přeskočily, aniž by šlo o chybu aplikace: e2e ARC-04 už nepočítá náhled PDF, který Chromium bez okna „stáhne“, za stažení souboru; scénář SC-70 počká, až doběhne sken spuštěný plánovačem, a pustí vlastní; scénáře reportů (SC-134–SC-137) spuštěné méně než 20 minut před půlnocí počkají na nový den; SC-189 stiskne „Doplnit chybějící náhledy“, když chybějící náhledy patří jen datům scénářů (ne lidem). Aplikace se nemění.
- Interní (vývoj): testy, které závěrečný běh M33 shodil bez chyby aplikace: scénář SC-118 počítá ikony jen u viditelných karet Přehledu (karta E-mailové schránky je pro nesprávce skrytá, stejně jako karta Příchozí bez oprávnění); scénář SC-212 má jako schvalovatele scénářového správce místo autora, takže projde i se zapnutým pravidlem čtyř očí; e2e REM-01 má jako ostatní dlouhé testy limit 90 s (při zatíženém počítači překračoval 30 s i na kódu před M33).
- Interní (vývoj): kontrola fulltextu `App\System\FulltextFreshness` (přes `SystemProbe::fulltextMisses()`), Feature test `FulltextFreshnessTest` proti skutečným indexům (řádek zapsaný v nepotvrzené transakci MATCH nevidí stejně jako řádek ztracený po havárii; seznam indexů se hlídá proti schématu), `DoctorTest`, e2e Stav systému a scénář SC-83. Havárie je reprodukovaná v samostatné MariaDB 10.11 (`kill -9` po smazání nejnovějších řádků; čistý restart index nepoškodí, `OPTIMIZE TABLE` ho opraví).
- **AI modul: delší text pro návrhy polí v Příchozích.** U dlouhého dokladu (např. smlouvy na 15 stran) dostal model dřív nejvýš 12 000 znaků, jen začátek a konec, takže údaje uprostřed (platby, platnost, výpovědní doba) neviděl a nenavrhl. Pole **Nejvýše znaků textu pro model** v Administrace → Moduly → Nastavení AI modulu nově nemá výchozí hodnotu 12 000: **prázdné pole = podle konektoru**, Anthropic 100 000 znaků (celý text i dlouhé smlouvy), Ollama a OpenAI-kompatibilní server dál 12 000 (okno místního modelu). Zadaná hodnota platí pro Příchozí i AI u dokladu, v rozsahu 2 000–100 000; AI u dokladu při prázdném poli dál 12 000. Nápověda pole to říká.
  - **Delší text** dostane model jako dřív: začátek (nejvýš 75 %) a konec. Řez ale nově padne na konec řádku, jinak mezi slova (hledá se nejvýš 200 znaků od řezu), takže model nedostane useknuté slovo ani číslo; text bez mezer se řeže po znacích jako dřív.
  - **`AI_MAX_INPUT_CHARS` v `.env` modulu** má dál přednost před Administrací: u Příchozích se hodnota mimo 2 000–100 000 nově upraví na nejbližší mez (0 nebo neplatná hodnota = podle konektoru), u AI u dokladu text dál jen zkrátí jako dřív.
  - **Náklady u Anthropicu:** dlouhý text stojí víc, krátký doklad se nemění. Změřeno 7. 12. 2026 s `claude-sonnet-5-5`: smyšlená smlouva 98 871 znaků = 51 327 vstupních a 987 výstupních tokenů, 7,9 s, 10 z 10 očekávaných polí správně, asi 0,11 USD (ceník 2 USD za milion vstupních a 10 USD za milion výstupních tokenů, ověřený 6. 12. 2026). Denní limit tokenů se kontroluje před voláním, jedno dlouhé volání ho proto může přetáhnout. Na nižší úrovni účtu Anthropic může volání s tak dlouhým textem skončit chybou `http_429` (limit vstupních tokenů za minutu); pak pole snižte, např. na 40 000.
- **Soukromí:** s konektorem Anthropic a prázdným polem Nejvýše znaků textu pro model odchází poskytovateli celý text příchozí položky do 100 000 znaků (dřív nejvýš 12 000). Potvrzení cloudu se znovu nežádá. Místní modely nechávají data dál ve vaší síti; méně textu pošle menší hodnota v poli.
- Příručka správce: AI modul (věta o ořezu dlouhého textu, Kam jdou data, Náklady a limity, Soukromí AI modulu, Omezení AI modulu, Konfigurace AI modulu s `AI_MAX_INPUT_CHARS` a `AI_EVIDENCE_MAX`, Provoz AI modulu s doporučenou velikostí okna podle poskytovatele a novou kapitolou Minimální konfigurace pro Ollamu), AI u dokladu, Aktualizace na 0.33; README AI modulu.
- Interní (vývoj): délku textu pro model v AI modulu určuje jediná metoda `Config::maxInputChars()` pro worker, `bin/ai-suggest check` i `eval`; `eval` u případu s úspěšným voláním vypíše chybějící a chybná pole (jen klíče, bez hodnot) a sada má dva nové smyšlené případy `104-smlouva-dlouha-hodnoty-uprostred` (česky, 29 802 znaků) a `105-contract-long-values-in-middle` (anglicky, 29 435 znaků) s cenou a platností mimo okno 12 000. Testy modulu (ořez, citace, okno Ollamy, výchozí hodnoty podle konektoru, log, Ověřit nastavení, manifest) a jádra (`SettingsSchemaTest`, `ModuleSettingsStorageTest`, `ExtSuggestionTest`, test shody mezí jádra, modulu a manifestu v `DocumentAssistantTextTest`); nové pravidlo projektu P-36.

### Opraveno
- **Příchozí ukazují, odkud je navržená hodnota:** odznak u hodnoty pole byl u pravidla i u modulu stejný („navrženo“), takže nebylo poznat, že hodnotu našlo pravidlo pro pole typu, které má před AI modulem přednost pole po poli. Nově má odznak ikonu a text **navrženo pravidlem**, nebo **navrženo modulem** (anglicky „suggested by a rule“ / „suggested by a module“); popisek ukáže „Hodnotu našlo pravidlo pole typu dokumentu“, nebo název modulu s jistotou, a úryvek textu. Odznak u Shrnutí je „navrženo modulem“. Správce u hodnot z pravidel vidí odkaz **Upravit pravidla polí**, který v nové kartě otevře nastavení typu v oddílu Automatické nalezení hodnoty; ostatní uživatelé odkaz nemají. API se nemění: zdroj určuje `rule_id`, nebo `module_name` u návrhu pole.
- **AI modul a částky s dovětkem o dani:** částku, kterou model napsal i s dovětkem („125 000 Kč bez DPH“, „vč. DPH“, „excl. VAT“, „zzgl. MwSt.“, „netto“, „5 000,- Kč“), modul vynechal s důvodem „hodnota neodpovídá typu pole“. Nově uloží číslo, jak v textu stojí (DPH nepřepočítává). Hodnotu s jiným doplňkem („12 000 Kč měsíčně“, „120 Kč za kus“), se dvěma čísly nebo se dvěma měnami dál vynechá. Pokyn pro model nově říká, aby částku psal jen jako číslo s měnou, bez slov jako „bez DPH“; citace z textu zůstává doslovná.
- **AI modul: „DPH“ ani „VAT“ nejsou měna.** Modul bral jako kód měny jakákoli tři velká písmena, takže z „125 000 DPH“ vznikla měna „DPH“ a Contexico pak odmítlo celý návrh modulu pro položku. Nově je měnou jen známá značka (Kč, €, $, £…) nebo kód ISO 4217 a částka musí mít právě jednu měnu (dřív u „1 200 Kč EUR“ vyhrála první značka). Pole typu číslo nově vynechá hodnotu s jiným kódem než ISO 4217 („12 PCS“, dřív 12) a přijme dovětek o dani („1 250 Kč bez DPH“ → 1250).
- Příručka správce: přednost pravidel pole po poli, postup Špatná hodnota z pravidla pole (Vyzkoušet, oprava, ověření), částky v AI modulu, omezení s neaktivní měnou, restart workeru AI modulu v Aktualizaci na 0.33, Řešení problémů; README.
- Interní (vývoj): testy modulu ai-suggest (`ValueRulesTest` s 37 novými datovými sadami včetně odmítnutých zápisů, `ValidatorTest` s měnou z citace, `PromptBuilderTest`), Feature test `InboxSuggestionsTest` (zdroj hodnoty podle `rule_id` a `module_name`), e2e CLS-01 rozšířený o odznak a odkaz pro správce a nový CLS-04 (pravidlo i modul, česky i anglicky), kontroly nového odznaku ve scénářích SC-52, SC-78 a SC-87.
- **AI modul s Ollamou: tichý ořez dlouhého textu u návrhů polí.** Modul u návrhů polí neposílal Ollamě velikost okna (`num_ctx`), takže Ollama delší prompt bez chyby zkrátila na své výchozí okno: z promptu s 12 000 znaky české smlouvy (7 171 tokenů) zůstalo při okně 4 096 jen prvních několik tokenů a konec, celkem 2 050 tokenů, a o ořezu věděl jen log Ollamy (ověřeno s modelem `qwen3:1.7b`). Nově modul posílá `num_ctx` i u návrhů polí, stejně jako u AI u dokladu: odhad bajty promptu / 2 + 2 048 tokenů na odpověď, zaokrouhlený nahoru na mocninu dvou (každá změna okna nutí Ollamu načíst model znovu, u `qwen3:1.7b` asi 7,6 s), v mezích 4 096–131 072. Dřívější odhad bajty / 3 byl na češtinu malý (změřeno 2,25–2,6 bajtu na token), proto se zpřísnil i u AI u dokladu. Větší okno potřebuje víc paměti (u `qwen3:1.7b` asi 110 KiB na token okna, při okně 8 192 asi 2,3 GiB) a delší zpracování: na stroji jen s procesorem je místní model pro návrhy prakticky nepoužitelný (změřeno 3,6 tokenu/s na procesoru bez AVX, 12 000 znaků by se zpracovávalo asi 33 minut), viz Minimální konfigurace pro Ollamu v Příručce správce.
- **AI modul: citace přes vynechané místo.** Když model dostal jen začátek a konec dlouhého textu, validátor přijal i „citaci“ poskládanou přes vynechané místo `[…]` (konec začátku a začátek konce), která v dokladu nestojí. Nově u zkráceného textu hledá citaci hodnoty pole, odkazu na doklad i souvislosti zvlášť v začátku a zvlášť v konci; citace přes vynechané místo neprojde.
- **AI modul: stejné číslo v poli Nejvýše znaků textu pro model znamenalo u Příchozích a u AI u dokladu něco jiného.** Hodnota 0 (i 1–5) poslala u Příchozích modelu celý text a návrh přesto označila „Model dostal jen část dlouhého textu.“, u AI u dokladu platilo 12 000; 500 znamenalo 500, resp. 2 000; 150 000 znamenalo 150 000, resp. 100 000. Nově modul u Příchozích hodnotu mimo 2 000–100 000 upraví na nejbližší mez stejně jako jádro u AI u dokladu, takže zadaná hodnota platí na obou cestách stejně (0 jako prázdné pole: u Příchozích výchozí podle konektoru, u AI u dokladu 12 000), a novou hodnotu mimo rozsah Administrace neuloží („Zadejte celé číslo od 2 000 do 100 000.“).

### Bezpečnost
- Obnovovací token je šifrovaný `APP_KEY` jako heslo schránky a nikdy není v odpovědi API, logu, auditu, cache, relaci ani textu chyby; přístupový token jen v paměti jednoho běhu nebo zkoušky. Zapisují ho jen připojení, obnova (jen když se uložené přihlášení mezitím nezměnilo) a odebrání po odmítnutí Microsoftem.
- Přihlášení: authorization code s PKCE (S256), jednorázový `state` platný 10 minut, vázaný na relaci, správce a schránku; návrat nepřijme cizí, opakovaný ani zastaralý stav a nic neuloží, když se ID aplikace, ID adresáře nebo adresa schránky mezitím změnily. Stránka návratu nesahá do databáze, posílá `Cache-Control: no-store` a `Referrer-Policy: no-referrer` a kód hned smaže z adresního řádku.
- Přepnutí schránky mezi heslem a Microsoft 365 uložené tajemství vždy smaže, takže heslo nikdy neodejde Microsoftu a přihlášení Microsoftu jinému serveru. Zkušební adresy přihlášení se na ostré instanci nikdy nepoužijí.

### Po aktualizaci
- `php artisan migrate --force` spustí jednu migraci, která přidá na konec tabulky `mail_accounts` čtyři prázdné sloupce (`ms_client_id`, `ms_tenant`, `ms_account`, `ms_connected_at`). Nic se nepřevádí, schránky s heslem se nemění. Před aktualizací zálohujte databázi. Vrácení migrace schránky Microsoft 365 vypne a smaže jejich přihlášení, aby ho starší verze nepoužila jako heslo.
- Bez nové proměnné v `.env` pro provoz a bez nového balíku; stačí obvyklý postup aktualizace s `queue:restart` (s AI modulem navíc nová kopie jeho manifestu a restart jeho workeru, další body). Plánovač ani dohled služeb restart nepotřebují.
- **AI modul:** opravený převod částek, delší text pro návrhy polí a okno Ollamy používá běžící `bin/ai-suggest worker` až po svém restartu (Služby při startu: službu workeru vypnout a zapnout; jinak `systemctl --user restart ai-suggest-worker.service`, `sudo systemctl restart ai-suggest-worker.service` nebo `supervisorctl restart ai-suggest-worker`). `.env` modulu se nemění. **`manifest.json` AI modulu se mění** (pole Nejvýše znaků textu pro model bez výchozí hodnoty, s nápovědou a rozsahem 2 000–100 000): kde je modul v `MODULES_PATH` jako kopie, zkopírujte `modules/ai-suggest/manifest.json` znovu do adresáře `ai-suggest` v `MODULES_PATH`; Contexico ho převezme do 5 minut nebo po „Obnovit seznam“. Oprávnění, události ani adresa se nemění, nové schválení není potřeba (jen pokud jste v kopii změnili `webhook_url`, přeneste změnu i do nové kopie). Se starou kopií má pole dál výchozí hodnotu 12 000, bez nápovědy a rozsahu, a výchozí hodnota podle konektoru neplatí.
- **AI modul, uložená hodnota 12 000 zůstává (ruční krok správce):** kdo v Administraci nastavení AI modulu někdy uložil, má v poli Nejvýše znaků textu pro model uloženo 12 000 (dřívější výchozí hodnota, kterou tlačítko Uložit nastavení zapsalo s ostatními poli), pokud ji nezměnil, a model u Příchozích dál dostane nejvýš 12 000 znaků. Aktualizace uložené nastavení nemění. **Chcete-li u Anthropicu celý text, pole vymažte** a klikněte Uložit nastavení; Ověřit nastavení pak ukáže „Text pro model u Příchozích: nejvýše 100 000 znaků (výchozí pro Anthropic).“ Prázdné pole mají po aktualizaci jen nové instalace a instance nastavené jen z `.env` modulu.
- **AI modul s Anthropicem a prázdným polem posílá celý text:** s konektorem Anthropic a prázdným polem Nejvýše znaků textu pro model (nové instalace, instance nastavené z `.env` modulu, nebo po vymazání pole) odchází poskytovateli celý text příchozí položky až do 100 000 znaků, dřív nejvýš 12 000. Potvrzení cloudu se znovu nežádá. Kdo chce posílat méně, zadá do pole menší číslo (např. 12 000).
- **AI modul, starší uložená hodnota mimo 2 000–100 000** (např. 0) nezablokuje uložení ostatních polí; modul ji u Příchozích upraví na nejbližší mez: menší zvýší na 2 000, větší sníží na 100 000, 0 znamená výchozí hodnotu podle konektoru. Novou hodnotu mimo rozsah Administrace neuloží.
- **AI modul s Ollamou** potřebuje po aktualizaci víc paměti, protože okno teď dostávají i návrhy polí; na stroji jen s procesorem zvažte cloud nebo Ollamu na jiném stroji s grafickou kartou ve vaší síti (Příručka správce, Minimální konfigurace pro Ollamu).
- Schránku Microsoft 365 jde připojit jen s `APP_URL` na adrese https, na které uživatelé Contexico otevírají (nebo http na tomto počítači), za reverzní proxy s `TRUSTED_PROXIES`; firewall musí pustit odchozí 443 na `login.microsoftonline.com` a 993 na `outlook.office365.com`. Záloha databáze s `.env` obsahuje i přihlášení schránek Microsoft 365.
- Externí API a webhooky se nemění; popis nastavení modulu nově zná nepovinné meze `min` a `max` číselných polí (`docs/modules.md`). Z modulů se mění jen AI modul (body výše). Postup je v Příručce správce, oddíl Aktualizace na 0.33, a kapitoly Microsoft 365 a Exchange Online a AI modul.

## [0.32.3] - 2026-12-03

### Opraveno
- **Noc přechodu na letní čas:** na serveru v časovém pásmu se střídáním zimního a letního času (např. Europe/Prague) se v poslední březnovou neděli mezi 04:00 a 04:59 letního času (02:00–02:59 UTC, poprvé 28. 3. 2027) nedalo přihlásit, webové rozhraní i API vracely chybu 500 a neuložil se žádný doklad, schválení, záznam auditu, tep plánovače ani stažená pošta. Nově se čas z této hodiny ukládá jako kterýkoli jiný. Server v UTC se to netýkalo.
- **E-mail s datem v této hodině** libovolného roku (např. 31. 3. 2024 02:30 UTC) se při importu z e-mailu neuložil; nově se importuje i s datem.

### Změněno
- Časy se v databázi ukládají jako DATETIME v UTC místo TIMESTAMP, který databáze přepočítávala podle pásma serveru. V aplikaci, externím API ani exportech se hodnoty nemění. Záznam auditu nebo selhaná úloha vložené přímo do databáze bez času dostanou čas v UTC (dřív místní čas serveru).

### Po aktualizaci
- `php artisan migrate --force` spustí jednu migraci, která změní typ všech 145 časových sloupců. Hodnoty se nemění; tabulky se přestaví, takže doba závisí na velikosti databáze (kopie vývojové instance 4 s, 10 000 dokladů s 30 000 texty příloh 70 s) a na disku musí být volné místo aspoň jako největší tabulka. Migrace se nevrací; před aktualizací zálohujte databázi. Zálohu z dřívější verze obnovujte na serveru se stejným časovým pásmem. Postup je v Příručce správce, oddíl Aktualizace na 0.32.3.
- Bez nové proměnné v `.env` a bez nového balíku. Externí API, webhooky a moduly se nemění.

## [0.32.2] - 2026-12-03

### Opraveno
- **Příchozí a typ mimo roli (bezpečnost):** zpracovatel příchozích s přiřazenou položkou se ručně sestaveným požadavkem na API dozvěděl o typu dokladu, který jeho role nepovoluje, klíče polí s pravidlem vytěžení a čísla pravidel (návrhy polí, `GET /api/inbox/{id}/field-suggestions`) a podle rozdílu odpovědí i to, zda typ s daným číslem existuje (návrhy polí i související doklady, `GET /api/inbox/{id}/related`). Nově dostane pro typ mimo roli stejnou odpověď jako pro neexistující nebo vypnutý typ. Stránka Příchozí se nemění, typy mimo roli nikdy neposílala.
- **Poznámka modulu u příchozí položky** (`suggestion.module_note.dropped` v `GET /api/inbox` a `GET /api/inbox/{id}`): navrhl-li modul typ mimo roli čtenáře, obsahovala klíče a názvy vynechaných polí toho typu. Nově u takového typu uvádí jen vynechané oddělení. Název navrženého typu se ukazuje dál jako dřív („Navržený typ … není pro vaši roli dostupný“).
- Správce a typy v roli beze změny.

### Po aktualizaci
- Nic navíc: žádná migrace, nová proměnná v `.env` ani balík. Postup je v Příručce správce, oddíl Aktualizace na 0.32.2. Externí API, webhooky a moduly se nemění.

## [0.32.1] - 2026-12-03

### Změněno
- Laravel 13.45 (bezpečnostní oprava CVE-2026-142611: obejití validace prázdným klíčem pole). Ostatní závislosti beze změny.

### Opraveno
- **Únik názvů typů, polí a voleb (bezpečnost):** uživatel, jehož role typ dokladu nepovoluje, dostal v seznamu Dokumenty s filtrem na takový typ chybu s názvem typu, jeho pole nebo volby („Typ „Smlouva“ nemá pole „penalty“.“) a podle rozdílu chyby a prázdného seznamu poznal, zda typ s daným číslem existuje. Nově dostane pro typ mimo roli i pro neexistující typ stejný prázdný seznam jako bez podmínky. Totéž platí pro výběr hromadné změny podle filtru. Správce a typy v roli mají hlášky beze změny.
- **Detail typu dokladu** (`GET /api/document-types/{id}`) dostane jen uživatel, jehož role typ povoluje, nebo účastník dokladu toho typu (autor, schvalovatel); ostatní dostanou stejnou odpověď jako u neexistujícího typu. Dřív ho četl každý přihlášený i s poli a volbami.
- **Založení dokladu s typem mimo roli** vrací jen „Tento typ dokumentu vaše role nepovoluje.“ (stejně pro neexistující typ), bez názvů povinných polí typu.
- **Dlouhé názvy skupin dokladů a rolí v azbuce a jiných písmech** (např. „Счета-фактуры поставщиков и подрядчиков“) se dřív neuložily a skončily chybou 500; teď se uloží a jejich jedinečnost platí dál.

### Po aktualizaci
- `php artisan migrate --force` spustí dvě migrace, které rozšíří sloupec `name_key` u skupin dokladů (40 → 200) a rolí (60 → 300). Data se nepřevádějí. Před aktualizací zálohujte databázi. Postup je v Příručce správce, oddíl Aktualizace na 0.32.1.
- Bez nové proměnné v `.env` a bez nového balíku; `composer install` z postupu aktualizace nainstaluje Laravel 13.45. Externí API, webhooky a moduly se nemění.

## [0.32.0] - 2026-12-02

### Přidáno
- **Nahrávání příloh přetažením v detailu dokladu:** v panelu Přílohy je vyznačené pole „Přetáhněte soubory sem nebo Vybrat soubory“. Soubory přetažené z plochy nebo z pošty, vybrané tlačítkem i vložené klávesami Ctrl+V (mimo textová pole) se nejdřív načtou do seznamu, kde jde každý křížkem odebrat, a nahrají se až po kliknutí na „Nahrát“.
  - Pole se při tažení souborů nad stránkou zvýrazní, nad polem výrazněji. Soubor puštěný mimo pole stránka ignoruje, prohlížeč ho neotevře v nové kartě. Nad náhledem PDF to zařídit nejde: tam prohlížeč soubor otevře v nové kartě a doklad zůstane beze změny.
  - Soubor s nepovoleným typem, prázdný, příliš velký nebo nad počtem příloh se v seznamu označí hned s důvodem (stejným textem jako ze serveru, jen u příliš velkého souboru vlastním textem prohlížeče „Soubor je větší než povolený limit.“) a nenahraje se. Obsah souboru dál posuzuje server.
  - Soubory se nahrávají po jednom v pořadí seznamu, každý s průběhem v procentech a stavem (Připraveno, Čeká, Nahrává se, Hotovo, Chyba s důvodem). Chyba jednoho souboru nezastaví ostatní; u výpadku sítě, nedostupného úložiště a limitu je „Zkusit znovu“.
  - Při limitu nahrávání (výchozí 20 za minutu) soubor ukáže odpočet „Čeká N s (limit)“ podle serveru a nahraje se sám; po třech odmítnutích za sebou skončí chybou se „Zkusit znovu“.
  - Když doklad mezitím někdo odešle ke schválení, nahrávání se zastaví a zbylé soubory dostanou důvod „Doklad už nejde upravit“.
  - Po nahrání se obnoví tabulka příloh, náhled (první příloha se ukáže) a historie dokladu bez obnovení stránky.
  - Snímek obrazovky vložený ze schránky dostane název `pasted-RRRR-MM-DD-HHMMSS.png`; oznámení „Vloženo ze schránky“ přečte i čtečka obrazovky. Před odchodem ze stránky s nenahranými soubory se prohlížeč zeptá.
  - Obrázek nebo odkaz tažený uvnitř stránky (náhled přílohy, miniatura) pole nezvýrazní a do seznamu se nepřidá.
- **Stejné pole se seznamem ve formuláři nového dokladu:** soubory přetažené do pole, vybrané nebo vložené klávesami Ctrl+V (mimo textová pole; v poli Název se vloží jen text) se načtou do seznamu s křížkem a nahrají se po jednom s průběhem až po **Uložit**. Soubor puštěný mimo pole formulář nezahodí a prohlížeč ho neotevře v nové kartě.
  - Když se vše nahraje, otevře se detail dokladu jako dřív. Když něco selže, i soubor odmítnutý předkontrolou (např. `program.exe`), doklad zůstane uložený a formulář ukáže dnešní hlášku „Doklad byl uložen, ale některé přílohy se nepodařilo nahrát.“ s důvodem u každého souboru a odkazem Detail dokladu.
  - Pod hláškou zůstane seznam: soubor po výpadku sítě, nedostupném úložišti nebo limitu jde **Zkusit znovu**, nahraje se do uloženého dokladu a když už nic nechybí, otevře se detail. Dřív neúspěšný soubor z formuláře znovu nahrát nešel.
- Příručka správce: kapitola Nahrávání příloh (pole, Ctrl+V, předkontrola, limity a čekání na limit, náhled PDF, limity PHP a webserveru) a Aktualizace na 0.32; README zmiňuje přetažení a vložení příloh.

### Změněno
- Formulář nového dokladu nahrává přílohy po Uložit stejnou frontou jako detail: soubor odmítnutý předkontrolou se už neposílá na server, výpadek sítě u jedné přílohy dá u souboru důvod „Server není dostupný.“ a nahrávání pokračuje dalšími přílohami (dřív se ukončilo obecnou hláškou), při limitu nahrávání soubor počká a nahraje se sám.
- Panel Přílohy v detailu i ve formuláři: místo popisku a vstupu „Vybrat soubory“ je pole pro přetažení s tlačítkem Vybrat soubory; nápověda s povolenými typy, velikostí a počtem příloh zůstává pod ním.
- Interní (vývoj): pomocná funkce `dms.upload` posílá přílohy přes `XMLHttpRequest` (průběh, `Retry-After`); stránky dokladu dostávají strojové limity `uploadLimits`; nové pravidlo projektu P-33 s architektonickým testem (nahrává jen sdílený skript, ani formulář nemá vlastní smyčku). API, validace ani limity serveru se nemění.
- Interní (vývoj): viditelné scénáře SC-207..SC-214 (soubor 43, česky i anglicky, bez nového úklidu) a snímky vzhledu 117–120 (`M32_SCREENS=1`).
- Interní (vývoj): e2e testy přetažení (`attachment-drop`) běží pod vlastním testovým účtem, aby jejich doklady nevytlačily seed jiných testů z první stránky seznamu.

### Opraveno
- Formulář nového dokladu: Enter v textovém poli (např. Název) po uložení dokladu, jehož přílohy se nepodařilo nahrát, už nezaloží druhý stejný doklad.

### Po aktualizaci
- Bez migrace, bez nové proměnné v `.env` a bez nového balíku. Stačí obvyklý postup aktualizace; fronta, plánovač ani dohled služeb restart nepotřebují.
- Limity příloh `DOCUMENTS_MAX_FILES`, `DOCUMENTS_MAX_FILE_SIZE_KB` a `DOCUMENTS_UPLOADS_PER_MINUTE` i jejich výchozí hodnoty zůstávají. Limity PHP (`upload_max_filesize`, `post_max_size`) a webserveru (`client_max_body_size`) mají být aspoň `DOCUMENTS_MAX_FILE_SIZE_KB`; předkontrola v prohlížeči je nezná.
- Soubor puštěný přímo nad náhled PDF prohlížeč dál otevře v nové kartě; pusťte ho do pole v panelu Přílohy. Postup je v Příručce správce, kapitola Nahrávání příloh, oddíl Omezení nahrávání.

## [0.31.0] - 2026-12-01

### Přidáno
- **Hromadné změny v seznamu Dokumenty:** zaškrtnuté doklady (i přes víc stránek a po změně řazení) nebo „Vybrat všech N podle filtru“ dostanou jedním krokem nové **oddělení**, novou **hodnotu jednoho pole** (i Vymazat hodnotu nepovinného pole) nebo nového **obchodního partnera** (Nastavit partnera, nebo Vrátit automaticky určené partnery). Platí stejná pravidla jako v detailu dokladu: změní se jen doklady, které uživatel smí upravit (správce nebo autor), oddělení a pole jen u konceptu a zamítnutého dokladu, partner v každém stavu, a po změně pole se ověří celá metadata dokladu jako při uložení v detailu. Každý doklad se mění ve vlastní transakci; nevyhovující se přeskočí s důvodem.
  - **Výběr:** tabulka má sloupec zaškrtávátek a zaškrtávátko celé stránky, karty zaškrtávátko v rohu (Přehled beze změny). „Vybrat všech N podle filtru“ bere poslední načtený seznam včetně časového pásma prohlížeče a jen s aspoň jednou podmínkou filtru, nikdy s hledaným textem. Hodnotu pole jde měnit, jen když je seznam zúžený na jeden typ.
  - **Náhled před potvrzením:** kolik dokladů se změní, kolik hodnotu už má a kolik se přeskočí podle důvodu (Cizí doklad, Doklad je ve schvalování nebo schválený, Pole v této verzi typu není, Jiné pole dokladu není platné …), až 20 názvů každého druhu; doklady, které uživatel v seznamu nevidí, jen počtem „Nenalezeno“. Potvrzení s počtem dokladů; když se výběr mezi náhledem a potvrzením změní, nic se nezmění a ukáže se nový náhled.
  - **Zpracování:** do 50 dokladů hned (nejvýš asi 5 s, zbytek převezme fronta), větší změny po částech nejvýš 50 dokladů a 15 s ve frontě lehkých úloh, takže jiná lehká úloha čeká nejvýš na rozpracovanou část a úlohy zařazené před ní, ne na celou změnu. Pruh průběhu nad seznamem („Čeká na zpracování“, „Zpracováno X z Y“, varování, když fronta neběží) i po návratu na stránku. Naráz běží jedna hromadná změna v celé instalaci; ostatní dostanou „Právě probíhá jiná hromadná změna“.
  - **Zastavit** (autor a správce): zbylé doklady se nezmění, už změněné zůstanou.
  - **Hromadné změny** (tlačítko nad seznamem): posledních 20 změn, správce všechny s autorem; **Zobrazit přeskočené** vypíše přeskočené doklady s důvodem a odkazem na detail po 25.
  - **Vrátit tuto změnu** (autor a správce, jednou, bez časového limitu): vrátí jen doklady, které mají stále hodnotu, kterou změna zapsala (ostatní „Doklad se od změny změnil“); do neaktivního oddělení se nevrací; ruční výběr obchodního partnera se vrátí jako ruční výběr, jinak se vrátí automatika podle dnešních IČO a DIČ dokladu. Zastavené nebo selhané vrácení jde spustit znovu.
- **Administrace → Nastavení → Hromadné změny:** Nejvýš dokladů v jedné změně, 1–1 000, výchozí 500; změna je v auditu. Vrácení limit neomezuje.
- **Audit a historie:** události dokladů z hromadné změny mají v historii dokladu, v auditu dokladu i v Administrace → Audit štítek „Hromadná změna“ (u vrácení „Vrácení hromadné změny“) a v kontextu `batch_id` (u vrácení i `batch_undo_of`). Navíc jedna událost celé změny jen pro správce, když změna skončí, s konečnými počty (`document_batch.completed`, `document_batch.undone`, `document_batch.stopped`, `document_batch.failed`; jen čísla, kódy a počty, nikdy hodnoty polí ani názvy dokladů).
- API: `POST /api/document-batches/preview` (náhled změny i vrácení, nic nezapisuje), `POST /api/document-batches` (200 hotovo, 202 ve frontě), `GET /api/document-batches` (posledních 20 změn, běžící změna instalace jen jako stav a průběh, `meta.limit` a `meta.sync_max` pro každého přihlášeného), `GET /api/document-batches/{id}`, `GET /api/document-batches/{id}/items?outcome=skipped&page=N`, `POST /api/document-batches/{id}/stop` a `POST /api/document-batches/{id}/undo`; náhled, spuštění, zastavení a vrácení pod limitem 30 za minutu na uživatele. Cizí změna je 404. Předchozí a zapsané hodnoty dokladů API nevrací. Pro správce `GET`/`PUT /api/admin/document-batches/settings`.

### Změněno
- Seznam Dokumenty má první sloupec se zaškrtávátky, nad tabulkou lištu výběru a v řádku tlačítek tlačítko **Hromadné změny**.
- **Fronta lehkých úloh** nese i části hromadných změn; sekce Fronty ve Stavu systému je počítá mezi lehké úlohy. Změna hodnoty pole zařadí u dokladů, kterých se Propojení týká, přepočet Propojení na každý změněný doklad (u velkých textů OCR 1–2 s na doklad), ostatní lehké úlohy pak mohou čekat desítky sekund.
- **Moduly** s odběrem `document.updated` dostanou při hromadné změně oddělení nebo hodnoty pole jednu událost za každý změněný doklad, tedy až stovky najednou (doručování po 50 za běh). Změna obchodního partnera webhook neposílá. Externí API a tvar webhooků se nemění (`docs/modules.md`).
- Interní (vývoj): pravidla úpravy dokladu jsou ve sdílené službě, ze které berou detail (`PUT /api/documents/{id}`), externí API i hromadné změny; chování úpravy jednoho dokladu se nemění. Nové pravidlo projektu P-32 s architektonickými testy.
- Interní (vývoj): viditelné scénáře SC-200..SC-206 (soubor 42), úklid jejich hromadných změn a pojistka limitu hromadné změny při scénářích. `composer user-tests` spouští úklid scénářů se stropem `SCENARIO_CLEANUP_MAX` 800 záznamů (skript sám dál 500), protože celá sada scénářů s novým souborem založí podle odhadu asi 560 záznamů.

### Odebráno
- **Připojení e-mailové schránky Microsoft 365 jako registrované aplikace** (z 0.30.0): nastavení vyžadovalo registraci aplikace v Microsoft Entra a příkazy PowerShellu, což bylo pro správce příliš složité. Formulář schránky už typ přihlášení nenabízí (API pro správce hodnotu `m365` odmítne s 422), zmizelo varování před koncem platnosti tajemství klienta (řádek schránky, Stav systému, `contexico:doctor`) a Contexico se už nespojuje s `login.microsoftonline.com`. Migrace takové schránky vypne, smaže u nich tajemství klienta a skryje je jako smazané (evidence zpráv, položky Příchozích a audit zůstávají) a odebere sloupce `tenant_id`, `client_id` a `secret_expires_on`. Jednodušší přihlášení schránky Microsoft 365 je v plánu; do té doby jde doklady přeposílat do schránky s heslem (Příručka správce, Microsoft 365 a Exchange Online).

### Po aktualizaci
- `php artisan migrate --force` spustí dvě migrace: první založí dvě prázdné tabulky hromadných změn (`document_batches`, `document_batch_items`; nic se nepřevádí), druhá vypne a skryje schránky Microsoft 365 a odebere jejich tři sloupce. Před aktualizací zálohujte databázi.
- Stačí `php artisan queue:restart` (nová úloha fronty pro hromadné změny). Dohled služeb, jednotky systemd ani programy supervisoru se nemění.
- Limit hromadné změny je bez nastavení 500 dokladů; změní ho správce v **Administrace → Nastavení → Hromadné změny**.
- Moduly s odběrem `document.updated` mají odpovídat hned: pomalý přijímač zdrží frontu lehkých úloh i hromadnou změnu (`docs/modules.md`).
- V `.env` nepřibyla žádná proměnná a žádný balík; moduly a jejich manifesty se nemění. Postup je v Příručce správce, oddíl Aktualizace na 0.31.

## [0.30.0] - 2026-11-27

### Přidáno
- **Import z e-mailu:** správce v **Administrace → Import → E-mailové schránky** přidá schránku a přílohy nových zpráv ve sledované složce se samy objeví v Příchozích i s odesílatelem, předmětem a názvem schránky. Ve schránce se nic nemaže a Contexico nic neodesílá. Bez proměnné v `.env` a bez sledovaného adresáře (instalace může mít jen e-mail). Stahuje plánovač každou minutu příkazem `php artisan contexico:mail-fetch` (`--mailbox=ID` jen jedna schránka; kód 0, i když schránka skončila chybou, 2 když stahování už běží nebo schránka nejde stáhnout; výstup a log jen počty a čísla schránek).
  - **Přihlášení** heslem nebo heslem aplikace (Gmail, Seznam, vlastní server) přes SSL/TLS (993) nebo STARTTLS (143), vždy s ověřeným certifikátem a TLS 1.2 a vyšším; bez šifrování jen server na tomto počítači. Server v místní síti nebo na tomto počítači jen se zaškrtnutou volbou u schránky, adresy 169.254.x a link-local nikdy; kontroluje se při každém spojení.
  - **Microsoft 365** jako registrovaná aplikace (client credentials, oprávnění IMAP.AccessAsApp): ID tenantu, ID aplikace, adresa schránky, tajemství klienta a datum jeho platnosti; server `outlook.office365.com:993` se nastaví sám. Přístupový token se neukládá. Varování 30 dní před koncem platnosti tajemství na řádku schránky, ve Stavu systému a v `contexico:doctor`. Postup krok za krokem (registrace v Microsoft Entra, souhlas správce, `New-ServicePrincipal`, `Add-MailboxPermission`, obnova tajemství) je v Příručce správce. **Neověřeno proti skutečnému Microsoft 365:** testy běží jen proti napodobenému tokenovému serveru Microsoftu, ruční zkouška se schránkou Exchange Online zatím neproběhla. Suverénní cloudy Microsoftu podporované nejsou.
  - Nová schránka se uloží **vypnutá** a **Zapnout** ji zapne až po úspěšné zkoušce připojení. **Vyzkoušet připojení** (nejdéle asi 20 s, i pro neuloženou schránku) vypíše složky nebo srozumitelnou chybu, nikdy text serveru; každá zkouška je v auditu. **Stáhnout nyní** stáhne schránku do minuty při dalším běhu plánovače.
  - **Které zprávy:** všechny, které server do sledované složky doručil ode dne přidání schránky − 7 dní, přečtené i nepřečtené, každá jen jednou (evidence zpráv; po přečíslování složky na serveru i podle Message-ID). Po výpadku nebo vypnutí se dožene vše od této pevné meze.
  - **Co je příloha:** část s názvem souboru, nebo označená jako příloha (attachment) i bez názvu (dostane název `priloha-<n>`). Text zprávy, logo v podpisu (obrázek s `cid:`), pozvánka, elektronický podpis a vizitka se tiše vynechají; zpráva bez použitelné přílohy zůstane ve schránce beze změny. Přílohy přeposlaných zpráv (`message/rfc822`) do hloubky 10 dostanou odesílatele a předmět přeposlané zprávy a v detailu řádek „Přeposlal“. ZIP se nerozbaluje.
  - **Chybové položky:** nepřijatelná příloha (typ, velikost, podvržený typ, poškozená) a zpráva nad limit dají položku bez souboru s odesílatelem a předmětem (filtr Chyba, Neúspěšné položky v Importu, audit), bez Zopakovat.
  - **Po zpracování** se zpráva, ze které vznikla aspoň jedna položka, přesune do `Contexico/Processed` (s oddělovačem složek serveru; založí se sama, na serveru s osobními složkami jen pod `INBOX` jednou `INBOX.Contexico.Processed`), do zvolené složky, nebo se jen označí jako přečtená. Server bez příkazu MOVE zprávy jen označuje jako přečtené a nic neoznačí ke smazání.
  - **Pevné limity:** schránky každých 5 minut po jedné, běh nejvýš 240 s, nejvýš 50 nových zpráv za běh na schránku, příloha jako u nahrávání (výchozí 20 MB), zpráva na serveru asi 30 MB, 20 příloh, vnoření 10, spojení 30 s (Vyzkoušet 10 s).
- **Pravidla zatřídění: nové zdroje Odesílatel, Předmět a Schránka** (jen položky z e-mailu). Celá adresa najde jen přesně tuto adresu, `@acme.example` všechny adresy domény bez poddomén; výrazy se zavináčem se hledají jen v adrese, nikdy ve jménu odesílatele. Schránka se hledá v názvu i přihlašovacím jménu. Obrácená podmínka platí u souborů z adresáře, které odesílatele nemají. Nástroj Vyzkoušet má pole Odesílatel, Předmět a Schránka.
- **Příchozí:** štítek „E-mail: adresa · předmět“ (název schránky v popisku štítku) a v detailu řádky Odesílatel, Přeposlal, Předmět, Datum zprávy a Schránka, i po smazání schránky.
- **Stav systému a `contexico:doctor`:** řádek E-mailové schránky před řádkem Archiv, jen varování (chyba stahování, nečitelné heslo, nepovedená akce, server bez MOVE, tajemství Microsoft 365 do 30 dní), nikdy chyba, takže `contexico:doctor` kvůli schránce nekončí kódem 1; řádek „Poslední stažení e-mailu“.
- API pro správce: `GET`/`POST /api/admin/mail-accounts`, `GET`/`PUT`/`DELETE /api/admin/mail-accounts/{id}` (zapnutí a vypnutí přes `PUT`), `POST /api/admin/mail-accounts/test` a `POST /api/admin/mail-accounts/{id}/fetch` (202); uložení a Vyzkoušet pod limitem `USER_SECRETS_PER_MINUTE`. Zpětně kompatibilně: položky Příchozích mají klíč `source` (druh, odesílatel, předmět, datum, přeposlal, schránka), `GET /api/admin/inbox/status` nový klíč `active` a u neúspěšných položek `source`, `GET /api/admin/system-status` klíč `mail`. Audit `mailbox.created`, `mailbox.updated`, `mailbox.deleted`, `mailbox.tested` a `mailbox.fetch_requested` (jen čísla, kódy chyb a u zkoušky druh adresy, nikdy server, adresa, odesílatel ani předmět).
- **Externí API:** seznam a detail Příchozích mají nepovinné `source: {kind}` (`folder` nebo `mail`); odesílatel, předmět ani schránka se modulům nikdy nevracejí. Webhooky se nemění.
- Nové knihovny: `directorytree/imapengine` 1.27 (MIT) a jejích šest závislostí `zbateson/mail-mime-parser`, `zbateson/mb-wrapper`, `zbateson/stream-decorators` (BSD-2-Clause), `php-di/php-di`, `php-di/invoker` a `symfony/polyfill-iconv` (MIT). Pro testy devDependency `imapkit` 5.3.2 (MIT, testovací poštovní server pro e2e a scénáře) a jeho závislost `imap-handler` 1.4.0 (MIT).

### Změněno
- **Administrace → Import** má nadpis „Import do Příchozích“ a tři části: Sledovaný adresář, E-mailové schránky a Položky Příchozích. Počty a Neúspěšné položky platí pro oba zdroje; seznam má sloupec Zdroj a u položek z e-mailu odesílatele a předmět. Hláška vypnutého adresáře zní „Import z adresáře je vypnutý. …“ a bez adresáře i bez zapnuté schránky stránka napíše, že Příchozí nemají automatický vstup.
- Text prázdných Příchozích zmiňuje e-mailovou schránku. Kontrola archivu při vypnutém adresáři píše „Import z adresáře není zapnutý, originály se nekontrolovaly.“
- **Soukromí:** Contexico se spojuje ven i tehdy, když správce přidá e-mailovou schránku: k jejímu poštovnímu serveru a u Microsoft 365 k `login.microsoftonline.com` (README, Příručka správce, `SECURITY.md`).
- Zopakovat a obnova uvízlých položek skenem se týkají jen souborů ze sledovaného adresáře; položky z e-mailu dokončuje jen stahování jejich schránky.
- Interní (vývoj): hlídání odchozích spojení v testech kontroluje i `routes/` a `config/` a nová síťová volání (`stream_socket_server`, `socket_create`), knihovnu IMAP smí použít jen její jediný adaptér a přihlášení u Microsoftu jen jedna třída.

### Opraveno
- Interní (vývoj): popis třídy webhooků v kódu už netvrdí, že jsou jedinou odchozí cestou (od 0.12 to neplatilo). Chybu viditelnou uživateli tato verze neopravuje.

### Po aktualizaci
- `php artisan migrate --force` založí dvě nové tabulky (`mail_accounts`, `mail_messages`) a přidá do `inbox_items` sloupec `source_kind` s výchozí hodnotou `folder`, sedm prázdných sloupců údajů zprávy a index. Nic se nepřevádí; doklady, přílohy ani položky se nemění. Před aktualizací zálohujte databázi a `.env` s `APP_KEY`: od 0.30 chrání `APP_KEY` i hesla e-mailových schránek a tajemství klienta Microsoft 365.
- `composer install` nainstaluje sedm nových balíků; nové rozšíření PHP není potřeba.
- Stačí `php artisan queue:restart`. **Plánovač musí běžet**, protože stahuje e-mailové schránky. Dohled služeb, jednotky systemd ani programy supervisoru se nemění.
- Po aktualizaci žádná schránka není a nic se nestahuje, dokud ji správce nepřidá a nezapne. Postup pro Gmail, Seznam, vlastní server a Microsoft 365 je v Příručce správce, kapitola Import z e-mailu. Spojení se skutečným Microsoft 365 je neověřené.
- Přílohy z e-mailu mají jedinou kopii v úložišti příloh (archiv originálů jako u adresáře nemají), které už zálohujete.
- Integrátoři externího API: Příchozí mají nepovinné `source: {kind}` (`docs/modules.md`). Webhooky beze změny.
- V `.env` nepřibyla žádná proměnná; moduly a jejich manifesty se nemění. Postup je v Příručce správce, oddíl Aktualizace na 0.30.

## [0.29.0] - 2026-11-25

### Přidáno
- **Kontrola archivu** (`php artisan contexico:archive-check`): ověří, že ke každé příloze a položce Příchozích existuje soubor se správnou velikostí, najde osiřelé soubory starší než hodina, ztracené obrázky náhledů, chybějící originály v archivu příchozích a uvízlý text. Kontrola jen čte a hlásí; výsledky si pamatuje (posledních 30 kontrol, nejvýš 1 000 uložených nálezů na kontrolu, chyby mají přednost).
  - Bez voleb ověří i obsah (SHA-256) části souborů, vždy nejdéle neověřených, ve stejném množství jako noční kontrola (Automaticky tolik, aby se celý archiv prošel zhruba za měsíc, nejméně 2 GB, nebo pevný počet GB z Nastavení), `--full` ověří obsah všech, `--limit=N` nejvýš N GB (0 = bez ověřování obsahu), `--list-orphans` vypíše osiřelé soubory s velikostí a stářím jen v terminálu. Kód 0 i při varováních, 1 při chybě, 2 když už jiná kontrola běží.
  - `--quarantine` přesune osiřelé soubory starší než hodina do `_quarantine/RRRR-MM-DD/` uvnitř úložiště příloh (nejvýš 1 000 na běh, víc jen `--max=N`). Těsně před přesunem znovu ověří, že soubor nic nepoužívá; databázi nemění, nic nemaže. Karanténu smaže jen správce.
  - Nedostupné úložiště nebo nečitelná složka dají jeden souhrnný nález místo tisíců „soubor chybí“.
- **Noční kontrola archivu:** každou noc ve **03:30 v časovém pásmu serveru** (zjištěném z operačního systému, jinak UTC) proběhne lehká kontrola a ověření obsahu nejdéle neověřených souborů. Spouští ji plánovač a běží krátkými dávkami (asi 60 s) ve frontě příloh; vždy čeká nejvýš jedna dávka, takže nová příloha počká nejvýš na jednu dávku. Když server ve zvolený čas neběžel nebo běžela jiná kontrola, začne noční kontrola později, ale jen do 3 hodin po zvoleném čase (i přes půlnoc); za noc nejvýš jeden pokus. Po aktualizaci je zapnutá.
  - **Nastavení → Noční kontrola archivu** (pod Služby při startu): zapnuto, čas (s pásmem serveru) a „Ověřit obsahu za noc: Automaticky (podle archivu: N GB)“ nebo pevně 1–1000 GB. Ukládá se hned po změně, změny jsou v auditu.
- **Stav systému → Kontrola archivu:** poslední a příští kontrola, průběh běžící kontroly, chyby a varování s odkazem na doklad, osiřelé soubory jen jako počet a velikost, počet problémů s textem s odkazem na Indexaci a tlačítko **Spustit úplnou kontrolu** (s potvrzením).
- API pro správce: `GET /api/admin/archive-check` (průběh, poslední výsledek, nálezy po stránkách bez klíčů úložiště a cest, počty uvízlých textů, nastavení), `POST /api/admin/archive-check/run` (202, 409 když kontrola běží), `POST /api/admin/archive-check/thumbnails` (202 `{queued, remaining}`, 409 `queue_busy` nebo `thumbnails_off`), `GET`/`PUT /api/admin/archive-check/settings`, `POST /api/admin/indexing/requeue-stuck` (202 `{queued: {attachments, inbox_items}, remaining}`); zpětně kompatibilně `GET /api/admin/indexing` nové klíče `stuck` a `retryable` a `GET /api/admin/system-status` nový klíč `archive` (stav, čas poslední kontroly, počty chyb a varování). Audit `system.archive_check_requested`, `system.archive_thumbnails_requested` a `indexing.stuck_requeued` (jen druh a počty).
- **Indexace → Uvízlé a nezpracované:** počty příloh a položek Příchozích, jejichž text se zpracovává déle než hodinu, čeká déle než hodinu ve frontě, ve které nečeká žádná úloha příloh (čekající dávka kontroly archivu se nepočítá), nebo typ s textem nemá záznam textu vůbec (jen aktivní přílohy a nové položky Příchozích). Tlačítko **Znovu zařadit uvízlé a nezpracované přílohy** (s potvrzením, nejvýš 500 na kliknutí, zbytek se ukáže jako „zbývá“) je vrátí do fronty; položky Příchozích dostanou po novém textu běžný návrh zatřídění, ale nikomu se nepřiřadí. V terminálu totéž bez stropu `php artisan contexico:index-files --stuck`.
  - Oprava zruší pojistku proti dvojímu zpracování jen u příloh, které právě zařazuje (pojistka mohla po ručním vyčištění fronty opravu až 24 hodin tiše zahodit).
- **Stav systému → Doplnit chybějící náhledy:** zařadí vytvoření náhledů podporovaných příloh a nezatříděných položek, které náhled nemají nebo jim zmizel obrázek (nejvýš 500 na kliknutí, jen když ve frontě příloh nic nečeká; při vypnutých náhledech to tlačítko oznámí).
- **Kontrola systému → Archiv:** nový poslední řádek v `contexico:doctor` a ve Stavu systému podle poslední dokončené kontroly: chyba (soubor chybí, jiná velikost nebo obsah, nejde přečíst, úložiště příloh nedostupné; `contexico:doctor` pak skončí kódem 1), varování (osiřelé soubory, ztracený náhled, chybějící originál nezatříděné položky nebo nedostupný archiv příchozích, uvízlý nebo nezpracovaný text, nedoběhlá kontrola), jinak v pořádku; dokud kontrola neběžela, je řádek v pořádku a `contexico:install` kvůli němu nikdy nezastaví.
- **Chybějící soubor přílohy má vlastní hlášku:** když soubor přílohy dokladu nebo položky Příchozích v úložišti chybí, stažení (v detailu, v liště náhledu i z karty dokladu na nástěnce a v seznamu) a náhled ukážou „Soubor přílohy v úložišti chybí. Obraťte se na správce.“ (anglicky “The attachment file is missing from the storage. Please contact your administrator.”) místo surové odpovědi serveru. Stránka se na hlášku posune. Skutečný výpadek úložiště dál hlásí „Úložiště souborů je dočasně nedostupné.“
  - Nečitelná složka, nečitelný nebo odpojený kořen úložiště se hlásí jako výpadek, ne jako chybějící soubor.
  - Chybějící soubor se nezapisuje do logu při každém kliknutí (výpadek úložiště ano).
- **Text přílohy bez souboru:** zpracování textu přílohy nebo položky Příchozích, jejíž soubor chybí, skončí hned při prvním pokusu jako „Chyba: soubor v úložišti chybí“ (dřív tři pokusy a „neočekávaná chyba“). Indexace u takové chyby ukáže odkaz Kontrola archivu.

### Změněno
- **Fronta příloh nese i dávky kontroly archivu.** Řádek Přílohy v sekci Fronty je počítá (běžně nejvýš jedna čekající a jedna zpracovávaná dávka). Čas „poslední začala“ zapisují jen úlohy příloh, takže běžící kontrola nezakryje stojící frontu příloh a varování „Fronta příloh stojí“ funguje dál.
- **„Zopakovat neúspěšné“ a `contexico:index-files` přeskočí přílohy, jejichž soubor chybí**, takže limit 500 na kliknutí berou jen chyby, které opakování může opravit. Tlačítko je neaktivní, když nic jiného k opakování nezbývá, a nápověda řekne proč. Po obnově souboru ze zálohy je zařadí `php artisan contexico:index-files --missing`; příkaz vypíše, kolik příloh bez souboru přeskočil.
- **API:** stažení chybějícího souboru (`GET`/`HEAD /api/documents/{id}/files/{fileId}`, soubor položky Příchozích `/api/inbox/{id}/file`) odpoví **410** `{"message": "The stored file is missing.", "code": "file_missing"}` místo 503; `HEAD` bez těla a bez auditu. Výpadek úložiště zůstává 503.
- **Externí API:** chybějící soubor při stažení vrátí **410** s kódem `file_missing` ve standardní obálce `{"error": {"code", "message"}}`; výpadek úložiště vrací na každé trase (i při nahrání souboru) 503 s kódem `storage_unavailable` ve standardní obálce (dřív `{"message": …}` bez obálky).
- Symfony 7.4.24 (`http-kernel`, `http-foundation`, `routing`, `mailer`; bezpečnostní opravy CVE-2026-133743, CVE-2026-133746, CVE-2026-133751, CVE-2026-133754 a CVE-2026-133755).

### Opraveno
- **Úklid scénářů už nemaže originály cizích položek Příchozích:** dřív smazal celé `_zpracovano` a `_odmitnuto` scénářového adresáře včetně originálů položek, které zadal člověk; nově maže jen originály položek, které sám odstraňuje, a s nimi i jejich nálezy kontroly archivu.
- **Testy už nezapisují do úložiště dokladů:** sada testů (PHPUnit) dostává pro každý test prázdné dočasné úložiště dokladů. Dřív jeden běh testů přidal do `storage/app/documents` instance, na které běžel, asi 800–1 100 malých souborů, které pak nesly i zálohy.

### Po aktualizaci
- `php artisan migrate --force` založí dvě nové tabulky (`archive_check_runs`, `archive_check_findings`), přidá do `document_files` a `inbox_items` prázdný sloupec `verified_at` a index na `inbox_items.storage_key`. Doklady, přílohy ani položky se nemění; před aktualizací zálohujte databázi.
- Stačí `php artisan queue:restart`. Dohled služeb restart nepotřebuje, jednotky systemd ani programy supervisoru se nemění.
- **Noční kontrola archivu je zapnutá** (03:30 v časovém pásmu serveru). První noc projde lehkou kontrolou celý archiv a ověří obsah prvních souborů do nočního množství; obsah celého archivu se projde zhruba za měsíc. Vypnout ji nebo změnit čas a množství jde v **Administrace → Nastavení → Noční kontrola archivu**. Stav hned po aktualizaci ukáže `php artisan contexico:archive-check --limit=0` (spusťte ho pod uživatelem webového serveru a fronty).
- První kontrola může ukázat osiřelé soubory (po dřívější obnově, ruční kopii do úložiště nebo testech spuštěných proti instanci). Nejdřív `--list-orphans`, po záloze `--quarantine --max=3` na zkoušku, potom zbytek. Postup je v Příručce správce, kapitola Kontrola archivu.
- `contexico:doctor` skončí kódem 1, když poslední kontrola archivu najde chybu souboru. Hlídáte-li server tímto kódem, počítejte s tím.
- Do záloh přidejte adresář miniatur `storage/app/thumbnails` (`THUMBNAILS_STORAGE_ROOT`). Po obnově bez něj ukáže kontrola u každé přílohy s náhledem „Chybí obrázek náhledu“; náhledy vytvoří `php artisan contexico:thumbnails --missing`. Po obnově ze zálohy spusťte `php artisan contexico:archive-check --full`.
- Integrátoři externího API: stažení chybějícího souboru vrací 410 `file_missing` ve standardní obálce (dřív 503) a výpadek úložiště 503 `storage_unavailable` ve standardní obálce na každé trase (dřív bez obálky) — `docs/modules.md`.
- V `.env` nepřibyla žádná proměnná; moduly a jejich manifesty se nemění. Postup je v Příručce správce, oddíl Aktualizace na 0.29.

## [0.28.0] - 2026-11-23

### Přidáno
- **Dvě fronty — lehké úlohy a přílohy:** text, OCR a náhledy příloh a položek Příchozích (i text dokumentů Office) mají vlastní frontu `extraction` s vlastními workery. Velká dávka skenů tak nezdrží ruční sken Příchozích („Skenovat nyní“), „Znovu navrhnout“ u položky, která už text má, Propojení po uložení dokladu, přepočet návrhů, webhooky ani tep fronty — běží hned ve frontě `default` s vlastním workerem.
  - Text, OCR a náhled **nových** příloh se řadí za dávku podle pořadí; víc workerů příloh dávku zkrátí, pořadí nezmění. Návrh zatřídění nové položky Příchozích čeká na její text.
  - Dlouhé přepočty mezi lehkými úlohami (Propojení u typu, kontrola vazeb, obchodní partneři) zdrží ostatní lehké úlohy jako dřív.
- **Souběžně zpracovávané přílohy:** v Administrace → Nastavení → Služby při startu má řádek Fronta úloh rozbalovací seznam **Automaticky (podle serveru: N)** nebo pevně 1–4. Volba se uloží hned po výběru, zapíše se do auditu a platí za běhu: nový worker naběhne do 5 s, přebytečný dokončí rozpracovanou přílohu a skončí — nic se nezabíjí a nic se nezpracuje dvakrát. Stav řádku ukazuje „běží: lehké úlohy 1, přílohy 2“ a chyby workerů příloh.
  - **Automaticky** = menší z (polovina procesorů, celé GB dostupné paměti), vždy 1–4; procesory i paměť s limity kontejneru (cgroup v2). Spočítá se jednou při startu dohledu služeb a nekolísá s pamětí za běhu.
  - Pod systemd nebo supervisorem se volba uloží a Nastavení připomene, že workery příloh se nastavují tam (stejné číslo zvolte i v Nastavení).
- **Dohled služeb** (`contexico:services`) spouští k Frontě úloh jeden worker lehkých úloh a podle volby 1–4 workery příloh (logy `storage/logs/service-queue-extraction-N.log`). Ručně spuštěný worker se podruhé nespouští, posuzuje se každý proces zvlášť.
- **Stav systému → Fronty:** „Lehké úlohy — čeká N, zpracovává se M“ a „Přílohy (text, OCR, náhledy) — čeká N, zpracovává se M, nejdéle čeká X min, poslední začala HH:MM“. Úloha workeru, který spadl, se počítá jako čekající. Jen počty a časy, žádné názvy souborů.
- **Dvě nové kontroly** ve Stavu systému a v `contexico:doctor`, obě nanejvýš varování (`contexico:install` kvůli nim nezastaví):
  - **Fronta příloh stojí** — úloha příloh čeká déle než 10 minut a zároveň žádná nezačala posledních 10 minut, tedy frontu příloh nikdo nebere. Velká dávka, na které workery pracují, varování nespustí. Rada jmenuje workery příloh a restart dohledu.
  - **Dohled služeb běží se starší verzí** — po aktualizaci bez restartu dohledu; stejné varování ukáže Nastavení → Služby při startu.
- API (zpětně kompatibilně): `PUT /api/admin/services/queue` přijme `extraction_workers` (`"auto"` nebo celé číslo 1–4, samo i spolu s `enabled`; jiná hodnota nebo jiná služba 422), `GET /api/admin/services` nese u fronty objekt `extraction` (`setting`, `automatic`, `automatic_source`, `effective`, `max`, `running`, `stopping`, `error`) a u dohledu `generation` a `outdated`, `GET /api/admin/system-status` nový klíč `queues`.

### Změněno
- **Web má přednost před prací na pozadí:** workery fronty si při startu sníží prioritu (`nice 5`), `pdftotext`, `pdftoppm`, `tesseract` a `convert` běží ještě o 10 níž (jako čtečka Office od 0.27) a OCR a náhledy obrázků s jedním vláknem OpenMP. Jedno vlákno je na stránku stejně rychlé a spálí asi třetinu procesoru; dva workery bez omezení vláken byly pomalejší než jeden. Měřeno na vývojovém stroji (4 vlákna, 20 jednostránkových skenů): 1 worker 31,5 s, 2 workery 16,4 s, 2 workery bez omezení vláken 55,8 s; web během dávky odpovídal stejně rychle jako v klidu.
- **`retry_after` je 400 s místo 90 s** (počítá se z `EXTRACTION_TIMEOUT_SECONDS` a `THUMBNAILS_TIMEOUT_SECONDS`, `DB_QUEUE_RETRY_AFTER` ho dál přebije): úloha přerušená pádem workeru se vrátí do fronty až asi po 7 minutách, zato druhý worker nikdy nepřevezme OCR, které ještě běží.
- **„Zopakovat neúspěšné úlohy“** vrací úlohy textu, OCR a náhledů vždy do fronty příloh, i když selhaly ve frontě `default`.
- **`DB_QUEUE` se už nečte:** fronta databázového spojení je vždy `default` (jiná hodnota by lehké úlohy poslala do fronty, kterou žádný worker nečte).
- Vypnutí služby a zastavení dohledu služeb pošle signál TERM všem procesům najednou a čeká společně nejvýš 10 s (dřív postupně až 10 s na každou službu).
- Vzorové jednotky systemd v Příručce správce: `contexico-queue` s `--queue=default`, nová šablona `contexico-extraction@.service`, obě s `KillMode=mixed` (zastavení nepřeruší rozpracované OCR), `TimeoutStopSec=340` a `CPUWeight=20`; supervisor nový program `contexico-extraction` s `numprocs`. `composer dev` spouští `queue:listen --queue=default,extraction`.
- Rady ve Stavu systému (tep fronty), v `contexico:install` a na stránce Import jmenují i workery příloh.

### Opraveno
- **Data dokladu pro hledání podle data se při souběžném uložení ztrácela.** Když se doklad ukládal na webu (např. přejmenování na název s datem) ve stejné chvíli, kdy fronta ukládala text jeho přílohy, ztratilo se datum z nového názvu (ověřeno: 7 z 20 souběžných běhů), nebo webové uložení skončilo deadlockem (10 z 20). Dvě přílohy jednoho dokladu uložené najednou ztratily datum první přílohy nebo skončily deadlockem ve 40 ze 40 souběžných běhů; po deadlocku se OCR opakovalo. Data dokladu se teď přepočítávají až po potvrzení uložení, ve vlastní transakci se zámkem dokladu, a zapisují se jen změněná data po jednom podle primárního klíče — souběžná uložení žádné datum neztratí a ani přepočty dvou různých dokladů najednou (hromadné nahrání, přejmenování dvou dokladů) neskončí deadlockem. Cena: spadne-li server právě mezi uložením a přepočtem, zůstanou data dokladu zastaralá do jeho dalšího uložení nebo do `php artisan contexico:index-files --dates`.
- **Dvojí zpracování dlouhé úlohy:** s `retry_after` 90 s by druhý worker převzal OCR delší než 90 s a zpracoval ho podruhé (ověřeno spuštěním); se 400 s se úloha zpracuje jednou.
- **Tep fronty se za dávkou skenů nezdrží:** dřív čekal za všemi úlohami OCR dávky (20 jednostránkových skenů: 38 s), teď nejvýš pár sekund.

### Po aktualizaci
- `php artisan migrate --force` sama přesune úlohy příloh, které čekají ve frontě, do nové fronty příloh; na prázdnou frontu čekat nemusíte. Tabulky se nemění.
- **`php artisan queue:restart` nestačí** — starý worker by se spustil znovu starým příkazem a přílohy by zůstaly „Ve frontě“:
  - Vestavěné služby: restartujte dohled služeb — restart serveru, nebo `kill -TERM` procesu `contexico:services`, **počkat, až proces skončí** (jinak nový dohled narazí na zámek a hned skončí), a znovu `php artisan contexico:services` na pozadí.
  - systemd: upravte `contexico-queue` (`--queue=default --name=default`, `KillMode=mixed`, `TimeoutStopSec=340`), přidejte šablonu `contexico-extraction@.service`, `systemctl daemon-reload`, `systemctl restart contexico-queue` a `systemctl enable --now contexico-extraction@1`.
  - supervisor: upravte `contexico-queue`, přidejte program `contexico-extraction`, `supervisorctl reread` a `supervisorctl update`.
  - Pod systemd a supervisorem zvolte v Nastavení → Služby při startu stejný počet workerů příloh. Postup je v Příručce správce, oddíl Aktualizace na 0.28.
- Ve Stavu systému zkontrolujte sekci Fronty a že kontroly Fronta příloh a Dohled služeb nevarují.
- Výchozí počet workerů příloh je Automaticky (1–4 podle serveru): pod vestavěnými službami běží o jeden až čtyři procesy víc (nečinný worker asi 58 MB). Na malém serveru zvolte pevně 1.
- Máte-li v `.env` `DB_QUEUE`, smažte ho (už se nečte). Máte-li `DB_QUEUE_RETRY_AFTER`, smažte ho, nebo ho nastavte nad 400.
- Nepovinně jednou `php artisan contexico:index-files --dates` — doplní data, o která souběžné uložení před 0.28 vzácně připravilo doklady (idempotentní, bez výpadku).
- S `EXTRACTION_TIMEOUT_SECONDS` nad zhruba 570 s se může varování „Fronta příloh stojí“ na chvíli ukázat i během velmi dlouhého skenu. Úlohu přílohy, kterou při aktualizaci zpracovával starý worker a kterou restart přeruší, jednou zpracuje worker lehkých úloh.
- V `.env` nepřibyla žádná proměnná; moduly a jejich manifesty se nemění.

## [0.27.0] - 2026-11-22

### Přidáno
- **Text dokumentů Office a LibreOffice:** přílohy a příchozí položky **DOCX, XLSX, PPTX** (Word, Excel, PowerPoint) a **ODT, ODS, ODP** (LibreOffice) mají text jako PDF. Najdou se podle slova uvnitř, česky i anglicky, s „Nalezeno v“ a úryvkem; s jejich textem pracují pravidla zatřídění a pro hodnoty polí v Příchozích, čtení IČO a DIČ (obchodní partneři), Propojení dokladů, data dokladu, AI u dokladu a AI modul.
  - Z Wordu a ODT se čte tělo s tabulkami a textovými poli, záhlaví a zápatí, poznámky pod čarou a vysvětlivky; sledované změny jako po jejich přijetí, u polí jen zobrazená hodnota, bez komentářů. Z Excelu a ODS všechny listy včetně skrytých s názvem listu, u vzorců poslední spočítaná hodnota, datum jako `2026-10-17` a čas jako `14:30`, čísla z Excelu tak, jak jsou uložená (`1250.5`), z ODS tak, jak je tabulka zobrazuje (`1 250,50 Kč`); bez komentářů, grafů, pravdivostních a chybových hodnot. Z PowerPointu a ODP snímky včetně skrytých s poznámkami řečníka, bez předloh, grafů a SmartArtu.
  - Řádek tabulky je jeden řádek textu a buňky dělí tři mezery, takže hodnotu vedle popisku čtou pravidla i čtení IČO jako u PDF.
  - Text čte Contexico samo na serveru (rozšíření PHP `zip` a `xmlreader`), bez převodu do jiného formátu a bez sítě, v samostatném podprocesu s limitem paměti (`prlimit`), času (120 s) a velikosti (10 000 položek, 100 MB rozbaleného obsahu, poměr komprese, 1 000 000 buněk). Obří nebo podvržený soubor skončí „soubor je příliš velký nebo složitý na přečtení“ bez opakování a frontu nezablokuje. Text delší než `EXTRACTION_MAX_TEXT_BYTES` se zkrátí s poznámkou „text byl zkrácen“.
- **Nové typy příloh PPTX, ODT, ODS a ODP** (i v importu z adresáře) a ikona prezentace u PPTX a ODP. Miniaturu ani náhled obsahu soubory Office nemají.
- **Rozpoznání podle obsahu:** skutečné soubory Office, které rozpoznání typu dřív nepoznalo (například z Wordu pro Mac nebo ODS s jiným pořadím položek), se nahrají se správným typem. Obyčejný ZIP přejmenovaný na `.docx` se dál odmítne.
- **`php artisan contexico:index-files --skipped`** doplní text příloh Office nahraných před 0.27 a položek Příchozích ve stavu Nová a vypíše oba počty; `--limit=N` vezme nejvýš N záznamů, nejdřív přílohy. Bez `--skipped` se příkaz chová jako dřív.
- **Diagnostika:** Stav systému a `contexico:doctor` varují, když PHP webového serveru nebo příkazové řádky chybí rozšíření `zip` nebo `xmlreader` (rada jmenuje `php8.3-zip`; `contexico:install` kvůli tomu nezastaví) a když pro čtení textu Office chybí `prlimit`. Administrace → Indexace ověří PHP, které text Office čte, a ukáže poznámku s počtem souborů, které čekají na doplnění, a s příkazem.
- Nová nepovinná proměnná `.env` `PHP_CLI_BIN` — PHP, které čte text Office (pro servery s více verzemi PHP).
- API (zpětně kompatibilně): `text_method` přílohy má novou hodnotu `office`, `GET /api/admin/indexing` nový klíč `office` (`available`, `problem`, `skipped`), přílohy a položky nové hodnoty `mime_type`. Modul s oprávněním `inbox:text` dostane i text položek Office.

### Změněno
- **Zaheslované a staré soubory Office:** `.docx`, `.xlsx` a `.pptx` chráněné heslem a staré soubory `.doc`, `.xls` a `.ppt` přejmenované na novou příponu se odmítnou hláškou „Soubor je chráněný heslem, nebo je ve starém formátu Office (.doc, .xls, .ppt). Uložte ho bez hesla jako .docx, .xlsx nebo .pptx, případně jako PDF.“ (dřív „Obsah souboru neodpovídá jeho příponě.“), v importu stejnou hláškou s kódem `protected_or_legacy` (dřív „Nepovolený typ souboru“). Soubory s příponou `.doc`, `.xls` a `.ppt` dostanou dál „Tento typ souboru není povolen.“ Zaheslovaný ODT, ODS nebo ODP se nahraje, jeho text skončí chybou „soubor je chráněn heslem“.
- **Výchozí `DOCUMENTS_ALLOWED_TYPES`** je `pdf,docx,xlsx,pptx,odt,ods,odp,png,jpg,txt` (dřív `pdf,docx,xlsx,png,jpg,txt`).
- **DOCX a XLSX v pravidlech, hledání a u obchodních partnerů:** obrácená podmínka pravidla na text („neobsahuje“) u položek DOCX a XLSX v Příchozích dřív platila vždy, protože neměly text; nově se vyhodnotí nad skutečným textem. Doklady s přílohami DOCX a XLSX se nově objeví ve výsledcích hledání, v Propojení a u obchodních partnerů (IČO a DIČ z dokumentu Word) a dostanou data dokladu z textu.
- Text chyby `too_large` je obecný: „soubor je příliš velký nebo složitý na přečtení“ (dřív „obrázek je příliš velký“), platí pro obrázky i Office.
- Chybějící `prlimit` je ve Stavu systému varováním i při vypnutých miniaturách (čtení textu Office); se zapnutými miniaturami jsou varování dvě.

### Opraveno
- **Data dokladu z textu s mnoha daty** (týká se i PDF): hledání dat zpomalovalo se čtvercem jejich počtu — 8 000 dat trvalo 27 s a export s desítkami tisíc dat by úloha fronty nestihla a skončila by chybou. Teď 8 000 dat 0,26 s a 20 000 dat 0,42 s se stejným výsledkem (měřeno na vývojovém stroji).
- **Čísla dokladů pro Propojení z dlouhého textu s popiskem v každém řádku** (týká se i PDF): 2 MB textu trvaly přes 330 s, úloha by spadla a třikrát se opakovala; teď 3,7 s se stejným výsledkem.
- **Popisek uvnitř delšího popisku při čtení čísel pro Propojení:** druhá kontrola porovnávala každý nalezený popisek s každým (256 KB textu 3,9 s, 2 MB odhadem přes 4 minuty); teď jedním průchodem — celé čtení čísel z 2 MB textu s popiskem v každém řádku trvá 6,7 s se stejným výsledkem.
- **Asistent filtrů v seznamu Dokumenty:** tlačítka Použít filtry a Zahodit u návrhu jsou nedostupná, dokud se návrh nedoplní o pole typu dokladu. Rychlý klik dřív načetl seznam bez podmínek polí (například bez „Úhrada: zaplaceno“) a Zahodit nechal podmínku pole skrytou ve formuláři, takže se použila při dalším Filtrovat.

### Po aktualizaci
- Nainstalujte `php8.3-zip` (rozšíření `xmlreader` je v `php8.3-xml`) a restartujte PHP-FPM a frontu (`php artisan queue:restart`). Ve Stavu systému a v Indexaci zkontrolujte, že varování o rozšířeních pro text Office zmizelo; na serveru s více verzemi PHP nastavte `PHP_CLI_BIN`. Migrace nejsou potřeba.
- Máte-li v `.env` řádek `DOCUMENTS_ALLOWED_TYPES`, doplňte do něj `pptx,odt,ods,odp`, nebo řádek smažte — jinak se nové typy nepřijmou.
- **Text starších příloh DOCX a XLSX a položek Příchozích ve stavu Nová se sám nedoplní:** po záloze spusťte `php artisan contexico:index-files --skipped --limit=3`, výsledek zkontrolujte v Indexaci a potom `php artisan contexico:index-files --skipped`. Se zapnutým AI modulem jde text doplněných položek Příchozích modelu (zpracuje je jako nové; s cloudovým modelem text odejde poskytovateli a stojí tokeny) a každá doplněná příloha pošle modulům s oprávněním `documents:read` webhook `file.text_extracted` (jen čísla dokladu a přílohy).
- Projděte pravidla s obrácenou podmínkou na text; doklady s DOCX a XLSX se po doplnění objeví v hledání, v Propojení a u obchodních partnerů.
- Soubory, které import dřív odmítl, se samy nevrátí: přesuňte je z `_odmitnuto` zpět do sledovaného adresáře a přejmenujte na původní název. Postup je v Příručce správce, oddíl Aktualizace na 0.27.

## [0.26.0] - 2026-11-21

### Přidáno
- **Moje filtry:** v seznamu Dokumenty (i v typu nebo skupině z menu) nastavíte filtry a hledaný text, kliknete na **Uložit tento filtr** a filtr pojmenujete. Uložený filtr najdete v menu pod Dokumenty v bloku **Moje filtry** a otevřete ho jedním kliknutím, i na jiném počítači. Filtr je osobní — vidí ho jen ten, kdo ho uložil — a ukládá jen podmínky, ne výsledky: každý uvidí jen doklady, které smí vidět.
  - Ukládá se i hledaný text s volbami Hledat doslovně a Hledat jen a řazení výsledků hledání. Období jako „tento měsíc“ se uloží slovem a při otevření se dopočítá. Neukládá se „Související s dokladem“, souvislost s dokladem z hledání v hlavičce ani „vytvořeno po“.
  - Otevřený filtr má lištu s názvem a tlačítky **Uložit změny**, **Uložit jako nový**, **Přejmenovat** a **Smazat**; když se seznam od uloženého filtru liší, ukáže „neuložené změny“. Pořadí filtrů změníte v dialogu **Spravovat filtry**.
  - Když část filtru přestane platit (smazaná skupina, partner, kterého už nevidíte, pole nebo volba, kterou typ nemá, typ, který vaše role nemá), seznam se nespustí a podmínka se ukáže jako přeškrtnutý štítek s vysvětlením; po jeho odebrání se seznam spustí.
  - Nejvýš 30 filtrů na uživatele; název do 60 znaků, u jednoho uživatele jedinečný bez ohledu na velikost písmen a diakritiku.
- API: `GET|POST /api/document-filters`, `GET|PUT|DELETE /api/document-filters/{id}`, `POST /api/document-filters/reorder`; `/api/me` vrací v `meta.document_filters` seznam vlastních filtrů.

### Změněno
- Nová tabulka `document_filters` (migrace) — před aktualizací zálohujte databázi.

## [0.25.0] - 2026-11-20

### Přidáno
- **AI u dokladu** (AI modul, ve výchozím stavu vypnuto; správce ho zapne přepínačem **AI u dokladu** v Nastavení AI modulu): v detailu dokladu tlačítko **Shrnout pomocí AI** a panel **Otázky k dokladu**. AI pracuje jen s jedním otevřeným dokladem — s jeho údaji a textem aktivních příloh, nikdy s komentáři ze schvalování, historií, propojenými ani jinými doklady.
  - **Souhrn:** autor nebo správce nechá AI navrhnout souhrn (i u schváleného dokladu nebo ve schvalování), návrh uloží, nebo zahodí; uložený souhrn se dál hledá jako dřív. Bez čitelného textu příloh je tlačítko nedostupné s důvodem.
  - **Otázky:** ptát se smí každý, kdo doklad vidí („Jaká je výpovědní lhůta?“, „Vysvětli mi bod 4.2“). Odpověď je v jazyce otázky a cituje doslovný úryvek z přílohy; kliknutí na citaci otevře náhled přílohy. Contexico každou citaci ověří v textu přílohy a neověřenou zahodí. Když odpověď v dokladu není, panel to řekne („V dokladu to není.“, u dlouhého dokladu „V části dokladu, kterou AI viděla, to není.“).
  - U dlouhého dokladu dostane AI části, které nejlépe odpovídají otázce (i podle čísla článku, paragrafu nebo data), do limitu, který nastaví správce; odpověď vždy upozorní, že AI neviděla celý doklad.
  - Pod každou odpovědí je vidět, kdo text zpracoval (model ve vaší síti, server mimo vaši síť, poskytovatel AI v cloudu). Rozhovor je jen v otevřené stránce — po obnovení zmizí, nic se neukládá. Dotaz jde zrušit; čeká se nejvýš 60 s.
- Vyloučená oddělení a typy dokumentů v nastavení AI modulu jsou pro AI u dokladu skutečný filtr: jejich doklady nemají tlačítka AI a modelu se nic nepošle.
- Každý pokus o odeslání dokladu AI se zapíše do auditu (bez textu otázky a odpovědi); záznam vidí jen správce v Auditu a v auditu dokladu, v historii dokladu není.
- API: `POST /api/documents/{id}/summary-proposal`, `POST /api/documents/{id}/questions`, `PUT /api/documents/{id}/summary`; limit 10 dotazů na AI za minutu na uživatele (`DOCUMENT_ASSISTANT_PER_MINUTE`). Schopnost modulu `document_assistant` a trasa modulu `POST /document-assistant` (popis v `docs/modules.md`).

### Změněno
- Text dokladu jde na AI modul mimo vaši síť jen přes https.
- Souhrny navržené AI u Příchozích zachovají znaky „<“ a „>“ (dřív se s nimi mohl ztratit kus textu, např. „<30 dnů nebo >60 dnů“).
- Nápovědy AI modulu (vyloučená oddělení a typy, potvrzení cloudu, popis modulu) a varování při startu modulu popisují i AI u dokladu.

## [0.24.1] - 2026-11-19

### Změněno
- **Seznam Dokumenty už nemá vlastní pole hledání, hledá se polem v hlavičce** — ve všech seznamech, i když je otevřete z typu nebo skupiny v menu (Faktury, Smlouvy, Objednávky…). Na stránce seznamu pole v hlavičce hledá přímo v otevřeném seznamu: bez načtení stránky, se všemi jeho filtry (typ, skupina, oddělení, stav, Další filtry). Pole ukazuje hledaný text seznamu i po obnovení stránky a po návratu tlačítkem Zpět; křížek v poli smaže jen text, prázdné pole hledání zruší a **Zrušit filtry** smaže text i v hlavičce. Zaškrtávátko **Hledat doslovně** a nápověda k hledání jsou nad seznamem, dokud je zadaný text. Na ostatních stránkách pole v hlavičce vede do seznamu jako dřív (z detailu dokladu s ním jako souvislostí).
- V úzkém okně (do 800 px) má pole hledání v hlavičce vlastní řádek přes celou šířku, takže se do něj dá psát i na malé obrazovce.

## [0.24.0] - 2026-11-19

### Přidáno
- **Hledání přímo v seznamu Dokumenty:** nad seznamem je pole **Hledat** — i když seznam otevřete z typu nebo skupiny v menu. Pro hledání platí všechny filtry seznamu (typ, skupina, oddělení, stav, autor, Propojení, obchodní partner, datum založení a hodnoty polí). Každý řádek (v tabulce i v kartách) ukáže **Nalezeno v** s úryvkem a zvýrazněnými slovy; nad výsledky je počet nalezených a nabídka **Řadit** (Podle shody, Nejnovější, Nejstarší). Hledaný text je v adrese stránky, takže jde uložit do záložky.
- Slovo typu dokumentu v textu („smlouvy Netkraj“) dá štítek typu jako dřív; ve skupině z menu se čtou jen typy skupiny a v seznamu jednoho typu se slova typu nečtou. Bloky **Propojené s** a **Nalezeno přes souvislost** jsou pod výsledky a platí pro ně filtry seznamu.
- Pole hledání v hlavičce vede do seznamu (z detailu dokladu s ním jako souvislostí), **Najít související** otevře seznam propojených dokladů a text se pak hledá jen mezi nimi. Když doklad souvislosti mezitím zmizel, seznam to oznámí a hledá v celém archivu.
- API seznamu dokladů (zpětně kompatibilně): hledaný text `q` v `GET /api/documents` se všemi filtry seznamu a s volbami `literal`, `only_type` a `context_document`; řádky nesou `matched_in` a `snippet`, odpověď s textem i bloky `linked`, `context`, `context_needed`, `searched_text`, `type_chips`, `type_offers` a `found_through` jako `/api/search`. Bez `sort` jsou výsledky podle shody, se `sort` podle zvoleného sloupce. Dotaz s textem má limit 60 hledání za minutu na uživatele (`SEARCH_PER_MINUTE`, vlastní počítadlo). `/api/search` a externí `/api/ext/v1/search` se nemění.

### Změněno
- Samostatná stránka **Hledání** a její položka v menu zanikly. Staré odkazy a záložky `/search?…` vedou do seznamu Dokumenty se stejným hledáním (text, typ, oddělení, stav, Hledat doslovně, Hledat jen, souvislost, stránka).
- **Zrušit filtry** v seznamu smaže i hledaný text; křížek v poli Hledat smaže jen text.

### Opraveno
- Filtr **Propojení** v seznamu Dokumenty (s propojením, bez propojení, ke kontrole) byl na velkém archivu pomalý: na 10 000 dokladech trval 15 s, teď 60 ms se stejným výsledkem.
- Stránka **Moduly** se v úzkém okně (1024 px) už vodorovně neposouvá, když má modul dlouhý stav (například „Needs approval“ v angličtině).

## [0.23.0] - 2026-11-18

### Přidáno
- **Filtry seznamu Dokumenty:** tlačítko **Další filtry** s panelem — datum založení (Tento měsíc, Minulý měsíc, Toto čtvrtletí, Letos nebo vlastní rozsah od–do), obchodní partner s našeptávačem i volba **Bez obchodního partnera** a hodnoty polí vybraného typu podle datového typu: datum (předvolby nebo od–do), číslo a částka od–do (částka v jedné měně, bez přepočtu; samotná měna je také filtr), výběr a text („obsahuje slova“ nebo „je přesně“). Filtr pole platí jen pro verze typu, kde má pole stejný datový typ; chybné uložené hodnoty nevyhoví a seznam nespadne. Dny se počítají v časovém pásmu prohlížeče.
- Každý filtr panelu má nad seznamem **štítek s křížkem**; filtry jsou v **adrese stránky**, takže je jde uložit do záložek a obnovení stránky ani Zpět o ně nepřijdou. **Tlačítko Zpět v detailu dokladu** se vrátí na seznam s posledními filtry. Prázdný výsledek s filtry má vlastní hlášku a tlačítko **Zrušit všechny filtry**.
- **Asistent filtrů** (AI modul, ve výchozím stavu vypnutý; správce ho zapne přepínačem **Asistent filtrů** v Nastavení AI modulu): uživatel popíše, co hledá, a model navrhne filtry, které stránka předvyplní s označením **Návrh asistenta**; použijí se až tlačítkem **Použít filtry**, **Zahodit** vrátí předchozí stav. Modelu jde jen otázka a seznam typů, polí (i voleb výběrových polí), oddělení a stavů, nikdy obsah dokladů ani registr obchodních partnerů; jméno partnera z otázky dohledá Contexico samo podle práv uživatele. Návrh Contexico ověří stejnými pravidly jako ruční filtr. Otázka se nikam neukládá.
- Strop doby dotazu s filtrem pole (5 s, potom srozumitelná hláška) a limity na uživatele: 60 dotazů s filtrem pole za minutu (`FILTER_FIELDS_PER_MINUTE`) a 10 dotazů na asistenta za minutu (`FILTER_ASSISTANT_PER_MINUTE`).
- API pro obrazovky (zpětně kompatibilně): v seznamu dokladů parametry `created_period`, `created_from`, `created_to`, `tz`, `counterparty_id=none` a `fields[klíč][operátor]`; `POST /api/documents/filter-assistant`; `meta.filter_assistant` v `/api/me`. AI modul ohlašuje schopnost `filter_assistant` (`POST /filter-assistant`, viz `docs/modules.md`).
- Výkonový seeder `FilterBenchmarkSeeder` a `scripts/filter-benchmark.sh` pro měření filtrů (20 000 dokladů, 8 000 faktur ve třech verzích typu, 400 obchodních partnerů, jen nad testovací databází; přes API, nebo `--sql`; `--assistant` změří dva současné dotazy asistenta přes kopii AI modulu s webhookem Příchozích mezi nimi).

### Změněno
- **Seznam Dokumenty:** filtr obchodního partnera spolu s typem dokumentu, který obchodní partnery nesleduje, místo prázdného seznamu ukáže hlášku „Typ „…“ nesleduje obchodní partnery.“ (API odpoví 422 u `counterparty_id`). Bez typu nebo jen se skupinou se takové typy dál vynechají.
- **Hledání:** nalezené doklady jsou nad blokem **Propojené s** (dřív byl blok nad výsledky).
- **AI modul pro cloud nemá ve výchozím stavu denní limity** požadavků ani tokenů (dřív 200 požadavků a 1 000 000 tokenů za den); výchozí limit 30 požadavků za hodinu zůstává. Kdo chce denní limity dál, nastaví je v Nastavení modulu.

## [0.22.0] - 2026-11-17

### Přidáno
- **Obchodní partneři (nová položka menu ve skupině Zpracování):** seznam dodavatelů a odběratelů s hledáním podle jména, IČO, DIČ nebo VAT. Každý obchodní partner má stránku s čísly firmy, jinými názvy (schválená zapamatovaná jména) a počty dokladů podle typu; tlačítko **Všechny doklady** otevře seznam Dokumenty jen s jeho doklady. Každý vidí jen obchodní partnery a počty z dokladů, které smí vidět podle své role; obchodní partner jen se skrytými doklady se chová jako neexistující. Správce vidí všechny, i ty bez dokladů (volba **Jen bez dokladů**). Ostatní uživatelé mají položku menu, jen když je vyplněná Naše firma a aspoň jeden typ dokumentu má obchodní partnery zapnuté.
- **Automatické přiřazení:** doklad dostane obchodního partnera podle IČO, DIČ nebo VAT, které uvádí v poli, v textu přílohy nebo v názvu. IČO a české DIČ téže firmy jsou jeden obchodní partner, Naše firma není obchodním partnerem nikdy. Automatika nic neslučuje, nehádá podle podobnosti jmen a nikam se nepřipojuje (žádný registr firem); doklad samotný (metadata, verze, stav) se nemění.
- **Jméno obchodního partnera:** nový obchodní partner převezme jméno z pole dokladu, které k IČO nebo DIČ patří (například *Dodavatel* u faktury), jako **návrh čekající na potvrzení člověkem** — štítek **Návrh jména — potvrdit** s tlačítky **Potvrdit** a **Upravit**. Jméno z volného textu přílohy se nebere. Obchodního partnera bez jména pojmenuje nebo návrh potvrdí kdokoli, kdo ho vidí; potvrzené jméno změní už jen správce (**Přejmenovat**) a automatika ho nikdy nepřepíše.
- **Sloučení a čísla firem (jen správce):** **Sloučit** spojí dva obchodní partnery, kteří jsou tatáž firma (typicky zahraniční firma podle Company No a podle VAT, které automatika spojit nemůže). Doklady, čísla a jiné názvy přejdou na cíl a stará adresa vede na cíl; sloučení je nevratné. U obchodního partnera jde **Přidat** a **Odebrat** IČO nebo DIČ; číslo, které už má jiný obchodní partner, rovnou nabídne sloučení.
- **Panel Obchodní partner v detailu dokladu:** ukáže obchodní partnery dokladu a odkud jsou („podle dokladu“, „vybráno ručně · kdo · kdy“, „Doklad obchodního partnera neuvádí.“). Autor dokladu nebo správce je tlačítkem **Změnit** vybere ručně (nejvýš 5, v každém stavu dokladu včetně schváleného) a **Vrátit automatiku** výběr zruší. Ruční výběr má přednost před automatikou, žádný přepočet ho nezmění, zapíše se do historie dokladu a kontrola souladu vazeb ho použije (nápověda odznaku „Zvolený obchodní partner: …“).
- **Seznam Dokumenty:** nový sloupec **Partner** (nejvýš dva obchodní partneři a „+N“) a filtr jednoho obchodního partnera ze stránky obchodního partnera se štítkem **Obchodní partner: …** a křížkem pro jeho zrušení.
- **Přepínač „Obchodní partneři“ u typu dokumentu** (Administrace → Typy dokumentů → Upravit): jen doklady typů se zapnutým přepínačem dostávají obchodní partnery. U nového typu se zapne sám, když má textové pole IČO, DIČ nebo VAT, při prvním uložení Propojení nebo když se typ poprvé stane cílem Propojení jiného typu; správce ho může vypnout. Vypnutí se nejdřív potvrzuje: odebere automaticky přiřazené obchodní partnery dokladů typu, ručně vybraní zůstanou uložení, ale nezobrazují se. Změna přepínače nevytváří novou verzi typu.
- **Audit:** pojmenování, přejmenování, sloučení a změny IČO či DIČ obchodních partnerů vidí správce v Auditu, vždy bez jména a bez hodnoty IČO či DIČ. Ruční výběr a vrácení automatiky jsou v historii dokladu.
- Ukázková data čisté instalace (`contexico:demo-seed`) mají zapnuté obchodní partnery u Faktury, Smlouvy a Objednávky a pojmenovaného obchodního partnera „Ukázková dodávka s.r.o.“.
- API pro obrazovky (zpětně kompatibilně): registr `GET /api/counterparties` a `GET`/`PUT /api/counterparties/{id}`, pro správce `POST /api/admin/counterparties/{id}/merge` a `POST`/`DELETE /api/admin/counterparties/{id}/identifiers`, ruční výběr `GET`/`PUT /api/documents/{id}/counterparty`, v seznamu dokladů filtr `counterparty_id` a `with=counterparty` (i jako `with=related,counterparty`), klíč `counterparties` u typu dokumentu a `meta.counterparties_available` v `/api/me`. Skrytý obchodní partner odpovídá jako neexistující (404), sloučené id vede na cíl. Externí API pro moduly, webhooky a reporty se nemění.

### Změněno
- **Název funkce v rozhraní:** funkce se jmenuje **Obchodní partneři** (anglicky **Business partners**), tam, kde je málo místa (sloupec seznamu Dokumenty, odznaky kontroly souladu), jen **Partner**; interně (kód, API, databáze, adresy) zůstává `counterparty`. Stejně se přejmenovaly i texty kontroly souladu a zapamatovaných jmen z verze 0.19.0: odznaky **partner sedí** a **jiný partner** (anglicky *partner matches* a *different partner*), označení **k ověření (jiný partner)**, tlačítko **Ponechat (jiný partner)**, řádek „Obchodní partner podle dokladu“, nabídka **Zapamatovat jméno obchodního partnera** a nastavení **Zapamatovaná jména obchodních partnerů**.
- **IČO a DIČ zahraničních firem:** čtení identifikátorů z textu příloh, názvu a polí dokladu zná nové štítky — americké **EIN**, FEIN, Employer ID, Employer ID Number a Employer Identification Number (přesně 9 číslic, `12-3456789` nebo `123456789`), australské **ABN** a Australian Business Number (11 číslic ve skupinách), britské **Company Number**, Company Registration No a Company Registration Number, německé a rakouské **USt-IdNr.**, USt-ID, Umsatzsteuer-ID, UID-Nr. a **EU VAT No** / EU VAT ID. Za štítkem Tax ID nebo Federal Tax ID se, není-li tam DIČ, přečte jako číslo firmy jen tvar `12-3456789`. Holých 9 číslic za obecným daňovým štítkem a tvar `123-45-6789` (osobní daňové číslo v USA) se nečtou nikdy, stejně jako obecné „Registration No“ bez slova Company, CRN a německý obchodní rejstřík (HRB). EIN se ukládá a ukazuje bez pomlčky. Zkratky EIN, FEIN a ABN se poznají jen velkými písmeny, takže německé „ein“ štítkem není.
- Hodnota pole, které je podle klíče nebo názvu IČO či DIČ (nově i EIN, ABN, Tax ID, Company No / Company Number, USt-IdNr.), ani číslo hned za takovým štítkem v textu se nikdy nebere jako číslo dokladu pro propojení; stejně to kontroluje AI modul u navržených odkazů.
- **Změna Naší firmy** nově nejdřív znovu přiřadí automatické obchodní partnery všech dokladů (zůstane-li Naše firma vyplněná; ze spočtených IČO a DIČ, bez čtení textů) a teprve potom přepočítá kontrolu souladu vazeb.
- Laravel 13.42 (bezpečnostní oprava CVE-2026-128083 a opravné verze závislostí).

### Po aktualizaci
- Spusťte migrace (`php artisan migrate --force`) a restartujte frontu (`php artisan queue:restart`). Migrace přidají prázdné tabulky obchodních partnerů a u typů dokumentů přepínač **Obchodní partneři**. Ten se zapne u typů, které mají Propojení, jsou cílem Propojení jiného typu nebo mají textové pole IČO, DIČ či VAT (i EIN, ABN a další štítky výše). Migrace žádnému dokladu obchodního partnera nepřiřadí.
- **Obchodní partnery dokladů, které už v archivu jsou, přiřadí až přepočet** (Naše firma musí být vyplněná): po záloze zkuste `php artisan contexico:link-documents --all --document=<id>` na třech dokladech, porovnejte panel **Obchodní partner** s tím, co doklady uvádějí, a pak spusťte `php artisan contexico:link-documents`. Pozor: příkaz u všech dokladů přepočítá i čísla dokladů, IČO a DIČ (s novými štítky) a automatické vazby. Postup je v Příručce správce, oddíl Aktualizace na 0.22.
- Potom na stránce **Obchodní partneři** potvrďte navržená jména a sloučte firmy, které jsou tam dvakrát.

## [0.21.0] - 2026-11-12

### Přidáno
- **Přepínač jazyka v horní liště:** vedle jména je tlačítko s kódem jazyka (CS / EN) a nabídkou **Čeština** a **English**. Volba se zapamatuje u účtu, platí tedy na každém počítači a má přednost před volbou na přihlašovací stránce. Přepínač je na všech stránkách po přihlášení, i na Změně hesla s dočasným heslem, a jde ovládat i klávesnicí.
- **Jazyk na přihlašovací stránce:** pod formulářem je odkaz na druhý jazyk. Volba se uloží jen v prohlížeči (cookie), platí už před přihlášením a po přihlášení se jí řídí i uživatel, který si v horní liště jazyk nevybral. Má-li účet vlastní volbu, prohlížeč si ji po přihlášení zapamatuje a přihlašovací stránka bude příště v tomto jazyce.
- **Výchozí jazyk (Administrace → Nastavení → Výchozí jazyk):** Podle instalace (`APP_LOCALE`), Čeština nebo English. Platí pro uživatele, kteří si jazyk nevybrali v horní liště ani na přihlašovací stránce, pro přihlašovací stránku v novém prohlížeči, pro oddělovače v CSV reportů a pro odpovědi modulům. Mění ho jen správce, změna je v auditu a projeví se při dalším načtení stránky.
- **Čísla a částky podle jazyka:** píší se i zobrazují podle jazyka stránky — česky `1 250,50`, anglicky `1,250.50` (nebo `1250.50`); zástupný text pole ukazuje vzor. V angličtině je čárka jen oddělovač tisíců ve skupinách po třech, proto „1,25“ pole odmítne jako chybu (nikdy z toho není 125).
- **Data, částky a historie dokladu v jazyce čtenáře:** stejná událost se v historii dokladu ukáže česky (`15. 10. 2026`, `12 345,50 CZK`) nebo anglicky ve formátu USA (`10/15/2026`, `12,345.50 CZK`). Kalendář u polí s datem je kalendář prohlížeče a jeho podobu určuje jazyk prohlížeče.
- **Názvy systémových rolí v jazyce čtenáře:** Správce / Administrator vždy, Uživatel / User, dokud ho správce nepřejmenuje. Vlastní role a přejmenovaná role Uživatel mají název tak, jak ho správce zadal.
- **Moduly anglicky:** anglicky mluvící správce vidí anglický název, popis a texty nastavení modulu, pokud je modul má. Oba vestavěné moduly — AI modul („AI classification suggestions“) a modul reportů („Reports“) — anglické texty mají a anglicky odpovídají i na **Načíst** a **Ověřit nastavení**. Pevné volby výběru z manifestu (např. konektor AI modulu) zůstávají česky.
- Externí API a moduly (zpětně kompatibilně): nepovinné `name_en` a `description_en` v `manifest.json` (`description_en` i u karet nastavení), pole `locale` v dotazech `/options` a `/check`. API pro uživatele: `PUT /api/me/locale`, `locale` v `/api/me` a v odpovědi na přihlášení, `default_locale` v `/api/admin/settings`. Moduly popisuje `docs/modules.md`.

### Změněno
- **Revize anglických textů:** Příchozí jsou anglicky **Inbox** (dřív Incoming), přílohy dokladu **attachments**, Odhlásit **Sign out**, Ke schválení **For approval**; nadpisy a tlačítka mají velké jen první písmeno a z anglických textů zmizely zbytky češtiny. České texty se nezměnily.
- **CSV reportů:** oddělovače se řídí výchozím jazykem (dřív `APP_LOCALE`) — česky středník a desetinná čárka, anglicky čárka a tečka. Záhlaví a stavy jsou v jazyce toho, kdo CSV stahuje; data zůstávají ve tvaru RRRR-MM-DD.
- **Vyhrazené názvy rolí:** novou ani přejmenovanou vlastní roli nejde pojmenovat Správce, Administrator, Uživatel ani User (bez ohledu na velká písmena a diakritiku). Vlastní role, která takový název už má, zůstane beze změny.
- API odpovídá v jazyce uživatele (hlášky polí a chyby účtu), externí API pro moduly ve výchozím jazyce (dřív vše v `APP_LOCALE`). Strojové zprávy a kódy chyb zůstávají anglicky.
- AI modul: první řádek **Ověřit nastavení** (poskytovatel, model, adresa a zda data opouštějí místní síť) je v českém rozhraní česky (dřív anglicky); výpisy příkazů modulu zůstávají anglicky.

### Po aktualizaci
- Spusťte migrace (`php artisan migrate --force`) — přidají sloupec `users.locale` pro vlastní jazyk uživatele. Vlastní volbu zatím nikdo nemá, takže všichni vidí rozhraní jako dosud v jazyce `APP_LOCALE`, dokud si jazyk nezvolí nebo správce nezmění výchozí jazyk.
- Modul reportů: anglický název a popis přinese jeho nový manifest (anglické popisky a nápovědy polí má už kopie z 0.20 a ukážou se hned po aktualizaci). Zkopírujte `modules/reports/manifest.json` znovu do adresáře `reports` v `MODULES_PATH` (Contexico ho převezme do 5 minut nebo po „Obnovit seznam“). Mění se jen texty, nové schválení není potřeba; jen pokud jste v kopii změnili `webhook_url` (jiný port), přeneste změnu i do nové kopie, jinak bude modul čekat na schválení.
- AI modul: totéž s `modules/ai-suggest/manifest.json`. Kopie z verze 0.13 a novější má stejná oprávnění a schválení nepotřebuje. U starší kopie (z verze 0.11 nebo 0.12) přidá nový manifest oprávnění `usage:write` a modul bude ve stavu *Vyžaduje schválení*, dokud nové požadavky nepotvrdíte (do té doby běží s původním schválením). Bez nového manifestu ukazuje modul i anglicky mluvícím správcům český název, popis, popisy karet a nápovědy polí; anglické popisky karet a části polí má už kopie z verze 0.12 a novější.
- Co zůstává: `APP_LOCALE` je počáteční hodnota výchozího jazyka (volba „Podle instalace“) a výpisy příkazů na serveru (`php artisan`) jsou dál v něm. Nepřekládá se, co zadali lidé: názvy typů dokumentů, polí, oddělení a vlastních rolí ani obsah dokladů. Podrobnosti jsou v Příručce správce, oddíl Jazyk.

## [0.20.0] - 2026-11-11

### Přidáno
- **Reporty pro správce (Administrace → Reporty):** tři přehledy, každý s dlaždicemi, tabulkou po 100 řádcích, řádkem „Aktualizováno v …“ s tlačítkem **Obnovit** a exportem CSV. Vidí je jen správce.
  - **Neschválené faktury po splatnosti** — faktury zvoleného typu po dni splatnosti, které nejsou schválené (Contexico úhrady neeviduje): neodeslané ke schválení, ve schvalování (u koho a od kdy čekají) a zamítnuté (mimo hlavní součet). Součty po měnách, dlaždice Splatné do N dní, Bez data splatnosti a stáří 1–30, 31–60, 61–90 a nad 90 dní po splatnosti.
  - **Založené doklady** — počty po dnech, týdnech nebo měsících a typech, volitelně za jedno oddělení.
  - **Kdo kolik schválil** — schválení a zamítnutí jednotlivých schvalovatelů s průměrnou a nejdelší dobou rozhodnutí. Obsahuje osobní údaje a jde vypnout.
- Výsledek reportu platí 15 minut, **Obnovit** ho přepočítá hned. Během výpočtu stránka ukáže „Počítám…“ a na výsledek počká sama.
- **Export CSV** pro Excel: UTF-8 s BOM, česky středník a desetinná čárka, částka a měna ve dvou sloupcích, ochrana před vzorci, nejvýše 10 000 řádků. Každý export se zapíše do auditu. Když se report při stažení zrovna přepočítává, stránka počká na nový výsledek a vyzve ke stažení znovu.
- **Modul reportů** (`modules/reports`) — volitelný, samostatná služba jako AI modul. Reporty počítá ze souhrnných počtů a nevidí názvy dokladů, jména, texty ani přílohy; názvy doplní Contexico až na stránce správce. Bez aktivního modulu se nic nepočítá a položka Reporty v menu není.
- Externí API a moduly (zpětně kompatibilně): oprávnění `stats:read` se třemi souhrnnými dotazy (`/stats/documents`, `/stats/decisions`, `/stats/dated-documents`) a schopnost modulu `reports`. Modul se schopností dostane adresu webhooku a tajemství i bez odběru událostí.

### Po aktualizaci
- Migrace nejsou potřeba. Reporty se nezapnou samy: postup (manifest modulu, aktivace, `.env` modulu, dvě služby ve Službách při startu, nastavení typu faktury a polí) je v Příručce správce, kapitola Reporty.
- Je-li pole částky faktury (např. „K úhradě“) typu číslo, součty budou „bez měny“. Doporučujeme ho v Administraci → Typy dokumentů změnit na typ částka (vznikne nová verze typu; starší doklady zůstanou bez měny).

## [0.19.0] - 2026-11-09

### Přidáno
- **Hledání podle typu dokumentu:** když v dotazu napíšete název typu nebo jeho slovo pro hledání („hledám smlouvy na kancelářské židle“, „contracts for office chairs“), hledání ukáže jen doklady tohoto typu a nad výsledky štítek **Typ: Smlouva ×**. Křížek nebo tlačítko **Hledat doslovně** hledá celý dotaz jako text, jako dřív. Jiný tvar slova („smlouvách“) typ jen nabídne odkazem **Hledat jen: Smlouva** — ten hledá znovu s filtrem typu a nabídnutý tvar slova z hledaných slov vynechá („hledám ve smlouvách catering“ hledá „catering“ mezi smlouvami). Samotné slovo typu („smlouvy“) ukáže odkaz **Zobrazit všechny doklady typu Smlouva**. Text v uvozovkách a typ zvolený ve formuláři se nevykládají.
- **Nalezeno přes souvislost:** při hledání v jednom typu se pod výsledky ukážou i doklady tohoto typu, které hledaný text samy neobsahují, ale jsou propojené s dokladem jiného typu, který ho obsahuje (například smlouva, jejíž objednávka uvádí „kancelářské židle“), s odkazem na doklad, přes který se našly.
- **Naše firma (Administrace → Nastavení):** IČO a DIČ vlastní firmy, u skupiny firem až 5 řádků. Contexico podle ní u dokladů pozná protistranu (dodavatele nebo odběratele). Dokud Naše firma není vyplněná, protistrana se neporovnává a správce v Propojení typu a v detailu dokladu uvidí výzvu „Vyplňte Naši firmu v Nastavení“. Změna se zapíše do auditu bez IČO a DIČ.
- **Protistrana dokladu:** u faktur, objednávek a smluv (typů s propojením a jejich cílových typů) Contexico čte IČO a DIČ z polí, z textu příloh — i ze slepených sloupců a z anglických štítků (Company ID, VAT…) — a z názvu dokladu. Detail ukáže řádek „Protistrana podle dokladu: IČO …, DIČ …“. Do metadat se nic nezapisuje a pole se neopravují.
- **Kontrola souladu propojených dokladů:** u vazby je odznak **protistrana sedí**, varování **jiná protistrana** (v nápovědě IČO a DIČ obou stran) nebo informace **jiná měna**. Automatická vazba s jinou protistranou dostane označení **k ověření (jiná protistrana)** s vlastním tlačítkem **Ponechat**. Stejný odznak protistrany je v Příchozích u „Po zatřídění se propojí s:“. Kontrolu dělá pevné pravidlo, ne AI.
- **Filtr „k ověření“** v seznamu dokladů: doklady s automatickou vazbou s jinou protistranou.
- **Jak vazba vznikla:** u ručně přidané vazby je vidět důvod — „ručně podle čísla OBJ-…, přidal(a) …“ (Propojit u kandidáta odkazu; Contexico ověří, že doklad číslo opravdu uvádí) nebo „ručně z návrhu AI: „…“, přidal(a) …“.
- **Návrhy souvislostí od AI** (AI modul, přepínač **Návrhy souvislostí**, výchozí vypnuto): u nové položky Příchozích může AI označit zmínku o dokladu bez čísla („dle rámcové smlouvy ze dne 3. 2. 2027“) doslovným citátem. Kandidáty hledá jen Contexico (podle protistrany a data nebo předmětu, bez známé protistrany podle data a předmětu) a v detailu je ukáže v bloku **Možná souvisí (návrh AI)**, nejvýše 10. Vazbu vytvoří jen člověk tlačítkem **Propojit**; **Není to ono** kandidáta trvale skryje. Model nedostává nic nového — jen text nové položky a katalog typů.
- **Zapamatovaná jména protistran:** doklad, který IČO ani DIČ protistrany neuvádí (například jen naše IČO v bloku Odběratel a dodavatel jménem), může protistranu dostat podle jména. Když ho v detailu propojíte s dokladem, který IČO nebo DIČ protistrany uvádí, nabídne Contexico **Zapamatovat jméno protistrany**: jméno zapíšete tak, jak je v textu dokladu, a navrhnete ho správci. Správce jména schvaluje, maže i sám přidává v Administraci → Nastavení → **Zapamatovaná jména protistran**. Schválené jméno platí pro doklady, jejichž text ho obsahuje jako celá slova (bez ohledu na velikost písmen a diakritiku), a nikdy nepřebije IČO nebo DIČ ze štítku, pole ani názvu dokladu. Schválení i smazání přepočítá jen doklady se jménem; audit se zapisuje bez jména a bez IČO.
- **Navrhnout pomocí AI v Propojení typu** (AI modul, přepínač **Návrh slov pro typ**, výchozí zapnuto, jen správce): AI navrhne slova pro hledání a štítky čísel. Návrhy se předvyplní do formuláře jako zaškrtávací seznam a uloží se až tlačítkem Uložit. Model dostane jen popis typu (název, kód, pole, dnešní slova a štítky, cílové typy), žádné doklady.

### Změněno
- Nápověda Hledání popisuje skutečné chování: stačí shoda jednoho slova, doklady s více shodnými slovy jsou výš a text v uvozovkách je přesná fráze.
- **Vývojový webový server** ve Službách při startu běží se dvěma procesy (`--no-reload`, počet mění `SERVICES_WEB_WORKERS`): během Navrhnout pomocí AI ostatní stránky nečekají. Změnu `.env` server převezme až po vypnutí a zapnutí služby.
- Tlačítko **Přepočítat existující doklady** a příkaz `contexico:link-documents` přepočítají i IČO a DIČ; tlačítko navíc doklady cílových typů, které se ještě nepřepočítaly.
- Externí API a moduly (zpětně kompatibilně): modul může v návrhu poslat nepovinné `relations` (zmínky o dokladech bez čísla) a v `manifest.json` ohlásit schopnosti (`capabilities`); dotaz Contexica na modul větší než 64 KB se neodešle.

### Po aktualizaci
- Spusťte migrace (`php artisan migrate --force`) a `php artisan queue:restart`, pak vyplňte Naši firmu v Administraci → Nastavení. Existující doklady ještě nemají spočtené IČO a DIČ: po záloze zkuste `php artisan contexico:link-documents --all --document=<id> --document=<id> --document=<id>`, porovnejte řádek Protistrana a odznaky v detailu těchto tří dokladů a potom spusťte `php artisan contexico:link-documents` (bez voleb vezme doklady bez spočtených IČO a DIČ). Postup je v Příručce správce, kapitola Aktualizace.
- AI modul: nové funkce přinese jeho nový `manifest.json` (Contexico ho převezme do 5 minut nebo po „Obnovit seznam“, nová oprávnění nepotřebuje). Návrhy souvislostí zapnete v Nastavení modulu. Kdo zkouší Contexico ručně přes `php artisan serve`, spouštějte ho jako `PHP_CLI_SERVER_WORKERS=2 php artisan serve --no-reload` — jinak během Navrhnout pomocí AI (až 30 s) ostatní stránky čekají. Vestavěná služba „Vývojový webový server“ ve Službách při startu to dělá sama (dva procesy, `SERVICES_WEB_WORKERS`); po aktualizaci restartujte dohled služeb (restart počítače, nebo ukončit `contexico:services` signálem TERM a spustit znovu).

## [0.18.0] - 2026-10-31

### Přidáno
- **Propojení faktur, objednávek a smluv:** doklad se sám propojí s doklady, na jejichž čísla odkazuje — faktura s objednávkou a smlouvou, objednávka s rámcovou smlouvou, dodatek se smlouvou, dobropis s původní fakturou. Čísla se čtou z polí, z textu příloh za štítky („Číslo objednávky:“, „Dle smlouvy č.“, „Your PO number“…) a z názvu dokladu; zápis se nerozlišuje (`FV-2026-0042` = `FV/2026/42` = `fv 2026 0042`). Vazba vznikne jen tehdy, když číslo v celém archivu patří právě jednomu dokladu; při dvou a více se nehádá — doklad ukáže výběr a člověk rozhodne. Vazby vznikají i u schválených dokladů, nemění jejich stav ani verzi a jsou v historii obou dokladů.
- **Nastavení Propojení u typu dokumentu (jen správce):** u typu nastavíte, kde je jeho vlastní číslo a čísla kterých typů cituje (pole a štítky). Tlačítko **Použít doporučené propojení** u typů, které vypadají jako Faktura, Objednávka nebo Smlouva, vše předvyplní v češtině i angličtině. Nastavení platí pro nové a měněné doklady; existující přepočítá tlačítko **Přepočítat existující doklady** (ve frontě).
- **Související doklady v detailu:** sekce s propojenými doklady (typ, číslo, stav, kde se číslo našlo, proklik oběma směry), štítek „N související“ v hlavičce, odkazy, ke kterým doklad v archivu není nebo je nejednoznačný, a vazby k ověření. Správce a autor kteréhokoli z obou dokladů mohou propojit ručně, vazbu potvrdit nebo odebrat — ručně odebraná vazba se už sama nevrátí.
- **Seznam dokladů:** sloupec **Související** (ikona typu a počet, proklik na související doklady) a filtr **s propojením / bez propojení / s nevyřešeným odkazem**.
- **Příchozí:** před zatříděním je vidět, s čím se doklad propojí.
- **Hledání číslem a větou:** číslo dokladu se hledá vcelku (`FV-2026-0042` už nenajde všechny doklady z roku 2026) a u výsledku je blok **Propojené s: …**. Věty jako „smlouva k faktuře FV-2026-0042“, „contract for invoice INV-2026-1042“ nebo z detailu faktury „Chci najít k této faktuře smlouvu, objednávku“ ukážou přímo související doklady. Tlačítko **Najít související** v detailu otevře hledání v souvislostech dokladu.
- **AI modul:** navíc navrhne čísla jiných dokladů, na která text odkazuje (jen s doslovnou oporou v textu); jádro je samo ověří a vazbu najde stejně jako u pravidel. V detailu je vidět, že vazbu našel modul.
- Ukázková data obsahují objednávku, rámcovou smlouvu, fakturu k objednávce, anglickou fakturu a dobropis, které se propojí samy.

### Změněno
- Kdo vidí doklad jen podle role, vidí jen vazby na doklady, které smí vidět; skrytý doklad se nikde neprozradí (ani počtem, ani v hledání, ani v Příchozích).
- AI modul u typů s propojením volá model i tehdy, když pravidla vyplní všechna pole, ale nenajdou žádné číslo souvisejícího dokladu (vyšší spotřeba jen u takových položek).

### Po aktualizaci
- Spusťte migrace (`php artisan migrate --force`). Propojení se nezapne samo: u typů Faktura, Objednávka a Smlouva ho nastavte v Administraci → Typy dokumentů → Propojení (**Použít doporučené propojení**) a uložte; existující doklady pak přepočítá tlačítko **Přepočítat existující doklady** nebo příkaz `php artisan contexico:link-documents` (předtím zálohu). Postup a doporučení jsou v Příručce správce, kapitola Propojení dokladů.

## [0.17.0] - 2026-10-26

### Přidáno
- **Výběr vzhledu (Administrace → Nastavení → Vzhled):** tři vzhledy ve stylu Material Design — **Tyrkys** (výchozí), **Světlý** a **Tmavý**. Kliknutím na kartu se vzhled hned ukáže jako náhled, platí po Uložit, a to pro všechny uživatele i na přihlašovací stránce. Mění ho jen správce; změna je v auditu. Texty splňují kontrast WCAG AA ve všech třech vzhledech a tisk dokladu je vždy světlý.
- **Ikony:** menu, tlačítka, prázdné stavy, štítky a události mají ikony Material Icons (uložené v aplikaci, nic se nestahuje z internetu).
- **Barva a ikona typu dokumentu:** v Administraci → Typy dokumentů vyberete jednu z osmi barev a ikonu z nabídky (bez vlastních hodnot). Typ se pak v seznamech, hledání, ke schválení i na detailu ukazuje jako barevný štítek s ikonou. Existující typy dostaly barvu a ikonu automaticky; změna barvy nebo ikony nevytváří novou verzi typu.
- **Náhledy dokladů:** přílohy PDF, PNG a JPEG mají miniaturu první strany (480 × 680 px, ostrou i na displejích s vysokým rozlišením) — v seznamu dokladů v zobrazení Karty, v Hledání, na Přehledu, na detailu u příloh a u příchozích položek. Vzniká na pozadí po zpracování textu; ostatní soubory mají ikonu podle typu. Miniaturu uvidí jen ten, kdo smí doklad vidět.
- **Seznam dokladů jako Karty:** přepínač **Tabulka / Karty** vpravo nahoře (volba se pamatuje v prohlížeči). Karty ukazují miniaturu, název, typ, stav, oddělení, datum a tlačítka Otevřít a Stáhnout.
- **Přehled se skutečnými údaji:** karta **Nové tento týden** ukazuje skutečný počet dokladů za posledních 7 dní (jen těch, které vidíte); ukázková data a poznámka „ukázka“ zmizely. Karty jsou odkazy na příslušné seznamy. Poslední aktivita je seskupená na **Dnes / Včera / Dřív** s ikonou události, avatarem a přesným časem („včera 14:32“) a pod ní je blok **Poslední doklady** s miniaturami.

### Změněno
- **Přehlednější menu:** položky jsou seskupené (Dokumenty, Zpracování, Katalog, Lidé, Systém, Účet) s nadpisy a oddělovači; panel lze sbalit na ikony (pamatuje se v prohlížeči) a u Ke schválení a Příchozí je počet čekajících. Nahoře je vyhledávání, avatar s iniciálami, jméno a role.
- **Seznamy:** tabulka dokladů má ikonu typu v jeho barvě, štítky typu, oddělení a stavu (stav vždy textem, ikonou i barvou), pevné záhlaví při posouvání a zvýraznění řádku. Prázdné seznamy vysvětlí, co dělat dál.
- **Detail dokladu:** v hlavičce ikona a barva typu, název a štítky typu, oddělení a stavu; sekce mají nadpis s ikonou. Schvalování je vodorovná časová osa kroků (ikona stavu, schvalovatelé, čas rozhodnutí), přílohy mají ikonu nebo miniaturu, velikost a stav zpracování textu, historie je časová osa s ikonou události a avatarem.
- **Příchozí:** položky mají miniaturu nebo ikonu souboru a návrh typu jako štítek s ikonou původu (pravidlo nebo modul).
- **Formuláře a potvrzení:** stejná výška polí a tlačítek, viditelný fokus i u zaškrtávacích polí, chybové hlášky s ikonou. Potvrzení akcí (odebrání přílohy, zahození položky, smazání, deaktivace…) je dialog aplikace s ikonou podle závažnosti — nebezpečné akce červeně, ostatní jako upozornění; tlačítka Zrušit a Potvrdit, Esc dialog zavře bez akce.
- Na šířce 1280 i 1024 px se žádná stránka už neposouvá do strany (dříve např. Uživatelé, Role a přílohy na detailu).

### Opraveno
- Nový uživatel: při rychlém kliknutí na „Nový uživatel“ hned po otevření stránky se mohla odeslat prázdná role („Vybraná hodnota pole role id neexistuje“). Formulář teď počká na seznam rolí a předvyplní výchozí roli.
- Příručka správce: postup, když hledání nenachází nové doklady (poškozený fulltextový index MariaDB po havárii serveru).

### Po aktualizaci
- Spusťte migrace (`php artisan migrate --force`) a jednou `php artisan contexico:thumbnails --missing` — vytvoří miniatury dříve nahraných příloh (lze kdykoli zopakovat). Pro miniatury obrázků je potřeba ImageMagick (`convert`), pro PDF poppler-utils (`pdftoppm`), pro limit paměti util-linux (`prlimit`); Stav systému ukáže, co chybí.

## [0.16.0] - 2026-10-24

### Přidáno
- **Hledání najde i jiné tvary slov:** „svářečské kukly“ najde „svářečská kukla“, „tonerových kazet“ najde „tonerové kazety“, „invoices“ najde „invoice“. U delších slov se odřízne běžná česká nebo anglická koncovka; slova s číslicemi a text v uvozovkách zůstávají přesné. Střídání samohlásek (kukla × kukel, pes × psa) se nenajde.
- **Výsledky i s částí slov:** nahoře jsou doklady se všemi slovy dotazu, pod nimi doklady, které obsahují jen některá — hledání tak už nevrací prázdný výsledek jen kvůli jednomu slovu navíc. Text v uvozovkách a datum v dotazu se musí najít vždy.
- **Data psaná různě:** datum se najde, i když je v dotazu napsané jinak než v dokladu — `17. 10. 2026`, `17.10.2026`, `17. října 2026`, `2026-10-17`, `October 17, 2026`, `17 Oct 2026`, `10/17/2026`. U `03/04/2026` se hledají oba výklady (3. dubna i 4. března). U výsledku je datum zvýrazněné. Rozsahy („minulý měsíc“) zatím ne.
- **Anglická data v hodnotách polí:** pravidla pro pole i AI modul převedou `13 September 2026`, `17 Oct 2026` a `October 17, 2026`; `10/17/2026` se přečte jako 17. října (dvojznačné `03/04/2026` dál jako 3. dubna).
- **Služby při startu (Administrace → Nastavení):** zaškrtnete, které služby má server spouštět a hlídat — fronta úloh, plánovač, vývojový webový server a služby popsané správcem serveru (např. AI modul, Ollama). Spadlou službu dohled znovu spustí, vypnutou zastaví; u každé je vidět, zda běží. Spuštění při startu zapne správce serveru jednou: `php artisan contexico:services --install`. Návod je v Příručce správce, kapitola Služby při startu.

### Změněno
- Pořadí výsledků hledání: doklady se všemi slovy dotazu jsou nahoře, pod nimi doklady s částí slov (dříve se ukázaly jen doklady se všemi slovy).

### Po aktualizaci
- Spusťte jednou `php artisan contexico:index-files --dates` — doplní data pro hledání u existujících dokladů (lze kdykoli zopakovat, běží bez výpadku).

## [0.15.0] - 2026-10-22

### Přidáno
- **Shrnutí dokladu:** nové nepovinné pole **Shrnutí** (nejvýše 600 znaků) — o čem doklad je. Vidíte ho v detailu dokladu (jen když je vyplněné), můžete ho napsat při zakládání a úpravě dokladu (autor a správce, změna je v auditu se starou a novou hodnotou).
- **AI modul navrhuje shrnutí:** u příchozí položky je pole Shrnutí předvyplněné s označením „Navrženo modulem“; upravíte ho nebo smažete a uloží se teprve se zatříděním. Shrnutí je parafráze, nelze ho ověřit úryvkem textu — vždy ho potvrzuje člověk a nikdy neovlivní typ, oddělení ani hodnoty polí. Pravidla zatřídění shrnutí nenavrhují; když pravidla vyplní vše, model se nevolá a shrnutí nevznikne.
- **Hledání ve shrnutí:** hledání prochází i shrnutí (váha `SEARCH_SUMMARY_WEIGHT`, výchozí 2) se stejnými právy jako doklad; u výsledku je vidět „shrnutí“ jako zdroj shody. Shrnutí nevyřeší české skloňování (fulltext nezná „pes / psa / psům“).
- Externí API: nepovinné `summary` v návrhu modulu, v detailu dokladu a příchozí položky a v úpravě dokladu (zpětně kompatibilní).

### Změněno
- AI modul: spotřeba roste o stovky výstupních tokenů na doklad (počet volání modelu, limity a hlášení spotřeby beze změny). `bin/ai-suggest eval` vypíše i podíl shrnutí, která zmiňují očekávané klíčové slovo.
- Pro dříve založené doklady se shrnutí nedopočítává.

## [0.14.1] - 2026-10-19

### Přidáno
- **Výchozí role:** roli, kterou dostane každý nový uživatel, určuje příznak „výchozí“ (v seznamu rolí označení „výchozí“), ne název role. Správce ji přesune tlačítkem **Nastavit jako výchozí** v Administraci → Role; výchozí je vždy právě jedna a Správce jí být nemůže. Výchozí roli lze přejmenovat, ale ne smazat, dokud výchozí nenastavíte jinou roli. Po aktualizaci je výchozí role Uživatel.
- **Stav systému: moduly.** Administrace → Stav systému ukazuje u každého aktivního modulu stav **v pořádku / varování / chyba** s radou, co zkontrolovat (např. „Modul neodpovídá — běží jeho služba?“), poslední úspěšné doručení události, počet čekajících a selhaných doručení a poslední hlášení spotřeby. Stejný stav má jedna řádka v Administraci → Moduly. Počítá se jen z údajů Contexica, modul se nevolá; běžní uživatelé nic z toho nevidí.
- **AI modul:** příkaz `bin/ai-suggest install-user-services` připraví služby systemd pro `serve` a `worker`, aby přežily restart počítače. Sám nic nespouští — příkazy k zapnutí vypíše; postup je v Příručce správce.

### Změněno
- Typy dokumentů role se během jednoho požadavku čtou z databáze jen jednou (rychlejší seznamy a aktivita).

## [0.14.0] - 2026-10-19

### Přidáno
- **Role (Administrace → Role):** správce si vytvoří role (např. Referent, Vedoucí) a u každé určí, které typy dokumentů její členové vidí a zakládají — všechny typy, nebo jen vybrané. Každý uživatel má právě jednu roli. Systémová role **Správce** vidí vše a nedá se upravit; systémová role **Uživatel** vidí všechny typy a všechny doklady. Roli s uživateli nelze smazat (chyba ukáže počet a odkaz na ně). Zaškrtnutí „Zpracovává příchozí“ pustí členy do Příchozích.
- **Skupiny v menu (Administrace → Typy dokumentů → Skupiny v menu):** pojmenované položky menu (Faktury, Smlouvy, Objednávky…), do kterých zařadíte typy dokumentů. Pod **Dokumenty** pak každý uživatel vždy vidí skupiny, ve kterých mu role povoluje aspoň jeden typ; obrazovka skupiny má výběr typu a „Nový doklad“ nabídne jen typy skupiny. **Po aktualizaci skupiny jednou vytvořte** — migrace žádné nezakládá; dokud žádné nejsou, menu vypadá jako dřív.
- Formulář role ukazuje živý náhled menu jejích členů; seznam typů dokumentů ukazuje u každého typu skupinu a role, které ho vidí.
- Ukázková data (`contexico:demo-seed`) obsahují skupiny Faktury, Smlouvy a Objednávky a role Referent a Vedoucí.
- **Příručka správce** [`docs/administrace.md`](docs/administrace.md): všechny návody pro správce v jednom dokumentu — instalace, provoz serveru, zálohy a obnova, aktualizace, nové kapitoly o práci v Administraci (uživatelé, **role a skupiny v menu**, oddělení a workflow, typy dokumentů, pravidla, příchozí, nastavení, audit, stav systému), moduly, AI modul a řešení problémů. Nahrazuje dřívější `docs/instalace.md`, `docs/provoz.md`, `docs/zalohy.md`, `docs/aktualizace.md` a `docs/ai-module.md`; `docs/modules.md` zůstává jako reference pro autory modulů.

### Změněno
- **Kdo vidí doklad:** rozhoduje role — její členové vidí **všechny doklady povolených typů**, i dříve založené jinými (oprávnění role „Vidí všechny doklady povolených typů“, výchozí zapnuté); upravovat je dál smí jen autor a správce. **Po aktualizaci tedy členové role Uživatel vidí všechny doklady** — chcete-li dosavadní chování (jen vlastní doklady a ty ke schválení), oprávnění u role vypněte. Seznamy, skupiny, hledání a počty se řídí rolí; autor, aktuální schvalovatel a ten, kdo už o dokladu rozhodl, ho otevře (a schválí) i mimo svou roli.
- Doklad lze založit a zatřídit z Příchozích jen do typu, který role povoluje; výběr typu nabízí jen tyto typy. Navržený typ mimo roli Příchozí jen oznámí.
- Příchozí vidí a používají jen správce a role „Zpracovává příchozí“; položku lze přiřadit jen takovému uživateli.
- API uživatelů pracuje s `role_id` a vrací `role` (`{id, name}`) a `is_admin` (dříve text `admin`/`user`, starý zápis se ještě přijme). Vlastní roli nelze změnit.
- Změny typu dokumentu (název, stav, skupina) se zapisují do auditu; nové události auditu pro role a skupiny.
- Dashboard: poznámka o ukázkových datech se týká jen karet označených „ukázka“, ostatní čísla a aktivita jsou skutečné.

## [0.13.0] - 2026-10-18

### Přidáno
- **Komu a kam jde klíč:** u každé karty konektoru a tajného pole stojí, kterému modulu (název, verze) a na jaký server Contexico klíč poskytne — server je ze schválené adresy modulu, ne z textu, který modul o sobě uvádí. U modulu mimo vaši síť upozornění, že klíč půjde přes internet; přes nešifrované `http://` mu ho Contexico v dotazech nepošle.
- **Potvrzení adresy:** první uložení klíče (a znovu po změně adresy modulu) vyžaduje zaškrtnutí „Rozumím, že klíč poskytovatele dostane modul X na adrese Y“; potvrzení se zapíše do auditu (bez hodnoty). Dokud není nová adresa potvrzená, modul uložené klíče nedostane.
- **Zamčená pole:** hodnoty, které má modul nastavené ve vlastním `.env`, jsou v Nastavení zamčené s vysvětlením „Nastaveno na serveru (.env), změna zde se neprojeví“ a jejich hodnota se nezobrazuje.
- **Spotřeba tokenů po modulech:** záložka **Spotřeba** u modulu — součty za dnes, 7 a 30 dní (požadavky, neúspěšné, vstupní a výstupní tokeny) a řádky po dnech a modelech; údaje ohlašuje modul (oprávnění `usage:write`), Contexico ukládá jen počty (400 dní), bez obsahu a cen.
- Aktivační dialog ukáže autora a domovskou stránku, které modul uvádí, a jinak větu „Původ modulu nelze ověřit“.
- AI modul hlásí spotřebu po zpracování a každou minutu; nové pole „Povolit poskytovatele mimo tento server“ (Ollama nebo kompatibilní server mimo tento počítač a místní síť se bez něj nepoužije).
- **Proč chybí hodnota:** když AI modul hodnotu od modelu vyřadí, u návrhu v Příchozích je vidět, které pole a proč („Vynechané hodnoty: Částka bez DPH – hodnota neodpovídá typu pole“); modul ukládá jen kódy důvodů (bez textu dokumentu, k návrhu pošle nejvýš 100) a vypíše je i v `bin/ai-suggest status` — příčinu lze zjistit bez nového volání modelu.
- **Příchozí rovnou ke schválení:** vedle „Zatřídit“ je tlačítko **„Zatřídit a odeslat ke schválení“** — doklad vznikne a v téže chvíli se odešle schvalovatelům podle workflow oddělení (bez mezikroku v Dokumentech); nejde-li odeslat (oddělení nemá workflow, pravidlo čtyř očí…), nezatřídí se nic a u tlačítek je vidět proč. Po odeslání se vrátíte do Příchozích s potvrzením a odkazy na doklad a na Ke schválení. V API `POST /api/inbox/{id}/convert` nepovinné `submit: true`.
- U Přiřazení v Příchozích je vysvětlivka, že přiřazení určuje, kdo položku zatřídí — schvalovatele určuje workflow oddělení.

### Změněno
- Audit změn nastavení modulu uvádí u běžných polí starou a novou hodnotu, u klíčů jen „nastaveno / změněno / odebráno“.
- Ukládání nastavení s klíči a ověřování konektorů má opět přísný limit (`USER_SECRETS_PER_MINUTE`, výchozí 10 za minutu).
- Popis modulu nesmí mít u tajného pole v popisku ani nápovědě webovou adresu.
- Dokumentace záloh přesně uvádí, že záloha s databází i `.env` obsahuje vše potřebné k přečtení API klíčů, a co dělat při její ztrátě; nový postup při úniku klíče nebo tokenu.

### Opraveno
- **Čísla a částky v českém zápisu:** pole pro čísla a částky přijmou „27 866,30“ i „12,5“ (mezery v tisících, desetinná čárka); dříve je prohlížeč odmítl hláškou „Please enter a number“. Text, který číslem není, skončí chybou u pole, místo aby se hodnota tiše ztratila.
- **AI modul a částky:** uvede-li model částku bez měny, vezme se měna z doloženého úryvku textu (jen je-li v něm jediná); dříve se taková částka (např. „Částka bez DPH“) vyřadila.
- **Nastavení modulu:** když modul neběží, karta konektoru ukáže „Nelze ověřit“ místo „Chyba“ a u tlačítka Uložit změny je vidět „Uloženo“; hodnota pole nastaveného v `.env` modulu se nevrací ani v odpovědi API pro správce.
- **Bezpečnost dotazů na modul:** o tom, zda smí jít klíč k modulu přes `http://`, se rozhoduje podle téže přeložené adresy, na kterou se pak spojení připne (jméno se přeloží jen jednou); dříve se překládalo dvakrát a mezi kontrolou a spojením mohla adresa změnit.
- **AI modul při současném startu:** spustí-li se `serve` a `worker` naráz nad novou frontou, jeden z nich mohl skončit chybou „database is locked“; příprava fronty se teď krátce zopakuje.
- **AI modul a hlášení spotřeby:** odmítne-li Contexico hlášení spotřeby (např. modul ještě nemá schválené oprávnění `usage:write`), modul ho už nezkouší každých 6 sekund, ale po 2 minutách a pauzu zdvojnásobuje až na hodinu; v logu modulu napíše, co schválit.
- **Log Contexica:** odmítnuté požadavky modulů na externí API (chybějící oprávnění, neplatný token, položka už zpracovaná…) se už nezapisují do `storage/logs/laravel.log` jako chyby s výpisem; modul je dostane jako odpověď 4xx jako dosud.

## [0.12.0] - 2026-10-18

### Přidáno
- **Nastavení modulů v Administraci → Moduly:** u modulu, který to umí, tlačítko **Nastavení**. Nahoře **Konektory** — karta pro každého poskytovatele s polem API klíče (hvězdičky), štítkem **Připojeno / Nepřipojeno / Chyba** (klíč ověří modul) a vlastním tlačítkem Uložit změny; pod nimi další nastavení (výběr konektoru, **model načtený od poskytovatele** tlačítkem Načíst, limity …) a tlačítko Ověřit nastavení. Pole si každý modul popisuje sám v `manifest.json`; každý modul má vlastní nastavení, takže spotřebu tokenů lze sledovat po modulech.
- API klíče a další nastavení se ukládají **šifrovaně**; klíč se po uložení už nikdy nezobrazí, nezapíše do logu ani do auditu (audit uvádí jen, která pole se změnila) a dostane ho jen modul, kterému patří.
- Aktivace modulu ukáže **blok konfigurace** (adresa Contexica, token, tajemství) ke zkopírování jedním tlačítkem — jediné, co se ještě vkládá do souboru modulu.
- AI modul: konektory Anthropic (Claude), OpenAI a kompatibilní servery, Ollama; seznam modelů podle zadaného klíče; nastavení z Administrace převezme do minuty bez restartu (hodnota v `.env` modulu má přednost).

## [0.11.0] - 2026-10-17

### Přidáno
- **Volitelný AI modul** (`modules/ai-suggest`, samostatná aplikace): navrhuje typ dokumentu, oddělení a hodnoty polí příchozích položek pomocí jazykového modelu — lokálního (Ollama, servery kompatibilní s OpenAI; data zůstanou ve vaší síti) nebo cloudového (Anthropic, jen po výslovném povolení a potvrzení). Návrh vždy potvrzuje člověk; do Contexica projdou jen hodnoty doslovně doložené textem dokumentu a typy a oddělení z katalogu. Pravidla zatřídění mají přednost. Limity požadavků a tokenů, vyloučení oddělení a typů, žádný text dokumentu v logu ani v databázi modulu. Příkazy `bin/ai-suggest check | serve | worker | status | retry-failed | purge | eval`, vzory služeb pro systemd a supervisor. Popis: `docs/ai-module.md`.
- **Příchozí** ukazují u návrhu modulu jistotu, krátké zdůvodnění a upozornění, že model viděl jen část textu.

### Změněno
- Externí API v1 (zpětně kompatibilně): návrh modulu může nést jistotu, zdůvodnění a příznak zkrácení textu; detail příchozí položky obsahuje `rule_suggestion` (co navrhují pravidla). Popis modulu smí mít předběžnou verzi (`1.0.0-dev`).
- **Uživatelské testy a kontrola instalace** (`composer user-tests`, `composer install-check`) ukládají výstupy každého běhu (zprávy, trasování, snímky, videa, logy) do vlastního adresáře `storage/e2e/runs/…/RRRR-MM-DD_HHMMSS/`; drží se posledních 5 běhů. Souhrn uvádí zvlášť prošlé, přeskočené (s důvodem) a selhané testy.

### Opraveno
- **Tep fronty se při zastavené frontě nehromadí:** plánovač zařadí úlohu tepu jen tehdy, když předchozí ještě nečeká ve frontě (nejvýše jedna za hodinu, dokud ji fronta nezpracuje). Dříve přibývala každou minutu jedna, takže po dni bez fronty jich čekalo přes tisíc. Stav systému dál rozliší „plánovač běží, fronta ne“.

## [0.10.0] - 2026-10-15

### Přidáno
- **Instalace bez předdefinovaných údajů:** `php artisan contexico:install` zkontroluje prostředí, vytvoří `APP_KEY` (existující nikdy nepřepíše), provede migrace a založí prvního správce (jméno, e-mail a heslo dotazem v terminálu nebo `--password-file`; heslo se nikdy nezadává na příkazové řádce). Opakované spuštění je bezpečné. Seeder v produkci žádné uživatele nevytváří.
- **Diagnostika `php artisan contexico:doctor`:** PHP a rozšíření, limity nahrávání, databáze (verze, FULLTEXT, `innodb_ft_min_token_size`, kolace, migrace), zapisovatelnost a volné místo, nástroje OCR a jazyky, fronta a plánovač, konfigurace, adresáře příchozích a modulů, bezpečnost v produkci — každá kontrola s radou, jak problém opravit; nic nemění a nevypisuje tajemství.
- **Tep fronty a plánovače** (`contexico:heartbeat` každou minutu): je vidět, zda fronta a plánovač opravdu běží.
- **Administrace → Stav systému:** verze, tep, kontroly prostředí s radami, počty (doklady, přílohy, úlohy ve frontě a neúspěšné, příchozí, aktivní moduly), poslední import a skenování modulů, neúspěšné úlohy (typ, čas, krátký kód chyby) a tlačítko „Zopakovat neúspěšné úlohy“ (nejvýše 500, zapisuje se do auditu).
- **Ukázková data** `php artisan contexico:demo-seed` na čisté instalaci (odmítne databázi se skutečnými daty): oddělení, typy Faktura a Smlouva s pravidly zatřídění a pravidly pro pole, workflow, doklady ve všech stavech a ukázkoví uživatelé `@example.test`; ukázková PDF v `examples/demo-files`.
- **Dokumentace pro správce:** `docs/instalace.md`, `docs/provoz.md` (nginx, PHP-FPM, fronta a plánovač jako služby, produkční nastavení), `docs/zalohy.md`, `docs/aktualizace.md`, `docs/vydani.md`; nové README pro první seznámení, `CONTRIBUTING.md`, `SECURITY.md`.
- **Kontrola před zveřejněním** `scripts/release-check.sh` (tajemství, osobní data, soubory, které do repozitáře nepatří, i v historii gitu), přehled licencí závislostí `scripts/licenses.sh`, kontrola čisté instalace `composer install-check`.

### Změněno
- **Rozhraní nenačítá nic z cizích serverů:** Alpine.js je součástí aplikace (dříve z CDN). Contexico nic neodesílá ven, pokud sami nezapnete modul a webhook.
- **Bezpečnostní hlavičky** na všech odpovědích (`nosniff`, zákaz vkládání do rámců, `Referrer-Policy`, `Permissions-Policy`) a **Content-Security-Policy** na stránkách.
- **Licence projektu: GNU AGPL v3 nebo novější** (`AGPL-3.0-or-later`, soubor `LICENSE`); dřívější „MIT“ bylo jen výchozí hodnotou ze šablony Laravelu a nikdo ho nezvolil.
- Testovací data používají jen smyšlené adresy `@example.test` a IČO, která nemohou patřit skutečné firmě.

### Opraveno
- Úklid dat scénářů maže i návrhy modulů u testovacích položek (dříve se kvůli nim úklid zastavil).

## [0.9.1] - 2026-10-15

### Fixed
- Webhooky: odpověď přijímače s tělem nad 64 KB se skutečně přeruší a doručení se zopakuje (`response_too_large`); omezení ve verzi 0.9.0 nefungovalo.

### Changed
- Limit pokusů o přihlášení je nastavitelný (`LOGIN_PER_MINUTE`, výchozí a produkční hodnota zůstává 5 za minutu na e-mail a IP). Vývojová instance, proti které běží viditelné scénáře, ho má zvýšený, aby scénáře nepadaly na limitu přihlášení.
- Testy doručování webhooků běží i proti skutečnému lokálnímu HTTP serveru (doručení, podpis, opakování, blokace privátní adresy bez spojení a připnutí spojení na prověřenou adresu).

## [0.9.0] - 2026-10-15

### Added
- **Moduly:** samostatné služby mimo Contexico popsané souborem `manifest.json` v adresáři `MODULES_PATH` (Contexico jejich kód nikdy nespouští). Registr se stavy Neaktivní / Aktivní / Vyžaduje schválení / Neplatný / Chybí, skenování každých 5 minut a tlačítkem „Obnovit seznam“, srozumitelné důvody neplatnosti a varování o neznámých polích. Užší popis se zúží sám, nová oprávnění, události nebo adresa webhooku čekají na schválení správcem (do té doby platí původní schválení a token).
- **Administrace → Moduly** (nahrazuje „Moduly – Připravujeme“): seznam s verzí, autorem, stavem, schválenými oprávněními, posledním použitím tokenu a stavem doručení; detail popisu; aktivace s výpisem oprávnění a jejich rizika a výslovným potvrzením, **token a podpisové tajemství se zobrazí jen jednou**; deaktivace, obnovení tokenu, potvrzení nových požadavků a log doručení (posledních 50).
- **Externí API v1** (`/api/ext/v1`, specifikace `docs/api/ext-v1.yaml`) s tokenem modulu (`ctx_…`, ukládá se jen otisk): číselníky, čtení dokladů, příloh, průběhu schvalování a příchozích položek, fulltextové hledání, zakládání konceptů jménem aktivního uživatele (s `Idempotency-Key`), úprava vlastních konceptů a nahrávání příloh k nim. Každá cesta vyžaduje schválený scope; jednotné chyby `{"error": {"code", "message"}}`, stránkování kurzorem, limit `EXT_API_PER_MINUTE`. Schvalovat, měnit workflow, uživatele ani nastavení přes externí API nelze.
- **Webhooky:** podepsané události (HMAC-SHA256, hlavička `X-Contexico-Signature`) o dokladech, přílohách a příchozích položkách, jen s identifikátory; doručení alespoň jednou s opakováním podle `MODULES_WEBHOOK_BACKOFF_SECONDS`, selhání v auditu, úklid starých doručení. Modul nedostane událost, kterou sám vyvolal. Ochrana SSRF: adresy v privátních sítích a localhost jsou zakázané, dokud správce nezapne `MODULES_ALLOW_PRIVATE_NETWORK`.
- **Návrhy zatřídění od modulů:** modul smí k příchozí položce poslat návrh typu, oddělení a hodnot polí (ověřené stejně jako při uložení dokladu). Pravidla mají přednost, moduly doplňují, co pravidla nenavrhla (mezi sebou podle času aktivace). Příchozí ukazují zdroj „Navrženo modulem {název}“, u polí v nápovědě. Návrhy mizí při zatřídění, zahození a deaktivaci modulu.
- Audit uvádí u akcí modulu „Modul X“ nebo „Modul X jménem Y“; filtr podle klienta. Nové události `module.*`, `webhook.delivery_failed`, `inbox.module_suggestion_*`.
- Dokumentace pro autory modulů `docs/modules.md` (popis, katalogy oprávnění a událostí, ověření podpisu v PHP, Node.js a Pythonu s testovacím vektorem) a ukázkové moduly `examples/modules/hello-webhook` a `suggest-demo` (PHP, spuštění přes `php -S`), každý s vlastním README.

### Changed
- Položka navigace **Moduly** je jen v sekci Administrace (běžný uživatel ji nevidí).
- Úklid dat scénářů maže i testovací moduly (odvolá token, smaže doručení a adresář ve vyhrazené složce `storage/scenario-modules`).

## [0.8.0] - 2026-10-14

### Added
- **Hodnoty polí:** čtení *řádek do hranice sloupce* (`line`) a *celý zbytek řádku* (`line_full`); **výskyt** první / n-tý (2–10) / poslední (`occurrence` 1…10, −1) pro kotvu i regulární výraz; **rozsah** „Hledat až za štítkem“ a „jen před štítkem“ (`scope_after`, `scope_before`, každý 0–5 štítků; chybí-li začátek rozsahu, nic se nenavrhne); až **10 štítků** na pravidlo. Nástroj „Vyzkoušet“ ukazuje použitý štítek, výskyt a rozsah.
- Stav skenu v Administrace → Import: `scan_requested_at`, `scan_started_at`, `scan_finished_at`; stránka po „Skenovat nyní“ sleduje průběh, ukáže výsledek a když sken do minuty nezačne, upozorní „Zpracování fronty zřejmě neběží“.
- `composer dev` spustí najednou web, frontu (`queue:listen`, vždy aktuální kód) a plánovač.
- Úklid dat scénářů vypíše počty a odmítne mazat víc než `SCENARIO_CLEANUP_MAX` (500) záznamů nebo cokoli staršího než začátek běhu.

- **Správa uživatelů** (Administrace → Uživatelé): vytvoření (bez hesla se vygeneruje dočasné heslo, zobrazí se jen jednou s tlačítkem Kopírovat), úprava jména, e-mailu a role, deaktivace s přehledem dopadu (kroky schvalování, úrovně workflow, přiřazené příchozí položky, pravidla zatřídění), reaktivace a reset hesla. Uživatele nelze smazat. Posledního aktivního správce nelze deaktivovat ani mu odebrat roli; správce nedeaktivuje ani neresetuje sám sebe.
- **Změna hesla** pro každého (navigace „Změna hesla“); s dočasným heslem je změna vynucená a do té doby nejde dělat nic jiného. Po změně hesla nebo resetu se ukončí ostatní přihlášení.
- Deaktivovaný uživatel se nepřihlásí („Účet je deaktivován“) a jeho otevřené relace i tokeny přestanou fungovat hned při dalším požadavku; jeho nové příchozí položky se odpřiřadí. Ve výběrech uživatelů se nenabízí, workflow s ním nejde uložit, při odeslání ke schválení se vynechá (úroveň bez aktivního schvalovatele se odmítne s důvodem), pravidla zatřídění, která ho přiřazují, se přeskočí. Existující hodnoty polí typu uživatel zůstávají a zobrazí se s „(neaktivní)“.
- Sekce **Zaseknutá schvalování** (aktivní kroky bez aktivního schvalovatele) v Administrace → Uživatelé; správce do kroku doplní aktivního schvalovatele.
- Pravidla hesla: aspoň 10 znaků, písmena i číslice (milník 1 žádná pravidla neměl). `TEMP_PASSWORD_LENGTH=16`.
- API: `/api/admin/users` (+ `{id}`, `impact`, `deactivate`, `reactivate`, `reset-password`), `PUT /api/me/password`, `GET /api/admin/approvals/stuck`; `/api/me` vrací `must_change_password`; `/api/users` vrací jen aktivní uživatele (s `include_inactive=1` i neaktivní s příznakem). Audit `user.*`.

- **Audit v rozhraní** (jen pro čtení): karta „Poslední aktivita“ na dashboardu ukazuje skutečné události (správce vše, ostatní své akce a události dokladů, které vidí; bez správcovských kategorií), detail dokladu má panel **Historie** („Načíst starší“), Administrace → **Audit** s filtry (od–do nejvýše 366 dní, uživatel, typ události nebo kategorie s tečkou, doklad) a rozbalením kontextu a IP. Události se zobrazují jako věty (cs/en); smazaný záznam jako „odstraněný záznam“. Stránkování kurzorem (žádný OFFSET ani COUNT nad celou tabulkou), nové čtecí indexy `audit_events`.
- **Audit dokladu pro správce:** v detailu dokladu tlačítko **Audit** (jen správce) otevře okno se všemi událostmi dokladu (čas, kdo, IP, typ) a u založení a úprav s tabulkou změn každé hodnoty — název, oddělení i každé pole metadat jako *doplněno / změněno / smazáno* s původní a novou hodnotou (data, částky s měnou, oddělení a uživatelé čitelně, neaktivní uživatel s „(neaktivní)“). Audit úprav dokladu proto nově ukládá i původní a nové hodnoty (`changes`) a audit založení počáteční hodnoty; starší události ukazují jen seznam změněných polí. Hodnoty vidí jen správce v tomto okně (historie dokladu a poslední aktivita je neukazují). API `GET /api/documents/{id}/audit` (admin).
- `settings.updated` zaznamenává i předchozí hodnotu. API `GET /api/audit`, `/api/audit/{id}` (admin), `/api/documents/{id}/history`, `/api/activity`; `AUDIT_PAGE_MAX=100`.

### Changed
- Limit požadavků API na uživatele je nastavitelný `API_PER_MINUTE` a výchozí hodnota se zvýšila ze 120 na 300 za minutu (detail dokladu načítá až 8 údajů najednou; při rychlém procházení dokladů se limit vyčerpal a stránka hlásila „Data se nepodařilo načíst“).
- Filtry (Audit, Doklady, Hledání, Uživatelé): pole i tlačítka mají stejnou výšku, pole se roztáhnou na celou šířku a tlačítka zaberou jen svou šířku u pravého okraje.
- Ukázková „Poslední aktivita“ na dashboardu nahrazena skutečnými událostmi.
- **Pořadí štítků rozhoduje** (vědomá změna chování pravidel s více štítky): štítky se zkoušejí v uvedeném pořadí, ne podle místa v textu — „Celkem k úhradě“ uvedené před „Celkem“ vždy vyhraje.
- Extrahovaný text: řada aspoň `CLASSIFY_LINE_GAP` (výchozí 3) mezer či tabulátorů uvnitř řádku se ukládá jako **tabulátor** (hranice sloupce), kratší jako jedna mezera. Týká se jen nově zpracovaných textů; starší přílohy přepočítá `php artisan contexico:index-files --all`. Hledání, ukázky i podmínky *obsahuje* berou tabulátor jako mezeru.
- Stávající pravidla s čtením „zbytek řádku“ se při aktualizaci převedla na *celý zbytek řádku* (`line_full`), takže dávají stejný výsledek jako dosud.
- „Skenovat nyní“, „Zopakovat“ a „Znovu navrhnout“ jen zařadí úlohu do fronty (202) a neblokují webový server. Opakované „Skenovat nyní“, když sken běží nebo čeká, vrací zprávu „Sken už běží“ (200), ne chybu 409.

## [0.7.3] - 2026-10-10

### Fixed
- Textová hodnota nalezená pravidlem přes více řádků se ukládá jako jeden řádek (zalomení a vícenásobné mezery se slučují).

## [0.7.2] - 2026-10-10

### Added
- Administrace → **Nastavení** s přepínačem **„Pravidlo čtyř očí“** (výchozí zapnuto = beze změny). Vypnuté: autor i odesílatel zůstávají mezi schvalovateli, pokud je workflow oddělení uvádí, a smějí doklad schválit; admin je smí i doplnit jako schvalovatele. Opětovné zapnutí zablokuje rozhodnutí autora i u rozběhnutého schvalování. Změna se zapisuje do auditu (`settings.updated`). API `GET|PUT /api/admin/settings` (admin), tabulka `settings`.
- `composer user-tests` po viditelných scénářích smaže z dev instance testovací data souborů, které prošly (krok UT-4, `scripts/scenario-cleanup.php`); data spadlých souborů zůstanou k prošetření. Scénáře dávají do názvů kód běhu a číslo souboru a zapisují kód do `storage/e2e/scenario-runs.txt`; Playwright ukládá JSON report.
- Hláška o úrovni bez schvalovatele odkazuje na nastavení. Testy `FourEyesSettingTest`, architektonický test P-17, scénář SC-59.

## [0.7.1] - 2026-10-10

### Fixed
- Návrh hodnot nedoplňoval data: čtení „slovo za štítkem“ bralo z `29. 9. 2026` jen `29` (a z částky `15 947,80 Kč` jen `15` — tiše špatná hodnota). U čísel, částek a dat se teď za štítkem čte celá hodnota a přijme se jen, když začíná hned za štítkem na stejném řádku.
- Extrahovaný text si zachovává řádky (normalizace slučuje mezery jen uvnitř řádku) a PDF se čte s `pdftotext -layout`, takže štítek a hodnota z dvousloupcové faktury jsou na stejném řádku a čtení „zbytek řádku“ funguje. Už uložené texty se změní až po novém zpracování (přílohy: `php artisan contexico:index-files --all`).

## [0.7.0] - 2026-10-07

### Added
- Milník 7: text příchozích položek se po převzetí extrahuje stejným jádrem jako přílohy (`StoredFileExtraction`, `InboxTextProcessor`, `inbox_item_texts`); po zatřídění se hotový text zkopíruje k příloze (OCR se neopakuje), po zatřídění a zahození se u položky smaže.
- Pravidla zatřídění (`classification_rules` + podmínky): zdroj název souboru/text, operátory obsahuje některý/všechny (celá slova, bez diakritiky, `*` = předpona) a regulární výraz, negace, pořadí, první vyhovující vyhrává, přeskočení pravidel s neaktivním typem/oddělením s důvodem, statistika shod. Automatické přiřazení jen nepřiřazené položky po převzetí.
- Pravidla pro pole typu (`field_extraction_rules`): kotva se štítky (čtení slova nebo zbytku řádku) a regulární výraz s jednou skupinou; převody čísel, částek s měnou, dat, výběru a odkazů jen při jednoznačnosti; důkaz (výřez do 80 znaků). Nejsou součástí verze typu.
- Rozhraní `SuggestionProvider` s jedinou implementací (pravidla), skládání poskytovatelů po atributech; uložený návrh (`inbox_item_suggestions`), „Znovu navrhnout“, hromadný přepočet (max 2000 položek na pozadí).
- Ochrana proti ReDoS: regulární výrazy kontrolované při uložení, vyhodnocení s `CLASSIFY_REGEX_BACKTRACK_LIMIT` a vypnutým JIT; chyba pravidlo pro položku přeskočí a označí.
- API `/api/classification-rules` (+ `reorder`), `/api/document-types/{id}/extraction-rules`, `/api/classification/test`, `/api/inbox/{id}/suggestion|field-suggestions|reclassify`, `/api/admin/classification/recompute`; seznam a detail příchozích položek vrací `text_status` a souhrn návrhu.
- Web: Administrace → Pravidla zatřídění s nápovědou a nástrojem „Vyzkoušet“ (náhled textu jen zde a jen adminovi), sekce „Automatické nalezení hodnoty“ v editoru typu, v Příchozí upozornění „Navrženo pravidlem …“, předvyplnění a označení „navrženo“ s důkazem, „Navrhnout hodnoty pro vybraný typ“ (nepřepisuje upravená pole), štítek navrženého typu v seznamu.
- Audit: `classification.*`, `inbox.text_extracted`, `inbox.text_extraction_failed`, `inbox.item_suggested`, `inbox.item_reclassify_requested`; `inbox.item_converted` navíc `rule_id` a počty `suggested/accepted/changed_fields` (bez hodnot).
- Konfigurace `CLASSIFY_*`, README sekce „Pravidla zatřídění a návrhy hodnot“, zadání M7 v `docs/milestones/`, skript `scripts/classification-benchmark.php`.
- Testy (+119): `RuleTextTest`, `FieldExtractionTest`, `RuleEngineTest`, `InboxTextExtractionTest`, `ClassificationApiTest`, `InboxSuggestionsTest` (vč. testu bez sítě a druhého poskytovatele), `Milestone7SchemaTest`, architektonické P-20; e2e `classification.spec.ts`; scénáře SC-50 až SC-58; fixture `klasifikace-faktura.pdf`.

### Changed
- `GET /api/me` vrací `meta.inbox_new`; navigace a karta „Příchozí k zatřídění“ ho čtou odtud (stránky už nespotřebovávají limit `throttle:app` dalším požadavkem — příčina zaseknutých scénářů v M6).
- `FileTextProcessor` používá společné jádro extrakce `StoredFileExtraction` (beze změny chování).
- Scénáře mají limit 30 s na navigaci a akce (dřív čekaly na přesměrování až 5 minut); `scripts/user-tests.sh` drží Chromium v projektu (`PLAYWRIGHT_BROWSERS_PATH=0`) a sám ho doinstaluje.

## [0.6.0] - 2026-10-06

### Added
- Milník 6, část B: import z adresáře. Sken kořene sledovaného adresáře (`contexico:inbox-scan`, plánovač každou minutu bez překryvu, ruční „Skenovat nyní“), originál se nejdřív přesune do `_zpracovano/RRRR/MM/` (u jiného souborového systému ověřená kopie s kontrolou velikosti a SHA-256) a teprve z archivní kopie se převezme do úložiště; odmítnuté soubory končí v `_odmitnuto/RRRR/MM/`. Ignorují se podadresáře, symbolické odkazy, skryté a dočasné soubory, soubory mladší než `INBOX_SETTLE_SECONDS` a soubory, které se během běhu mění. Zámek běhu, obnova přerušených převzetí, opakování, idempotence (o zpracování rozhoduje umístění souboru, ne hash).
- Příchozí položky (`inbox_items`): seznam a detail s náhledem, přiřazení uživateli (admin), zatřídění do konceptu dokladu stejnou službou a validací jako `POST /api/documents` (soubor se připojí jako jedna příloha bez duplikace v úložišti, extrakce textu běžnou cestou), zahození, opakování neúspěšných, štítek „Pravděpodobný duplikát“ (nic neblokuje). Viditelnost: admin vše, uživatel jen přiřazené (jinak 404).
- API `/api/inbox` (GET, `{id}`, `{id}/file`, `{id}/assign|convert|discard|retry`), `/api/admin/inbox/status`, `/api/admin/inbox/scan`; limit `INBOX_ADMIN_PER_MINUTE` pro administraci.
- Web: Příchozí (s počtem nových položek v navigaci), Administrace → Import, karta „Příchozí k zatřídění“ na dashboardu. Lokalizace cs/en.
- Audit: `inbox.item_imported`, `inbox.item_failed` (autor `null`), `inbox.item_assigned`, `inbox.item_converted`, `inbox.item_discarded`, `inbox.item_retry_requested`, `inbox.scan_requested`; bez cest a obsahu.
- Konfigurace `INBOX_*`, README sekce „Příchozí a import z adresáře“ a „Provoz → Import z adresáře“.
- Zadání milníků 1–7 v `docs/milestones/` (zdroj pravdy pro rozsah).
- Testy (+110): `InboxImportTest`, `InboxApiTest`, `InboxEdgeCasesTest`, `InboxPagesTest`, `InboxFilingSearchTest`, `Milestone6SchemaTest`, `InboxArchiveTest`, `SearchAcrossSourcesTest`, architektonické P-19; e2e `inbox.spec.ts`; viditelné scénáře SC-42 až SC-49 (jen nad vyhrazeným `SCENARIO_INBOX_PATH`).

### Changed
- Milník 6, část A: hledání napříč zdroji — každé slovo dotazu může být v jiném zdroji dokladu (název, metadata, kterákoli aktivní příloha); fráze v uvozovkách zůstává v jednom zdroji; `matched_in` obsahuje všechny zdroje se shodou; relevance je součet nejlepších skóre slov. Nápověda hledání a README upřesněny.
- Logika zakládání dokladu a uploadu přílohy vyčleněna do služeb `DocumentCreator`, `AttachmentStore`, `FileInspector` (beze změny chování); pole metadat formuláře jsou sdílená komponenta (`documents/_metadata-fields`).
- `scripts/user-tests.sh` ověřuje nastavení importu pro scénáře (`SCENARIO_INBOX_PATH`, `INBOX_SETTLE_SECONDS=0`).

## [0.5.0] - 2026-10-05

### Added
- Milník 5: extrakce textu z příloh na pozadí (job `ExtractFileText`, unikátní podle přílohy, 3 pokusy s rostoucím odstupem) za rozhraním `App\Extraction\TextExtractor`. PDF s textovou vrstvou přes `pdftotext`, skeny (méně než 20 znaků na stránku) přes `pdftoppm` 300 dpi + `tesseract`, PNG/JPEG přes `tesseract`, `text/plain` přímo; ostatní typy `skipped`. Procesy přes Symfony Process s polem argumentů, sdílený timeout, náhodně pojmenovaný dočasný adresář mazaný vždy, kontrola rozměrů obrázku před OCR (`too_large`), limit stránek OCR (zkrácení), normalizace a omezení textu na hranici znaku.
- Tabulka `document_file_texts` (stav `pending|processing|done|failed|skipped|removed`, metoda, stránky, text, příznak zkrácení, pevný kód chyby, pokusy) s FULLTEXT indexem; `documents.search_text` (skalární hodnoty metadat) s FULLTEXT indexem spolu s názvem, přepočet při každém uložení dokladu.
- `GET /api/search`: slova jako povinné předpony, fráze v uvozovkách, uživatelské operátory a stopslova InnoDB se zahodí, necitlivost na velikost písmen a diakritiku, filtry typu, oddělení a stavu, viditelnost přes stejný scope jako seznam dokladů (v SQL), výsledek po dokladech s `matched_in` a ukázkou jako pole fragmentů (bez HTML), počítanou jen pro aktuální stránku. Limit 60 požadavků/min.
- `GET /api/documents/{id}/files` se stavem zpracování; administrace `GET /api/admin/indexing`, `POST /api/admin/indexing/retry-failed`, `POST /api/documents/{id}/files/{fileId}/reindex` (admin, limit 30/min).
- Příkaz `php artisan contexico:index-files {--missing|--all} {--chunk=200}` (po dávkách, idempotentní, nemění stav ani `updated_at` dokladů).
- Audit: `file.text_extracted`, `file.extraction_failed` (autor `null`), `file.reindex_requested`, `indexing.retry_failed_requested`; bez textu. Hledání se neaudituje.
- Web: stránka Hledání a pole v záhlaví, sloupec „Text“ v přílohách detailu (průběžná aktualizace stavu, akce „Znovu zpracovat“ pro admina), administrace Indexace s varováním při chybějících nástrojích nebo jazycích OCR. Lokalizace cs/en.
- Testy: 230+ nových (celkem 1060+), skupina `extraction-binaries` se skutečnými nástroji a fixtures v `tests/Fixtures/extraction/` (generuje `make-fixtures.sh`), quality gate vypisuje počet přeskočených testů, `CONTEXICO_REQUIRE_BINARIES=1` z přeskočení dělá chybu. Playwright e2e `search.spec.ts` (fronta `sync`) a viditelné scénáře SC-34 až SC-41.
- Výkonový seeder `SearchBenchmarkSeeder` a `scripts/search-benchmark.sh` (10 000 dokladů, 30 000 příloh).
- README: sekce „Hledání a extrakce textu“ a „Provoz“ (balíky, fronta, systemd, dopočet, řešení chyb).

### Changed
- Odebrání přílohy v téže transakci smaže její extrahovaný text (stav `removed`).
- Tabulka příloh v detailu dokladu zalamuje akce, aby je nepřekrýval panel náhledu.
- Quality gate čte počet přeskočených testů i z JSON výstupu testů.
- `composer user-tests` (`scripts/user-tests.sh`): e2e a všechny viditelné scénáře jedním příkazem, padlé soubory po uvolnění limitu požadavků zopakuje; povinný krok na konci každého milníku. Scénáře běží ve viditelném okně prohlížeče, průběh `[hotovo/celkem] čas failed:N` se vypisuje živě i do `storage/e2e/user-tests.log`.
- Scénáře kontrolují přehled Ke schválení přes všechny stránky (`inApprovals()`), ne jen první.

### Fixed
- Extrakce maže vlastní mezivýsledky (`pdftotext`, `pdftoppm`) i při chybě, nespoléhá jen na úklid dočasného adresáře; z repozitáře odstraněny soubory, které testy zanechaly ve fixtures.

## [0.4.0] - 2026-10-04

### Added
- Milník 4: schvalovací workflow oddělení (`workflow_levels`, `workflow_level_approvers`) a instance schvalování doklad po dokladu (`approval_instances`, `approval_steps`, `approval_step_approvers`); workflow se při odeslání kopíruje (snapshot), pozdější změna workflow běžící schvalování neovlivní.
- Stavy dokladu `in_approval`, `approved`, `rejected`; stavový automat `App\Approvals\DocumentStateMachine` je jediné místo, které `documents.status` mění. `status` už není mass-assignable.
- API: `GET|PUT /api/departments/{id}/workflow` (admin), `POST /api/documents/{id}/submit`, `GET /api/documents/{id}/approval`, `POST .../approval/steps/{stepId}/approve|reject`, `POST .../approval/steps/{stepId}/approvers` (admin), `GET /api/approvals/pending`.
- Pravidla: autor ani odesílatel neschvaluje vlastní doklad (vyloučení z každé úrovně, 422 s názvem úrovně bez schvalovatele), role `admin` sama schvalovat nesmí, zamítnutí vyžaduje komentář (5–2000 znaků), rozhodnutí je konečné (409), rozhodování v transakci se zámkem řádků.
- Viditelnost: doklad vidí i každý, kdo je nebo kdy byl schvalovatelem v kterémkoli kole; schvalovatel doklad neupravuje (403). Cizí doklad dál 404.
- Audit: `workflow.updated`, `document.submitted`, `approval.step_approved`, `approval.step_rejected`, `approval.approver_added`, `document.approved`, `document.rejected` (bez komentářů), zápis ve stejné transakci jako přechod.
- Web: editor workflow v administraci oddělení, panel Schvalování v detailu dokladu (kola, kroky, komentáře, Schválit/Zamítnout, Doplnit schvalovatele), stránka Ke schválení, skutečná karta „Čeká na schválení“ na dashboardu, nové stavy ve filtru seznamu. Lokalizace cs/en.
- Konfigurace `WORKFLOW_MAX_LEVELS` (5) a `WORKFLOW_MAX_APPROVERS_PER_LEVEL` (10).
- Policy `DocumentPolicy`, 142 testů navíc (celkem 829), architektonické testy P-17.
- E2E (Playwright, headless) specifikace schvalování a viditelné scénáře SC-20 až SC-27.

### Changed
- Detail dokladu má vedle údajů panel s náhledem přílohy (PDF a obrázky; ostatní typy nabídnou stažení) a lištu tlačítek nad náhledem, zatím jen s tlačítkem Stáhnout. Náhled používá stávající stažení přílohy (zapisuje se do auditu jako stažení). Nový vzhled: flat/Metro styl.
- Úprava dokladu a příloh je povolena ve stavech `draft` a `rejected`; jinak 409 (i pro admina), a to dřív než validace těla.
- Položka „Ke schválení“ v navigaci už není placeholder; demo karta „Čeká na schválení“ z dashboardu odstraněna.
- Hláška 409 u úprav: „Only draft or rejected documents can be changed.“

## [0.3.1] - 2026-10-04

### Fixed
- `document_type_id` a `department_id` s hodnotou `true` vracely 422 bez popisu chyby (při debug režimu i se stack trace); nyní běžná validační chyba. Typ dokladu se načítá stejným převodem čísla jako ve validaci (REVIEW-M3-1, nález 1).
- Zakládání dokladů stejného typu se zbytečně řadilo za sebe (exkluzivní zámek typu); nyní sdílený zámek, ochrana proti souběžné změně typu zůstává (nález 2).

### Added
- Samostatný limit uploadu příloh `DOCUMENTS_UPLOADS_PER_MINUTE` (výchozí 20 za minutu na uživatele) (nález 3).
- `TRUSTED_PROXIES` pro správnou IP klienta v audit logu za reverzní proxy; výchozí bez důvěry (nález 4).
- Test tokenu smazaného uživatele u endpointů dokladů (nález 5); celkem 687 testů.

## [0.3.0] - 2026-10-04

### Added
- Milník 3: doklady (`documents`) s metadaty v JSON podle definice typu; doklad si pamatuje verzi typu (`type_version`) a validuje se i zobrazuje podle ní. Jediný stav `draft`.
- Validace metadat podle datového typu pole (`text`, `number`, `date`, `amount` s měnou z číselníku, `select`, `department_ref`, `user_ref`); neznámé klíče se odmítnou, povinnost se vynucuje.
- Přílohy: upload, seznam, stažení a logické odebrání přes úložištní abstrakci `DocumentStorage` (privátní disk `documents`). Typ souboru z obsahu (`finfo`), allowlist, limity velikosti a počtu z `.env`, sanitizace názvu, bezpečné hlavičky při stažení, 503 při výpadku úložiště.
- Audit log (`audit_events`, append-only): `document.created`, `document.updated` (jen změněné klíče), `document.file_uploaded`, `document.file_downloaded`, `document.file_removed` s autorem, IP a časem.
- API `/api/documents` (filtry, stránkování, řazení), `/api/documents/{id}/files`, `GET /api/users` (id, name).
- Web: seznam dokladů s filtry, formulář generovaný z definice typu (přílohy už při zakládání), detail s přílohami, úprava. Položka Dokumenty v navigaci, karta „Dokumenty celkem“ ze skutečného počtu.
- Rate limiter `app` (120/min na uživatele) pro doklady a číselníky.
- 212 testů navíc (celkem 671), architektonické testy P-14 až P-16.

### Changed
- Čtecí `GET /api/document-types`, `GET /api/document-types/{id}` a `GET /api/departments` jsou dostupné všem přihlášeným (formulář dokladu); zápisy dál jen admin.
- Disk `local` už nevystavuje routu `storage/{path}`.
- Karta „Dokumenty celkem“ už není placeholder.

### Notes
- Výchozí PHP `upload_max_filesize` (2M) je nižší než limit 20 MB; viz README.

## [0.2.4] - 2026-10-04

### Changed
- `code` typu dokumentu je po vytvoření neměnný: `PUT /api/document-types/{id}` ho přijme jen beze změny (nebo vynechaný), jinak 422 s lokalizovanou hláškou; v editoru je pole jen pro čtení (REVIEW-M2-1, nález 3).
- Název oddělení musí být unikátní bez ohledu na velikost písmen, i vůči neaktivním oddělením; vynuceno validací i unikátním indexem `departments.name` (nález 5).

### Fixed
- Quality gate (QG-5) čte počet testů i z JSON výstupu testů (v některých prostředích hlásil 0).

### Added
- 15 nových testů; celkem 459.

## [0.2.3] - 2026-10-04

### Fixed
- Změna pořadí možností u pole `select` se nyní uloží (dříve ji API potvrdilo, ale v databázi zůstalo staré pořadí). Pořadí možností je kosmetická změna, nevytváří novou verzi typu (REVIEW-M2-1, nález 1).
- Filtr `?active=` u seznamů typů a oddělení přijímá i `true`/`false` (nález 4).

### Added
- Rate limiting admin API: 120 požadavků za minutu na uživatele (`throttle:admin`) (nález 2).
- 13 nových testů (pořadí možností, filtr, throttling); celkem 444.

### Changed
- README: tabulka admin API a filtrů, `context.md`: lokalizace, číselník měn a limit (nález 6); upraveny křehký a duplicitní test (nález 7).

## [0.2.2] - 2026-10-03

### Added
- Číselník měn pro pole typu `amount`: tabulka `currencies` (ISO 4217 kód jako klíč, CZK + 20 nejobchodovanějších měn), `GET /api/currencies` pro přihlášené uživatele, lokalizované názvy a zkratky v `lang/{cs,en}/currencies.php` (v češtině `CZK` = „Kč“).
- `CurrencyApiTest` (23 testů) a architektonický test úplnosti překladů.

## [0.2.1] - 2026-10-03

### Changed
- Lokalizace dokončena podle zadání milníku 2: dashboard, přihlášení a odhlášení čerpají texty z `lang/{cs,en}/dms.php`; demo data dashboardu jsou klíče překladů; `<html lang>` podle locale.
- Přidán `lang/cs/validation.php` (a `lang/en/validation.php` s názvy polí); dynamická pole typu dokumentu mají lokalizované názvy v hláškách (`DocumentTypeRequest::attributes()`).

### Added
- `LocalizationTest` a architektonické testy P-12 (žádný natvrdo český text v šablonách, pokrytí validačních pravidel překladem, parita klíčů).

## [0.2.0] - 2026-10-03

### Added
- Milník 2: administrace typů dokumentů s variabilními metadatovými poli (`text`, `number`, `date`, `amount`, `select`, `department_ref`, `user_ref`) a číselníku oddělení.
- Verzování definice typu: strukturální změna polí zvýší `document_types.version`, předchozí verze zůstává v `document_type_fields` a je dostupná přes `GET /api/document-types/{id}?version=N`.
- API: `/api/document-types` (index, store, show, update, deactivate) a `/api/departments` (index, store, update, deactivate), vše za middleware `admin` (403 pro roli `user`).
- Web UI: Typy dokumentů (seznam, dynamický editor polí), Oddělení; navigace v dashboardu (sekce Administrace nahrazuje placeholder Nastavení).
- Lokalizace UI textů přes `lang/cs/dms.php` a `lang/en/dms.php`; výchozí locale `cs`.
- `departments.active`, tabulky `document_types`, `document_type_fields`, factories.

### Changed
- Dashboard používá sdílený layout `layouts/app`.


## [0.1.1] - 2026-09-30

### Security
- `/dashboard` je nyní chráněn na serveru (`auth` middleware); nepřihlášený dostane 302 na `/login` a chráněný obsah se nevygeneruje. Dříve přesměrovával až JavaScript (ISSUE-1).
- Webové UI používá Sanctum stateful session (httpOnly cookie + CSRF token) místo tokenu v `sessionStorage`; `POST /api/login` ze stateful klienta token nevydává. Externí klienti dál používají Bearer token.

### Added
- Pre-commit hook (`scripts/pre-commit`, instalace `scripts/install-git-hooks.sh`) spouští quality gate před každým commitem.
- 20 nových testů (session auth, CSRF, architektonické testy P-9): celkem 144.

## [0.1.0] - 2026-09-30

### Added
- Laravel 13 skeleton, MariaDB, Laravel Sanctum.
- Tabulka `users` s rolí (`admin`, `user`), prázdná tabulka a model `departments`, seed prvního administrátora z `.env`.
- REST API: `POST /api/login`, `POST /api/logout`, `GET /api/me`, `GET /api/health`, rate limiting loginu.
- Webové UI (Blade + Alpine.js): `/login`, `/logout`, `/dashboard` s ukázkovými daty a navigací "Připravujeme".
- Feature testy (API, seed, webové stránky).
