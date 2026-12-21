# Testovací soubory (fixtury)

[English](README.md) · Česky

Všechny soubory v `tests/Fixtures` jsou **uměle vytvořené** pro testy Contexica. Neobsahují skutečné osoby,
firmy, doklady ani data uživatelů; jména firem jsou smyšlená a IČO záměrně nesplňují kontrolní součet
(nemohou patřit skutečné firmě). Žádný soubor nepochází od třetí strany.

| Soubor (`files/`) | Původ | Použití |
|---|---|---|
| `sample.pdf`, `sample.png`, `sample.jpg`, `sample.txt` | minimální soubory vytvořené ručně (1 stránka, 1 × 1 px, dva řádky textu) | nahrávání příloh, kontrola typu souboru |
| `sample.docx`, `sample.xlsx` | skutečné soubory z LibreOffice 26.8 (dva řádky textu, tabulka 2 × 2; metadata „Contexico Fixtures“) | povolené typy příloh |
| `image.svg`, `page.html`, `plain.zip`, `program.exe` | malé soubory nebezpečných nebo nepovolených typů (`program.exe` je jen hlavička `MZ`, nic nespouští) | odmítnutí příloh |
| `search-text.pdf`, `search-scan.png`, `search-corrupt.pdf` | kopie fixtur extrakce (viz `extraction/README.md`) | scénáře hledání a OCR |
| `klasifikace-*.pdf` | text převedený LibreOffice skriptem `extraction/make-fixtures.sh` | pravidla zatřídění a pro pole |
| `package-text.docx`, `package-text.odt` | LibreOffice 26.8 z ručně psaného plochého ODF (`.fodt`) | text dokumentu Office (milník 27) |
| `package-sheet.xlsx`, `package-sheet.ods` | LibreOffice 26.8 z ručně psaného `.fods` | text sešitu (milník 27) |
| `package-slides.pptx`, `package-slides.odp` | LibreOffice 26.8 z ručně psaného `.fodp` | text prezentace (milník 27) |
| `package-empty.docx` | LibreOffice 26.8, jeden prázdný odstavec | příloha bez čitelného textu |
| `package-protected.docx`, `.xlsx`, `.odt`, `.ods` | LibreOffice 26.8 přes UNO bez okna, `sample` uložené s heslem `fixture` | zaheslované soubory |
| `package-mac-layout.docx`, `package-mimetype-late.ods` | testový pomocník `Tests\Concerns\BuildsPackages` | soubory, které `finfo` nepozná |

Fixtury extrakce textu a jejich očekávané výsledky popisuje `extraction/README.md`; obnovuje je
`extraction/make-fixtures.sh`.

Fixtury textu Office (milník 27) obnovuje `package/make-fixtures.sh` z ručně psaných plochých ODF v `package/`
(`.fodt`, `.fods`, `.fodp`). LibreOffice 26.8 je převádí bez okna (`soffice --headless --convert-to`) s vlastním
dočasným profilem (`-env:UserInstallation`); prezentace a zaheslované soubory ukládá přes UNO jako neupravený dokument,
protože Impress by při převodu přepsal datum a autora změny. V metadatech (`docProps/core.xml`, `docProps/app.xml`,
`meta.xml`, u zaheslovaných souborů uvnitř šifrované části) tak není jméno, stroj ani cesta, jen „Contexico Fixtures“
a pevné datum 17. 10. 2026 ze zdroje. Po každé obnově se liší jen časy položek ZIP, náhodná ID LibreOffice (revize,
`Rsid`, pole) a šifrovaná data zaheslovaných souborů. Kontrolní slova se hledají v testech a scénářích:
- `package-text`: tělo `šafránovka` a `marmalith`, vložená revize `ivorystrand`, poznámka pod čarou `notabelka`,
  záhlaví `heronvale`, zápatí `pelicanor` s polem čísla stránky (výsledek `1`, kód pole `PAGE`), textové pole
  `boxelwind` (DOCX ho má v `mc:AlternateContent` dvakrát), tabulka s IČO 12345670, DIČ CZ12345670, datem 17.10.2026,
  buňkou se dvěma odstavci „Dodavatel:“ a „Kalcitovna s.r.o.“ a odstavec „IČO:“ s tabulátorem. Nečte se smazaná
  revize `delquorin` ani komentář `remarkova`.
- `package-sheet`: list „Přehled“ s IČO jako text i jako číslo s formátem `00000000` (01234567), datem, časem 14:30,
  trváním 26:30, částkou 1250.5 v Kč, vzorcem s uloženou hodnotou 2501, datem s časem, buňkou se dvěma odstavci
  `jalovcovka` a `quillfeather`, pravdivostní a chybovou hodnotou; druhý list „Sklad vlnovka“ s `jantarek`; skrytý
  list „Skryto“ s `skrytovka`. Nečte se komentář buňky `poznamkovec`.
- `package-slides`: snímek `slajdovka` a `quorvantine` s poznámkami řečníka „Purchase order notarin“, snímek
  s tabulkou (IČO, buňka se dvěma odstavci `tabulon`), skrytý snímek `skrytoslajd`. Nečte se komentář snímku
  `prezkoment`.
- `package-mac-layout.docx` má text `orchardine` a rozložení Wordu pro Mac (tři části `customXml` a miniatura před
  `word/`, `finfo` vrací `application/octet-stream`); `package-mimetype-late.ods` má text `ferulovka` a `mimetype`
  na pozici 18 v ZIPu (počítáno od 0, jako `pivot.ods` z nápovědy LibreOffice; `finfo` vrací `application/zip`).

Zaheslované DOCX a XLSX jsou kontejner OLE (proudy `EncryptionInfo` a `EncryptedPackage`), zaheslované ODT a ODS
balík s `mimetype`, `encrypted-package` a `META-INF/manifest.xml` s `manifest:encryption-data`. Ostatní balíky (bomba,
mnoho položek, lživé velikosti, `DOCTYPE`, „billion laughs“, starý manifest, šifrování po položkách, poškozený soubor,
špatný kořen, koncový prázdný blok ODS a vyrobený kontejner OLE) vyrábí za běhu testů pomocník
`Tests\Concerns\BuildsPackages`. Šablona python-docx ani soubory z nápovědy LibreOffice se do repozitáře nekopírují.

Měřicí sada propojení dokladů (milník 18) je v `linking/`: 27 smyšlených objednávek, faktur, smluv, dodatků a dobropisů
česky i anglicky (`documents/*.txt`) a ručně zapsané očekávané výsledky v `expected.json` — vlastní čísla, vazby
(ve směru odkazu), nevyřešené a nejednoznačné odkazy a čísla, která se musí zahodit (vlastní číslo, rok, krátké
číslo, IČO, DIČ, IBAN, variabilní symbol, data). Očekávané výsledky se nikdy nepočítají propojovačem. Sadu obnovuje
`linking/make-fixtures.php`; žádné její číslo se před použitím nevyskytovalo v datech dev instance (ověřeno dotazem
jen pro čtení 2026-10-28).

Milník 19 sadu rozšířil o 49 dokladů (celkem 76, v `expected.json` u dokladu `milestone`). **Naše firma** je v testech
Měřicí odběratel a.s., IČO 87654321, DIČ CZ87654321 (`our_company`); dodavatelé Alfa, Gama a Brightline a dodavatelé
Beta a Delta už nesdílí IČO, vazby, nevyřešené a nejednoznačné odkazy milníku 18 zůstaly stejné. `identifiers` uvádí
u každého dokladu IČO a DIČ, která má najít čtenář identifikátorů (slepené sloupce z pdftotext, DIČ `CZ…`, anglické
Company ID, Company No., VAT ID a VAT No., štítek uprostřed řádku, IČO jen v poli `supplier_ico`). Každá vazba má
očekávaný stav protistrany (`counterparty`: `same`, `different`, `unknown`; protistrana = identifikátory bez Naší firmy)
a měny (`currency`; měna jen z polí částky `amount_total` u faktur a objednávek a `contract_value` u smluv; načítání sady
v `AutomaticLinkingTest::measurementSet()` je definuje u typů jako pole typu částka). Záměrné rozpory jsou
`fv-objednavka-smlouva → sod-delta`, `fv-rozpor → obj-zeta-okna` (jiné IČO) a `fv-dic-jina-firma → obj-eta` (DIČ jedné
firmy × IČO jiné); jinou měnu má `fv-mena-eur → obj-omikron-stoly`.
`fv-lambda` nese jen naše IČO a jméno dodavatele, protistranu dostane až ze zapamatovaného jména (`remembered_names`).
`relations_without_number` jsou zmínky bez čísla (dodatek s datem a stranami, „dle smlouvy ze dne …“, „under the …
agreement dated …“, doklady bez protistrany) s doslovným citátem, daty, slovy předmětu, správným dokladem, úplnou
množinou kandidátů podle pravidel části B2 a rušivými doklady, po třech česky a anglicky s protistranou i bez ní;
generátor je zapisuje i do evalu modulu jako `relations`.
`searches_without_number` jsou dotazy „typ + předmět“ česky a anglicky s očekávanými doklady po použití filtru typu
(`documents`, přímé shody) a v `via_link` s doklady filtrovaného typu, které mezi přímými shodami nejsou, ale mají
jednu vazbu na doklad jiného typu se slovem zbytku dotazu (část A2 „Nalezeno přes souvislost“; u každého `document` a
`via` — doklady, přes které se našel; prázdný seznam = prázdný blok). Slova dotazu se porovnávají jako předpony podle
`SearchQuery::stem`. Záměrné případy A2 jsou `sml-kappa` (kupní smlouva bez slov „kancelářské židle“, najde se přes
objednávku `obj-kappa`) a anglicky `ctr-willowmere` (smlouva bez „office chairs“, najde se přes fakturu
`inv-willowmere`); vedlejší výsledky stávajících vazeb (`faktury na kancelářské židle`, `faktury za úklid`,
`smlouvy o servisu tiskáren`) jsou zapsané také. `rest` je text, který jde do fulltextu: dotaz bez slova typu a bez
výplňových slov na jeho začátku („hledám“, „find all“); test měření ho porovnává s `RelationQuery`.
Žádné číslo, IČO ani DIČ sady a žádné jméno nové firmy se nevyskytuje v datech dev instance (ověřeno dotazem jen pro
čtení 2026-11-01).

Ověřovací sada reportů (milník 20) je v `reports/`: `fixtures.json` popisuje smyšlená oddělení, uživatele (jeden
deaktivovaný), typ faktury ve třech verzích (splatnost ve verzi 1 text, ve verzích 2–3 datum; „K úhradě“ ve verzi 2
number, ve verzi 3 amount), typ smlouvy, 22 dokladů a kola schvalování; časy jsou řetězce UTC, jak je zapisuje aplikace.
Faktury pokrývají splatnost včera, dnes, zítra, za 7 a 8 dní, chybějící, neplatnou (`2026-02-30`) a ve verzi s textovým
polem; stavy koncept, ve schvalování (úroveň 2 z 2 se dvěma schvalovateli i úroveň 1 z 2), zamítnuto (ve druhém kole) a
schváleno; částky v CZK a EUR, amount bez měny, number, zápornou a chybějící. Doklad založený 31. 10. 2026 23:30 UTC patří
v Praze listopadu; další doklady a rozhodnutí leží kolem obou přechodů času (25. 10. 2026, 28. 3. 2027). Čas z hodiny
02:00–02:59 UTC 28. 3. 2027 sada nemá; do verze 0.32.3 ho relace databáze v Europe/Prague nezapsala (chyba 1292), od ní
se ukládá jako kterýkoli jiný (ověřují `ExtStatsTest` a `DaylightSavingTimeTest`).
Kola schvalování obsahují schvalovatele dvou úrovní téhož dokladu, zamítnutí, zrušený krok a krok bez `activated_at`.
`expected.json` drží ručně spočítané výsledky ke dni 9. 11. 2026 v Europe/Prague: odpovědi jádra `/api/ext/v1/stats/*`
(`stats`, ověřuje `ExtStatsTest`) a výsledky modulu reportů R1–R3 (`reports`, ověří testy modulu v části B; pravidla
výpočtu jsou u každého reportu v `rules`). Klíče (`F01`, `T1`, `U1`, `D1`) nahrazuje id načítání sady. Žádné jméno ani
číslo sady se nevyskytuje v datech dev instance.

Ověřovací sada protistran (milník 22) je v `counterparties/`: 20 smyšlených faktur, objednávek a smluv česky, anglicky
a jedna německy (`texts/*.txt`) a ručně zapsané očekávané výsledky v `expected.json`. Sada nemá generátor; texty
i očekávané výsledky se upravují ručně a nikdy se nepočítají čtenářem ani službou protistran. **Naše firma** je jako
v sadě propojení Měřicí odběratel a.s., IČO 87654321, DIČ CZ87654321 (`our_company`). `types` popisuje tři typy
s jejich textovými poli (`supplier_ico`, `supplier_ein`) a přepínačem Protistrany (`counterparties`), který testy zapnou
u všech tří; `documents` uvádí u dokladu typ, jazyk, název, soubor, hodnoty polí a v `case`, co doklad ověřuje.
Česky: IČO a DIČ téže firmy pod sebou, slepené sloupce z pdftotext, naše IČO a DIČ v bloku Odběratel nad dodavatelem,
faktura bez IČO dodavatele jen se jménem (`fv-vrana-bez-ico`, protistranu jí dá až zapamatované jméno
z `remembered_names`) a dohoda se dvěma různými firmami, z nichž druhá je uvedená jen s DIČ. Anglicky a německy: Company
No, Company Registration No, Company Number: SC123456, VAT Reg No: GB…, EIN: 12-3456789 v textu i v poli `supplier_ein`,
Tax ID: 12-3456789, FEIN s holými 9 číslicemi, ABN ve skupinách bez dvojtečky, USt-IdNr.: DE…, EU VAT No: FR…
a UID-Nr.: ATU…. Záměrně se nečtou (`not_read`, doslovný citát textu nebo hodnota pole s důvodem): Handelsregister:
HRB 12345, Tel: 12-3456789, IBAN, tvar SSN (Tax ID: 123-45-6789 a pole `supplier_ein` = 123-45-6789), holých 9 číslic
za obecným daňovým štítkem (Tax ID: 123456789, Federal Tax ID: 123456789), obecné registrační štítky (Charity
Registration No: 1123456, Customer Registration No: 2345678), CRN: 123 456 789A a CRN: 12345678, německé „ein“ před
číslem a řádek „VAT 20 %“ s částkou. Každý citát sám o sobě nedává žádný identifikátor.
`identifiers` uvádí u každého dokladu identifikátory, které má vrátit čtenář po části A1 (`kind`, normalizovaná
hodnota, `source`; nejdřív pole, pak text v pořadí výskytu, každý jednou za zdroj; bez zapamatovaných jmen, Naše firma
zůstává). Dnešní čtenář (před A1) dává stejný výsledek u 12 dokladů; u 8 dokladů se štítky z A1 (Company Registration
No, Company Number, EIN, Tax ID ve tvaru EIN, FEIN, ABN, USt-IdNr., UID-Nr.) nečte nic (ověřeno spuštěním 2026-11-13).
`counterparties` je 14 protistran po synchronizaci všech dokladů s Naší firmou a bez zapamatovaných jmen (části A2
a A3). Klíč (`javor`, `harrowgate-vat`) je jen označení v sadě a `firm` jméno firmy v textu; protistrana po synchronizaci
jméno nemá. `identifiers` jsou identifikátory, podle kterých se protistrana najde: každý z nich vede na tuto protistranu
(IČO a české DIČ se stejnými číslicemi jsou jedna protistrana) a protistrana nemá uložený jiný. Zda je u takové dvojice
uložené IČO, DIČ nebo obojí, sada nepředepisuje, protože to může záviset na pořadí dokladů. `documents` jsou doklady
s automatickým řádkem, `documents_with_remembered_names` doklady po schválení zapamatovaného jména. Žádná protistrana
nemá identifikátor Naší firmy. `without_counterparty` a `without_counterparty_with_remembered_names` jsou doklady bez
protistrany. `merges` je případ Company No × GB VAT: `harrowgate` a `harrowgate-vat` jsou dvě protistrany téže firmy,
protože firma a DPH se porovnávají jen u `CZ` + 8 číslic; po sloučení zdroje `source` do cíle `target` je z nich jedna
(`result`, `counterparties_after` nesloučených protistran) a nová synchronizace je znovu nerozdělí. Protistrana
`cedar-ridge` (123456789) je zároveň past: kdyby čtenář četl SSN, holé Tax ID, Federal Tax ID, Tel nebo CRN jako firmu,
přibyl by k ní další doklad.
Česká IČO sady nesplňují kontrolní součet a stejně tak zahraniční čísla s veřejným kontrolním výpočtem (GB VAT, ABN,
německé, francouzské a rakouské DIČ). Místo ABN 51 824 753 556 ze zadání má sada smyšlené ABN 63 418 270 935, protože
číslo ze zadání kontrolu mod 89 splňuje a mohlo by patřit skutečné firmě. Ostatní hodnoty ze zadání (SC123456,
12-3456789, 123-45-6789, 123456789 a nečtené hodnoty) jsou obecně používané vzory. Žádný identifikátor, číslo dokladu,
nečtená hodnota ani jméno firmy sady se nevyskytuje v datech dev instance (`document_identifiers`, názvy a metadata
dokladů, uložené texty dokladů a Příchozích, názvy souborů); stejně tak Naše firma testů. Ověřeno dotazem jen pro čtení
2026-11-13.

Zprávy importu z e-mailu (milník 30) jsou v `mail/`: zdroje RFC 5322 s ručně psanými hlavičkami, jen s fiktivními
doménami (`acme.example`, `example.test`), a přílohami z `files/` v base64 (`sample.pdf`, `sample.png`, `program.exe`).
`dve-pdf-a-logo.eml` má dvě PDF (druhé s připsaným komentářem PDF, aby se obsah lišil) a logo `cid:` v těle HTML,
`podvrzene-pdf.eml` spustitelný soubor pojmenovaný `.pdf`, `jen-text.eml` jen text, `preposlana-faktura.eml` zprávu
od `kolega@example.test` s fakturou od `invoices@acme.example` přeposlanou jako příloha (`message/rfc822` s PDF;
upřesnění 7: odesílatel a předmět vnitřní zprávy, „Přeposlal“ podle obálky). Každé `RUNID` (předmět,
Message-ID, názvy příloh) nahradí e2e test svým kódem běhu (`mailFixture()` v `tests/e2e/support/mail-server.ts`,
který zároveň převede konce řádků na CRLF).
