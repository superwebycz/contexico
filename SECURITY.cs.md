# Hlášení bezpečnostních chyb

[English](SECURITY.md) · Česky

Děkujeme, že pomáháte Contexico udržet bezpečné.

## Jak zranitelnost nahlásit

Zranitelnost hlaste **soukromě** formulářem GitHubu pro soukromé hlášení zranitelností:
<https://github.com/superwebycz/contexico/security/advisories/new> (je potřeba účet na GitHubu).

Nezakládejte veřejné hlášení ani nezveřejňujte podrobnosti, dokud není oprava vydaná.

Uveďte prosím:
- verzi Contexica (Administrace → Stav systému nebo `config/contexico.php`, klíč `version`),
- popis chyby a její dopad,
- postup, jak ji zopakovat (ideálně na čisté instalaci s ukázkovými daty),
- zda už o chybě ví někdo další.

## Co hlásit soukromě

Vše, co by mohl zneužít útočník: obejití přihlášení nebo oprávnění, přístup k cizím dokladům, únik hesel,
tokenů nebo tajemství modulů, spuštění kódu, SSRF přes webhooky modulů, SSRF přes e-mailové schránky, únik hesel
schránek, únik obnovovacího tokenu schránky Microsoft 365 (v odpovědi API, logu, auditu, cache, relaci nebo textu
chyby), podvržený návrat z přihlášení u Microsoftu (např. cizí nebo opakovaný kód či `state`, který připojí cizí
schránku nebo přihlášení uloží k jiné schránce či jinému správci), XSS, obejití bezpečnostní hlavičky
`Content-Security-Policy` (spuštění skriptu bez nonce nebo z cizí adresy), spuštění výrazu Alpine.js z dat (text
dokladu, názvy, metadata nebo odpověď modulu, který se v obrazovce vyhodnotí jako atribut Alpine) a podobné chyby.
Běžné chyby bez bezpečnostního dopadu hlaste obvyklou cestou.

## Co můžete čekat

- potvrzení přijetí do 7 dní,
- průběžnou informaci o posouzení a opravě,
- zmínku v `CHANGELOG.cs.md` u opravy (pokud si ji přejete).

Projekt je před verzí 1.0; opravy vycházejí jen pro poslední vydanou verzi.
