# Suggest demo — ukázkový modul návrhů zatřídění

[English](README.md) · Česky

Když Contexico dokončí text příchozí položky (`inbox.item_text_ready`), modul si text stáhne přes externí
API, a pokud obsahuje zadané klíčové slovo, navrhne typ dokumentu. Návrh se v Příchozích zobrazí jako
„Navrženo modulem Suggest demo“ a uživatel ho může převzít nebo změnit — modul nikdy nic nezatřídí sám.
Pravidla zatřídění mají přednost před návrhy modulů. Průvodce autorem modulu:
[`docs/modules.cs.md`](../../../docs/modules.cs.md).

**Oprávnění:** `catalog:read`, `inbox:read`, `inbox:text`, `inbox:suggest`. **Události:** `inbox.item_text_ready`.

## Spuštění

1. Zkopírujte adresář `suggest-demo` do `MODULES_PATH` (`MODULES_ENABLED=true`,
   `MODULES_ALLOW_PRIVATE_NETWORK=true`, protože modul běží na `127.0.0.1`).
2. V Administrace → Moduly ho aktivujte a zkopírujte token i podpisové tajemství (zobrazí se jen jednou).
3. Spusťte modul (PHP 8.1+, `allow_url_fopen` zapnuté):

   ```
   CONTEXICO_URL=http://127.0.0.1:8000 CONTEXICO_TOKEN=ctx_… CONTEXICO_WEBHOOK_SECRET=whsec_… \
   SUGGEST_KEYWORD=faktura SUGGEST_TYPE="Faktura přijatá" php -S 127.0.0.1:9202 server.php
   ```

4. Vložte do adresáře příchozích soubor se slovem „faktura“; po extrakci textu se u položky objeví návrh.

`SUGGEST_TYPE` musí být přesný název aktivního typu dokumentu. Odpověď na chybný požadavek
(`{"error": {"code": …}}`) modul zapíše do výstupu serveru.
