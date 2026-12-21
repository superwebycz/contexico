# Hello webhook — a demo module

English · [Česky](README.cs.md)

The smallest possible module: it receives a signed webhook, verifies the signature and writes the event to the server
output. It does not read anything from the API and does not write anything. Module author guide:
[`docs/modules.md`](../../../docs/modules.md).

**Permissions:** `documents:read` (needed to subscribe to document events). **Events:** `document.created`,
`document.approved`.

## Running it

1. Copy the directory `hello-webhook` to `MODULES_PATH` (in `.env` also `MODULES_ENABLED=true` and — because the module runs
   on `127.0.0.1` — `MODULES_ALLOW_PRIVATE_NETWORK=true`).
2. In Administration → Modules click “Refresh list”, activate the module and copy the signing secret.
3. Start the module (PHP 8.1+):

   ```
   CONTEXICO_WEBHOOK_SECRET=whsec_… php -S 127.0.0.1:9201 server.php
   ```

4. Create a document; within a minute the output shows the line `hello-webhook: evt_… document.created {"document_id":…}`.

The module refuses a request with a wrong or old signature (more than 5 minutes) with the response 401 — Contexico then
tries to deliver it again. It confirms success with the response 204.
