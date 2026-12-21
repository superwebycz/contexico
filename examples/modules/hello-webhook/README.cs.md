# Hello webhook — ukázkový modul

[English](README.md) · Česky

Nejmenší možný modul: přijme podepsaný webhook, ověří podpis a událost zapíše do výstupu serveru. Nic
nečte z API ani nezapisuje. Průvodce autorem modulu: [`docs/modules.cs.md`](../../../docs/modules.cs.md).

**Oprávnění:** `documents:read` (nutné pro odběr událostí dokladů). **Události:** `document.created`,
`document.approved`.

## Spuštění

1. Zkopírujte adresář `hello-webhook` do `MODULES_PATH` (v `.env` také `MODULES_ENABLED=true` a — protože
   modul běží na `127.0.0.1` — `MODULES_ALLOW_PRIVATE_NETWORK=true`).
2. V Administrace → Moduly klikněte na „Obnovit seznam“, modul aktivujte a zkopírujte podpisové tajemství.
3. Spusťte modul (PHP 8.1+):

   ```
   CONTEXICO_WEBHOOK_SECRET=whsec_… php -S 127.0.0.1:9201 server.php
   ```

4. Založte doklad; do minuty se ve výstupu objeví řádek `hello-webhook: evt_… document.created {"document_id":…}`.

Požadavek s chybným nebo starým podpisem (více než 5 minut) modul odmítne odpovědí 401 — Contexico ho pak
zkusí doručit znovu. Úspěch potvrzuje odpovědí 204.
