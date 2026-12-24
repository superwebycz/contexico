# Contexico

English · [Česky](README.cs.md)

A lightweight open source **document management system (DMS)** for small and medium-sized organisations: documents with
metadata and attachments, approvals, full-text search including OCR, import from a folder and from email with
classification suggestions, and an audit trail.
It runs on your own server (PHP 8.3, Laravel, MariaDB) and **needs no cloud service**.

> **Project status:** pre-1.0 — functional, but the interface and behaviour may still change. Changes are described
> in [`CHANGELOG.md`](CHANGELOG.md).

## Privacy

**Contexico sends nothing out unless you switch on a module and a webhook yourself, or add a mailbox.** The interface loads nothing from third-party servers (no CDN, fonts or analytics — verified by tests) and the core sends no telemetry; the only outgoing requests are signed webhooks and requests to modules that the administrator activates, and connections to the mail servers of mailboxes that the administrator adds (for a Microsoft 365 mailbox, sign-in and token refresh at `login.microsoftonline.com` and mail from `outlook.office365.com`). The AI module receives neither a question for the filter assistant nor the text of a document for AI in the document detail until the administrator switches these features on in the module settings.

## Main features

- **Documents** based on document types with custom fields (text, number, date, amount with currency, select from list,
  department, user) and versioned definitions; attachments: PDF, Word, Excel and PowerPoint documents (DOCX, XLSX,
  PPTX), LibreOffice documents (ODT, ODS, ODP), images and text. Password-protected Office files and old Office formats
  (.doc, .xls, .ppt) are not accepted — save them without a password as .docx, .xlsx or .pptx, or as PDF.
  A password-protected LibreOffice file (ODT, ODS, ODP) is uploaded, but its text is not read. Attachments can simply
  be dragged from the desktop or from your email into the marked area on the document page and in the new document
  form, or pasted with Ctrl+V; they are first loaded into a list, where you can remove each one with its cross, and they
  upload one by one with a progress bar only after “Upload” or “Save”.
- **Approval** following the department's multi-level approval workflow, the four-eyes rule, a “For approval” list.
- **Search** in names, metadata, **summaries** and the text of attachments (extraction from PDF, OCR of scans in Czech
  and English, and since version 0.27 also the text of Office and LibreOffice documents — DOCX, XLSX, PPTX, ODT, ODS,
  ODP — read directly on the server without conversion) with the field in the header, right in the Documents list —
  also within a group or type opened from the menu and with all the list filters; results by best match or newest
  first, each with “Found in” and a snippet. The same text is also read by the classification rules in the Inbox, the
  reading of company IDs and VAT numbers, Document linking and the AI module. Large batches of scans do not hold up
  other work (Inbox scan, suggestions, linking): attachments are processed separately, and the administrator chooses
  in Settings how many attachments are processed at the same time
  ([`docs/administration.md`](docs/administration.md#queue-and-scheduler)).
- **Document summary** — an optional “what the document is about” field; the AI module suggests it, a person confirms
  or writes it.
- **Document linking** — invoices, orders and contracts link themselves by the numbers they refer to (without AI;
  ambiguous cases are not guessed); you see the relations on the document page and in a list column, and you can also
  find them with a sentence in search (“contract for invoice FV-2026-0042”). Search also understands the document type
  (“find contracts about office chairs” shows only contracts), and for linked documents Contexico compares the
  business partner (company ID, VAT number; once Our company is filled in) and the currency by a fixed rule — it marks
  an automatic link with a different business partner for review.
- **Document list filters** — the **More filters** button: date created (this month, last month, this quarter, this
  year or a custom range), business partner, including “No business partner”, and the values of the type's fields
  (due date, amount in a currency, supplier contains words or is exactly, a choice option). Filters appear as chips
  above the list and in the URL, so they can be bookmarked; the Back button on the document page returns to them.
- **My filters** — save the Documents list as you have set it up (filters, search text with Search literally and
  Search only, sorting of search results) under a name of your own with the **Save this filter** button, and open it
  with one click from the menu under Documents, in the **My filters** block, even on another computer. A filter is
  personal: only the person who saved it sees it, and it shows only the documents they may see right now. Periods such
  as “This month” are recalculated each time the filter is opened; “Related to …” and the link to a document from
  search are not saved. An open filter shows “unsaved changes” and offers **Save changes**, **Save as new**,
  **Rename** and **Delete**; you change the order in the menu in the **Manage filters** dialog. When part of a filter
  stops being valid (a deleted group, a type your role no longer has, a field the new version of the type does not
  have), it appears as a struck-out chip with an explanation, and the list runs once you remove it. At most 30 filters
  per user ([`docs/administration.md`](docs/administration.md#my-filters)).
- **Bulk changes** — in the Documents list you tick documents (even across several pages), or take all documents
  matching the filter, and change their department, the value of one field or the business partner in one step. The
  same rules apply as on the document page: only documents you may edit are changed. A preview before you confirm
  shows how many documents will change and which are skipped and why; a large change runs in parts in the background
  and can be stopped. The document history shows the change with the label “Bulk change”, and the whole change can be
  undone once — only documents that nobody has changed otherwise since then are reverted.
  At most 500 documents at once; the administrator sets the limit
  ([`docs/administration.md`](docs/administration.md#bulk-changes)).
- **Business partners** — Contexico keeps track of suppliers and customers by itself, based on the company ID (IČO),
  the VAT number (DIČ) and the EU VAT number on documents (also on foreign identifiers: EIN, ABN or Company Number),
  and for each one shows its documents that you may see; a name suggested from a document is confirmed by a person,
  and a document without a company ID gets its business partner by manual selection.
- **Inbox:** import of files from a watched folder and from email, **classification rules** and **field rules**
  (without AI) — a person always confirms the suggestion; a filed document can be **submitted for approval** right
  away with one button. Every suggested value shows where it comes from: the badge “suggested by a rule” (a field rule,
  takes precedence) or “suggested by a module” (e.g. the AI module), and its tooltip shows the snippet of text in which
  the value was found ([`docs/administration.md`](docs/administration.md#inbox-items)).
- **Email import** — the administrator adds a mailbox in Administration (password or app password, e.g. Gmail,
  Seznam or your own server), and attachments of new messages appear in the Inbox on their own, with the sender and
  the subject. Classification rules can use them to suggest a type (“Sender contains @acme.example”). The administrator
  connects a **Microsoft 365** mailbox (shared ones too) without PowerShell: they register an application in Microsoft
  Entra once, fill in the Application (client) ID and the Directory (tenant) ID in the form, click **Save and connect**
  and sign in at Microsoft; the browser returns to Contexico on its own and the mailbox is switched on after
  a successful connection test. When the sign-in stops being valid, the mailbox shows “Reconnect needed”
  ([`docs/administration.md`](docs/administration.md#microsoft-365-and-exchange-online)).
  Nothing is deleted in the mailbox: once picked up, a message is moved to a folder or marked as read. Contexico sends
  nothing and stores the password and the sign-in encrypted. When an enabled mailbox is not fetching mail, the
  administrator sees it on the Dashboard ([`docs/administration.md`](docs/administration.md#import-from-email)).
- **Users and roles** — the role determines which document types a person sees and creates, and which **groups in the
  menu** (Invoices, Contracts…) they see under Documents; password change and password rules, an **audit** of all
  changes with document history.
- **Modules** as separate services via the external API and signed webhooks ([`docs/modules.md`](docs/modules.md)).
- **Reports for administrators** — unapproved overdue invoices, documents created and who approved how many, with tiles,
  a table and CSV export for Excel; they are computed by an optional reports module ([`docs/administration.md`](docs/administration.md#reports)).
- **A clear Material Design interface:** three themes (Teal, Light, Dark) chosen by the administrator, icons,
  coloured labels for types and statuses, the document list as a table or cards with a **thumbnail of the first page**,
  and a Dashboard with real counts and recent activity.
- **Czech and English:** each user chooses the interface language in the top bar or on the sign-in page; anyone who
  has not chosen one sees the default language that the administrator sets in Administration → Settings.
- **Administration → System status** and the `contexico:doctor` command for diagnosing the installation.
- **Archive check** — every night it verifies that the attachment files in the storage are present and intact, and the
  administrator sees the result in System status ([`docs/administration.md`](docs/administration.md#archive-check)).
  When an attachment file is missing, both download and preview show “The attachment file is missing from the storage.
  Please contact your administrator.”

### AI module — optional

An optional module suggests the type, department, field values, summary and the numbers of related documents for incoming documents using a language model, either local (the data stays in your network) or cloud-based (only when explicitly allowed). When the administrator switches it on, it also offers a **filter assistant**: you describe what you are looking for (“invoices from Netkraj overdue this year”), and the model suggests list filters, which you check before applying them; the model receives only the question and the list of types, fields, departments and statuses, never the content of documents. Once switched on by the administrator (off by default), it also offers **AI in the document detail**: on the page of an open document, it suggests a summary, which the author or an administrator saves or discards, and it answers questions about the document (“What is the notice period?”) with citations of places in the attachments, which Contexico verifies and opens in the preview with a click; it always works with this one document only, and the conversation disappears when the page is reloaded. Without the module, Contexico works unchanged. Details: [`docs/administration.md`](docs/administration.md#ai-module).

## What Contexico is not

It is not an accounting system, a records management system or a tool for collaborating on documents. It has no
notifications, delegation, deletion or retention of documents, per-department permissions, MFA or LDAP. Users are
created in Administration.

## Quick start

**Docker** ([details](docs/administration.md#installation-in-docker)); Contexico then runs at `http://localhost:8080`:

```bash
git clone https://github.com/superwebycz/contexico contexico && cd contexico
docker compose up -d
docker compose exec app php artisan contexico:install
```

**Debian or Ubuntu** with the installation script ([details](docs/administration.md#installation-script-for-debian-and-ubuntu)):

```bash
sudo apt install git
sudo git clone https://github.com/superwebycz/contexico /var/www/contexico
sudo bash /var/www/contexico/scripts/install.sh --url=http://dms.example.org
```

**Manually** on a machine with PHP 8.3, Composer and MariaDB (details in [`docs/administration.md`](docs/administration.md#installation)):

```bash
git clone https://github.com/superwebycz/contexico contexico && cd contexico
composer install --no-dev
cp .env.example .env              # set APP_URL and the database connection
php artisan contexico:install     # app key, migrations, first administrator
php artisan serve                 # for a trial; queue and scheduler: see docs/administration.md
```

A new installation is in English. For Czech, choose it before installing: `--locale=cs` for the script,
`APP_LOCALE=cs` in `contexico.env` before the first `docker compose up -d`, or in `.env` for a manual installation.

Demo data on a fresh installation: `php artisan contexico:demo-seed` (in the default language of the instance;
`--locale=en` or `--locale=cs` chooses another; demo files in [`examples/demo-files`](examples/demo-files/README.md)).

## Documentation

| Document | Contents |
|---|---|
| [`docs/administration.md`](docs/administration.md) | **administrator manual:** installation, server operation, backups and restore, updates, email import, bulk changes, working in Administration (users, roles and groups in the menu, workflows, types, rules, Inbox, audit), modules, AI module, troubleshooting |
| [`docs/modules.md`](docs/modules.md) | for module authors: the module manifest, external API v1, webhooks and their security |
| [`docs/releasing.md`](docs/releasing.md) | how to release a version |
| [`docs/licenses.md`](docs/licenses.md) | licences of dependencies (background material) |
| [`CONTRIBUTING.md`](CONTRIBUTING.md) | development environment, checks, conventions, API overview |
| [`SECURITY.md`](SECURITY.md) | reporting security vulnerabilities |

The documentation is available in English and in Czech.

## Licence

Copyright (C) 2026 Miroslav Novotný

Contexico is free software licensed under the **GNU Affero General Public License, version 3 or later**
(`AGPL-3.0-or-later`); the full text is in [`LICENSE`](LICENSE). Anyone who distributes a modified version of
Contexico, or makes it available to others as a service over a network, must also offer them the source code of their
modifications under the same licence. Modules that communicate with the core only through the external API and
webhooks ([`docs/modules.md`](docs/modules.md)) are separate programs. The licences of the libraries used are in
[`THIRD-PARTY-LICENSES.md`](THIRD-PARTY-LICENSES.md).
