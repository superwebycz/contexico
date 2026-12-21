# Jak přispívat

[English](CONTRIBUTING.md) · Česky

## Vývojové prostředí

Požadavky a instalace jsou v [`docs/administrace.md`](docs/administrace.md#instalace). Pro vývoj:

```
composer install
npm install
cp .env.example .env    # upravte databázi
php artisan key:generate
php artisan migrate
composer dev            # web, fronta a plánovač v jednom okně
```

## Kontroly

- `composer quality` — kontrola syntaxe, Pint (styl kódu), PHPStan level 8, testy s pokrytím řádků aspoň 90 %,
  `composer audit`, kontrola, že počet testů neklesne pod minimum (proměnná `min` ve `scripts/quality-gate.sh`),
  kontrola, že `.env` není v repozitáři, a stejné kontroly přibalených modulů v `modules/ai-suggest`
  a `modules/reports` (nejdřív v každém z nich spusťte `composer install`). Musí projít před každým commitem; hlídá to
  hook `scripts/pre-commit` (instalace `bash scripts/install-git-hooks.sh`). `--no-verify` nepoužívejte.
- `composer user-tests` — e2e testy v prohlížeči (Playwright, oddělená databáze) a uživatelské scénáře, které
  proklikávají běžící vývojovou instanci ve viditelném okně prohlížeče.
- `bash scripts/release-check.sh` — kontrola čistoty repozitáře (tajemství, osobní data, soubory, které do
  repozitáře nepatří); zpráva v `storage/release-check-report.txt`.

## Testovací databáze

Testy běží nad samostatnou databází `contexico_test`:

```sql
CREATE DATABASE contexico_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL ON contexico_test.* TO 'contexico'@'localhost';
```

```bash
php artisan test          # testy (unit, feature, architecture)
composer quality          # kompletní kontrola: lint, Pint, PHPStan level 8, testy, audit
composer user-tests       # Playwright e2e + všechny uživatelské scénáře (běžící dev instance)
tail -f storage/e2e/user-tests.log   # průběh user-tests z jiného terminálu: [hotovo/celkem] čas, počet chyb, test
```

Testy se skutečnými nástroji jsou ve skupině `extraction-binaries` (`php artisan test --group=extraction-binaries`):
potřebují `poppler-utils`, `tesseract-ocr` s jazyky `ces` a `eng`, rozšíření PHP `zip` a `xmlreader` (čtečka textu
Office, balík `php8.3-zip`) a část z nich `prlimit` (util-linux). Bez nich se přeskočí; s `CONTEXICO_REQUIRE_BINARIES=1`
je přeskočení chyba. Fixtury Office z LibreOffice v `tests/Fixtures/files/` obnovuje
`bash tests/Fixtures/package/make-fixtures.sh` (LibreOffice bez okna); původ každé fixtury je
v [`tests/Fixtures/README.cs.md`](tests/Fixtures/README.cs.md).

## API (přehled pro vývojáře)

| Metoda | Cesta | Popis |
|---|---|---|
| POST | `/api/login` | `email`, `password`, volitelně `device_name`; vrací Bearer token |
| POST | `/api/logout` | zneplatní aktuální token |
| GET | `/api/me` | přihlášený uživatel |
| GET | `/api/health` | health-check (včetně DB) |
| GET | `/api/currencies` | seznam měn (CZK + 20 hlavních světových); název a značka podle jazyka (`CZK` se v češtině ukáže jako „Kč“) |
| GET | `/api/document-types` | seznam typů (čtení pro všechny přihlášené kvůli formuláři dokladu); filtr `?active=1\|0` (nebo `true\|false`) |
| GET | `/api/document-types/{id}` | detail s poli; `?version=N` vrátí starší verzi definice |
| GET | `/api/departments` | seznam oddělení (filtr `?active=`) |
| GET | `/api/users` | seznam uživatelů jen s `id` a `name` (výběr pro pole `user_ref` a filtr autora) |

Doklady a přílohy (`user` vidí a upravuje jen své doklady, cizí doklad vrací 404; `admin` vidí a upravuje vše):

| Metoda | Cesta | Popis |
|---|---|---|
| GET | `/api/documents` | seznam viditelných dokladů; filtry `document_type_id`, `department_id`, `status`, `created_by` (jen admin); `sort` = `created_at`, `name`, `id` (s `-` sestupně, výchozí `-created_at`); `per_page` 1–100 (výchozí 25), `page` |
| POST | `/api/documents` | založení dokladu: `name`, `document_type_id` (aktivní typ), `department_id` (aktivní oddělení), `metadata` podle aktuální verze typu |
| GET | `/api/documents/{id}` | detail včetně metadat a aktivních příloh |
| PUT | `/api/documents/{id}` | úprava `name`, `department_id`, `metadata` (jen `draft`, jinak 409); validuje se podle verze typu uložené u dokladu; bez `metadata` zůstanou hodnoty beze změny |
| POST | `/api/documents/{id}/files` | upload přílohy (multipart, pole `file`) |
| GET | `/api/documents/{id}/files/{fileId}` | stažení přílohy (`Content-Disposition: attachment`, `X-Content-Type-Options: nosniff`) |
| DELETE | `/api/documents/{id}/files/{fileId}` | logické odebrání přílohy (jen `draft` a `rejected`); soubor zůstává v úložišti, extrahovaný text se smaže |

Hodnoty metadat podle datového typu pole: `text` řetězec (max. 1000 znaků), `number` JSON číslo (ne řetězec), `date` `RRRR-MM-DD`, `amount` objekt `{"value": 1250.5, "currency": "CZK"}`, `select` jedna z možností pole, `department_ref` id aktivního oddělení, `user_ref` id uživatele. Neznámé klíče se odmítnou, prázdné nepovinné hodnoty se neukládají. Doklady nelze mazat (patří k retenci).

Přílohy se ukládají přes rozhraní `App\Storage\DocumentStorage` na privátní disk `documents` (výchozí `storage/app/documents`, mimo webroot, bez veřejné URL). Typ souboru se určuje z obsahu (`finfo`), přípona musí obsahu odpovídat. Balík Office, který `finfo` nepozná (`application/zip` nebo `application/octet-stream` u přípony `docx`, `xlsx`, `pptx`, `odt`, `ods`, `odp`), dostane záložní nahlédnutí do balíku ve `FileInspector` (`App\Documents\PackageType`: u OOXML `Override` hlavní části v `[Content_Types].xml` přesně typu přípony a ta část v balíku, u ODF položka `mimetype` přesně MIME přípony a `content.xml`; hlavní část se nerozbaluje) a uloží se s kanonickým MIME; bez rozšíření `zip` a `xmlreader` se odmítne jako dřív. Kontejner OLE s příponou `docx`, `xlsx` nebo `pptx` (zaheslovaný nebo starý soubor Office) se odmítne kódem `file_protected_or_legacy`. Limity v `.env`:

| Proměnná | Výchozí | Význam |
|---|---|---|
| `DOCUMENTS_STORAGE_ROOT` | `storage/app/documents` | adresář úložiště příloh |
| `DOCUMENTS_MAX_FILE_SIZE_KB` | `20480` | max. velikost jednoho souboru |
| `DOCUMENTS_ALLOWED_TYPES` | `pdf,docx,xlsx,pptx,odt,ods,odp,png,jpg,txt` | allowlist přípon (jen z této sady) |
| `DOCUMENTS_MAX_FILES` | `20` | max. počet aktivních příloh na doklad |
| `DOCUMENTS_UPLOADS_PER_MINUTE` | `20` | max. počet uploadů za minutu na uživatele |

PHP musí velké soubory propustit: nastavte v `php.ini` `upload_max_filesize` alespoň na limit (např. `20M`) a `post_max_size` o něco výš (např. `21M`). Výchozí PHP má 2M/8M a větší soubory odmítne dřív, než se dostanou do aplikace.

Každá změna dokladu a práce s přílohou se zapisuje do audit logu (`audit_events`, jen zápis) včetně IP adresy klienta. Běží-li aplikace za reverzní proxy (nginx, load balancer), uveďte její adresu v `TRUSTED_PROXIES` (čárkou oddělené IP nebo CIDR), jinak se do auditu zapíše IP proxy. Ve výchozím stavu se hlavičkám `X-Forwarded-*` nevěří, takže je klient nemůže podvrhnout; `TRUSTED_PROXIES=*` nepoužívejte.

Správa (jen role `admin`; ostatní dostanou 403):

| Metoda | Cesta | Popis |
|---|---|---|
| POST | `/api/document-types` | vytvoření typu (volitelně s poli `fields`) |
| PUT | `/api/document-types/{id}` | úprava; strukturální změna polí zvýší verzi; `code` nelze po vytvoření změnit (lze vynechat) |
| POST | `/api/document-types/{id}/deactivate` | deaktivace (mazání neexistuje) |
| POST | `/api/departments` | vytvoření oddělení; název musí být unikátní (bez ohledu na velikost písmen) |
| PUT | `/api/departments/{id}` | úprava oddělení |
| POST | `/api/departments/{id}/deactivate` | deaktivace oddělení |

Admin API je omezeno na 120 požadavků za minutu na uživatele, ostatní API (doklady, přílohy, číselníky pro formulář) má samostatný limit `API_PER_MINUTE` (výchozí 300) požadavků za minutu na uživatele.

Chráněné endpointy vyžadují hlavičku `Authorization: Bearer <token>` s tokenem uživatele z `POST /api/login` (externí klienti). Moduly mají vlastní token `ctx_…`, který platí jen na `/api/ext/v1` (viz `docs/modules.cs.md`). Webové UI používá stejné endpointy, ale jako Sanctum stateful klient se session cookie (httpOnly, CSRF token v `X-CSRF-TOKEN`); v tom případě `POST /api/login` token nevydává. Stránka `/dashboard` je chráněná na serveru (nepřihlášený dostane 302 na `/login`). Login je omezen na 5 pokusů za minutu (e-mail + IP).

```bash
curl -X POST http://localhost:8000/api/login -H 'Accept: application/json' \
  -d 'email=admin@example.com' -d 'password=...'
```

Úplný seznam rout vypíše `php artisan route:list --path=api`; API pro moduly popisuje [`docs/api/ext-v1.yaml`](docs/api/ext-v1.yaml).

## Konvence

- Kód, názvy, komentáře a commity jsou **anglicky**. Každý dokument je anglicky
  i česky (`README.md` a `README.cs.md`, `docs/administration.md` a `docs/administrace.md`); měňte obě verze zároveň.
  Jejich stavbu porovnává `DocumentationLinksTest`.
- Architektonická pravidla hlídají testy v `tests/Architecture` (spouští je `composer quality`). Webové rozhraní je
  tenký klient nad `/api/*`.
- Nové migrace se řadí za poslední existující; provedené migrace se nepřejmenovávají ani nemění.
- Testovací data jsou vždy smyšlená (`@example.test`, IČO bez platného kontrolního součtu).

## Postup práce

Každá změna musí projít `composer quality`; git hook `scripts/pre-commit` ho spouští před každým commitem (instalace
`bash scripts/install-git-hooks.sh`) a `git commit --no-verify` se nikdy nepoužívá. E2e testy a uživatelské scénáře
proti běžící vývojové instanci spouští `composer user-tests` (viz Kontroly). Změny, které se týkají uživatelů, se
zapisují do `CHANGELOG.md` a `CHANGELOG.cs.md`.

## Licence a smlouva s přispěvateli

Contexico je pod licencí `AGPL-3.0-or-later` ([`LICENSE`](LICENSE)). Autor projektu a držitel autorských práv, Miroslav
Novotný, ho licencuje i za jiných podmínek, včetně komerční licence (duální licencování).

Příspěvky kódu do jádra (pull requesty) se zatím nepřijímají, dokud nebude zveřejněna smlouva s přispěvateli (CLA).
Podle CLA se příspěvek přijme jen se souhlasem přispěvatele, že příspěvek smí být šířen pod touto licencí a že autor
projektu ho smí licencovat i za jiných podmínek. Hlášení chyb a návrhy funkcí jsou vítané přes GitHub Issues.
Bezpečnostní chyby hlaste jen soukromě, jak popisuje [`SECURITY.cs.md`](SECURITY.cs.md).
