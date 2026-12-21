# Suggest demo — a demo module for classification suggestions

English · [Česky](README.cs.md)

When Contexico finishes the text of an Inbox item (`inbox.item_text_ready`), the module downloads the text through the
external API and, if it contains the given keyword, suggests a document type. The suggestion appears in the Inbox as
“Suggested by module Suggest demo” and the user can accept or change it — the module never files anything by itself.
Classification rules take precedence over the suggestions of modules. Module author guide:
[`docs/modules.md`](../../../docs/modules.md).

**Permissions:** `catalog:read`, `inbox:read`, `inbox:text`, `inbox:suggest`. **Events:** `inbox.item_text_ready`.

## Running it

1. Copy the directory `suggest-demo` to `MODULES_PATH` (`MODULES_ENABLED=true`,
   `MODULES_ALLOW_PRIVATE_NETWORK=true`, because the module runs on `127.0.0.1`).
2. Activate it in Administration → Modules and copy both the token and the signing secret (they are shown only once).
3. Start the module (PHP 8.1+, `allow_url_fopen` on):

   ```
   CONTEXICO_URL=http://127.0.0.1:8000 CONTEXICO_TOKEN=ctx_… CONTEXICO_WEBHOOK_SECRET=whsec_… \
   SUGGEST_KEYWORD=invoice SUGGEST_TYPE="Received invoice" php -S 127.0.0.1:9202 server.php
   ```

4. Put a file with the word “invoice” into the inbox directory; after the text has been extracted, the suggestion appears at
   the item.

`SUGGEST_TYPE` must be the exact name of an active document type. The module writes the response to an invalid request
(`{"error": {"code": …}}`) to the server output.
