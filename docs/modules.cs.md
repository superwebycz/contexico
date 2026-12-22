# Moduly pro Contexico — průvodce autorem modulu

[English](modules.md) · Česky

Modul je **samostatná služba mimo Contexico** (jiný proces, jiný stroj nebo jiný jazyk). Contexico jeho kód
**nikdy nespouští ani nečte** — z adresáře modulu čte jen `manifest.json`. Modul s Contexicem mluví jen přes
**externí API v1** (`/api/ext/v1`, specifikace [`docs/api/ext-v1.yaml`](api/ext-v1.yaml)) a dostává
**podepsané webhooky** o událostech. Skutečný modul postavený tímto způsobem je volitelný AI modul ([`administrace.md`](administrace.md#ai-modul)).
Postup pro správce (zapnutí, aktivace, nastavení, spotřeba) je v [Příručce správce](administrace.md#moduly).

## Životní cyklus

1. **Skenování** — správce zkopíruje adresář modulu do `MODULES_PATH`; Contexico ho najde při plánovaném
   skenování (každých 5 minut) nebo po „Obnovit seznam“ v Administrace → Moduly. Platný popis = stav
   *Neaktivní*, neplatný = *Neplatný* s kódem důvodu.
2. **Aktivace** — správce v dialogu vidí požadované scopes (s úrovní rizika) a události; po potvrzení se
   **jednou** zobrazí token (`ctx_…`) a podpisové tajemství (`whsec_…`). Zkopírujte je do konfigurace modulu;
   Contexico z tokenu ukládá jen otisk SHA-256 a tajemství šifrovaně. Adresu webhooku a tajemství dostane jen modul,
   který odebírá události **nebo** nabízí schopnost (od 0.20.0 i bez událostí); bez obojího se `webhook_url`
   nepoužije a tajemství nevznikne. Modul jen se schopnostmi (bez událostí) aktivovaný jádrem před 0.20.0 dostane
   adresu a tajemství až po změně svého `manifest.json` a jejím schválení, nebo po deaktivaci a nové aktivaci.
3. **Změny popisu** — menší požadavky (méně scopes/událostí) se zúží automaticky; nové scopes, nové události
   nebo jiná `webhook_url` převedou modul do stavu *Vyžaduje schválení* — do potvrzení platí původní
   schválení a token se nemění. Změna verze, textů nebo `homepage` nic nemění.
4. **Zmizelý adresář** — aktivní modul přejde do stavu *Chybí* a **dál funguje** (služba běží jinde);
   neaktivní modul se ze seznamu odstraní.
5. **Deaktivace** — token přestane platit, čekající doručení se zruší, tajemství a návrhy modulu se smažou.
   Historie (audit, doklady založené modulem) zůstává. **Obnovení tokenu** vydá nový token i tajemství a starý
   token přestane platit okamžitě.

## Adresář a popis modulu

```
<MODULES_PATH>/<id>/manifest.json
```

Název adresáře se musí rovnat `id`. Symbolické odkazy se nenásledují.

```json
{
  "manifest_version": 1,
  "id": "navrhy-demo",
  "name": "Ukázkový návrh zatřídění",
  "name_en": "Demo classification suggestions",
  "version": "1.0.0",
  "description": "Čte text příchozí položky a navrhuje typ dokumentu.",
  "description_en": "Reads the text of an incoming item and suggests a document type.",
  "author": "Jméno autora",
  "homepage": "https://example.org/navrhy-demo",
  "license": "MIT",
  "requires": { "contexico": ">=0.9.0" },
  "scopes": ["inbox:read", "inbox:text", "inbox:suggest", "catalog:read"],
  "events": ["inbox.item_text_ready"],
  "webhook_url": "http://localhost:9201/hook"
}
```

| Pole | Povinné | Pravidlo | Kód chyby |
|---|---|---|---|
| `manifest_version` | ano | `1` | `unsupported_manifest_version` |
| `id` | ano | `^[a-z][a-z0-9-]{2,39}$`, shodné s adresářem | `invalid_id`, `id_mismatch` |
| `name` | ano | 1–80 znaků | `invalid_name` |
| `name_en` | ne | (od 0.21.0) anglický název, 1–80 znaků | `invalid_name` |
| `version` | ano | `X.Y.Z`, volitelně s označením předběžné verze (`1.0.0-dev`, `2.1.0-rc.1`) | `invalid_version` |
| `author` | ano | 1–80 znaků | `invalid_author` |
| `description` | ne | do 500 znaků | `invalid_description` |
| `description_en` | ne | (od 0.21.0) anglický popis, do 500 znaků | `invalid_description` |
| `license` | ne | do 40 znaků | `invalid_license` |
| `homepage` | ne | jen `http`/`https` | `invalid_homepage` |
| `requires.contexico` | ne | `>=X.Y.Z` | `invalid_requires`, `incompatible_version` |
| `scopes` | ne | podmnožina katalogu | `unknown_scope` |
| `events` | ne | podmnožina katalogu, s odpovídajícím čtecím scope | `unknown_event`, `event_without_scope` |
| `webhook_url` | při událostech nebo schopnostech (od 0.20.0) | `http`/`https`, bez jména a hesla, do 500 znaků | `webhook_required`, `invalid_webhook_url` |
| `capabilities` | ne | (od 0.19.0) seznam položek `{key, setting}`: `key` ze [katalogu schopností](#schopnosti-modulu-od-0190), `setting` = klíč pole nastavení typu `boolean`, které schopnost zapíná (bez něj vždy zapnutá); známá schopnost nejvýše jednou | `invalid_capabilities` (není seznam; známá schopnost dvakrát nebo s jiným přepínačem než polem `boolean`) |

Další kódy: `too_large` (nad `MODULES_MANIFEST_MAX_BYTES`), `not_utf8`, `invalid_json`, `invalid_lists` (`scopes`/`events` nejsou seznamy), `manifest_missing`, `manifest_unreadable`,
`manifest_is_link`. **Neznámá pole** se ignorují a zobrazí jako varování (kompatibilita do budoucna); stejně
**neznámá schopnost** nebo nečitelná položka `capabilities` (`unknown_capability:<key>`, nečitelný klíč jako `?`, nejvýše
10 varování) se vynechá bez ohledu na svůj `setting` — starší jádro ignoruje celé pole `capabilities`. Popis uložený
starším jádrem (bez novějších klíčů) jádro při dalším skenování načte znovu, i když se soubor nezměnil.

**Texty v jazyce uživatele (od 0.21.0).** Rozhraní Contexica je česky nebo anglicky podle volby uživatele. Uživateli
s angličtinou jádro ukáže `name_en` a `description_en` modulu a v nastavení `label_en` karet a polí, `help_en` polí
a `description_en` karet, pokud jsou vyplněné; jinak, a v každém dalším jazyce, základní `name`, `description`,
`label` a `help`. Platí to všude, kde jádro modul jmenuje (Moduly, aktivační dialog, Nastavení, Stav systému,
Reporty, Propojení, Příchozí, Související doklady, historie a audit). Nové jsou `name_en`, `description_en`
a `description_en` karty; `label_en` a `help_en` jádro přijímá od 0.12.0, ukazuje je ale až od 0.21.0. Texty se
vypisují jen jako prostý text se stejnými limity. Pevné volby smějí mít od 0.34.4 `label_en` (starší jádro ho
ignoruje); volby, které dodá sám modul (`options_from_module`), jsou v jazyce `locale` z dotazu. Starší jádro
`name_en` a `description_en` ignoruje s varováním `unknown_field:…`, proto důležité upozornění (např. že text dokladů
odchází poskytovateli) patří i do základního `description`. Kopie názvu u tokenu modulu (`api_clients.name`) se
nepřekládá.

## Katalog scopes

| Scope | Co dovoluje | Riziko |
|---|---|---|
| `catalog:read` | číst typy dokumentů (včetně polí) a oddělení | nízké |
| `documents:read` | číst doklady (metadata, stav, seznam příloh) | vysoké |
| `files:read` | stahovat přílohy dokladů | vysoké |
| `search:read` | fulltextové hledání v celém systému | vysoké |
| `approvals:read` | číst průběh schvalování dokladu (bez komentářů) | střední |
| `inbox:read` | číst seznam a stav příchozích položek (bez obsahu) | střední |
| `inbox:text` | číst extrahovaný text příchozí položky (od 0.27.0 i text dokumentů DOCX, XLSX, PPTX, ODT, ODS a ODP; od 0.34.0 jen položky, které modul podle svých vyplněných polí `exclude_departments` / `exclude_types` dostat smí, jinak 403 `item_excluded` / `item_unclassified`, viz [Nastavení modulu v Administraci](#nastavení-modulu-v-administraci-od-0120)) | vysoké |
| `inbox:suggest` | dodávat návrhy zatřídění k příchozím položkám (volitelně s kódy vynechaných hodnot `dropped`, od 0.13.0, a se shrnutím dokladu `summary`, od 0.15.0, s čísly jiných dokladů `references`, od 0.18.0, a se zmínkami o dokladech bez čísla `relations`, od 0.19.0) | střední |
| `documents:create` | zakládat koncepty dokladů jménem aktivního uživatele | vysoké |
| `documents:update` | upravovat koncepty, které modul sám založil | vysoké |
| `files:write` | nahrávat přílohy ke konceptům, které modul sám založil | vysoké |
| `usage:write` | hlásit vlastní spotřebu tokenů po dnech a modelech (jen počty; `PUT /usage`) | nízké |
| `stats:read` | (od 0.20.0) souhrnné počty a doby za celý systém (`GET /stats/documents`, `/stats/decisions`, `/stats/dated-documents`): id dokladů a uživatelů, data a částky z polí, která modul vyžádá; bez názvů, textů a příloh | střední |

**Modul není uživatel:** se čtecím scope vidí data **v celém systému** (proto vysoké riziko). Role uživatelů se na externí API neuplatňují. Přes externí API
**nikdy** nelze odeslat ke schválení, schválit, zamítnout, měnit workflow, uživatele, nastavení ani audit.

## Katalog událostí

| Událost | Kdy | `data` | Potřebný scope |
|---|---|---|---|
| `document.created` | vznikl doklad | `document_id` | `documents:read` |
| `document.updated` | doklad byl upraven | `document_id` | `documents:read` |
| `document.submitted` | doklad odeslán ke schválení | `document_id`, `round` | `documents:read` |
| `document.approved` | doklad schválen | `document_id`, `round` | `documents:read` |
| `document.rejected` | doklad zamítnut | `document_id`, `round` | `documents:read` |
| `file.attached` | k dokladu přibyla příloha | `document_id`, `file_id` | `documents:read` |
| `file.text_extracted` | dokončena extrakce textu přílohy | `document_id`, `file_id` | `documents:read` |
| `inbox.item_imported` | příchozí položka převzata | `inbox_item_id` | `inbox:read` |
| `inbox.item_text_ready` | text příchozí položky hotový | `inbox_item_id` | `inbox:read` |
| `inbox.item_converted` | příchozí položka zatříděna do dokladu | `inbox_item_id`, `document_id` | `inbox:read` |

Tvar (jen identifikátory, nikdy jména ani hodnoty; tělo do 4 KB):

```json
{
  "id": "evt_01j9…",
  "type": "document.approved",
  "api_version": "v1",
  "occurred_at": "2026-10-14T12:34:56Z",
  "subject": { "type": "document", "id": 123 },
  "data": { "document_id": 123, "round": 2 }
}
```

Detail si modul dotáhne přes externí API („oznámení + dotažení“). Událost, kterou vyvolal sám modul (např.
založil doklad), **se mu nedoručuje**; ostatním modulům ano.

**Hromadné změny (od jádra 0.31.0):** uživatel může v seznamu Dokumenty změnit jedním krokem oddělení nebo hodnotu
jednoho pole až u stovek dokladů (výchozí limit 500, nejvýš 1 000). Jádro pak pošle **jednu událost `document.updated`
za každý změněný doklad**, stejně jako při uložení v detailu (tělo jen `document_id`); vrácení hromadné změny také.
Změna 500 dokladů tedy znamená 500 událostí během desítek sekund až minut. Změna a vrácení obchodního partnera webhook neposílá (stejně
jako v detailu). Nová událost ani `batch_id` nepřibyly; že změna byla hromadná, modul z webhooku ani z externího API
nepozná.

- **Doručování po 50:** jeden běh doručování (úloha fronty lehkých úloh po události a plánovač každou minutu) pošle
  nejvýš 50 splatných doručení (`WebhookDispatcher::BATCH`). S přijímačem, který odpovídá hned, se při měření na
  vývojovém stroji doručilo všech 500 událostí už během hromadné změny (po 50 v jedné úloze na každou část změny).
- **Odpovídejte hned** (2xx a práci udělejte až potom). Doručení čeká na odpověď až `MODULES_WEBHOOK_TIMEOUT_SECONDS`
  (výchozí 10 s), takže pomalý přijímač drží úlohu doručování: 50 doručení po 10 s by trvalo přes 8 minut, worker
  fronty lehkých úloh ji ale po 330 s (`--timeout=330`) ukončí. Po tu dobu čekají ostatní lehké úlohy jádra i části
  hromadné změny (změřeno: změna oddělení 500 dokladů trvala s přijímačem odpovídajícím po 10 s asi 6 minut místo
  35 s). Zámek doručování (`Cache::lock` na 600 s od začátku běhu) po ukončené úloze zůstane držený, takže se do jeho
  vypršení nedoručuje nic. Přijímač, který odpovídá déle než časový limit, má každé doručení neúspěšné a opakované
  později.
- **Události mohou přijít se zpožděním:** změna hodnoty pole zařadí u dokladů, kterých se Propojení týká, přepočet
  Propojení (u dokladů s velkými texty OCR 1–2 s na doklad) a úlohy doručování se řadí za ně; lehké úlohy pak mohou čekat
  desítky sekund. Plánovač doručuje nezávisle na frontě každou minutu.
- Modul, který si po události dotahuje detail přes externí API, pošle stovky požadavků; platí běžný limit
  `EXT_API_PER_MINUTE` na klienta (429). Buďte idempotentní podle `id` události (doručení alespoň jednou).

## Doručení a ověření podpisu

`POST` na `webhook_url` s hlavičkami `Content-Type: application/json`, `User-Agent: Contexico-Webhook/<verze>`,
`X-Contexico-Event`, `X-Contexico-Delivery` a `X-Contexico-Signature: t=<unix čas>,v1=<hex HMAC-SHA256>`.
Podpis je HMAC-SHA256 řetězce `<t>.<tělo>` s tajemstvím modulu. Ověřte podpis a že `t` není starší než 5 minut.

- **Alespoň jednou, bez záruky pořadí** — buďte idempotentní podle `id` události.
- Úspěch = odpověď 2xx do `MODULES_WEBHOOK_TIMEOUT_SECONDS`; jinak opakování podle
  `MODULES_WEBHOOK_BACKOFF_SECONDS`, po vyčerpání stav *Selhalo* (vidí správce v auditu).
- Přesměrování se nenásledují a tělo odpovědi se nezpracovává; odpověď s tělem nad 64 KB přeruší přenos a doručení se počítá jako neúspěšné (`response_too_large`, zkusí se znovu).

**Testovací vektor:** tajemství `whsec_test`, čas `1700000000`, tělo `{"id":"evt_1"}` →
`t=1700000000,v1=c89214b5b5da833daed6f0b8c5bb6bd58cea9022bd80ccc78230f3942d632925`.

PHP:

```php
[$t, $v1] = sscanf($header, 't=%d,v1=%s');
$ok = abs(time() - $t) <= 300 && hash_equals(hash_hmac('sha256', $t.'.'.$body, $secret), (string) $v1);
```

Node.js:

```js
const crypto = require('crypto');
const [, t, v1] = header.match(/^t=(\d+),v1=([0-9a-f]{64})$/) || [];
const expected = crypto.createHmac('sha256', secret).update(`${t}.${body}`).digest('hex');
const ok = !!t && Math.abs(Date.now() / 1000 - Number(t)) <= 300 && crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(v1));
```

Python:

```python
import hmac, hashlib, re, time
m = re.fullmatch(r"t=(\d+),v1=([0-9a-f]{64})", header)
ok = bool(m) and abs(time.time() - int(m[1])) <= 300 and hmac.compare_digest(
    hmac.new(secret.encode(), f"{m[1]}.{body}".encode(), hashlib.sha256).hexdigest(), m[2])
```

## Bezpečnost

- Token posílejte jen v `Authorization: Bearer ctx_…` a jen na `/api/ext/v1`. Token uživatele tam neplatí a
  token modulu neplatí na vnitřním API.
- **SSRF:** Contexico při každém doručení přeloží adresu webhooku a odmítne cíle v privátních sítích,
  loopback, link-local, multicast i číselné a IPv4-v-IPv6 zápisy (`blocked_address`); spojení se připne na
  prověřenou adresu. Moduly na stejném stroji nebo v lokální síti vyžadují vědomé zapnutí
  `MODULES_ALLOW_PRIVATE_NETWORK=true`.
- Externí API má limit `EXT_API_PER_MINUTE` na klienta; chyby mají tvar `{"error": {"code", "message"}}`
  (422 `validation_failed` navíc `fields`; od jádra 0.29.0 i 410 `file_missing` u stažení a 503 `storage_unavailable`
  při výpadku úložiště souborů na každé trase, viz konec dokumentu). Souhrnné dotazy `/stats/*` mají vlastní pevný limit 60 za minutu na
  token (`throttle:ext-stats`, po obnovení tokenu se počítá znovu); při překročení 429 s `Retry-After`.

## Příklad: aktivace AI modulu

1. Zkopírujte adresář `modules/ai-suggest` (s `manifest.json`) do `MODULES_PATH` a v Administraci → Moduly
   klikněte na „Obnovit seznam“; modul se objeví jako Neaktivní. V detailu je upozornění, že čte text dokumentů
   a posílá ho zvolenému modelu, a pět oprávnění (`catalog:read`, `inbox:read`, `inbox:text`, `inbox:suggest`,
   `usage:write`).
2. „Aktivovat“ — Contexico jednou ukáže token klienta API a tajemství webhooku a celý **blok konfigurace**
   ke zkopírování.
3. Blok vložte do `.env` modulu; adresa v `webhook_url` musí odpovídat `bin/ai-suggest serve`. Modul na
   stejném stroji potřebuje `MODULES_ALLOW_PRIVATE_NETWORK=true`. Spusťte `serve` a `worker` (vzory služeb
   v `modules/ai-suggest/deploy/`).
4. **Nastavení** u modulu: v kartě konektoru vložte API klíč (nebo adresu lokálního serveru) → Uložit změny
   → „Připojeno“; vyberte konektor a model (Načíst), Uložit nastavení, Ověřit nastavení.
5. Vložte zkušební soubor do adresáře příchozích a zkontrolujte „Navrženo modulem …“ v Příchozí.

## Nastavení modulu v Administraci (od 0.12.0)

Modul si pole nastavení nese sám v manifestu; Contexico z nich vykreslí formulář **Nastavení** a hodnoty uloží
**šifrovaně** u modulu. Každý modul má vlastní nastavení (žádné společné místo pro všechny moduly).

- `setting_groups` (nepovinné, nejvýše 10): karty `{key, label, label_en, description, description_en, icon,
  connection}` (`description` i `description_en` do 300 znaků);
  `icon` je `cloud`, `server`, `key` nebo `sparkles`; `connection: true` = **karta konektoru** se štítkem
  Připojeno / Nepřipojeno / Chyba a vlastním tlačítkem Uložit změny (ukládá jen pole karty).
- `settings` (nepovinné, nejvýše 30 polí): `{key, label, label_en, type, required, default, min, max, help,
  help_en, options, options_from_module, show_if, group}`; `type` = `text`, `secret`, `url`, `number`, `boolean`,
  `select`; `secret` nemá výchozí hodnotu a po uložení se nikdy nevrací (jen `is_set`); `options` = pevné
  volby `{value, label, label_en}` (`label` i nepovinné `label_en` nejvýše 80 znaků; `label_en` od 0.34.4),
  `options_from_module: true` = volby dodá modul; `show_if: {key, equals}`;
  `group` = klíč karty.
- **Meze čísla (od 0.33.0):** pole `number` smí mít nepovinné celé `min` a `max` (nejvýše ±999 999 999 999,
  `min` ≤ `max`, `default` uvnitř mezí; jinak `settings_invalid_range`); u jiných typů se klíče ignorují. Uložení
  odmítne hodnotu mimo meze s hláškou u pole „Zadejte celé číslo od … do …“ (čísla podle jazyka správce; chybí-li
  jedna mez, hláška uvede ±999 999 999 999); prázdné pole je platné. Hodnota, která se při uložení nemění (např.
  starší uložená hodnota mimo meze), projde, aby nezablokovala uložení ostatních polí — **modul proto hodnotu do
  mezí přitáhne sám** (stejně jako hodnotu ze svého `.env`); starší jádro klíče nezná a ignoruje je. Zamčené pole
  s odeslanou hodnotou mimo meze se ohlásí jako `ignored`. Formulář dostane atributy `min` a `max` (jen nápověda
  prohlížeče, rozhoduje server).
- Kódy chyb popisu: `settings_invalid`, `settings_too_many`, `settings_invalid_key`, `settings_duplicate_key`,
  `settings_unknown_type`, `settings_invalid_text`, `settings_invalid_options`, `settings_invalid_default`,
  `settings_invalid_range`, `settings_invalid_show_if`, `settings_invalid_groups`, `settings_unknown_group`. Změna
  polí nastavení (i nové nebo změněné `min` a `max`) nevyžaduje nové schválení modulu.
- **Vyhrazené klíče `exclude_departments` a `exclude_types` (od 0.34.0):** jádro je čte u každého modulu, který je
  v `settings` deklaruje, a jiný význam mít nesmějí. Hodnota je seznam oddělený čárkou: názvy oddělení, resp. kódy
  typů. Jádro bere uloženou hodnotu (jinak `default` pole); vyplněná je, má-li aspoň jednu neprázdnou položku.
  Vyplněné vyloučení jádro vynucuje jen tam, kde text vydává samo:
  - `GET /inbox/{id}/text` a `PUT /inbox/{id}/suggestion` vrátí 403 `item_excluded`, když pravidla zatřídění zařadí
    položku do vyloučeného oddělení nebo k vyloučenému typu, a 403 `item_unclassified`, když ji pravidla nezatřídí
    (je-li vyplněné kterékoli pole) nebo jí nepřidělí oddělení (je-li vyplněné `exclude_departments`). Rozhodují
    pravidla v okamžiku dotazu, stejně jako `rule_suggestion`. U textu platí dál nejdřív 404 a 409 `text_not_ready`;
    u PUT přijde 403 po 404 a 409 `item_not_new`, před kontrolou těla, i bez hotového textu, a nic se neuloží.
    `GET /inbox/{id}` u takové položky vrací v `rule_suggestion` `fields` = `[]` a `references` = `0`; typ
    a oddělení zůstávají, jak je určí pravidla (u nezatříděné položky je `rule_suggestion` `null`, u položky bez
    oddělení je `department` `null`). `GET /inbox` a `DELETE /inbox/{id}/suggestion` se nemění.
  - Dotaz `/document-assistant` (AI u dokladu) jádro u dokladu vyloučeného oddělení nebo typu vůbec nepošle
    ([Schopnosti modulu](#schopnosti-modulu-od-0190), `document_assistant`).

  Na `documents:read`, `search:read`, `files:read` a `stats:read` se vyloučení **neuplatní**: modul s takovým
  oprávněním čte doklady, úryvky, přílohy a souhrny bez ohledu na ně, i doklad vzniklý z vyloučené položky
  (`inbox.item_converted`). Porovnává se celá položka seznamu s názvem oddělení nebo kódem typu po složení velikosti
  písmen, diakritiky a mezer. Seznam se dělí podle čárky, takže oddělení s čárkou v názvu vyloučit nejde. Hodnoty
  z `.env` modulu jádro nevidí, uplatnit je musí modul sám. Modul, který pole nedeklaruje, dostává text jako dřív;
  odebráním polí z manifestu (nevyžaduje nové schválení) vynucení u modulu tiše skončí. Události se nemění, nesou
  jen id.
- Modul čte hodnoty přes `GET /api/ext/v1/settings` (jen vlastní, včetně tajných, `Cache-Control: no-store`).
- Contexico se na pokyn správce modulu ptá (podepsáno jako webhook, jen na počátek `webhook_url`, stejná
  ochrana adresy, bez přesměrování, 15 s, dotaz i odpověď ≤ 64 KB; neuložené hodnoty z formuláře jdou jen v těchto
  dotazech):
  - `POST <základ>/options` `{field, settings, locale}` → `{options: [{value, label}], error?}`;
  - `POST <základ>/check` `{group, settings, locale}` → `{status: connected|not_configured|error, checks: [{status:
    ok|warn|error, message}]}` (`group: null` = celé nastavení);
  - `locale` (od 0.21.0) = jazyk rozhraní správce, který se ptá: dnes `cs` nebo `en`, později i další kódy. Modul
    v tomto jazyce napíše `error`, `checks[].message` a popisky voleb. **Nerozumí-li kódu, nebo `locale` chybí
    (starší jádro), odpoví svým výchozím jazykem.** Je to jen kód jazyka, nic o uživateli; ostatní dotazy
    (`/linking-words`, `/reports`, `/reports/result`) `locale` nenesou; `/filter-assistant` (od 0.23.0)
    a `/document-assistant` (od 0.25.0) ho nesou jako jazyk uživatele, který se ptá;
  - (od 0.19.0, jen modul se schopností `linking_words`) `POST <základ>/linking-words` — limit **30 s**, viz
    [Schopnosti modulu](#schopnosti-modulu-od-0190);
  - (od 0.20.0, jen modul se schopností `reports`) `POST <základ>/reports` a `POST <základ>/reports/result` — limit
    **10 s**, bez tajných hodnot, viz [Schopnosti modulu](#schopnosti-modulu-od-0190) (`reports`);
  - (od 0.23.0, jen modul se schopností `filter_assistant`) `POST <základ>/filter-assistant` — limit **20 s**, viz
    [Schopnosti modulu](#schopnosti-modulu-od-0190) (`filter_assistant`). Je to **první dotaz na modul z akce běžného
    uživatele** (seznam Dokumenty), ne správce.
  - (od 0.25.0, jen modul se schopností `document_assistant`) `POST <základ>/document-assistant` — limit **60 s**,
    tělo dotazu až **256 KB** (262 144 B), odpověď ≤ 64 KB, nese uložená nastavení včetně tajných hodnot a jde mimo
    smyčku a privátní sítě vždy jen přes `https://`, viz [Schopnosti modulu](#schopnosti-modulu-od-0190)
    (`document_assistant`). I tento dotaz vzniká z akce běžného uživatele (detail dokladu).
  `<základ>` = `webhook_url` bez posledního segmentu cesty (`http://127.0.0.1:9301/webhook` →
  `http://127.0.0.1:9301`). Zprávy jsou prostý text bez tajemství. Jiné spojení s modulem jádro nenavazuje
  (P-22: jen `WebhookDispatcher` a `ModuleClient`).

### Ochrana klíčů a zamčená pole (od 0.13.0)

- **Komu a kam:** u každé karty konektoru a tajného pole stojí „Klíč uloží Contexico šifrovaně a poskytne ho modulu
  *název* (*verze*), běžícímu na *hostitel*“ — hostitel je ze **schválené adresy modulu** (uložený záznam z
  aktivace), ne z textu manifestu. Modul mimo smyčku a privátní sítě je označený varováním „Modul běží mimo vaši
  síť; klíč mu bude odeslán přes internet“.
- **Potvrzení:** první tajnou hodnotu pro modul (a znovu po změně adresy modulu — jiný `webhook_url` hostitel či
  port, nová registrace) správce potvrdí zaškrtnutím „Rozumím, že klíč poskytovatele dostane modul X na adrese Y“;
  zapíše se audit `module.secret_acknowledged` (modul, adresa, kdo, kdy; bez hodnoty). Dokud není nová adresa
  potvrzená, `GET /api/ext/v1/settings` vrací tajná pole jako `null` a `secrets_blocked: true` a dotazy
  `/options`, `/check` uložené klíče nenesou. Modul bez schválené adresy (neaktivní) klíč nedostane.
- **Jen HTTPS ke vzdálenému modulu:** dotaz `/options`, `/check`, `/linking-words` nebo `/filter-assistant`, který nese
  tajnou hodnotu, a dotaz `/document-assistant` **vždy** (nese text dokladu) jde k modulu mimo smyčku a privátní sítě
  jen přes `https://`; přes `http://` ho Contexico odmítne (`insecure_remote`).
- **Tajné pole bez odkazu:** popisek ani nápověda pole typu `secret` nesmí obsahovat webovou adresu
  (`settings_secret_with_url`).
- **Zamčená pole:** odpověď `/check` může mít nepovinné `overridden: ["klíč", …]` — pole, jejichž hodnotu určuje
  prostředí modulu (`.env`). Administrace je ukáže zamčená („Nastaveno na serveru (.env), změna zde se
  neprojeví“) bez hodnoty a `PUT …/settings` je ponechá beze změny s varováním (`ignored`). Starý modul pole
  nevrací = nic není zamčené; neodpovídá-li modul, stránka řekne, že to nelze zjistit.
- **Audit změn:** `module.settings_updated` obsahuje u netajných polí starou a novou hodnotu, u tajných jen
  `set` / `changed` / `removed`.

### Schopnosti modulu (od 0.19.0)

Modul může v manifestu ohlásit **schopnosti** — dotazy správce, na které umí odpovědět. Katalog je uzavřený (změna
jádra); jádro se na schopnost ptá jen při zapnutých modulech (`MODULES_ENABLED=true`) a jen **aktivního** modulu se
schválenou adresou webhooku, který ji ohlásil a má zapnutý její přepínač (uložená hodnota pole `setting`, jinak jeho
výchozí hodnota; pole zamčené v `.env` modulu rozhoduje modul sám — jádro jeho hodnotu nezná, nabídne ho a modul
vypnutý v `.env` odpoví `disabled`, které správce uvidí jako „funkci nenabízí nebo ji má vypnutou“).

| Schopnost | Dotaz | Kde ji správce použije |
|---|---|---|
| `linking_words` | `POST <základ>/linking-words` | Typy dokumentů → Propojení: tlačítko „Navrhnout pomocí AI“ |
| `reports` | `POST <základ>/reports`, `POST <základ>/reports/result` | (od 0.20.0) Administrace → Reporty (jen správce): uzavřený katalog reportů jádra; modul odpovídá jen z uložených výsledků (10 s) a během odpovědi se jádra neptá |
| `filter_assistant` | `POST <základ>/filter-assistant` | (od 0.23.0) seznam Dokumenty → Asistent filtrů: **každý uživatel seznamu**, když modul schopnost nabízí se zapnutým přepínačem (`meta.filter_assistant` v `/api/me`); jádro se ptá jen na kliknutí uživatele |
| `document_assistant` | `POST <základ>/document-assistant` | (od 0.25.0) detail dokladu → **Shrnout pomocí AI** (autor dokladu nebo správce) a **Otázky k dokladu** (každý, kdo doklad vidí), když modul schopnost nabízí se zapnutým přepínačem (`meta.document_assistant` v `/api/me`, klíč `assistant` v detailu dokladu); jádro se ptá jen na kliknutí uživatele a posílá text jednoho dokladu |

**`linking_words` — návrh slov a štítků pro typ.** Jádro pošle jen popis typu a nastavení modulu (stejně jako `/check`,
včetně pravidla pro tajemství a `https`), **nikdy doklady**:

```json
{
  "document_type": {"name": "Faktura", "code": "faktura", "fields": [{"key": "invoice_number", "name": "Číslo faktury", "data_type": "text"}]},
  "search_words": ["faktura"],
  "own_labels": ["Číslo faktury"],
  "targets": [{"name": "Objednávka", "code": "objednavka", "labels": ["Číslo objednávky"]}],
  "limits": {"seconds": 30, "bytes": 65536},
  "settings": {"…": "…"}
}
```

`search_words`, `own_labels` a `labels` jsou dnešní hodnoty z formuláře Propojení (neuložené), `targets` cílové typy
z formuláře. Odpověď `{"status": "ok", "search_words": [...], "own_labels": [...], "targets": [{"code", "labels"}]}`
nebo chyba `{"status": "error", "error": "disabled|timeout|limit_reached|…", "message": "…"}` (prostý text). Jádro čeká
nejvýše `limits.seconds` (30 s) a přijme nejvýše `limits.bytes`; modul má volat model s kratším limitem a při
překročení odpovědět chybou `timeout`. Jádro návrhy znovu ověří (slovo 2–40 znaků, štítek 2–80, bez dnešních hodnot a
duplicit bez ohledu na velikost písmen a diakritiku, nejvýše tolik, aby se vešly do 40 slov a 20 štítků, jen kódy
cílových typů z dotazu) a ukáže je správci jako zaškrtávací seznam předvyplněný do formuláře; **nic se neuloží**, dokud
správce neuloží Propojení (audit jako každá změna typu). Chyby vidí správce jako srozumitelnou zprávu jádra (cs/en);
text `message` modulu připojí jen u chyb, které jádro samo nevysvětlí (`module_error`). Dotaz nad 64 KB (příliš
dlouhé seznamy ve formuláři) jádro neodešle a odpoví 422 `request_too_large`.

**`reports` — reporty pro správce (od 0.20.0).** Modul počítá, jádro zobrazuje: uzavřený katalog tří reportů
jádra (`overdue_invoices`, `documents_created`, `approvals_by_person`, `App\Reports\ReportCatalog`) na stránce
Administrace → Reporty, kterou vidí jen správce. Modul vrací jen čísla, data, stavy a id; názvy dokladů, oddělení,
uživatelů, typů a polí, popisky (cs/en) a formát čísel, měn a dat doplní jádro, **žádný text modulu se nezobrazí**.
Data si modul počítá přes [`/stats/*`](#verze-api) (scope `stats:read`) do vlastního úložiště; jádru pak odpovídá
**jen z uložených výsledků a během odpovědi se jádra nikdy neptá** (jinak by dva správci obsadili oba procesy webu).
Referenční implementace: `modules/reports` (`bin/reports serve|worker|run|purge`).

- Dotazy jsou podepsané jako webhook (bez `X-Contexico-Event`), limit **10 s** (`contexico.modules.reports_timeout_seconds`),
  dotaz i odpověď ≤ 64 KB. `settings` = netajná pole nastavení modulu (uložená hodnota, jinak výchozí, jinak `null`);
  tajná pole se nikdy neposílají, pravidlo `https` se tedy neuplatní.
- `POST <základ>/reports` `{settings}` → `{"reports": [{"key", "configured"}]}` (přesně tyto klíče v tomto pořadí,
  nejvýše 20 položek; neznámé reporty jádro přeskočí). Jádro se ptá **před každou stránkou, Obnovit i CSV** — odpověď
  musí být okamžitá.
- `POST <základ>/reports/result` `{report, params, page, page_size: 100, refresh, settings}` → obálka
  `{state, error, computed_at, as_of, data}` (jiné klíče = `invalid_result`):
  - `state` `ready` (s `data`, `computed_at` RFC 3339, `as_of` RRRR-MM-DD), `computing` (`data` = poslední výsledek
    nebo `null`) nebo `error` (`error` ∈ `not_configured`, `core_unreachable`, `failed`, `too_many_rows`, `data`
    = `null`); `error` je vyplněné právě u `state: error`. `refresh: true` (tlačítko Obnovit) = přepočítat.
  - `params` jen parametry, které jádro ověřilo (R1 `group`; R2 `from`, `to`, `bucket`, `department_id`; R3 `from`,
    `to`, `department_id`); chybějící období doplní modul svou výchozí hodnotou.
  - `data` podle schématu reportu (`ReportCatalog::schema`; objekty přesně s danými klíči, `rows` po stránkách
    nejvýše 100, `total_rows`): částky jako řetězec se 4 desetinnými místy (`"1234.5000"`, nejvýše 15 číslic před
    tečkou), měna jen z kódů jádra nebo `null`, id celá čísla ≥ 1. R1 `config`, 10 dlaždic `{count, sums[{currency,
    value}] (≤ 40), without_amount}`, řádky `{document_id, department_id, status, date, days_overdue, value,
    approval}`; R2 `params`, `timezone`, `tiles {total}`, řádky `{period, document_type_id, count}`; R3 `params`,
    `timezone`, `tiles {decisions, approved, rejected, avg_seconds}`, řádky `{user_id, approved, rejected, total,
    avg_seconds, max_seconds}`.
  - Odpovídejte **2xx i při `state: error`**; jiná odpověď než 2xx je pro jádro „modul neodpovídá“, 401 chyba
    podpisu, HTML nebo nečitelný JSON `invalid_result` (správce uvidí „Modul vrátil výsledek, který Contexico nezná“).
- CSV skládá jádro ze stránek `result` (nejvýše 100 stránek, 10 000 řádků, 30 s): jen ze stavu `ready` a se stejným
  `computed_at` na všech stránkách (jinak 409 `not_ready` / `changed` a stránka počká na nový výsledek).

**`filter_assistant` — asistent filtrů seznamu Dokumenty (od 0.23.0).** Jádro pošle otázku uživatele (1–300 znaků),
jeho jazyk, dnešní datum v pásmu jeho prohlížeče a katalog, který uživatel smí vidět — **nikdy doklady, hodnoty polí
ani registr obchodních partnerů**:

```json
{"question": "faktury od Netkraje po splatnosti za letošek", "locale": "cs", "today": "2026-11-18",
 "catalog": {"document_types": [{"id": 3, "name": "Faktura", "partners": true, "fields": [
     {"key": "due_date", "name": "Datum splatnosti", "data_type": "date"},
     {"key": "payment", "name": "Úhrada", "data_type": "select", "options": ["zaplaceno", "nezaplaceno"]}]}],
   "departments": [{"id": 1, "name": "Finanční oddělení"}], "statuses": [{"key": "approved", "label": "Schváleno"}],
   "periods": ["this_month", "last_month", "this_quarter", "this_year"], "currencies": ["CZK", "EUR"]},
 "limits": {"seconds": 20, "bytes": 65536}, "settings": {"…": "…"}}
```

Katalog jádro zkrátí na meze, které modul přijímá (typy ≤ 100, pole ≤ 100 na typ, volby ≤ 50, oddělení ≤ 200);
pole odkazující na oddělení a uživatele v něm nejsou. Odpověď `{"status": "ok", "filters": {"document_type_id",
"department_id", "status", "partner", "without_partner", "created": {"period", "from", "to"}, "fields": [{"key",
"period", "from", "to", "min", "max", "currency", "value", "contains", "equals"}]}, "dropped": N}` (nepoužitá hodnota
`null`; `min`/`max` jako desetinné číslo s tečkou v řetězci) nebo chyba `{"status": "error", "error":
"disabled|invalid_question|limit_reached|not_configured|timeout|provider_error", "message": "…"}`. **Jádro modelu
nevěří:** jméno obchodního partnera dohledá samo v registru podle práv uživatele, zbytek ověří stejnými pravidly jako
ruční filtr seznamu a neplatné části zahodí (počítají se do `dropped`). Uživatel vidí jen texty jádra podle kódu
chyby; `message` modulu jádro **nikdy nepřepošle ani nezaloguje** (text poskytovatele může obsahovat část otázky).
Dotaz nad 64 KB jádro neodešle (422 `request_too_large`). Jádro čeká nejvýše 20 s, modul má volat model s kratším
limitem (AI modul nejvýše 15 s). Otázku jádro neukládá, nezapisuje do logu ani auditu; jádro má jen minutový limit
dotazů na uživatele (`FILTER_ASSISTANT_PER_MINUTE`, 10), spotřebu omezují limity modulu.

**`document_assistant` — AI u dokladu (od 0.25.0).** Souhrn jednoho založeného dokladu (`task: "summary"`) nebo
odpověď na otázku k němu (`task: "question"`), na kliknutí uživatele v detailu dokladu. Tělo skládá jádro samo
(`App\Documents\DocumentAssistantText`) z dokladu, který uživatel smí vidět (vazba `{document}` přes
`DocumentAccess::visibleTo`): blok údajů a texty **aktivních příloh s hotovým textem** po id. **Nikdy** komentáře
schvalování, historii, propojené doklady ani jiné doklady; modul nedostane žádné nové oprávnění externího API a žádný
doklad nečte sám. Jádro rozhoduje předem a v těchto případech nepošle nic: modul nenabízí schopnost nebo má vypnutý
přepínač, doklad patří vyloučenému oddělení (podle názvu) nebo typu (podle kódu) z uložených nastavení modulu
`exclude_departments` / `exclude_types` (celé položky po složení velikosti písmen, diakritiky a mezer; vyhrazené
klíče, od 0.34.0 platí i pro text Příchozích, viz [Nastavení modulu
v Administraci](#nastavení-modulu-v-administraci-od-0120)), souhrn bez textu příloh, uživatel bez oprávnění. Dotaz:

```json
{"task": "question", "locale": "cs", "question": "Jaká je výpovědní lhůta?",
 "history": [{"question": "Kdo jsou smluvní strany?", "answer": "Netkraj s.r.o. a Útulek Ořech z.s."}],
 "document": {"department": "Právní oddělení", "type_code": "smlouva",
   "data": "Název: Smlouva o dodávce granulí\nTyp dokumentu: Smlouva\nOddělení: Právní oddělení\nStav: Schváleno\nVytvořeno: 3. 11. 2026\n…"},
 "files": [{"id": 41, "name": "smlouva.pdf", "text": "Článek 1 …\n[…]\nČlánek 7 Výpovědní lhůta činí tři měsíce …"}],
 "complete": false,
 "limits": {"seconds": 60, "bytes": 65536, "deadline": 1795250460.123},
 "settings": {"…": "…"}}
```

- `task` `summary` | `question`; `locale` jazyk uživatele (`cs`, `en`); `question` 1–500 znaků bez řídicích znaků (u
  souhrnu `""`); `history` nejvýš 3 předchozí výměny `{question ≤ 500, answer ≤ 1 000}` z prohlížeče (nedůvěryhodné,
  jen jako data; u souhrnu `[]`).
- `document.department` název oddělení a `document.type_code` kód typu (pro vyloučení v `.env` modulu, které jádro
  nevidí); `document.data` řádky „Popisek: hodnota“ v jazyce uživatele — název, typ, oddělení, stav, datum založení,
  hodnoty polí verze typu (hodnota nejvýš 300 znaků), obchodní partneři a jen u otázky uložené Shrnutí; nejvýš polovina
  limitu a 32 KB.
- `files` `[{id, name, text}]` nejvýš 100 příloh po id; `text` je celý, nebo vybrané části spojené `\n[…]\n`. Údaje
  a texty dohromady mají nejvýš `max_input_chars` uloženého nastavení modulu (2 000–100 000 znaků, neplatná hodnota =
  12 000). Souhrn: každá příloha rovný díl, delší text začátek a konec. Otázka: začátek každé přílohy a úseky
  (~1 000 znaků s přesahem) nejbližší slovům, číslům a datům otázky a předchozích otázek, v pořadí textu.
- `complete` `false`, když jádro cokoli zkrátilo (údaje, texty, strop těla), extrakce text zkrátila nebo některá aktivní
  příloha text nemá.
- `limits.seconds` 60 (`contexico.modules.document_assistant_timeout_seconds`) — tak dlouho jádro čeká; `limits.bytes`
  65 536 — největší odpověď, kterou přijme; `limits.deadline` absolutní termín (unixový čas v sekundách s desetinnou
  částí, odeslání + 60 s). Modul, ke kterému dotaz dorazí po termínu (čekal ve frontě), model **nevolá** a odpoví
  `deadline_passed`; model nechá běžet nejvýš do termínu minus rezerva (AI modul 5 s).
- `settings` uložená nastavení modulu včetně tajných hodnot (jako `/check`). Dotaz proto jde k modulu mimo smyčku
  a privátní sítě **vždy jen přes `https://`** (jinak 422 `insecure_remote`, nic se neodešle).
- **Strop těla této trasy je 262 144 B** (`ModuleClient::MAX_DOCUMENT_ASSISTANT_BYTES`), ostatní dotazy dál 64 KB.
  Jádro měří tělo zakódované (`JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE`)
  a texty zkrátí tak, aby se vešlo; nevejde-li se ani bez textů, odpoví 422 `request_too_large`. Modul musí na
  `/document-assistant` přijmout tělo až 262 144 B (AI modul čte tělo do největšího stropu a 413 rozhodne podle trasy).

Odpověď vždy **2xx** (jiná = `module_error`, 401 = chybný podpis), nejvýš `limits.bytes`:

```json
{"status": "ok", "summary": "Smlouva o dodávce granulí pro služební psy. …", "complete": true, "leaves": "local"}
{"status": "ok", "answer": "Výpovědní lhůta je tři měsíce.", "found": true,
 "citations": [{"file_id": 41, "quote": "Výpovědní lhůta činí tři měsíce"}, {"file_id": null, "quote": "Stav: Schváleno"}],
 "complete": false, "leaves": "cloud"}
{"status": "error", "error": "limit_reached", "message": "…"}
```

- `leaves` (povinné v `ok`): `cloud` (poskytovatel v cloudu), `remote` (server mimo síť modulu), `local` (model ve
  vaší síti), `fake` (testovací poskytovatel); stránka podle něj napíše, kdo text zpracoval. Chyba po předání textu
  poskytovateli smí `leaves` nést také (jen pro audit).
- `complete` (povinné v `ok`): `false`, když modul texty dál zkrátil; jádro výsledek spojí se svým `complete`.
- Souhrn: řetězec, jádro odstraní značky a řídicí znaky a zkrátí na 600 znaků. Otázka: `answer` řetězec (jádro ho
  vyčistí a zkrátí na 2 000 znaků), `found` boolean (`false` = v dokladu to není), `citations` `[{file_id, quote}]`.
  Bez `status: ok`, bez platného `leaves` nebo `complete`, bez souhrnu nebo s prázdnou odpovědí a `found: true` =
  `invalid_answer`.
- **Citace ověřuje jádro:** použije jen prvních 5; `file_id` musí být id přílohy, jejíž text tento dotaz poslal (aktivní
  příloha tohoto dokladu), nebo `null` pro blok údajů (ne `0`); `quote` (nejméně 3 znaky, delší jádro zkrátí na 300)
  musí být v jejím původním celém textu po složení velikosti písmen, diakritiky a mezer. Uživatel uvidí úsek vyříznutý z původního textu, ne řetězec
  modelu; ostatní citace jádro zahodí.
- Kódy chyb modulu: `disabled` (přepínač vypnutý v `.env` modulu; uživatel vidí „AI u dokladu není zapnutá.“),
  `excluded` (vyloučení z `.env` modulu; stránka panel skryje), `invalid_question` (tělo mimo meze),
  `deadline_passed`, `limit_reached`, `not_configured`, `timeout`, `provider_error`. Jiný kód = `module_error`.
  Uživatel vidí jen texty jádra podle kódu (`dms.documents.document_assistant.errors.*`, 422 u chyb, které opraví
  uživatel nebo správce, jinak 502); `message` modulu jádro **nikdy nepřepošle ani nezaloguje** (může citovat doklad).
- **Modul obsah nikdy neukládá ani neloguje:** otázku, historii, údaje, texty ani odpověď ne do databáze, logu ani
  ladicího záznamu (AI modul ani s `AI_DEBUG_LOG_PROMPTS=1`); počítat smí jen počty volání a tokenů (Spotřeba).
  Jádro je také neukládá; každé volání modulu zapíše do auditu `document.assistant_used` jen s klíči `task`, `module`,
  `outcome` (`ok` nebo kód chyby), `leaves`, `sent_chars`, `complete` — vidí ho jen správce, v historii dokladu není.
- Jádro má minutový limit 10 dotazů na uživatele (`DOCUMENT_ASSISTANT_PER_MINUTE`, souhrny a otázky dohromady; 429
  před vším ostatním), spotřebu omezují limity modulu. AI modul je sdílí s Příchozími (`limit_reached` bez volání
  modelu, Příchozí počkají). `bin/ai-suggest serve` vyřizuje dotazy po jednom — dlouhý dotaz zdrží ostatní dotazy
  i webhooky; pro víc uživatelů nginx + PHP-FPM ([`administrace.md`](administrace.md#ai-u-dokladu)).

AI modul (`modules/ai-suggest`) schopnost nabízí s přepínačem **Návrh slov pro typ** (`linking_words`, výchozí zapnuto
— nic nestojí, dokud správce neklikne): poskytovatele sestaví z nastavení v dotazu doplněného `.env`, model volá
nejvýše 25 s (o 5 s méně než jádro a o čas dotazu strávený před voláním), v cenových limitech a se záznamem spotřeby jako worker, s přísným schématem
odpovědi. Během dotazu `bin/ai-suggest serve` nepřijímá webhooky (jádro doručení zopakuje) a jádro spuštěné v jednom
procesu (`artisan serve` bez `PHP_CLI_SERVER_WORKERS` ≥ 2) po tu dobu nevyřizuje jiné požadavky. Laravel
`PHP_CLI_SERVER_WORKERS` respektuje jen s `--no-reload` (`PHP_CLI_SERVER_WORKERS=2 php artisan serve --no-reload`);
vestavěná služba `web` ze Služeb při startu (`config/contexico.php`) se od 0.19.0 spouští s `--no-reload` a se dvěma
procesy (`SERVICES_WEB_WORKERS`).

## Spotřeba tokenů (od 0.13.0)

Modul se scope `usage:write` hlásí svou spotřebu přes `PUT /api/ext/v1/usage`: `{records: [{date, provider,
model, requests, succeeded, failed, input_tokens, output_tokens}]}` — den v UTC (nejvýše 2 dny zpět, ne
v budoucnu), `provider` a `model` do 80 znaků `^[A-Za-z0-9._:/-]+$`, celá nezáporná čísla, nejvýše 100 záznamů,
žádná jiná pole. Záznam za (modul, den, poskytovatel, model) se **nahrazuje** (absolutní počty, opakované volání
nic nezmění). Jádro počty neměří ani neověřuje, uchovává je 400 dní (`contexico:usage-prune` denně) a ukazuje
v Administraci → Moduly → **Spotřeba** (dnes / 7 / 30 dní a řádky po dnech a modelech, „Údaje ohlašuje modul“).
Ceny, rozpočty ani vynucování limitů jádro nemá — limity hlídá modul.

Podrobnosti: [`administrace.md`](administrace.md#ai-modul).

## Únik klíče nebo tokenu

Postup pro správce (zrušení klíče u poskytovatele, nový klíč v Nastavení, obnovení tokenu, kontrola auditu) je
v [Příručce správce](administrace.md#únik-klíče-nebo-tokenu).

## Verze API

`/api/ext/v1` se mění jen zpětně kompatibilně (nová pole a endpointy). Nekompatibilní změna = `/api/ext/v2`.
Výjimkou je zpřísnění ochrany dat: to smí ve v1 přidat u existující trasy odpověď 403 s novým kódem chyby (od jádra
0.34.0 `item_excluded` a `item_unclassified`, viz níže).

Od jádra 0.21.0 odpovídá externí API vždy ve **výchozím jazyce instance** (Administrace → Nastavení, jinak
`APP_LOCALE`): hlášky polí v odpovědích 422 i `module.name` v `GET /me` (`name_en` jen při angličtině). Jazyk
uživatele ani cookie prohlížeče na odpovědi externího API vliv nemají; jazyk správce dostane modul jen jako kód
`locale` v dotazech `/options` a `/check`. Strojové zprávy a kódy chyb zůstávají anglicky.

Od jádra 0.15.0 nepovinné `summary` (shrnutí dokladu, prostý text do 600 znaků): v těle `PUT /inbox/{id}/suggestion`
(jádro ho uloží bez značek a řídicích znaků a předvyplní pole Shrnutí, které potvrdí člověk), v detailu dokladu
`GET /documents/{id}`, v `POST /documents` a `PUT /documents/{id}` (`documents:create` / `documents:update`; kdo ho nepošle, shrnutí nemění) a v detailu
příchozí položky `GET /inbox/{id}` (shrnutí, které navrhl tentýž klient). Ve výsledcích `GET /search` může být
`matched_in[].source` = `summary`. Modul bez shrnutí funguje beze změny. Role uživatelů se na externí API
neuplatňují.

Od jádra 0.18.0 (propojení dokladů) aditivně:

- `GET /catalog/document-types` — u typu nepovinné `linking` = kódy aktivních cílových typů z nastavení Propojení
  (čísla kterých dokladů doklad tohoto typu cituje); bez nastavení prázdný seznam.
- `GET /inbox/{id}` — v `rule_suggestion` nepovinné `references` = **počet** čísel jiných dokladů, která v textu
  najdou štítky Propojení navrženého typu. Nikdy se nevrací čísla, názvy ani to, zda doklad s číslem existuje.
- `PUT /inbox/{id}/suggestion` — nepovinné `references` = nejvýše 10 položek `{type_code, number, evidence}`
  (čísla jiných dokladů, ne vlastní číslo; `type_code` jen z `linking` navrženého typu; `number` nejvýše 60 znaků).
  Jádro každý odkaz ověří samo (evidence v textu po sloučení bílých znaků, číslo v evidence jako celé slovo se stejným
  kanonickým tvarem, filtry čísel: datum, částka, IBAN, DIČ, IČO za štítkem) a neověřený zahodí jednotlivě —
  odpověď je 200 a ostatní části návrhu platí; 422 jen pro chybný tvar. Nový kód do `dropped` se nezavádí. Při
  zatřídění se odkazy aktivních modulů na cílové typy zvoleného typu zkopírují do rejstříku čísel dokladu a vazbu najde
  stejná shoda jako u pravidel (původ „modul“, v historii aktér „Modul …“). Starší jádro `references` ignoruje.
- Pravidla kanonického tvaru a filtrů čísel má AI modul jako kopii (`src/Suggestion/ReferenceRules.php`); při změně
  `app/Documents/ReferenceNumbers.php` je potřeba upravit obě místa (test jádra `tests/Unit/ModuleReferenceRulesTest.php` porovná obě na stejných případech).

Od jádra 0.19.0 (návrhy souvislostí bez čísla) aditivně:

- `PUT /inbox/{id}/suggestion` — nepovinné `relations` = nejvýše 5 položek `{type_code, quote}`: jiné doklady, které
  text zmiňuje **bez čísla** („k rámcové smlouvě ze dne 3. 2. 2027“, „under the framework agreement dated 10 March
  2026“); `type_code` jen z `linking` navrženého typu, `quote` doslovný citát z textu (nejvýše
  `EXT_SUGGESTION_EVIDENCE_MAX` znaků). Jádro každou položku ověří samo: citát je v textu položky (obojí po sloučení
  bílých znaků, bez řídicích a bidi znaků), typ je cílem propojení navrženého typu, v citátu je aspoň jedno datum nebo
  aspoň jedno slovo předmětu (slova citátu bez dat, slov typů, spojovacích slov „ze dne“, „dle“, „podle“, „na
  základě“, „dated“, „under“, „of“, „on“, stop slov a slov kratších, než zná fulltext). Neověřená položka se zahodí
  jednotlivě, odpověď je 200 a nese `data.relations = {kept, dropped}` (jen když klient `relations` poslal); 422 jen pro
  chybný tvar nebo více než 5 položek. Nový kód do `dropped` se nezavádí. Citát se uloží očištěný.
- **Kandidáty hledá jen jádro** a modulu je nevrací: model dostává dál jen text nové položky a katalog typů. Při
  zatřídění se ověřené položky aktivních modulů na cílové typy zvoleného typu zkopírují k dokladu; v detailu je uvidí
  uživatel jako blok „Možná souvisí (návrh AI)“ s citátem a kandidáty z dokladů, které smí otevřít (podle obchodního
  partnera a data, nebo bez obchodního partnera podle data a všech slov předmětu — nikdy jen podle data; doklad, jehož
  identifikátory ještě nejsou spočtené, jen podle data a všech slov předmětu). Vazbu vytvoří jen člověk („Propojit“ =
  ruční vazba s důvodem „z návrhu AI“ a citátem); „Není to ono“ je trvalé. Při deaktivaci modulu se jeho návrhy
  u dokladů smažou, přijaté vazby zůstanou.
- Starší jádro `relations` ignoruje. AI modul je posílá jen se zapnutým přepínačem **Návrhy souvislostí**
  (`relation_hints`, výchozí vypnuto) a jen když katalog obsahuje cíle propojení; kvůli nim model nikdy nevolá navíc
  (položka, u které pravidla dají vše — `rules_complete` — návrhy souvislostí nedostane).

Od jádra 0.20.0 (reporty) aditivně scope **`stats:read`** a tři souhrnné dotazy nad živými tabulkami (nikdy nad
auditem). Vracejí jen id, počty, data, částky a stavy — žádné názvy, texty, e-maily ani přílohy; role uživatelů se
neuplatní (celý systém). Každý příkaz do databáze má strop doby 5 s (jinak 503 `stats_timeout`; `dated-documents`
jich pošle až pět) a dotazy mají limit 60 za minutu na token.
Podrobnosti a příklady v [`api/ext-v1.yaml`](api/ext-v1.yaml).

- `GET /stats/documents?from&to&tz&bucket[&department_id]` — založené doklady po obdobích (`day` nejvýše 92,
  `week` od pondělí 106, `month` 36 období) a typech: `[{period, document_type_id, count}]`; jen nenulové kombinace,
  víc než 1 000 řádků = 422 `too_many_rows` (nic se neořízne). Hranice období počítá jádro v pásmu `tz` (IANA; jinak
  422 `invalid_timezone`).
- `GET /stats/decisions?from&to&tz[&department_id]` — rozhodnutí schvalovatelů (nejvýše 366 dní) podle člověka
  a výsledku: `[{user_id, outcome, count, timed, avg_seconds, max_seconds}]`; doby `TIMESTAMPDIFF` od aktivace kroku,
  jen kroky s časem aktivace; oddělení = oddělení schvalovacího kola.
- `GET /stats/dated-documents?type_id&date_field&(date_before | date_from&date_to)[&status][&value_field][&limit][&cursor]`
  — doklady typu podle data v poli (`limit` nejvýše 1 000, kurzor, řazení podle id): `{document_id, status,
  department_id, date, value, approval}`; hodnota jen z verzí typu, kde má pole daný typ (P-11), částka jako
  `{value: "1234.5000", currency}`, číslo s `currency: null`; na první stránce `meta.without_date` po stavech
  (bez ohledu na období).

Od jádra 0.29.0 (kontrola archivu) se mění jen chybové odpovědi u souborů; nová trasa ani scope nepřibyly a nálezy
kontroly archivu externí API nevrací:

- `GET /documents/{id}/files/{fileId}/download` — když soubor přílohy v úložišti chybí, odpoví **410**
  `{"error": {"code": "file_missing", "message": "The stored file is missing."}}` (dřív 503). Opakování nepomůže,
  dokud správce soubor neobnoví ze zálohy; modul má 410 brát jako konečnou chybu.
- Výpadek úložiště souborů (nedostupný disk, nečitelný adresář) vrací na **každé** trase, i při nahrání souboru
  `POST /documents/{id}/files`, **503**
  `{"error": {"code": "storage_unavailable", "message": "File storage is unavailable."}}`; dřív
  `{"message": "File storage is unavailable."}` bez obálky. Výpadek je přechodný, opakování později smysl má.

Od jádra 0.30.0 (import z e-mailu) aditivně:

- `GET /inbox` a `GET /inbox/{id}` — nepovinné `source` = `{kind}`, `kind` je `folder` (sledovaný adresář nebo
  nahraný soubor) nebo `mail` (příloha zprávy z e-mailové schránky). Modul dostane **jen druh zdroje**: odesílatel,
  předmět, datum zprávy ani schránka se externím API ani webhookem nikdy nevracejí (osobní údaje třetích osob).
  Webhook `inbox.item_imported` se nemění. `rule_suggestion` počítají stejná pravidla jako webové rozhraní, u položky
  z e-mailu tedy i s podmínkami na odesílatele, předmět a schránku. Klient, který `source` nezná, ho ignoruje.

Od jádra 0.31.0 (hromadné změny) se externí API ani tvar webhooků nemění: žádná nová trasa, scope ani událost
a hromadnou změnu přes externí API spustit nejde. Mění se jen množství událostí: hromadná změna oddělení nebo hodnoty
pole pošle jednu `document.updated` za každý změněný doklad, až stovky najednou ([Katalog událostí](#katalog-událostí)).
Z importu z e-mailu ubylo připojení schránky Microsoft 365; externí API o schránkách nic nevrací, pro moduly se tím nic
nemění.

Od jádra 0.34.0 (vyloučení u Příchozích) se mění odpovědi dvou existujících tras a detail odmítnuté položky; nová
trasa, scope ani událost nepřibyly. Je to výjimka pro zpřísnění ochrany dat (výše) a týká se jen modulu, který
deklaruje vyhrazená pole `exclude_departments` nebo `exclude_types` a správce je vyplnil ([Nastavení modulu
v Administraci](#nastavení-modulu-v-administraci-od-0120)):

- `GET /inbox/{id}/text` a `PUT /inbox/{id}/suggestion` vrátí u položky, kterou modul podle vyloučení dostat nesmí,
  **403** ve standardní obálce s kódem `item_excluded` („The item belongs to a department or type this module
  excludes.“), nebo `item_unclassified` („The rules do not place the item; with exclusions set, its text is not given
  out.“). Odpověď nenese text, název oddělení ani typu. Opakování nepomůže, dokud se nezmění pravidla zatřídění nebo
  nastavení modulu; modul má položku přeskočit, ne hlásit chybu (AI modul: `excluded_by_core`, `unclassified_by_core`).
  Jiný 403 (`scope_missing`) zůstává chybou.
- `GET /inbox/{id}` — u takové položky `rule_suggestion.fields` = `[]` a `rule_suggestion.references` = `0` (obojí
  se počítá z textu). Typ a oddělení zůstávají, jak je určí pravidla (u nezatříděné položky je `rule_suggestion`
  `null`, u položky bez oddělení `department` `null`); tvar odpovědi se nemění.
- Modul, který nové kódy nezná, dostane 403 jako jinou chybu; text ani tak nedostane. Modul bez těchto polí
  (Reporty, ukázkové moduly) se nemění. Na čtení dokladů, hledání, příloh a statistik se vyloučení neuplatní.
