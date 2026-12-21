# ai-suggest — AI modul pro Contexico

[English](README.md) · Česky

Volitelný modul, který navrhuje typ dokumentu, oddělení, hodnoty polí a (od 0.15.0) shrnutí příchozích položek.
Co dělá, kam jdou data a jak ho zapnout popisuje [`docs/administrace.md`](../../docs/administrace.md#ai-modul);
princip modulů [`docs/modules.cs.md`](../../docs/modules.cs.md). Tento soubor je jen o instalaci a vývoji.

Shrnutí (`summary`, 2–4 věty, první věta předmět dokladu) je parafráze: validátor ho jen vyčistí (bez značek
a řídicích znaků, celé věty do 600 znaků, kratší než 10 znaků zahodí), ale **nelze ho ověřit** doslovnou oporou
v textu jako hodnoty polí — potvrzuje ho člověk v Příchozích a nikdy neovlivní typ, oddělení ani pole.
`bin/ai-suggest eval` u fixtur s `summary_keywords` vypíše podíl shrnutí, která zmiňují aspoň jedno očekávané slovo.

Délka textu pro model (od Contexica 0.33.0): u návrhu polí dostane model nejvýš `Config::maxInputChars()` znaků textu
položky. Platí pole „Nejvýše znaků textu pro model“ (`max_input_chars`; `AI_MAX_INPUT_CHARS` v `.env` modulu nebo
v prostředí má přednost); hodnotu mimo 2 000–100 000 (`INPUT_CHARS_MIN`, `INPUT_CHARS_MAX`) modul upraví na nejbližší
mez. Prázdné pole, 0 nebo neplatná hodnota = výchozí podle konektoru: `anthropic` 100 000 (`CLOUD_INPUT_CHARS`, celý
text i dlouhé smlouvy), ostatní 12 000 (`INPUT_CHARS_DEFAULT`). Stejný limit používají `bin/ai-suggest check`
i `eval`; Ověřit nastavení ho ukáže i s původem (výchozí pro konektor, z Administrace, z `.env` modulu). Pole
v manifestu nemá `default` (jinak by Contexico výchozí číslo poslalo modulu vždy) a jeho `min`/`max` musí sedět
s konstantami `Config` a s mezemi jádra pro AI u dokladu (hlídá test jádra `tests/Feature/DocumentAssistantTextTest.php`).
Delší text dostane model jako začátek (nejvýš 75 % místa) a konec spojené značkou `[…]` (`PromptBuilder::shorten`):
začátek končí na konci řádku, jinak před mezerou, konec začíná na začátku řádku, jinak za mezerou (hledá se nejvýš 200
znaků od řezu, jinak řez po znacích); výsledek není nikdy delší než limit. U zkráceného textu validátor hledá citace
hodnot, odkazů i souvislostí zvlášť v začátku a v konci, citace přes `[…]` neprojde. Ollama dostane u návrhu polí,
souhrnu i otázky k dokladu velikost okna `num_ctx`: bajty promptu / 2 + 2 048 tokenů na odpověď, nahoru na mocninu
dvou, v mezích 4 096–131 072 (bez ní Ollama dlouhý prompt tiše zkrátí; mocniny dvou, protože každá změna okna znamená
nové načtení modelu); u Ollamy na stroji jen s procesorem viz Minimální konfigurace pro Ollamu v příručce.
OpenAI-kompatibilnímu serveru modul okno neposílá, nastavuje se na serveru. Řádek úlohy v `ai-suggest.log` má u úloh,
které volaly model, `truncated` a `text_chars` (jen příznak a počet znaků celého textu, nikdy text) a jádro zapíše
`truncated: true` do auditu `inbox.module_suggestion_set`.

Odkazy na jiné doklady (`references`, od Contexica 0.18.0): když katalog typů obsahuje `linking`, model navíc vrátí
čísla jiných dokladů, na která text odkazuje (ne vlastní číslo). Validátor pustí jen cílový typ zvoleného typu, číslo
celé v doslovné citaci z textu a číslo podle pravidel propojení jádra (`src/Suggestion/ReferenceRules.php`, kopie
pravidel jádra); zahozené odkazy jsou jen kódy v logu. Úplná pravidla model přeskočí jen u typu bez cílů propojení
nebo když pravidla našla aspoň jeden odkaz — u typů s propojením se tedy model volá častěji. Případy `NN-link-*`
v `eval/fixtures` generuje `php tests/Fixtures/linking/make-fixtures.php` (sada propojení jádra);
`bin/ai-suggest eval --references FILE` uloží odkazy, které prošly validátorem, pro měření v jádře
(`LINKING_AI_REFERENCES=FILE php artisan test --filter=references_of_the_ai_module`). Zmínky bez čísla (`relations`,
od Contexica 0.19.0) vyhodnocení počítá jen s `bin/ai-suggest eval --relations` nebo `AI_RELATION_HINTS=1`: nalezené,
chybné a chybějící podle typu a citátu; citát se počítá jako nalezený, když očekávaný obsahuje, nebo je jeho částí se
všemi jeho čísly a aspoň polovinou jeho písmen (samotné slovo, samotné datum ani jiné místo se stejným datem ne).

Návrh slov pro typ (`linking_words`, od Contexica 0.19.0; schopnost ohlášená v `manifest.json` pod `capabilities`,
starší jádro ji ignoruje): na kliknutí správce v Propojení typu odpovídá `bin/ai-suggest serve` na podepsaný dotaz
`POST /linking-words` (`src/Settings/LinkingWords.php`). Model dostane jen název, kód a pole typu, dnešní slova a
štítky a názvy a kódy cílových typů — žádné doklady; volá se nejvýše 25 s (o 5 s méně, než čeká jádro, a o čas dotazu strávený před voláním), v cenových
limitech a se záznamem spotřeby jako ve workeru. Odpověď má přísné schéma a modul ji vyčistí (délky, duplicity, dnešní
hodnoty, jen cílové typy z dotazu, velikost do limitu jádra). Přepínač **Návrh slov pro typ** (výchozí zapnuto,
`AI_LINKING_WORDS=0` v `.env` ho vypne); testovací poskytovatel `fake` odpovídá podle pravidel `linking_words` ve fixtuře,
jinak deterministicky z popisu typu.

## Asistent filtrů (od Contexica 0.23.0)

Schopnost `filter_assistant` (ohlášená v `manifest.json` pod `capabilities`, starší jádro ji ignoruje): uživatel
seznamu Dokumenty napíše otázku a na jeho kliknutí odpovídá `bin/ai-suggest serve` na podepsaný dotaz
`POST /filter-assistant` (`src/Settings/FilterAssistant.php`, nejvýš 64 KB) návrhem filtrů.

- **Co jde modelu:** otázka, včetně jmen, která do ní uživatel napíše, a katalog: seznam typů, polí (i voleb
  výběrových polí), oddělení a stavů (k tomu slovník období, kódy aktivních měn a dnešní datum). **Nikdy obsah
  dokladů ani registr obchodních partnerů.** Otázka i katalog jsou v promptu v blocích s náhodným nonce jako data,
  ne pokyny. Podle nastavení modulu může model běžet mimo vaši síť (cloud).
- **Přepínač Asistent filtrů** (Administrace → Moduly → Nastavení) je ve výchozím stavu **vypnutý**; po zapnutí ho
  mohou použít všichni uživatelé seznamu. `AI_FILTER_ASSISTANT=1` v `.env` modulu ho zapne, `0` vypne a Administrace
  ho pak ukáže zamčený. Bez hodnoty v Administraci i v `.env` platí `0`. Zapnutý má být jen u jednoho modulu.
- **Limity:** dotazy se počítají do limitů modulu (`max_requests_per_hour`, `max_requests_per_day`,
  `max_tokens_per_day`) a do Spotřeby jako volání workeru; vyčerpaný limit modul ohlásí bez volání modelu. Pro cloudový
  model platí ve výchozím stavu jen 30 požadavků za hodinu; denní limity požadavků ani tokenů výchozí nejsou (0 = bez
  limitu) — kdo je chce, nastaví je v Nastavení modulu nebo v `.env` (`AI_MAX_REQUESTS_PER_DAY`,
  `AI_MAX_TOKENS_PER_DAY`). Lokální model nemá výchozí limity žádné. Model se
  volá nejvýš 15 s (o 5 s méně, než čeká jádro, a o čas dotazu strávený před voláním).
- **Odpověď** má přísné schéma s výčty id typů a oddělení, klíčů polí, stavů, období a měn z katalogu. Modul ji
  vyčistí: zahodí id a klíče mimo katalog, pole jiného typu, operátory nevhodné k datovému typu pole, neplatná data,
  čísla, měny a volby, příliš dlouhé texty a obchodního partnera u typu, který partnery nesleduje; počet zahozených
  hodnot vrátí jako `dropped` a odpověď zkrátí na velikost, kterou jádro přijme. Jádro návrh ověří znovu a nic se
  nepoužije, dokud uživatel neklikne Použít filtry.
- **Soukromí v modulu:** otázku ani odpověď modul nezapisuje do logu ani do své databáze, ani s
  `AI_DEBUG_LOG_PROMPTS=1`; počítají se jen počty volání a tokenů.
- **Testovací pravidla:** poskytovatel `fake` odpovídá podle `filter_assistant.rules` ve fixtuře (`contains` hledá
  v textu otázky, ne v katalogu; vyhraje první shoda), jinak podle `filter_assistant.default`, jinak návrhem bez
  filtrů. Klíč `delay_ms` ve fixtuře (nejvýš 15 000) zdrží odpověď jako pomalý model — jen pro měření souběhu.
  Výstup fixtury má tvar odpovědi modelu („bez hodnoty“ = `0`, `""` nebo `false`) a čistí se stejně:

```json
{"filter_assistant": {"rules": [{"contains": "Netkraj", "output": {"document_type_id": 3, "department_id": 0, "status": "",
  "partner": "Netkraj", "without_partner": false, "created": {"period": "this_year", "from": "", "to": ""},
  "fields": [{"key": "due_date", "period": "", "from": "", "to": "2026-11-17", "min": "", "max": "", "currency": "",
  "value": "", "contains": "", "equals": ""}]}}]}}
```

## AI u dokladu (od Contexica 0.25.0)

Schopnost `document_assistant` (ohlášená v `manifest.json` pod `capabilities`, starší jádro ji ignoruje): v detailu
dokladu si uživatel nechá navrhnout souhrn nebo se na doklad zeptá a na jeho kliknutí odpovídá `bin/ai-suggest serve`
na podepsaný dotaz `POST /document-assistant` (`src/Settings/DocumentAssistant.php`, úloha `summary` nebo `question`,
tělo nejvýš 256 KB; ostatní trasy dál 64 KB).

- **Přepínač AI u dokladu** (Administrace → Moduly → Nastavení) je ve výchozím stavu **vypnutý**.
  `AI_DOCUMENT_ASSISTANT=1` v `.env` modulu ho zapne, `0` vypne a Administrace ho pak ukáže zamčený. Bez hodnoty
  v Administraci i v `.env` platí `0`. Kdo smí kliknout, hlídá jádro: shrnout (a souhrn uložit) jen autor dokladu
  nebo správce, ptát se každý, kdo doklad vidí.
- **Co jde modelu:** jen to, co jádro poskládá z jednoho otevřeného dokladu — údaje (název, typ, oddělení, stav, datum
  založení, pole s popisky, obchodní partneři, u otázky i uložené Shrnutí) a texty aktivních příloh s jejich názvy,
  u otázky navíc otázka a nejvýš 3 předchozí výměny rozhovoru. Komentáře schvalování, historii ani propojené doklady
  ne. Modul sám žádný doklad nečte (nové oprávnění ext API nemá). Vše je v promptu v blocích s náhodným nonce jako
  data, ne pokyny. Délku textu omezí jádro podle „Nejvýše znaků textu pro model“ z Administrace (2 000–100 000;
  prázdné pole = 12 000, výchozí hodnota podle konektoru platí jen pro Příchozí) a u dlouhého dokladu vybere části
  nejbližší otázce; menší `AI_MAX_INPUT_CHARS` v `.env` modulu text zkrátí ještě víc (tady bez úpravy na meze rozsahu,
  0 = bez dalšího ořezu). Zkrácený text = `complete: false`.
- **Kam text jde:** podle nastavení modulu může model běžet mimo vaši síť (cloud). Odpověď, i chyba po předání textu
  poskytovateli, nese `leaves` (`cloud`, `remote`, `local` nebo `fake`, stejné rozlišení jako `bin/ai-suggest status`);
  jádro z něj uživateli ukáže, kde text zpracoval model.
- **Modul mimo vaši síť jen přes https:** na veřejné adrese pošle jádro modulu text dokladu jen přes `https://`. Na
  `http://` dotaz neodešle (`insecure_remote`, uživatel uvidí, že AI modul běží na nešifrované adrese) a AI u dokladu
  s takovým modulem nefunguje. Modul na tomto serveru nebo v místní síti (výchozí `127.0.0.1:9301`) smí běžet
  na `http://`.
- **Vyloučená oddělení a typy** (Nenavrhovat pro oddělení / typy dokumentů, `AI_EXCLUDE_*`) jsou tady **skutečný
  filtr**: u dokladu vyloučeného oddělení (podle názvu) nebo typu (podle kódu) jádro tlačítka neukáže a nic nepošle.
  Hodnoty z `.env` modulu jádro nevidí, takový dotaz proto odmítne modul (`excluded`) dřív, než zavolá model.
  U Příchozích je to od Contexica 0.34.0 také filtr před odesláním: jádro modulu nevydá text položky, kterou pravidla
  zatřídí do vyloučeného oddělení nebo k vyloučenému typu, nebo které při vyloučených odděleních oddělení nepřidělí
  (při vyloučených typech: kterou nezatřídí); odpoví 403 `item_excluded` / `item_unclassified` a worker úlohu přeskočí
  (`excluded_by_core` / `unclassified_by_core`, bez opakování a bez volání modelu). Stejné pravidlo uplatní worker sám
  s účinným nastavením (`.env` má přednost) dřív, než čeká na limit a přečte text (`excluded_department`,
  `excluded_type`, `unclassified`).
- **Termín a fronta:** jádro čeká nejvýš 60 s a posílá absolutní termín (`limits.deadline`). `bin/ai-suggest serve`
  je jeden proces a dotazy vyřizuje **jeden po druhém** — mezitím čekají i webhooky Příchozích a `/options`, `/check`
  správce. Když termín uplyne dřív, než modul dotaz převezme, model se nevolá (`deadline_passed`); jinak model běží
  nejvýš `min(AI_TIMEOUT, termín − 5 s)`. Zrušení v prohlížeči zastaví jen čekání stránky, modul dotaz dokončí.
  Pro víc uživatelů najednou provozujte modul za nginx a PHP-FPM jako u asistenta filtrů.
- **Limity:** dotazy se počítají do limitů modulu a do Spotřeby jako Příchozí a asistent filtrů; vyčerpaný limit modul
  ohlásí bez volání modelu (`limit_reached`). Tyto limity jsou **společné s Příchozími**: když je vyčerpají
  dotazy u dokladů, nové položky Příchozích počkají, až se limit uvolní. Pro Anthropic (cloud) platí ve výchozím stavu
  jen 30 požadavků za hodinu — bude-li AI u dokladu používat víc lidí, zvyšte „Nejvýše požadavků za hodinu“
  (`AI_MAX_REQUESTS_PER_HOUR`) nebo použijte lokální model. Jádro navíc pustí jednomu uživateli nejvýš 10 dotazů
  za minutu (`DOCUMENT_ASSISTANT_PER_MINUTE` v `.env` Contexica).
- **Nic se neukládá ani neloguje:** otázku, historii, text dokladu ani odpověď modul nezapisuje do logu ani do své
  databáze, ani s `AI_DEBUG_LOG_PROMPTS=1`; počítají se jen počty volání a tokenů.
- **Záznam v Auditu:** každý pokus poslat doklad modulu (souhrn i otázka, i neúspěšný, vypršelý nebo zrušený
  v prohlížeči) zapíše jádro jako `document.assistant_used`: kdo, kdy, u kterého dokladu, výsledek, kam text šel
  (`leaves`), počet znaků textu a zda byl celý. Otázku, odpověď ani text dokladu nikdy. Záznam vidí jen správce
  (Audit a audit dokladu), v historii dokladu není.
- **Testovací pravidla:** poskytovatel `fake` má sekce `document_summary` a `document_question`; vyhraje první pravidlo,
  jehož podmínky platí (`question_contains` v otázce, `text_contains` v údajích a textech příloh), a jeho `output` se
  vrátí tak, jak je (i s citací, kterou jádro neověří); jinak `default`, jinak začátek dokladu jako souhrn nebo „v dokladu
  to není“. Vlastní `delay_ms` sekce smí být až 60 000 (jen pro tyto úlohy).

## Instalace

Požadavky: PHP 8.3 s rozšířeními `curl`, `json`, `mbstring` a **`pdo_sqlite`** (fronta úloh je soubor SQLite
v `AI_DATA_DIR`). Chybí-li `pdo_sqlite`: `sudo apt install php8.3-sqlite3` (Debian/Ubuntu), `sudo dnf install
php-pdo` (Fedora/RHEL), jinde `extension=pdo_sqlite` v `php.ini`; `bin/ai-suggest check` to ohlásí.

```bash
cd modules/ai-suggest
composer install --no-dev
cp .env.example .env        # vyplňte podle docs/administrace.md (AI modul)
bin/ai-suggest check        # ověří konfiguraci, model, API Contexica a tajemství webhooku
```

Popis modulu pro Contexico je `manifest.json` — zkopírujte adresář s ním do `MODULES_PATH` (název adresáře
`ai-suggest`) a modul aktivujte v Administrace → Moduly.

Do `.env` stačí blok konfigurace z aktivace (`CONTEXICO_URL`, `CONTEXICO_TOKEN`, `CONTEXICO_WEBHOOK_SECRET`);
konektory (API klíče), model a limity se zadávají v Administraci → Moduly → Nastavení (popsané v
`manifest.json`: `setting_groups`, `settings`); Contexico je ukládá šifrovaně a klíč poskytne modulu jen na
potvrzené adrese. Hodnota v `.env` má přednost a Administrace takové pole ukáže zamčené. Spotřebu tokenů modul
hlásí do Contexica jen jako počty (oprávnění `usage:write`, záložka Spotřeba).

Spuštění: `bin/ai-suggest serve` (webhooky, výchozí `127.0.0.1:9301`) a `bin/ai-suggest worker` (zpracování
fronty) jako služby — vzory `deploy/ai-suggest-serve.service`, `deploy/ai-suggest-worker.service` (systemd)
a `deploy/supervisor.conf`; služby vašeho uživatele (systemd --user) s cestami tohoto modulu připraví
`bin/ai-suggest install-user-services` (nic nespouští, příkazy k zapnutí vypíše). Stav: `bin/ai-suggest status`; selhané úlohy znovu: `retry-failed`; úklid:
`purge`. Podrobnosti v [`docs/administrace.md`](../../docs/administrace.md#provoz-ai-modulu).

Nebo je spouští a hlídá Contexico (Nastavení → Služby při startu, [příručka](../../docs/administrace.md#služby-při-startu)):
do adresáře `SERVICES_PATH` Contexica (výchozí `storage/services`) uložte dva soubory, `cwd` = cesta k tomuto modulu.

`ai_suggest_serve.json`:

```json
{"name": {"cs": "AI modul — příjem událostí", "en": "AI module — receiving events"}, "command": ["{php}", "bin/ai-suggest", "serve"], "cwd": "/cesta/k/modules/ai-suggest", "detect": "/ai-suggest\\/public\\/index\\.php|bin\\/ai-suggest\\x00serve/"}
```

`ai_suggest_worker.json`:

```json
{"name": {"cs": "AI modul — zpracování návrhů", "en": "AI module — processing suggestions"}, "command": ["{php}", "bin/ai-suggest", "worker"], "cwd": "/cesta/k/modules/ai-suggest"}
```

## Vývoj

```bash
composer install
composer quality            # lint, Pint, PHPStan level 8, testy s pokrytím ≥ 90 %, composer audit
bin/ai-suggest eval         # vyhodnocení nastaveného modelu na sadě eval/fixtures (--json, --references FILE, --relations)
```

Testy nikdy nevolají skutečné modely: poskytovatelé se testují proti místnímu zástupnému serveru a
vyhodnocení s poskytovatelem `fake` (`AI_PROVIDER=fake`, jen s `AI_ENV=testing`). Sada `eval/fixtures` je
uměle vytvořená (smyšlené firmy, čísla a osoby; IČO s neplatným kontrolním součtem), viz `eval/fixtures/catalog.json`
a `expected.json` u každého dokumentu.

`bin/ai-suggest eval` používá stejnou délku textu jako worker (`Config::maxInputChars()`), okna jde porovnat proměnnou
prostředí, např. `AI_MAX_INPUT_CHARS=12000 bin/ai-suggest eval`. U případu s úspěšným voláním vypíše v chybách
chybějící a chybná pole (`<případ>: missing fields …`, `<případ>: wrong fields …`; jen klíče, bez hodnot a textu).
Případy `104-smlouva-dlouha-hodnoty-uprostred` (česky) a `105-contract-long-values-in-middle` (anglicky) jsou smlouvy
o ~30 000 znacích s cenou a platností uprostřed: s oknem 12 000 je model nevidí, s výchozím oknem pro Anthropic ano.
