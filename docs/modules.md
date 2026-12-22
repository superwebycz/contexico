# Modules for Contexico — module author guide

English · [Česky](modules.cs.md)

A module is a **separate service outside Contexico** (another process, another machine or another language). Contexico
**never runs or reads** its code — from the directory of the module it reads only `manifest.json`. The module talks to
Contexico only through the **external API v1** (`/api/ext/v1`, specification [`docs/api/ext-v1.yaml`](api/ext-v1.yaml))
and receives **signed webhooks** about events. A real module built this way is the optional AI module
([`administration.md`](administration.md#ai-module)).
The steps for administrators (switching on, activation, settings, usage) are in the
[Administrator manual](administration.md#modules).

## Life cycle

1. **Scanning** — the administrator copies the directory of the module to `MODULES_PATH`; Contexico finds it in the
   scheduled scan (every 5 minutes) or after “Refresh list” in Administration → Modules. A valid description = the
   status *Inactive*, an invalid one = *Invalid* with the code of the reason.
2. **Activation** — in the dialog, the administrator sees the requested scopes (with the level of risk) and events;
   after confirmation the token (`ctx_…`) and the signing secret (`whsec_…`) are shown **once**. Copy them to the
   configuration of the module; Contexico stores only a SHA-256 hash of the token, and the secret encrypted. A webhook
   address and a secret are given only to a module that subscribes to events **or** offers a capability (since 0.20.0
   also without events); with neither, `webhook_url` is not used and no secret is created. A module with capabilities
   only (without events) that was activated by a core before 0.20.0 gets an address and a secret only after its
   `manifest.json` changes and the change is approved, or after deactivation and a new activation.
3. **Changes of the description** — smaller requirements (fewer scopes/events) are narrowed automatically; new scopes,
   new events or a different `webhook_url` move the module to the status *Needs approval* — until this is confirmed, the
   original approval applies and the token does not change. A change of the version, the texts or `homepage` changes
   nothing.
4. **A directory that disappeared** — an active module moves to the status *Missing* and **keeps working** (the service
   runs elsewhere); an inactive module is removed from the list.
5. **Deactivation** — the token stops working, pending deliveries are cancelled, the secrets and the suggestions of the
   module are deleted. The history (the audit, documents created by the module) stays. **Renewing the token** issues a
   new token and a new secret, and the old token stops working immediately.

## Directory and module description

```
<MODULES_PATH>/<id>/manifest.json
```

The name of the directory must equal `id`. Symbolic links are not followed.

```json
{
  "manifest_version": 1,
  "id": "suggestions-demo",
  "name": "Ukázkový návrh zatřídění",
  "name_en": "Demo classification suggestions",
  "version": "1.0.0",
  "description": "Čte text příchozí položky a navrhuje typ dokumentu.",
  "description_en": "Reads the text of an incoming item and suggests a document type.",
  "author": "Name of the author",
  "homepage": "https://example.org/suggestions-demo",
  "license": "MIT",
  "requires": { "contexico": ">=0.9.0" },
  "scopes": ["inbox:read", "inbox:text", "inbox:suggest", "catalog:read"],
  "events": ["inbox.item_text_ready"],
  "webhook_url": "http://localhost:9201/hook"
}
```

| Field | Required | Rule | Error code |
|---|---|---|---|
| `manifest_version` | yes | `1` | `unsupported_manifest_version` |
| `id` | yes | `^[a-z][a-z0-9-]{2,39}$`, the same as the directory | `invalid_id`, `id_mismatch` |
| `name` | yes | 1–80 characters | `invalid_name` |
| `name_en` | no | (since 0.21.0) the English name, 1–80 characters | `invalid_name` |
| `version` | yes | `X.Y.Z`, optionally with a pre-release label (`1.0.0-dev`, `2.1.0-rc.1`) | `invalid_version` |
| `author` | yes | 1–80 characters | `invalid_author` |
| `description` | no | up to 500 characters | `invalid_description` |
| `description_en` | no | (since 0.21.0) the English description, up to 500 characters | `invalid_description` |
| `license` | no | up to 40 characters | `invalid_license` |
| `homepage` | no | only `http`/`https` | `invalid_homepage` |
| `requires.contexico` | no | `>=X.Y.Z` | `invalid_requires`, `incompatible_version` |
| `scopes` | no | a subset of the catalogue | `unknown_scope` |
| `events` | no | a subset of the catalogue, with the matching read scope | `unknown_event`, `event_without_scope` |
| `webhook_url` | with events or capabilities (since 0.20.0) | `http`/`https`, without a user name and password, up to 500 characters | `webhook_required`, `invalid_webhook_url` |
| `capabilities` | no | (since 0.19.0) a list of entries `{key, setting}`: `key` from the [catalogue of capabilities](#module-capabilities-since-0190), `setting` = the key of a settings field of the type `boolean` that switches the capability on (without it, always on); a known capability at most once | `invalid_capabilities` (not a list; a known capability twice or with a switch other than a `boolean` field) |

Other codes: `too_large` (over `MODULES_MANIFEST_MAX_BYTES`), `not_utf8`, `invalid_json`, `invalid_lists`
(`scopes`/`events` are not lists), `manifest_missing`, `manifest_unreadable`, `manifest_is_link`. **Unknown fields** are
ignored and shown as a warning (forward compatibility); in the same way an **unknown capability** or an
unreadable entry of `capabilities` (`unknown_capability:<key>`, an unreadable key as `?`, at most 10 warnings) is left
out regardless of its `setting` — an older core ignores the whole field `capabilities`. A description stored by an older
core (without the newer keys) is read again by the core at the next scan, even if the file has not changed.

**Texts in the language of the user (since 0.21.0).** The interface of Contexico is in Czech or English according to the
user's choice. To a user with English, the core shows the module's `name_en` and `description_en` and, in the settings,
`label_en` of cards and fields, `help_en` of fields and `description_en` of cards, if they are filled in; otherwise, and
in every other language, the basic `name`, `description`, `label` and `help`. This applies everywhere the core names the
module (Modules, the activation dialog, Settings, System status, Reports, Linking, the Inbox, Related documents, the
history and the audit). The new ones are `name_en`, `description_en` and `description_en` of a card; the core has accepted
`label_en` and `help_en` since 0.12.0 but shows them only since 0.21.0. The texts are printed only as plain text, with
the same limits. Fixed options may have `label_en` since 0.34.4 (an older core ignores it); the options that the module
supplies itself (`options_from_module`) are in the language of `locale` in the request. An older core ignores `name_en`
and `description_en` with the warning `unknown_field:…`, so an important notice (for example that the text of documents
leaves for the provider) belongs in the basic `description` too. The copy of the name at the token of the module
(`api_clients.name`) is not translated.

## Catalogue of scopes

| Scope | What it allows | Risk |
|---|---|---|
| `catalog:read` | read document types (including fields) and departments | low |
| `documents:read` | read documents (metadata, status, list of attachments) | high |
| `files:read` | download the attachments of documents | high |
| `search:read` | full-text search in the whole system | high |
| `approvals:read` | read the approval progress of a document (without comments) | medium |
| `inbox:read` | read the list and status of Inbox items (without content) | medium |
| `inbox:text` | read the extracted text of an Inbox item (since 0.27.0 also the text of DOCX, XLSX, PPTX, ODT, ODS and ODP documents; since 0.34.0 only items that the module may get according to its filled-in fields `exclude_departments` / `exclude_types`, otherwise 403 `item_excluded` / `item_unclassified`, see [Module settings in Administration](#module-settings-in-administration-since-0120)) | high |
| `inbox:suggest` | deliver classification suggestions for Inbox items (optionally with the codes of left-out values `dropped`, since 0.13.0, and with a document summary `summary`, since 0.15.0, with numbers of other documents `references`, since 0.18.0, and with mentions of documents without a number `relations`, since 0.19.0) | medium |
| `documents:create` | create draft documents on behalf of an active user | high |
| `documents:update` | edit drafts that the module itself created | high |
| `files:write` | upload attachments to drafts that the module itself created | high |
| `usage:write` | report its own token usage by day and model (counts only; `PUT /usage`) | low |
| `stats:read` | (since 0.20.0) summary counts and durations for the whole system (`GET /stats/documents`, `/stats/decisions`, `/stats/dated-documents`): IDs of documents and users, dates and amounts from the fields that the module requests; without names, texts and attachments | medium |

**A module is not a user:** with a read scope it sees data **in the whole system** (hence the high risk). The roles of
users do not apply to the external API. Through the external API it is **never** possible to submit for approval,
approve, reject, or change workflows, users, settings or the audit.

## Catalogue of events

| Event | When | `data` | Required scope |
|---|---|---|---|
| `document.created` | a document was created | `document_id` | `documents:read` |
| `document.updated` | a document was edited | `document_id` | `documents:read` |
| `document.submitted` | a document was submitted for approval | `document_id`, `round` | `documents:read` |
| `document.approved` | a document was approved | `document_id`, `round` | `documents:read` |
| `document.rejected` | a document was rejected | `document_id`, `round` | `documents:read` |
| `file.attached` | an attachment was added to a document | `document_id`, `file_id` | `documents:read` |
| `file.text_extracted` | the text extraction of an attachment finished | `document_id`, `file_id` | `documents:read` |
| `inbox.item_imported` | an Inbox item was imported | `inbox_item_id` | `inbox:read` |
| `inbox.item_text_ready` | the text of an Inbox item is ready | `inbox_item_id` | `inbox:read` |
| `inbox.item_converted` | an Inbox item was filed as a document | `inbox_item_id`, `document_id` | `inbox:read` |

The form (identifiers only, never names or values; body up to 4 KB):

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

The module fetches the details through the external API (“notification + fetch”). An event that the module itself caused
(for example, it created a document) **is not delivered to it**; it is delivered to the other modules.

**Bulk changes (since core 0.31.0):** in the Documents list, a user can change the department or the value of one field
for up to hundreds of documents in one step (default limit 500, at most 1,000). The core then sends **one
`document.updated` event for every changed document**, just as when a document is saved in the detail (the body holds
only `document_id`); so does undoing a bulk change. A change of 500 documents therefore means 500 events within tens of
seconds to minutes. Changing the business partner, and undoing that change, sends no webhook (just as in the detail).
Neither a new event nor a `batch_id` was added; a module cannot tell from the webhook or from the external API that a
change was a bulk one.

- **Delivery in batches of 50:** one delivery run (a job of the queue of light jobs after an event, and the scheduler
  every minute) sends at most 50 due deliveries (`WebhookDispatcher::BATCH`). With a receiver that answers at once, a
  measurement on the development machine delivered all 500 events while the bulk change was still running (50 in one job
  for each part of the change).
- **Answer at once** (2xx, and do the work only afterwards). A delivery waits for the answer for up to
  `MODULES_WEBHOOK_TIMEOUT_SECONDS` (default 10 s), so a slow receiver holds the delivery job: 50 deliveries of 10 s each
  would take over 8 minutes, but the worker of the queue of light jobs ends the job after 330 s (`--timeout=330`).
  During that time the other light jobs of the core wait, including the parts of the bulk change (measured: changing the
  department of 500 documents took about 6 minutes with a receiver answering after 10 s, instead of 35 s). The delivery
  lock (`Cache::lock` for 600 s from the start of the run) stays held after a job that was ended, so nothing is delivered
  until it expires. For a receiver that takes longer to answer than the time limit, every delivery fails and is repeated
  later.
- **Events can arrive with a delay:** for documents that Linking concerns, a change of a field value queues a
  recomputation of Linking (1–2 s per document for documents with large OCR texts), and the delivery jobs queue behind
  it; light jobs can then wait for tens of seconds. The scheduler delivers every minute, independently of the queue.
- A module that fetches the details through the external API after an event sends hundreds of requests; the usual limit
  `EXT_API_PER_MINUTE` per client applies (429). Be idempotent by the `id` of the event (at-least-once delivery).

## Delivery and signature verification

A `POST` to `webhook_url` with the headers `Content-Type: application/json`, `User-Agent: Contexico-Webhook/<version>`,
`X-Contexico-Event`, `X-Contexico-Delivery` and `X-Contexico-Signature: t=<unix time>,v1=<hex HMAC-SHA256>`.
The signature is the HMAC-SHA256 of the string `<t>.<body>` with the secret of the module. Verify the signature and that
`t` is not older than 5 minutes.

- **At least once, with no guarantee of order** — be idempotent by the `id` of the event.
- Success = a 2xx answer within `MODULES_WEBHOOK_TIMEOUT_SECONDS`; otherwise the delivery is repeated according to
  `MODULES_WEBHOOK_BACKOFF_SECONDS`, and once the attempts are used up its status is *Failed* (the administrator sees it
  in the audit).
- Redirects are not followed and the body of the answer is not processed; an answer with a body over 64 KB aborts the
  transfer and the delivery counts as failed (`response_too_large`, it is tried again).

**Test vector:** secret `whsec_test`, time `1700000000`, body `{"id":"evt_1"}` →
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

## Security

- Send the token only in `Authorization: Bearer ctx_…` and only to `/api/ext/v1`. A user's token is not valid there, and
  a module token is not valid on the internal API.
- **SSRF:** on every delivery, Contexico resolves the webhook address and refuses targets in private networks, loopback,
  link-local, multicast, and also numeric and IPv4-in-IPv6 notations (`blocked_address`); the connection is pinned to
  the verified address. Modules on the same machine or in the local network require deliberately switching on
  `MODULES_ALLOW_PRIVATE_NETWORK=true`.
- The external API has the limit `EXT_API_PER_MINUTE` per client; errors have the form
  `{"error": {"code", "message"}}` (422 `validation_failed` also `fields`; since core 0.29.0 also 410 `file_missing` for
  downloads and 503 `storage_unavailable` on every route when the file storage fails, see the end of the document). The
  summary requests `/stats/*` have their own fixed limit of 60 per minute per token (`throttle:ext-stats`; after the
  token is renewed, the count starts again); above it, 429 with `Retry-After`.

## Example: activating the AI module

1. Copy the directory `modules/ai-suggest` (with `manifest.json`) to `MODULES_PATH` and click “Refresh list” in
   Administration → Modules; the module appears as Inactive. The detail holds a notice that it reads the text of
   documents and sends it to the chosen model, and five permissions (`catalog:read`, `inbox:read`, `inbox:text`,
   `inbox:suggest`, `usage:write`).
2. “Activate” — Contexico shows once the token of the API client, the webhook secret and the whole **configuration
   block** to copy.
3. Paste the block into the `.env` of the module; the address in `webhook_url` must match `bin/ai-suggest serve`. A
   module on the same machine needs `MODULES_ALLOW_PRIVATE_NETWORK=true`. Start `serve` and `worker` (examples of
   services in `modules/ai-suggest/deploy/`).
4. **Settings** at the module: enter the API key (or the address of the local server) in the connector card → Save
   changes → “Connected”; choose the connector and the model (Load), Save settings, Check settings.
5. Put a test file into the watched folder of the Inbox and check “Suggested by module …” in the Inbox.

## Module settings in Administration (since 0.12.0)

A module carries its settings fields itself in the manifest; Contexico renders the **Settings** form from them and
stores the values **encrypted** at the module. Every module has its own settings (there is no common place for all
modules).

- `setting_groups` (optional, at most 10): cards `{key, label, label_en, description, description_en, icon,
  connection}` (`description` and `description_en` up to 300 characters each);
  `icon` is `cloud`, `server`, `key` or `sparkles`; `connection: true` = a **connector card** with the label Connected /
  Not connected / Error and its own Save changes button (it saves only the fields of the card).
- `settings` (optional, at most 30 fields): `{key, label, label_en, type, required, default, min, max, help,
  help_en, options, options_from_module, show_if, group}`; `type` = `text`, `secret`, `url`, `number`, `boolean`,
  `select`; `secret` has no default value and is never returned after it is saved (only `is_set`); `options` = fixed
  options `{value, label, label_en}` (`label` and the optional `label_en` up to 80 characters; `label_en` since
  0.34.4), `options_from_module: true` = the module supplies the options; `show_if: {key, equals}`;
  `group` = the key of a card.
- **Bounds of a number (since 0.33.0):** a `number` field may have an optional whole `min` and `max` (at most
  ±999,999,999,999, `min` ≤ `max`, `default` within the bounds; otherwise `settings_invalid_range`); for other types the
  keys are ignored. Saving refuses a value outside the bounds with the message “Enter a whole number from … to …” at the
  field (the numbers in the format of the administrator's language; if one bound is missing, the message gives
  ±999,999,999,999); an empty field is valid. A value that does not change when saving (for example an older stored
  value outside the bounds) passes, so that it does not block saving the other fields — **the module therefore clamps
  the value to the bounds itself** (as it does with a value from its `.env`); an older core does not know the keys and
  ignores them. A locked field for which a value outside the bounds was sent is reported as `ignored`. The form gets the
  attributes `min` and `max` (only a hint for the browser; the server decides).
- Error codes of the description: `settings_invalid`, `settings_too_many`, `settings_invalid_key`,
  `settings_duplicate_key`, `settings_unknown_type`, `settings_invalid_text`, `settings_invalid_options`,
  `settings_invalid_default`, `settings_invalid_range`, `settings_invalid_show_if`, `settings_invalid_groups`,
  `settings_unknown_group`. A change of the settings fields (including a new or changed `min` and `max`) does not require
  a new approval of the module.
- **Reserved keys `exclude_departments` and `exclude_types` (since 0.34.0):** the core reads them for every module that
  declares them in `settings`, and they must not have any other meaning. The value is a comma-separated list: names of
  departments, or codes of types respectively. The core takes the stored value (otherwise the `default` of the field);
  it is filled in if it has at least one non-empty entry. The core enforces a filled-in exclusion only where it hands
  out the text itself:
  - `GET /inbox/{id}/text` and `PUT /inbox/{id}/suggestion` return 403 `item_excluded` when the classification rules
    file the item under an excluded department or an excluded type, and 403 `item_unclassified` when the rules do not
    file it (if either field is filled in) or do not give it a department (if `exclude_departments` is filled in). What
    counts are the rules at the moment of the request, just as with `rule_suggestion`. For the text, 404 and 409
    `text_not_ready` still come first; for the PUT, the 403 comes after 404 and 409 `item_not_new`, before the check of
    the body, even when the text is not ready, and nothing is stored. For such an item, `GET /inbox/{id}` returns
    `fields` = `[]` and `references` = `0` in `rule_suggestion`; the type and the department stay as the rules determine
    them (for an unclassified item `rule_suggestion` is `null`, for an item without a department `department` is
    `null`). `GET /inbox` and `DELETE /inbox/{id}/suggestion` do not change.
  - The core does not send the `/document-assistant` request (AI in the document detail) at all for a document of an
    excluded department or type ([Module capabilities](#module-capabilities-since-0190), `document_assistant`).

  The exclusion **does not apply** to `documents:read`, `search:read`, `files:read` and `stats:read`: a module with such
  a permission reads documents, snippets, attachments and summaries regardless of it, including a document created from
  an excluded item (`inbox.item_converted`). A whole entry of the list is compared with the name of the department or
  the code of the type after folding case, diacritics and spaces. The list is split at commas, so a department with a
  comma in its name cannot be excluded. The core does not see values from the `.env` of the module; the module must
  apply them itself. A module that does not declare the fields gets the text as before; if the fields are removed from
  the manifest (which does not require a new approval), the enforcement silently ends. The events do not change; they
  carry only ids.
- The module reads the values through `GET /api/ext/v1/settings` (only its own, including secret ones,
  `Cache-Control: no-store`).
- When the administrator asks for it, Contexico sends requests to the module (signed like a webhook, only to the origin
  of `webhook_url`, the same protection of the address, no redirects, 15 s, request and answer ≤ 64 KB; unsaved values
  from the form go only in these requests):
  - `POST <base>/options` `{field, settings, locale}` → `{options: [{value, label}], error?}`;
  - `POST <base>/check` `{group, settings, locale}` → `{status: connected|not_configured|error, checks: [{status:
    ok|warn|error, message}]}` (`group: null` = the whole settings);
  - `locale` (since 0.21.0) = the interface language of the administrator who asks: today `cs` or `en`, later other
    codes too. The module writes `error`, `checks[].message` and the labels of options in this language. **If it does
    not understand the code, or `locale` is missing (an older core), it answers in its default language.** It is only a
    language code, nothing about the user; the other requests (`/linking-words`, `/reports`, `/reports/result`) do not
    carry `locale`; `/filter-assistant` (since 0.23.0) and `/document-assistant` (since 0.25.0) carry it as the language
    of the user who asks;
  - (since 0.19.0, only a module with the capability `linking_words`) `POST <base>/linking-words` — limit **30 s**, see
    [Module capabilities](#module-capabilities-since-0190);
  - (since 0.20.0, only a module with the capability `reports`) `POST <base>/reports` and `POST <base>/reports/result` —
    limit **10 s**, without secret values, see [Module capabilities](#module-capabilities-since-0190) (`reports`);
  - (since 0.23.0, only a module with the capability `filter_assistant`) `POST <base>/filter-assistant` — limit
    **20 s**, see [Module capabilities](#module-capabilities-since-0190) (`filter_assistant`). It is the **first request
    to a module caused by an action of an ordinary user** (the Documents list), not of an administrator.
  - (since 0.25.0, only a module with the capability `document_assistant`) `POST <base>/document-assistant` — limit
    **60 s**, request body up to **256 KB** (262,144 B), answer ≤ 64 KB; it carries the stored settings including secret
    values and, outside loopback and private networks, always goes only over `https://`, see
    [Module capabilities](#module-capabilities-since-0190) (`document_assistant`). This request, too, is caused by an
    action of an ordinary user (the document detail).
  `<base>` = `webhook_url` without the last segment of the path (`http://127.0.0.1:9301/webhook` →
  `http://127.0.0.1:9301`). Messages are plain text without secrets. The core opens no other connection to a module
  (P-22: only `WebhookDispatcher` and `ModuleClient`).

### Protection of keys and locked fields (since 0.13.0)

- **To whom and where:** at every connector card and secret field it says “Contexico stores the key encrypted and
  provides it to module *name* (*version*), running on *host*” — the host comes from the **approved address of the
  module** (the record stored at activation), not from the text of the manifest. A module outside loopback and private
  networks is marked with the warning “The module runs outside your network; the key will be sent to it over the
  internet”.
- **Confirmation:** the administrator confirms the first secret value for a module (and again after a change of the
  module's address — a different `webhook_url` host or port, a new registration) by ticking “I understand that module X
  at Y receives the provider key”; the audit records `module.secret_acknowledged` (module, address, who, when; without
  the value). Until the new address is confirmed, `GET /api/ext/v1/settings` returns the secret fields as `null` and
  `secrets_blocked: true`, and the requests `/options`, `/check` do not carry the stored keys. A module without an
  approved address (inactive) does not get the key.
- **Only HTTPS to a remote module:** a request `/options`, `/check`, `/linking-words` or `/filter-assistant` that
  carries a secret value, and the request `/document-assistant` **always** (it carries the text of a document), goes to
  a module outside loopback and private networks only over `https://`; over `http://` Contexico refuses it
  (`insecure_remote`).
- **A secret field without a link:** neither the label nor the help of a field of the type `secret` may contain a web
  address (`settings_secret_with_url`).
- **Locked fields:** the answer to `/check` may have an optional `overridden: ["key", …]` — the fields whose value is
  set by the environment of the module (`.env`). Administration shows them locked (“Set on the server (.env); changing
  it here has no effect.”) without the value, and `PUT …/settings` leaves them unchanged with a warning (`ignored`). An
  old module does not return the field = nothing is locked; if the module does not answer, the page says that this
  cannot be determined.
- **Audit of changes:** `module.settings_updated` contains the old and the new value for fields that are not secret, and
  only `set` / `changed` / `removed` for secret ones.

### Module capabilities (since 0.19.0)

A module can announce **capabilities** in its manifest — requests of the administrator that it can answer. The catalogue
is closed (extending it means changing the core); the core asks for a capability only when modules are switched on
(`MODULES_ENABLED=true`), and only an **active** module with an approved webhook address that announced it and has its
switch on (the stored value of the field `setting`, otherwise its default value; for a field locked in the `.env` of the
module, the module itself decides — the core does not know its value and offers the module, and a module with the
capability switched off in `.env` answers `disabled`, which the administrator sees as “does not offer the function or
has it switched off”).

| Capability | Request | Where the administrator uses it |
|---|---|---|
| `linking_words` | `POST <base>/linking-words` | Document types → Linking: the button “Propose with AI” |
| `reports` | `POST <base>/reports`, `POST <base>/reports/result` | (since 0.20.0) Administration → Reports (administrators only): a closed catalogue of the core's reports; the module answers only from stored results (10 s) and does not ask the core while answering |
| `filter_assistant` | `POST <base>/filter-assistant` | (since 0.23.0) the Documents list → Filter assistant: **every user of the list**, when a module offers the capability with its switch on (`meta.filter_assistant` in `/api/me`); the core asks only when the user clicks |
| `document_assistant` | `POST <base>/document-assistant` | (since 0.25.0) the document detail → **Summarize with AI** (the author of the document or an administrator) and **Questions about the document** (everyone who sees the document), when a module offers the capability with its switch on (`meta.document_assistant` in `/api/me`, the key `assistant` in the document detail); the core asks only when the user clicks, and sends the text of one document |

**`linking_words` — proposing words and labels for a type.** The core sends only the description of the type and the
settings of the module (as with `/check`, including the rule for secrets and `https`), **never documents**:

```json
{
  "document_type": {"name": "Invoice", "code": "invoice", "fields": [{"key": "invoice_number", "name": "Invoice number", "data_type": "text"}]},
  "search_words": ["invoice"],
  "own_labels": ["Invoice number"],
  "targets": [{"name": "Order", "code": "order", "labels": ["Order number"]}],
  "limits": {"seconds": 30, "bytes": 65536},
  "settings": {"…": "…"}
}
```

`search_words`, `own_labels` and `labels` are the current values from the Linking form (unsaved), `targets` the target
types from the form. The answer is `{"status": "ok", "search_words": [...], "own_labels": [...], "targets": [{"code",
"labels"}]}` or the error `{"status": "error", "error": "disabled|timeout|limit_reached|…", "message": "…"}` (plain
text). The core waits at most `limits.seconds` (30 s) and accepts at most `limits.bytes`; the module should call the
model with a shorter limit and answer with the error `timeout` when it is exceeded. The core verifies the proposals
again (a word of 2–40 characters, a label of 2–80, without current values and duplicates regardless of case and
diacritics, at most as many as fit into 40 words and 20 labels, only codes of the target types from the request) and
shows them to the administrator as a tick list, pre-filled into the form; **nothing is saved** until the administrator
saves the Linking (audited like every change of the type). The administrator sees errors as an understandable message of
the core (cs/en); the core adds the module's text `message` only to errors that the core cannot explain itself
(`module_error`). The core does not send a request over 64 KB (lists in the form that are too long) and answers 422
`request_too_large`.

**`reports` — reports for administrators (since 0.20.0).** The module computes, the core displays: a closed catalogue of
three reports of the core (`overdue_invoices`, `documents_created`, `approvals_by_person`, `App\Reports\ReportCatalog`)
on the page Administration → Reports, which only administrators see. The module returns only numbers, dates, statuses
and ids; the core adds the names of documents, departments, users, types and fields, the captions (cs/en) and the format
of numbers, currencies and dates; **no text of the module is shown**. The module computes the data through
[`/stats/*`](#api-version) (scope `stats:read`) into its own storage; it then answers the core **only from stored
results and never asks the core while answering** (otherwise two administrators would occupy both processes of the web).
Reference implementation: `modules/reports` (`bin/reports serve|worker|run|purge`).

- Requests are signed like a webhook (without `X-Contexico-Event`), limit **10 s**
  (`contexico.modules.reports_timeout_seconds`), request and answer ≤ 64 KB. `settings` = the fields of the module
  settings that are not secret (the stored value, otherwise the default, otherwise `null`); secret fields are never
  sent, so the `https` rule does not apply.
- `POST <base>/reports` `{settings}` → `{"reports": [{"key", "configured"}]}` (exactly these keys in this order, at most
  20 entries; the core skips unknown reports). The core asks **before every page, Refresh and CSV** — the answer must be
  immediate.
- `POST <base>/reports/result` `{report, params, page, page_size: 100, refresh, settings}` → the envelope
  `{state, error, computed_at, as_of, data}` (other keys = `invalid_result`):
  - `state` `ready` (with `data`, `computed_at` RFC 3339, `as_of` YYYY-MM-DD), `computing` (`data` = the last result or
    `null`) or `error` (`error` ∈ `not_configured`, `core_unreachable`, `failed`, `too_many_rows`, `data` = `null`);
    `error` is filled in exactly with `state: error`. `refresh: true` (the Refresh button) = compute again.
  - `params` holds only parameters that the core has verified (R1 `group`; R2 `from`, `to`, `bucket`, `department_id`;
    R3 `from`, `to`, `department_id`); if the period is missing, the module fills in its own default value.
  - `data` follows the schema of the report (`ReportCatalog::schema`; objects with exactly the given keys, `rows` in
    pages of at most 100, `total_rows`): amounts as a string with 4 decimal places (`"1234.5000"`, at most 15 digits
    before the point), a currency only from the codes of the core or `null`, ids as whole numbers ≥ 1. R1 `config`, 10
    tiles `{count, sums[{currency, value}] (≤ 40), without_amount}`, rows `{document_id, department_id, status, date,
    days_overdue, value, approval}`; R2 `params`, `timezone`, `tiles {total}`, rows `{period, document_type_id, count}`;
    R3 `params`, `timezone`, `tiles {decisions, approved, rejected, avg_seconds}`, rows `{user_id, approved, rejected,
    total, avg_seconds, max_seconds}`.
  - Answer **2xx even with `state: error`**; for the core, any answer other than 2xx is “the module is not responding”,
    401 a signature error, HTML or unreadable JSON `invalid_result` (the administrator sees “The module returned a
    result Contexico cannot read”).
- The core puts the CSV together from pages of `result` (at most 100 pages, 10,000 rows, 30 s): only from the state
  `ready` and with the same `computed_at` on all pages (otherwise 409 `not_ready` / `changed`, and the page waits for a
  new result).

**`filter_assistant` — the filter assistant of the Documents list (since 0.23.0).** The core sends the user's question
(1–300 characters), their language, today's date in the time zone of their browser and the catalogue that the user may
see — **never documents, field values or the register of business partners**:

```json
{"question": "overdue invoices from Netkraj this year", "locale": "en", "today": "2026-11-18",
 "catalog": {"document_types": [{"id": 3, "name": "Invoice", "partners": true, "fields": [
     {"key": "due_date", "name": "Due date", "data_type": "date"},
     {"key": "payment", "name": "Payment", "data_type": "select", "options": ["paid", "unpaid"]}]}],
   "departments": [{"id": 1, "name": "Finance Department"}], "statuses": [{"key": "approved", "label": "Approved"}],
   "periods": ["this_month", "last_month", "this_quarter", "this_year"], "currencies": ["CZK", "EUR"]},
 "limits": {"seconds": 20, "bytes": 65536}, "settings": {"…": "…"}}
```

The core shortens the catalogue to the bounds that the module accepts (types ≤ 100, fields ≤ 100 per type, options ≤ 50,
departments ≤ 200); fields that refer to departments and users are not in it. The answer is `{"status": "ok", "filters":
{"document_type_id", "department_id", "status", "partner", "without_partner", "created": {"period", "from", "to"},
"fields": [{"key", "period", "from", "to", "min", "max", "currency", "value", "contains", "equals"}]}, "dropped": N}`
(an unused value is `null`; `min`/`max` as a decimal number with a point in a string) or the error `{"status": "error",
"error": "disabled|invalid_question|limit_reached|not_configured|timeout|provider_error", "message": "…"}`. **The core
does not trust the model:** it looks up the name of a business partner itself in the register according to the user's
permissions, verifies the rest by the same rules as a manual filter of the list and discards invalid parts (they count
towards `dropped`). The user sees only the core's texts by the error code; the core **never passes on or logs** the
module's `message` (a text of the provider may contain part of the question). The core does not send a request over 64
KB (422 `request_too_large`). The core waits at most 20 s; the module should call the model with a shorter limit (the AI
module at most 15 s). The core does not store the question or write it to the log or the audit; the core only has a
limit of requests per minute per user (`FILTER_ASSISTANT_PER_MINUTE`, 10), and the usage is restricted by the limits of
the module.

**`document_assistant` — AI in the document detail (since 0.25.0).** A summary of one filed document
(`task: "summary"`) or the answer to a question about it (`task: "question"`), when the user clicks in the document
detail. The core itself puts the body together (`App\Documents\DocumentAssistantText`) from a document that the user may
see (the binding `{document}` through `DocumentAccess::visibleTo`): a data block and the texts of the **active
attachments with a finished text**, by id. **Never** approval comments, the history, linked documents or any other
documents; the module gets no new permission of the external API and reads no document itself. The core decides in
advance and sends nothing in these cases: the module does not offer the capability or has its switch off, the document
belongs to an excluded department (by name) or type (by code) from the stored module settings `exclude_departments` /
`exclude_types` (whole entries after folding case, diacritics and spaces; reserved keys, since 0.34.0 they also apply to
the text of Inbox items, see [Module settings in Administration](#module-settings-in-administration-since-0120)), a
summary without any attachment text, a user without permission. The request:

```json
{"task": "question", "locale": "en", "question": "What is the notice period?",
 "history": [{"question": "Who are the contracting parties?", "answer": "Netkraj s.r.o. and Útulek Ořech z.s."}],
 "document": {"department": "Legal Department", "type_code": "contract",
   "data": "Name: Dry food supply agreement\nDocument type: Contract\nDepartment: Legal Department\nStatus: Approved\nCreated: 11/3/2026\n…"},
 "files": [{"id": 41, "name": "contract.pdf", "text": "Article 1 …\n[…]\nArticle 7 The notice period is three months …"}],
 "complete": false,
 "limits": {"seconds": 60, "bytes": 65536, "deadline": 1795250460.123},
 "settings": {"…": "…"}}
```

- `task` `summary` | `question`; `locale` the language of the user (`cs`, `en`); `question` 1–500 characters without
  control characters (`""` for a summary); `history` at most 3 previous exchanges `{question ≤ 500, answer ≤ 1 000}`
  from the browser (untrusted, only as data; `[]` for a summary).
- `document.department` the name of the department and `document.type_code` the code of the type (for an exclusion in the
  `.env` of the module, which the core does not see); `document.data` lines “Label: value” in the language of the user —
  name, type, department, status, creation date, the values of the fields of the type version (a value of at most 300
  characters), business partners and, only for a question, the stored Summary; at most half of the limit and 32 KB.
- `files` `[{id, name, text}]` at most 100 attachments by id; `text` is whole, or selected parts joined by `\n[…]\n`.
  The data and the texts together have at most `max_input_chars` from the stored module settings (2,000–100,000
  characters, an invalid value = 12,000). Summary: every attachment gets an equal share, of a longer text the beginning
  and the end. Question: the beginning of every attachment and the passages (~1,000 characters with an overlap) closest
  to the words, numbers and dates of the question and of the previous questions, in the order of the text.
- `complete` is `false` when the core shortened anything (the data, the texts, the cap of the body), the extraction
  shortened the text or an active attachment has no text.
- `limits.seconds` 60 (`contexico.modules.document_assistant_timeout_seconds`) — how long the core waits; `limits.bytes`
  65,536 — the largest answer it accepts; `limits.deadline` an absolute deadline (Unix time in seconds with a decimal
  part, sending + 60 s). A module that the request reaches after the deadline (it waited in the queue) does **not** call
  the model and answers `deadline_passed`; it lets the model run at most until the deadline minus a reserve (the AI
  module 5 s).
- `settings` the stored settings of the module including secret values (as with `/check`). Outside loopback and private
  networks the request therefore **always goes only over `https://`** (otherwise 422 `insecure_remote`, nothing is
  sent).
- **The body cap of this route is 262,144 B** (`ModuleClient::MAX_DOCUMENT_ASSISTANT_BYTES`), other requests stay at
  64 KB. The core measures the encoded body (`JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE |
  JSON_INVALID_UTF8_SUBSTITUTE`) and shortens the texts so that it fits; if it does not fit even without the texts, the
  core answers 422 `request_too_large`. On `/document-assistant`, the module must accept a body of up to 262,144 B (the
  AI module reads the body up to the largest cap and decides on 413 by the route).

The answer is always **2xx** (any other = `module_error`, 401 = wrong signature), at most `limits.bytes`:

```json
{"status": "ok", "summary": "Agreement on the supply of dry food for service dogs. …", "complete": true, "leaves": "local"}
{"status": "ok", "answer": "The notice period is three months.", "found": true,
 "citations": [{"file_id": 41, "quote": "The notice period is three months"}, {"file_id": null, "quote": "Status: Approved"}],
 "complete": false, "leaves": "cloud"}
{"status": "error", "error": "limit_reached", "message": "…"}
```

- `leaves` (required in `ok`): `cloud` (a cloud provider), `remote` (a server outside the network of the module),
  `local` (a model in your network), `fake` (the test provider); the page uses it to say who processed the text. An
  error after the text was handed over to the provider may carry `leaves` too (only for the audit).
- `complete` (required in `ok`): `false` when the module shortened the texts further; the core combines the result with
  its own `complete`.
- Summary: a string; the core removes tags and control characters and shortens it to 600 characters. Question: `answer`
  a string (the core cleans it and shortens it to 2,000 characters), `found` a boolean (`false` = it is not in the
  document), `citations` `[{file_id, quote}]`. Without `status: ok`, without a valid `leaves` or `complete`, without a
  summary, or with an empty answer and `found: true` = `invalid_answer`.
- **The core verifies the citations:** it uses only the first 5; `file_id` must be the id of an attachment whose text
  was sent in this request (an active attachment of this document), or `null` for the data block (not `0`); `quote` (at
  least 3 characters, the core shortens a longer one to 300) must be in its original full text after folding case,
  diacritics and spaces. The user sees a passage cut out of the original text, not the model's string; the core discards
  the other citations.
- Error codes of the module: `disabled` (switched off in the `.env` of the module; the user sees “AI in the document
  detail is not switched on.”), `excluded` (an exclusion from the `.env` of the module; the page hides the panel),
  `invalid_question` (a body outside the bounds), `deadline_passed`, `limit_reached`, `not_configured`, `timeout`,
  `provider_error`. Any other code = `module_error`.
  The user sees only the core's texts by the code (`dms.documents.document_assistant.errors.*`, 422 for errors that the
  user or the administrator can fix, otherwise 502); the core **never passes on or logs** the module's `message` (it may
  quote the document).
- **The module never stores or logs the content:** neither the question, the history, the data, the texts nor the answer
  go to a database, a log or a debug record (in the AI module not even with `AI_DEBUG_LOG_PROMPTS=1`); it may count only
  the numbers of calls and tokens (Usage). The core does not store them either; it records every call of the module in
  the audit as `document.assistant_used` with only the keys `task`, `module`, `outcome` (`ok` or the error code),
  `leaves`, `sent_chars`, `complete` — only administrators see it, it is not in the history of the document.
- The core has a limit of 10 requests per minute per user (`DOCUMENT_ASSISTANT_PER_MINUTE`, summaries and questions
  together; 429 before anything else); the usage is restricted by the limits of the module. The AI module shares them
  with the Inbox (`limit_reached` without calling the model, the Inbox items wait). `bin/ai-suggest serve` handles
  requests one at a time — a long request holds up other requests and webhooks; for more users, nginx + PHP-FPM
  ([`administration.md`](administration.md#ai-in-the-document-detail)).

The AI module (`modules/ai-suggest`) offers the capability with the switch **Word proposals for a document type**
(`linking_words`, on by default — it costs nothing until the administrator clicks): it builds the provider from the
settings in the request, completed by `.env`, and calls the model for at most 25 s (5 s less than the core waits, and
less the time the request spent before the call), within the cost limits and with a record of the usage like the worker,
with a strict schema of the answer. During the request, `bin/ai-suggest serve` does not accept webhooks (the core
repeats the delivery), and a core running in one process (`artisan serve` without `PHP_CLI_SERVER_WORKERS` ≥ 2) handles
no other requests in the meantime. Laravel respects `PHP_CLI_SERVER_WORKERS` only with `--no-reload`
(`PHP_CLI_SERVER_WORKERS=2 php artisan serve --no-reload`); since 0.19.0 the built-in service `web` of Services at
startup (`config/contexico.php`) starts with `--no-reload` and with two processes (`SERVICES_WEB_WORKERS`).

## Token usage (since 0.13.0)

A module with the scope `usage:write` reports its usage through `PUT /api/ext/v1/usage`: `{records: [{date, provider,
model, requests, succeeded, failed, input_tokens, output_tokens}]}` — a day in UTC (at most 2 days back, not in the
future), `provider` and `model` up to 80 characters `^[A-Za-z0-9._:/-]+$`, whole non-negative numbers, at most 100
records, no other fields. The record for (module, day, provider, model) is **replaced** (absolute counts, a repeated
call changes nothing). The core does not measure or verify the counts, keeps them for 400 days (`contexico:usage-prune`
daily) and shows them in Administration → Modules → **Usage** (today / 7 / 30 days and rows by day and model, “Reported
by the module”). The core has no prices, budgets or enforcement of limits — the module watches the limits.

Details: [`administration.md`](administration.md#ai-module).

## Leak of a key or token

The steps for administrators (cancelling the key at the provider, a new key in Settings, renewing the token, checking
the audit) are in the [Administrator manual](administration.md#leak-of-a-key-or-token).

## API version

`/api/ext/v1` changes only in a backward compatible way (new fields and endpoints). An incompatible change =
`/api/ext/v2`. The exception is stricter data protection: in v1 it may add to an existing route a 403 answer with a new
error code (since core 0.34.0 `item_excluded` and `item_unclassified`, see below).

Since core 0.21.0 the external API always answers in the **default language of the instance** (Administration →
Settings, otherwise `APP_LOCALE`): the field messages in 422 answers and `module.name` in `GET /me` (`name_en` only with
English). Neither the language of the user nor the browser cookie affects the answers of the external API; the module
gets the language of the administrator only as the code `locale` in the requests `/options` and `/check`. Machine
messages and error codes stay in English.

Since core 0.15.0 there is an optional `summary` (a summary of the document, plain text up to 600 characters): in the
body of `PUT /inbox/{id}/suggestion` (the core stores it without tags and control characters and pre-fills the Summary
field, which a person confirms), in the document detail `GET /documents/{id}`, in `POST /documents` and `PUT
/documents/{id}` (`documents:create` / `documents:update`; a client that does not send it does not change the summary)
and in the detail of an Inbox item `GET /inbox/{id}` (the summary suggested by the same client). In the results of `GET
/search`, `matched_in[].source` may be `summary`. A module without a summary works without a change. The roles of users
do not apply to the external API.

Since core 0.18.0 (document linking), as additive changes:

- `GET /catalog/document-types` — an optional `linking` at the type = the codes of the active target types from the
  Linking settings (the documents whose numbers a document of this type cites); without the settings an empty list.
- `GET /inbox/{id}` — an optional `references` in `rule_suggestion` = the **count** of numbers of other documents that
  the Linking labels of the suggested type find in the text. The numbers, the names and whether a document with the
  number exists are never returned.
- `PUT /inbox/{id}/suggestion` — an optional `references` = at most 10 entries `{type_code, number, evidence}` (numbers
  of other documents, not the document's own number; `type_code` only from `linking` of the suggested type; `number` at
  most 60 characters). The core verifies every reference itself (the evidence is in the text after collapsing white
  space, the number is in the evidence as a whole word with the same canonical form, number filters: date, amount, IBAN,
  VAT number (DIČ), company ID (IČO) after a label) and discards unverified ones individually — the answer is 200 and
  the other parts of the suggestion apply; 422 only for a wrong form. No new code is introduced for `dropped`. When the
  item is filed, the references from active modules to target types of the chosen type are copied to the index of the
  document's numbers, and the link is found by the same matching as for rules (origin “module”, in the history the actor
  “Module …”). An older core ignores `references`.
- The AI module has the rules of the canonical form and the number filters as a copy
  (`src/Suggestion/ReferenceRules.php`); when `app/Documents/ReferenceNumbers.php` changes, both places must be edited
  (the core test `tests/Unit/ModuleReferenceRulesTest.php` compares both on the same cases).

Since core 0.19.0 (hints of related documents without a number), as additive changes:

- `PUT /inbox/{id}/suggestion` — an optional `relations` = at most 5 entries `{type_code, quote}`: other documents that
  the text mentions **without a number** (“k rámcové smlouvě ze dne 3. 2. 2027”, Czech for “to the framework agreement
  dated …”, or “under the framework agreement dated 10 March 2026”); `type_code` only from `linking` of the suggested
  type, `quote` a literal quotation from the text (at most `EXT_SUGGESTION_EVIDENCE_MAX` characters). The core verifies
  every entry itself: the quotation is in the text of the item (both after collapsing white space, without control and
  bidi characters), the type is a linking target of the suggested type, and the quotation holds at least one date or at
  least one word of the subject (the words of the quotation without dates, type words, the connecting words “ze dne”
  (dated), “dle” and “podle” (according to), “na základě” (on the basis of), “dated”, “under”, “of”, “on”, stop words
  and words shorter than the full-text index knows). An unverified entry is discarded individually; the answer is 200
  and carries `data.relations = {kept, dropped}` (only when the client sent `relations`); 422 only for a wrong form or
  more than 5 entries. No new code is introduced for `dropped`. The quotation is stored cleaned.
- **Only the core looks for candidates**, and it does not return them to the module: the model still gets only the text
  of the new item and the catalogue of types. When the item is filed, the verified entries from active modules for
  target types of the chosen type are copied to the document; in the detail, the user sees them as the block “Possibly
  related (AI hint)” with the quotation and candidates from the documents that they may open (by the business partner and
  the date, or without a business partner by the date and all words of the subject — never by the date alone; a document
  whose identifiers have not been computed yet only by the date and all words of the subject). Only a person creates the
  link (“Link” = a manual link with the reason “from an AI hint” and the quotation); “Not this one” is permanent. When
  the module is deactivated, its hints at documents are deleted and accepted links stay.
- An older core ignores `relations`. The AI module sends them only with the switch **Hints of related documents** on
  (`relation_hints`, off by default) and only when the catalogue contains linking targets; it never calls the model
  additionally because of them (an item for which the rules supply everything — `rules_complete` — gets no hints of
  related documents).

Since core 0.20.0 (reports), as additive changes, the scope **`stats:read`** and three summary requests over the live
tables (never over the audit). They return only ids, counts, dates, amounts and statuses — no names, texts, emails or
attachments; the roles of users do not apply (the whole system). Every database statement has a time cap of 5 s
(otherwise 503 `stats_timeout`; `dated-documents` sends up to five of them), and the requests have a limit of 60 per
minute per token. Details and examples in [`api/ext-v1.yaml`](api/ext-v1.yaml).

- `GET /stats/documents?from&to&tz&bucket[&department_id]` — documents created, by period (`day` at most 92,
  `week` from Monday 106, `month` 36 periods) and type: `[{period, document_type_id, count}]`; only non-zero
  combinations, more than 1,000 rows = 422 `too_many_rows` (nothing is cut off). The core computes the boundaries of the
  periods in the time zone `tz` (IANA; otherwise 422 `invalid_timezone`).
- `GET /stats/decisions?from&to&tz[&department_id]` — decisions of approvers (at most 366 days) by person and outcome:
  `[{user_id, outcome, count, timed, avg_seconds, max_seconds}]`; durations `TIMESTAMPDIFF` from the activation of the
  step, only steps with an activation time; the department = the department of the approval round.
- `GET /stats/dated-documents?type_id&date_field&(date_before | date_from&date_to)[&status][&value_field][&limit][&cursor]`
  — documents of a type by the date in a field (`limit` at most 1,000, a cursor, sorted by id): `{document_id, status,
  department_id, date, value, approval}`; the value only from type versions where the field has the given type (P-11), an
  amount as `{value: "1234.5000", currency}`, a number with `currency: null`; on the first page `meta.without_date` by
  status (regardless of the period).

Since core 0.29.0 (archive check), only the error answers for files change; no new route or scope was added, and the
external API does not return the findings of the archive check:

- `GET /documents/{id}/files/{fileId}/download` — when the file of an attachment is missing from the storage, it answers
  **410** `{"error": {"code": "file_missing", "message": "The stored file is missing."}}` (previously 503). Trying again
  does not help until the administrator restores the file from a backup; the module should treat 410 as a final error.
- A failure of the file storage (an unavailable disk, an unreadable directory) returns **503**
  `{"error": {"code": "storage_unavailable", "message": "File storage is unavailable."}}` on **every** route, including
  the upload of a file `POST /documents/{id}/files`; previously `{"message": "File storage is unavailable."}` without
  the envelope. The failure is temporary, and trying again later makes sense.

Since core 0.30.0 (import from email), as additive changes:

- `GET /inbox` and `GET /inbox/{id}` — an optional `source` = `{kind}`, `kind` is `folder` (the watched folder or an
  uploaded file) or `mail` (an attachment of a message from a mailbox). The module gets **only the kind of the source**:
  neither the external API nor a webhook ever returns the sender, the subject, the date of the message or the mailbox
  (personal data of third parties). The webhook `inbox.item_imported` does not change. `rule_suggestion` is computed by
  the same rules as in the web interface, so for an item from email also with conditions on the sender, the subject and
  the mailbox. A client that does not know `source` ignores it.

Since core 0.31.0 (bulk changes), neither the external API nor the form of the webhooks changes: there is no new route,
scope or event, and a bulk change cannot be started through the external API. Only the number of events changes: a bulk
change of the department or of a field value sends one `document.updated` for every changed document, up to hundreds at
once ([Catalogue of events](#catalogue-of-events)). Connecting a Microsoft 365 mailbox was removed from the import from
email; the external API returns nothing about mailboxes, so this changes nothing for modules.

Since core 0.34.0 (exclusions in the Inbox), the answers of two existing routes and the detail of a refused item change;
no new route, scope or event was added. It is the exception for stricter data protection (above) and concerns only a
module that declares the reserved fields `exclude_departments` or `exclude_types` and whose administrator has filled
them in ([Module settings in Administration](#module-settings-in-administration-since-0120)):

- For an item that the module may not get because of the exclusion, `GET /inbox/{id}/text` and
  `PUT /inbox/{id}/suggestion` return **403** in the standard envelope with the code `item_excluded` (“The item belongs
  to a department or type this module excludes.”) or `item_unclassified` (“The rules do not place the item; with
  exclusions set, its text is not given out.”). The answer does not carry the text or the name of the department or
  type. Trying again does not help until the classification rules or the module settings change; the module should skip
  the item, not report an error (the AI module: `excluded_by_core`, `unclassified_by_core`). Any other 403
  (`scope_missing`) remains an error.
- `GET /inbox/{id}` — for such an item `rule_suggestion.fields` = `[]` and `rule_suggestion.references` = `0` (both are
  computed from the text). The type and the department stay as the rules determine them (for an unclassified item
  `rule_suggestion` is `null`, for an item without a department `department` is `null`); the form of the answer does not
  change.
- A module that does not know the new codes gets the 403 as any other error; it still does not get the text. Nothing
  changes for a module without these fields (Reports, the example modules). The exclusion does not apply to reading
  documents, search, attachments and statistics.
