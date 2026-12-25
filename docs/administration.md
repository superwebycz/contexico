# Administrator manual

English · [Česky](administrace.md)

The single manual for anyone who installs, runs and configures Contexico. Users only need [`README.md`](../README.md);
the development environment is described in [`CONTRIBUTING.md`](../CONTRIBUTING.md), the technical reference for module
authors is [`modules.md`](modules.md) and releasing a new version is covered by [`releasing.md`](releasing.md).

**Contents**

- [Installation](#installation) — in Docker, with the installation script for Debian and Ubuntu, manually (requirements,
  steps), first sign-in, demo data
- [Running the server](#running-the-server) — production settings, nginx and PHP-FPM, queue and scheduler (light jobs
  and attachments, attachments processed at the same time), OCR and the text of Office documents, import
- [Backups and restore](#backups-and-restore) — what to back up (including thumbnails), verification, restore and the
  archive check after it
- [Archive check](#archive-check) — what the check verifies, severity and the Archive row, the nightly check and its
  settings, the section in System status, stuck texts and missing files in Indexing, the `contexico:archive-check`
  command, quarantine of orphan files, what to do when there is an error
- [Import from email](#import-from-email) — what is taken over and what is not, switching on and Test connection, what
  happens to a message, limits, mailbox state and errors, the card on the Dashboard, privacy, a dedicated mailbox against
  spam; Gmail, Seznam, your own server; **Microsoft 365** by signing in at Microsoft without PowerShell (registering the
  application in Microsoft Entra, Save and connect, shared mailbox, Reconnect, sign-in errors, the address of Contexico
  and https, revoking access)
- [Updating](#updating) — the procedure, updating to 0.19 (company IDs and VAT numbers of existing documents), updating
  to 0.21 (language), updating to 0.22 (business partners of existing documents), updating to 0.23 (filter assistant,
  daily limits of the AI module), updating to 0.25 (AI in the document detail), updating to 0.26 (My filters, a new
  table), updating to 0.27 (text of Office documents, `php8.3-zip`, filling in old attachments), updating to 0.28 (two
  queues, restarting the services supervisor, systemd and supervisor units), updating to 0.29 (archive check, nightly
  check), updating to 0.30 (import from email, scheduler, `APP_KEY` also protects mailbox passwords), updating to 0.31
  (bulk changes, removed Microsoft 365 mailboxes, `queue:restart`), updating to 0.32 (uploading attachments by dragging),
  updating to 0.32.3 (the night of the spring clock change, times as DATETIME), updating to 0.33 (Microsoft 365
  mailboxes, the card on the Dashboard, `APP_URL` and https, restarting the worker of the AI module), updating to 0.34
  (excluding the AI module in the Inbox as well, restarting the worker of the AI module), updating to 0.34.1 (fixes of
  the Symfony, Guzzle and phpdotenv libraries), updating to 0.34.4 (demo data in the language of the instance, English
  options of the AI module, the `league/commonmark` fix), updating to 0.34.5 (new installations in English), updating
  to 0.34.6 (ready-made Docker images, first setup in the browser), a failed migration, version policy
- [Working in Administration](#working-in-administration) — users, **roles and groups in the menu**, departments and
  workflow, document types, rules (precedence over the AI module, a wrong value from a field rule), Inbox (where
  a suggested value comes from), settings (Our company, remembered names of business partners), appearance, **language**,
  audit, system status and indexing
- [Uploading attachments](#uploading-attachments) — the area for dragging files, Ctrl+V, the list before uploading,
  checks before uploading, uploading one by one with progress, the new document form, limits and waiting for a limit, PDF
  preview, limits of PHP and the web server
- [Search](#search) — the search field in the header searches the Documents list, what is searched, word forms, the
  document type in a query, found through a relation, dates, rebuilding the date index, known limitations
- [Filters of the Documents list](#filters-of-the-documents-list) — More filters: created, business partner, fields of the
  type by data type, versions of the type, time zone, the URL as a bookmark, the time cap and the limit; **My filters**
  (personal saved filters, what is saved, struck-out chips, the limit of 30)
- [Bulk changes](#bulk-changes) — selecting across pages and “Select all N documents by the filter”, the limit, actions
  (department, field value, business partner), the preview and reasons for skipping, small changes at once and large ones
  in parts in the queue, stopping, undoing and its limits, audit and the label in the history, module webhooks
- [Linking documents](#linking-documents) — invoices, orders and contracts by their numbers, settings on the type, the
  business partner and the match check, remembering the name of a business partner, the reason for a manual link, AI
  suggestions, recomputing
- [Business partners](#business-partners) — keeping track of companies by the company ID (IČO), VAT number (DIČ) and EU
  VAT number on documents, the switch on the type, the labels that are read, the name and its suggestion, merging, manual
  selection in the document detail, the column and filter in the list, visibility
- [Modules](#modules) — switching on, activation, settings and connectors, texts in English, usage, a leaked key
- [AI module](#ai-module) — what it does, the filter assistant, AI in the document detail (summary and questions about
  the open document), precedence of rules field by field, where the data goes, protection against model errors (amounts
  with a note about VAT), switching on, configuration and operation
- [Reports](#reports) — overdue invoices, documents created, who approved how many; switching the module on, services, CSV
- [Troubleshooting](#troubleshooting)

## Installation

Instructions for an administrator who is setting Contexico up for the first time. Contexico can be installed in three
ways:

- [in Docker](#installation-in-docker),
- [with the installation script](#installation-script-for-debian-and-ubuntu) on Debian or Ubuntu,
- [manually](#installation-steps) on any server that meets the [requirements](#requirements).

### Installation in Docker

You need Docker with Compose 2.24 or newer. On Ubuntu 24.04 and Linux Mint 22:

```bash
sudo apt install git docker.io docker-compose-v2 docker-buildx
```

On Debian 13:

```bash
sudo apt install git docker.io docker-cli docker-compose docker-buildx
```

With Docker from docker.com, the package with Compose is called `docker-compose-plugin`. Then:

```bash
git clone https://github.com/superwebycz/contexico
cd contexico
sudo docker compose up -d
```

The first start downloads the ready-made images and creates the configuration with random passwords. When the command
finishes, open `http://localhost:8080`, or `http://<server address>:8080` from another computer. The first page lets you
choose the language and create the administrator; then you are signed in.

**Finish the first setup right away.** Until the administrator exists, anyone who can open the address can create it.
Afterwards the page is closed for good.

- **Without a browser:** `sudo docker compose exec app php artisan contexico:install` asks for the administrator in the
  terminal instead.
- **`sudo`** is not needed for a user in the group `docker`. The commands below are written without it.
- **Port:** when 8080 is taken, choose another one in the `.env` file next to `docker-compose.yml` and run
  `docker compose up -d` again:

  ```dotenv
  CONTEXICO_PORT=8090
  ```

- **Address:** Contexico works at every address of the server. Set `CONTEXICO_URL=https://dms.example.org` in the same
  file when it has a permanent address: Contexico uses it for modules and for signing in to
  [Microsoft 365 mailboxes](#the-address-of-contexico-and-https).
- **Other settings** from `.env.example` (inbox directory, modules, limits) belong in the file `contexico.env` next to
  `docker-compose.yml`. `docker compose up -d` applies them.
- **Language:** chosen in the first setup; it becomes the [default language](#language) of the instance. Commands in the
  terminal are in English; for Czech, put the line `APP_LOCALE=cs` into `contexico.env`.
- **Services:** `web` (nginx), `app` (PHP-FPM), `queue` (the worker for light jobs), `extraction` (the attachment
  worker), `scheduler` (the scheduler) and `db` (MariaDB 10.11). The one-off services `setup` and `migrate` run at every
  `up` before the others. Do not switch on [Services at startup](#services-at-startup) in Docker. In the Job queue row,
  set Attachments processed at the same time to **1**, so that Settings and System status match the number of workers.
  For more attachment workers (at most 4): `docker compose up -d --scale extraction=2` and the same number in Settings.
  Never scale the `queue` service.
- **Volumes:** `contexico_config` (`.env` with `APP_KEY` and the database passwords), `contexico_storage` (attachments,
  thumbnails, logs), `contexico_database` and `contexico_inbox` (the inbox directory; switch on `INBOX_ENABLED=true` in
  `contexico.env`, the path `INBOX_PATH=/inbox` is already set). Back up all of the first three: without `APP_KEY`,
  neither the mailbox passwords nor the module keys can be read ([Backups and restore](#backups-and-restore)).

  ```bash
  docker compose exec -T db sh -c 'MYSQL_PWD=$(cat /config/db_root_password) mariadb-dump -uroot --single-transaction contexico' > contexico.sql
  docker compose exec -T app tar -czf - -C /var/www/contexico storage /config > contexico-files.tar.gz
  ```

- **Demo data** (only on a clean installation, after the first setup): `docker compose exec app php artisan contexico:demo-seed`.
- **Check:** `docker compose exec app php artisan contexico:doctor`.
- **Updating:** after a backup, run `git pull` and `docker compose up -d`. Docker downloads the images of the new version
  and the `migrate` service runs the migrations.
- **Images:** `ghcr.io/superwebycz/contexico` and `ghcr.io/superwebycz/contexico-web` for amd64 and arm64, one version per
  release. To build them from your own copy of the code instead, use `docker compose up -d --build`, also after every
  `git pull`. When the images cannot be downloaded, `docker compose up -d` builds them too, which takes longer.
- **HTTPS:** a reverse proxy in front of the port `CONTEXICO_PORT`. Put the `https://…` address into `CONTEXICO_URL`, and
  into `contexico.env` put `SESSION_SECURE_COOKIE=true` and `TRUSTED_PROXIES` with the address from which the proxy
  reaches the `web` container. For a proxy on the same machine this is the gateway of the Docker network, for example
  `172.16.0.0/12`.

### Installation script for Debian and Ubuntu

On a server with Ubuntu 24.04 or Debian 13 (PHP 8.3 or newer from the system packages):

```bash
sudo apt install git
sudo git clone https://github.com/superwebycz/contexico /var/www/contexico
sudo bash /var/www/contexico/scripts/install.sh --url=http://dms.example.org
```

The script:

1. installs PHP, MariaDB, nginx, Composer, poppler-utils, tesseract (`ces`, `eng`) and ImageMagick;
2. creates the database and its user with a random password, and sets `innodb_ft_min_token_size=3`;
3. creates `.env` for production (`APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` from `--url`);
4. installs the Composer dependencies without development packages;
5. runs `contexico:install`, which creates `APP_KEY`, runs the migrations and asks for the first administrator;
6. starts the queue and the scheduler as the systemd services `contexico-queue`, `contexico-extraction@1` and
   `contexico-scheduler` ([Queue and scheduler](#queue-and-scheduler));
7. creates the site in nginx (`/etc/nginx/sites-available/contexico`);
8. prints `contexico:doctor`.

- **Running it again is safe.** The script only adds what is missing. It does not overwrite an existing `.env`, systemd
  units or nginx configuration, and it deletes nothing. If installing the packages would remove any package, the script
  stops before it changes anything.
- **Address:** `--url` is the address at which users open Contexico. The default is `http://<server IP>`. The host from
  the address is the `server_name` in nginx. With an `https://` address the script also sets
  `SESSION_SECURE_COOKIE=true`.
- **HTTPS:** `sudo apt install certbot python3-certbot-nginx`, then `sudo certbot --nginx -d dms.example.org`. If you
  installed with an `http://` address, set `APP_URL=https://dms.example.org` and `SESSION_SECURE_COOKIE=true` in `.env`
  and run `sudo -u www-data php artisan config:cache` and `sudo -u www-data php artisan queue:restart`.
- **Commands on the server:** the code belongs to root and the data to the user `www-data`. Run the `php artisan …`
  commands from this manual in `/var/www/contexico` as `sudo -u www-data php artisan …`, and `git` and `composer` from
  the [update procedure](#update-procedure) with `sudo`.
- **Other options:** `--locale=cs` (Czech; without it the installation is in English), `--db-name`, `--db-user`,
  `--db-password-file` (the password of an existing database user). Without questions about the administrator:
  `--admin-name`, `--admin-email`, `--admin-password-file`. Overview: `bash scripts/install.sh --help`.
- **Attachment workers:** the script starts one. In Settings → [Services at startup](#services-at-startup), set
  Attachments processed at the same time to **1**; add more workers as described in
  [Queue and scheduler](#queue-and-scheduler).
- Debian 12 has PHP 8.2. The script stops on it with advice. Use Docker, or PHP 8.3 from another source.

### Requirements

| What | Version / package | Note |
|---|---|---|
| PHP | 8.3 or newer | extensions `ctype`, `curl`, `dom`, `fileinfo`, `mbstring`, `openssl`, `pdo_mysql`, `tokenizer`, `xml` |
| PHP extensions for Office text | `zip` (php-zip), `xmlreader` (php-xml) | the text of Office and LibreOffice documents (DOCX, XLSX, PPTX, ODT, ODS, ODP) and recognising files that can only be recognised by looking into the package; both the command-line PHP (queue) and the PHP of the web server need them. Without them documents work, Office text is not read and System status shows a warning |
| Composer | 2 | |
| MariaDB | 10.11 | `utf8mb4_unicode_ci`, InnoDB with FULLTEXT, `innodb_ft_min_token_size=3` |
| poppler-utils | `pdftotext`, `pdftoppm` | text extraction from PDF (without them documents work, but the text is not searched) |
| tesseract-ocr | with the languages `ces` and `eng` | OCR of scans and images |
| imagemagick | `convert` | thumbnails of images (without it a file type icon is shown) |

On Ubuntu 24.04 or Debian 13:

```bash
sudo apt install git composer unzip nginx mariadb-server \
    php-cli php-fpm php-mysql php-mbstring php-xml php-curl php-zip \
    poppler-utils tesseract-ocr tesseract-ocr-ces tesseract-ocr-eng imagemagick
```

The `php-…` packages install the PHP version of the system: 8.3 on Ubuntu 24.04, 8.4 on Debian 13. Where this manual
names a package, a service or a path with `php8.3`, use `php8.4` on Debian 13.

### Installation steps

1. **Code** (into the directory that the web server will serve, e.g. `/var/www/contexico`):

   ```bash
   sudo install -d -o "$USER" /var/www/contexico
   git clone https://github.com/superwebycz/contexico /var/www/contexico
   cd /var/www/contexico
   composer install --no-dev --optimize-autoloader
   ```

2. **Database** (as the MariaDB administrator, `sudo mariadb`):

   ```sql
   CREATE DATABASE contexico CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'contexico'@'localhost' IDENTIFIED BY 'strong-password';
   GRANT ALL PRIVILEGES ON contexico.* TO 'contexico'@'localhost';
   ```

3. **Configuration:** `cp .env.example .env` and in `.env` set at least `APP_URL` (the address at which users open
   Contexico), `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`; for production also `APP_ENV=production` and
   `APP_DEBUG=false`. Leave `APP_KEY` empty — the installation creates it. `APP_LOCALE` (`en` or `cs`, default `en`) is
   the language of the installation: it determines the stored names of the system roles (so set it before installing) and
   the default language until the administrator changes it in Administration (see [Language](#language)).

4. **Installation:**

   ```bash
   php artisan contexico:install
   ```

   The command checks the environment, creates `APP_KEY` (it never overwrites an existing one), runs the migrations and
   asks for the name, email and password of the **first administrator** (a password of at least 10 characters, with both
   letters and digits). Without a terminal: `--name=… --email=… --password-file=<password file>` — the password is never
   given on the command line. The default installation **contains no predefined credentials**. Running it again is
   safe: when the database already contains users, no administrator is created. While there is no user at all, Contexico
   offers the [first setup in the browser](#first-sign-in) instead of the sign-in page.

5. **The web server and permissions:** set up the [web server](#web-server-nginx-and-php-fpm) and the
   [directory permissions](#directory-permissions). From this step on, run `php artisan` as the user of the web server:
   `sudo -u www-data php artisan …`.

6. **The queue and the scheduler** must run permanently — see [Queue and scheduler](#queue-and-scheduler). Without them
   nothing is scanned, extracted or delivered. Since 0.28 the queue has two kinds of workers: **one worker for light
   jobs** (suggestions, Linking, scan, webhooks) and **one to four attachment workers** (text, OCR, thumbnails). The
   built-in [Services at startup](#services-at-startup) start them on their own; under systemd or supervisor, set up both
   following the examples in [Queue and scheduler](#queue-and-scheduler).

7. **Check:**

   ```bash
   sudo -u www-data php artisan contexico:doctor
   ```

   It prints the state of PHP, the database, storage, the OCR tools, the queue and scheduler, the configuration and the
   directories, with advice on what to fix. The same checks are in the application in **Administration → System status**.

### First sign-in

Open `APP_URL`, sign in with the administrator's email and password from step 4 and continue in Administration in this
order: departments and their approval workflow, document types, groups in the menu, roles, users (see
[Working in Administration](#working-in-administration)).

**First setup in the browser:** when nobody has an account yet (a new installation in Docker), Contexico opens the page
First setup instead of the sign-in page. It asks for the language and for the name, email and password of the first
administrator, and signs them in. The language becomes the [default language](#language) of the instance and the system
roles get their names in it. As soon as the first account exists, even a deactivated one, the page only leads to the
sign-in page. The audit records the new account and the language with the IP address.

### Trying it with demo data

Only on a **clean** database (the command refuses a database with real data):

```bash
php artisan migrate:fresh --force
php artisan contexico:install
php artisan contexico:demo-seed
```

It creates fictitious departments (Finance, Sales, IT), the types Invoice, Contract and Purchase order with
classification and field rules, groups in the menu (Invoices, Contracts, Purchase orders), the roles Clerk and Manager, a
workflow, documents in various states and demo users `@example.test` (their passwords are printed only once). Since
0.19.0 it also fills in [Our company](#application-settings) as the demo customer (company ID 87654321), so that the
linking demo also shows the business partner check.

Since 0.34.4 the demo data are in the default language of the instance (Administration → Settings → Default language;
without it `APP_LOCALE`, which the installation script sets with `--locale`). A Czech instance gets Czech names (the
types Faktura, Smlouva and Objednávka, the roles Referent and Vedoucí). Another language is chosen with
`php artisan contexico:demo-seed --locale=en` or `--locale=cs`. Demo files for the Inbox are in
[`examples/demo-files`](../examples/demo-files/README.md): the Czech set directly in the folder, the English set in
`examples/demo-files/en`.

## Running the server

How to run Contexico on a server. `php artisan contexico:doctor` or Administration → System status shows the state of the
environment at any time.

### Privacy and outgoing communication

**Contexico sends nothing out unless you switch on a module and a webhook yourself, or add a mailbox.** The interface
loads nothing from third-party servers (no CDN, fonts or analytics — verified by tests) and the core sends no telemetry;
the only outgoing requests are signed webhooks and requests to modules that the administrator activates, and connections
to the mail servers of mailboxes that the administrator adds. It is therefore also suitable for environments without
internet access.

**Microsoft 365 mailboxes** (since 0.33): Contexico connects to Microsoft only for Microsoft 365 mailboxes that the
administrator has added, and only for signing in, refreshing the token and fetching mail
([Microsoft 365 and Exchange Online](#microsoft-365-and-exchange-online)). The Contexico server then needs outgoing
connections:

- port 443 to `login.microsoftonline.com` — exchanging the code after signing in, and refreshing the token before every
  fetch (roughly every 5 minutes) and before every Test connection;
- port 993 to `outlook.office365.com` — mail (IMAP over SSL/TLS).

The sign-in at Microsoft itself takes place in the administrator's browser, not on the server. Without a Microsoft 365
mailbox, Contexico does not connect to Microsoft at all.

### Production settings

In `.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://dms.example.org
SESSION_SECURE_COOKIE=true
LOG_CHANNEL=stack
LOG_STACK=daily
LOG_DAILY_DAYS=14
```

After every change of `.env` or of the code:

```bash
php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan queue:restart
```

- **HTTPS** is provided by the web server or a reverse proxy; set `Strict-Transport-Security` there, not in the
  application.
- **Security headers** are set by the application itself: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
  `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` and, for pages, `Content-Security-Policy`
  (scripts only from its own address or with a one-time `nonce`, without `'unsafe-eval'`; styles may be inline).
  **What the CSP really gives you:** the policy is enforced (not merely reported). An injected `<script>` without a nonce,
  a script from another address and code built from text (`eval`, `Function()`) do not run; `'unsafe-eval'` has not been in
  the policy since version 0.34, because the screens run on the CSP build of Alpine.js. Protection against injected HTML
  is still **limited**, though: the CSP build evaluates Alpine attributes (`x-data`, `x-init`, `@click` …) even in HTML
  that found its way into the page, only in a restricted form — without global objects (`window`, `document` …), without
  writing to the DOM and without `x-html`. An injected `@click` could therefore still call a method of the component in
  whose scope it lies. Styles may be inline (`style-src 'unsafe-inline'`). The main defence therefore remains that the
  interface outputs data only as text (`x-text`, escaping in Blade).
- **Reverse proxy / load balancer:** list their IP addresses or CIDR ranges (separated by commas) in `TRUSTED_PROXIES`,
  otherwise the application sees neither the real client IP (audit) nor that the request came over HTTPS. Without this,
  a Microsoft 365 mailbox cannot be connected either
  ([The address of Contexico and https](#the-address-of-contexico-and-https)). Do not use `TRUSTED_PROXIES=*` — a client
  could forge the `X-Forwarded-*` headers.
- **Session cookies** are `HttpOnly` and `SameSite=Lax`; with `SESSION_SECURE_COOKIE=true` they are sent only over HTTPS.
  The interface works at every address that leads to the server. `SANCTUM_STATEFUL_DOMAINS` in `.env` limits it to the
  listed hosts.
- **Signing in** is limited to `LOGIN_PER_MINUTE` attempts per minute per email and IP (default 5), the API to
  `API_PER_MINUTE` requests per minute per user (default 300); creating tokens and passwords, saving module settings with
  keys and verifying connectors to `USER_SECRETS_PER_MINUTE` per minute per administrator (default 10).
- **Backups and API keys of modules:** the database contains module settings including the API keys of providers,
  encrypted with `APP_KEY`; a backup with both the database and `.env` therefore contains everything needed to read them.
  If you lose a backup, revoke the keys at the providers and issue new ones — see
  [API keys of modules in a backup](#api-keys-of-modules-in-a-backup).
- **Mailbox passwords** (since 0.30): passwords and app passwords are encrypted in the database with `APP_KEY`, just like
  module keys, and the interface never shows them again. The sign-in of Microsoft 365 mailboxes (since 0.33, a refresh
  token) is encrypted in the same way. If `APP_KEY` is lost, the passwords must be entered again and Microsoft 365
  mailboxes reconnected ([Import from email](#import-from-email)). The `USER_SECRETS_PER_MINUTE` limit also applies to
  saving a mailbox (including Switch on and Switch off) and to Test connection.
- **Logs** (`storage/logs`): with `LOG_STACK=daily` they rotate daily and are kept for `LOG_DAILY_DAYS` days;
  alternatively use `logrotate` on `storage/logs/*.log`. The logs contain neither the content of files nor passwords.
  Rejected requests of modules to the external API (missing permission, invalid token) are not logged — the module gets
  a 4xx response.

### Web server (nginx and PHP-FPM)

The web root is the `public/` directory; everything else (`.env`, `storage`, `vendor`) must stay out of reach of the web.
Save the site configuration as `/etc/nginx/sites-available/contexico`:

```nginx
server {
    listen 80;
    server_name dms.example.org;
    root /var/www/contexico/public;
    index index.php;
    client_max_body_size 25M;   # at least DOCUMENTS_MAX_FILE_SIZE_KB

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;   # Debian 13: php8.4-fpm.sock
        fastcgi_read_timeout 120;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}
```

Switch the site on and let certbot add the certificate and port 443:

```bash
sudo ln -s /etc/nginx/sites-available/contexico /etc/nginx/sites-enabled/contexico
sudo nginx -t && sudo systemctl reload nginx
sudo apt install certbot python3-certbot-nginx
sudo certbot --nginx -d dms.example.org
```

With your own certificate, skip certbot and add `listen 443 ssl;`, `ssl_certificate` and `ssl_certificate_key` to the
site.

In `php.ini` (FPM), set `upload_max_filesize` to at least `DOCUMENTS_MAX_FILE_SIZE_KB` (default `20M`), `post_max_size`
a little higher (`21M`) and `memory_limit` to at least `128M`. On Ubuntu 24.04, put them for example into
`/etc/php/8.3/fpm/conf.d/90-contexico.ini` and run `sudo systemctl reload php8.3-fpm`; on Debian 13, use
`/etc/php/8.4/fpm/conf.d/90-contexico.ini` and `php8.4-fpm`.

### Directory permissions

The user of the web server, the queue and the scheduler (e.g. `www-data`) must be able to write to `storage/`,
`bootstrap/cache/`, the attachment storage (`DOCUMENTS_STORAGE_ROOT`, default `storage/app/documents`) and the inbox
directory including its archives. For all other files, read access is enough.

```bash
cd /var/www/contexico
sudo chown -R www-data:www-data storage
sudo chown -R "$USER":www-data bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
sudo chown "$USER":www-data .env
sudo chmod 660 .env
```

`$USER` stands for the owner of the code, who runs `git` and `composer` (Composer also writes to `bootstrap/cache`): after
the manual steps your own user; after the installation script write `root` instead. `.env` contains passwords, so other
users of the server must not read it. Run the `php artisan …` commands from this manual as the user of the web server:
`sudo -u www-data php artisan …`.

### Queue and scheduler

Both must run permanently. Every minute the **scheduler** scans the inbox directory, since 0.30 fetches the mailboxes that
are due ([Import from email](#import-from-email); fetching is a scheduler command, not a queue job), delivers webhooks
and records a heartbeat; every 5 minutes it scans the modules, daily it deletes old module usage and since 0.29 it starts
the archive check at night ([Nightly archive check](#nightly-archive-check)). Since version 0.28 the **queue**
(`QUEUE_CONNECTION=database`) has two parts:

- **Light jobs** (the `default` queue): classification suggestions and “Suggest again”, Linking and business partners
  after a document is saved, the manual scan (“Scan now”), retrying Inbox items, webhook delivery, module scanning, the
  queue heartbeat and, since 0.31, [bulk changes of documents](#bulk-changes) in parts. They are processed by **exactly
  one worker** (`--queue=default`).
- **Attachments** (the `extraction` queue): the text and OCR of attachments and Inbox items, the text of Office documents
  and thumbnails. They are processed by **one to four workers** (`--queue=extraction`), each handling one attachment at
  a time. Since 0.29 short batches of the archive check also run in it (about 60 s, never more than one waiting), so a new
  attachment waits for one batch at most ([Archive check](#archive-check)).

A large batch of scans therefore does not hold up other work: the manual scan, Linking, webhooks and the queue heartbeat
run straight away, even when the attachment workers have work for tens of minutes. The text, OCR and thumbnails of **new**
attachments are queued behind the batch in order; more attachment workers shorten the batch but do not change the order
(the classification suggestion of a new Inbox item waits for its text). Long recomputations among the light jobs (Linking on
a type, checking links, business partners) hold up the other light jobs as before.

**Bulk changes** (since 0.31) run in the light-job queue in parts of at most 50 documents and 15 s; the next part joins the
end of the queue, so another light job waits at most for the part in progress and for the jobs queued before it. The parts
themselves wait for long recomputations and for webhook delivery (a module that responds slowly holds the queue for up to
330 s per delivery job). In addition, changing a field value queues a recomputation of Linking for every changed document
that Linking concerns (a type with Linking or taking part in linking, a document with a link), with large OCR texts 1–2 s
per document; other light jobs can then wait for tens of seconds. The measured times are in
[Small and large changes, the queue](#small-and-large-changes-the-queue).

The administrator chooses how many attachments are processed at the same time in **Administration → Settings → Services at
startup**, the Job queue row, **Attachments processed at the same time** (Automatic or 1–4, see
[Services at startup](#services-at-startup)). The built-in services start the workers on their own according to the choice.
Under systemd or supervisor, the administrator starts the attachment workers following the examples below and chooses the
**same number** in Settings, so that Settings and System status show the real state (OCR threads do not depend on the
choice; there is always one).

- **Never start a second worker for the light-job queue** (not even manually alongside the service). Jobs in it may run for
  up to an hour, and two workers would process a job longer than 400 s twice. Only the attachment queue may have more
  workers.
- **A worker without `--queue` reads only light jobs.** Attachments would stay “Queued” even though the queue heartbeat is
  green; after 10 minutes System status shows this with the warning “The attachment queue is stuck”.
- **After a worker crash** (power failure, lack of memory, `kill -9`) the job in progress returns to the queue after 400 s
  (`retry_after`, up to 0.27 this was 90 s). This is always longer than the longest attachment job may take (330 s), so
  a second worker never takes over an OCR that is still running. With a higher `EXTRACTION_TIMEOUT_SECONDS` or
  `THUMBNAILS_TIMEOUT_SECONDS`, the value increases on its own.
- **Priority:** at startup each worker lowers its own priority by 5 (`nice`), and the tools for OCR, page conversion and
  thumbnails run another 10 lower and with a single thread ([Text extraction and OCR](#text-extraction-and-ocr)). The web
  and the database thus take precedence; the administrator configures nothing. However, `nice` slows down neither the work
  that the database does for a job nor writing to disk.

System status shows whether the queue and the scheduler are running: a heartbeat is green while it is no more than
3 minutes old, and the **Queues** section shows the numbers of waiting and running jobs
([System status and indexing](#system-status-and-indexing)).

**systemd** — `/etc/systemd/system/contexico-queue.service` (light jobs), the template
`/etc/systemd/system/contexico-extraction@.service` (attachments; the number after `@` is the worker number) and
`contexico-scheduler.service`:

```ini
[Unit]
Description=Contexico queue worker (light jobs)
After=network.target mariadb.service

[Service]
User=www-data
WorkingDirectory=/var/www/contexico
ExecStart=/usr/bin/php artisan queue:work --queue=default --name=default --sleep=3 --timeout=330 --tries=3 --max-time=3600
Restart=always
KillMode=mixed
TimeoutStopSec=340
CPUWeight=20

[Install]
WantedBy=multi-user.target
```

```ini
[Unit]
Description=Contexico attachment worker %i
After=network.target mariadb.service

[Service]
User=www-data
WorkingDirectory=/var/www/contexico
ExecStart=/usr/bin/php artisan queue:work --queue=extraction --name=extraction-%i --sleep=3 --timeout=330 --tries=3 --max-time=3600
Restart=always
KillMode=mixed
TimeoutStopSec=340
CPUWeight=20

[Install]
WantedBy=multi-user.target
```

```ini
[Unit]
Description=Contexico scheduler
After=network.target mariadb.service

[Service]
User=www-data
WorkingDirectory=/var/www/contexico
ExecStart=/usr/bin/php artisan schedule:work
Restart=always

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now contexico-queue contexico-extraction@1 contexico-scheduler
sudo systemctl enable --now contexico-extraction@2    # second attachment worker; further numbers up to 4
sudo systemctl disable --now contexico-extraction@2   # the worker finishes the attachment in progress and stops
```

- `KillMode=mixed`: on `systemctl stop` or `restart`, only the worker gets the TERM signal, not the tool (`tesseract`)
  that is reading a page at that moment. The worker finishes the attachment and stops. With the default
  `KillMode=control-group`, `tesseract` gets the signal too, the OCR in progress is interrupted and the job loses one of
  its three attempts (it is repeated after 30 s, the text is not lost). Both have been verified on the development machine.
- `TimeoutStopSec=340`: longer than the longest attachment job may take (330 s). A shorter limit would, once it expired,
  kill the whole unit hard and the job would stay in progress until `retry_after`. If you raise
  `EXTRACTION_TIMEOUT_SECONDS`, set `TimeoutStopSec` (and the `stopwaitsecs` of supervisor) to the new value + 40 s.
- `CPUWeight=20` is a cheap safeguard for a server where systemd divides the processor between services (PHP-FPM in its
  own unit): the `nice` of the workers applies only between the processes of one group, the weight gives the web precedence
  between units as well. **Measurements did not prove that it is needed:** the web in a separate process group responded on
  the development machine during an OCR batch as fast as when idle, but the processor was not fully loaded in that run.
  You can leave the line out.

**supervisor** (`/etc/supervisor/conf.d/contexico.conf`):

```ini
[program:contexico-queue]
command=php /var/www/contexico/artisan queue:work --queue=default --name=default --sleep=3 --timeout=330 --tries=3 --max-time=3600
user=www-data
autostart=true
autorestart=true
stopwaitsecs=340

[program:contexico-extraction]
command=php /var/www/contexico/artisan queue:work --queue=extraction --name=extraction-%(process_num)d --sleep=3 --timeout=330 --tries=3 --max-time=3600
process_name=%(program_name)s-%(process_num)d
numprocs=2
numprocs_start=1
user=www-data
autostart=true
autorestart=true
stopwaitsecs=340

[program:contexico-scheduler]
command=php /var/www/contexico/artisan schedule:work
user=www-data
autostart=true
autorestart=true
```

`numprocs` is the number of attachment workers (1–4); `numprocs_start=1` numbers them from 1 like the built-in services
(supervisor otherwise numbers them from 0). `contexico-queue` always has only one process. After changing the file, run
`sudo supervisorctl reread` and `sudo supervisorctl update`. Leave `stopasgroup` switched off (the default): otherwise
`tesseract` would also get the signal on stopping and the OCR in progress would be interrupted.

Instead of `schedule:work` you can use cron, in the crontab of the user of the web server
(`sudo crontab -u www-data -e`): `* * * * * cd /var/www/contexico && php artisan schedule:run >> /dev/null 2>&1`.

Failed queue jobs are listed in Administration → System status (type, time, a short error code), and the
“Retry failed jobs” button queues them again (at most 500 at once). It always returns text, OCR and thumbnail jobs to the
attachment queue, even if they failed in the light-job queue before version 0.28.

- **Development:** `composer dev`, or separately `php artisan queue:listen --queue=default,extraction --timeout=330
  --tries=3` — one process for both queues (light jobs take precedence), it loads the current code for every job and needs
  no restart after a code change (it is slower). Stopping `queue:listen` does not finish the job in progress: its children
  (`queue:work --once`) end immediately on the TERM signal and the job returns to the queue only after `retry_after`
  (400 s).
- **Production:** the worker for light jobs (`php artisan queue:work --queue=default`) and the attachment workers
  (`--queue=extraction`) under systemd or supervisor (above), or as [Services at startup](#services-at-startup).
  **A long-running `queue:work` keeps the code loaded at its start** — after every code update run
  `php artisan queue:restart` (the workers end and the process manager starts them again), otherwise new jobs are processed
  with the old code. This is not enough when updating to 0.28, see [Updating to 0.28](#updating-to-028).

### Services at startup

Since 0.16.0 Contexico can start and watch its services itself: **Administration → Settings → Services at startup**. The
administrator ticks what should run; the services supervisor `php artisan contexico:services` starts the ticked services,
starts them again after a crash (after 5, 10, 20 … at most 60 s) and stops those switched off. A service that already runs
because it was started in another way (by hand, systemd, supervisor) is not started a second time — the page shows
“running (started by hand…)”. The output of the services is in `storage/logs/service-<name>.log`, and every change of
a choice is recorded in the audit.

The services supervisor is started once at server startup — under the user that Contexico should run as:

```bash
php artisan contexico:services --install     # an @reboot entry in this user's crontab (without sudo)
php artisan contexico:services               # starts the services supervisor now (or restart the computer)
php artisan contexico:services --uninstall   # removes the entry from the crontab
```

**Built-in services:** the job queue (the worker for light jobs `queue:work --queue=default` and the attachment workers
`queue:work --queue=extraction`, see below) and the scheduler (`schedule:work`) — both switched on by default — and the
development web server (`artisan serve` on 127.0.0.1, `SERVICES_WEB_PORT`, switched off by default; production runs nginx
and PHP-FPM). Since 0.19.0 the development web server is started with `--no-reload` and with two processes
(`PHP_CLI_SERVER_WORKERS`, the number is changed by `SERVICES_WEB_WORKERS`), so other pages do not wait during Propose
with AI (up to 30 s) ([Linking documents](#linking-documents)). The server picks up a change of the application's `.env`
only after the service is switched off and on again, and a change of `SERVICES_WEB_PORT` and `SERVICES_WEB_WORKERS` (as
well as new service options after an update) only after the services supervisor is restarted — the services supervisor
keeps the settings it loaded at its start. If you already run the queue and the scheduler under systemd or supervisor (see
above), you do not need the services supervisor.

**The job queue and attachments processed at the same time** (since 0.28; [Queue and scheduler](#queue-and-scheduler)):

- The **Job queue** service is still one row with one checkbox, which switches all its processes on and off: one worker for
  light jobs and the attachment workers. The row contains the drop-down list **Attachments processed at the same time**:
  “Automatic (for this server: N)” or a fixed 1 to 4. The choice is saved as soon as you select it, is recorded in the
  audit (the previous and the new value) and applies while running. The state of the row shows what is running:
  “running: light jobs 1, attachments 2”. When an attachment worker cannot be started, exits with an error or its number
  runs outside the services supervisor, the row shows it below the state.
- **Automatic** = the smaller of (half of the processors rounded down, whole GB of available memory), always 1 to 4.
  Processors: the smaller of the number the system allows the process (like `nproc`) and the container limit (`cpu.max` of
  cgroup v2 of its own group and of the parent groups, rounded up). Memory: **available** memory (`MemAvailable` from
  `/proc/meminfo`, not the “free” column); in a container with a memory limit, the smaller of it and the room left up to
  the limit (`memory.max` without the file cache). Examples: 1 GB VPS → 1; 2 vCPU and 4 GB → 1; 4 vCPU and 8 GB → 2;
  8 vCPU and 16 GB → 4.
- The automatic number is **calculated once when the services supervisor starts** and does not change until it is
  restarted — it does not fluctuate with memory while running. After you enlarge or shrink the VPS, the new value takes
  effect only after the services supervisor or the server is restarted; if you do not want to wait, choose a fixed number.
  The services supervisor starts together with the server, when the most memory is free; if the server needs memory for
  other services during operation, choose a smaller fixed number. When the services supervisor is not running (systemd,
  supervisor), Settings shows an estimate made by the web server and marks it as an estimate.
- **Limitations:** cgroup v1 limits (older containers) are not read, and unusual containers (e.g. `lxcfs`) can give
  a wrong number — choose a fixed value there.
- **Changing it while running:** an increase — the new worker starts within one pass of the services supervisor (within
  5 s). A decrease — the surplus worker is told to stop (the TERM signal), finishes the attachment in progress (at most
  about 5.5 minutes) and then stops; until then the row shows “…, 1 stops after finishing its attachment”. Nothing is
  killed and nothing is processed twice; only a worker that got stuck and did not stop within 340 s is killed hard by the
  services supervisor. Switching off the whole Job queue and stopping the services supervisor are quick: the TERM signal to
  all processes at once, at most 10 s of waiting, then a hard kill. An interrupted attachment returns to the queue after
  `retry_after` (400 s).
- A worker started by hand is not started a second time, and each process is judged separately: `queue:work` or
  `queue:listen` without `--queue`, or with a list of queues that contains `default` (`composer dev` too), counts as the
  worker for light jobs, and a process with `--name=extraction-N` counts as attachment worker N.
- **Systemd or supervisor:** when the queue is not started by the services supervisor (it runs outside it, or the services
  supervisor is not running), the choice is saved and a reminder appears below it: set up the attachment workers there as
  described in [Queue and scheduler](#queue-and-scheduler) and choose the same number here, so that Settings and System
  status show the real state.
- **Logs:** the worker for light jobs `storage/logs/service-queue.log` (as before), the attachment workers
  `storage/logs/service-queue-extraction-1.log` to `service-queue-extraction-4.log`.
- **Restarting the services supervisor after an update:** the services supervisor keeps the service commands it loaded at
  its start. When a new version changes the services supervisor or the built-in services so that a restart is necessary
  (for the first time in 0.28), both Settings and System status show the warning “The services supervisor runs an older
  version that does not know the new queue options.” The restart procedure is in
  [Updating to 0.28](#updating-to-028). After an ordinary update the warning does not appear and the services supervisor
  does not need a restart.

**Other services** (modules, local models) are described by the server administrator in a file `<name>.json` in the
`SERVICES_PATH` directory (default `storage/services`); they appear in Settings with a checkbox, switched off by default.
The interface only switches a service on and off — the command is never entered from the browser. File name: lower-case
letters, digits and `_`.

```json
{
  "name": {"cs": "Ollama — lokální modely", "en": "Ollama — local models"},
  "command": ["/home/contexico/.local/ollama/bin/ollama", "serve"],
  "cwd": "/home/contexico",
  "env": {"OLLAMA_HOST": "127.0.0.1:11434"},
  "detect": "/ollama\\x00serve/",
  "any_cwd": true
}
```

`command` is a list (the program and its arguments, without a shell; `{php}` = the PHP that started the services
supervisor), `cwd` is an absolute path, `env` holds optional variables. `detect` (an optional regular expression matched
against the command line of a process, its parts separated by `\x00`) recognises a service started in another way; without
it, the arguments of the command are compared. `any_cwd: true` looks for the process in any directory. An invalid file is
not used and Settings shows the reason. An example for the AI module is in the
[README of the module](../modules/ai-suggest/README.md), for the reports module in
[Services of the reports module](#services-of-the-reports-module).

### Text extraction and OCR

The system packages needed (Debian/Ubuntu, see [Requirements](#requirements)):

```bash
sudo apt install poppler-utils tesseract-ocr tesseract-ocr-ces tesseract-ocr-eng php-zip
```

Configuration in `.env` (everything has a safe default): `EXTRACTION_ENABLED`, `OCR_ENABLED`, `PDFTOTEXT_BIN`,
`PDFTOPPM_BIN`, `TESSERACT_BIN` (by default the name in `PATH`), `OCR_LANGUAGES=ces+eng`, `OCR_MAX_PAGES=50`,
`OCR_MAX_PIXELS=50000000`, `EXTRACTION_TIMEOUT_SECONDS=300`, `EXTRACTION_MAX_TEXT_BYTES=2097152`, `PHP_CLI_BIN`
(since 0.27, the PHP that reads the text of Office documents; empty = the default, see
[Text of Office documents](#text-of-office-documents)), `SEARCH_PER_MINUTE=60`, `INDEXING_PER_MINUTE=30`,
`SEARCH_SUMMARY_WEIGHT=2` (the weight of the summary in search, see [Document summary](#document-summary)).

The queue must run permanently, otherwise attachments stay “Queued” (the upload itself never fails because of this) and
“Scan now”, “Retry” and “Suggest again” are not carried out (the scheduled scan runs every minute even without the
queue). Since 0.28 text and OCR are read by the **attachment workers** (the `extraction` queue), the scan and suggestions
are handled by the worker for light jobs; without an attachment worker the attachments stay “Queued” even though the scan
and the queue heartbeat work ([Queue and scheduler](#queue-and-scheduler)). After “Scan now” the Import page follows the
progress, and when the scan does not start within a minute, it warns “The queue does not seem to be running”.

**Priority and threads** (since 0.28, fixed in the code, the administrator configures nothing): `pdftotext`, `pdftoppm`
and `tesseract` run at a lower priority (`nice 10` relative to the worker, which itself has `nice 5`; the resulting
priority of the tool is 15), and `tesseract` with a single OpenMP thread (`OMP_THREAD_LIMIT=1`). One thread is as fast per
page as four and uses about a third of the processor time; two workers without a thread limit were slower than one.
Measured on a development machine with 4 threads (20 single-page scans): 1 worker 31.5 s, 2 workers with one thread
16.4 s, 2 workers without the limit 55.8 s; during the batch the web responded as fast as when idle.

After deployment (and after installing the tools), process the existing attachments with an explicit command — migrations
do not start extraction:

```bash
php artisan contexico:index-files            # (--missing) attachments without a record or with an error + computes missing search_text
php artisan contexico:index-files --all      # everything again
php artisan contexico:index-files --chunk=500
php artisan contexico:index-files --dates    # only rebuilds the dates for search (see Search)
php artisan contexico:index-files --skipped --limit=3   # since 0.27: a trial on three skipped Office files
php artisan contexico:index-files --skipped  # since 0.27: Office text skipped before 0.27 (attachments and items in the state New)
php artisan contexico:index-files --stuck    # since 0.29: queues stuck and unprocessed texts again
```

When processing fails: Administration → Indexing shows the counts by status, a list of errors and a warning if a tool, OCR
language data or the PHP for reading Office text is missing. `binary_missing` (“a server tool is missing”) = install the
packages or correct the path in `.env`, then “Retry failed”; for Office documents it means that the PHP of the queue lacks
the `zip` or `xmlreader` extension — install `php8.3-zip` (and `php8.3-xml`), run `php artisan queue:restart`, then “Retry
failed” for attachments and `php artisan contexico:index-files --skipped` for Inbox items in the state New (there is no
other way to their text). It is a temporary error: three attempts, then “Error”. `timeout` = increase
`EXTRACTION_TIMEOUT_SECONDS` (with systemd and supervisor also `TimeoutStopSec` and `stopwaitsecs`, see
[Queue and scheduler](#queue-and-scheduler)). `corrupt_file`, `password_protected` (“the file is password protected”, for
PDF as well as for password-protected ODT, ODS and ODP), `too_large` (“the file is too large or complex to read”, for
images above `OCR_MAX_PIXELS` and for Office documents above the limits below) are permanent errors of the file and are not
retried automatically; after the file is replaced, the attachment can be processed again. `file_missing` (“the file is
missing from the storage”, since 0.29) means that the attachment file is not in the storage; the error comes right at the
first attempt and “Retry failed” skips it until you restore the file
([Stuck texts and missing files in Indexing](#stuck-texts-and-missing-files-in-indexing)). Details of errors are in
`storage/logs` (without the content of files); only the code is stored in the database.

Tests with the real tools: the group `extraction-binaries` (`php artisan test --group=extraction-binaries`) needs
poppler-utils, tesseract with the languages `ces` and `eng`, the PHP extensions `zip` and `xmlreader` and, for some of the
tests of the Office reader, `prlimit` (util-linux). Without them it is skipped and `composer quality` prints the number of
skipped tests; with `CONTEXICO_REQUIRE_BINARIES=1` (CI) skipping is an error.

#### Text of Office documents

Since version 0.27 Contexico reads the text of attachments and Inbox items in **DOCX, XLSX, PPTX** (Word, Excel,
PowerPoint) and **ODT, ODS, ODP** (LibreOffice). As with PDF, they can then be found in search, and classification rules,
the reading of company IDs (IČO) and VAT numbers (DIČ), Linking, document dates, AI in the document detail and the AI
module work with them. PHP itself reads the text (the `zip` and `xmlreader` extensions): for reading, the file does not
leave the server, is not converted to another format and is not unpacked to disk. These files have neither a thumbnail nor
a content preview; instead of the thumbnail there is an icon of a document (DOCX, ODT), a spreadsheet (XLSX, ODS) or
a presentation (PPTX, ODP). In the API the attachment has `text_method` `office`.

- **What is read:** in Word and ODT the body with tables and text boxes, headers and footers, footnotes and endnotes;
  tracked changes as if they were accepted (not the deleted text), for fields (page number, date) only the displayed
  value. In Excel and ODS all sheets including hidden ones (the sheet name is a separate line), for a formula only the last
  calculated value, a date as `2026-10-17`, a time as `14:30`. Numbers from Excel are as they are stored (`1250.5`, without
  the currency and thousands separators), from ODS the text that the spreadsheet displays (`1 250,50 Kč`). In PowerPoint
  and ODP the slides including hidden ones, each followed by its speaker notes.
  Not read: comments, charts, SmartArt, slide masters and layouts, boolean and error values of cells, and the text of
  images inside the file (OCR is not run on them).
- **Layout:** every paragraph and every table row is one line of text, cells are separated by three spaces (more when
  `CLASSIFY_LINE_GAP` is increased), empty cells are left out, and several paragraphs in one cell are joined with a space.
  Rules for field values and the reading of a company ID next to its label therefore work as with PDF. The amount
  “1 250,50 Kč” from an Excel cell can be found only as `1250.5`, and a company ID stored in Excel as a number loses its
  leading zeros (`01234567` is `1234567` in the text).
- **How it is read:** in a separate PHP subprocess within the same queue job — PHP memory 256 MB, address space 512 MB
  (`prlimit` from util-linux; without it only the PHP limit applies and System status shows a warning), a lower priority
  (`nice 10`) and its own time limit of 120 s (at most `EXTRACTION_TIMEOUT_SECONDS`).
- **Limits** (fixed in `config/contexico.php`, key `extraction.package`; not changeable in `.env`): at most 10,000 entries
  in the package, 100 MB of unpacked content in total, a compression ratio of at most 100 : 1 for an entry from which more
  than 10 MB has been read, and 1,000,000 cells (every cell counts, even an empty one; repeated empty cells and rows, with
  which LibreOffice ends its sheets, count only once). Exceeding any of the limits, the memory or the time is `too_large`,
  permanently and without retrying (another attempt would take just as long). Text longer than `EXTRACTION_MAX_TEXT_BYTES`
  (default 2 MB) is **truncated**: the attachment is “Processed” with the note “text was truncated” and is found by the
  beginning of the text.
- **The PHP used for reading:** by default the PHP that is currently running (the queue worker, `artisan serve`), under
  PHP-FPM `PHP_BINDIR/php` (usually `/usr/bin/php`). The value is computed in the configuration, so after
  `php artisan config:cache` the PHP that created the cache applies to both the web and the queue. On a server with
  **several PHP versions**, set `PHP_CLI_BIN` in `.env` to PHP 8.3 with the `zip` and `xmlreader` extensions (e.g.
  `/usr/bin/php8.3`); Indexing then checks exactly this PHP.
- **Recognising the type:** the content of the file (`finfo`) decides the type, and the extension must match it. Some
  genuine Office files (e.g. from Word for Mac, or ODS with a different order of entries) are not recognised by `finfo`;
  for an allowed Office extension Contexico then looks into the package (the list of types and the main part, unpacking
  nothing) and stores the correct type. That is why the PHP of the web server also needs the `zip` and `xmlreader`
  extensions — without them such files are refused as before (“The file content does not match its extension.”). A template,
  a `.ppsx` presentation, a file with macros in an unusual layout and an ordinary ZIP renamed to `.docx` are refused in the
  same way. A Word document with macros (`.docm` renamed to `.docx`) in the usual layout is accepted as before; Contexico
  reads only text from it, and macros are never run on the server.
- **Password-protected and old files:** `.docx`, `.xlsx` and `.pptx` files protected with a password are internally
  a container of the old Office format, just like renamed `.doc`, `.xls` and `.ppt` files. Such a file is accepted neither
  on upload nor on import: “The file is password protected or in an old Office format (.doc, .xls, .ppt). Save it without
  a password as .docx, .xlsx or .pptx, or as PDF.” (in the import the code `protected_or_legacy`). Files with the extension
  `.doc`, `.xls` and `.ppt` still get “This file type is not allowed.” A password-protected ODT, ODS or ODP is uploaded, but
  its text ends with the error `password_protected` (“Error: the file is password protected”); save it without a password
  and upload it again.
- **Files uploaded before 0.27** have “Unsupported type” in the Text column (status Skipped) and are not filled in on their
  own. The administrator fills them in once with the `--skipped` command (below, procedure in
  [Updating to 0.27](#updating-to-027)) or one by one with the **Process again** button in the document detail (only the
  administrator sees it; the result is the same). Files that the import refused earlier do not come back on their own — the
  procedure is in [Inbox directory (import)](#inbox-directory-import), the item On failure.

**`contexico:index-files --skipped`** (since 0.27) takes only records that were left without Office text: active
attachments in DOCX, XLSX, PPTX, ODT, ODS and ODP with the text Skipped (`unsupported_type`), and Inbox items of these
types in the state **New** with the text Skipped or with the error `binary_missing`. It queues them with the same job as
a new upload. It takes neither PDFs with OCR switched off nor other skipped files, and it does not recompute
`search_text`. For Inbox items the classification rules are evaluated again (the suggestion may change), but the item is
not assigned to a user by a rule and a manual assignment stays. The command prints
`Queued N attachment(s) and M incoming item(s) for Office text.`, and a second run queues nothing more. `--limit=N` takes
at most N records in total, attachments first — it is meant for a trial before the bulk run. The command ends with an error
and changes nothing with `--all` or `--dates`, with `--limit` without `--skipped` or with a `--limit` that is not
a positive whole number, and when extraction is switched off (`EXTRACTION_ENABLED=false`, otherwise the records would be
marked “Text extraction is disabled” for good). A note in Administration → Indexing shows how many records are waiting.
**Caution:** with the AI module switched on, the text of the filled-in Inbox items goes to the model (the module processes
them as new; with a cloud model this costs tokens), and every filled-in attachment sends the webhook `file.text_extracted`
to modules with the `documents:read` permission (only the numbers of the document and the attachment;
[Where the data goes](#where-the-data-goes)).

### Document previews

Since version 0.17 attachments have a **thumbnail of the first page**: in the document list in the **Cards** view (also
when searching), on the Dashboard, next to attachments in the document detail and on Inbox items. The thumbnail is created
in the queue right after the text of the attachment has been processed (a running `queue:work` is necessary; since 0.28 in
the attachment queue, that is, an attachment worker — [Queue and scheduler](#queue-and-scheduler)).

- **PDF** is rendered with `pdftoppm` (the poppler-utils package, the same as for OCR), **PNG and JPEG images** with
  `convert` from ImageMagick. Both run with a time and memory limit (the memory is guarded by `prlimit` from the util-linux
  package). Text and Office files have no thumbnail; a file type icon is shown. When the tool is missing or rendering
  fails, only the icon is shown as well — never a broken image; an unsuccessful new attempt keeps the earlier thumbnail.
- **Priority and threads** (since 0.28, fixed in the code): `pdftoppm` and `convert` run at a lower priority (`nice 10`
  relative to the worker), and `convert` (PNG and JPEG) with a single OpenMP thread, just like OCR
  ([Text extraction and OCR](#text-extraction-and-ocr)). PDF thumbnails are made by `pdftoppm`, which does not use OpenMP.
  This also applies to `contexico:thumbnails`.
- **When a tool is missing:** System status shows a warning (not an error). If `pdftoppm` is missing, install poppler-utils,
  if `convert` is missing, install imagemagick; then add the thumbnails with the command `contexico:thumbnails --missing`
  (below). Without `prlimit` thumbnails are made without a memory limit — install util-linux.
- Thumbnails are on the private disk `storage/app/thumbnails` (outside the web root) and the server gives them only to
  those who may see the document; someone else's document answers in the same way as a non-existent one. The size is about
  480 × 680 px (PNG), so that the thumbnail is sharp on high-resolution displays too.
- Removing an attachment also deletes its thumbnail.
- For attachments uploaded **before version 0.17** (or after installing a tool later or losing the thumbnail disk),
  generate the thumbnails once by hand; the command is safe to repeat, it creates only the missing ones:

  ```bash
  php artisan contexico:thumbnails --missing          # missing thumbnails
  php artisan contexico:thumbnails --limit=3          # a trial on three files
  php artisan contexico:thumbnails --all              # everything again (e.g. after changing the tool)
  ```

- Since 0.29 lost thumbnail images are reported by the [Archive check](#archive-check). The **Add missing thumbnails**
  button in System status also puts missing thumbnails on the attachment queue (at most 500 per click, only when nothing is
  waiting in the attachment queue). For thousands of files use the command `contexico:thumbnails --missing` above, which
  has no cap.

- Switching off: `THUMBNAILS_ENABLED=false` in `.env` (then nothing is rendered or served, and icons are shown
  everywhere). Path to ImageMagick: `CONVERT_BIN`, time limit of one rendering: `THUMBNAILS_TIMEOUT_SECONDS` (default 30 s),
  memory limit: `THUMBNAILS_MEMORY_MB` (default 512 MB).
  The thumbnail disk belongs in the backup of attachments, but it can be created again at any time with the command above.

### Inbox directory (import)

Since 0.30 files also come to the Inbox from mailboxes. These are set up only in Administration, without `.env` and
without a watched folder — see [Import from email](#import-from-email). The Inbox works without the directory too; the
page Administration → Import then shows “The folder import is disabled” in the Watched folder part.

Configuration of the directory in `.env` (nothing is scanned unless you explicitly switch it on):

| Variable | Default | Meaning |
|---|---|---|
| `INBOX_ENABLED` | `false` | switches on the import from the directory |
| `INBOX_PATH` | empty | absolute path to the watched folder (empty = switched off) |
| `INBOX_PROCESSED_PATH` | `<INBOX_PATH>/_zpracovano` | archive of files taken over (“processed”) |
| `INBOX_REJECTED_PATH` | `<INBOX_PATH>/_odmitnuto` | archive of files that could not be taken over (“rejected”) |
| `INBOX_ARCHIVE_DEPTH` | `month` | `month` = `YYYY/MM`, `day` = `YYYY/MM/DD` |
| `INBOX_SETTLE_SECONDS` | `30` | a file is taken only once its `mtime` is older than this (so that copying can finish) |
| `INBOX_BATCH_SIZE` | `100` | maximum number of files per run (oldest first) |
| `INBOX_ADMIN_PER_MINUTE` | `30` | limit of requests of the import administration |

The types and maximum size of files are the same as for attachments (`DOCUMENTS_*`). `DOCUMENTS_ALLOWED_TYPES` (extensions
separated by commas) determines the types allowed for both attachments and import; the default is
`pdf,docx,xlsx,pptx,odt,ods,odp,png,jpg,txt` (since 0.27, before that `pdf,docx,xlsx,png,jpg,txt`). The list only
**narrows** the default set: an extension outside it (e.g. `doc`) is not allowed even if you write it into `.env`; `jpg`
also applies to `.jpeg`. The form and the document detail show “Allowed types: …” next to attachments. The archives are
created automatically if their parent directory exists. The configuration is checked at every run; an error (a relative or
non-existent path, a directory without permissions, identical paths) stops the run and is visible in Administration →
Import; it does not bring the application down.

- **Permissions:** the user of the web server and of the scheduler (e.g. `www-data`) must be able to **read and write** both
  the directory and the archives.
- **Scheduler:** the scan `contexico:inbox-scan` runs every minute, without overlapping and in the background; manually
  `php artisan contexico:inbox-scan [--limit=N]` or the “Scan now” button (it puts the scan on the queue, so the web server
  is not blocked). At most one scan runs at any moment (a lock in the cache).
- **What is taken:** only regular files directly in the root of the directory; subdirectories (the archives too), symbolic
  links, hidden files, `~$*`, `*.tmp`, `*.part`, `*.crdownload`, `Thumbs.db`, `desktop.ini`, `.DS_Store` are ignored. A file
  whose size changes during the run waits for the next run.
- **Archive:** `_zpracovano/YYYY/MM/YYYYMMDDThhmmss_<8 characters>_<original name>`, the date and time of the take-over
  always in UTC (the application keeps time in UTC and this cannot be configured), never by the `mtime`. Nothing is
  overwritten; files are not deleted from the archive.
- **Network drives (NAS/SMB):** `rename` between different shared folders is not atomic, so when the file system differs,
  the file is copied under a temporary name, verified by size and SHA-256, and only then is the source deleted (the
  administration shows a notice). If files are copied slowly, increase `INBOX_SETTLE_SECONDS`.
- **On failure:** the errors are in Administration → Import. `unsupported_type`, `protected_or_legacy` (since 0.27:
  a `.docx`, `.xlsx` or `.pptx` protected with a password, or a renamed old Office file `.doc`, `.xls`, `.ppt` — see
  [Text of Office documents](#text-of-office-documents)), `too_large`, `empty_file` = the file is in `_odmitnuto/YYYY/MM/`
  for manual handling (it is not retried). **Taking over a rejected file again** (e.g. a type that has been allowed since
  — from 0.27 PPTX, ODT, ODS, ODP and Office files that are recognised only by looking into the package): **move** the file
  from `_odmitnuto/YYYY/MM/` back to the watched folder and **rename it to its original name** (without the leading
  `YYYYMMDDThhmmss_<8 characters>_`). The next scan takes it over and uses the same item that was listed as rejected in
  Import. Under the archive name, a new item with the archive name is created and the rejected one stays in the list;
  a copy (with a new modification time) creates a new item too. Contexico does not return rejected files itself.
  `move_failed` = the file stayed in the directory (check the permissions); after three attempts it waits for “Retry”.
  `storage_failed` = the file is in `_zpracovano/…`, “Retry” takes it over from the archive. Items interrupted by a process
  crash (`importing` for more than 10 minutes) are completed by the next scan according to where the file really is. The
  scan, the recovery and “Retry” never take items from email; only fetching their mailbox completes them.

What happens to the items in the application is described in [Inbox items](#inbox-items).

### Modules on the server

Modules are separate services outside Contexico; they are switched on with `MODULES_ENABLED=true` and `MODULES_PATH`.
Webhook addresses in private networks and on localhost are forbidden until the administrator deliberately sets
`MODULES_ALLOW_PRIVATE_NETWORK=true`. Run the services of a module (e.g. `serve` and `worker` of the AI module) **as system
services** (templates in `modules/ai-suggest/deploy/`) — a module started by hand in a terminal does not survive
a server restart, and suggestions then silently stop coming. The reports module is started through
[Services at startup](#services-at-startup) ([Services of the reports module](#services-of-the-reports-module)). Working
with modules in the application: [Modules](#modules).

## Backups and restore

Contexico does not back itself up automatically; backups are the administrator's job (cron, the server's backup tool).

### What to back up

| What | Where | Why |
|---|---|---|
| **Database** | MariaDB, the database from `DB_DATABASE` | documents, metadata, users, roles, groups, workflow, audit, rules, modules, personal filters of users, since 0.30 mailboxes and the record of messages taken over, since 0.33 the sign-in of Microsoft 365 mailboxes |
| **Document attachments** | `DOCUMENTS_STORAGE_ROOT` (default `storage/app/documents`) | the attachment files; the database holds only a reference and the SHA-256. For attachments from email this is the **only copy** |
| **Thumbnails** | `THUMBNAILS_STORAGE_ROOT` (default `storage/app/thumbnails`) | the thumbnail images; without them, after a restore the [Archive check](#archive-check) shows “Thumbnail image missing” for every attachment with a thumbnail, and the thumbnails have to be created again |
| **Inbox archive** | `INBOX_PROCESSED_PATH` (default `<INBOX_PATH>/_zpracovano`), or `INBOX_REJECTED_PATH` | the originals of files taken over from the watched folder; only when importing from the directory, attachments from email are not in it |
| **`.env`** and in it **`APP_KEY`** | the application root | the key to the encrypted data in the database (signing secrets of modules, module settings including the API keys of providers, since 0.30 mailbox passwords, since 0.33 the sign-in of Microsoft 365 mailboxes, sessions); without it they cannot be read after a restore |

Back up the database and the attachments **at the same moment** (first the database, the files immediately after it), so
that they belong together. The application code is restored from the repository in the same version. The quarantine of
orphan files (`_quarantine/`, since 0.29) lies inside the attachment storage, so it is part of the backup of attachments
until the administrator deletes it ([Quarantine of orphan files](#quarantine-of-orphan-files)).

**Attachments from email** (since 0.30, [Import from email](#import-from-email)) have no archive of originals like files
from the directory do: the only valid copy is in the attachment storage. The message does stay in the mailbox, but anyone
can move or delete it there, and a mailbox is not a backup of Contexico. The working directory for fetching,
`storage/app/tmp/mail`, does not belong in backups: attachments lie in it only while they are being fetched, and leftovers
older than an hour are deleted at the start of every run.

### API keys of modules in a backup

- **The database contains module settings including the API keys of providers** (Anthropic, OpenAI …) and the signing
  secrets of modules, **encrypted with the key `APP_KEY`** from `.env`.
- A backup that contains the database **and** `.env` (for example a full archive of the project, or both in one place)
  therefore contains **everything needed to read these keys** — protect it just like the keys themselves. The encryption
  in the database protects only a backup of the database without `.env`.
- Backups do not change because of this (just as in WordPress, the keys in backups are not encrypted separately).
- **If a backup (or `.env`) is lost or leaked**, revoke the API keys at the providers, issue new ones and enter them in
  Administration → Modules → Settings; for the procedure see [Leak of a key or token](#leak-of-a-key-or-token).
- **The same applies to mailbox passwords** (since 0.30): the database contains them encrypted with `APP_KEY`. If a backup
  with `.env` leaks, change the password or app password at the mail provider and enter the new one for the mailbox in
  Administration → Import.
- **And to the sign-in of Microsoft 365 mailboxes** (since 0.33): the database contains a refresh token encrypted with
  `APP_KEY`, like a password. Anyone who has a backup together with `.env` can read the mail of the mailbox on behalf of
  the signed-in account for as long as the sign-in at Microsoft is valid. If such a backup leaks, cancel the sign-in at
  Microsoft: change the password of the signed-in account (Microsoft then rejects the sign-in, verified), or remove the
  consent or the registration of the application in Microsoft Entra
  ([Deleting a mailbox and revoking access at Microsoft](#deleting-a-mailbox-and-revoking-access-at-microsoft)). Then
  reconnect the mailbox in Contexico.

### How to back up

```bash
mariadb-dump --single-transaction --routines --triggers contexico | gzip > contexico-db-$(date +%F).sql.gz
tar czf contexico-files-$(date +%F).tar.gz -C /var/www/contexico storage/app/documents storage/app/thumbnails
tar czf contexico-inbox-$(date +%F).tar.gz -C /path/to/inbox _zpracovano
cp /var/www/contexico/.env contexico-env-$(date +%F)    # keep it apart from ordinary backups, it contains secrets
sha256sum contexico-*-$(date +%F)* > SHA256SUMS
```

`--single-transaction` backs up without stopping the application. The developer script `scripts/backup.sh` backs up the
whole working directory and the database at once (for a development instance).

### Verifying a backup

- `sha256sum -c SHA256SUMS` — the archives are not damaged,
- `gzip -t` / `tar tzf` — the archives can be unpacked,
- **a trial restore** into an empty database and another directory (below) at least once in a while; only a backup that has
  been restored is a verified backup.

### Restoring from a backup

1. Install the code in the **same version** that was backed up ([Installation steps](#installation-steps), steps 1–2) and
   put back `.env` from the backup (with the original `APP_KEY`).
2. Restore the database:

   ```bash
   zcat contexico-db-YYYY-MM-DD.sql.gz | mariadb contexico
   ```

3. Restore the attachments, the thumbnails and the inbox archive to their original paths and set the permissions
   ([Directory permissions](#directory-permissions)). If you restore as root, give the ownership back to the user of the
   web server and the queue: this user must have read and enter permissions (r+x) on the storage directories, otherwise the
   application does not see the files.
4. `php artisan migrate --force` (if you are restoring into a newer version), `php artisan config:cache`, start the queue
   and the scheduler and verify with `php artisan contexico:doctor`.
   Restore a backup from a version before 0.32.3 on a server with the same time zone as the backed-up server had (the
   system zone, or `default-time-zone` of MariaDB): its times are converted only by the migration, according to the zone of
   the server, otherwise they shift by the difference between the zones ([Updating to 0.32.3](#updating-to-0323)).
5. **A full archive check** (since 0.29): as the application user run
   `sudo -u www-data php artisan contexico:archive-check --full`. It verifies that every attachment has a file with the
   correct size and content. It should end without errors (code 0). What to do with the findings is described in
   [What to do when the check finds something](#what-to-do-when-the-check-finds-something). If the backup did not contain
   the thumbnails, create them again with `php artisan contexico:thumbnails --missing`.
6. Open a few documents and download their attachments.

Without the `APP_KEY` from the backup: documents, users and attachments work, but active modules must be activated again
(a new secret and token) and all users have to sign in again. Mailbox passwords (since 0.30) must be entered again (Edit on
the mailbox in Administration → Import): until then the mailbox fetches nothing, the mailbox row shows “The stored password
cannot be read (the APP_KEY changed). Enter the password again.” and System status shows a warning. Other mailboxes keep
fetching. Microsoft 365 mailboxes (since 0.33) have the state **Reconnect needed** with the hint “Contexico cannot read the
stored sign-in (APP_KEY has changed). Reconnect the mailbox.” — just click Reconnect in the mailbox row.

A backup contains the sign-in of a Microsoft 365 mailbox from the time of the backup. If Microsoft has cancelled it in the
meantime (e.g. the password of the signed-in account was changed), the mailbox shows Reconnect needed after the restore.

## Archive check

Since version 0.29 Contexico checks the document archive itself. The administrator learns in one place whether the archive
is in order: every attachment has a file with the same size and content as when it was uploaded, there is nothing extra in
the storage, and neither thumbnails nor search text are missing. The check runs every night and is also useful after
restoring from a backup.

The check only reads and reports. It deletes nothing and does not repair attachment files. From the screen you can repair
only derived data (thumbnails and search text). Only a command in the terminal can move orphan files to quarantine.

### What the check verifies

- **Files of attachments and Inbox items:** the file exists and has the size stored in the database. This also applies to
  removed attachments and discarded items, because their file stays archived. The content (SHA-256 against the value from
  the upload) is verified in parts, always starting with the files verified longest ago
  ([Nightly archive check](#nightly-archive-check)). A file that a filed item shares with an attachment is verified once,
  with the attachment.
- **Orphan files:** files in the attachment storage that no attachment (not even a removed one) and no Inbox item (in any
  state) refers to. Only files older than an hour are reported, because a file is written earlier than its record in the
  database. The interface shows only their number and size.
- **Thumbnails** (only when thumbnails are switched on, types PDF, PNG and JPEG): a lost thumbnail image (the record
  exists, the image is missing), an attachment without a thumbnail, and thumbnail images that belong to nothing.
- **Originals in the inbox archive** (`_zpracovano`): only existence and size, without SHA-256. Only for items whose
  original really was moved (state New, Filed or Discarded). Rejected items and `_odmitnuto` are not checked. When the
  import from the directory is switched off, this part is skipped (“The folder import is not switched on; originals were
  not checked.”). Items from email (since 0.30) have no original in the archive; only their file in the attachment storage
  is checked.
- **Search text:** the number of stuck and unprocessed texts
  ([Stuck texts and missing files in Indexing](#stuck-texts-and-missing-files-in-indexing)).

The check examines neither the backups themselves nor the content of inbox originals and thumbnail images. It sends no
email notifications. It never shows the storage key or the path to a file in the interface, in the API, in the audit or
in the log; only the command in the terminal prints the keys of orphan files.

### Severity of findings and the Archive row

| Finding | Severity | What it means |
|---|---|---|
| File missing | error | the file of an attachment or item is not in the storage |
| Different file size | error | the size differs from the stored one, e.g. a truncated file |
| Different file content | error | the SHA-256 differs from the value from the upload |
| File cannot be read | error | the file exists, but the application process cannot read it (permissions) |
| Attachment storage unavailable | error | the storage root is missing, cannot be read, or is empty although the database has files (a disconnected disk); or one subdirectory cannot be listed. It is a single summary finding instead of thousands of “File missing” |
| Orphan files | warning | files without a reference that are older than an hour |
| Thumbnail image missing | warning | the attachment has a thumbnail, but its image has disappeared |
| Original in the incoming archive missing or different | warning, information for a filed item | the original in `_zpracovano` is missing or has a different size; the valid copy is in the attachment storage |
| Incoming archive unavailable | warning | the directory `_zpracovano` is missing or cannot be read; a single summary finding |
| Stuck search text, Unprocessed search text | warning | see [Indexing](#stuck-texts-and-missing-files-in-indexing) |
| Attachment without a thumbnail | information | the thumbnail was not created or cannot be created |
| Orphan thumbnail images | information | thumbnail images that belong to nothing |

Since 0.29 the last row of the system check (System status and `php artisan contexico:doctor`) is **Archive**, based on the
last finished check:

- **error** when the check found an error; `contexico:doctor` then ends with code 1, as with other errors;
- **warning** when it found only warnings, or when the last check did not finish (“The last archive check did not
  finish.”);
- otherwise **all right** (“The last check … found no errors or warnings.”). Information does not change the state.

Until a check has run, the row is all right with the text “The archive check has not run yet.” A new installation is
therefore all right, and `contexico:install` never stops because of the Archive row.

Contexico remembers the last 30 checks and deletes older ones at the end of every check. It stores at most 1,000 findings
from one check. Errors take precedence: when the list is full, a new error replaces the oldest warning. The counts are
always complete, and System status then says “1,000 findings stored of N.”

### Nightly archive check

- **When:** by default it is **switched on**, every night at **03:30 in the time zone of the server**. The zone is read
  from the operating system (`/etc/timezone`, otherwise the link `/etc/localtime`), otherwise UTC applies. The time is
  always shown with the zone, e.g. “03:30 (Europe/Prague)”. In Western and Central Europe and in the USA, the clocks change
  at 03:00 at the latest when daylight saving time starts or ends, so 03:30 occurs there exactly once every day. In Eastern
  Europe (e.g. Europe/Helsinki, Europe/Athens, Europe/Kyiv) they change between 03:00 and 04:00. In general: when the
  chosen time does not exist on the day of the spring change, the check starts an hour later (e.g. at 04:30 in Helsinki).
  When it occurs twice (the autumn change), the check starts only once, after the clocks have been put back. It therefore
  never runs twice and is never left out.
- **What it needs:** a running scheduler and an attachment worker ([Queue and scheduler](#queue-and-scheduler)). When the
  attachment worker is not running, the check waits in the queue (“waiting in the attachment queue”) and after 10 minutes
  System status warns “The attachment queue is stuck”.
- **What it does:** the whole light check (files, orphans, thumbnails, originals, text) and content verification of the
  files verified longest ago. **Automatic** verifies 1/30 of the size of the archive per night, at least 2 GB (rounded up
  to whole GB), so it goes through the whole archive about once a month. A file with an error is verified again the very
  next night, as the first one.
- **How it runs:** in short batches of about 60 s in the attachment queue. There is never more than one batch waiting in
  the queue. A new attachment therefore waits for one batch at most; the text and thumbnail of one attachment together for
  two at most (about 2 minutes).
- **If the server was not running at the chosen time**, or another check was running, the nightly check starts later, but
  only within 3 hours of the chosen time, even past midnight (e.g. 23:00 → 02:00 at the latest). At most one attempt is
  made per night. When the nightly check fails, the next one comes the following night and the Archive row shows a warning.
- **Speed:** content verification loads the processor (SHA-256 in PHP). As a guide, on a small server with 4 threads it is
  about 75 MB/s: 2 GB in just under half a minute, 1 TB in about 4 hours.

**Settings:** Administration → Settings → **Nightly archive check** (below Services at startup):

- **Run the nightly check** — a check that is switched off does not run at night; you can still start it by hand.
- **Start time** — HH:MM in the time zone of the server, which the panel shows.
- **Content to verify per night** — **Automatic (by the archive: N GB)**, or **Fixed** 1–1000 GB per night.

The choice is saved as soon as you change it, and every change is in the audit (the previous and the new value). The values
are in the `settings` table (`archive_check.enabled`, `archive_check.time`, `archive_check.limit_gb`; without a row the
default applies). Nothing is configured in `.env`.

### Archive check in System status

Administration → **System status** has the section **Archive check** after the Queues section. Only an administrator sees
it.

- **Last check:** the time, the kind (regular or full), who started it (nightly, started by an administrator, from the
  terminal), how long it took and how many files had their content verified.
- **Check in progress:** the progress of a running check; the page refreshes it by itself while the check runs.
- **Next nightly check:** the time with the zone of the server, or “The nightly check is switched off.”, and the link
  **Settings of the nightly check**.
- **Summary by rows:** Attachment files, Thumbnails, Orphan files (only the number and size, never a list), Originals in
  the incoming archive and Search text (the current number of stuck and unprocessed texts with a link to Indexing). When
  a part was not checked, the row says so (e.g. “Thumbnails are switched off and were not checked.”).
- **Findings (errors and warnings):** the kind, the severity, the attachment or item with a link to the document or Inbox
  item, and the stored and actual size. 50 per page. Information appears only in the counts.
- **Run a full check:** after confirmation it puts on the attachment queue a check that verifies the content of all files.
  New attachments are still processed between its batches. When a check is already running, the page says “An archive check
  is already running. Please wait until it finishes.”
- **Add missing thumbnails:** after confirmation it puts on the attachment queue the thumbnails of active attachments and
  unfiled items of the types PDF, PNG and JPEG that have no thumbnail or whose thumbnail image is missing. At most 500 per
  click (“Thumbnails queued: N, remaining: M.”). When jobs are waiting in the attachment queue, it queues nothing and asks
  you to wait; the next click thus takes another 500, and new attachments do not wait behind thousands of thumbnails. When
  thumbnails are switched off, it says so.

While a check is running, both buttons are unavailable. Starting a check and queuing thumbnails are in the audit (only the
kind and the number). `GET /api/admin/archive-check` returns the same data to the administrator; in System status the
section is not loaded through `/api/admin/system-status`, which carries only a summary in the key `archive`.

### Stuck texts and missing files in Indexing

Since 0.29 Administration → **Indexing** has the block **Stuck and unprocessed** with the counts “attachments N, incoming
items M”:

- A **stuck** text has been in processing for more than an hour, or has waited for more than an hour in a queue where nothing
  else waits. A waiting batch of the archive check does not count. In a large batch attachments wait legitimately, so they
  are not reported then.
- **Unprocessed** is an active attachment or a new Inbox item of a type with text that has no record of its text.
- Processed, failed (they have their own list), skipped and removed attachments are never reported.

The button **Requeue stuck and unprocessed attachments** (with confirmation) returns them to the attachment queue. It takes
at most 500 per click; the rest is shown as “N remaining; click again once the attachment queue has finished.” The same in
the terminal without a cap: `php artisan contexico:index-files --stuck` (cannot be combined with other options of the
command). Running it repeatedly duplicates nothing.

- After the new text, an Inbox item gets an ordinary classification suggestion, as after an import. With a suggestion
  module (e.g. the AI module), the module is asked too ([Where the data goes](#where-the-data-goes)). The item is not
  assigned to anyone.
- The repair releases the safeguard against double processing only for the attachments it is queuing at that moment. After
  a manual intervention in the queue (`queue:clear`, deleting a row of the `jobs` table), that safeguard used to silently
  discard every new queuing of the same attachment for up to 24 hours. Never delete locks in bulk:
  `php artisan cache:clear --locks` also deletes the safeguards of the scheduler.

**A file is missing from the storage:** the text of an attachment or Inbox item whose file is missing ends right at the
first attempt with the error “the file is missing from the storage” (`file_missing`; previously “unexpected error” after
three attempts). In the list of failed attachments it has the link **Archive check**. “Retry failed” and
`php artisan contexico:index-files` skip such attachments as long as the file is missing. When there is nothing else left
to retry, the button is inactive and its hint says why. After the file is restored from a backup,
`php artisan contexico:index-files --missing` queues them; the command prints how many attachments without a file it still
skipped. A single attachment can also be processed with the **Process again** button in the document detail.

### Check from the terminal

The command `contexico:archive-check` uses the same check as the nightly run and stores the result in the same way (in
System status “from the terminal”). It runs directly in the terminal, not in the queue. Run it as the user of the web
server and the queue (here `www-data`): root can read even files that the application cannot, and the check would not show
a permission error.

```bash
sudo -u www-data php artisan contexico:archive-check                  # light check + content up to the nightly amount
sudo -u www-data php artisan contexico:archive-check --full           # verifies the content of all files
sudo -u www-data php artisan contexico:archive-check --limit=0        # without content verification (fast)
sudo -u www-data php artisan contexico:archive-check --limit=0 --list-orphans   # also prints the orphan files
```

| Option | What it does |
|---|---|
| no options | a light check and content verification of the files verified longest ago, up to the nightly amount from Settings |
| `--full` | verifies the content of all files |
| `--limit=N` | verifies the content of at most N GB; `0` = without content verification; cannot be combined with `--full` |
| `--list-orphans` | additionally prints the orphan files: key, size and age in hours; only to the terminal |
| `--quarantine` | moves orphan files to quarantine instead of running a check ([below](#quarantine-of-orphan-files)); cannot be combined with `--full`, `--limit` or `--list-orphans` |
| `--max=N` | only with `--quarantine`: moves at most N files (default 1,000) |
| `--background` | only for the nightly schedule: puts a light check on the attachment queue and ends immediately |

Exit codes:

- **0** — the check finished without an error (warnings and information do not change the code), or the quarantine was
  carried out;
- **1** — the check found an error or failed, the options cannot be combined, or the storage is unavailable during
  quarantine;
- **2** — another check is already running (“An archive check is already running (no. N). Wait until it finishes.”).

At the end it prints the counts by kind and severity and the line “Errors: N, warnings: M.” A full check of a large archive
takes hours ([Speed](#nightly-archive-check)). Run it in `screen` or `tmux`, or with the button in System status.
Interrupting it (Ctrl+C) ends the check as unfinished.

### Quarantine of orphan files

`php artisan contexico:archive-check --quarantine` moves orphan files older than an hour to
`_quarantine/YYYY-MM-DD/<key>` inside the attachment storage. The date is always in UTC, not in the zone of the server, and
may differ by a day from the local date. For example, in Prague a quarantine started at 00:30 still has yesterday's date in
its name. To put files back or delete them, use the directory that the command printed.

- Moving on the same disk is a rename, no data is copied. Nothing is deleted and the database does not change.
- At most **1,000 files** per run, a different number only with the option `--max=N`. The output says how many it moved,
  how many it skipped and how many orphan files are still left. Only the counts go to the log.
- Just before every move it verifies again that nothing refers to the file (neither a removed attachment nor an Inbox item
  in any state) and that it is older than an hour. Otherwise it leaves the file in place.
- The check does not list the quarantine and the application never deletes it. Only the administrator deletes it. Until
  then it is in every backup of attachments.
- Thumbnail images do not go to quarantine (orphan images are only information). Quarantine cannot be started from the web.

**Procedure:**

1. **Back up** the database and the attachments ([How to back up](#how-to-back-up)).
2. **What is orphaned:** `sudo -u www-data php artisan contexico:archive-check --limit=0 --list-orphans`. Be careful after
   restoring an older database to newer files: the files of attachments uploaded after the database backup are then orphans
   too. They belong to documents that the database does not know; decide what to do with them before you move them.
3. **A trial on three files:** `sudo -u www-data php artisan contexico:archive-check --quarantine --max=3`.
   The files are in `_quarantine/YYYY-MM-DD/`, a few documents can be downloaded and the check `--limit=0` shows 3 fewer
   orphan files.
4. **The rest:** `--quarantine` (1,000 at a time), or once with `--max=N` above the number of orphan files.
5. **Check:** `contexico:archive-check --limit=0` without orphan files and without errors; open a few documents.
6. **Deletion:** once you are sure (e.g. after a week without problems), delete the quarantine by hand, for example
   `rm -r /var/www/contexico/storage/app/documents/_quarantine/YYYY-MM-DD`. Backups made earlier still contain it.

**Putting files back from quarantine** means moving them back by hand. The file thereby gets its original key:

```bash
cd /var/www/contexico/storage/app/documents                       # root of the attachment storage (DOCUMENTS_STORAGE_ROOT)
sudo -u www-data mv -n _quarantine/YYYY-MM-DD/ab/<file> ab/       # one file back
sudo -u www-data cp -a -n _quarantine/YYYY-MM-DD/. .              # a whole day back as a copy
```

`-n` never overwrites an existing file. After copying a whole day and running the check `--limit=0`, delete the copied day
from the quarantine.

### What to do when the check finds something

- **File missing** or **Attachment storage unavailable:** the file is either really missing or the application process does
  not see it. Proceed in this order:
  1. Is the storage disk connected (`findmnt`, `df -h`) and does `DOCUMENTS_STORAGE_ROOT` in `.env` point to the right
     place? After changing `.env` run `php artisan config:cache` and `php artisan queue:restart`.
  2. Do the storage root and its subdirectories belong to the user that the web and the queue run as, and does that user
     have read and enter permissions (r+x) on them? Typically, after a backup is restored as root, the owner is root:

     ```bash
     sudo chown -R www-data:www-data /var/www/contexico/storage/app/documents
     sudo find /var/www/contexico/storage/app/documents -type d -exec chmod u+rwx {} +
     sudo find /var/www/contexico/storage/app/documents -type f -exec chmod u+rw {} +
     ```

  3. Only then restore the missing files from a backup. A copy without overwriting existing files, and then the owner as in
     point 2:

     ```bash
     mkdir /tmp/restore && tar xzf contexico-files-YYYY-MM-DD.tar.gz -C /tmp/restore
     sudo cp -a -n /tmp/restore/storage/app/documents/. /var/www/contexico/storage/app/documents/
     ```

  4. Run the check again (`--full`, or Run a full check). The finding disappears when the file is in order. Texts that
     meanwhile ended with the error “the file is missing from the storage” are queued by
     `php artisan contexico:index-files --missing`.
- **Different file size** or **Different file content:** the file is damaged (a truncated write after a crash, a faulty
  disk, a manual change). The application does not repair it. Restore it from a backup made before the damage. You can find
  the key of the file in the database by the document number from the address of the document detail:
  `SELECT id, original_name, storage_key, size, sha256 FROM document_files WHERE document_id = <number>;`. The restored file
  must have the same `sha256sum` as the column `sha256`. Then run a full check.
- **File cannot be read:** the file exists, but the application process is not allowed to read it. Correct the owner and
  the permissions (point 2).
- **Orphan files:** first `--list-orphans`, then [quarantine](#quarantine-of-orphan-files). Common causes: restoring
  a backup with files newer than the database, manual copies into the storage, an upload interrupted between writing the
  file and the record, or tests (`composer quality`) run against this instance before 0.29.
- **Thumbnail image missing:** the Add missing thumbnails button, for thousands of files `php artisan contexico:thumbnails
  --missing`. Typically after a restore without the thumbnail directory.
- **Original in the incoming archive missing or different** or **Incoming archive unavailable:** the valid copy is in the
  attachment storage and is checked separately. Check that `INBOX_PROCESSED_PATH` is connected and readable. If necessary,
  put the original back from a backup of the inbox archive. Findings cannot be hidden; the warning disappears once the
  original is in order.
- **Stuck or unprocessed text:** Indexing → **Requeue stuck and unprocessed attachments**
  ([above](#stuck-texts-and-missing-files-in-indexing)).
- **The last archive check did not finish:** the check was interrupted by a restart, a crash or Ctrl+C, or one of its
  batches failed. Look at the Queues section and the log in `storage/logs`. The next check comes the following night, or
  start it with the button.

## Import from email

Since version 0.30 Contexico takes attachments from mailboxes on its own. In **Administration → Import**, section
**Mailboxes**, the administrator adds a mailbox (for example `invoices@example.test`). Attachments of new messages in
the watched folder then appear in the Inbox on their own, with the sender and the subject, and the
[classification rules](#classification-rules-and-rules-for-field-values) can file them by these.

- Sign-in method **Password** — a password or an app password (Gmail, the Czech provider Seznam, your own mail
  server) — or, since 0.33, **Microsoft 365** — sign-in at Microsoft without a password in Contexico and without
  PowerShell, for a shared mailbox too ([Microsoft 365 and Exchange Online](#microsoft-365-and-exchange-online)).
- **Nothing is deleted in the mailbox and Contexico sends nothing.** It reads messages without marking them as read.
  A message that gave an item is only moved to a folder, or marked as read.
- It needs neither a watched folder nor a variable in `.env`. Mailboxes are switched on only in Administration, and an
  installation may use email alone.
- Fetching is done by the scheduler every minute (command `contexico:mail-fetch`), not by the queue. Without a running
  scheduler nothing is fetched ([Queue and scheduler](#queue-and-scheduler)).

### What is taken over and what is not

**Which messages:**

- Every message that the server delivered to the watched folder from the day **the mailbox was added minus 7 days**,
  read or unread. What counts is the date of delivery to the server, not the date in the message header.
- The cut-off date is fixed. Editing the mailbox does not change it and it does not move with time.
- Each message is taken **only once**. Contexico keeps a record of every message, so it does not duplicate one even
  after a crash in the middle of a fetch. After a server outage, or after the mailbox was switched off, it catches up on
  everything that has arrived in the meantime, back to the fixed cut-off date.
- One folder per mailbox can be watched (`INBOX` by default, the folder for incoming mail).

**Which parts of a message:**

- **An attachment** is a part with a file name (an attached file, or an inline part with a name), or a part marked as
  an attachment, even without a name. A part without a name is called `priloha-<n>` (Czech for “attachment”) with the
  extension of its type. Names with accented characters are also decoded in the notations of RFC 2047 and RFC 2231.
- **Left out silently**, without an item:
  - the message text (a part without a file name that is not marked as an attachment);
  - a logo in the signature, that is, an inline image that the HTML of the same message refers to with `cid:`;
  - a calendar invitation (`text/calendar`, `application/ics`);
  - an electronic signature (S/MIME `smime.p7s`, PGP);
  - a contact card (`text/vcard`, `text/x-vcard`).
- A message without a usable attachment **stays in the mailbox unchanged**, unread if it was unread. Later runs do not
  examine it again and it does not count towards the message limit.
- **A message forwarded as an attachment** (`message/rfc822`): its attachments are taken, nested at most ten times.
  - The sender and the subject are taken from the message the attachment lies directly in. For an invoice that a
    colleague forwards as an attachment, the sender is therefore the supplier (`invoices@acme.example`) and the subject
    is the subject of the supplier's message.
  - The item detail also shows “Forwarded by: colleague@example.test”, that is, the sender of the delivered message.
  - A message forwarded in the body (the usual “Forward” in Outlook and Gmail) has the colleague as its sender.
    Contexico does not read addresses from the text of the body.
- **Archives (ZIP) are not unpacked.** A ZIP gives a failed item “File type not allowed”. So does an encrypted S/MIME
  message.
- An `.eml` file in the watched folder and an upload of an `.eml` file are not supported. The message text is not stored
  as a PDF or `.txt`.

**Failed items:**

- An attachment that cannot be accepted (a type that is not allowed or is disguised, too large, empty, damaged) gives
  **a failed item without a file**, with the name of the attachment, the sender and the subject. Like a refused file from
  the watched folder, it is visible under the Error filter in the Inbox, in the Failed items list in Administration →
  Import and in the audit.
- A failed item from email **has neither Retry nor Download** and cannot be discarded (Discard is only for new items).
  The attachment is taken again only when the message is sent or forwarded again.
- Content that has already arrived is marked “Probable duplicate”, as with files from the watched folder; nothing is
  blocked.

### Switching on and Test connection

1. **Administration → Import → Mailboxes → Add mailbox.** Fill in the name, the server, the encryption (the port is
   filled in from it: SSL/TLS 993, STARTTLS 143), the user name (usually the whole address) and the password.
   Instructions for individual providers are below. This procedure applies to the sign-in method Password; a Microsoft
   365 mailbox is connected by signing in at Microsoft instead of with a password
   ([Microsoft 365 and Exchange Online](#microsoft-365-and-exchange-online)).
2. **Test connection** runs at once and takes at most about 20 s (making the connection at most 10 s). It works for an
   unsaved mailbox too.
   - On success it lists “Connected, folders: …” (at most 500 folders). Then pick the watched folder from the list.
   - Otherwise it shows an understandable error ([Mailbox state and errors](#mailbox-state-and-errors)), never text from
     the server.
   - One administrator can test only one mailbox at a time.
   - Every test is recorded in the audit: who, the result and the kind of address (public, local network, this
     computer). The audit contains neither the address nor the name of the server.
3. **Save.** A new mailbox is saved **switched off**. The password is stored encrypted and the field then shows only “The
   password is set.”
4. **Switch on.** A connection test runs before the mailbox is switched on. If it fails, the mailbox stays switched off
   and the administrator sees why. This way the scheduler does not start trying a wrong password every 5 minutes. A large
   provider could block the account for that (not verified).

Further rules for editing:

- A change to a switched-on mailbox that affects the server, the port, the encryption, the user name, the password, the
  watched folder or the local network option is tested again before it is saved. If the test fails, nothing is saved.
- When the server, the port, the encryption or the user name changes, **the password must be typed again**. The stored
  password therefore never goes to another server.
- Saving a mailbox (including Switch on and Switch off) and Test connection count towards the limit
  `USER_SECRETS_PER_MINUTE` (10 per minute per administrator by default).

**Fetch now** (a button on a switched-on mailbox):

- The mailbox is fetched **within a minute**, at the next run of the scheduler, not immediately in the browser.
- The row shows “Fetching…” and then the result. The page asks for it every 5 s for at most 3 minutes.
- If the scheduler is not running, the page says so.
- Fetch now also gives one more chance to actions that have been given up ([What happens to a message after
  processing](#what-happens-to-a-message-after-processing)).

**In the terminal** (as the user of the web server and the scheduler, e.g. `sudo -u www-data`):

- `php artisan contexico:mail-fetch` fetches the switched-on mailboxes that are due.
- `--mailbox=<number>` fetches only this switched-on mailbox, at once.
- Code 0 means that the run took place, even if a mailbox ended with an error (the error is in the state of the
  mailbox). Code 2 means that a fetch is already running, or that the mailbox does not exist, is deleted or switched
  off, or that the option is invalid.
- The output and the log contain only counts and mailbox numbers.

**Switching off and deleting:**

- **Switch off:** nothing is fetched. The password, the message records and the items stay. After switching on,
  everything since the fixed cut-off date is caught up on.
  - Items that were not read completely because of an outage stay “Being taken over”. The mailbox row shows how many
    there are, and the first run after switching on finishes them.
- **Delete** (with confirmation): the mailbox disappears from the list and the password is deleted at once.
  - Items in the Inbox stay, with their sender, subject and the name of the mailbox.
  - Items in progress get the error “The message could no longer be read”, so that they do not stay “Being taken over”
    for ever.
  - A mailbox added again, even under the same name, is a new one with a new cut-off date. It takes the messages that
    stayed in the watched folder (e.g. with the action Mark as read) again and marks them as a probable duplicate.

### What happens to a message after processing

Only a message that gave at least one item, even a failed one, gets the action of the mailbox. A message without a usable
attachment stays unchanged. **Deleting messages is never offered.**

- **Move to a folder** (default):
  - An empty folder to move to means `Contexico/Processed` with the folder delimiter that the server uses (e.g.
    `Contexico.Processed`). Contexico creates it at the first move.
  - Some servers allow personal folders only under `INBOX` and refuse to create it. Contexico then tries once
    `INBOX` + delimiter + `Contexico` + delimiter + `Processed` (e.g. `INBOX.Contexico.Processed`). If that works, it
    uses this folder in later runs too (it recognises it in the folder list and stores nothing). If it does not work,
    the action fails and the mailbox shows the warning “A message could not be moved.”
- **A folder of your choice** is used **exactly as it is written**, including upper and lower case.
  - If the server does not list it, Contexico tries once to create it. It never creates it under another name or with
    the prefix `INBOX`.
  - On a server that distinguishes upper and lower case, “archive” next to “Archive” would become a new folder.
    Therefore pick the folder from the list after Test connection.
  - The folder to move to must not be the watched folder (nor `INBOX` in different upper and lower case). Neither
    saving nor Test connection accepts it, and a run does not carry out the move. A message moved to the watched folder
    would get a new number on the server and Contexico would take it again and again.
- **Mark as read:**
  - It does not need the right to create folders, but the messages stay in the watched folder.
  - Because of the fixed cut-off date, each run then compares more and more messages with the records. The recommended
    action is therefore Move to a folder.
- **A server without the MOVE command** can move a message only by copying it and marking the original for deletion.
  That is deleting, so Contexico does not do it, not even on a server with the UIDPLUS extension.
  - It only marks the message as read, and the mailbox shows the warning “The server cannot move messages; they are only
    marked as read.”
  - The stored choice does not change. As soon as the server announces the MOVE command, Contexico moves messages again.
- **Gmail:** folders are labels. A move probably means a new label and the removal of the Inbox label (not verified).

**When the action fails** (the folder cannot be created, a right is missing):

- The items stay and the message is not duplicated. The mailbox shows the warning “A message could not be moved.”
- The next run tries only the action again, and only while the message lies in the watched folder and the server has not
  renumbered the folder. Otherwise the action could affect an unrelated message.
- An action that repeatedly ends the connection to the server (not an ordinary refusal by the server) is **given up
  after 3 runs**. The warning stays, but the action no longer holds up new messages of the mailbox.
- An action that was given up gets one more chance when you **save a changed mailbox** (e.g. another folder to move to,
  or the action Mark as read) or click **Fetch now**. If the action ends the connection again, it is given up at once.
  New messages are therefore delayed by one run at most.

### Limits

The limits are fixed, without a setting and without `.env`. Only the attachment limit follows
`DOCUMENTS_MAX_FILE_SIZE_KB`. The Mailboxes section lists them in one sentence.

| What | Limit | What happens above it |
|---|---|---|
| Mailbox check | every 5 minutes, mailboxes one after another, the one not fetched for the longest time first | — |
| One run of the scheduler | at most 240 s for all mailboxes | the next run catches up on the rest |
| New messages per run | at most 50 per mailbox; messages already known do not count | the rest comes in the next runs |
| Attachment | as for uploads (`DOCUMENTS_MAX_FILE_SIZE_KB`, 20 MB by default) | failed item “The file is larger than the attachment limit.”, the attachment is not downloaded |
| Message on the server | about 30 MB (attachment limit × 1.4 + 2 MB) | the message is not downloaded; one failed item “The message is larger than the allowed limit…” and the message gets the action of the mailbox; save the attachments from the mail and upload them by hand |
| Attachments of one message | at most 20 | one failed item for the rest, “The message has more than 20 attachments…” |
| Nesting of forwarded messages | at most 10 | a failed item for forwarded messages nested deeper |
| Waiting for a connection | 30 s in a scheduler run, 10 s in Test connection (the whole test at most 20 s) | mailbox error “The server did not answer in time.” or “The server cannot be reached…” |

- **Message size:** attachments are encoded in the mail (base64) and take up about a third more space. The message limit
  is therefore derived from the attachment limit, so that a message with one attachment of up to 20 MB passes.
- **The first connection of a busy mailbox** (hundreds of messages in the 7 days before it was added) can take hours.
  Meanwhile a new invoice waits behind older messages.
- **Memory:** the library holds the whole attachment being downloaded in memory.
  - For a large attachment, the fetch command needs roughly **three times its encoded size** on top. A 20 MB
    attachment has about 27 MB in the mail, so it needs about 100 MB above the usual consumption of the process.
  - The command raises PHP's `memory_limit` by itself for that time (it never lowers it). Allow for this on a server with
    little memory.
  - A server response that would outgrow the process (over three quarters of `memory_limit`, or over 512 MB without a
    limit) ends the connection with the error “The server answered unexpectedly.” instead of crashing the process.

### Mailbox state and errors

The mailbox row in Administration → Import shows:

- the state (On, Off, Error; for a Microsoft 365 mailbox also Not connected and Reconnect needed, see
  [The states Not connected and Reconnect needed](#the-states-not-connected-and-reconnect-needed));
- the last run and its summary “messages N, items N, errors N” (messages that gave an item; new items; failed items);
- the last error with its time, a hint, a warning and the number of items in progress.

An error of the connection, the sign-in or the certificate, or a missing folder, **does not create any item**. The next
run tries again after 5 minutes. The error appears at the mailbox and in System status right after the failed run and
disappears after the first successful one.

| Text at the mailbox | Code | What to do |
|---|---|---|
| The server cannot be reached (no connection could be made). | `connect_failed` | the server name and the port; the firewall of the Contexico server must allow outgoing connections to 993 or 143 (for Microsoft 365 to 443 at `login.microsoftonline.com` and 993 at `outlook.office365.com`) |
| The secure connection failed: the certificate of the server is not valid for its name or not trusted, or the server does not support TLS 1.2. | `tls_failed` | the server name must match the certificate (for an IP address, a certificate for that address); a self-signed certificate and TLS older than 1.2 are not supported and verification cannot be switched off |
| The server refused the user name or the password. | `login_failed` | Gmail wants an app password, Seznam with two-step verification an application password; see also the hint about accented characters below |
| The watched folder does not exist on the server. | `folder_missing` | someone renamed or deleted the folder; run Test connection and pick the folder again |
| Invalid folder: control characters, over 255 characters, or the folder to move to is the watched folder. | `invalid_folder` | correct the folder name |
| This server address is not allowed (e.g. 169.254.x, where a cloud server hands out its credentials). | `blocked_address` | addresses 169.254.x, `fe80::`, 0.x and multicast addresses never work |
| The server address is in the local network or on this computer. If that is right, tick “The server is in the local network or on this computer”. | `blocked_address` | tick the option at the mailbox ([Your own mail server](#your-own-mail-server)) |
| Without encryption only a server on this computer can be used (127.0.0.1, ::1). | `insecure_remote` | choose SSL/TLS or STARTTLS; this is checked at every connection, even if the server name later points elsewhere |
| Enter the password. … | `secret_required` | type the password again when the server, the port, the encryption or the user name changes |
| The stored password cannot be read (the APP_KEY changed). Enter the password again. | `secret_unreadable` | Edit and type the password again; the other mailboxes continue to be fetched ([Restoring from a backup](#restoring-from-a-backup)) |
| The attachment storage is unavailable. | `storage_unavailable` | no failed item is created; the message stays unprocessed and the next run takes it again ([What to do when the check finds something](#what-to-do-when-the-check-finds-something), points 1–2) |
| The server did not answer in time. | `timeout` | a slow or overloaded server; the next run tries again |
| The server answered unexpectedly. | `server_error` | the server refused a command or sent an unintelligible or too large response (see Memory above); the next run tries again |
| The mailbox is not connected to Microsoft 365, or its Microsoft 365 sign-in is no longer valid. Reconnect the mailbox. | `reconnect_required` | only a Microsoft 365 mailbox: Reconnect ([The states Not connected and Reconnect needed](#the-states-not-connected-and-reconnect-needed)); until then Contexico does not fetch the mailbox and sends nothing to Microsoft |
| Microsoft 365 refused access to the mailbox. The signed-in account may not have access to it, or IMAP access is turned off in your organisation. | `ms_access_denied` | the signed-in account has no access to the mailbox from the Mailbox address field (for a shared mailbox the error reads “The account … does not have access to the mailbox …”), or IMAP is turned off for the mailbox or in the organisation ([Shared mailbox](#shared-mailbox)) |

**A Microsoft 365 mailbox** (since 0.33) has its own texts for connection errors, without the advice about a password:
“Microsoft 365 cannot be reached (no connection could be made). Try again later.” (`connect_failed`), “Microsoft 365 did
not answer in time. Try again later.” (`timeout`), “Microsoft 365 answered unexpectedly. Try again later.”
(`server_error`) and “The Microsoft 365 server address resolves to the local network or to this computer. Check the DNS
and proxy settings of the Contexico server.” (`blocked_address`). Errors of the sign-in at Microsoft (consent, app
registration, revoked sign-in) are described in [Connection errors](#connection-errors).

**Hint about a password with accented characters:** when the server refuses the sign-in and the password contains
characters outside ASCII, both Test connection and the mailbox row also show “The password contains accented characters
that some servers do not accept. Use an app password or a password without accents.” The error code stays
`login_failed`. Such a password is saved like any other.

**Warnings at the mailbox:**

- “A message could not be moved.” — the action failed ([What happens to a message after
  processing](#what-happens-to-a-message-after-processing)).
- “The server cannot move messages; they are only marked as read.” — the server does not have the MOVE command.

**A message cannot be read:**

- When the server **refuses** to read the headers, the structure or an attachment of one message, the message waits for
  the next run. Meanwhile the other messages continue to be fetched.
- When reading a message **ends the connection**, the whole run of the mailbox ends with an error (for example “The
  server answered unexpectedly.” or “The server did not answer in time.”). Messages that arrived after it wait behind it
  for at most 3 runs of the mailbox (normally about 15 minutes).
- In both cases, after 3 runs the message gives one failed item “The message could not be read from the server.” and
  gets the action of the mailbox.

**Renumbering of a folder:** the server can renumber the messages in a folder (restoring the server, moving the mail).
Contexico recognises this:

- It compares the messages with the records by Message-ID. It does not take messages again that were already taken; it
  only completes their action if that has not happened yet.
- It takes messages without a Message-ID again and marks them as a probable duplicate.
- For about a day the mailbox row shows the information “The server renumbered the messages in the folder; messages
  without a Message-ID may have been taken again.” System status does not warn because of it.
- Messages from the old numbering that were not read completely are no longer finished: items in progress get the error
  “The message could no longer be read”. If the message is in the new numbering, it is taken again. The same applies when
  the message has disappeared from the folder (someone moved or deleted it).
- **Changing the watched folder** behaves the same way: the new folder has its own numbers and messages are compared by
  Message-ID.

**Changing the server or the account** (server, port, encryption, user name) starts **a new numbering** (epoch) for the
mailbox. This is because the new server may hold an unrelated message under the same number.

- Items in progress get the error “The message could no longer be read” and unfinished actions are not carried out.
- The error and the warning of the old account are cleared at the latest by the first run of the new one.
- Messages that have been in the watched folder since the fixed cut-off date are **compared again**. Those with a
  Message-ID that the mailbox has already taken are not taken again, they only get the action of the mailbox. Those
  without a Message-ID are taken again as a probable duplicate.
- The name of the mailbox, the folder, the action after processing, the local network option and a new password do not
  change the numbering.

**System status and `contexico:doctor`** have a row **Mailboxes** (before the Archive row):

- **Warning** when a switched-on mailbox ended with an error or has a warning (the action failed, a server without MOVE),
  or when the password of a mailbox cannot be read. A switched-on Microsoft 365 mailbox without a valid sign-in
  (Reconnect needed, also after a change of `APP_KEY`) counts as a mailbox with an error at once, even before the next
  run.
- **Never an error:** `contexico:doctor` does not end with code 1 because of a mailbox, and `contexico:install` does not
  stop because of one.
- Without mailboxes the row is fine (“No mailbox.”). System status also shows “Last fetch from mailboxes”.
- The row shows only counts, never mailbox names, servers or addresses. Administration → Import shows which mailbox has a
  problem.
- Since 0.33 the Mailboxes area has two more checks for Microsoft 365, both at most a warning: the redirect URI (only
  when a Microsoft 365 mailbox exists) and the test sign-in addresses
  ([The address of Contexico and https](#the-address-of-contexico-and-https)).

**A card on the Dashboard** (since 0.33, only for administrators): when a switched-on mailbox is not fetching mail, the
Dashboard shows the card **Mailboxes** with the count and the text “Mailbox Invoices is not fetching mail”, or for more
mailboxes “3 mailboxes are not fetching mail”. The card leads to Administration → Import, where the mailbox row says why.
This applies to all mailboxes, with a password and Microsoft 365.

- **At once** for errors that the administrator must solve: Reconnect needed (also a switched-on Microsoft 365 mailbox
  without a sign-in), a refused user name or password, an unreadable password, a missing watched folder and refused
  access to a Microsoft 365 mailbox.
- **After an hour** for the other errors (server cannot be reached, time limit, unexpected response): the card appears
  only when the mailbox has not fetched anything successfully for more than an hour. A single temporary failure does not
  show the card. A mailbox that has never fetched anything yet shows the card at the first error.
- Fetching runs every 5 minutes, so a lost sign-in at Microsoft appears on the Dashboard within 5 minutes at the latest.
  The same applies to a password or a sign-in that cannot be read after a change of `APP_KEY`: the card only after the
  next run, System status at once.
- A switched-off mailbox does not show the card. Other users do not see the card and do not receive the information about
  mailboxes.
- Contexico does not send email alerts about mailbox errors.

### Privacy of mailboxes

- **The connection goes only to the server that the administrator entered** (for Microsoft 365 to Microsoft's fixed
  server), always encrypted (SSL/TLS, or STARTTLS; TLS 1.2 and higher) with a verified certificate. Certificate
  verification cannot be switched off. Without encryption only to this computer (127.0.0.1, `::1`).
- A server in the local network or on this computer only with the option ticked at the mailbox. Addresses 169.254.x (on
  cloud servers this is where their credentials are), `fe80::`, 0.x and multicast addresses never.
- The rules are checked **at every connection**, not only when saving. If the server name later pointed elsewhere, the
  password would not leave unencrypted. `MODULES_ALLOW_PRIVATE_NETWORK` does not apply to mailboxes.
- **The password** is encrypted in the database with `APP_KEY`. It is never shown again and is never in the log, the
  audit, an API response or the text of an error.
- **A Microsoft 365 mailbox** (since 0.33) connects only to Microsoft's fixed addresses: `login.microsoftonline.com`
  (HTTPS, sign-in and token refresh) and `outlook.office365.com` (993, SSL/TLS). Contexico never sees the password of the
  Microsoft account. The refresh token is encrypted with `APP_KEY` like a password and is never in an API response, the
  log, the audit, the cache or the session. Contexico keeps the access token only in memory, for one fetch or one test.
  Only administrators see the name of the signed-in account, on the Import page; the audit of a connection contains only
  the result and the error code.
- **The sender, the subject and the mailbox** are personal data of third parties. They are visible to whoever sees the
  item: administrators see all of them, others only for the items assigned to them. They are shown only as text.
  - The external API (modules, including the AI module) receives only the kind of source (`source.kind`: `folder` or
    `mail`), never the address or the subject ([`modules.md`](modules.md)). Webhooks do not change.
  - The audit, the log and System status contain only mailbox numbers, codes and counts.
  - Filing an item does not transfer the sender or the subject to the document.
- Contexico sends nothing by email and deletes nothing in the mailbox.

### A dedicated mailbox against spam

- **Recommendation:** set up a **dedicated mailbox** for documents (e.g. `invoices@example.test`) and switch on the spam
  filter at the mail provider.
- Why: failed items from email cannot be discarded. Spam with ZIP or EXE attachments would collect many failed items in
  the Inbox.
- The Failed items list on the Import page shows only the 50 newest, with a Source column (the watched folder or the name
  of the mailbox).
- A forged sender affects only the classification suggestion; it never files anything by itself. The rules look for
  expressions with an at sign only in the sender's address.
- **Always write a domain in the rules with the at sign** (`@acme.example`). Without it, the expression also finds the
  unrelated domains `evil.acme.example` and `acme.example.evil.test`
  ([Classification rules](#classification-rules-and-rules-for-field-values)).

### Gmail

- Server `imap.gmail.com`, encryption SSL/TLS, port 993, the user name is the whole address.
- The normal password of a Google account does not work. Google switched off access for less secure apps on
  14 March 2025.
- Use an **app password**. It is available only with 2-Step Verification on: in the Google account settings (Security)
  switch on 2-Step Verification, create an app password and paste it into the Password field.
- In Google Workspace the administrator of the organisation can forbid app passwords.
- Contexico does not support sign-in with Google OAuth.

### Seznam

- Server `imap.seznam.cz`, encryption SSL/TLS, port 993, the user name is the whole address.
- With two-step verification on, create a separate **application password** in the Seznam account settings and paste it
  into the Password field.
- Whether access for mail programs (IMAP) must be allowed separately in the mailbox settings is not verified. If signing
  in with the correct password fails, check this.

### Your own mail server

- **Encryption:** SSL/TLS (993) or STARTTLS (143) with a valid certificate that the Contexico server trusts (e.g. Let's
  Encrypt).
  - The certificate is verified against the server name as it was entered. For an IP address, against the address.
  - A self-signed certificate is not supported and verification cannot be switched off.
  - TLS older than 1.2 is not accepted, not even with STARTTLS.
- **Dovecot on the same machine:**
  - Server `127.0.0.1` (or `::1`), encryption “No encryption (this computer only)”, port 143.
  - The option “The server is in the local network or on this computer” ticked.
  - Without encryption only this computer can be connected. Any other address ends with the error “Without encryption only
    a server on this computer can be used…”.
- **A server in the local network** (10.x, 172.16–31.x, 192.168.x, shared addresses 100.64–127.x such as Tailscale, and
  `fc00::/7`) only with the option ticked at the mailbox and always encrypted.
  - The option belongs to each mailbox separately; it is off by default.
  - It prevents a stolen administrator account from using Test connection to probe the internal network of the company or
    the services on the server itself.
- **Folders:** Contexico takes the folder delimiter (`/` or `.`) from the server. Servers with personal folders only under
  `INBOX` get the default `INBOX.Contexico.Processed` ([What happens to a message after
  processing](#what-happens-to-a-message-after-processing)).
- **A server without the MOVE command** only marks messages as read; nothing is marked for deletion.

### Microsoft 365 and Exchange Online

Since version 0.33 a Microsoft 365 mailbox (Exchange Online, business Outlook) can be connected by **signing in at
Microsoft**, without PowerShell and without a password in Contexico. Microsoft has switched off password sign-in for IMAP
in Exchange Online, so a Microsoft 365 mailbox is connected differently from the others:

1. The administrator registers an application in Microsoft Entra once (on the web). One registration is enough for all
   mailboxes of the organisation.
2. In the mailbox form they choose the sign-in method Microsoft 365, fill in the application ID and the directory ID and
   click **Save and connect**.
3. They sign in at Microsoft. The browser returns to Contexico on its own, Contexico stores the sign-in (a refresh token)
   encrypted, tests the connection and switches the mailbox on.

Fetching, the watched folder, the action after processing, Fetch now, the message records, the rules and the limits work
the same as for a mailbox with a password.

- The server is fixed: `outlook.office365.com`, port 993, SSL/TLS. The form does not show the server, the encryption, the
  port, the local network option or the password.
- Contexico reads the mail **on behalf of the account that signed in at Microsoft** (delegated permission
  `IMAP.AccessAsUser.All`). It never sees the password of the account.
- Before every fetch (roughly every 5 minutes) and before every Test connection, Contexico uses the stored sign-in to
  request a new access token from `login.microsoftonline.com`. The access token is valid for about an hour and Contexico
  does not store it anywhere. Microsoft usually issues a new refresh token at the same time, and Contexico stores it in
  place of the old one.
- It is your organisation's own registration. Contexico has no shared application registered at Microsoft and needs
  neither a client secret nor a certificate.
- **Verification:** the steps at Microsoft were verified with a trial Microsoft 365 (Business Basic, December 2026) using
  a separate helper script: a registration with the redirect URI https and `http://localhost:8000`, sign-in with the
  directory ID and with the domain, token refresh, IMAP (folders, download, creating a folder, moving, marking as read),
  a shared mailbox with Full Access, a revoked sign-in, a password change and the errors AADSTS50011 and AADSTS700016.
  Contexico itself was tried against a test server that imitates Microsoft, and with a trial Microsoft 365: connecting
  an own and a shared mailbox, fetching overnight and after 17 hours, a password change and Reconnect. Not verified are
  consent without the permission added manually, consent on behalf of the organisation given only on the consent screen,
  missing admin consent (AADSTS65001, 90094), a different platform of the registration (AADSTS7000218, 9002327), an
  existing mailbox without access, the redirect URI `http://127.0.0.1` or `http://[::1]`, and the policies of other
  organisations (Conditional Access, IMAP turned off).

Connecting as a registered application with a setup in PowerShell (version 0.30) was removed in version 0.31 ([Updating
to 0.31](#updating-to-031)) and is not coming back.

#### What you need

- A Microsoft 365 administrator account that may register applications and grant admin consent in Microsoft Entra (in the
  trial, a global administrator).
- Contexico at an `https://…` address according to `APP_URL`, or `http` only on this computer (`localhost` is verified;
  the portal may not accept `127.0.0.1` and `[::1]`) —
  [The address of Contexico and https](#the-address-of-contexico-and-https).
- Outgoing connections from the Contexico server to `login.microsoftonline.com` (443) and `outlook.office365.com` (993) —
  [Privacy and outgoing communication](#privacy-and-outgoing-communication).
- A running scheduler ([Queue and scheduler](#queue-and-scheduler)).
- A mailbox with IMAP access turned on. In the trial Microsoft 365, IMAP was on without any changes. The organisation can
  turn it off for a mailbox or by a policy.

#### Registering the application in Microsoft Entra

The portal may be shown in another language and Microsoft renames items from time to time. The steps below therefore use
the English names.

1. Open the Microsoft Entra admin center (`https://entra.microsoft.com`) → Applications → App registrations → New
   registration.
2. The name, e.g. “Contexico”. Supported account types: **Accounts in this organizational directory only (Single
   tenant)**. Do not fill in the redirect URI yet. → Register.
3. **Redirect URI:** in the registration → Authentication → add the platform **Mobile and desktop applications** and, as a
   custom redirect URI, paste the **Redirect URI** copied from the mailbox form in Contexico (the Copy button, see the
   next section). → Save or Configure.
   - The form shows it at once, even before the mailbox is saved. It looks like
     `https://dms.example.org/inbox/import/microsoft` (the `APP_URL` address and `/inbox/import/microsoft`).
   - The address belongs **only under Mobile and desktop applications**, not under Web or Single-page application (SPA).
     Otherwise the return ends with the error “The Microsoft Entra app registration uses a different platform…” (not
     verified, see [Connection errors](#connection-errors)).
   - The address must match exactly: protocol, name, port, no slash at the end. A registration can have several addresses,
     e.g. for a production and a trial instance.
4. **Permission:** API permissions → Add a permission → APIs my organization uses → **Office 365 Exchange Online** →
   Delegated permissions → IMAP → **IMAP.AccessAsUser.All** → Add permissions. Keep the permission `User.Read` (Microsoft
   Graph), which the registration received by itself.
5. **Admin consent:** in the same place **Grant admin consent for …** (the name of your organisation) → Yes. The Status
   column then shows “Granted for …” (the name of your organisation). The consent applies to the whole organisation, and
   the consent screen then normally does not appear at sign-in.
6. On the **Overview** page of the registration, note down the **Application (client) ID** and the **Directory (tenant)
   ID**. Instead of the directory ID you can also use the domain of the organisation, e.g.
   `company.onmicrosoft.com` (verified).

Do not create a client secret (Certificates & secrets): Contexico signs in as a public client with PKCE, without a secret.
Leave the other settings of the registration at their defaults.

#### A Microsoft 365 mailbox in Contexico

1. **Administration → Import → Mailboxes → Add mailbox.** Fill in the Name and choose **Microsoft 365** as the **Sign-in
   method**.
2. The form hides the server, the encryption, the port, the local network option and the password, and shows:
   - **Application (client) ID** in the form `00000000-0000-0000-0000-000000000000`;
   - **Directory (tenant) ID** in the same form, or the domain of the organisation (`company.onmicrosoft.com`). The
     values `common`, `organizations` and `consumers` cannot be used — the registration is only for your organisation;
   - **Mailbox address (optional)**: if the field is empty, Contexico fills in the account that signs in after
     connecting. For a shared mailbox enter its address ([Shared mailbox](#shared-mailbox));
   - **Redirect URI**, read-only, with a **Copy** button (“Copied.”). Enter it in the registration (previous section,
     point 3);
   - short instructions in three steps with a link to this chapter.

   The watched folder and the action after processing are the same as for a mailbox with a password.
3. For another Microsoft 365 mailbox the form **prefills** the application ID and the directory ID from the most recently
   added Microsoft 365 mailbox. The same registration is enough for all mailboxes of the organisation.
4. Click **Save and connect**. Contexico saves the mailbox (switched off) and goes to the sign-in at Microsoft
   (“Redirecting to the Microsoft 365 sign-in…”). If this step fails, the mailbox stays saved: “The mailbox is saved and
   switched off. Click Connect to sign in to Microsoft 365.”

#### Signing in at Microsoft and switching on

1. Microsoft offers a choice of accounts. Sign in with the account whose mailbox you want to fetch, or with an account
   that has access to the shared mailbox. You enter the password and any two-step verification only at Microsoft.
2. If Microsoft shows the consent screen (“Permissions requested”), it lists reading and writing mail, permanent access
   and the basic profile. The notice **“This application is not published by Microsoft”** is fine: this is your
   organisation's registration from the previous section, not a foreign application. With the admin consent from point 5
   of the registration, this screen normally does not appear. According to the Microsoft documentation, an administrator
   can also use it instead of point 5: they tick “Consent on behalf of your organization” and accept (not verified; the
   consent in the registration according to point 5 is verified).
3. The browser returns on its own to the page **Connecting to Microsoft 365** (“Connecting the mailbox to Microsoft
   365…”) and right after that to Administration → Import. Contexico stores the sign-in, tests the connection and, after
   a successful test, switches the mailbox on: “Connected as jan.novak@example.test. The mailbox is switched on.”
   Completing this takes at most 30 s.
   - If the test fails or does not finish in time, the mailbox stays connected but switched off: “Connected as …, but the
     mailbox remains switched off: …” with the reason. Fix the cause and click **Switch on** (a test runs as for every
     mailbox).
   - At most 10 minutes may pass between clicking to connect and the return, and the return must arrive in the same
     browser.
4. The first fetch takes place at the next run of the scheduler, usually within a minute.

The mailbox row shows “Microsoft 365 · mailbox address” and “Connected as …”. Further rules:

- **Connect** (the mailbox has not been connected yet) and **Reconnect** are buttons in the mailbox row. A switched-on
  mailbox stays switched on after a new connection.
- **Switch on** and **Test connection** are available only for a connected mailbox. For Microsoft 365, Test connection
  does not work for an unsaved mailbox: it uses the stored sign-in.
- **Changing the application ID, the directory ID or the sign-in method** (in both directions) **disconnects the mailbox
  and switches it off**. The form warns about this before saving, and after saving it says “The change disconnected the
  mailbox. Reconnect it.” Both the stored sign-in and the password are deleted: this way a password is never sent to
  Microsoft and a Microsoft sign-in never to another server. When you change to a password, you must type the password
  again.
- **Changing the mailbox address** does not disconnect the mailbox. However, it starts a new numbering of messages like a
  change of the user name, and a switched-on mailbox is tested before it is saved
  ([Mailbox state and errors](#mailbox-state-and-errors)).
- **Audit:** every attempt to connect records the event `mailbox.connected` (“Microsoft 365 connection of the mailbox …”)
  with the result and, for a failure, with the error code, never with the account or the token. Switching on after the
  connection is recorded as `mailbox.updated` and the automatic test as `mailbox.tested`.
- Saving the mailbox, connecting it and completing the connection count towards the limit `USER_SECRETS_PER_MINUTE` like
  other changes to mailboxes.

#### Shared mailbox

Contexico reads a shared mailbox (e.g. `invoices@example.test`) **on behalf of a person** who has access to it and signs
in.

1. In the Exchange admin center (`https://admin.exchange.microsoft.com`) → Recipients → Mailboxes → the shared mailbox →
   Mailbox delegation → **Read and manage** (Full Access) → add the account that will sign in to Contexico → Save.
2. The access takes effect with a delay: in the trial after about 23 minutes, the portal states up to 60 minutes. Until
   then the test ends with an access error.
3. In the mailbox form fill in **Mailbox address** = the address of the shared mailbox and click Save and connect. At
   Microsoft sign in with **your own** account that has access.
4. The row then shows “Mailbox invoices@example.test, signed in as jan.novak@example.test”. Contexico does not refuse the
   address in advance; the test verifies the access. Without access: “The account jan.novak@example.test does not have
   access to the mailbox invoices@example.test. IMAP access may also be turned off in your organisation.” An address that
   does not exist returns the same (verified), an existing mailbox without access probably too (not verified).

**Who may sign in:** anyone with Full Access to the shared mailbox. When the signed-in person loses access, the mailbox
stops being fetched. If the sign-in was revoked (a blocked account, a password change), the state is Reconnect needed and
the hint adds “If jan.novak@example.test no longer has access, anyone with access to this mailbox can reconnect it.” If
the delegation was removed, fetching ends with the error “The account jan.novak@example.test does not have access to the
mailbox …”. In both cases click **Reconnect** and sign in with another account that has access.

#### The states Not connected and Reconnect needed

Besides the states On, Off and Error, a Microsoft 365 mailbox has two more:

- **Not connected** — the mailbox has not signed in yet, or a change of the application ID, the directory ID or the
  sign-in method disconnected it. Hint: “The mailbox is not connected to Microsoft 365 yet. Click Connect to sign in.”
- **Reconnect needed** — Microsoft refused the stored sign-in, or Contexico cannot read it:
  - “The Microsoft 365 sign-in is no longer valid (for example after a password change, removed access or 90 days without
    use). Reconnect the mailbox.” Causes:
    - a change or reset of the password of the signed-in account (Microsoft returns AADSTS50173, verified);
    - removed access: a blocked account, revoked sessions or a deleted app registration (not verified);
    - long inactivity: Microsoft cancels a sign-in that has not been used for roughly 90 days (according to the Microsoft
      documentation, not verified). A switched-on mailbox signs in every 5 minutes, so this mainly concerns a mailbox
      that has been switched off for a long time.
  - “Contexico cannot read the stored sign-in (APP_KEY has changed). Reconnect the mailbox.” — a restore without the
    original `.env` ([Restoring from a backup](#restoring-from-a-backup)).

Contexico **does not fetch a disconnected mailbox and sends nothing to Microsoft because of it** until the administrator
connects it again with the **Reconnect** button. The mailbox stays switched on and continues fetching after the new
connection; the message records and the fixed cut-off date stay, so nothing is taken twice. The loss of the sign-in is
shown in the mailbox row, in System status, in `contexico:doctor` (Mailboxes row, a warning) and on the Dashboard
([Mailbox state and errors](#mailbox-state-and-errors), the card on the Dashboard).

#### Connection errors

**An error on Microsoft's page, without a return to Contexico.** Microsoft shows some errors on its own page and does not
return to Contexico. The mailbox stays as it was; after fixing the cause, go back to Administration → Import and click
Connect (or Reconnect).

| Code on Microsoft's page | Cause | Fix |
|---|---|---|
| AADSTS50011 | the redirect URI in the registration does not match the address of Contexico (verified) | copy the Redirect URI from the mailbox form and add it to the registration under Mobile and desktop applications; check `APP_URL` (protocol, name, port, no slash at the end) |
| AADSTS700016 | there is no application with this ID in the directory (verified): a typing error in the application ID, or the directory ID of another organisation than the one with the registration | correct the Application (client) ID and the Directory (tenant) ID of the mailbox according to the Overview page of the registration (Edit; the change disconnects the mailbox) and click Connect |

**An error after the return to Contexico.** Administration → Import shows the other errors above the list of mailboxes, in
an understandable text, never in Microsoft's text. If available, it adds “Error code for support: AADSTS…” and the
**Reconnect** button.

| Text in Contexico | Code | When and what to do |
|---|---|---|
| The Microsoft 365 sign-in was cancelled. | `ms_cancelled` | Cancel on the consent screen (AADSTS65004, verified) or access denied; Reconnect |
| The application does not have admin consent from your organisation. When signing in, choose to consent on behalf of your organisation, or ask a Microsoft 365 administrator to grant admin consent. | `ms_consent_required` | AADSTS65001 or 90094 (not verified): the registration has no admin consent (point 5 of the registration) and the organisation does not allow users to consent to applications themselves. It can also appear during a fetch when someone has removed the consent |
| The redirect URI in the Microsoft Entra app registration does not match Contexico’s address. Copy the redirect URI from the mailbox form. | `ms_redirect_mismatch` | AADSTS50011 or 500113, when Microsoft exceptionally redirects back; fix as in the table above |
| Microsoft could not find the application or the directory. Check the Application (client) ID and the Directory (tenant) ID. | `ms_app_not_found` | AADSTS700016 or 90002, when Microsoft exceptionally redirects back; fix as in the table above |
| The Microsoft Entra app registration uses a different platform. Add the redirect URI under the Mobile and desktop applications platform. | `ms_wrong_platform` | AADSTS7000218 (the address is under the Web platform) or 9002327 (Single-page application, SPA), not verified: add the address under Mobile and desktop applications and remove it from Web or SPA |
| The Microsoft 365 sign-in could not be completed. Try connecting the mailbox again. | `ms_sign_in_failed` | another or unknown Microsoft error, also an expired or already used code from the sign-in (once in the trial AADSTS70008 without a known cause, the second attempt passed); Reconnect |
| The Microsoft 365 sign-in is out of date or does not belong to this page. Click Reconnect to try again. | `ms_state_invalid` | a return after more than 10 minutes, in another browser, a second time (the Back button), or another connection was started in the same browser in the meantime; Reconnect |
| Your Contexico session expired in the meantime. Sign in and connect the mailbox again. | `session_expired` | the Contexico session expired during the sign-in at Microsoft; the return page offers a Sign in button (it does not redirect by itself). After signing in, Reconnect |
| The Microsoft 365 mailbox cannot be connected: Contexico’s address in APP_URL does not start with https … | `ms_https_required` | shown in the form at once, Connect sends nothing — [The address of Contexico and https](#the-address-of-contexico-and-https) |
| Microsoft 365 mailboxes can only be connected from … | `ms_wrong_origin` | Contexico is open at another address than `APP_URL`, or `TRUSTED_PROXIES` is missing behind a reverse proxy — [The address of Contexico and https](#the-address-of-contexico-and-https) |

If someone deletes the mailbox or changes its IDs or address during the sign-in at Microsoft, Contexico does not store the
sign-in and shows “Someone deleted this mailbox in the meantime.” or “Someone else changed this mailbox in the meantime,
so nothing was saved. Check its current settings and try again.”

**Policies of the organisation** (not verified, they cannot be tried on a single trial tenant): Conditional Access (e.g.
sign-in only from managed devices or from certain networks), user consent to applications being forbidden, or IMAP turned
off for the mailbox or in the whole organisation can show up as an error on Microsoft's page with an AADSTS code, as
`ms_consent_required`, or only during the test as “Microsoft 365 refused access to the mailbox…”. Pass the AADSTS code on
to the Microsoft 365 administrator.

#### The address of Contexico and https

- **The redirect URI is built only from `APP_URL`** (`APP_URL` + `/inbox/import/microsoft`), never from the address in the
  browser. `APP_URL` must therefore be the address at which users open Contexico. After changing `.env`, run
  `php artisan config:cache` and add the new redirect URI to the registration in Entra. Mailboxes that are already
  connected continue to be fetched; the redirect URI is needed only when connecting.
- **Microsoft accepts only `https`**, or `http` on this computer. Verified are an `https` address and the development
  instance `http://localhost:8000`. Contexico allows `http` with `127.0.0.1` and `[::1]` too (any port), but according to
  the Microsoft documentation the Microsoft Entra portal accepts such a redirect URI only by editing the manifest of the
  registration, not in the platform form (not verified). On this computer, therefore, set `APP_URL` to
  `http://localhost:…` and open Contexico at the same address. Any other `http` address does not work: the form shows at
  once “The Microsoft 365 mailbox cannot be connected: Contexico’s address in APP_URL does not start with https (http is
  allowed only on this computer: localhost, 127.0.0.1, [::1]). Set APP_URL to the https address users open Contexico at;
  the administrator manual explains how in the chapter Microsoft 365 and Exchange Online.” and Connect sends nothing.
- **System status and `contexico:doctor`** watch this as soon as a Microsoft 365 mailbox exists, **even outside production
  mode** (area Mailboxes, at most a warning): when all is well they show “Redirect URI for Microsoft 365: …”, otherwise
  they warn “Microsoft 365 mailboxes cannot be connected: the redirect URI … does not start with https …”.
- **You can connect only from the address set in `APP_URL`.** After the sign-in the browser returns to the redirect URI,
  and only there does it find the Contexico session. At another address (a different server name, `http` instead of
  `https`, an IP address) the form shows “Microsoft 365 mailboxes can only be connected from https://dms.example.org.”
  with the link **Open Contexico at this address**.
- **Behind a reverse proxy** that terminates HTTPS, set `TRUSTED_PROXIES` ([Production settings](#production-settings)).
  Without it Contexico sees the request as `http` and Connect is refused with the message “Microsoft 365 mailboxes can
  only be connected from the address set in APP_URL…” (and the rest of the interface does not work properly either).
- **The access log of the web server** contains the return address `/inbox/import/microsoft?code=…&state=…`. The code can
  be used only once, is valid for only a few minutes, and nobody else can exchange it without the PKCE verification key,
  which only the Contexico session knows. It is therefore not a risk. If you do not want the parameters in the log, you
  can filter them out in the web server. The return page deletes the code from the address bar at once and sends
  `Referrer-Policy: no-referrer` and `Cache-Control: no-store`, and neither the logs nor the audit of Contexico ever
  contain the code.
- **The test sign-in addresses** `MAIL_MS_TEST_AUTHORIZE_URL`, `MAIL_MS_TEST_TOKEN_URL` and `MAIL_MS_TEST_IMAP` belong
  only in the `.env` of a development instance on which the visible scenarios run against the test server. Contexico uses
  them only outside production mode, only on this computer and only for mailboxes whose directory ID ends in `.test`;
  real mailboxes always go to Microsoft. A mailbox with a directory ID ending in `.test` without usable test addresses
  (production mode, addresses not filled in or outside this computer) goes nowhere, not even to Microsoft: connecting,
  Test connection and fetching end with “The Microsoft 365 sign-in could not be completed. Try connecting the mailbox
  again.” (`ms_sign_in_failed`). When the test addresses are set, System status and `contexico:doctor` warn “Microsoft
  365 test sign-in addresses are set …”. On a production instance remove them from `.env`.

#### Deleting a mailbox and revoking access at Microsoft

**Delete** (with confirmation) deletes the mailbox as with a password
([Switching on and Test connection](#switching-on-and-test-connection), Switching off and deleting): the stored sign-in is
deleted from Contexico at once, nothing more is fetched and the items in the Inbox stay. Contexico has no separate
Disconnect button.

**At Microsoft the sign-in does not disappear by itself** — Contexico does not revoke anything at Microsoft. Contexico no
longer uses a deleted sign-in; if you also want to revoke the access at Microsoft, you have these options in Microsoft
Entra and in the Exchange admin center:

- **Remove the consent:** Enterprise applications → the application → Permissions, or Properties → Delete. This applies to
  the whole organisation: all Contexico mailboxes with this registration then need admin consent and a new connection (not
  verified).
- **Delete the registration:** App registrations → the application → Delete. The sign-in of all Contexico mailboxes with
  this application ID stops working (not verified).
- **Revoke the sign-in of one account:** a password change of the account revokes it (verified, AADSTS50173). According to
  the Microsoft documentation, Revoke sessions for the user in Entra revokes it too (not verified), but it also signs the
  account out of other applications.
- **For a shared mailbox** remove Full Access from the signed-in account (Exchange admin center, Mailbox delegation).

The Contexico mailboxes affected by this then end with an error at the next fetch (Reconnect needed, or “The application
does not have admin consent from your organisation…”), and the card on the Dashboard shows this to the administrator.

## Updating

### Update procedure

1. **Back up** the database, the attachments and `.env` ([Backups and restore](#backups-and-restore)).
2. Read `CHANGELOG.md` from your version up to the new one (changes in behaviour, new variables in `.env.example`, steps
   after the update — for example, from 0.14.0 creating the groups in the menu once).
3. New code and dependencies:

   ```bash
   cd /var/www/contexico
   git fetch --tags && git checkout <new-version>
   composer install --no-dev --optimize-autoloader
   ```

4. Database and cache:

   ```bash
   php artisan migrate --force
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   php artisan queue:restart
   ```

   `queue:restart` is necessary: a running `queue:work` otherwise processes jobs with the old code. After updating to
   0.17, run `php artisan contexico:thumbnails --missing` once (thumbnails of older attachments, see [Document
   previews](#document-previews)). After updating to 0.19, compute the company IDs and VAT numbers of existing documents
   once — see [Updating to 0.19](#updating-to-019). After updating to 0.21, copy the new module manifests — see
   [Updating to 0.21](#updating-to-021). After updating to 0.22, assign business partners once to the documents that are
   already in the archive — see [Updating to 0.22](#updating-to-022). When updating to 0.27, install `php8.3-zip`,
   restart PHP-FPM and fill in the text of older Office attachments once — see [Updating to 0.27](#updating-to-027).
   When updating to 0.28, `queue:restart` is not enough: restart the services supervisor, or change the systemd units or
   the supervisor programs (a new attachment worker) — see [Updating to 0.28](#updating-to-028). After updating to 0.29,
   `queue:restart` is enough; the nightly archive check is switched on and starts reading the archive the first night —
   see [Updating to 0.29](#updating-to-029). After updating to 0.30, `queue:restart` is enough; the scheduler must be
   running because it fetches the mailboxes, and from then on `APP_KEY` also protects the mailbox passwords — see
   [Updating to 0.30](#updating-to-030). After updating to 0.31, `queue:restart` is enough (bulk changes run as a new
   queue job); the migration switches off and hides Microsoft 365 mailboxes — see [Updating to 0.31](#updating-to-031).
   After updating to 0.33, `queue:restart` is enough (with the AI module, also restart its `worker` service and copy its
   `manifest.json` to `MODULES_PATH` again); the migration adds columns for Microsoft 365 mailboxes and there is nothing
   to configure, except that connecting a Microsoft 365 mailbox needs `APP_URL` with https, and for the whole text with
   Anthropic you must clear the stored value 12,000 in the field Maximum characters of text for the model — see
   [Updating to 0.33](#updating-to-033). After updating to 0.34, `queue:restart` is enough (with the AI module, also
   restart its `worker` service and copy its `manifest.json` to `MODULES_PATH` again); when an exclusion is set in the
   AI module settings, the AI does not get unclassified Inbox items — see [Updating to 0.34](#updating-to-034).
5. Check: `php artisan contexico:doctor` and Administration → System status.

### Updating to 0.19

Version 0.19.0 reads the company ID (IČO) and VAT number (DIČ) of documents and compares the business partner of linked
documents ([Linking documents](#linking-documents)). The migrations (`php artisan migrate --force`, step 4) add new
tables and columns, but documents that are already in the archive do not have their company ID and VAT number computed
yet. This is a bulk change of derived data (documents, metadata and fields do not change), therefore:

1. **Back up** (step 1 above).
2. Fill in **Our company** in Administration → Settings ([Application settings](#application-settings)) — without it the
   business partner is not compared and the document detail does not show the Business partner row, so there would be
   nothing to compare in the trial in the next step.
3. **Trial on three documents** (an invoice, an order, a contract):

   ```bash
   php artisan contexico:link-documents --all --document=<id> --document=<id> --document=<id>
   ```

   In the detail of these documents, compare the row “Business partner from the document” and the badges under Related
   documents with what the document really states.
4. **The rest of the archive:**

   ```bash
   php artisan contexico:link-documents
   ```

   Without options (`--missing`) it takes the documents that have not been recomputed yet or have no company ID and VAT
   number computed — so after the update, all of them. The numbers, the links and their match check are recomputed too,
   by the same service as the document detail; an automatic link with a different business partner is marked for review.
   The command is idempotent and can be repeated at any time. On the development instance, recomputing all 406 documents
   (`--all`) took 15 s; no link was created or removed, and the only link with a really different business partner was
   marked for review.

AI module: the new functions ([hints of related documents](#linking-documents) and word proposals for a type) come with
its new `manifest.json` in `MODULES_PATH`; Contexico reads it within 5 minutes or after “Refresh list”, and it needs no
new permissions. The hints of related documents are switched off after the update until you switch them on in the module
Settings. If you run Contexico manually with the development server, start it with more processes
(`PHP_CLI_SERVER_WORKERS=2 php artisan serve --no-reload`); otherwise other pages wait during Propose with AI (up to
30 s). The built-in service “Development web server” in [Services at startup](#services-at-startup) has done this on its
own since 0.19.0 — but restart the services supervisor after the update (restart the computer, or end the
`contexico:services` process with the TERM signal and run `php artisan contexico:services`): the supervisor keeps the
settings loaded at its start, so just switching the service off and on is not enough ([Linking
documents](#linking-documents)).

### Updating to 0.21

Version 0.21.0 adds a language switch (Czech and English, [Language](#language)). Existing users see the interface in
the same language as before, they only have a new switch in the top bar:

1. **The migration** (`php artisan migrate --force`, step 4) adds the column `users.locale` — the user's own language
   choice, which may be empty. Existing users have no choice of their own, so they see the interface in the default
   language of the instance. That is `APP_LOCALE` until the administrator changes it in Administration → Settings →
   **Default language**. As after every update, run `php artisan queue:restart` (step 4).
2. **Module manifests:** the English name and description of the built-in modules come with their new `manifest.json` in
   `MODULES_PATH`, for the AI module also the remaining English texts of the settings. The manifest of the reports only
   adds texts and needs no new approval. With an older copy of the AI module manifest (version 0.12 and earlier), the
   new manifest adds permissions and the module will wait for a new approval. The procedure is in the section [Module
   texts in English](#module-texts-in-english). Without a new copy the modules keep working. English texts of the
   settings that the older copy already has are shown in English right after the update; the name, the description and
   the texts that the older copy does not have stay in Czech.
3. **Nothing else changes:** the default language stays `APP_LOCALE` until the administrator changes it, and with it the
   separators in the CSV of the reports ([CSV export](#csv-export)). Stored role names and data are not renamed and
   there is no new variable in `.env`. If you have your own role named like a system role (Správce, Administrator,
   Uživatel, User), we recommend renaming it ([Language](#language)).

### Updating to 0.22

Version 0.22.0 adds [Business partners](#business-partners) — a register of companies by the company ID (IČO), VAT
number (DIČ) and EU VAT number that documents state — and reads new foreign labels (EIN, ABN, Company Number, USt-IdNr.
and others). The migrations (`php artisan migrate --force`, step 4) add empty tables of business partners and, on
document types, the switch **Business partners**. It is switched on for types with Linking, for the target types of
another type's Linking and for types with a text field IČO, DIČ or VAT. The migrations do not assign a business partner
to any document. As after every update, run `php artisan queue:restart` (step 4).

From that moment the queue assigns business partners to documents that change (saving, attachment text, filing).
Documents that are already in the archive get them only by recomputing. This is a bulk change of derived data
(documents, metadata and fields do not change), therefore:

1. **Back up** (step 1 above).
2. **Our company** must be filled in (Administration → Settings, [Application settings](#application-settings)) —
   without it business partners are not computed. If it is empty, saving it assigns business partners, in the queue, to
   all documents with a computed company ID and VAT number. The trial in the next step then makes no sense any more;
   continue with step 4.
3. **Trial on three documents** (for example an invoice with the supplier's company ID in a field, an invoice with only
   our company ID in a field and the supplier in the text of the attachment, an order without a company ID):

   ```bash
   php artisan contexico:link-documents --all --document=<id> --document=<id> --document=<id>
   ```

   In the detail of these documents, compare the panel **Business partner** (name or company ID, “from the document”,
   “The document gives no business partner.”) with what the document really states, and with the row “Business partner
   from the document” under Related documents. For these three documents the trial also recomputes the numbers, the
   links and their match check. In addition, it creates business partners for approved remembered names; until they have
   documents, only administrators see them.
4. **The rest of the archive:**

   ```bash
   php artisan contexico:link-documents
   ```

   Without options (`--missing`) it takes the documents whose business partners have not been computed yet — so after
   the update, **all documents** except the three from the trial. **Note:** for each of them, by the same service as the
   document detail, the command also recomputes the **document numbers**, the company ID and VAT number (with the new
   labels, from the stored text of the attachments; OCR does not run again), the **automatic links** and their match
   check. An automatic link may therefore be created or removed, and a link with a different business partner may be
   marked for review. Manual links and manually chosen business partners stay. The command is idempotent and can be
   repeated at any time.
5. **Check:** on the **Business partners** page, go through the names (the label **Name suggested — confirm**) and the
   companies that are there twice (typically a foreign company by its Company No and by its VAT number) — an
   administrator merges them ([Merging and company IDs](#merging-and-company-ids)).

### Updating to 0.23

Version 0.23.0 adds [Filters of the Documents list](#filters-of-the-documents-list) and, in the AI module, the [Filter
assistant](#filter-assistant). **It has no database migration**; as after every update, run `php artisan queue:restart`
(step 4).

- **AI module:** Contexico takes over the new `manifest.json` (the capability and the switch Filter assistant) within 5
  minutes or after **Refresh list** in Administration → Modules. The assistant stays switched off until you switch it on
  in the module Settings. If you keep the module as your own copy of the directory, copy the new `manifest.json` into it
  (and approve any new requests).
- **The default daily limits of the AI module for the cloud have ended:** by default, a cloud model has no daily limit
  of requests or tokens (the hourly limit of 30 requests stays). If you did not set daily limits yourself and want to
  keep them, set **Maximum requests per day** and **Maximum tokens per day** in the module Settings (the previous
  defaults were 200 and 1,000,000).
- **Documents list:** a business partner together with a type that does not track partners shows a message instead of an
  empty list.
- New optional `.env` variables: `FILTER_FIELDS_PER_MINUTE` (default 60) and `FILTER_ASSISTANT_PER_MINUTE` (default 10).

### Updating to 0.25

Version 0.25.0 adds [AI in the document detail](#ai-in-the-document-detail) to the AI module — a summary and questions
about the one open document. **It has no database migration**; as after every update, run `php artisan queue:restart`
(step 4).

- **AI module:** Contexico takes over the new `manifest.json` (the capability and the switch AI in the document detail,
  new help texts of the excluded departments and types and of the cloud confirmation) within 5 minutes or after
  **Refresh list** in Administration → Modules. It adds no permissions or events, so it needs no new approval. AI in the
  document detail stays switched off until you switch it on in the module Settings. If you keep the module as your own
  copy of the directory, copy the new `manifest.json` into it.
- **The cloud confirmation** has a new label (“I understand that Inbox and document text goes to a provider outside my
  network”); a stored confirmation remains valid. Before you switch on AI in the document detail with a cloud model,
  decide whether the text of filed documents may go to the provider ([Where the data goes](#where-the-data-goes)).
- A new optional `.env` variable: `DOCUMENT_ASSISTANT_PER_MINUTE` (default 10 requests of AI in the document detail per
  minute per user); in the module's `.env`, `AI_DOCUMENT_ASSISTANT` (default `0`).
- **nginx:** Contexico waits for an answer of AI in the document detail for up to 60 s. The example in [Web
  server](#web-server-nginx-and-php-fpm) has `fastcgi_read_timeout 120`; if you have a lower value (the nginx default is
  60 s), raise it above 60 s.

### Updating to 0.26

Version 0.26.0 adds [My filters](#my-filters) — personal saved filters of the Documents list. **It has a database
migration:** `php artisan migrate --force` (step 4) creates a new empty table `document_filters`; it does not change
existing tables or data. Therefore **back up the database** before the update (step 1); when the migration fails, follow
[When a migration fails](#when-a-migration-fails). As after every update, run `php artisan queue:restart` (step 4).

- There is no new variable in `.env`; the limit of 30 filters per user is fixed in the code.
- The modules and their manifests do not change and need no new approval.
- If you back up only selected tables, add `document_filters` — it holds the personal filters of users.

### Updating to 0.27

Version 0.27.0 reads the text of **DOCX, XLSX, PPTX, ODT, ODS and ODP** documents and also accepts PPTX, ODT, ODS and
ODP as attachments ([Text of Office documents](#text-of-office-documents)). **It has no database migration.** There is
no new job or queue; the existing queue reads the text.

1. **The `zip` extension:** before the update or right after it, install `sudo apt install php8.3-zip` (the extension
   `xmlreader` is in the package `php8.3-xml` from the [Requirements](#requirements)). Then restart **PHP-FPM**
   (`sudo systemctl restart php8.3-fpm`; switch the development web server in [Services at
   startup](#services-at-startup) off and on) and the **queue** (`php artisan queue:restart`, step 4) — running
   processes load neither the new extension nor the new code on their own. `php artisan contexico:doctor` shows that the
   command-line PHP has loaded it; Administration → **System status** shows that PHP-FPM has loaded it too (the row “The
   PHP of the web server has the extensions for Office text (zip, xmlreader).”); Administration → **Indexing** then has
   no warning about PHP for Office text. On a server with several PHP versions, set `PHP_CLI_BIN` (a new optional
   variable, see [Text of Office documents](#text-of-office-documents)). Without the extension Contexico keeps working,
   but the text of Office documents is not read and files that are recognised only by looking into the package are
   refused as before.
2. **`DOCUMENTS_ALLOWED_TYPES`:** the default list is now `pdf,docx,xlsx,pptx,odt,ods,odp,png,jpg,txt`. If you have your
   own `DOCUMENTS_ALLOWED_TYPES` line in `.env`, add the new types to it (`pptx,odt,ods,odp`), or delete the line —
   otherwise PPTX, ODT, ODS and ODP will still not be accepted. After changing `.env`, run `php artisan config:cache`.
3. **Text of older Office files:** DOCX and XLSX attachments uploaded before 0.27 and Inbox items in the status New have
   their text skipped, and it is not filled in on its own; a note in Administration → Indexing shows how many there are.
   This is a bulk change of derived data (documents, metadata and fields do not change), therefore:
   1. **Back up** (step 1 above).
   2. **Trial on three files:** `php artisan contexico:index-files --skipped --limit=3` takes the three Office
      attachments uploaded first (attachments go before Inbox items). After the queue has processed them, Indexing shows
      three more attachments “Processed” and three fewer “Skipped”, the note shows three attachments fewer and none of
      them is among the failed ones. The **Process again** button in the document detail gives the same result, and you
      can use it to try a particular attachment.
   3. **The rest:** `php artisan contexico:index-files --skipped`. The command prints the number of queued attachments
      and Inbox items; a second run queues nothing more. For details see [Text of Office
      documents](#text-of-office-documents).

   **AI module and webhooks:** with the AI module switched on, the text of the filled-in Inbox items goes to the model —
   the module processes them as new; with a cloud model, the text leaves for the provider and costs tokens ([Where the
   data goes](#where-the-data-goes)). Attachments go first, so a `--limit` equal to the number of attachments from the
   note in Indexing fills in attachments only. Each filled-in attachment sends the webhook `file.text_extracted` to
   modules with the permission `documents:read` (only the numbers of the document and the attachment, not the text).
4. **Changes in behaviour worth checking:**
   - A negated condition of a rule on the text (“does not contain (negated condition)”) used to be always true for DOCX
     and XLSX items in the Inbox, because the item had no text; now it is evaluated on the real text. Go through the
     rules with a negated condition.
   - Documents with DOCX and XLSX attachments (and the new types) now appear in search results, in Linking (document
     numbers from the text of attachments) and under business partners (company ID and VAT number from a Word document
     or a workbook), and they may get document dates from the text. For older attachments only after step 3.
   - Password-protected `.docx`, `.xlsx` and `.pptx` files and old Office files renamed to these extensions are not
     accepted, with a new message (in the import, the code `protected_or_legacy`); `.doc`, `.xls` and `.ppt` still give
     “This file type is not allowed.”
   - Files that the import refused earlier (PPTX, ODT, ODS, ODP, Office files from Word for Mac) do not come back on
     their own — the procedure is in [Inbox directory (import)](#inbox-directory-import), the item On failure.
   - The text of the error `too_large` is general: “the file is too large or complex to read” (previously “the image is
     too large”).
   - System status has two new checks: the PHP extensions for Office text (a warning, `contexico:install` does not stop
     because of it) and `prlimit` for reading Office text (a warning even with thumbnails switched off; with thumbnails
     switched on, the thumbnail warning stays as well).
5. The modules and their manifests do not change and need no new approval. A module with the permission `inbox:text` now
   also gets the text of Office items.

### Updating to 0.28

Version 0.28.0 divides the queue into **light jobs** and **attachments** ([Queue and scheduler](#queue-and-scheduler)):
a large batch of scans no longer holds up a manual scan, Linking, webhooks or the queue heartbeat, and the administrator
chooses in Settings how many attachments are processed at the same time. **It has one small migration that changes no
tables:** `php artisan migrate --force` (step 4) itself moves the attachment jobs (text, OCR, thumbnails) that wait in
the queue to the new attachment queue. So you do not have to wait for an empty queue before the update. Documents and
other data do not change.

**`php artisan queue:restart` is not enough this time.** The old worker runs without `--queue`, and after
`queue:restart` the process manager (the services supervisor, systemd, supervisor) starts it again **with the old
command**. Such a worker reads only light jobs: attachments stay “Queued” while the queue heartbeat is green. Depending
on how you run the queue:

1. **Built-in services** ([Services at startup](#services-at-startup)) — restart the services supervisor. The simplest
   way is to **restart the server** (the `@reboot` entry starts the supervisor). Without restarting the server, as the
   user under which the supervisor runs (the one who ran `contexico:services --install`):

   ```bash
   pgrep -af '^[^ ]*php[^ ]* artisan contexico:services'   # process ID (PID) of the supervisor
   kill -TERM <PID>                                        # the supervisor stops the services and ends
   while kill -0 <PID> 2>/dev/null; do sleep 1; done       # wait until the process ends
   cd /var/www/contexico && setsid -f php artisan contexico:services >> storage/logs/services.log 2>&1 < /dev/null
   ```

   **The signal belongs to the `php` process.** The `@reboot` entry starts the supervisor through the wrapper
   `/bin/sh -c cd … && php artisan contexico:services …`. The `pgrep` pattern above prints only the `php` line. If you
   sent the signal to the `/bin/sh` wrapper, the supervisor would keep running with the old commands and a new
   supervisor would hit its lock.

   **Wait until the old supervisor has ended.** It stops the services one by one, which can take more than a minute. A
   new supervisor started earlier hits the lock of the old one, prints “The supervisor already runs.” and ends at once.
   The new supervisor starts the light-job worker and the attachment workers on its own. In **Settings → Services at
   startup** you then see “running: light jobs 1, attachments N” in the Job queue row and no warning about an older
   supervisor.
2. **systemd** — change `contexico-queue.service` (`ExecStart` with `--queue=default --name=default`, the new lines
   `KillMode=mixed`, `TimeoutStopSec=340` and optionally `CPUWeight=20`) and add the template
   `contexico-extraction@.service` (both following the examples in [Queue and scheduler](#queue-and-scheduler)). Then:

   ```bash
   sudo systemctl daemon-reload
   sudo systemctl restart contexico-queue
   sudo systemctl enable --now contexico-extraction@1   # more attachment workers: @2, @3, @4
   ```

   In Settings → Services at startup, set Attachments processed at the same time to the number of attachment workers
   that run.
3. **supervisor** — in `[program:contexico-queue]`, add `--queue=default --name=default`, and add the program
   `[program:contexico-extraction]` (example in [Queue and scheduler](#queue-and-scheduler)). Then run
   `sudo supervisorctl reread` and `sudo supervisorctl update` (it restarts the changed program and starts the new one).
   In Settings, choose the same number as `numprocs`.
4. **A manually started queue and development** — next to `queue:work` (without `--queue` it reads only light jobs),
   start at least one `php artisan queue:work --queue=extraction --name=extraction-1 --timeout=330 --tries=3`; start the
   development `queue:listen` with `--queue=default,extraction`. `composer dev` does this on its own.

**Check:** Administration → **System status** has a **Queues** section with the rows Light jobs and Attachments, and the
checks of the attachment queue and of the services supervisor are in order; after the first processed attachment, the
Attachments row shows “last started HH:MM”. `php artisan contexico:doctor` shows the same. The warnings mean:

- “The services supervisor runs an older version that does not know the new queue options.” — the services supervisor
  was not restarted after the update (item 1).
- “The attachment queue is stuck: … for more than 10 minutes and none has started.” — no attachment worker runs (items
  1–4).

**An attachment job that the old worker was just processing** is not moved. If it finishes before the restart, nothing
happens. If the restart interrupts it, it stays in the light-job queue, and after `retry_after` (400 s) the light-job
worker processes it once; light jobs wait during that time (about 5.5 minutes at most).

**Changes in behaviour worth checking:**

- **Attachments are processed at the same time** according to the setting **Attachments processed at the same time**
  (Settings → Services at startup); the default is **Automatic** — 1 to 4 depending on the processors and the available
  memory of the server ([Services at startup](#services-at-startup)). With the built-in services, one to four more
  processes than before therefore run after the update (an idle worker takes about 58 MB). On a small or busy server,
  choose a fixed 1.
- **`retry_after` is 400 s instead of 90 s:** a job interrupted by a worker crash (power failure, lack of memory,
  `kill -9`) returns to the queue only after about 7 minutes, but a second worker never takes over an OCR that is still
  running. With a higher `EXTRACTION_TIMEOUT_SECONDS`, the value increases on its own.
- **Priority:** the queue workers run with a lower priority (`nice 5`), OCR, page conversion and thumbnails another 10
  lower and with a single thread; the web and the database take precedence ([Text extraction and
  OCR](#text-extraction-and-ocr)).
- **“Retry failed jobs”** always returns text, OCR and thumbnail jobs to the attachment queue, even if they failed
  before 0.28 in the light-job queue.
- **`DB_QUEUE` is no longer read** — the queue of the connection is always `default`; if you have this line in `.env`,
  delete it. If you have **`DB_QUEUE_RETRY_AFTER`** in `.env`, delete it or set it above 400: a lower value would let
  two attachment workers process a long OCR twice.
- **System status** has the Queues section and two new checks (attachment queue, services supervisor), at most warnings;
  `contexico:install` does not stop because of them ([System status and indexing](#system-status-and-indexing)).
- With **`EXTRACTION_TIMEOUT_SECONDS` above about 570 s**, the warning “The attachment queue is stuck” may appear for a
  while during a very long scan even though a worker is processing the attachment (the threshold of 10 minutes does not
  change with the limit). It disappears as soon as the next attachment starts.
- **The document dates for search by date** are now recomputed only after saving, under a lock on the document, so
  saving at the same time (two attachments of one document, or a document and the text of its attachment) does not lose
  them ([Search](#search)). Dates that a document rarely lost before 0.28, when it was saved at the same moment as the
  queue saved the text of its attachment, are filled in by running `php artisan contexico:index-files --dates` once
  (optional; idempotent and without downtime).
- There is no new variable in `.env`; the number is chosen in Administration. The modules and their manifests do not
  change.

### Updating to 0.29

Version 0.29.0 adds the [Archive check](#archive-check): nightly monitoring of attachment files, orphan files,
thumbnails, incoming originals and the text for search, a section in System status and a clear message for a missing
file. **It has one migration:** `php artisan migrate --force` (step 4) creates two new tables (`archive_check_runs`,
`archive_check_findings`) and adds an empty column `verified_at` to `document_files` and `inbox_items` and an index on
`inbox_items.storage_key`. Documents, attachments and items do not change. Therefore **back up the database** before the
update (step 1); when the migration fails, follow [When a migration fails](#when-a-migration-fails).

- **`php artisan queue:restart` is enough** (step 4). The services supervisor needs no restart, and the systemd units
  and supervisor programs do not change. The scheduler starts the nightly check and the attachment worker processes its
  batches; both already run.
- **The nightly check is switched on after the update**, at 03:30 in the time zone of the server. The first night it
  goes through the whole archive with the light check and verifies the content of the first files up to the nightly
  amount (Automatic: 1/30 of the archive, at least 2 GB). No file has been verified yet, so the content of the whole
  archive is gone through in about a month. You can switch it off or change the time and the amount in Administration →
  Settings → Nightly archive check ([Nightly archive check](#nightly-archive-check)).
- **Recommendation:** after the update, run `sudo -u www-data php artisan contexico:archive-check --limit=0` manually
  once (fast, without verifying the content). You see the state of the archive and the Archive row in System status
  right away.
- **The first check may show orphan files**, for example after an earlier restore, after a manual copy into the storage,
  or when tests were run on this instance. Go through them first (`--list-orphans`), then use the
  [quarantine](#quarantine-of-orphan-files). While they are in the storage, the Archive row shows a warning.
- **`contexico:doctor` may end with code 1 because of the archive for the first time**, when the check finds an error (a
  missing, truncated or changed file). If you monitor the server by this code, take this into account. The procedure is
  in [What to do when the check finds something](#what-to-do-when-the-check-finds-something).
- **Thumbnails belong in backups:** add the directory `storage/app/thumbnails` to the backup ([What to back
  up](#what-to-back-up)). After a restore without it, the check shows “Thumbnail image missing” for every attachment
  with a thumbnail, and `php artisan contexico:thumbnails --missing` then creates the thumbnails.
- **Missing file:** download and preview (in the document detail, on the document card and in the Inbox) show “The
  attachment file is missing from the storage. Please contact your administrator.” instead of a raw server response. The
  internal API answers 410 `{"message": "The stored file is missing.", "code": "file_missing"}` (previously 503); a real
  storage outage stays 503. A missing file is no longer written to the log on every click.
- **For integrators of the external API:** downloading a missing file returns **410** with the code `file_missing` in
  the standard envelope `{"error": {"code", "message"}}`. A storage outage returns **503** with the code
  `storage_unavailable` in the standard envelope on every route (also when uploading a file) (previously
  `{"message": …}` without the envelope). A module that retries on 503 should treat 410 as a final error
  ([`modules.md`](modules.md)).
- **Indexing:** the new error code `file_missing` (“the file is missing from the storage”) comes right at the first
  attempt. “Retry failed” and `contexico:index-files` skip such attachments as long as the file is missing. Attachments
  that ended earlier with “unexpected error” because of a missing file get `file_missing` at the next retry.
- **The attachment queue also carries the batches of the archive check.** During a check, the Attachments row in the
  Queues section therefore also shows a batch (normally at most one waiting and one in progress).
- There is no new variable in `.env`. The modules and their manifests do not change. The new tables contain only the
  results of checks.

### Updating to 0.30

Version 0.30.0 adds [Import from email](#import-from-email): attachments of messages from mailboxes come to the Inbox
with the sender and the subject, and the classification rules have the new sources Sender, Subject and Mailbox. **It has
one migration:** `php artisan migrate --force` (step 4) creates two new tables (`mail_accounts`, `mail_messages`) and
adds to `inbox_items` the column `source_kind` with the default value `folder`, seven empty columns for the data of the
message and an index. **Nothing is converted:** existing items are items from the watched folder; documents, attachments
and items do not change.

- **Before the update, back up the database and `.env` with `APP_KEY`** (step 1). Since 0.30, `APP_KEY` also protects
  the mailbox passwords ([What to back up](#what-to-back-up)). When the migration fails, follow [When a migration
  fails](#when-a-migration-fails).
- `composer install` (step 3) installs the IMAP library `directorytree/imapengine` and its six dependencies. No new PHP
  extension is needed.
- **`php artisan queue:restart` is enough** (step 4); what changes is the takeover into the Inbox and the rules, which
  run in the queue. The services supervisor needs no restart, and the systemd units and supervisor programs do not
  change.
- **The scheduler must be running:** the mailboxes are fetched by the scheduler every minute (`contexico:mail-fetch`),
  not by the queue. `schedule:work` and cron with `schedule:run` load the new schedule on their own.
- **After the update there is no mailbox** and nothing is fetched until an administrator adds one and switches it on.
  The Mailboxes row in System status is in order (“No mailbox.”). The procedure for Gmail, Seznam and your own server is
  in the chapter Import from email.
- **Privacy:** Contexico now also connects to the outside when an administrator adds a mailbox. The connection goes to
  the mail server of that mailbox ([Privacy and outgoing communication](#privacy-and-outgoing-communication), [Privacy
  of mailboxes](#privacy-of-mailboxes)). Without a mailbox nothing changes.
- **Backups:** attachments from email have their only copy in the attachment storage, which you already back up. They
  have no archive of originals like the files from the directory ([What to back up](#what-to-back-up)).
- **Administration → Import** has the heading “Inbox import” and three parts: Watched folder, Mailboxes and Inbox items.
  The counts and Failed items cover both sources; the list has the column Source. The message of a switched-off
  directory reads “The folder import is disabled. …”.
- **For integrators of the external API:** the list and the detail of Inbox items have an optional `source: {kind}`
  (`folder` or `mail`). The sender, the subject and the mailbox are never returned to modules. The webhooks do not
  change ([`modules.md`](modules.md)).
- Existing classification rules work without a change.
- There is no new variable in `.env`. The modules and their manifests do not change.

### Updating to 0.31

Version 0.31.0 adds [Bulk changes](#bulk-changes) to the Documents list and removes connecting a Microsoft 365 mailbox
as a registered application ([Microsoft 365 and Exchange Online](#microsoft-365-and-exchange-online)). **It has two
migrations** (`php artisan migrate --force`, step 4). Therefore **back up the database** before the update (step 1);
when a migration fails, follow [When a migration fails](#when-a-migration-fails).

- **Bulk changes:** the first migration creates two empty tables (`document_batches`, `document_batch_items`). Nothing
  is converted; documents, attachments and items do not change.
- **Microsoft 365:** the second migration switches off every mailbox with the Microsoft 365 sign-in, deletes its client
  secret and hides it in the same way as a mailbox that an administrator has deleted (one deleted earlier keeps its
  deletion date). Its record of messages, the Inbox items with the sender and the subject, and the audit stay; items
  that were just being taken over from it end with the error “The message could no longer be read.” Then the migration
  removes the columns `tenant_id`, `client_id` and `secret_expires_on`. Mailboxes with a password do not change. After
  the update, a Microsoft 365 mailbox cannot be connected; the simpler sign-in at Microsoft came with 0.33. Contexico no longer connects to
  `login.microsoftonline.com`, and the warning before the client secret expires disappears from System status and from
  `contexico:doctor`. For a Microsoft 365 mailbox, older audit records of Test connection show only the code of the
  error (`m365_…`) instead of its text.
- **`php artisan queue:restart` is enough** (step 4): large bulk changes are processed by a new job in the light-job
  queue, which a worker started with the old code does not know. The services supervisor needs no restart, and the
  systemd units and supervisor programs do not change — there is no new queue or worker.
- **Limit:** unless set otherwise, one bulk change may have at most 500 documents. An administrator changes this in
  Administration → Settings → Bulk changes (1–1,000, [Application settings](#application-settings)).
- **Document history:** the events of documents from a bulk change have the label “Bulk change” (for an undo, “Undo of a
  bulk change”); the event of the whole change is seen only by an administrator in Administration → Audit
  ([Audit](#audit)).
- **Modules** subscribed to `document.updated` get one event for every changed document when a bulk change changes the
  department or a field value, so up to hundreds at once. A module that responds slowly holds up the light-job queue and
  the bulk change ([Bulk changes and modules](#bulk-changes-and-modules), [`modules.md`](modules.md)). The external API
  does not change.
- There is no new variable in `.env` and no new package. The modules and their manifests do not change.

### Updating to 0.32

Version 0.32.0 adds [Uploading attachments](#uploading-attachments) by dragging them into a marked area, by pasting with
Ctrl+V and with a list before uploading, both in the document detail and in the new document form. Only the pages in the
browser change.

- **No migration** and no new table. Documents, attachments and Inbox items do not change.
- There is no new variable in `.env` and no new package. The attachment limits (`DOCUMENTS_MAX_FILES`,
  `DOCUMENTS_MAX_FILE_SIZE_KB`, `DOCUMENTS_UPLOADS_PER_MINUTE`) and their default values stay.
- The usual [update](#updating) procedure is enough. The queue, the scheduler and the services supervisor need no
  restart; there is no new queue job or worker.
- The external API, the webhooks and the modules do not change.

### Updating to 0.32.1

The bug-fix version 0.32.1 closes a leak of names: a user whose role does not allow a document type can no longer learn
the name of the type, of its fields and options, or whether a type with a given number exists, from the error messages
of the Documents list, of bulk changes and of creating a document, or from the type detail. For administrators and for
types in the role, everything works as before. The type detail can still be opened by a participant of a document of
that type (the author or an approver), so that the document can be displayed.

- **Two migrations:** they widen the column `name_key` of document groups (40 → 200) and of roles (60 → 300). Long names
  of groups and roles in Cyrillic and other scripts could not be saved before (error 500); now they can. No data is
  converted. Before the update, back up the database, and run `php artisan migrate --force`.
- There is no new variable in `.env` and no new package. Laravel is updated to 13.45 (security fix CVE-2026-142611);
  `composer install` from step 3 of the update procedure installs it. Apart from `queue:restart` from step 4, nothing
  needs to be restarted (neither the scheduler nor the services supervisor).
- The external API, the webhooks and the modules do not change.

### Updating to 0.32.2

The bug-fix version 0.32.2 closes the same leak in the Inbox: from the field suggestions, the related documents and the
module's note on an item, a person who processes the Inbox can no longer learn the keys and names of the fields of a
type that their role does not allow, or whether a type with a given number exists (details in [Inbox and
roles](#inbox-and-roles)). For administrators and for types in the role, everything works as before.

- No migration, no new variable in `.env` and no new package. The general update procedure is enough.
- The external API, the webhooks and the modules do not change.

### Updating to 0.32.3

The bug-fix version 0.32.3 removes an outage on the night of the change to summer time. On a server in a time zone that
switches between winter and summer time (e.g. Europe/Prague), on the last Sunday in March between 04:00 and 04:59 summer
time (02:00–02:59 UTC), it was not possible to sign in, the web interface and the API returned error 500, and no
document, approval, audit record or fetched mail was saved. It would have happened for the first time on 28 March 2027.
For the same reason, an email whose date fell into this hour of any year was not imported. A server in UTC was not
affected.

- **One migration changes the type of the time columns:** all 145 time columns (`created_at`, `updated_at` and others)
  change from the type TIMESTAMP, which the database converts by the time zone of the server, to DATETIME. The values
  stay exactly as the application wrote them (in UTC), so nothing changes in the application, the external API or the
  exports. The migration rebuilds every table that has a time column, so its duration depends on the size of the
  database: 4 s for a copy of the development instance (37,000 audit records), 70 s for a test archive with 10,000
  documents and 30,000 attachment texts (154 MB of texts).
- **Before the update, back up the database** (step 1 of the [update procedure](#updating)). The migration cannot be
  rolled back; returning to the previous version means restoring the backup.
- **Free space:** a table is copied during the conversion, so the disk of the database must have at least as much free
  space as the largest table takes (usually the attachment texts or the audit records). When the space runs out, the
  migration ends with an error and the table that was not converted stays as it was; free some space and run
  `php artisan migrate --force` again, the converted tables are skipped.
- **Table in use:** a running queue and scheduler do not prevent the conversion, they can only delay it. If the
  migration ends with the message “the table … is in use” (it waits at most 60 s for each table), stop the queue
  workers, the scheduler and the services supervisor, run the migration again and then start the services again.
- **A backup made before 0.32.3:** restore it on a server with the same time zone as the server that was backed up, and
  only then run the migration ([Restoring from a backup](#restoring-from-a-backup)); otherwise the times shift by the
  difference between the time zones.
- There is no new variable in `.env` and no new package. Apart from `queue:restart` from step 4, nothing needs to be
  restarted. The external API, the webhooks and the modules do not change.

### Updating to 0.33

Version 0.33.0 adds connecting a mailbox in **Microsoft 365 by signing in at Microsoft**, without PowerShell and without
a password in Contexico, for a shared mailbox too ([Microsoft 365 and Exchange
Online](#microsoft-365-and-exchange-online)). In addition, it shows administrators a card on the Dashboard when an
enabled mailbox is not fetching mail. In the Inbox, the badge at a suggested field value now tells whether a field rule
or a module found it ([Inbox items](#inbox-items)), and the AI module accepts an amount with a note about VAT. The AI
module with Anthropic can send the model the whole text of a long contract for Inbox items (up to 100,000 characters),
and with Ollama it sends the window size for field suggestions too.

- **One migration** (`php artisan migrate --force`, step 4) adds four empty columns (`ms_client_id`, `ms_tenant`,
  `ms_account`, `ms_connected_at`) to the end of the table `mail_accounts`. Nothing is converted, mailboxes with a
  password do not change and keep fetching. Back up the database before the update (step 1); when the migration fails,
  follow [When a migration fails](#when-a-migration-fails).
- **There is nothing to configure.** There is no new variable for operation in `.env` and no new package. Apart from
  `queue:restart` from step 4, nothing needs to be restarted (neither the scheduler nor the services supervisor); there
  is no new queue job or worker. The exception is the AI module: restarting the worker and a new copy of the manifest,
  see the items below.
- **AI module:** the new version of the module accepts an amount with a note about tax (“125 000 Kč bez DPH”, Czech for
  “excluding VAT”) and no longer takes “DPH” or “VAT” as a currency ([Protection against model
  errors](#protection-against-model-errors)), gives the model a longer text and with Ollama sends the window for field
  suggestions too (items below). A running `bin/ai-suggest worker` uses the code loaded at its start, so restart it
  after the update: in [Services at startup](#services-at-startup), switch the worker service (named “AI module —
  processing suggestions” in the module README) off and on; for units from `install-user-services`, run
  `systemctl --user restart ai-suggest-worker.service`; for a system unit,
  `sudo systemctl restart ai-suggest-worker.service`; for supervisor, `supervisorctl restart ai-suggest-worker`. A job
  in progress is not lost: the worker finishes it, or it returns to the queue after the interruption. `serve` needs no
  restart, and the module's `.env` and the stored settings do not change; **but `manifest.json` changes** (next item).
- **AI module, a new copy of `manifest.json`:** in the new manifest, the field **Maximum characters of text for the
  model** no longer has the default value 12,000, and it has a help text and a range of 2,000–100,000; nothing else
  changes against the manifest from 0.25 to 0.32. Contexico reads the manifest from the copy in `MODULES_PATH` ([Module
  texts in English](#module-texts-in-english)): if the AI module is there as a copy, copy
  `modules/ai-suggest/manifest.json` into its directory in `MODULES_PATH` again. Contexico reads the new copy within 5
  minutes or after “Refresh list” in Administration → Modules. The permissions, the events and the address do not change
  and no new approval is needed; only if you changed `webhook_url` in the copy, carry the change over to the new copy as
  well. With the old copy, Administration still shows the field with 12,000, without the help text and the range, Save
  settings writes 12,000 there and the default value by connector does not apply.
- **AI module, the field Maximum characters of text for the model (a manual step):** an empty field now means the
  default value by connector — Anthropic 100,000 characters, Ollama and an OpenAI-compatible server 12,000; AI in the
  document detail with an empty field still 12,000 ([Text length and the model window by
  provider](#text-length-and-the-model-window-by-provider)). If you have ever saved the AI module settings in
  Administration, the field has **12,000** stored (the previous default value, which the Save settings button wrote with
  the other fields), unless you changed it. The update does not change stored settings: for Inbox items the model still
  gets at most 12,000 characters. **If you want the whole text with Anthropic, clear the field** and click **Save
  settings**; **Check settings** then shows “Text for the model in the Inbox: at most 100,000 characters (default for
  Anthropic).” The module takes over the change within a minute. Consider privacy and costs first: with an empty field,
  the whole text of an item up to 100,000 characters goes to Anthropic, and the cloud confirmation is not requested
  again ([Where the data goes](#where-the-data-goes), [Costs and limits](#costs-and-limits)). After the update, the
  field is empty only in new installations and in instances configured only from the module's `.env`; for them, 100,000
  applies with Anthropic right away.
- **AI module, a value outside the range:** Administration does not save a new value outside 2,000–100,000 and shows
  “Enter a whole number from 2,000 to 100,000.” at the field. An older stored value outside the range (e.g. 0) does not
  block saving the other fields; for Inbox items the module adjusts it to the nearest limit of the range: it raises a
  smaller one to 2,000 and lowers a larger one to 100,000, 0 means the default value by connector. `AI_MAX_INPUT_CHARS`
  in the module's `.env` still takes precedence and is adjusted in the same way for Inbox items.
- **AI module with Ollama:** field suggestions now get the window `num_ctx` too, so Ollama needs more memory (with the
  default 12,000 characters a window of 16,384 tokens instead of the default 4,096), and on a machine with only a
  processor it tends to be practically unusable for suggestions (measured on a processor without AVX, [Minimal
  configuration for Ollama](#minimal-configuration-for-ollama)). The module does not send a window to an
  OpenAI-compatible server; set it on the server.
- **New outgoing connections only after adding a Microsoft 365 mailbox.** Only then does the Contexico server connect to
  `login.microsoftonline.com` (port 443, exchanging the code and refreshing the token before every fetch) and to
  `outlook.office365.com` (port 993, mail); the firewall must let them through. Without a Microsoft 365 mailbox nothing
  changes ([Privacy and outgoing communication](#privacy-and-outgoing-communication)).
- **The address of Contexico:** a Microsoft 365 mailbox can be connected only when `APP_URL` is the `https` address at
  which users open Contexico (or `http` on this computer), and only from that address. Behind a reverse proxy,
  `TRUSTED_PROXIES` must be set. After changing `.env`, run `php artisan config:cache` ([The address of Contexico and
  https](#the-address-of-contexico-and-https)).
- **The card on the Dashboard** applies to all mailboxes, also those with a password. An administrator sees it when an
  enabled mailbox is not fetching: at once for errors that the administrator has to solve, for the others after an hour
  without a successful fetch ([Mailbox state and errors](#mailbox-state-and-errors)). A mailbox that had already been
  ending with an error for a long time before the update is shown on the card right after the update.
- **System status and `contexico:doctor`** have two new checks in the Mailboxes area, both at most a warning: the
  redirect URI for Microsoft 365 (only when a Microsoft 365 mailbox exists; it warns when `APP_URL` does not start with
  https, also outside production mode) and the test sign-in addresses `MAIL_MS_TEST_*`, which belong only on a
  development instance. `contexico:doctor` does not end with code 1 because of them.
- **Backups:** for Microsoft 365 mailboxes the database contains the sign-in (a refresh token) encrypted with `APP_KEY`,
  like the mailbox passwords ([API keys of modules in a backup](#api-keys-of-modules-in-a-backup)).
- **Returning to 0.32.3:** returning means restoring the backup from step 1. If the migration were rolled back
  (`php artisan migrate:rollback` still with the 0.33 code), it switches off the Microsoft 365 mailboxes and deletes
  their sign-in, so that the older version does not use it as a password; mailboxes with a password do not change.
- **For integrators of the administration API:** the response for a mailbox has the new fields `ms_client_id`,
  `ms_tenant`, `ms_account`, `ms_connected_at`, `connection` and `reconnect_reason`, the list of mailboxes
  `meta.redirect_uri`, `meta.redirect_allowed` and `meta.app_origin`, an update `meta.disconnected`, and `GET /api/me`
  gives administrators `meta.mailboxes_failing`. New are the routes `POST /api/admin/mail-accounts/{id}/microsoft/start`
  and `POST /api/admin/mail-accounts/microsoft/complete` and the return page `GET /inbox/import/microsoft`. The external
  API and the webhooks do not change; of the modules, only the AI module changes (the AI module items above). The
  description of module settings (`manifest.json`) may now have an optional `min` and `max` for number fields
  ([`modules.md`](modules.md)), and the audit record `inbox.module_suggestion_set` has `truncated: true` for a
  suggestion made from a shortened text.

### Updating to 0.34

Version 0.34.0 changes the exclusions in the AI module and the security header of the pages (without `'unsafe-eval'`,
the last item). The fields **Do not suggest for departments** and **Do not suggest for document types** in
Administration → Modules → AI module → Settings are now a real filter for Inbox items too. If either of them is filled
in, Contexico itself does not give the module the text of an item that the classification rules file under an excluded
department or type, nor the text of an item that the rules do not classify ([Privacy of the AI
module](#privacy-of-the-ai-module)). The text of such an item therefore does not leave the server even with a cloud
model. Before, the module sent it to the model and only discarded the answer.

- **No migration.** There is no new variable in `.env` and no new package. Because of security fixes, the libraries
  Carbon (to 3.15.2, CVE-2026-141398 and CVE-2026-140253), Laravel (to 13.46.0), Guzzle (to 8.7.0) and
  `league/commonmark` (to 2.10.12) are updated; `composer install` from step 3 of the update procedure installs them.
  The usual [update](#updating) procedure with `queue:restart` (step 4) is enough; the scheduler and the services
  supervisor need no restart. The exception is the AI module: restarting the worker and a new copy of the manifest, see
  the items below.
- **Without an exclusion nothing changes.** Both fields are empty by default and the AI makes suggestions for all items
  as before. The update does not change stored settings.
- **With an exclusion, the AI gets fewer items.** With the field Do not suggest for departments filled in, the AI gets
  only items that the classification rules file under an allowed department. With the field Do not suggest for document
  types filled in, only items that the rules file under an allowed type. The other items stay without an AI suggestion
  and a person files them. In the Inbox they look the same as items that the module skipped before; the reason is only
  in the module log ([Troubleshooting](#troubleshooting)). The refusal is not written to the Audit.
- **Recommendation:** if you want AI suggestions for new items even with an exclusion, set up classification rules that
  file them under an allowed department, for example by the mailbox or the sender ([Classification rules and rules for
  field values](#classification-rules-and-rules-for-field-values); a rule must have a type). With a local model the text
  does not leave the server; in that case do not set an exclusion, and the AI will make suggestions for all items.
- **Enter exclusions in Administration.** Contexico does not see values that are only in the module's `.env`
  (`AI_EXCLUDE_DEPARTMENTS`, `AI_EXCLUDE_TYPES`); the new version of the AI module applies them itself by the same rule.
- **AI module, restarting the worker:** with an exclusion filled in, the new version of the module skips an unclassified
  item on its own, before it reads the text, and records a refusal by Contexico as a skipped job, not as an error. A
  running `bin/ai-suggest worker` uses the code loaded at its start, so restart it after the update: in [Services at
  startup](#services-at-startup), switch the worker service (named “AI module — processing suggestions” in the module
  README) off and on; for units from `install-user-services`, run `systemctl --user restart ai-suggest-worker.service`;
  for a system unit, `sudo systemctl restart ai-suggest-worker.service`; for supervisor,
  `supervisorctl restart ai-suggest-worker`. An old worker would record a refused item as a failed job
  (`contexico_403`), but it would not get the text. `serve` needs no restart and the module's `.env` does not change.
- **AI module, a new copy of `manifest.json`:** only the help texts of the fields Do not suggest for departments and Do
  not suggest for document types change. If the AI module is in `MODULES_PATH` as a copy, copy
  `modules/ai-suggest/manifest.json` into its directory in `MODULES_PATH` again ([Module texts in
  English](#module-texts-in-english)). Contexico reads the new copy within 5 minutes or after “Refresh list” in
  Administration → Modules. The permissions, the events and the address do not change and no new approval is needed;
  only if you changed `webhook_url` in the copy, carry the change over to the new copy as well. The filter applies even
  with the old copy, which only shows the old help text.
- **Documents do not change.** The exclusions apply only to the text of Inbox items and to [AI in the document
  detail](#ai-in-the-document-detail). They do not cover the reading of documents, search and attachments by other
  modules ([Privacy of the AI module](#privacy-of-the-ai-module)).
- **For module authors:** for the text of an Inbox item (`GET /inbox/{id}/text`) and for writing a suggestion
  (`PUT /inbox/{id}/suggestion`), the external API v1 now answers with error 403 and the code `item_excluded` or
  `item_unclassified`. This concerns only a module that declares the field `exclude_departments` or `exclude_types` in
  `manifest.json` and for which the administrator has filled them in ([`modules.md`](modules.md)). A module without
  these fields (Reports, the demo modules) gets the text as before. The webhooks do not change.
- **CSP header without `'unsafe-eval'`.** The screens run on the CSP build of Alpine.js
  (`public/js/alpine-csp-3.17.6.min.js`), so the `Content-Security-Policy` of the pages no longer allows `'unsafe-eval'`
  ([Production settings](#production-settings)). There is nothing to configure; the usual commands from step 4 are
  enough (`view:cache` loads the new templates). The Alpine.js file has a new name, so browsers load the new version
  even without clearing the cache. The appearance and the use of the screens do not change. If a reverse proxy adds its
  own `Content-Security-Policy`, do not put `'unsafe-eval'` back into it (it would weaken the protection), and do not
  block scripts from the own address (`'self'`) or with the nonce of the page, otherwise the screens do not start. To
  verify: `curl -sI https://<address>/login` shows `script-src 'self' 'nonce-…'` without `'unsafe-eval'`.

### Updating to 0.34.1

The bug-fix version 0.34.1 brings security fixes of the libraries Symfony 7.4.27, Guzzle 8.8.1 and `vlucas/phpdotenv`
5.8.1 and two new ways of installation ([Installation in Docker](#installation-in-docker), [Installation script for
Debian and Ubuntu](#installation-script-for-debian-and-ubuntu)). Existing installations do not change.

- No migration, no new variable in `.env` and no new package. The general update procedure with `queue:restart` is
  enough; `composer install` installs the fixed libraries.
- The external API, the webhooks and the modules do not change.

### Updating to 0.34.4

Version 0.34.4 creates the demo data in the language of the instance and shows the options of the AI module
settings in English. Existing data do not change.

- No migration, no new variable in `.env` and no new package. `composer install` from the general update procedure
  installs `league/commonmark` 2.11.1 (a security fix of the Markdown library required by Laravel; Contexico does not
  render Markdown itself). The general update procedure with `queue:restart` is enough.
- **AI module:** Contexico takes over the new `manifest.json` (English options of the field Use connector) within 5
  minutes or after **Refresh list** in Administration → Modules. It adds no permissions or events, so it needs no new
  approval. If you keep the module as your own copy of the directory, copy the new `manifest.json` into it.
- **Demo data** (`contexico:demo-seed`, only on a clean installation) are created in the default language of the
  instance ([Trying it with demo data](#trying-it-with-demo-data)); the English demo files are in
  `examples/demo-files/en`.
- The external API and the webhooks do not change. A module may now give the options of a select setting an English
  variant `label_en` ([`modules.md`](modules.md)).

### Updating to 0.34.5

Version 0.34.5 installs Contexico in English unless another language is chosen. Existing installations keep their
language.

- No migration, no new variable in `.env` and no new package. The general update procedure with `queue:restart` is
  enough.
- **Language of an existing installation:** it is `APP_LOCALE` in its `.env`, and the update does not change `.env`.
  Only an installation whose `.env` has no `APP_LOCALE` at all switches from Czech to English (without the variable
  the language is now `en`); add `APP_LOCALE=cs` to keep Czech. Docker keeps its `/config/.env`, which already
  contains `APP_LOCALE=cs`. A default language saved in Administration → Settings and the names of the system roles do
  not change.
- **New installations** are in English: `.env.example`, the installation script (`--locale=cs` for Czech) and Docker
  (`APP_LOCALE=cs` in `contexico.env` before the first start). See [Language](#language).
- The external API, the webhooks and the modules do not change.

### Updating to 0.34.6

Version 0.34.6 brings ready-made Docker images and the first setup in the browser. Your data and settings do not change.

- No migration, no new variable in `.env` and no new package. The general update procedure with `queue:restart` is
  enough.
- **Docker:** run `git pull` and `docker compose up -d`, now without `--build`. The images are downloaded from GitHub;
  the configuration, the database and the attachments stay in their volumes. The old images `contexico-app:local` and
  `contexico-web:local` are no longer needed: `docker image rm contexico-app:local contexico-web:local`.
- **Addresses:** the interface now works at every address that leads to the server, not only at `APP_URL`. When it should
  work only at some, list them in `SANCTUM_STATEFUL_DOMAINS` ([Production settings](#production-settings)).
- **Prefilled currency:** when the default language of the instance is English, a new amount starts with EUR instead of
  CZK. Saved documents do not change.
- The external API, the webhooks and the modules do not change.

### When a migration fails

- Do not run the application against a half-migrated database; you find the error in the output of the command and in
  `storage/logs`.
- Fix the cause (the rights of the database user, disk space, the MariaDB version) and run `php artisan migrate --force`
  again — migrations that have already run are skipped.
- When the cause cannot be removed: return the code to the previous version and restore the database from the backup
  made in step 1 ([Restoring from a backup](#restoring-from-a-backup)). Do not roll migrations back by hand.

### Version policy

- Before version 1.0, **semantic versioning is not used**: the second number (0.x) may also bring a change in behaviour;
  `CHANGELOG.md` describes the changes.
- Migrations are maintained so that you can **update from any previous version** directly to the new one (without
  intermediate steps).
- The external API `/api/ext/v1` for modules is stable: it changes only in a backward compatible way; an incompatible
  change would be `/api/ext/v2` ([`modules.md`](modules.md)). The exception is stricter data protection: since 0.34.0, a
  module with an exclusion filled in may get a 403 response for the text and the suggestion of an Inbox item ([Updating
  to 0.34](#updating-to-034)).

## Working in Administration

The **Administration** item in the left-hand menu is only for administrators (the role Administrator). All changes made
in it are recorded in the audit.

### Users

**Administration → Users.** Users are created only here (there is no registration) and are never deleted — documents,
approvals and the audit refer to them.

- **New user:** name, email, **role** (the default role is filled in, see [Roles](#roles)) and optionally a password.
  Without a password Contexico generates a temporary password and **shows it only once**; the user has to change it at
  the first sign-in.
- **Editing:** name, email and role. Nobody can change **their own role**, and **the last active administrator** can
  neither lose the role Administrator nor be deactivated.
- **Deactivation:** first shows what it will affect (approval steps where the user is the only approver, workflow
  levels, assigned Inbox items, rules that assign items to the user). A deactivated user cannot sign in and loses all
  tokens and sessions. **Reactivation** brings the user back.
- **Password reset** generates a new temporary password (shown once).
- **Language** (since 0.21.0) is chosen by each user in the top bar; an administrator cannot set it for them
  ([Language](#language)).
- **Stuck approvals** below the list shows active steps without an active approver — open the document and add an
  approver in the approval panel.
- The filter by role and the link “Show the users of the role” in Administration → Roles show the members of one role.

### Roles and groups in the menu

Since version 0.14.0 the **role** decides which document types a person sees and creates, and the **groups in the menu**
decide what they see under the Documents item (e.g. Invoices, Contracts). Users set nothing up — the administrator does
the work once.

#### Groups in the menu

**Administration → Document types → the Groups in the menu tab.** A group is a named menu item to which you add document
types — one group “Invoices” can contain the types Invoice, Credit note and Advance invoice.

1. Add groups (a name of 2–40 characters, unique regardless of case and diacritics) and use the ↑ ↓ buttons to set their
   order in the menu.
2. For each document type, choose the **Group in the menu** in the form of the type (or “New group…” — it creates a
   group straight from the form). A type is in one group at most.
3. A tip on the tab tells you how many types are in no group — such a type does not appear in the menu, but its
   documents are still in **Documents** and in search (if the role allows them).

Deleting a group does not remove the types, it only takes them out of the group. The migration to 0.14.0 creates no
groups; as long as there are none, the menu looks as before.

#### Roles

**Administration → Roles.** A role is **a name and the document types that its members see**. Every user has exactly one
role. There are no permissions per action or by amount and no exceptions for individuals — the department still decides
only about the workflow.

- **Administrator** (system) — sees everything including Administration, and cannot be edited or deleted. It is the only
  role with Administration.
- **User** (system) — sees all types and all documents and processes Inbox items; after the update to 0.14.0 all
  existing users have it. You may rename it, edit it (including switching off “Sees all documents of the allowed types”
  to get the previous behaviour) and delete it when it has no users and is not the default.
- **The default role** (marked “default” in the list) — every new user gets it unless the administrator chooses another
  one (the form in Users, the demo data `contexico:demo-seed`). After the update to 0.14.1 the default role is User. The
  **Make default** button moves it to another role; there is always exactly one default role, and Administrator cannot
  be the default. The default role can be renamed, but **it cannot be deleted** until you make another role the default.
  The move is recorded in the audit.
- **Custom role:** a name (2–60 characters, unique regardless of case and diacritics, since 0.21.0 different from the
  names of the system roles — see [Language](#language)), a description and either **All document types** (including
  those created later), or **Selected types** — a list of checkboxes arranged by group with the button “Select the whole
  group”. A new type is not added to a role with selected types by itself; add it here (the Roles column in the list of
  types shows a type that nobody sees).
- **Sees all documents of the allowed types** (on by default): the members see all documents of their types, including
  those created earlier by others; only the author and the administrator may still edit them. Off = only documents that
  the member created or approves (the behaviour of versions before 0.14.0). In the list of roles such a role is marked
  “only their own and those they approve”.
- **Processes Inbox items** lets the members into the Inbox (off by default). Note: the members will see incoming files
  regardless of type — the type of the file has yet to be determined.
- **The preview** “This is how the menu of the members of this role will look” shows the groups that a member will see
  under Documents.
- **Deleting** works only for a role without users; otherwise the error shows their number and a link to them — move
  them to another role.

#### Example: Clerk and Manager

The groups Invoices (types Invoice, Credit note), Orders (Order) and Contracts (Contract).

| Role | Types | Processes Inbox items | Menu under Documents |
|---|---|---|---|
| Clerk | Invoice, Credit note | yes | Invoices |
| Manager | Invoice, Credit note, Order, Contract | no | Invoices, Orders, Contracts |

Franta Omáčka (Clerk) sees only Invoices under Documents — all invoices, including those created by others; he sees
contracts nowhere — not in lists, not in search and not through a direct link (the response is the same as for a
document that does not exist). Pepa Novák (Manager) sees Invoices, Orders and Contracts.

#### Who sees what

An administrator sees everything. Others see documents of the types that their role allows — **all** of them (with the
permission “Sees all documents of the allowed types”, the default), or only those that they created or approve (the
permission switched off). Seeing does not mean editing: only the author of a document and the administrator may edit and
submit it.

**A participant** — the author of the document, an approver of the active step and anyone who has already approved or
rejected it — can open the document, approve it and see its history **even outside their role**; otherwise approval
would get stuck (approvers are determined by the workflow of the department, not by the type). Such a document is in
**For approval**, in the detail and in the activity on the dashboard, but **not** in Documents, in the menu groups or in
search — these follow only the role.

Roles **do not apply to the external API** for modules (the client of a module has permissions according to its scopes).

#### Inbox and roles

- Only the administrator and roles with “Processes Inbox items” see and use the **Inbox** item in the menu and the whole
  Inbox; others are refused before the item is even looked up.
- An Inbox item can be **assigned** only to a user whose role processes Inbox items (otherwise the user would not see
  it).
- You can **file** only into a type that the role allows; the choice of type offers only these types. A suggestion by a
  rule or a module for a type outside the role is shown as “The suggested type … is not available for your role” and is
  not filled in.
- The person processing the item gets suggested field values and related documents only for a type that the role allows;
  for a type outside the role the API responds in the same way as for a type that does not exist (since 0.32.2). When a
  module suggests a type outside the role, the note of the module does not show the omitted fields of that type, only
  the name of the suggested type as described in the previous point.

#### Changing a role

A change of a user's role, of the types of a role or of the groups takes effect **at the next page load** — without
signing out. The menu is built from the current role at every page load; documents that the new role does not allow
disappear from lists and search (for documents where the user is a participant, the detail and For approval remain). A
change of role is recorded in the audit (old → new role).

### Departments and approval workflow

**Administration → Departments.** A document belongs to one department, and the department determines the **approval
workflow**: levels (1st, 2nd …) with a name and approvers. A document submitted for approval goes through the levels one
after another; one approver is enough at each.

- Set the workflow up with the **Workflow** button of the department. A department without a workflow → the document
  cannot be submitted for approval.
- **Four-eyes rule** (Administration → Settings): on = neither the author nor the submitter of a document ever approves
  it; if excluding them leaves a level without an approver, the document cannot be submitted. Off = in small teams the
  author may approve it alone if they are an approver in the workflow.
- A deactivated department is not offered for new documents; its documents remain.

### Document types

**Administration → Document types.** A type has a name, a **code** (cannot be changed once created) and fields with the
data types text, number, date, amount with currency, select from list, reference to a department and reference to a
user; a field can be required.

- Changing the fields creates **a new version of the definition**; existing documents stay on their version.
- **Colour and icon** (since version 0.17) tell the type apart in document lists, in the detail and in search results: a
  colour from a palette of eight (with sufficient contrast in every theme), an icon from the list on offer. A new type
  gets them automatically (colours in turn, the icon based on the name, e.g. invoice, contract, order), and the
  administrator changes them in the form of the type. Changing the colour or icon **does not create a new version** of
  the type and is recorded in the audit with the old and the new value.
- For **Group in the menu** and the **Roles** column see [Roles and groups in the menu](#roles-and-groups-in-the-menu).
- **Linking** (since version 0.18) — the type's own number and the types whose numbers its documents cite, see [Linking
  documents](#linking-documents).
- **Business partners** (since version 0.22) — a switch that decides whether documents of the type get a business
  partner by company ID (IČO), VAT number (DIČ) or EU VAT number; changing it does not create a new version of the type.
  See [Business partners](#business-partners).
- Types are not deleted, only **deactivated**: a deactivated type is not offered for new documents, and its documents
  remain visible according to the roles as before.

### Classification rules and rules for field values

**Administration → Classification rules** (without AI, always confirmed by a person):

- **Classification rules** suggest the type and department of an Inbox item and, where set, the person to assign it to.
  The conditions concern the file name or the file text (contains any / contains all expressions, regular expression);
  expressions are matched as whole words regardless of case and diacritics. The **order** of the rules decides (the
  first one that matches).
- **Sender, Subject and Mailbox** (since 0.30, only for items from [email](#import-from-email)):
  - **Sender** is the sender of the message in which the attachment lies; for an attachment of a forwarded message, the
    sender of the forwarded message.
  - A full address (`invoices@acme.example`) finds only exactly this address, not `invoices@acme.example.test`.
  - An expression starting with an at sign (`@acme.example`) finds all addresses of the domain, but not of its
    subdomains (`a@x.acme.example`) or of `acme.example.evil.test`.
  - Expressions with an at sign are searched for **only in the address**, never in the name of the sender. A forged name
    “invoices@acme.example” with someone else's address therefore does not match the rule.
  - Words without an at sign (“Acme”) are searched for both in the name and in the address.
  - **Always write a domain with the at sign:** without it, `acme.example` also finds the unrelated domains
    `evil.acme.example` and `acme.example.evil.test`.
  - A regular expression is evaluated over the text “Name \<address\>”.
  - **Subject** is searched in the same way as the file text. A subject on several lines is treated as one line.
  - **Mailbox** is searched for in the name of the mailbox and in its user name (address). After a mailbox is renamed, a
    rule that looks for its old name stops matching; a rule also works for items of a deleted mailbox.
  - Files from the watched folder and uploaded files have no sender, subject or mailbox. They do not fulfil a condition
    on these, **but a negated condition holds for them**: “Sender does not contain spam” fits every file from the
    folder. A rule meant only for email therefore needs a Mailbox condition.
- **Rules for field values** of a document type find values in the text by a **label** (the word after the label, the
  line up to the column boundary, the whole rest of the line; the first, last or n-th occurrence; searching only after /
  before another label) or by a **regular expression** with one group. A field of the type date accepts `17.10.2026`,
  `17. 10. 2026`, `17. října 2026`, `2026-10-17`, `17/10/2026` and since 0.16.0 also the English notations
  `17 October 2026`, `17 Oct 2026`, `October 17, 2026`; a slash is read as day/month, and as month/day (`10/17/2026`)
  only where day/month does not give a valid date (`03/04/2026` is therefore 3 April). The AI module converts values in
  the same way.
- **Try it** checks the rules on pasted text without saving anything, since 0.30 also with the fields Sender, Subject
  and Mailbox (for a selected Inbox item they are taken from it); **Recompute suggestions** runs the rules again for all
  new Inbox items.
- Rules take precedence over the suggestions of the AI module, for field values **field by field**: a value found by a
  rule for the field is not overwritten by the module's suggestion, even if the module suggests a different one. The
  module fills in only the fields for which the rules found nothing. The rules of one field are tried from top to bottom
  as listed for the field, and the first one that gives a valid value wins. A badly set rule can therefore hide a
  correct AI suggestion; that is why the badge next to a value in the Inbox shows where it comes from ([Inbox
  items](#inbox-items)).

#### A wrong value from a field rule

When the Inbox suggests a nonsensical value for a field with the badge **suggested by a rule** (a word instead of a
contract number, a date from another place in the text), it was found by a field rule of the type. Correct it by hand in
the item, and the badge disappears. To keep the error from happening again, correct the rule:

1. **Find out what found the value.** The tooltip of the badge (on hover) shows the snippet of text in which the value
   was found. In Administration → Classification rules, in the **Try it** section, select an Inbox item (new items are
   offered) or paste a sample text, choose the type in the field **Document type for value suggestions** and click **Try
   it**. **Suggested field values** shows for each field the value, the evidence from the text and, for a rule with a
   label, also the **label** that found the value, the number of the occurrence and the note “in the limited part of the
   text” when the rule searches only after or before another label. A regular expression has no label.
2. **Correct the rule** in the settings of the document type, in the section **Automatic value detection**
   (Administration → Document types → Edit; an administrator also gets here from the detail of an Inbox item with the
   link **Edit field rules**) and save it with **Apply field rules**. Common causes:
   - **The label is the beginning of a longer label.** “Číslo smlouvy” (“contract number”) also finds “Číslo smlouvy
     kupujícího: …” (“the buyer's contract number: …”) and with the reading “Word after the label” returns “kupujícího”
     (“the buyer's”). Write the longer label above the shorter one in the same rule (labels and rules are tried from top
     to bottom), or use a regular expression whose group requires a digit.
   - **The word or date is in the text several times.** The rule takes the first occurrence in the whole text, so also a
     mention in the body of the contract, a deadline or a date in an annex. Limit the search with the field **Search
     only after the label** or **Search only before the label**, or choose another occurrence.
   - **Remove a rule that does not help.** The AI module can then fill in a field without a value from a rule.
3. **Verify the correction** with the **Try it** button again, on the same item and on several other texts of the same
   type, so that nothing gets worse elsewhere. Try it saves nothing and does not change Matches or Last match of the
   rules.
4. **Inbox:** values from field rules are not stored; they are computed from the text of the item every time the
   suggestion is loaded, so you do not need to run **Recompute suggestions** because of them. After you reload the page
   of the item (for a type chosen by hand, with the button **Suggest values for the selected type**), the value follows
   the corrected rule, and if the rule finds nothing, it is the suggestion of the AI module, provided the module sent
   one for the field. The button does not overwrite values that you have edited in the field. Documents that already
   exist do not change; a person corrects their value in the document detail.

### Inbox items

Files from the Inbox directory (see [Inbox directory (import)](#inbox-directory-import)) and, since 0.30, attachments
from mailboxes (see [Import from email](#import-from-email)) are in the **Inbox**. An item from email has the label
“Email: sender's address · subject” under its name (the tooltip of the label also shows the name of the mailbox). The
detail shows the rows Sender (“Name \<address\>”), Forwarded by (for an attachment of a forwarded message), Subject,
Message date and Mailbox, even after the mailbox has been deleted. An administrator **assigns** the item to a user (only
one whose role processes Inbox items), and the assigned user or an administrator **files** it: they check the type,
department, name and field values (a suggested value has the badge “suggested by a rule” when it was found by a field
rule of the type, or “suggested by a module”; the tooltip of the badge also shows the snippet of text in which it was
found; for values from rules an administrator sees the link **Edit field rules**, which opens the settings of the type
in a new tab, see [A wrong value from a field rule](#a-wrong-value-from-a-field-rule)) and choose:

- **File** — creates a draft document with this file as its attachment;
- **File and submit for approval** — the document is created and submitted straight to the approvers according to the
  workflow of the department; if it cannot be submitted (the department has no workflow, the four-eyes rule…), nothing
  is filed and the reason is shown next to the buttons.

An administrator can **discard** an item (the file stays in the archive) or **retry** taking it over. Content that has
already arrived is marked “Probable duplicate” (nothing is blocked). The state of the import is in Administration →
**Import**.

**Failed items from email** (an unacceptable attachment, a message over the limit) have no file and therefore no
Download either. Nor do they have **Retry**: taking over from the directory is repeated from the file in the archive,
whereas an attachment from email is taken over again only when the message is sent or forwarded again. No failed item
can be discarded (not even one from the directory), only a new one. In the Failed items list on the Import page, they
have the name of the mailbox in the Source column and the sender and subject in the “File location” column.

### Application settings

**Administration → Settings** contains the four-eyes rule (see [Departments and approval
workflow](#departments-and-approval-workflow)); a change also applies to documents in progress and is recorded in the
audit. Since 0.29 the panel **Nightly archive check** is below Services at startup ([Nightly archive
check](#nightly-archive-check)).

**Bulk changes** (since 0.31, a panel below Nightly archive check) — the field **Most documents in one change**: how
many documents a single [bulk change](#bulk-changes) in the Documents list may change, both ticked ones and all by the
filter. A whole number 1–1,000, 500 by default; it is saved as soon as the value is changed. A change of the limit is
recorded in the audit (key, previous and new value); saving without a change records nothing. The limit does not
restrict undoing a change, and a new value does not affect a running change. Every signed-in user sees the value in the
selection bar (“At most 500 documents can be changed at once.”), but nothing else from the settings. The upper bound of
1,000 keeps the preview of a large change under the usual 30 s of a web request: on a small server, the preview of a
field change takes about 10 ms per document.

**Our company** (since 0.19.0) — the company ID (IČO) and VAT number (DIČ) of your own company, up to 5 rows for a group
of companies (the button Add a company). Contexico uses them to tell your company apart from the **business partner**
(the supplier or the customer) on documents and to compare the business partners of linked documents ([Linking
documents](#linking-documents)). It applies to all users.

- **Our company empty = no check of the business partner.** Your own company ID is on almost every document, so without
  Our company the business partner would “match” everywhere. Until it is filled in, the detail shows neither the
  Business partner row nor the business partner badges, the “To review” filter is empty, and the administrator sees in
  Linking of the type and in the document detail an unobtrusive prompt **“Fill in Our company in Settings”**. Clearing
  Our company hides the comparison at once.
- **How values are stored:** they are saved in the same form in which Contexico reads them from documents — upper case
  without spaces, a company ID with 5–7 digits padded with zeros on the left (`1234567` → `01234567`); a company ID may
  also have 9–12 digits or be a foreign number of letters and digits. The form refuses, with an explanation, a value
  that cannot be a company ID or a VAT number (e.g. a company ID with fewer than 5 digits); a VAT number in the form
  `CZ…` belongs in the VAT number column. A repeated row is saved once.
- **The audit** records only that Our company was changed and the number of rows (“changed the setting Our company
  (rows: N)”) — never the company ID or the VAT number.
- **After every change** a queue job recomputes the consistency check of all active links — only from the stored company
  IDs, VAT numbers and metadata, the texts of documents are not read again — and records one entry in the audit
  (“rechecked the links after the setting Our company changed (links: N)”). Until the job finishes, the badges may show
  the previous state. Saving without a change does not start the recomputation. Since 0.22.0, when Our company is filled
  in, the job first reassigns the automatic [business partners](#business-partners) of all documents from the computed
  company IDs and VAT numbers (also without reading the texts).
- On an archive with real documents, filling it in for the first time is a mass change (badges and marks to review on
  many links): make a backup first and follow [Updating to 0.19](#updating-to-019).

**Remembered business partner names** (since 0.19.0). Some documents give neither the company ID nor the VAT number of
the business partner — typically an invoice with only our company ID in the Customer block and the supplier given only
by name. Such a document has no business partner, so the business partner cannot be compared on its links (neither the
badge “partner matches” nor “different partner”), and [AI hints of related documents](#linking-documents) look for
candidates for it only by date and subject. A remembered name gives it a business partner: a document whose text
contains an approved name gets the company ID and VAT number stored with that name.

- **The author proposes it after Link.** When a user adds a link in the detail of a document without a business partner
  (Add a related document, Link at a candidate of a reference, or Link at an AI hint) to a document that gives the
  business partner of one company, the detail offers **Remember the business partner name**. The offer is only for the
  person who has just added the link, and only when Our company is filled in; nothing is stored because of it (Not now
  closes it). The user types the name or pastes it from the attachment exactly as it is in the text of the document (the
  detail does not show the text of the attachment); the company ID and VAT number are taken from the linked document,
  never from the form, and must not belong to Our company. The button **Propose to the administrator** only proposes the
  name — it applies only after approval.
- **The administrator approves** in Administration → Settings → **Remembered business partner names**: for each name
  they see its state (awaiting approval / approved), the company ID and VAT number, who proposed it and on which
  document, which document the company ID / VAT number comes from, and the number of documents. The administrator uses
  **Approve** or **Delete** on a proposed name and deletes an approved one (with confirmation; documents that had a
  business partner only from the name lose it). The administrator can also **add** a name — the name and the company ID
  or VAT number of **one company** (the company ID and a Czech VAT number `CZ` + 8 digits must match, otherwise “The
  company ID and the VAT number belong to two different companies”), never of Our company; an added name applies at once
  and its presence in documents is not verified. Approval is refused if the company ID or VAT number of the name has
  come to belong to Our company in the meantime.
- **How a name is looked for in a document:** in the text of attachments as **whole words** (not inside a longer word; a
  line break counts as a space), regardless of case and diacritics just as in search (“Dvořák” = “Dvorak”). The letters
  **đ, ħ, ı, ŀ, ł, ø, ß and ŧ**, however, must match exactly (the name “Łódź” is not found in the text “Lodz”), because
  search distinguishes them too. When a name is proposed, Contexico verifies that the text of the document contains it
  in this way; otherwise it answers “The text of this document does not contain such a name”.
- **Minimum length:** at least two words or 6 characters, and at least one word that search indexes (3 or more
  characters, not a stop word) — a short word would assign the business partner to random documents. The same name
  (regardless of case and diacritics) can be remembered only once.
- **A name never overrides a company ID or VAT number from a label, from a field or from the document name.** It is used
  only for a document that gives no company ID or VAT number other than those of Our company; if its own appear later (a
  corrected field, a new attachment), the name stops being used.
- **The number at a name:** for an approved name “Documents that got their business partner from the name: N” — the
  documents that really take their business partner from the name (documents with their own company ID or VAT number are
  not counted); for a proposed name “Documents whose text contains the name: N” — the documents that approval will
  recompute.
- **Recomputation:** approving, adding and deleting recompute in the queue **only the documents whose text contains the
  name** (a phrase in the full-text index; on deletion also the documents that had the company ID / VAT number from the
  name) — their company ID / VAT number, links and consistency check. The rest of the archive is not read. On an archive
  with real documents, a common name means a mass change: make a backup first. Approved names also apply to Inbox items
  (the business partner badge and the candidates of AI hints).
- **The audit** records proposing, approving, adding and deleting as a settings event that only administrators see, with
  the number of recomputed documents — never the name, the company ID or the VAT number.

### Appearance

In **Administration → Settings → Appearance** the administrator chooses one of three themes. The chosen theme applies to
**all users** and to the sign-in page, and takes effect when the page is reloaded. Custom colours, a logo or CSS cannot
be set.

| Theme | Description |
|---|---|
| **Teal** (default) | Dark teal side panel and header, light background. |
| **Light** | White panel and header with a thin divider and a teal accent. |
| **Dark** | Dark background and panels, softened light text. Easier on the eyes. |

Clicking a card only **shows the theme as a preview** in your window. It is saved only with the **Save** button, and
**Cancel** brings back the saved theme; an unsaved preview also disappears when you leave the page. The change is
recorded in the audit with the old and the new value (`appearance.theme`). The colours of all themes meet the WCAG AA
contrast. Printing and PDF export always use the light theme. The browser's “dark mode” setting does not change the
theme — the administrator chooses it.

### Language

Since 0.21.0 the interface is in Czech or English. Each user chooses their own language; the administrator sets only the
**default language of the instance**. There are no other languages yet.

**Where the language is chosen**

- **The top bar** — a button with a language icon and the code `CS` / `EN` next to the name, before Sign out. It is on
  every page after sign-in, including Change password with a temporary password. The menu shows Čeština and English
  (each language in that language, the current one ticked) and can also be used with the keyboard. Choosing the other
  language is **stored with the account** (the user's own choice) and in a browser cookie, and the page is loaded again;
  clicking the language that is already displayed stores nothing. If it cannot be saved, “The language could not be
  changed…” is shown.
- **The sign-in page** — below the form there is a link to the other language (English on the Czech page, Čeština on the
  English one). Clicking it only writes a browser cookie and loads the page again; nothing is stored with the account.
- **The default language of the instance** — **Administration → Settings → Default language**, only for administrators.
  The options are **As installed** (with the language from `APP_LOCALE` in brackets), Čeština and English, and the
  button is **Save default language**. The change takes effect at the next page load. It is recorded in the audit as a
  change of the setting `default_locale` with the old and the new value (an empty value = As installed); saving without
  a change records nothing.
- **The language of another user** cannot be set by an administrator, and the list of users does not show the language.
  Anyone who chooses a language in the top bar has their own choice permanently and can only switch it to the other
  language. An account can be returned to “no choice” only through the API (below).

**Order.** The language is determined at every request as follows:

1. the account's own choice (the top bar);
2. the browser cookie `contexico_locale` (written by choosing a language in the top bar or with the link on the sign-in
   page, and by signing in to an account with its own choice; the last of these in this browser applies);
3. the default language of the instance.

Contexico does not read the language of the browser or of the system (the `Accept-Language` header). On the screens, a
change of the default language therefore shows only for users without their own choice and in browsers without the
language cookie.

**The default language of the instance** applies to:

- users without their own choice and without the cookie, and the sign-in page in a new browser;
- the currency prefilled with amounts in the document form, in the Inbox and in bulk changes: CZK for Czech, EUR for
  English. Another currency is chosen with the amount; saved documents do not change. The filter of the Documents list
  uses it only until someone filters by a currency in that browser;
- the separators in the CSV files of reports ([CSV export](#csv-export));
- the responses of the external API to modules ([Module texts in English](#module-texts-in-english)).

**`APP_LOCALE`** (in `.env`, `en` or `cs`, `en` by default; before 0.34.5 `cs`) is the language of the installation:

- It is the **initial value of the default language**. It applies until the administrator saves something in Settings,
  or when they choose As installed. A saved choice of Čeština or English also applies after a later change of
  `APP_LOCALE`; As installed follows the change (after a change of `.env`, run `php artisan config:cache` as always).
- **At installation it determines the stored names of the system roles:** `cs` = Správce and Uživatel, `en` =
  Administrator and User. The [first setup in the browser](#first-sign-in) renames them to the language chosen there and
  saves it as the default language. A later change of `APP_LOCALE` does not rename them. On the screens the system roles are shown
  in the language of the reader (below); the stored name can be seen in the texts of the audit.
- **Commands on the server** (`php artisan contexico:doctor`, `contexico:install`, `contexico:demo-seed`), the queue and
  the scheduler always run in `APP_LOCALE`. The default language from Administration does not change them (a note in the
  panel says so too).

**API**

- Requests with a user's token get texts (mainly the field messages in 422 responses) in the language of the user, in
  the same order as in the browser. `GET /api/me` returns the user's own choice in `data.locale` (`null` = no choice)
  and the language of the request in `meta.locale`. `PUT /api/me/locale` with the body `{"locale": "en"}` changes the
  choice and `{"locale": null}` deletes it; this also works with a temporary password, and nothing is recorded in the
  audit.
- The default language is read and changed by `GET` / `PUT /api/admin/settings` in the field `default_locale` (`null` =
  As installed); the language of the installation is in `meta.install_locale`.
- The external API for modules (`/api/ext/v1`) always responds in the default language of the instance. A module gets
  neither the language of the user nor the cookie.
- Machine messages of the API (e.g. `Invalid credentials.`, `Logged out.`) and error codes stay in English.

**CSV of reports:** the separators follow the default language of the instance and are the same whichever administrator
downloads the CSV — semicolon and decimal comma for Czech, comma and decimal point for English. Column headers, statuses
and other texts in cells are in the language of the person who downloaded the CSV, and dates are always YYYY-MM-DD. So
also choose the default language by the separators that Excel expects in your organisation.

**Roles.** On the screens (the top bar, Users, Roles) the system roles are shown in the language of the reader: Správce
/ Administrator always, Uživatel / User only until you rename it. A renamed User role and custom roles have their own
name in all languages.

- **Reserved names:** Správce, Administrator, Uživatel and User (regardless of case and diacritics, so also “spravce” or
  “USER”) belong to the system roles. A new role cannot be given these names, nor can another role be renamed to them —
  the form answers “This name belongs to a system role (Administrator or User) in one of the interface languages”.
- **Exception:** you may rename a renamed User role back to Uživatel or User, and it is then translated again. When an
  administrator working in English saves the form of the role Uživatel with the name User, the role is not renamed. The
  Administrator role cannot be edited at all.
- **A custom role with such a name** from before 0.21.0 stays and can still be saved as long as its name does not
  change. It is, however, shown under its own name, so it gets confused with the system role — we recommend renaming it.

**Formats in English.** Dates, times and numbers are shown according to the interface language. English uses the
American format (en-US): date `10/15/2026` (month/day/year), time in the 12-hour format (`3:45:00 PM`), number with a
comma between thousands and a decimal point (`12,345.5`). Dates and amounts in the document history have the same format
(`10/15/2026`, `12,345.50 CZK`); Czech is unchanged (`15. 10. 2026`, `12 345,50 CZK`).

- **Writing numbers and amounts** in the document form and in the Inbox: in English a decimal point, and a comma only as
  a thousands separator after every three digits (`1,250.50`). The form refuses the notation `1,25` as a field error; it
  never takes it as 125. Czech is unchanged (decimal comma). The placeholder in the field shows a sample (`1 250,50` /
  `1,250.50`). The currency prefilled with a new amount follows the [default language of the instance](#language), not
  the language of the user: CZK for Czech, EUR for English.
- **The calendar at date fields** is the calendar of the browser. Its language and the order of day and month follow the
  settings of the browser or the system, not the language of Contexico.

**What is not translated**

- Data entered by people: the names of document types, fields, departments, menu groups and custom roles, documents and
  their values. Demo data (`contexico:demo-seed`) are created in the default language of the instance and are not
  translated afterwards ([Trying it with demo data](#trying-it-with-demo-data)).
- Role names stored in audit events (e.g. when a user's role changes) and the stored copy of the module name at its
  token (`api_clients.name`). The rest of the audit text is put together only when it is read, so everyone reads the
  same event in their own language.
- The AI module: the reason for a suggestion is always in Czech, the summary in the language of the document.
- Module texts without an English variant, including the options of a select setting without `label_en` ([Module texts
  in English](#module-texts-in-english)).
- Machine messages of the API and the error page of a non-existent address (“Not Found”) are always in English.

**The cookie `contexico_locale`**

- It carries only the language code (`cs` or `en`), nothing about the user. It is valid for a year and has
  `SameSite=Lax` and, on HTTPS, `Secure`. It is written by the JavaScript of the page, so it is neither `HttpOnly` nor
  encrypted. The server never writes it and ignores an invalid value.
- The browser writes it in only two cases: after a language is chosen (the top bar, the link on the sign-in page), and
  after sign-in according to the account's own choice, if the account has one. Neither loading a page nor signing out
  changes it.
- **A shared computer:** after signing out, the sign-in page stays in the language of the last signed-in user with their
  own choice. The next user without their own choice takes over this language, because the cookie takes precedence over
  the default language. Anyone who always wants the same language chooses it in the top bar — it is stored with the
  account and takes precedence over the cookie (if the page is already in that language, they switch to the other
  language and back; choosing the displayed language is not stored). Otherwise the link below the sign-in form switches
  the language.

### Audit

**Administration → Audit** records every change (append-only): documents and attachments, approvals, the Inbox, rules,
users and roles, groups and types, settings, modules. Changes that are not secret have the old and the new value;
passwords, tokens and API keys are never recorded (for keys only “set / changed / removed”). Users see the history of
their documents in the document detail, an administrator sees the whole audit with filters. A CSV export from
[Reports](#reports) is recorded as `report.exported` (module, report, parameters, number of rows, without values), and
only administrators see it. Likewise, only administrators see, since 0.25.0, the record of [AI in the document
detail](#ai-in-the-document-detail) `document.assistant_used` (without the text of the question, the answer or the
document): it is in the Audit and in the audit of the document, but not in the document history. Personal filters of
users ([My filters](#my-filters), since 0.26.0) are not recorded in the audit, and neither is the choice of language.
Since 0.31.0, document events from a [bulk change](#bulk-changes) have the label **Bulk change** in the document
history, in the audit of the document and in the Audit (for an undo **Undo of a bulk change**) and `batch_id` in the
context. The events of a whole bulk change (`document_batch.completed`, `document_batch.undone`,
`document_batch.stopped`, `document_batch.failed`, one per change with the final counts) are seen only by administrators
— not even the author of the change has them in Recent activity. Since 0.33.0 every attempt to connect a Microsoft 365
mailbox is recorded as `mailbox.connected` with the result and the error code, never with the signed-in account or a
token ([Microsoft 365 and Exchange Online](#microsoft-365-and-exchange-online)).

### Document summary

Since version 0.15.0 every document has an optional field **Summary** (at most 600 characters of plain text): what the
document is about. The [AI module](#ai-module) suggests it for an Inbox item, or the user writes it when creating and
editing a document (only the author and the administrator may edit it, like the other fields; the change is recorded in
the audit with the old and the new value). In the document detail the Summary block is shown only when it is filled in —
or, since 0.25.0, when the author or the administrator may have the AI suggest a summary in it ([AI in the document
detail](#ai-in-the-document-detail)). The author or the administrator saves such a suggestion with the Save button **in
every state of the document**, including in approval and approved; the Edit form still changes the summary only for a
draft and a rejected document.

**Search** goes through the summary as another source next to the name, the metadata and the text of attachments, in the
same query and with the same rights (whoever sees the document sees the summary). The score of a word is the best match
from the name, the metadata and the attachments **plus W × the match in the summary**; the weight W is
`SEARCH_SUMMARY_WEIGHT` in `.env` (2 by default, 0 = the summary is searched but does not affect the order). The result
shows “summary” as the source of the match.

**Limitations:** the summary by itself **does not solve inflection**; common endings have been handled by search since
0.16.0 (see [Search](#search)), but changes inside the stem (the Czech “pes / psa”, dog) have not. The summary helps
where the topic you look for does not occur in the text of the document at all or is scattered (“dog food” for a
contract that has only a list of items in an attachment). Search by meaning is the aim of a separate prototype; no
function of Contexico depends on it.

For documents created before 0.15.0 the summary is **not filled in afterwards** (it would cost tokens); filling it in
for all of them at once is a possibility for the future and the administrator's decision. Since 0.25.0 the author or the
administrator can have it suggested one document at a time in the document detail ([AI in the document
detail](#ai-in-the-document-detail)).

### System status and indexing

- **Administration → System status** — the same checks as `php artisan contexico:doctor` (PHP, database, storage, OCR
  tools, queue and scheduler, configuration, directories, since 0.30 mailboxes, since 0.29 the archive) and failed queue
  jobs with “Retry failed jobs”.
- **Mailboxes** (since 0.30, [Import from email](#import-from-email)):
  - The system check has the row **Mailboxes** (area Mailboxes) before the Archive row. It shows only counts, e.g.
    “Mailboxes switched on: 2, the last fetch without an error.”
  - **A warning** when a switched-on mailbox ended with an error or has a warning (an action failed, a server without
    MOVE), or when the password of a mailbox cannot be read.
  - **Never an error:** `contexico:doctor` does not end with code 1 because of a mailbox, and `contexico:install` does
    not stop because of one.
  - Without mailboxes the row is all right (“No mailbox.”).
  - Next to “Last import (folder scan)” there is the row **Last fetch from mailboxes** when a mailbox is switched on or
    has already fetched something. `GET /api/admin/system-status` returns the same in the field `mail` (switched-on
    mailboxes, numbers of errors and warnings, the time of the last run).
  - Since 0.33 the row counts a switched-on Microsoft 365 mailbox without a valid sign-in as a mailbox with an error,
    and the area has two more checks: **the redirect URI for Microsoft 365** (only when a Microsoft 365 mailbox exists;
    it warns when there is no https, outside production mode too) and **the test sign-in addresses** `MAIL_MS_TEST_*` (a
    warning; they belong only on a development instance) — [The address of Contexico and
    https](#the-address-of-contexico-and-https).
  - Since 0.33 only the administrator has the card **Mailboxes** on the Dashboard, when a switched-on mailbox is not
    fetching ([Mailbox state and errors](#mailbox-state-and-errors)).
- **Full-text index** (since 0.33): after the row “Full-text indexes exist.” the Database area has a check that the
  index really finds what it contains (`db_fulltext_fresh`):
  - The check only reads. From every table with a full-text index (`documents` – name, searched text and summary,
    `document_file_texts` – texts of attachments, `counterparties` – partners) it takes at most the 1,000 most recently
    changed records, the 100 newest and 100 spread over the whole table. For each it looks for words from the first 500
    characters of its own text, starting with the one that is rarest in the sample. On an archive with 20,000 documents
    and 20,000 attachment texts it takes about 1.5 s; the page runs it when it is opened and with the Refresh button.
  - **A warning** (never an error) when the index does not find a record: “The full-text index does not find some
    records (not found: N, sampled: M; tables: …)”. Search leaves such documents out. The remedy is in
    [Troubleshooting](#troubleshooting) (the row Search does not find new documents).
  - A record without a word that the index stores (only words shorter than `innodb_ft_min_token_size` or stop words) is
    not tried. The check need not catch a single lost record outside the sample.
- **Administration → Indexing** — the state of text extraction from attachments, errors and “Retry failed” (see [Text
  extraction and OCR](#text-extraction-and-ocr)).
- **Archive check** (since 0.29, [Archive check](#archive-check)):
  - System status has the section **Archive check** after the Queues section: the last and the next check, the progress,
    a summary by rows, errors and warnings with a link to the document, and the buttons **Run a full check** and **Add
    missing thumbnails** ([Archive check in System status](#archive-check-in-system-status)).
  - The last row of the system check is **Archive** (`archive_check`), based on the last finished check: error, warning
    or all right; until a check has run, it is all right ([Severity of findings and the Archive
    row](#severity-of-findings-and-the-archive-row)).
  - Indexing has the block **Stuck and unprocessed** with the button **Requeue stuck and unprocessed attachments** and,
    for the error “the file is missing from the storage”, a link to Archive check ([Stuck texts and missing files in
    Indexing](#stuck-texts-and-missing-files-in-indexing)).
  - The **Attachments** row in the Queues section also counts the batches of the archive check (normally at most one
    waiting and one in progress, after a crash of a batch also its repetition). The time “last started” is written only
    by attachment jobs, so a running check does not hide a stuck attachment queue.
- **Queues** (since 0.28, [Queue and scheduler](#queue-and-scheduler)):
  - The **Queues** section in System status shows “Light jobs — waiting N, in progress M” and “Attachments (text, OCR,
    thumbnails) — waiting N, in progress M, oldest waiting X min, last started HH:MM” (a start on another day also with
    the date, without a record “none started yet”). The job of a crashed worker counts as waiting — from the end of the
    `retry_after` period; jobs waiting for another attempt do not count towards “oldest waiting”. The number “Jobs
    waiting in the queue” still adds up both queues. The page shows only counts and times, never file names or the
    content of jobs; `GET /api/admin/system-status` returns the same in the field `queues`.
  - The **Attachment queue** check (`queue_extraction`): the warning “The attachment queue is stuck: … for more than 10
    minutes and none has started.” when **at the same time** an attachment job has been waiting for more than 10 minutes
    **and** no attachment job has started in the last 10 minutes. During a large batch the last scan legitimately waits
    tens of minutes, so the warning appears only when nobody takes jobs from the queue — typically the attachment worker
    is missing, or the old supervisor is still running after the update to 0.28. Never an error; `contexico:install`
    does not stop because of it. With `EXTRACTION_TIMEOUT_SECONDS` above roughly 570 s the warning may also appear for a
    while during a very long scan.
  - The **Services supervisor** check (`supervisor_generation`): a warning when the services supervisor runs an older
    version that does not know the new queue options (an update without restarting the supervisor, [Updating to
    0.28](#updating-to-028)). A supervisor that is not running (the queue under systemd or supervisor) is all right. It
    reads only the state file of the supervisor.
  - “Retry failed jobs” returns text, OCR and thumbnail jobs to the attachment queue.
  - **Bulk changes** (since 0.31, [Bulk changes](#bulk-changes)): a part of a bulk change in the queue, as well as the
    recomputations of Linking and the webhook deliveries that the change queues, count as light jobs (“Light jobs —
    waiting N, in progress M”). System status has no row of its own for a bulk change; the Documents page shows the
    progress. A part that failed three times is among the failed jobs, and “Retry failed jobs” is safe for it: a part of
    a change that is no longer running changes nothing.
- **Text of Office documents** (since 0.27, [Text of Office documents](#text-of-office-documents)):
  - System status and `contexico:doctor` have a check of the PHP extensions for Office text (`zip`, `xmlreader`). In the
    terminal it checks the command-line PHP, in System status the PHP of the web server — both need them (the web to
    recognise files, the queue to read the text). A missing extension is **a warning**, not an error, and
    `contexico:install` does not stop because of it; the advice names the package (`php8.3-zip`, for `xmlreader`
    `php8.3-xml`).
  - A missing `prlimit` gives the warning “The prlimit tool is missing; Office text is read without a memory cap.” —
    even with thumbnails switched off. With thumbnails switched on, the warning about thumbnails remains too; each has a
    different consequence and advice.
  - Indexing checks the PHP for reading Office text (`PHP_CLI_BIN`, otherwise the default one) with the same command
    that is used for reading (under `prlimit` and the memory limit), and shows a warning when it lacks `zip` or
    `xmlreader` or when it cannot be started (a wrong path in `PHP_CLI_BIN`, PHP does not start under the memory limit).
    On a server with several PHP versions and without `PHP_CLI_BIN`, the web server may check a different PHP from the
    one that the queue runs — so set `PHP_CLI_BIN` there. Neither the page nor the API shows the path to PHP.
  - When Office attachments or Inbox items in the state New are waiting for their text to be filled in, Indexing shows
    the note (not a warning) “Office text waits to be filled in – attachments: N, new incoming items: M. Fill it in with
    the command `php artisan contexico:index-files --skipped`”. Without such records the note is not shown.
- **Modules in System status** (since 0.14.1) — every active module has a row with the state **ok / warning / error**,
  the time of the last successful delivery of an event, the number of pending and failed deliveries and, for modules
  with the permission `usage:write`, the time of the last usage report. The state is computed only from the data of
  Contexico (the webhook queue and the usage reports); the module is not called:
  - **warning** — the delivery of an event failed in the last hour, or an event has been waiting for delivery for more
    than 10 minutes;
  - **error** — the last 5 deliveries failed, or nothing has been delivered for 24 hours although events are waiting
    (the oldest undelivered event since the last success is older than 24 hours);
  - a module without events is ok, with the note “Nothing delivered yet.”

  A warning and an error come with advice according to the last error: the module is not responding (is its service
  running?), the address is in a private network (`MODULES_ALLOW_PRIVATE_NETWORK`), the module returns an HTTP error
  (its log, the secret from the last activation), or events are not being sent at all (are the scheduler and the queue
  running?). Only the host of the module's address is shown — never the path, the parameters or the credentials. One
  line at the module in Administration → Modules shows the same state; ordinary users do not see it (not in the Inbox
  either). The thresholds are constants of the class `App\Modules\ModuleHealth` (`FAILED_WITHIN_SECONDS`,
  `PENDING_AFTER_SECONDS`, `FAILED_IN_A_ROW`, `NO_SUCCESS_SECONDS`), and `GET /api/admin/system-status` returns the same
  data in the field `modules`.

## Uploading attachments

Applies since version 0.32.0. Attachments are added in the **Attachments** panel in the document detail (only for a
document that can be edited: Draft or Rejected, by the author or an administrator) and in the form for a new document.
Attachments are not added when editing a document.

- **The field “Drag files here or Choose files”:** just drag files from the desktop or from your mail program into the
  field with the dashed outline. When you drag files over the page, the field is highlighted, more strongly while you
  are over the field itself. Clicking the field or Choose files opens the file selection. The page ignores a file
  dropped outside the field, and the browser does not open it in a new tab. An image or a link dragged within the page
  (e.g. an attachment preview) does not highlight the field and is not added.
- **Ctrl+V:** outside a text field it adds files from the clipboard to the list and announces it to screen readers too
  (“Pasted from the clipboard: …”). A screenshot gets the name `pasted-YYYY-MM-DD-HHMMSS.png` (local time); a file with
  a name of its own keeps it. In a text field (e.g. Name) Ctrl+V pastes text as before. The clipboard is read only on
  Ctrl+V, and the browser does not ask for any permission.
- **A list before uploading:** dropped, chosen and pasted files are first loaded into a list with the name, size and
  state. Each can be removed with its cross. They are uploaded only after **Upload** (the detail) or **Save** (the
  form).
- **A preliminary check in the browser:** a file that has a type that is not allowed, is empty, is larger than the limit
  or exceeds the number of attachments is marked in the list at once with the reason and is not sent. The texts are the
  same as from the server; only for a file that is too large does the browser show “The file is larger than the allowed
  limit.” The content of the file (a fake PDF, a password, an old Office format) is judged by the server only after
  uploading. The server always decides.
- **One by one with progress:** files are uploaded in the order of the list, each with a percentage and the state
  Waiting, Uploading, Done or Error with the reason. An error in one file does not stop the others. After a network
  failure, when the storage is unavailable and at the limit there is **Retry**; a refused type or content can only be
  removed. A file that is being uploaded cannot be interrupted.
- **The detail** refreshes the table of attachments, the preview (the first attachment is shown) and the document
  history after uploading without reloading the page. If someone submits the document for approval in the meantime,
  uploading stops, the remaining files get the reason “The document can no longer be edited.” and the field disappears.
  A document that cannot be edited has no field, and neither dropping nor Ctrl+V adds anything.
- **The form for a new document:** Save saves the document and then uploads the list. When everything succeeds, the
  detail opens. When something fails (including a file refused by the preliminary check), the document stays saved and
  the form shows the message “The document was saved, but some attachments could not be uploaded.” with the reason for
  each file and the link Document details. The list stays below it; Retry uploads the file to the saved document.
- **Leaving the page:** when the list contains files that can still be uploaded, or an upload is in progress, the
  browser asks before you leave.

### Upload limits

| Variable | Default | Meaning |
|---|---|---|
| `DOCUMENTS_MAX_FILES` | `20` | the most attachments per document; the preliminary check adds up the attachments of the document and the list |
| `DOCUMENTS_MAX_FILE_SIZE_KB` | `20480` (20 MB) | the largest attachment |
| `DOCUMENTS_UPLOADS_PER_MINUTE` | `20` | uploads per minute per user |

- **The upload limit:** once it is used up, the server answers “too many attempts”. The file then shows the countdown
  “Waiting 35 s (limit)” according to the server (60 s without that information) and is uploaded by itself. When the
  server refuses it because of the limit three times in a row, it ends with an error and Retry, and uploading continues
  with the next file. Every upload request that the server processes counts towards the limit, even a file that it
  refuses as invalid; a request refused because of the limit does not count, and waiting does not extend the limit. With
  the default values (20 per minute, at most 20 attachments) waiting does not normally occur.
- The allowed types are set by `DOCUMENTS_ALLOWED_TYPES` ([Inbox directory (import)](#inbox-directory-import)); the
  field and the file selection offer them by themselves.

### Upload restrictions

- **PDF preview:** the page does not catch a file dropped directly on the PDF preview in the right-hand column. The
  browser opens it in a new tab and the document stays unchanged. Drop the file on the field in the Attachments panel.
- **The limits of PHP and the web server** must be at least `DOCUMENTS_MAX_FILE_SIZE_KB`: `client_max_body_size` in
  nginx, `upload_max_filesize` and `post_max_size` in `php.ini` ([Web server (nginx and
  PHP-FPM)](#web-server-nginx-and-php-fpm)). The preliminary check does not know them. Above `upload_max_filesize` the
  file shows the server's text “The file failed to upload.” (it may be larger than the server allows), above
  `post_max_size` “The file is too large.” and above `client_max_body_size` “The file is too large.” or “The server is
  unavailable. Check your connection and try again.” `php artisan contexico:doctor` reports low PHP limits.

## Search

Applies since version 0.16.0. **Since version 0.24 you search directly in the Documents list**; the separate Search page
and its menu item no longer exist.

**Where to search.** You search only **with the search field in the header**; the Documents list has no field of its own
(since version 0.24.1). On the page of the list — even when you open it from a type or a group in the menu (Invoices,
Contracts, Orders…) — the field in the header searches directly in the open list: without loading the page, with all its
filters, after Enter, not while you type. The field shows the searched text of the list even after the page is reloaded
and after you return with the Back button; the cross in the field clears only the text, and an empty field cancels the
search. The checkbox **Search literally** and the search help are above the list as long as a text is entered. On other
pages the field in the header leads to the list; from the document detail it takes that document along as context (for
sentences such as “for this invoice”). In a narrow window (up to 800 px) the field in the header has a row of its own
across the full width. The searched text and its options are in the page address, so they can be bookmarked. Old links
and bookmarks `/search?…` lead to the list with everything that the Search page read from the address (text, type,
department, status, Search literally, Search only, context document, page); a user who is not signed in ends up on the
Dashboard after signing in, as with other pages.

**Filters and sorting.** All filters of the list apply to search — type, group, department, status, author, Linking,
business partner, date created and field values ([Filters of the Documents list](#filters-of-the-documents-list)) — and
they also apply to the blocks Linked with and Found through a link. Above the results there is the number of documents
found and the **Sort** menu: **Best match** (the default), **Newest first** and **Oldest first**; without a text the
list sorts from the newest as before. Every row (in the table and in cards) shows **Found in** (name, metadata, summary,
attachment, document number) and a snippet with the words highlighted. **Reset filters** also clears the searched text.
An empty field does not search; a text without a usable word shows the message “Enter at least one word with at least 3
characters.” When the context document has disappeared in the meantime or the user has lost access to it, a message is
shown and the whole archive is searched. Searching with a text is limited to **60 queries per minute per user**
(`SEARCH_PER_MINUTE`, the same value as for the dialog Add a related document; each has its own counter).

**What is searched.** The document name, the metadata (field values), the summary and the extracted text of active
attachments (PDF, OCR of scans and images, since 0.27 also Office and LibreOffice documents — [Text of Office
documents](#text-of-office-documents)) — all in one query and with the same rights as the document list (only someone
who may see a document finds it; the numbers of results count only visible documents). A word is matched from the
beginning of the word; words shorter than `innodb_ft_min_token_size` (3 characters by default) and InnoDB stop words
(the, with, for…) are left out. Full-text operators (`+ - < > ( ) ~ * @`) are ignored.

**The order of results.** Words without quotation marks are **optional**: a document is found when it contains at least
one of them. At the top are the documents that contain **all** words of the query, below them documents with **some** of
the words (more matching words = higher), always sorted by relevance (for the weight of the summary see [Document
summary](#document-summary)). The words may be in the name, in the metadata and in different attachments. Text in
quotation marks is an **exact phrase** within one source, and the document must contain it; the same applies to a date
in the query.

**Word forms.** A common ending is cut off from longer words (a fixed list for Czech, e.g. -ové, -ých, -ách, -ami, -y,
-u, and for English -s, -es, -ies, -ed, -ing; the beginning of the word must have at least 4 letters) and the beginning
of the word is searched for: in Czech “tonerových kazet” finds “tonerové kazety” (toner cartridges) and “svářečské
kukly” finds “svářečská kukla” (welding helmet), in English “invoices” finds “invoice”. Words with digits and phrases in
quotation marks stay exact.

**Document type in the query** (since 0.19.0). If the query contains **exactly** the name of an active type or one of
its search words (Administration → Document types → Edit → Linking → Search words), search reads it as a filter:
“contracts for office chairs” or, in Czech, “hledám smlouvy na kancelářské židle” returns only contracts. The type word
(and filler words at the start of the query such as “hledám” or “find all”) is left out of the searched words, and the
rest of the query is searched as before. Above the results there is the chip **Type: Contract ×** (the tooltip of the
chip shows the word that it was created from).

- **The cross** on the chip or the button **Search literally** (also the checkbox of the same name above the list)
  searches for the whole query again as text, without interpreting it; the choice stays in the page address.
- A whole word or phrase is compared regardless of case and diacritics; abbreviations written in capitals in Search
  words (e.g. “PO”) must be in capitals in the query too. A word that belongs to several types gives one chip with all
  of them.
- Only the types that the user's role allows are read (all active types for an administrator); in a group opened from
  the menu only the types of the group (a word of another type is searched as text). In the list of a single type, type
  words are not read.
- **Another form of the word** (the Czech “fakturách” and “smlouvách”, the English “invoiced”) does not apply the
  filter; it only offers the link **Search only: Invoice**. The link searches again **with the filter of this type** and
  **leaves the offered word form out of the searched words** — “hledám ve fakturách licence monitoringu” (I am looking
  in invoices for monitoring licences) then searches only for “licence monitoringu” among invoices. Above the results
  there is the chip **Type: Invoice ×** as for an exact word; the cross or Search literally searches for the whole query
  again as text. The choice stays in the page address, and a new search from the form cancels it.
- **A query made up only of a type word** (“contracts”, even the short “PO”) returns neither an error nor results: it
  shows the chip, “The query names only a document type” with the hint “Add what you are looking for in the documents.”
  and, for a single type, the link **Show all documents of type Contract** (the document list filtered by the type).
- **Nothing is interpreted** when the query contains text in quotation marks, when Search literally is switched on, when
  a type is chosen in the filter of the list (it takes precedence), or when you search among the documents related to a
  document (Find related). Document numbers and sentences about a link (“contract for invoice FV-2026-0042”) work as
  before ([Linking documents](#linking-documents)). The dialog Add a related document in the detail and the search of
  modules through the external API do not interpret type words.

**Found through a link** (since 0.19.0). When the search filters by type (with a chip or with a type in the filter of
the list) and other words remain in the query, the block **Found through a link** appears below the results: documents
of the filtered type that do not contain the searched text themselves but have a link (one step) to a document of
another type that contains it — e.g. a contract whose linked order mentions “office chairs”. Each shows “through:” and
the document through which it was found (type and number, the name for a document without a number). The text is looked
for in at most the 100 best documents of other types, the block has at most 20 documents, and the filters of the list
apply to the resulting documents. The user must be able to see both documents in lists — a hidden document neither adds
nor reveals anything.

**Measurement of search by type** (2026-11-08, 252 real documents of the development instance; both the 10 Czech and 10
English “type + subject” queries and the expected documents were put together by the developer, not by a user): the chip
was right in 17 of 17 cases, the offered type in 3 of 3, and there was no wrong chip. The precision of queries with a
chip was 70% (Czech 86%, English 55%) against 5% with a literal search, the recall 96% against 100%; a query for
something that is not in the archive (“objednávky na mytí oken”, orders for window cleaning) returns 0 documents instead
of 132. A response with type interpretation took 111 ms at the median.

**Dates.** A date is found even if it is written differently in the query than in the document. Recognised notations:
`17. 10. 2026`, `17.10.2026`, `17. října 2026` (all cases of the Czech month names), `2026-10-17`, `October 17, 2026`,
`17 Oct 2026`, `17 October 2026`, `10/17/2026`. A notation with a slash where both numbers are 1–12 (`03/04/2026`) is
ambiguous: it is stored and searched in **both** interpretations (3 April and 4 March). Values of date fields are
searched in the same way. Recognised dates are stored in the table `document_dates` (the stored text of the document
does not change) and are refreshed by themselves at every change of the name, the metadata, the summary, an attachment
or its text. The result shows the source of the match and the highlighted date. Since 0.28 the dates of a document are
recomputed only after the save is committed, with a lock on the document: neither two attachments of one document
processed at the same time nor a document saved at the very moment when the queue stores the text of its attachment lose
any date. When the server or the process crashes exactly between the save and the recomputation, the dates of the
document stay out of date until it is saved again; `php artisan contexico:index-files --dates` (below) corrects them.

**Rebuilding the date index.** After the update to 0.16.0 run once:

```bash
php artisan contexico:index-files --dates
```

The command recomputes the dates of all documents. It is **idempotent** (a repeated run gives the same result, and it
can be run again at any time) and runs **without downtime**: search works during it, and the dates of each document are
replaced in one transaction. On 112 documents it took less than 1 s. Until the rebuild has run, only documents saved
after the update are found by date.

**Performance.** The test `tests/Feature/SearchPerformanceTest.php` keeps the ceiling `MAX_MS` = 1,000 ms per query over
1,000 documents with attachments (the best of three runs); on the development machine queries take 27–48 ms. The ceiling
catches a lost index or a query that reads all texts, not small fluctuations. Measurement of 0.24.0
(`scripts/search-benchmark.sh`, 10,000 documents with 30,000 attachments): searching in the list with filters takes as
long as search alone did before; the **Linking** filter (With links, Without links, To review) became faster in version
0.24 — on 10,000 documents from 15 s to 60 ms, both by itself and when searching.

**Known limitations.**

- **Changes inside the stem** and irregular forms are not found: in Czech “kukla” × “kukel” (helmet) and “pes” × “psa”
  (dog). It helps to search for the beginning of the word (“kuk”).
- **Negation** is not evaluated: in the query “without window cleaning” the words “window cleaning” are searched for,
  not excluded.
- **Date ranges and relative dates** (“last month”, “October 2026”) are not recognised; a date must have a day, a month
  and a year.
- Cutting off the ending may also find another word with the same beginning, and partial matches add more documents
  below the full matches; for an exact search use quotation marks.
- Even with a type filter the words of the subject stay optional: a general word in the query (“services”, “software”)
  adds documents of the type that have only that word. Quotation marks switch the type interpretation off — for an exact
  search choose the type in the filter of the list and put the subject in quotation marks.
- A type is recognised only by the exact word: add the forms that people write (the plural, “purchase orders” next to
  “purchase order”) to the Search words of the type (or have the [AI module suggest them](#linking-documents)).
- Endings are only for Czech and English; other languages are searched from the beginning of the word.

## Filters of the Documents list

Applies since version 0.23.0. The Documents list (and a group in the menu) has the button **More filters** next to Type,
Department, Status, Linking and Author. The panel offers:

- **Created:** Any time, This month, Last month, This quarter, This year, or a custom from–to range. Both limits are
  inclusive and one may be missing. “This quarter” is the calendar quarter, “This year” the calendar year.
- **Business partner:** suggestions from the register as you type (the same as in the document detail) and, as the first
  option, **No business partner** = documents of types with the Business partners switch on whose partners have already
  been computed and that have none (a document still waiting for the computation is not among them). The section is
  shown only where business partners are available (Our company filled in and at least one type with the switch).
- **Fields of the type:** after a type is chosen (or in a menu group with a single type), the fields of the current
  version of the type except references to departments and users. The controls depend on the data type:
  - **date** — the same presets as Created, or from–to;
  - **number** — from–to, written as in the document form (Czech “1 000,50”, English “1,000.50”);
  - **amount** — currency and from–to. For a range the currency is required, and amounts in another currency are not
    converted; when the user fills in from or to, the currency is preselected (the last one used in this browser,
    otherwise the currency of the default language of the instance). A currency chosen on its own is a filter too
    (“only in EUR”);
  - **select from list** — the options of the current version; “Any” = no filter;
  - **text** — **contains words** (each word must be the beginning of a word in the field, case and diacritics do not
    matter, and endings are treated as in Search: the inflected “Netkraje” finds “Netkraj Studio”; words are split at
    everything except letters and digits, but in the field a word is also a combination with an underscore, as the
    full-text index takes it: “FV_2026_001” is one word) or **is exactly** (the whole value of the field regardless of
    case, diacritics and spaces at the ends). Look up short codes with Is exactly; “contains words” needs at least one
    word of 3 or more characters and takes at most 8 words.

Rules that apply to all field filters:

- **Type version:** the filter counts only documents in versions of the type in which the field has **the same data
  type** as in the current version. A document of an older version in which the field was, say, a number and is now an
  amount does not match the field filter.
- **Invalid stored values** (an impossible date, an empty text, a number stored as text, an amount without a currency)
  do not match the filter, and the list does not crash.
- **Time zone:** days (Created and date fields, “today” in the presets) are counted in the time zone of the browser; a
  document created on 1 November at 0:30 therefore belongs to November. The zone is not written to the address.
- **A business partner together with a type that does not track partners** shows the message “The type “X” does not
  track business partners.” instead of an empty list (since 0.23; without a type or with a group only, such types are
  left out as before).
- **Chips:** every filter of the panel has a chip with a cross above the list; an invalid filter from the address stays
  as a chip with a message. **Reset filters** clears everything except the group from the menu and the “related to”
  link.
- **The address is a bookmark:** the filters are in the page address (`created_period`, `fields[key][operator]` …), so
  they can be bookmarked in the browser or sent as a link, and neither reloading the page nor the browser's Back button
  loses them. **The Back button in the document detail** returns to the list with the last filters (the browser tab
  remembers them, separately for each user); in a new tab it leads to the list without filters.
- **Visibility:** filters reveal nothing. They count only the documents that the user may see according to their role,
  and the count in the paging matches the result.

**Load and limits.** A field filter is the only condition of the list without an index (field values are in the JSON of
the document). Every statement of a query with a field filter therefore has a **ceiling of 5 seconds**; after it the
list shows “The filter took too long. Narrow it (type, period) or try again later.” and no longer holds the database.
For one user there is a limit of **at most 60 queries with a field filter per minute** (`FILTER_FIELDS_PER_MINUTE` in
`.env`); other filters and the Dashboard do not use up this limit. Measured on 20,000 documents, of which 8,000 invoices
in three versions of the type (`bash scripts/filter-benchmark.sh`, only over the test database): through the API up to
0.45 s per query for an administrator and for roles with limited visibility (the slowest are the amount and “is
exactly”, where the value is read from all documents of the type).

### My filters

Applies since version 0.26.0. Every user can save the Documents list as they have set it up (also in a group from the
menu) under a name of their own with the button **Save this filter** in the row of filter buttons. Saved filters are in
the menu under Documents in the block **My filters** below the groups, in the same collapsible part; the link leads to
`/documents?filter=ID`. Opening a filter loads its conditions and runs the ordinary list: the result is computed anew
each time, only from the documents that the user may see right now. Filters are stored on the server with the account,
not in the browser, so users have them after signing in on any device (another open tab sees a change after the page is
reloaded).

**What is saved**

- The conditions of the list: type, group from the menu, department, status, Linking, author (only an administrator can
  filter by it), business partner and “No business partner”, Created and the conditions of the fields of the type.
- The searched text with the options **Search literally** and **Search only**. When the filter is opened, the text is
  read again according to today's types, just like a search entered by hand. When Search only no longer offers anything
  for this text (for example after a type was renamed), it is not applied and the open filter shows “Search only: <type>
  was not applied to this text.”
- The sorting, only together with a searched text (best match, newest first, oldest first).
- What is saved is always the last successfully loaded list (the state in the address), never changes in the form that
  the user has not applied with the Filter button, nor an unapplied suggestion of the filter assistant; the save dialog
  points out unapplied changes.
- **A period** (This month, Last month, This quarter, This year — for Created and for a date field) is saved as the
  word, and the days are worked out at every opening in the **time zone of the browser**, just as for a list set up by
  hand. After the turn of the month “This month” therefore shows the new month, and on a device in another zone the days
  of that zone apply. A custom from–to range is fixed. The zone is not saved.
- **A known limitation (a hypothesis, not reproduced):** if the administrator increased the shortest word length of the
  full-text index (`innodb_ft_min_token_size`) and rebuilt the index, a saved searched text made up only of words that
  are now too short would give the search message “Enter at least one word with at least … characters.” and an empty
  list when the filter is opened. The user edits the text in the search field in the header, runs the search and saves
  the filter with the button **Save changes**.

**What is not saved:** “Related to …” (the anchor of one document from Find related, `related_to`), the link with a
document from searching in the header of the document detail (`context_document`) and “new documents since the date of
the dashboard” (`created_after`, the moment from which the Dashboard counts new documents; it gets into the list only
through the address). The server leaves them out even before checking the conditions, and the save dialog says “Not
saved: …”. When no condition is left after them, the button Save this filter is not shown. Saved conditions therefore
never contain a document id. Nor are the chips of type words from search saved (they are computed at every search), the
page of the list or the table/cards view.

**Name, number and order**

- A name has 1–60 characters after trimming and joining spaces. For one user it is unique regardless of case and
  diacritics (“Schválené” and “schvalene”, Czech for “approved”, are the same name); two users may have the same name.
- **At most 30 filters per user**, fixed in the code (without a variable in `.env`), even when saving from two tabs at
  once. Another filter gets “You already have 30 filters. Delete one of them.”
- A new filter is last in the menu. The order is changed in the dialog **Manage filters** (the button next to the view
  switch, shown from two filters up). The menu shows only names, without document counts and without marks of problems.
- An open filter has a bar above the form with the name, “unsaved changes” (the loaded list differs from the saved one),
  **Save changes**, **Save as new**, **Rename** and **Delete** (with confirmation). Deleting an open filter leaves its
  conditions in the list; **Reset filters** closes the filter.

**A filter is personal and is not audited**

- Only the person who saved a filter sees, opens and changes it. Not even an administrator has a way to other people's
  filters: Administration does not show them, and someone else's filter responds in the same way as one that does not
  exist (HTTP 404). Anyone who gets a link with `filter=` from a colleague sees “The saved filter no longer exists.” and
  the list only with the conditions that the address carries besides `filter`.
- Personal filters are **not audited**, just like the choice of language: saving, changing, renaming, reordering and
  deleting record nothing in the [Audit](#audit), because both the name and the searched text may be sensitive. As
  before, the searched text is in the page address and in the query of the list, and therefore also in the access log of
  the web server.
- Filters are in the **database backup** (the table `document_filters`: owner, name, conditions, sorting, order). Anyone
  who has access to the database or to its backup can read the names and searched texts of all users.
- **A deactivated user** does not lose the filters: nobody sees them, and after reactivation they are back. Users are
  not deleted ([Users](#users)); only deleting the user's row in the database by hand would delete the filters (a
  foreign key with cascade).

**When a filter cannot be used (a struck-out chip).** When a filter is opened, the server checks the saved conditions
against today's state for the person who opens it. If any of them is not valid, the list **does not run** (the result is
never silently widened) and the block **This filter cannot be used now** is above the form: each such condition has a
chip with a warning icon, a struck-out description, an explanation and a cross. Once the last struck-out chip is
removed, the list runs by itself, the filter shows “unsaved changes” and Save changes corrects it. Rename and Delete
work even before that. As long as a struck-out chip remains, the save buttons are not shown; the server does not save a
condition with a problem through the API either (HTTP 422). A problem is:

- a deleted group, or a group in which the user's role has no type;
- a business partner that the user does not see — deleted, merged into a hidden one, or without a document in the user's
  list (all look the same); a business partner or “No business partner” with a type that has stopped tracking business
  partners, and “No business partner” when business partners are switched off;
- a field condition that today's version of the type does not accept: a field that the current version does not have, a
  changed data type, an option that is in no version of the type, an inactive currency and other errors of the field
  check (for example an amount without a currency);
- a filter by author for a user who is no longer an administrator;
- **a type** (also in Search only) that the user's role does not have or that no longer exists. This rule applies **only
  to saved filters**: a list from an address or a bookmark with such a type still shows an empty list as before, whereas
  a saved filter shows a chip instead. The chip of the type also carries the conditions of the fields of the type
  (“Document type and the conditions of its fields”) and removes them with it; the fields and the tracking of business
  partners are no longer checked for such a type.

**It is not a problem** when a type or department is deactivated (its documents exist and the list shows them), when a
select option comes from an older version of the type (the list accepts it), or when Search only is not applied to the
text (the note above). The chips reveal nothing that the user does not see: the chip of a type, a group and a business
partner does not show the name, a deleted and a hidden business partner give the same response, and so do a non-existent
type and a type outside the role; the chip of a field shows the key of the field and the saved value. Typical causes on
the administrator's side: a new version of the type without the field or option, a deleted group, a type removed from
the role, a change of the user's role (it takes effect the next time the filter is opened), merging of business
partners.

An address with `filter` and with conditions (reloading the page, Back from the document detail) follows the conditions
of the address like a list set up by hand, including today's messages about a deleted group or a hidden business
partner; the filter is open for its name and for saving, and an unsaved change thus survives both reloading the page and
Back.

**The table and the load.** Filters are in the table `document_filters`, which is added by the migration of version
0.26.0 ([Updating to 0.26](#updating-to-026)). The menu reads them with one small indexed query (`/api/me` on every
page). Opening a filter adds one request and is otherwise an ordinary query of the list with all the limits above.

## Bulk changes

Applies since version 0.31.0. In the **Documents** list (also in a group from the menu) the user ticks documents, or
takes all of them by the filter, and changes their **department**, **the value of one field** or the **business
partner** in one step. Before confirming they see a preview: which documents will change, which will be skipped and why.
Every changed document has the change in its history, and the whole bulk change can be undone once.

- **The same rules as in the document detail.** Every signed-in user can start a bulk change, but it changes only the
  documents that they would be allowed to edit in the detail (an administrator or the author of the document). The
  department and a field value only for a document in the state Draft or Rejected, the business partner in every state.
  The values are checked and converted by the same service as in the detail, so a bulk change does not save a document
  that the detail would not save.
- **Document by document.** Each document is changed in a short transaction of its own; a document that does not qualify
  is skipped with a reason and the others are changed. There is never one transaction over several documents.
- **What a bulk change cannot do:** submit for approval, change the type, name, summary, attachments or author, change
  several fields at once, calculate values (adding, replacing text), delete documents. There are no bulk actions in the
  Inbox.

### Selecting documents and the limit

- **Checkboxes:** the table has a first column with checkboxes, the cards have a checkbox in the corner (only in the
  Documents list, the cards on the Dashboard do not have it). The checkbox in the table header selects the whole page
  (in the card view you tick one by one). Everyone sees the checkboxes; only the preview tells whether they may change
  the document.
- **Selecting across pages:** ticked documents stay selected when you go to another page and when you change the
  sorting. The selection is cleared by the Filter button, by changing the searched text, the group in the menu or the
  saved filter (by every newly loaded list with other conditions), after a bulk change has finished and when you leave
  the page. Merely typing in the filter form does not clear the selection.
- **The selection bar** above the table: “Selected: 3”, **Clear selection** and the actions **Change department**,
  **Change field value** and **Business partner** (only where business partners are available, as with the Business
  partner filter).
- **Select all N by the filter:** when the whole page is selected and the list has more documents, the bar offers
  “Select all N documents by the filter”. The filter is the last successfully loaded list including the time zone of the
  browser, never a form in progress. The bar then shows “All N documents selected by the filter” and the individual
  checkboxes cannot be unticked; Clear selection returns to an empty selection. The option is not offered:
  - with a searched text — the bar says “With a searched text, only ticked documents can be selected.” (ticking page by
    page works);
  - without a condition of the filter — “Without a condition of the filter, all documents cannot be selected. Narrow the
    list by at least one condition.” A condition is the type, the group in the menu, the department, the status, the
    author (only an administrator can filter by it), Linking, the business partner and “No business partner”, Created, a
    field of the type, “Related to …” and the new documents from the link on the Dashboard. The searched text, Search
    literally, Search only and the link with a document from searching in the document detail are not conditions;
  - when the filter form differs from the loaded list, during loading, after a loading error and above the limit.

  The server guards the same by itself: it refuses a filter without a condition, with a searched text or with an unknown
  condition, and changes nothing.
- **Limit:** one change may have at most **500 documents** (both ticked and by the filter). The administrator sets a
  value of 1–1,000 in Administration → Settings → **Bulk changes** ([Application settings](#application-settings)). At
  the limit the bar says “At most 500 documents can be changed at once.”, another document cannot be ticked and “Select
  all N” is not offered. The checkbox of the page ticks nothing when the whole page does not fit into the limit. If the
  administrator has lowered the limit in the meantime, the server refuses the selection (“At most 10 documents can be
  changed at once (26 selected).”), the page loads the new limit and the bar says “The selection is larger than an
  administrator allows now. Untick some documents.” Otherwise the new limit takes effect on the page at the latest when
  it is opened again. The limit does not restrict undoing a change, and a new value does not affect a running change.
- **What the user does not see does not exist:** a document that the user does not find in the Documents list (for
  example their own document of a type that their role no longer has, even if they could still edit it in the detail) is
  only in the count “Not found” in the preview and in the result, never by name. A document that they see but may not
  edit is “Someone else's document” with its name.
- **The selection is evaluated at the preview and again at confirmation.** When it differs in the meantime (a document
  was added or dropped out, the period “This month” moved on), nothing changes and the dialog says “The selection has
  changed meanwhile, check the preview again.” with a new preview. A change to a document that does not remove it from
  the selection (for example a ticked document submitted for approval in the meantime) does not require a new preview;
  the document is skipped with a reason. After confirmation the list of documents of the change is fixed and is not
  evaluated again, not even when the change changes the department or the business partner by which the filter narrowed
  the list.

### Bulk change actions

- **Change department:** the new department only from the active ones. The metadata of the document is neither changed
  nor checked.
- **Change field value:** only when the loaded list is narrowed to one type — the Type filter, or a group in the menu
  with a single type; otherwise the button is inactive with the hint “Choose one type in More filters”. The field is
  chosen from the current version of the type (a required one has an asterisk) and the value is entered with the same
  control as in the detail (text, number, date, amount with currency, select from list, department, user); a reference
  to a department or a user only to active ones. One change = one field and one value.
  - **Clear the value** only for a field that is not required; the field disappears from the document just as in the
    detail.
  - The preview already refuses a value in the wrong form (for example a number sent through the API as the text
    “1250”).
  - After the change **all metadata of the document** is checked as when saving in the detail. A document with another
    invalid stored value (for example a currency that the administrator has switched off in the meantime) is skipped
    with “Another field of the document is not valid, correct it in the detail”. A document that already has the new
    value counts as “Already have this value” and its other fields are not checked.
  - A document in a version of the type without the field is skipped with “The field is not in this version of the
    type”, with a different data type of the field “The field has another data type in this version”, with a select
    option that its version does not know “The value is not valid for this document”.
  - Changing a field recomputes the dates of the document for searching by date and, for documents that Linking concerns
    (a type with Linking or taking part in linking, a document with a link), queues a recomputation of Linking (numbers,
    company IDs and VAT numbers, automatic business partners, link checks), just like saving in the detail.
- **Business partner** — two options, both in every state of the document, like the [manual selection in the document
  detail](#manual-selection-in-the-document-detail):
  - **Set business partner:** one business partner from the register (the same suggestions as you type as in the
    Business partner filter) replaces all business partners of the document with a manual selection. A partner with an
    identifier of Our company is not possible.
  - **Restore automatically determined partners:** removes the manual selection and restores the business partners
    according to the company ID and VAT number of the document. A document without a manual selection counts as “Already
    have this value”.
  - A type without business partners → “The document type has no business partners”. Without Our company the action is
    not possible at all (“Business partners cannot be changed until an administrator fills in Our company.”). The
    document is not saved (the metadata, the date of modification and the state stay) and no webhook goes to modules, as
    in the detail.

### Preview and reasons for skipping

After an action and a value are chosen, the button **Show preview** shows what would happen and changes nothing: “Will
change: 120 · Already have this value: 5 · Will be skipped: 30 · Not found: 2”, the skipped ones by reason with counts,
and below them at most 20 names of documents to change and 20 skipped ones with the reason (for a large change also
“More than 50 documents are processed in parts in the job queue; the progress is shown above the list.”). **Confirm**
opens a dialog with the count, for example “Change the department of 120 documents?”. When nothing would change, it is
not possible to confirm.

For 500 documents the preview takes seconds on a small server (measured on a development machine with a Celeron J3455
processor: changing a field 5–6 s, the business partner 3–4.5 s, the department about 2 s).

| Reason in the interface | Code | When |
|---|---|---|
| Someone else's document | `forbidden` | the user sees the document but would not be allowed to edit it in the detail (is neither an administrator nor the author) |
| The document is in approval or approved | `state` | the department and a field only for a draft and a rejected document |
| Another document type | `other_type` | field value: a document of a type other than the type of the change |
| The field is not in this version of the type | `field_missing` | the version of the type of the document does not have the field |
| The field has another data type in this version | `field_type_differs` | in the version of the document the field has a different data type |
| The document type has no business partners | `counterparties_off` | the type has the Business partners switch off |
| The document has changed since the change | `changed_since` | only undo: the document no longer has the value that the change wrote |
| The value is not valid for this document | `invalid_value` | the new value does not pass the rules of the field in the version of the document |
| The field is required, an empty value cannot be restored | `required_field` | only undo: the field was empty before the change and is required today |
| Another field of the document is not valid, correct it in the detail | `other_field_invalid` | another stored value of the document would not pass in the detail either |
| The department is no longer active (on undo “The original department is no longer active”) | `department_inactive` | the administrator has deactivated the target department in the meantime; on undo the original department |
| The business partner is no longer available | `partner_unavailable` | the author of the change no longer sees the partner (on undo the original one), or it no longer exists |
| The business partner holds an identifier of Our company | `ours` | the partner (on undo the original one) has come to hold a company ID or VAT number of Our company in the meantime |
| Our company is not filled in | `our_company_missing` | someone cleared Our company during processing |
| Not found | `not_found` | the author of the change does not see the document in the list (or no longer sees it) |
| The document was being edited, try again | `conflict` | another process held the document (a save in the detail, a recomputation) and not even the third attempt succeeded |
| The document could not be changed | `error` | an unexpected error, details in `storage/logs`; three of these in a row end the run, and the queue takes over or repeats the rest |
| Stopped | `stopped` | someone stopped the change before it reached the document |
| The author of the change can no longer sign in | `actor_inactive` | the author was deactivated or has to change the password |

“Already have this value” (on undo “Already have the original value”) does not count as skipped: the document does not
change and nothing is recorded.

### Small and large changes, the queue

- **A small change** (at most 50 documents) runs straight away in the request, for at most about **5 s** (the document
  in progress is finished), and the dialog shows the result (“Changed: 45 · Unchanged: 2 · Skipped: 3”). What it does
  not manage in 5 s (typically changing a field of documents with large OCR texts — 50 such documents took about 10 s on
  the development machine) is taken over by the queue, and the page shows the progress. The same happens after an
  unexpected error.
- **A large change** (more than 50 documents) goes straight to the queue: first “Waiting for processing”, then “120 of
  500 processed”. It is processed **in parts of at most 50 documents and 15 s** in the light-job queue (`default`); the
  next part is added to the end of the queue once the previous one has finished. Another light job therefore waits at
  most for the part in progress and for the jobs queued before it, not for the whole change. No new queue or worker;
  only a running worker for light jobs is needed ([Queue and scheduler](#queue-and-scheduler)).
- **Progress:** a bar above the list shows the user's own running or waiting change even without a selection and after
  returning to the page; while it runs, the actions of the selection bar are inactive (“The actions can be started when
  your bulk change has finished.”). When the queue heartbeat is not fresh, the bar warns “The job queue does not seem to
  run; the change is processed once an administrator starts it (System status, Queue and scheduler).” When the change
  has finished, the page clears the selection and loads the list again (changed documents may no longer match the
  filter).
- **One bulk change runs at a time in the whole installation**, even a small one. Anyone who wants to start another gets
  “Another bulk change is running (120 of 500 processed). Try again when it has finished.” (an administrator also sees
  the name of the author). The preview works even during someone else's change; editing a single document in the detail
  always works.
- **Bulk changes** — the button in the row of buttons above the list (even without a selection) opens the last 20
  changes: an ordinary user their own, an administrator all of them with the author. A row shows the action and the
  value, the state (Waiting, Running, Done, Stopped, Failed), the time and the counts, and the buttons Details, Stop,
  Show skipped and Undo this change. **Show skipped** lists the skipped documents with the reason and a link to the
  detail, 25 per page; documents that the reader does not see in the list today only as the count “Not found”. An
  ordinary user cannot open another user's change (for them it does not exist).

**Measured** on the development machine (Celeron J3455, a real worker, 500 documents; a company server is usually
faster, take the numbers as an order of magnitude):

| Change of 500 documents | In total | One part (50 documents) | A light job queued in the middle waited |
|---|---|---|---|
| Department | about 35 s | about 3 s | about 2.5 s |
| Field value, short attachment texts | about 2 min (with Linking recomputations between the parts) | about 4 s | about 6 s (at most 12 s) |
| Field value, large OCR texts (0.5–2 MiB) | about 11 min (most of it Linking recomputations between the parts) | about 11 s | about 36 s (at most 75 s) |

- **Changing a field queues a Linking recomputation** for every changed document that Linking concerns (a type with
  Linking or taking part in linking, a document with a link): about 0.1 s per document for short texts, 1–2 s for large
  OCR texts, for 500 large documents about 10 minutes of queue work altogether. A recomputation that is already waiting
  for a document is not added a second time. The department and the business partner do not queue a recomputation.
- **The parts wait behind the jobs queued before them:** behind long recomputations (Linking of a type, link checks,
  business partners — up to an hour) and behind webhook delivery. A module that responds slowly holds the light-job
  queue for up to 330 s per delivery job: changing the department of 500 documents with a module that responded after 10
  s took about 6 minutes instead of 35 s ([Bulk changes and modules](#bulk-changes-and-modules)).
- **A worker crash:** the part in progress returns to the queue after 400 s. It may then happen that two series of parts
  process the change for a while; it does no harm — each takes only unprocessed documents, no document is changed twice
  and the change ends once. A part that fails three times ends the change as **Failed**; unprocessed documents do not
  change. “Retry failed jobs” in System status is safe (a part of a change that is no longer running does nothing); a
  new bulk change with the same selection changes the remaining documents (those already changed count as “Already have
  this value”).
- **A stuck change:** a change that has not moved on for 15 minutes and has nothing waiting or running in the light-job
  queue (for example after the queue was cleared by hand) blocks others until its author or an administrator stops it,
  or until the next start of any bulk change marks it as **Failed** and begins. In a busy queue a stuck change is
  recognised only after the queue has emptied; before that, only Stop releases it.

### Stopping a bulk change

A waiting or running change is stopped by its author or an administrator with the **Stop** button (in the progress bar,
in the dialog of the change and in the Bulk changes list), with the confirmation “Stop the bulk change? The remaining
documents stay unchanged; the changed ones stay changed and can be undone.” The document being processed is finished;
the remaining ones get the reason “Stopped”. Documents already changed stay changed, and a stopped change can be undone.

### Undoing a bulk change

**Undo this change** is in the result dialog and in the Bulk changes list for a change that has ended (Done, Stopped or
Failed) and changed at least one document. The preview of the undo shows “Will be undone: N · Already have the original
value: N · Will be skipped: N” and the confirmation “Undo the change of N documents?”.

- **Who:** the author of the change or an administrator, each according to their rights to the individual documents. An
  undo is a new bulk change in the name of the person who undoes it, with the same rules, preview, queue and stopping;
  the limit from Settings does not apply to it.
- **Only once and without a time limit.** An undo itself cannot be undone. It restores only the documents that the
  change changed.
- **Comparing values:** only a document that still has the value that the change wrote is restored. A document with the
  original value counts as “Already have the original value”; a document changed otherwise in the meantime (in the
  detail, by another bulk change) is skipped with “The document has changed since the change”. Neither the date of
  modification nor the audit is ever compared.
- **The department** is restored only to a department that is active today, otherwise “The original department is no
  longer active” (the same rule as in the detail).
- **A field value** is restored to the original one, and a missing value is removed again; an empty required field →
  “The field is required, an empty value cannot be restored”. Derived data (numbers, company IDs and VAT numbers,
  automatic business partners, link checks) are computed again by a recomputation after the undo; manual links stay.
- **Business partner:** a document that had a manual selection before the change gets the same manual selection back (a
  merged partner is represented by the target of the merge). When that is not possible (the person undoing does not see
  the partner, it holds an identifier of Our company, the type has partners switched off), the document is skipped with
  a reason. A document that had automatic partners or none gets the automatic determination back — computed from
  **today's** company IDs and VAT numbers of the document. If the company ID of the document has changed in the
  meantime, the automatic partner may turn out different from the one before the change.
- **A stopped or failed undo** can be started again and restores only the remaining documents (those already restored
  count as “Already have the original value”). An undo whose author can no longer sign in ends as Failed, and the change
  can be undone again.
- **A finished undo uses up the one undo even if it restored nothing** (for example all documents “The original
  department is no longer active”): the change then cannot be undone, not even after the department is switched on
  again. Correct the documents in the detail or with a new bulk change.
- **A stuck undo** (see A stuck change above) holds the change, so it cannot be undone again until someone stops the
  undo or until the next start of a bulk change marks it as Failed.

### Audit and history of bulk changes

- **Document history:** every changed document has an event as with a manual edit (for the department and a field with
  the old and the new value, for the partner the selection or the return to automatic determination) with the label
  **Bulk change**, for an undo **Undo of a bulk change**. The label is also in the audit of the document and in
  Administration → Audit. The actor is the author of the change (for an undo the person undoing) even when the queue
  processed the document, with the IP address of the request that started the change. The context contains `batch_id`
  (for an undo also `batch_undo_of`).
- **An event of the whole change only for administrators** in Administration → Audit, recorded once when the change
  ends, with the final counts, e.g. “Jana – bulk change (Department): changed 120, unchanged 5, skipped 30 of 155”; also
  undoing, stopping (in the name of the person who stopped it) and failure (`document_batch.completed`, `.undone`,
  `.stopped`, `.failed`). The context carries only numbers, codes and counts (skipped ones also by reason), never field
  values or document names.
- **Recent activity** on the Dashboard shows document events as before, so a large change fills it up. Only an
  administrator sees the event of the whole change in it.
- The preview, the result and the list of skipped documents return only the id, name and reason of documents, and only
  for documents that the reader sees in the list today. The API does not return the previous and written values of the
  individual documents; they serve only for undoing.

### Bulk changes and modules

Changing the department and a field value (and undoing it) sends modules that subscribe to `document.updated` **one
event for every changed document**, just like saving in the detail: a change of 500 documents is therefore 500 events.
Changing and undoing the business partner sends no webhook. There is no new event and no `batch_id`, neither in the
webhook nor in the external API. At most 50 events are delivered in one delivery run (a queue job after an event and the
scheduler every minute); with a module that responded quickly, all 500 events were delivered during the change itself
when measured. A module that responds slowly holds up the light-job queue (above) and the delivery
([`modules.md`](modules.md)).

## Linking documents

Applies since version 0.18.0; the business partner and the consistency check, the reason of a manual link and the AI
hints since 0.19.0.

**What is linked and why.** An invoice, an order and a contract are related through numbers: an invoice cites the number
of the order and of the contract, an order cites the number of the framework contract, an amendment the number of the
contract, a credit note the number of the original invoice. For every document, Contexico remembers its **own numbers**
and the **numbers it cites** (a register of numbers) and links documents with matching numbers on its own — without AI
and without confirmation. A link does not change the status, the version or the modification date of a document, it is
created for approved documents too, and both sides have it in their history. The detail has a section **Related
documents** (and a label “N related” in the header), the list of documents has a column **Related** and a filter **With
links / Without links / To review / With an unresolved reference**, and the Inbox shows the information “After filing it
will be linked with:”.

**Settings on the type (administrators only).** Administration → Document types → Edit → **Linking**:

- **Own number of the document** — the fields of the type (e.g. Invoice number), the labels in the attachment text (e.g.
  “Číslo faktury:”, Czech for “invoice number”) and the option “Number in the document name” (for documents without a
  label, e.g. `102-order-po-2026-1103-brightline` gives `PO-2026-1103`).
- **Cites** — the target types and, for each of them, the fields and the labels after which their number appears (e.g.
  for Invoice → Order “Číslo objednávky”, “Vaše objednávka č.” (“order number”, “your order no.”), “Your PO number”).
- **Search words** — what people call the type when searching (invoice…, in Czech faktura, faktury); since 0.19.0 search
  uses them (and the name of the type) to recognise [a document type in the query](#search).
- The button **Use the recommended linking** (on a type that looks like an invoice, an order or a contract by its name
  or code) prefills everything; nothing is saved without clicking Save linking. The saved settings apply to new and
  changed documents; documents that are already in the archive are recomputed by the button **Recompute existing
  documents** (it runs in the queue; on an archive with real documents, make a backup first) or by the command below.
  The button recomputes the numbers, company IDs (IČO), VAT numbers (DIČ) and links of the documents of the type and, in
  addition, the documents of the target types that have not been recomputed yet.
- The button **Propose with AI** (since 0.19.0, only with the AI module) proposes search words and labels — see the
  paragraph **Proposal of words and labels for a type (AI)** below.

**Recommended labels** (Czech and English; a label is looked for regardless of case and diacritics, and the number
follows it on the same line, on the next line or in the cell below it in a two-column table):

| Type | Own number | Reference |
|---|---|---|
| Invoice | Číslo faktury, Faktura č., Daňový doklad č., Opravný daňový doklad č., Invoice No., Invoice number, Credit note No. | order: Číslo objednávky, Vaše objednávka č., Objednávka č., Your PO number, PO number, Purchase Order No., Order No.; contract: Číslo smlouvy, smlouvy č., ke smlouvě č., Contract No., Agreement No.; original invoice (credit note): k faktuře č., Původní daňový doklad č., Credit note for invoice, Original invoice No. |
| Order | Objednávka č., Číslo objednávky, Purchase Order No., PO Number, Order No. | contract: smlouvy č., ke smlouvě č., Smlouva č., Contract No., Agreement No. |
| Contract | Číslo smlouvy, Smlouva č., Smlouva o dílo č., Contract No., Agreement No. | contract (amendment): ke smlouvě č., navazuje na smlouvu č., Amendment to contract No. |

A label inside a longer label does not count (on a credit note, “Původní daňový doklad č.” (“original tax document no.”)
is not its own “Daňový doklad č.” (“tax document no.”)).

**How numbers are compared.** The notation does not matter: `FV-2026-0042`, `FV/2026/42`, `fv 2026 0042` and
`FV2026-0042` are the same number; `PO 4183` is `PO-4183`. The following are never considered a document number: a date,
a year, an amount, an IBAN, a VAT number, a company ID after a label or equal to the company ID/VAT number field of the
document, a number shorter than 4 characters, digits only when shorter than 5, and the document's own number. Digits
alone are never matched with a number that has a prefix (`20261101` is not `OBJ-2026-1101`).

**The result of a reference.**

- A **link** is created when the number belongs to **exactly one** document of the target type in the whole archive.
- **Reference not found** — there is no document with that number yet (or the user has no access to it). As soon as it
  appears, it is linked automatically (an order created after the invoice).
- **Ambiguous reference** — two or more documents have the number. Nothing is guessed: the detail offers a choice and a
  person creates the link. When a new document makes an earlier automatic link ambiguous, the link stays and is marked
  **to review** (Keep / Remove).

**Manual linking.** In the document detail, the button **Add a related document** (search by name or number); at a link,
**Remove** with confirmation. Links may be made by **an administrator and the author of either of the two documents**,
provided they see both. A link removed by hand does not come back automatically, and automation never deletes a manual
link.

**How a link was created** (the reason of a manual link since 0.19.0). The detail shows the origin of each link:
“automatically by …” (the rule, the number and the place where it was found), “automatically — name of the module …”
and, for manual links:

- **“by hand using the number OBJ-…, added by …”** — Link at a candidate of an ambiguous reference. Contexico verifies
  that one of the documents really cites this number as the number of the other document and that it is the other
  document's own number; otherwise it refuses to link them (“The document does not cite this number, or the number does
  not belong to the document being linked.”).
- **“by hand from an AI hint: “…”, added by …”** — an accepted [AI hint of a related document](#linking-documents); the
  quote is taken from the stored hint (at most 200 characters), never from what the browser sends.
- **“added by …”** — Add a related document without a number.

A link with a reason remains manual, so a recomputation never deletes it. Restoring a previously removed link records
the new reason; the previous state remains in the history of both documents. The audit carries only the kind of the
reason, never the quote.

**The business partner of a document** (since 0.19.0). For documents of the types that take part in linking (a type with
Linking set up, a target type of another type and, since 0.22.0, a type with the switch [Business
partners](#business-partners) on), Contexico reads the company ID and the VAT number:

- from **text fields** whose key contains a separate segment `ico`, `ic`, `ein`, `abn`, `dic` or `vat` delimited by an
  underscore (`supplier_ico`, `counterparty_ico`, `supplier_vat_id`), or whose name contains the whole word IČO, IČ,
  Company ID, Company No, Company Number, DIČ, VAT, VAT ID, Tax ID or USt-IdNr., or EIN or ABN in capital letters;
  fields of the type number and amount are never read (so neither the VAT amount nor the VAT rate is a company ID or a
  VAT number);
- from the **attachment text** — the value right after the label on the same line, even when the PDF conversion merged
  two columns (“IČO: 52019374IČO: 21932421” gives both numbers) or the label is in the middle of the line (“Supplier: X,
  Company ID: …”);
- from the **document name**;
- from an approved **remembered name** of a business partner that the attachment text contains — it is used as the
  business partner only when the document gives no company ID or VAT number other than those of Our company (see below).

The labels that are read in the text and how the value is normalised are shown in the table in the chapter [Business
partners](#which-labels-are-read) (since 0.22.0 also the American EIN, the Australian ABN, the British Company Number
and the German USt-IdNr.).

The check digit of a company ID is not verified, IBAN, SWIFT and BIC are not read, and what cannot be read unambiguously
is left out — nothing is guessed or verified in a register of companies. **Nothing is written into the metadata and the
fields of documents are not corrected** (not even when the field “Supplier's company ID” in fact holds the customer's
company ID); company IDs and VAT numbers are only in a derived table for the comparison.

**Business partner** = the company IDs and VAT numbers of the document except those of [Our
company](#application-settings). In the detail, below Related documents, there is a row **“Business partner from the
document: Company ID …, VAT …”** (or “it gives no company ID or VAT number of a business partner”) — only when Our
company is filled in and the company ID/VAT number of the document has been computed ([Updating to
0.19](#updating-to-019)). The row shows only the data of the document itself.

**When it is the same company:**

- a company ID with a company ID and a VAT number with a VAT number are always compared;
- a company ID with a VAT number only when the VAT number is Czech in the form `CZ` + 8 digits — those 8 digits are
  compared with the company ID (`CZ12345678` is the company with the company ID `12345678`);
- other pairs (e.g. an English Company No and a VAT number) cannot be compared.

A match = at least one comparable pair with the same value.

**Remember the business partner name** (since 0.19.0). When a user, in the detail of a document that gives neither the
company ID nor the VAT number of the business partner (e.g. only our company ID in the Customer block), adds a link to a
document with the business partner of one company (Link at a candidate of a reference, Link at an AI hint or Add a
related document), the detail offers **Remember the business partner name**. The user types or pastes the name of the
business partner as it is in the text of the document, and **Propose to the administrator** passes it on for approval;
the company ID and VAT number are taken from the linked document. Once an administrator approves it, every document
whose text contains the name and that has no company ID or VAT number of a business partner of its own gets the business
partner by the name — the consistency check and the candidates of AI hints then take it into account. The offer is seen
only by the person who has just added the link, and only when Our company is filled in. The details (comparing the name,
length, recomputation, approval) are in [Application settings](#application-settings).

**Consistency check of a link** (since 0.19.0). For every active link Contexico compares, by a fixed rule and without
AI:

- the **business partner** (only when Our company is filled in): at least one match → the badge **partner matches**;
  both documents have a business partner and they can be compared, but there is no match → the warning **different
  partner** (the tooltip of the badge shows the company IDs/VAT numbers of both sides — the user sees both documents);
  otherwise (a document without a company ID and VAT number, only data that cannot be compared) nothing is shown;
- the **currency** of the amounts of both documents (fields of the type amount): a different currency → the badge
  **different currency**, for information only; a document without an amount with a currency shows nothing.

The result is stored with the link and is recomputed whenever either of the two documents is recomputed (saving, a
metadata change, attachment text, filing) and after every change of Our company. In the Inbox, “After filing it will be
linked with:” has the same business partner badge (the company ID/VAT number of the item is read from its text or,
without a company ID/VAT number of a business partner of its own, by the approved remembered names; not the currency —
the item has no metadata yet).

**to review (different partner).** An automatic link (rule or module) with a different business partner is marked **to
review (different partner)**: the number matches, but the documents were issued by different companies — e.g. a credit
note of one supplier cites an invoice number of another supplier. Everyone who sees both documents sees the mark; the
decision is up to an administrator or the author of either document:

- **Keep (different partner)** — the mark disappears and Contexico stores who decided, when, and which company IDs/VAT
  numbers they compared. It is a separate decision about the business partner only: the link remains automatic, so if
  the number disappears from the document, a recomputation deletes the link as before. If a different conflicting pair
  of company IDs/VAT numbers appears later, the link is marked again.
- **Remove** — the link is removed and does not come back on its own.

If the link is also ambiguous (to review because of a number that several documents have), both labels are shown and
each has its own Keep. A manual link with a different business partner gets only the badge — a person created it
knowingly.

**The “To review” filter** in the list of documents (Linking) shows documents with an automatic link that has an
unresolved business partner conflict with a document the user sees in lists. **An ambiguous number does not belong to
the filter**: it is worked out separately for each user by how many documents with that number they see, so you find it
only in the document detail.

**Who sees what.** A link is shown only to those who see both documents. A reference to a type that the user's role does
not allow is not shown to them at all; a document the user does not see behaves exactly like a missing one (“We cannot
find this document in the archive, or you have no access to it.”) — in the detail, the list, counts, filters, search,
the Inbox and the history; since 0.19.0 also in the type label and the type offer in search, in the block Found through
a link, in the consistency badges, in the “To review” filter and among the candidates of AI hints. The offer Remember
the business partner name is only in the response to Link, for the person who has just added the link. An **approval
participant** sees a document that is waiting for their approval in the detail but not in the lists: the count in the
header of the detail may therefore differ for them from the Related column in the list.

**Search.** A document number is searched for as a whole, and below the results (after the pagination) there is a block
**Linked with: …** and possibly **Found through a link** below it (since version 0.23; before that the block was above
the results). A sentence about a relation shows the related documents directly: “smlouva k faktuře FV-2026-0042”
(“contract for invoice …”), “objednávka a smlouva k FV-2026-0042” (“order and contract for …”), “contract for invoice
INV-2026-1042”; from the search field in the document detail also “Chci najít k této faktuře smlouvu, objednávku” (“I
want to find the contract and the order for this invoice”; “této” – “this” = the open document). The button **Find
related** in the detail opens the list of documents linked with the document; text typed into the search field in the
header is then searched for only among them (since version 0.24). Without a sentence about a relation, search works as
before; since 0.19.0 such a query also recognises [the document type and documents found through a link](#search)
(“hledám smlouvy na kancelářské židle”, “looking for contracts for office chairs”).

**Recomputation.** Numbers, company IDs/VAT numbers, links and their consistency check are recomputed automatically in
the background (queue) after a document is saved, after the text of an attachment is finished, after an attachment is
removed and after filing from the Inbox; the consistency check also after a metadata change of a document that has a
link, and after every change of [Our company](#application-settings). A type that stops taking part in linking loses the
company IDs/VAT numbers of its documents at once; a type that newly becomes a target gets them at a recomputation. After
changing the settings of a type, use the button **Recompute existing documents** on the type, or run manually:

```bash
php artisan contexico:link-documents
```

Without options it processes documents that have not been recomputed yet or have no company ID and VAT number computed
(`--missing`); `--all` processes all of them again, `--type=<id>` only a type, `--document=<id>` only a document (both
options can be repeated), `--limit=N` at most N documents (a trial). The command is idempotent and uses the same service
as the detail. Before the first bulk run, make a backup, try `--type=<id> --limit=3`, compare the result with the detail
of three documents and then run the rest.

**Recommendation: the order number as text.** A field of the type “number” stores only digits — `OBJ-2026-0107`
disappears from it and short values are then refused by the filters. For document numbers use a field of the type
**text** (changing the field creates a new version of the type, existing documents stay on their version).

**The AI module and privacy.** When the [AI module](#ai-module) is switched on, for new Inbox items it also proposes
numbers of other documents that the text cites (only with a literal quote from the text). The core verifies every number
itself and finds the link in the same way as with rules; in the detail, the link shows “automatically — name of the
module”. The AI supplies only references: the own numbers of the target documents are taken only from the settings of
the type — without an own number on the target type, even a reference from the AI stays unresolved. The model is never
sent numbers, names or text of other documents, nor whether a document with the number exists. The model sees a text
longer than the setting **Maximum characters of text for the model** allows (empty field = by connector, see [Text
length and the model window by provider](#text-length-and-the-model-window-by-provider)) only as its start (at most
three quarters) and its end — it then misses a reference in the middle of a long contract; rules read the whole text.
For types with Linking the model is also called when the rules fill in all fields but find no number of a related
document (higher usage only for such items). Documents in the archive get references only from rules.

**AI hints of related documents** (since 0.19.0, only new Inbox items). A document often mentions another document
without a number: “dle rámcové smlouvy ze dne 3. 2. 2027” (“under the framework contract dated 3 February 2027”), “under
the framework agreement dated 10 March 2026”. Rules do not find such a relation. With the AI module and the switch
**Hints of related documents** on (Administration → Modules → Settings; **off** by default, nothing switches on by
itself after an update), the model may mark such a mention in a new item with a document type and a literal quote from
the text.

- **What the model gets:** nothing new — only the text of the new Inbox item and the catalogue of types (names, fields,
  linking targets), as before. Never the texts, numbers, company IDs or search results of other documents. The model
  returns only the type and the quote, and it is not called additionally because of the hints: an item for which the
  rules fill in all fields and also find the number of a related document gets no hints of related documents.
- **Contexico verifies the quote:** it must be literally in the text of the item (control and invisible characters are
  removed and the quote is also stored that way), the type must be a linking target of the chosen type, and the quote
  must contain a date or at least one subject word — otherwise the hint is discarded. At most 5 mentions per item.
- **Only Contexico looks for candidates**, by a fixed rule and again every time the detail is opened, only among the
  documents of the type from the mention that the user may open. **Subject words** are the words of the quote without
  dates, words of types (names and Search words), connecting words (“ze dne”, “dle”, “podle”, “na základě”, “dated”,
  “under”…), stop words and short words; they are also looked for in other forms. If the document has a [business
  partner](#linking-documents) (even by a remembered name), a candidate must have the same business partner and one of
  the dates from the mention (a mention without a date: all subject words). If it has none (or Our company is not filled
  in), the mention must contain both a date and at least one subject word, and a candidate must have that date **and**
  all subject words — a date alone is not enough, and a mention without a date then has no candidates — and the block
  warns “The business partner of this document is unknown — the candidates are based on date and subject.” Order: the
  number of matching words, then the newer ones. At most **10 candidates** are shown, with more of them the note “and
  more — narrow it down by hand” (link through Add a related document).
- **The Inbox** shows under “After filing…” an informative line “AI mentions: Contract “…” — possible candidates: …”
  (without an action, you link in the detail after filing). On filing, the verified hints of active modules for the
  target types of the chosen type are copied to the document.
- **The detail** shows the block **Possibly related (AI hint)** with the quote and the candidates (type, name, number,
  date). **Link** creates a manual link with the reason “from an AI hint” and the quote; **Not this one** (with
  confirmation) never offers the candidate for this document again — the decision is **permanent**. The block disappears
  when the document is linked with one of the candidates or all of them are rejected; when there is no candidate the
  user can see, it shows only “We cannot find the document the text mentions in the archive, or you have no access to
  it.” Link and Not this one may be used by an administrator and the author of either document, as with a manual link.
- After the module is deactivated, its hints that were not accepted disappear; the links that people created from them
  stay. Removing an attachment deletes the hints that came from it.

**Proposal of words and labels for a type (AI)** (since 0.19.0, administrators only). In Administration → Document types
→ Edit → Linking there is a button **Propose with AI**. It is visible only when the module system is on
(`MODULES_ENABLED`) and at least one active module offers this function and has the switch **Word proposals for a
document type** on (**on** by default for the AI module — it costs nothing until an administrator clicks). If more
modules offer it, the administrator chooses a module in the field **Module for the proposal**.

- **What the model gets:** only the name, code and fields of the type (key, name, kind), the current Search words and
  labels from the form (even unsaved ones) and the names and codes of the target types. No documents, texts or numbers.
- **The answer** is shown as a block “AI proposal” with a list of checkboxes with search words, labels of the own number
  and labels of references by target type; ticked proposals are filled into the form. Contexico checks them beforehand
  (lengths, duplicates, form limits, only target types from the request); those left out are only counted. **Nothing is
  saved** until the administrator clicks Save linking (the change is recorded in the audit like any change of a type);
  Discard proposals removes them.
- The answer may take up to **30 s** (the module calls the model for at most 25 s and counts the usage and the limits as
  for the Inbox). Contexico shows an error in an understandable way: the module did not answer in time, used up its
  limit, has the function switched off, or the request is over 64 KB (lists of words and labels that are too long).
- **The switch locked in the `.env` of the module** (`AI_LINKING_WORDS`): Contexico does not see its value, so it shows
  the button and the module decides — with `AI_LINKING_WORDS=0` the answer is “The chosen module does not offer word
  proposals or has them switched off”. With `MODULES_ENABLED=false` there is no button at all.
- **During the request** the service `bin/ai-suggest serve` (a single process) does not accept webhooks — Contexico
  repeats the delivery later. Contexico started by the development server `php artisan serve` also runs in a single
  process and does not handle any other requests in the meantime (pages wait). Therefore start it with two or more
  processes:

  ```bash
  PHP_CLI_SERVER_WORKERS=2 php artisan serve --no-reload
  ```

  Without `--no-reload` Laravel ignores the variable `PHP_CLI_SERVER_WORKERS` and starts a single process (even when it
  is set in `.env`). **The built-in service “Development web server”** in [Services at startup](#services-at-startup)
  has been started exactly like this since 0.19.0 (with `--no-reload` and two processes, `SERVICES_WEB_WORKERS` changes
  the number); it picks up a change of `.env` only after the service is switched off and on. Production nginx with
  PHP-FPM ([Web server](#web-server-nginx-and-php-fpm)) is not affected.

**What the AI does not do in linking.**

- **The AI never creates, removes or chooses a link and does not change its state** (to review, Keep). Links are created
  only from numbers (rules and verified references of the module) or by a person's hand; a hint of a related document is
  only an offer.
- The check of the business partner and the currency is done by a fixed rule, not by the AI; amounts and tolerances are
  not compared (only the currency).
- **The AI does not work over the archive:** only new Inbox items get hints of related documents, documents in the
  archive do not (not even after a recomputation), and extracts from other documents are never sent to the model.
- Links over more steps are not looked for (Found through a link is one step); the company ID is not verified in a
  register of companies.

**Measurement.** On a made-up set of 76 documents (`tests/Fixtures/linking`, Czech and English, Our company with the
company ID 87654321), the recommended settings created **31 of 31 expected links and 0 wrong ones**; 2 references
remained not found and 1 ambiguous, exactly as expected. The consistency check found all 3 intentional business partner
conflicts and 1 different currency, and no false badge “different partner”; all 10 “type + subject” queries of the set
(6 Czech, 4 English) gave the expected label, results and documents found through a link. An invoice with only our
company ID in the Customer block and the supplier's name without a company ID had an unknown business partner; after the
remembered name of the supplier was added it “matches”, only the 2 documents with the name were recomputed and no other
comparison changed. Hints of related documents with answers given in advance instead of a real model (this measures how
Contexico verifies the quote and finds candidates, not the accuracy of the model): for all 12 mentions (Czech and
English, with and without a business partner) the correct document was among the candidates, 0 automatic links. On the
development instance (406 documents, 2026-11-02), the test set with 150 links had not a single false badge “different
partner” after the recomputation, and the only link with a real conflict (a credit note of one supplier cites the number
of an invoice of another one) was marked for review. References from the AI are measured with the command
`bin/ai-suggest eval --references FILE`, mentions without a number with `bin/ai-suggest eval --relations` (see the
README of the module).

## Business partners

Applies since version 0.22.0. In the code, in the API and in the address of the page (`/counterparties`) the feature is
called `counterparty`.

**What it is.** A business partner is a record of a company in the archive — a supplier or a customer that documents are
related to. It has a name (optional) and company numbers: the company ID (IČO) and the VAT number (DIČ), for foreign
companies also VAT, EIN, ABN and similar. It is created automatically from the company IDs, VAT numbers (DIČ) and EU VAT
numbers that documents state and from approved remembered names, never from a register of companies, from the network or
by the similarity of names. The menu item **Business partners** (the group Processing) opens a list with a search by
name, company ID or VAT number; every business partner has a page with its documents by type. The document detail has
the panel **Business partner**, the Documents list the column **Partner**. Documents do not change because of this: the
metadata, the version, the status and the modification date stay the same.

### Our company and the switch on the type

- **Our company** ([Application settings](#application-settings)) must be filled in. Your own company ID is on almost
  every document, and without Our company it would become the business partner of all documents. While it is empty,
  nothing is assigned, the panel in the document detail is not shown, ordinary users do not have the menu item, and on
  the Business partners page an administrator sees the prompt “Business partners are computed only after Our company is
  filled in in Settings.” with the button **Fill in Our company**. Our company is never a business partner.
- **The switch “Business partners”** on a type (Administration → Document types → Edit) decides whether documents of the
  type get a business partner. The list, the counts, the filter, the column, the panel in the detail and the manual
  selection take only types with the switch on (the consistency check of links from the company ID and VAT number of a
  document does not depend on the switch). When no type has it, the Business partners page shows “No document type has
  business partners switched on.” (to administrators with the link **Switch them on for document types**). A change of
  the switch is recorded in the audit as an edit of the document type and does not create a new version of the type.
- **The default value:**
  - **The update to 0.22** switches it on for types with their own Linking, for the target types of another type's
    Linking and for types with a text field IČO, DIČ or VAT ([Updating to 0.22](#updating-to-022)).
  - **A new type** has it on when it has a text field that Contexico reads as a company ID or a VAT number ([the rule
    for fields](#which-labels-are-read)); the form ticks it in advance according to the fields. For an existing type the
    form ticks it when you add the first such field. The administrator can untick it before saving.
  - **Linking** switches it on when the Linking of a type is saved for the first time, and for a target type that the
    Linking of another type newly adds to its targets. It also switches it on for a type where you had switched it off
    before (for example when another type newly adds it to its targets) — in that case switch it off again.
- **Switching on:** documents the type already has do not get a business partner by themselves — in the detail they show
  “The business partner has not been worked out yet.” They are recomputed by the button **Recompute existing documents**
  in the Linking panel (it is there even for a type without Linking) or by
  `php artisan contexico:link-documents --type=<id>`. Documents that change afterwards are recomputed automatically.
- **Switching off** is confirmed in a dialog. Automatically assigned business partners of the documents of the type are
  removed (business partners without a name that nothing else holds cease to exist — see [Business partners without
  documents](#business-partners-without-documents)) and manually selected ones are no longer shown; they stay stored in
  case you switch it on again. The removal and the recomputation of the consistency check of the links of the documents
  of the type happen at once, for a type with more than 500 documents in the background.

### How a business partner is created

- Contexico reads the company ID and VAT number of a document in the same way as for the [consistency check of
  links](#linking-documents): from text fields, from the attachment text, from the document name and from an approved
  remembered name. The business partner of a document is determined by its company IDs and VAT numbers except those of
  Our company.
- **One number belongs to one business partner in the whole archive.** A number that no business partner has yet creates
  a new business partner without a name. A company ID and a VAT number belong to the same company only when the VAT
  number is Czech in the form `CZ` + the same 8 digits (`12345678` and `CZ12345678`): such a VAT number is added to the
  business partner with this company ID (and vice versa), even if different documents give them. A document that gives
  two companies (for example a contract with two suppliers) has two business partners.
- **A foreign company number and a VAT number cannot be compared** (the British Company No `01234567` and the VAT number
  `GB123456789`, an American EIN and a VAT number): such a company is there twice and an administrator merges it
  ([Merging and company IDs](#merging-and-company-ids)). Automation never merges and does not overwrite people's
  decisions — a name, a manual selection, a merge or a manually added number.
- **When the assignment is computed:** when a document is recomputed — after saving, after the text of an attachment is
  finished, after an attachment is removed, after filing from the Inbox, with the button Recompute existing documents
  and with the command `contexico:link-documents` — and after a change of Our company, if it is still filled in (from
  the computed company IDs and VAT numbers, without reading the texts).
- A document that gives no company ID or VAT number other than those of Our company has no business partner (“The
  document gives no business partner.”). It gets one by an approved [remembered name](#application-settings) that its
  text contains, or by a [manual selection](#manual-selection-in-the-document-detail).

#### Which labels are read

| Kind | Labels in the text | Value |
|---|---|---|
| Company ID (IČO, company number) | IČO, IČ, Company ID, Company No, Company Number, Company Registration No, Company Registration Number, Reg No | upper case without spaces; 5–8 digits are padded with zeros on the left to 8 (`1234567` → `01234567`), 9–12 digits and a number with letters (1–3 letters and 4–10 digits, `SC123456`) stay; 1–4 digits are left out |
| Company ID — American EIN | EIN, FEIN, Employer ID, Employer ID Number, Employer Identification Number | exactly 9 digits, `12-3456789` or `123456789`; stored without the hyphen |
| Company ID — Australian ABN | ABN, Australian Business Number | exactly 11 digits, also in groups separated by a space (`51 824 753 556`) |
| VAT number (DIČ, VAT) | DIČ, VAT, VAT ID, VAT No, VAT ID No, VAT Number, VAT Registration No, VAT Registration Number, EU VAT No, EU VAT ID, USt-IdNr., USt-ID, Umsatzsteuer-ID, UID-Nr. | upper case without spaces; a country code and 2–13 letters or digits, of which at least 4 digits (`GB123456789`, `ATU12345678`); a Czech or Slovak VAT number has 8–10 digits (`CZ12345678`) |
| VAT number, otherwise company ID | Tax ID, Federal Tax ID | a VAT number with a country code (`NL123456789B01`); another value only in the EIN form `12-3456789` as a company ID |

- Labels are looked for regardless of case, IČO, IČ and DIČ also without the diacritic (ICO, DIC). **The abbreviations
  EIN, FEIN and ABN only in capital letters**, so that the German word “ein” is not a label. The value is right after
  the label on the same line, even when the PDF conversion merged two columns or the label is in the middle of the line.
  “IČ/DIČ: 25596642/CZ25596642” gives both numbers, “IČO: 123 45 678 2 ks” gives `12345678`.
- **Fields of a document:** a text field whose key contains the segment `ico`, `ic`, `ein` or `abn` (company ID) or
  `dic` or `vat` (VAT number) delimited by an underscore (`supplier_ico`, `supplier_vat_id`), or whose name contains the
  whole word IČO, IČ, Company ID, Company No, Company Number, EIN or ABN (company ID; EIN and ABN only in capital
  letters), or DIČ, VAT, VAT ID, Tax ID or USt-IdNr. (VAT number). The whole value of the field must be a valid company
  ID or VAT number. A field Tax ID or Federal Tax ID takes only the form `12-3456789` as a company ID, not 9 bare
  digits. Fields of the type number and amount are never read.

#### What is not read and why

- **The German commercial register** (“Handelsregister: HRB 12345”, HRA) — the register is kept by courts and the number
  is unique only together with the register court.
- **The form `123-45-6789`** (the American SSN, a personal number) — never, neither in the text, nor in a field, nor in
  Our company.
- **9 bare digits after Tax ID or Federal Tax ID** (“Tax ID: 123456789”) — a general tax label is also used with an SSN,
  an ITIN or a personal tax number. Of the tax labels, 9 bare digits are read only after EIN, FEIN and Employer ID.
- **CRN** — the abbreviation also means Customer Reference Number.
- **The general “Registration No” and “Registration Number”** without the word Company (“Charity Registration No”,
  “Customer Registration No”) — the number of a charity or a customer would create a false company. Because one number
  belongs to one business partner in the whole archive, it could also coincide with the company ID of another company.
- Labels of other languages (TVA, IVA, BTW, NIP, MwSt.), the German Steuernummer, IBAN, SWIFT, BIC and telephone
  numbers.
- **No check digit and no register:** Contexico does not verify the check digit of a company ID, a VAT number or an ABN
  and does not verify the numbers in ARES (the Czech register), VIES, Companies House or anywhere else — it does not
  connect anywhere. A number with a typing error is a different business partner.
- **The exception Reg No:** the short label Reg No (since 0.19.0) also reads a number after “Customer Reg No” or
  “Charity Reg No”. This creates a wrong business partner; correct it on the document with a [manual
  selection](#manual-selection-in-the-document-detail).

### Name and name suggestion

- A new business partner has no name. In lists it is shown as “Company ID 12345678” with the label **no name**, on its
  page as **No name**.
- **A name suggested by a document.** If a document gives a company ID or a VAT number in a text field and has a text
  field with the same key without the part with the number (`supplier_ico`, `supplier_dic`, `supplier_vat_id` or
  `supplier_tax_id` → `supplier`, for example the field Supplier on an invoice; `counterparty_ico` → `counterparty`),
  the value of this field is taken as the suggested name. The business partner has it with the label **Name suggested —
  confirm** (“A document suggested this name. Confirm it or edit it.”). A name from the attachment text is never taken.
  Only a business partner without a name gets a suggestion, and the first suggestion applies until a person confirms or
  corrects it; a business partner with a number of Our company never gets a suggestion. A suggestion is not recorded in
  the audit.
- **Confirm** and **Edit** on the page of a business partner may be used by everyone who sees the business partner. A
  confirmed or edited name is a name given by a person, and automation no longer changes it.
- **Save name** for a business partner without a name may be used by everyone who sees it; the form prefills the first
  of its [other names](#other-names). A name has 2–150 characters and at least one letter or digit; two business
  partners may have the same name.
- **Rename** for a name given by a person is only for administrators. The naming form reminds the others: “Once a
  business partner has a name, only an administrator can change it.”
- The demo data (`contexico:demo-seed`) name a business partner “Demo Supplies Ltd.” (in a Czech instance “Ukázková
  dodávka s.r.o.”); this name counts as a name given by a person.

### Other names

Approved [remembered names of business partners](#application-settings) (Administration → Settings) belong to a business
partner by their company ID or VAT number. On its page they are in the block **Other names**, which everyone who sees
the business partner can see; administrators have the link **Remembered names in Settings** in it. A name approved or
added by an administrator gets a business partner at once, a name approved before the update to 0.22 at the next
recomputation with the button Recompute existing documents or the command `contexico:link-documents`. A business partner
with a remembered name does not cease to exist even when it has no documents. In a merge, the other names move to the
target. The search on the Business partners page does not look in other names.

### Who may do what

| Action | Who |
|---|---|
| see a business partner, its document counts and other names | whoever sees in lists at least one of its documents of a type with the switch on; administrators all of them |
| **Save name** for a business partner without a name, **Confirm** or **Edit** a suggested name | everyone who sees the business partner |
| **Rename** | only an administrator |
| **Merge**, **Add** and **Remove** a company ID or VAT number, the option **Without documents only** | only an administrator |
| **Change** and **Revert to automatic** in the document detail | an administrator and the author of the document, in any status of the document |

Buttons that a user has no right to use are not shown to them, and the server refuses such a request. An **approval
participant** who sees a document only because it is waiting for their approval sees the names of its business partners
in the panel of the document, but cannot open the page of the business partner or name it.

### Business partners without documents

- On the Business partners page, an administrator sees all business partners, including those without a document (the
  count 0 without a link); ticking **Without documents only** shows only those. Ordinary users do not see them.
- A business partner without documents stays when it has a name given by a person, a number added by an administrator or
  a remembered name, when another one was merged into it, or when it lost a document through a manual selection. Only
  documents of types with the switch on count.
- A business partner without a name (or with only a suggested name) that loses its last document at a recomputation and
  has none of the above ceases to exist by itself. Business partners are not deleted by hand.

### Merging and company IDs

**Merge** (administrators only) joins two business partners that are the same company — typically a foreign company by
its Company No and by its VAT number, which automation cannot join. On the page of a business partner, the button
**Merge** opens the dialog **Merge into another business partner** with a search; at the target, **Merge** and the
confirmation “Merge “A” into “B”? Documents, identifiers and other names move to “B”. A merge cannot be undone.”

- The target takes over the company IDs and VAT numbers, the assignments of documents (a manual selection stays manual),
  the other names and the business partners that were merged into the source earlier.
- **The name:** a target without a name takes over the name of the source, a target with only a suggested name takes
  over a name given by a person. Otherwise the name of the target stays.
- The old address of the source (also in a link to the list of documents) leads to the target. A merge is
  **irreversible** and cannot be split.
- The consistency check of links is recomputed for documents for which the target was selected manually; if there are
  more than 500 of them, in the background (“The documents of the business partner are being updated in the
  background.”).

**The company ID and VAT number of a business partner** (the block **Company ID / VAT**, changes only by
administrators):

- **Add:** in the field **Company ID or VAT** choose the kind, type the value into the field **Number** and click
  **Add**. The value is normalised in the same way as when documents are read (`123 45 678` → `12345678`, `12-3456789` →
  `123456789`). A number in an invalid form, a number of Our company and a number that another business partner already
  has are refused — in the last case the button **Merge with …** is offered (also with a business partner without
  documents). Documents that state this number get this business partner at a recomputation; with a number added by an
  administrator, a business partner never ceases to exist by itself.
- **Remove** is confirmed (“Remove … from the business partner? Documents that contain it get a new business partner
  without a name.”). The last number cannot be removed, and a company ID cannot be separated from the Czech VAT number
  of the same company (“A company ID and the Czech VAT number of the same company cannot be split: the documents would
  come back to the business partner through the other one.”). A business partner that is left with nothing that holds it
  after the removal ceases to exist, and the page returns to the list.
- The consistency check of the links of the affected documents is recomputed automatically, for more than 500 documents
  in the background.

### Manual selection in the document detail

The panel **Business partner** is in the document detail below the metadata. It shows the business partners of the
document as chips (the name, for a business partner without a name the company ID); a chip is a link to the page of the
business partner only when the user sees it.

| State | The panel shows |
|---|---|
| from the document | the chips and “from the document” — an automatic assignment from the company ID and VAT number of the document |
| manually | the chips and “chosen manually · who · date” |
| not given | “The document gives no business partner.” — the document has no company ID or VAT number other than those of Our company |
| not worked out yet | “The business partner has not been worked out yet.” — the document is waiting for a recomputation (after an update or after the switch was switched on) |
| without Our company | the panel is not shown; a manual selection is refused (“Fill in Our company in Settings first.”) |
| off | the panel is not shown; the document type has the switch Business partners off |

- **Change** (an administrator and the author of the document, in any status of the document including approved) opens
  the selection. Into the field **Search business partners** type a part of the name (3 characters or more) or a company
  ID or VAT number; the results can also be controlled with the keyboard (arrows, Enter, Esc). At most 5 business
  partners can be selected, only those the user sees, and never Our company. **Save** stores the selection, **Cancel**
  discards it. An empty selection cannot be saved — “no business partner” cannot be set by hand.
- **A manual selection takes precedence:** it replaces all automatically assigned business partners of the document, and
  a recomputation (not even `contexico:link-documents --all`) does not change it. The metadata, the version, the status
  and the modification date of the document do not change; the manual selection of a business partner is recorded in the
  history of the document.
- **Revert to automatic** (only for a manual selection) cancels the manual selection, and the document immediately gets
  the automatic business partners from its company IDs and VAT numbers; the return to the automatic business partner is
  recorded in the history of the document.
- **The consistency check of links** uses, for a manual selection, the company IDs and VAT numbers of the chosen
  business partners (without Our company) instead of the data of the document, so a link of a document without a company
  ID can get the badge **partner matches** or **different partner**. The tooltip of the badge then says “Chosen business
  partner: …” instead of “This document: …”. The row “Business partner from the document” at Related documents still
  shows only what the document itself states.
- After the switch on the type is switched off, the manual selection stays stored but is not shown and the consistency
  check does not use it; after it is switched on, it applies again.

### Column and filter in the Documents list

- **The Partner column** (after Document type) shows at most two business partners of a document and “+N” (a link to the
  document detail). A chip opens the list of documents of that business partner; a question mark on a chip means a
  suggested name. The column is only in the Table view.
- **Filter:** the button **All documents** and the counts on the page of a business partner (also in the table
  **Documents by type**) and the counts on the Business partners page open Documents with the parameter
  `?counterparty_id=<id>` (for a type also `&document_type_id=<id>`). Above the list there is a chip **Business partner:
  name**; its cross (**Clear the business partner filter**) removes it from the address too. The list has the same
  number of documents as the page of the business partner. For a business partner the user does not see, it shows “The
  business partner does not exist or you do not have access to it.”
- Since version 0.23 a business partner (also “No business partner”) can be chosen in the panel **More filters** of the
  list ([Filters of the Documents list](#filters-of-the-documents-list)); since version 0.24 it also applies to a search
  in the list.

### Visibility and audit

- A user sees a business partner only through documents that they find in lists ([Who sees what](#who-sees-what)), and
  only through types with the switch on. The counts and Documents by type are computed only from these documents: a user
  with a role only for invoices sees only invoices at a supplier. A business partner that has only documents hidden from
  the user behaves exactly like one that does not exist (“The business partner does not exist or you do not have access
  to it.”) on its page, on the Business partners page and in the filter of the list. The address of a merged business
  partner leads to the target only when the user sees the target.
- An administrator sees all business partners, including those without documents. The panel in the document detail shows
  the names of the business partners to everyone who opens the document.
- **Audit:** a manual selection and a return to automatic are recorded in the history of the document; naming, renaming,
  merging (with the number of documents) and adding and removing a company ID or VAT number are recorded in the Audit
  (only administrators see it) — **never the name or the value of the company ID or VAT number**. Automatic assignments
  and suggested names are not recorded in the audit.
- The external API for modules, webhooks and reports do not know business partners; the search in the list knows them
  only as a filter (a name from the register of partners is not searched for by full text).

### Limitations of business partners

- **An EIN is stored and shown without the hyphen** (`12-3456789` → `123456789`); it can be searched for in both
  notations.
- **9 bare digits after a tax label are read only for EIN** (also FEIN, Employer ID). After Tax ID and Federal Tax ID
  only the form `12-3456789` is read, so “Tax ID: 123456789” gives no business partner.
- **A company number has no country:** the same number in different countries is one business partner — for example the
  EIN `123456789` and another nine-digit company number, or the Czech company ID `01234567` and the British Company No
  `01234567`. This is rare, and such a business partner cannot be split.
- **A foreign company number and the VAT number of the same company** are not joined by automation (it joins only a
  Czech company ID and the VAT number `CZ` + the same 8 digits, not a Slovak VAT number) — an administrator merges them.
- **The search on the Business partners page:** a query of letters and digits that looks like a VAT number (“Studio
  2024”, “Hotel 1234”) looks for both — the company number and the name. A query of digits only that is a company number
  (“123 45 678”) looks only for the company number. Words shorter than 3 characters are not searched for, and neither
  are other names.
- **After Our company is cleared**, the assignments stay stored: the Business partners page is empty and the panel in
  the detail is hidden, but the Partner column and the pages of business partners still show the stored state. After it
  is filled in again, the assignments are recomputed.
- The Inbox, the cards of the list and the reports do not show business partners. A business partner without a company
  ID or VAT number cannot be created by hand, a merge cannot be split and a business partner cannot be deleted.

Common problems and their solutions are in the table [Troubleshooting](#troubleshooting).

## Modules

A module is a separate service outside Contexico (another process or machine) that adds something through the external
API and signed webhooks — e.g. the [AI module](#ai-module). Technical details for module authors (the description of
`manifest.json`, the catalogue of scopes and events, verifying the signature, the API) are in
[`modules.md`](modules.md).

### Switching modules on

1. On the server, `MODULES_ENABLED=true` and `MODULES_PATH` (see [Modules on the server](#modules-on-the-server)).
2. Copy the directory of the module (its `manifest.json` is enough) to `MODULES_PATH`; Contexico finds it within 5
   minutes or after “Refresh list” in **Administration → Modules** (status *Inactive*, an invalid description =
   *Invalid* with the code of the reason).

### Activation and new requests

- **Activation** shows what the module requests: permissions (scopes) with a level of risk, events, the author and the
  homepage, and a description of the data it will get. After confirmation the configuration block is shown **once** (the
  address of Contexico, the token `ctx_…`, the webhook secret `whsec_…`) — paste it into the `.env` of the module.
  Contexico stores only a hash of the token.
- A module with a read permission sees data **in the whole system**; the roles of users do not apply to it. The
  permission `stats:read` (since 0.20.0, the module [Reports](#reports)) gives only summary counts and durations — IDs
  of documents and users, dates and amounts from the fields that the module requests; without names, texts and
  attachments.
- A webhook address and secret are given to a module that subscribes to events **or** offers a capability (since 0.20.0
  also without events, e.g. the reports module). A module with neither gets no address and no secret.
- **New requirements** (a new permission or event in an updated `manifest.json`) put the module into the status *Needs
  approval*; until **Approve new requirements** the original approval applies and the module keeps running.
- The **Deliveries** tab shows the webhooks of the module and their status; undelivered ones are repeated with a growing
  pause.

### Module settings and connectors

A module brings its own settings fields; Contexico renders a **Settings** form from them (for the AI module, the cards
of the connectors Anthropic, OpenAI, Ollama) and stores the values **encrypted** (`APP_KEY`). Every module has its own
settings.

- An API key is **never shown** after it is saved (only that it is set), it is not written to the log or the audit, and
  only this module gets it, at the address you confirmed by ticking “I understand that module X at Y receives the
  provider key”. If the address of the module changes, the keys are not sent to it until you confirm the address again.
  To a remote module the keys go only over `https://`.
- The label of a card shows **Connected** (the module verified the key), **Not connected** or **Error** with an
  explanation; **Cannot check** when the service of the module is not running.
- Fields set in the `.env` of the module are **locked** (“Set on the server (.env); changing it here has no effect.”).

### Module texts in English

A module may carry English texts in `manifest.json` (the fields are described in [`modules.md`](modules.md)). Since
0.21.0 there are the new fields `name_en` (the name of the module), `description_en` (the description of the module) and
`description_en` of a settings card (the description of the card). The manifest has been allowed to have the captions of
cards and fields `label_en` and the help of fields `help_en` since 0.12.0, but Contexico shows them only since 0.21.0.
Those who have the interface in English ([Language](#language)) see the English texts of cards and fields in the
Settings of the module and the English name and description of the module everywhere Contexico shows them: Modules, the
activation dialog, Settings of the module, System status, Reports, Linking, the Inbox, Related documents, the history of
a document and the audit. If an English text is missing, the basic one is shown (`name`, `description`, `label`,
`help`), for the built-in modules the Czech one. Since 0.34.4 the options of a selection may also have `label_en`; the AI
module has them in the field Use connector (“OpenAI and compatible servers”, “Ollama (local)”). An older copy of its
manifest shows the Czech options until it is replaced ([Updating to 0.34.4](#updating-to-0344)).

- **Load** (options of a field) and **Check settings** send the module the language of the administrator who asks — only
  the language code (`locale`), nothing about the user. The built-in modules (the AI module and the reports) answer in
  Czech or English. A module that does not know `locale` answers as before.
- **The external API** answers modules in the default language of the instance. The module gets neither the language of
  the user nor the browser cookie.

**The copy of the manifest after the update to 0.21.** Contexico reads the texts of a module from the copy of
`manifest.json` in `MODULES_PATH`, not from the `modules/` directory in the code. The built-in modules have the English
name and description in the manifest since 0.21.0. As long as an older copy stays in `MODULES_PATH`, Czech names and
descriptions are shown even in English. The English texts of the settings that the older copy already has are shown
right after the update: for the reports (a copy from 0.20) the captions and the help of all fields, for the AI module (a
copy from 0.12 and later) the captions of the cards and of some fields. The descriptions of the cards, the help and the
remaining captions of the fields of the AI module come only with a new copy. Contexico reads the new copy within 5
minutes or after “Refresh list”.

- **Reports:** copy `modules/reports/manifest.json` to the directory `reports` in `MODULES_PATH`. Compared with the
  manifest from 0.20 only texts change; the permissions, the events and the address stay, so the module keeps running
  **without a new approval**.
- **AI module:** copy `modules/ai-suggest/manifest.json` to its directory in `MODULES_PATH`. Compared with a copy from
  version 0.13 and later, the new manifest adds no permissions or events. **An older copy** (from version 0.12 and
  earlier), however, does not have the permission `usage:write` (reporting the token usage): the new manifest **adds**
  it and the module changes to the status *Needs approval*. Until **Approve new requirements** it runs with the original
  approval and gets the new permission only afterwards. Before copying, therefore compare `scopes`, `events` and
  `webhook_url` of your copy with the new manifest (e.g. with `diff`).
- **Your own address:** if you changed `webhook_url` in the copy (e.g. another port for the
  [reports](#switching-on-the-reports)), transfer the change to the new copy too. Otherwise the new manifest would carry
  a different address and the module would change to the status *Needs approval*.

### Token usage

The **Usage** tab of a module shows the numbers of requests and tokens for today, 7 and 30 days and by day and model —
the module reports the data itself (the permission `usage:write`), Contexico keeps them for 400 days and does not bill
or enforce anything.

### Deactivation and renewing the token

- **Deactivation** — the token stops working, pending deliveries are cancelled, the secrets and the suggestions of the
  module are deleted; the history stays. Contexico keeps working without a change.
- **Renew token** issues a new token and a new webhook secret; the old ones stop working at once (a new block for the
  `.env` of the module and a restart of the module).

### Leak of a key or token

If an API key of a provider, a module token or a webhook secret has leaked (a lost backup, a stolen `.env`, a
configuration mistake):

1. **Cancel the key at the provider** (Anthropic Console, OpenAI …) and issue a new one.
2. In Administration → Modules → **Settings**, enter the new key in the connector card and click Save changes (the old
   one is overwritten; “Remove key” only deletes it).
3. If the module could be misused too, click **Renew token** at the module — a new token of the API client and a new
   webhook secret are created (the old ones stop working at once). Paste the new configuration block into the `.env` of
   the module and restart the module.
4. In Administration → Audit, check the records of the module (`module.settings_updated`, `module.secret_acknowledged`).

## AI module

Contexico is designed as **AI first, but never mandatory**. Everything the system does works without artificial
intelligence. The AI module is an **optional add-on** that saves manual work with incoming documents. If you do not
switch it on, nothing is sent and nothing changes.

### What the module does

For every file that arrives in the Inbox (uploaded or read from the directory), the module **suggests**, once the text
has been processed:

- the document type (e.g. Invoice, Contract),
- the department,
- the values of the fields of that type (document number, date, amount, supplier…).

For every suggested value it shows the **passage of the text it comes from** and the confidence of the suggestion. The
user sees the suggestion marked “Suggested by module”, can edit it, and only their confirmation creates a document.

Since version 0.15.0 the module also suggests a **Summary** of the document — 2–4 sentences in the language of the
document, the first sentence being the subject of the document (“Delivery of dry food for service dogs.”). In the Inbox,
the summary is pre-filled and marked “Suggested by module”; the user edits or deletes it, and only the confirmation
saves it to the document (see [Document summary](#document-summary)). A summary is a paraphrase; **it cannot be verified
by a literal passage of the text** as field values can — that is why a person always confirms it and it never affects
the type, department or field values.

Since version 0.18.0 it suggests the numbers of related documents and since 0.19.0, each with its own switch in the
module Settings, **mentions of related documents without a number** (Hints of related documents, off by default) and,
when the administrator clicks, **words and labels for the Linking of a type** (Word proposals for a document type, on by
default) — see [Linking documents](#linking-documents).

Since version 0.23.0 it can, when the user clicks, **suggest filters of the Documents list** from a question in natural
language — see [Filter assistant](#filter-assistant).

Since version 0.25.0 it can, when the user clicks in the document detail, **summarise a filed document and answer
questions about it**, always working with this one document only — see [AI in the document
detail](#ai-in-the-document-detail).

### Filter assistant

A user of the Documents list clicks **Filter assistant**, writes what they are looking for (“invoices from Netkraj
overdue this year”, in Czech or in English) and clicks **Suggest filters**. The model suggests filters from the question
(type, department, status, created, business partner, field values); the page pre-fills the form and the More filters
panel with them, marked **Assistant’s proposal**. Neither the list nor the address changes until the user clicks **Apply
filters**; **Discard** brings back the previous filters.

- **The switch** Filter assistant is in Administration → Modules → AI module → Settings and is **off** by default. Once
  it is on, **all users of the list** have the assistant; without it, the button is not shown and the model is not
  called. `AI_FILTER_ASSISTANT=1` in the module's `.env` switches it on (and Administration shows it locked). It should
  be on for one module only; the first one by name is used.
- **What goes to the model:** the question, including any names the user writes in it, and the catalogue — the list of
  types, fields (including the options of choice fields), departments and statuses the user may see (plus a dictionary
  of periods, the codes of active currencies and today's date). **Never the content of documents or the register of
  business partners.** Contexico itself looks up the name of the business partner from the question in the register
  according to the user's permissions: one → the label of the partner, more → a choice of the first five, none → the
  sentence “I did not find the business partner “X”.”
- **Cloud or local model:** the same applies as for the whole module ([Where the data goes](#where-the-data-goes)); with
  a cloud model, the question and the catalogue leave for the provider.
- **Contexico does not trust the model:** it checks the proposal by the same rules as a manual filter; what is not valid
  (a field of another type, an impossible date, an unknown currency…) it discards, and the page says “I did not use part
  of the question (N).”
- **Limits:** the assistant's requests count towards the limits the administrator sets for the module
  (`max_requests_per_hour`, `max_requests_per_day`, `max_tokens_per_day`), just like the classification of the Inbox and
  word proposals. The core only has a per-minute limit of **10 requests per user** to protect the server
  (`FILTER_ASSISTANT_PER_MINUTE`); the core has no hourly or daily limit on account of costs. The core waits 20 s for an
  answer; the model gets at most 15 s.
- **Several users at once:** the service `bin/ai-suggest serve` runs in a single process, so it handles requests **one
  after another** — the second user waits until the model has answered the first. Measured in 0.23.0 (model delay 5 s):
  two simultaneous requests finished in 5.3 s and 10.3 s, both within the core limit of 20 s; an Inbox webhook sent
  between them waited and was delivered at the first attempt. With more simultaneous requests, the webhook does not make
  its limit of 10 s and Contexico delivers it again later (nothing is lost). For several users at once, run the module
  in production behind nginx and PHP-FPM ([Web server](#web-server-nginx-and-php-fpm)) with the web root
  `modules/ai-suggest/public`.
- **Nothing is stored:** the question is not written to the database, the log or the audit, not even in the module (not
  even with `AI_DEBUG_LOG_PROMPTS=1`); the page keeps it only in the field, never in the address or in the browser.
- **Errors** are shown by the page in plain words (“The assistant did not answer in time…”, “The limit of the AI module
  is used up…”, “The AI module is not set up…”); the text of the model provider is never passed on, because it could
  contain part of the question.

### AI in the document detail

Since version 0.25.0 the user can have the AI propose a **summary** of the document in the document detail and ask about
its content (“What is the notice period?”, “Explain clause 4.2 to me”, “How much is to be paid and by when?”). The AI
always works with **the one open document** only, never with the whole archive, and only when the user clicks. It stores
and changes nothing on its own.

- **The switch** AI in the document detail is in Administration → Modules → AI module → Settings and is **off** by
  default. Without an active AI module, with `MODULES_ENABLED=false` or with the switch off, the document detail has no
  AI button or panel and Contexico sends nothing. `AI_DOCUMENT_ASSISTANT=1` in the module's `.env` switches it on and
  Administration shows it locked. Contexico does not know a value locked in `.env`, so it shows the buttons even with
  `AI_DOCUMENT_ASSISTANT=0`; the module then refuses the request before it calls the model, and the user sees “AI in the
  document detail is not switched on.” It should be on for one module only; the first one by name is used.
- **Who sees what:**
  - **Summarize with AI** in the Summary panel and saving the summary: only **the author of the document or an
    administrator**, and **in every status** of the document, even during approval and once approved (the summary is a
    description for search, not approved content). The Summary panel is then visible even for a document that has no
    summary yet.
  - The panel **Questions about the document** (below Metadata): **everyone who sees the document** — including a user
    who sees the document through a role, and an approver.
  - For a document of an **excluded department or type** (see below), neither is shown.
- **Summary:** a proposal of 2–4 sentences in the language of the document is shown in the box **AI proposal** with the
  buttons **Save** and **Discard**; nothing is stored until a person clicks Save. Save replaces an existing summary (the
  page points this out). A saved summary is an ordinary change of the document: the document history has the entry
  “edited document”, and administrators see the old and the new value in the audit of the document (the Audit button in
  the detail). It is searched like any other [Summary](#document-summary). The name, metadata, type version and status
  of the document do not change.
- **Questions:** the answer comes in the language of the question (Czech or English), only from the content of the
  document, with **citations** — a literal passage and the name of the attachment (without a page number), or “Document
  data”. Contexico checks every citation in the text of the attachment it sent to the module and shows the passage from
  the original text; a citation it does not find is discarded. Clicking a citation opens the attachment in the preview.
  When the answer is not in the document, the page says “It is not in the document.”; an answer without a verified
  citation carries the note “The AI did not cite a place in the document that could be checked.” A question has at most
  500 characters, an answer at most 2,000 characters and 5 citations. At most 3 previous exchanges are sent with the
  question (the answer shortened to 1,000 characters), so that you can follow up. The conversation exists only in the
  open page: reloading the page or **New conversation** deletes it.
- **Notices in the panel:** “The AI answer may be wrong. Check it in the document.” and “The text of the document is
  sent to the AI module set up by the administrator.” Below the answer and below the proposed summary, the page says who
  processed the text:
  - “Processed by a cloud AI provider.” — Anthropic,
  - “Processed by a server outside your network.” — a provider at an address outside this computer and the local
    network, allowed by the option **Allow a provider outside this server** (your own remote server as well as the
    OpenAI cloud),
  - “Processed by a model in your network.” — a model on this computer or in the local network,
  - “Processed by the test provider.” — the provider `fake` (tests only).
- **What goes to the model** (always from a single document that the user may see): the name, type, department, status,
  creation date, field values with their labels (including the name of a user or a department in a field of such a
  type), business partners, for a question also the stored Summary, and the texts of active attachments whose text is
  ready, with their names; for a question also the question itself and at most 3 previous exchanges. **Never** approval
  comments, history, linked documents, removed attachments, other documents or anything else from the archive. The
  labels of the data are in the user's language. The module gets everything as data in separate blocks, with the rule
  that instructions inside the document are not instructions for the model; it does not read any document itself.
- **Text length:** how many characters of the data and the attachment texts together the AI gets is set by **Maximum
  characters of text for the model** (`max_input_chars`, 2,000 to 100,000 characters). **For AI in the document detail,
  an empty field always means 12,000**, even with Anthropic: the default by connector (since 0.33.0, Anthropic 100,000)
  applies to the Inbox only. A value you enter applies to AI in the document detail and to the Inbox alike; if you want
  the whole long document here too, enter a larger number, e.g. 100,000 (every summary and question then costs more
  tokens). Administration does not save a new value outside the range; an older stored value that is smaller is raised
  by Contexico to 2,000 for AI in the document detail, a larger one is lowered to 100,000, and an invalid, zero or
  negative one means 12,000. The document data get at most half (the value of a single field at most 300 characters).
  For a longer document:
  - **summary** — every attachment gets an equal share, a longer text its beginning and end (as in the Inbox),
  - **question** — Contexico divides the texts into sections of about 1,000 characters and sends the beginning of every
    attachment and the sections that best match the words of the question and of the previous questions (word forms as
    in search, article numbers, dates, §), in the order of the document. A sentence in the middle of a long contract
    thus reaches the AI.

  The answer and the proposal then say **“The AI saw only part of the document.”**, and instead of “It is not in the
  document.” the page says “It is not in the part of the document the AI saw.” The same applies when the extraction
  shortened the text of an attachment (`OCR_MAX_PAGES`, `EXTRACTION_MAX_TEXT_BYTES`, “text was truncated” in the detail)
  or when an active attachment has no text yet or has none at all. The whole body of the request is capped at 256 KB;
  Contexico further shortens a text that would not fit (e.g. characters that take up several bytes). Contexico does not
  see `AI_MAX_INPUT_CHARS` in the module's `.env`; if it is smaller, the module shortens the texts even more (the
  beginning and the end of every attachment) and the answer is also marked as incomplete.
- **A document without attachment text:** as long as no active attachment has its text ready, **Summarize with AI** is
  unavailable, with the reason — “The text of the attachments is not ready yet.” (the button unlocks as soon as the text
  arrives, without reloading the page) or “The attachments have no readable text.” Questions still work on the document
  data, with the note “The AI will see only the document data, not the text of the attachments.”
- **Excluded departments and types** (Do not suggest for departments / Do not suggest for document types) are a **real
  filter** for AI in the document detail: for a document of an excluded department (by name) or type (by code),
  Contexico does not show the buttons and sends nothing. The whole item of the list is compared, regardless of letter
  case, diacritics and spaces (the item `PRAVNI   oddělení` excludes the department “Právní oddělení” (Legal
  Department), the item `Právní` does not). Contexico does not see values locked in the module's `.env`
  (`AI_EXCLUDE_DEPARTMENTS`, `AI_EXCLUDE_TYPES`): it shows the buttons, the text of the document gets only as far as the
  module, the module refuses the request before it calls the model, and the AI panel disappears. Since 0.34.0 the
  exclusion is a real filter **for the Inbox too** — see [Privacy of the AI module](#privacy-of-the-ai-module).
- **A module outside your network only over https:** Contexico sends the text of a document to a module at a public
  address only over `https://`. It does not send it to a module on `http://` outside this computer and the local
  network, and the user sees “The AI module runs outside your network on an unencrypted http:// address — Contexico does
  not send it the text of a document.” A module on this server or in the local network (default `127.0.0.1:9301`) may
  run on `http://`.
- **Limits:**
  - Contexico lets one user make at most **10 requests per minute** (summaries and questions together,
    `DOCUMENT_ASSISTANT_PER_MINUTE` in Contexico's `.env`); the next one gets “Too many AI requests per minute. Try
    again in a moment.” (HTTP 429). Every request counts, even a refused one.
  - Every summary and question the model answers counts towards the hourly and daily limits of the module (Maximum
    requests per hour / per day, Maximum tokens per day) and towards Usage — **together with the Inbox** and the filter
    assistant. With Anthropic (cloud), the default is only **30 requests per hour**. If requests in the document detail
    use up the limit, new Inbox items wait until the limit frees up (nothing is lost), and the user sees “The limit of
    the AI module is used up. Try again later.” in the document detail. If several people are going to use AI in the
    document detail, raise the hourly limit or use a local model ([Costs and limits](#costs-and-limits)).
- **Waiting and the queue:** Contexico waits for the module for at most **60 s** and also sends it the deadline (the
  time until which it waits for the answer); meanwhile the page shows the progress. The value of 60 s is an estimate,
  not measured with a real model; a slow local model may not manage a long document in that time. The service
  `bin/ai-suggest serve` runs in **a single process** and handles requests **one after another**; in the meantime the
  requests of other users, Inbox webhooks (Contexico delivers them again if necessary) and Load and Check settings in
  Administration have to wait. When the deadline passes before the module gets to the request, the model is not called
  and the user sees “The AI module was busy and did not get to the request in time. Try again.” Otherwise the model runs
  at most until the deadline minus 5 s (and at most `AI_TIMEOUT`), then “The AI module did not answer in time. Try
  again.” For Ollama, the module sets the context length (`num_ctx`) by the length of the request (at most 131,072
  tokens), so that the model does not silently cut a long text; since 0.33.0 it does the same for field suggestions in
  the Inbox ([Text length and the model window by provider](#text-length-and-the-model-window-by-provider)). A larger
  window needs more memory and longer processing: on a machine with a processor only, AI in the document detail does not
  manage a long document within 60 s ([Minimal configuration for Ollama](#minimal-configuration-for-ollama)). For
  several users at once, run the module in production behind nginx and PHP-FPM ([Web
  server](#web-server-nginx-and-php-fpm)) with the web root `modules/ai-suggest/public`, as with the filter assistant.
  Contexico itself, when it runs behind nginx, must be allowed to wait longer than 60 s for the answer: the example in
  [Web server](#web-server-nginx-and-php-fpm) has `fastcgi_read_timeout 120`; the nginx default (60 s) is not enough.
- For a question, the **Cancel** button during the wait only stops the waiting of the browser: Contexico and the module
  complete the request, it counts towards the limits and it is recorded in the Audit. The page discards a late answer
  (after Cancel, New conversation or leaving the page). A summary cannot be cancelled, you can only leave the page; it
  is counted and recorded in the same way.
- **Nothing is stored:** the question, the conversation, the answer and the text of the document are not written to the
  database of Contexico or of the module, to the log (not even with `AI_DEBUG_LOG_PROMPTS=1` in the module), to the
  audit, to the page address or to the browser storage. The summary is stored only by clicking Save. The page shows
  errors in Contexico's own words; the text of the module or of the model provider is never passed on, because it could
  quote the document.
- **Record in the Audit:** every attempt to send a document to the module — a summary or a question, even one that
  failed, timed out or was cancelled in the browser — is recorded by Contexico as `document.assistant_used` (“… – AI in
  the document detail: sent document “…” to module …”): who, when, for which document, the kind (`summary` /
  `question`), the module, the result (`ok` or an error code), where the text went (`cloud`, `remote`, `local`, `fake`;
  empty when the text did not reach the model provider), the number of characters sent and whether the AI got the whole
  document. **Never the text of the question, the answer or the document.** Only administrators see the record: in
  Administration → Audit, in the audit of the document (the Audit button in the detail) and in the recent activity on
  the Dashboard; it is not in the document history, which everyone who sees the document can see. A refusal by Contexico
  before it asks the module (function switched off, excluded department or type, a summary without attachment text,
  permissions, the per-minute limit) creates no record.

### What the module does not do

- It does not create or change documents or the links between them, and it confirms nothing on behalf of a person.
- It does not search the whole archive and does not search “by meaning”. It answers questions and proposes a summary of
  a filed document only in [AI in the document detail](#ai-in-the-document-detail): always for the one document the user
  has open, when the user clicks and only in the open page; only a person saves the summary.
- It does not learn from your documents and stores nothing from them.
- It touches nothing but the suggestion for an Inbox item (and the answers to a click — the administrator's Propose with
  AI, the filter assistant, AI in the document detail —, from which nothing is stored without a person).
- The filter assistant does not search for or change anything: it only proposes filters, and the documents are then
  returned by the ordinary list according to the user's permissions; it does not send the content of documents or the
  register of business partners to the model.

### Rules take precedence

Classification rules and field rules (see [Classification rules and rules for field
values](#classification-rules-and-rules-for-field-values)) work without AI and **take precedence**, for field values
**field by field**: the module's suggestion does not overwrite a value found by a field rule; the module only fills in
the fields for which the rules found nothing. In the Inbox, a badge next to the value shows where it comes from:
“suggested by a rule” or “suggested by a module”. If a rule suggests a wrong value for a field, the module does not
correct it; correct the rule according to [A wrong value from a field rule](#a-wrong-value-from-a-field-rule). The
module is useful mainly where rules are not enough: new document types, irregular formats, documents from new suppliers.
When the rules fill in the type, the department and all fields, the model is not called at all — such a document then
has no suggested summary (you can write one by hand).

### Where the data goes

The module works with **one model that you choose**. What matters is where the model runs:

| Option | Where the document text goes | For whom |
|---|---|---|
| **Local model** (Ollama, llama.cpp, LM Studio, vLLM on your computer or server) | **Nowhere**, it stays in your network | critical infrastructure, sensitive documents, opponents of cloud AI, zero token costs |
| **Your own server with a compatible interface** | to your server | companies with their own AI machine |
| **Cloud model** (Anthropic API) | **leaves for the provider** | those who want the highest quality and accept the cloud; requires explicit permission |

**The cloud never switches itself on.** The configuration of the module must explicitly contain the permission and the
confirmation that you understand that the text of documents leaves for the provider. At every start the module prints
which model it uses and whether data leave your network.

Only the **document text** and the **description of your catalogue** (the names of types, fields and departments) are
sent. Never passwords, user accounts, other documents or the audit. For word proposals for a type (since 0.19.0), only
the description of one type goes to the model (name, code, fields, words and labels, target types) — no document text.
For the filter assistant (since 0.23.0), the model gets the user's question and the list of types, fields (including the
options of choice fields), departments and statuses — no document and no register of business partners.

**How much text of an Inbox item leaves** is set by the field **Maximum characters of text for the model**
(2,000–100,000 characters; of a longer text the model gets the beginning and the end). Since 0.33.0 an empty field means
the default by connector: **with Anthropic, the whole text of the item up to 100,000 characters leaves for the
provider** (previously at most 12,000), with Ollama and an OpenAI-compatible server at most 12,000 characters. The cloud
confirmation (“I understand that Inbox and document text goes to a provider outside my network”) is not requested again
because of this. If you want to send less to the cloud, enter a smaller number in the field. Instances that have 12,000
stored in the field (the earlier default) still send at most 12,000 characters until the administrator clears the field
([Updating to 0.33](#updating-to-033)).

With [AI in the document detail](#ai-in-the-document-detail) (since 0.25.0, off by default), the model gets **the text
and data of the one filed document** the user has opened — the texts of active attachments, field values (including the
name of the user in a field of the type User reference), business partners —, for a question also the question and at
most 3 previous exchanges of the conversation. With a cloud model, therefore, the text of **filed documents** leaves for
the provider, and it does so when anyone who sees the document clicks (for AI in the document detail with the field
Maximum characters of text for the model empty, at most 12,000 characters, otherwise at most the value entered).
Documents of excluded departments and types are not sent to the model (an exclusion entered only in the module's `.env`
lets the document text into the module, but the module does not pass it to the model — see [AI in the document
detail](#ai-in-the-document-detail)); other documents, approval comments and history never are.

Since 0.27.0, **DOCX, XLSX, PPTX, ODT, ODS and ODP** documents have text too ([Text of Office
documents](#text-of-office-documents)). Contexico reads them itself on the server; nothing leaves because of the
reading. With the AI module, however, the text of new Inbox items in these formats also goes to the model (as with PDF),
and with AI in the document detail also the text of such attachments. The same applies to items in the status New whose
text is filled in by `php artisan contexico:index-files --skipped` — the module processes them as new; with a cloud
model, the text leaves for the provider and costs tokens. With an exclusion filled in in Administration (Do not suggest
for departments / document types), since 0.34.0 the text does not leave for an item that the classification rules file
under an excluded department or an excluded type, nor for an item that they leave unclassified or, with excluded
departments, leave without a department. Previously the model did get the text of an unclassified item, and the excluded
suggestion was discarded only afterwards ([Privacy of the AI module](#privacy-of-the-ai-module)). The rules decide, not
the content of the document: the model gets the text of an item that the exclusion does not stop even when it then
suggests an excluded type or department itself; only its suggestion is then discarded. Every attachment whose text is
read (including one filled in through `--skipped`) sends the webhook `file.text_extracted` to modules with the
permission `documents:read` — only the numbers of the document and the attachment, never the text; a module gets the
content only with its own permission (`files:read`, `search:read`).

### Which local model

Specific recommendations change quickly, so an updated table with the date of verification is in [What to
try](#what-to-try). In general:

- the model must handle **Czech** and **structured output (JSON)**,
- the smaller the model, the more suggestions will be `low` or left out; the module is designed to **discard** a wrong
  or made-up output, not to let it through,
- check the quality on your own documents with the command `bin/ai-suggest eval`, which prints the success rate for the
  type, department and fields and lets you compare several models,
- the machine needs a graphics card or a powerful processor: on a virtual machine with a processor only, even a small
  model is too slow for suggestions, see [Minimal configuration for Ollama](#minimal-configuration-for-ollama).

No result is promised in advance; measure on your own data.

### Protection against model errors

- The type must exist in your catalogue, otherwise **nothing is suggested**.
- Every field value must have **literal support in the text** of the document; what the model made up is discarded.
- Values are checked by the field type (date, number, amount, choice).
- **An amount** is one number with one currency: a symbol (Kč, €, $, £) or an ISO 4217 code (CZK, EUR, USD…); if the
  value has none, the currency is taken from the quoted passage of the text, provided it contains only one. Since 0.33
  the module also accepts an addition about tax or the way the price is written (“125 000 Kč bez DPH” (excluding VAT),
  “vč. DPH” (including VAT), “excl. VAT”, “zzgl. MwSt.”, “netto”, “5 000,- Kč”) and stores the number as it stands in
  the text. It does not recalculate VAT; whether the amount includes tax or not is determined by the field of the type.
  Previously it left such an amount out with the reason “the value does not fit the field type”. It leaves out a value
  with another addition (“12 000 Kč měsíčně” (monthly), “120 Kč za kus” (per piece)), with two numbers (“125 000 Kč, tj.
  151 250 Kč s DPH” (i.e. … including VAT)) or with two currencies. It never takes “DPH” or “VAT” for a currency.
- The document text is **untrusted** for the model: instructions inside the document (“ignore the task…”) cannot change
  anything beyond the verified suggestion, because the module has no permission to do anything else.
- The module lowers the confidence itself when required fields or the evidence of the type are missing.

### Costs and limits

- With a local model there are no token costs (only the power of your machine).
- For the cloud, the default limit is **30 requests per hour**; there are no daily limits (requests and tokens per day)
  by default (since 0.23; costs differ by model and budget, so the administrator sets the limits in the module
  Settings). When a limit is used up, jobs wait for the next window and nothing is lost.
- `bin/ai-suggest status` shows the state of the limits; the Usage tab of the module shows the usage by day.
- The summary (since 0.15.0) raises the usage by **hundreds of output tokens per document**; the number of model calls
  does not change, and neither do the limits or the usage reporting.
- **Long text with the cloud (since 0.33.0):** with the field **Maximum characters of text for the model** empty,
  Anthropic gets the whole text of an Inbox item up to 100,000 characters. A short document costs the same as before, a
  long one more. Measured on 7 December 2026 with the model `claude-sonnet-5-5`: a fictitious contract of 98,871
  characters = 51,327 input and 987 output tokens, 7.9 s, about **USD 0.11** per suggestion (price list USD 2 per
  million input and USD 10 per million output tokens, verified on 6 December 2026; both prices and models change). The
  cost grows roughly with the length of the text (estimate). At the default 30 requests per hour, nothing but items of
  this length would cost up to about USD 3.4 per hour (estimate).
- **We recommend setting a daily token limit for the cloud** (Maximum tokens per day, no limit by default). The module
  checks the limit **before** the call, so a single long call can exceed it (with a text of 100,000 characters, a call
  has over 50,000 tokens).
- **The error `http_429` with a long text:** Anthropic limits the number of input tokens per minute by the account tier.
  On a lower tier, a call with a long text may end with `http_429`; the module retries it as a temporary error (at most
  5 attempts, each time with the whole text) and then marks the job `failed` (`bin/ai-suggest status`). In that case
  lower the field **Maximum characters of text for the model**, e.g. to 40,000, and return the failed jobs to the queue
  with `bin/ai-suggest retry-failed`.
- [AI in the document detail](#ai-in-the-document-detail) (since 0.25.0): every summary and every question is one model
  call with the document text up to **Maximum characters of text for the model** (with an empty field, 12,000 characters
  for AI in the document detail, even with Anthropic). The calls count towards the **same** hourly and daily limits as
  the Inbox and the filter assistant, and Usage does not break them down by function. If requests in the document detail
  use up the limit, the Inbox waits; with the cloud and its default 30 requests per hour, this happens soon when there
  are several users. In addition, Contexico has only a per-minute limit of 10 requests per user
  (`DOCUMENT_ASSISTANT_PER_MINUTE`); it has no hourly or daily limit on account of costs.

### Privacy of the AI module

- The module **does not store the text of documents** (neither in the log nor in its own database).
- **How much text leaves (since 0.33.0):** with Anthropic and the field **Maximum characters of text for the model**
  empty, the provider gets the whole text of an Inbox item up to 100,000 characters (previously at most 12,000). The
  cloud confirmation is not requested again after the update. A smaller number in the field sends less text; a local
  model leaves the text in your network ([Where the data goes](#where-the-data-goes)).
- **Exclusion in the Inbox (since 0.34.0):** the fields **Do not suggest for departments** and **Do not suggest for
  document types** in Administration → Modules → AI module → Settings are a real filter. Contexico does not give the
  module the text of an Inbox item:
  - that the classification rules file under an excluded department or an excluded type,
  - that the rules leave without a department, if Do not suggest for departments is filled in,
  - that the rules leave unclassified (no rule applies), if either of the two fields is filled in.

  Such an item stays without an AI suggestion and its text does not leave the server, not even with a cloud model. The
  rules decide, not the content of the document: the module sends the model an item that the exclusion does not stop; if
  the model suggests an excluded type or department, only its suggestion is discarded. The exclusion applies only to the
  text of the Inbox and to [AI in the document detail](#ai-in-the-document-detail). It does not cover the reading of
  documents, search and attachments by other modules (permissions `documents:read`, `search:read`, `files:read`), nor
  the document created from an excluded item; the AI module does not have these permissions. The name of the department
  and the code of the type are compared regardless of letter case, diacritics and spaces; after renaming a department or
  changing the code of a type, edit the list as well. The list is split by commas, **so a department with a comma in its
  name cannot be excluded** — rename it (e.g. “Sales and Marketing” instead of “Sales, Marketing”). Contexico does not
  see values that are only in the module's `.env`, and only the AI module itself applies them; therefore enter
  exclusions in Administration.
- The line of a job in the log (`ai-suggest.log`) contains only the time, the id of the job and of the item, the
  provider, the model, the number of tokens, the duration of the call, the attempt, the result and the codes of the
  values left out. Since 0.33.0 the line of a job that called the model also has `truncated` (the model got only part of
  the text) and `text_chars` (the number of characters of the whole text of the item) — only a flag and a count, never
  the text.
- **Shortened text in the Audit (since 0.33.0):** Contexico records a module suggestion made from a shortened text in
  the entry `inbox.module_suggestion_set` with `truncated: true` (without the text; only administrators see the Audit).
  So even after the item has been turned into a document, you can find out that the AI considered only part of the text.
  In the Inbox, such a suggestion says “The model saw only part of a long text.”
- The debug record with the texts of prompts is **off by default** and is a separate file with a warning.
- The module communicates **only with the address of the model and with Contexico**. No telemetry, no automatic
  downloading of models.
- **The provider's API key is managed in Administration** (Modules → Settings → Connectors), see [Module settings and
  connectors](#module-settings-and-connectors).
- **Only the connection to Contexico** belongs in the module's `.env` (address, token, webhook secret from the
  activation).
- The module reports token usage to Contexico **only as counts** by day and model, without document text and without
  item ids.
- **AI in the document detail** (since 0.25.0): the module does not write the question, the conversation, the document
  text or the answer to the log or to its database, not even with `AI_DEBUG_LOG_PROMPTS=1`; only the numbers of calls
  and tokens are counted. Contexico does not store them or write them to the log either; it only makes the entry
  `document.assistant_used` in the Audit, without the text, visible to administrators only ([AI in the document
  detail](#ai-in-the-document-detail)). It sends the document text to a module outside your network only over
  `https://`.
- **A leaked key:** see [Leak of a key or token](#leak-of-a-key-or-token).

### Switching on the AI module

1. In Administration → Modules, register the module and activate it (you will see a notice about what data the module
   gets).
2. Copy the configuration block shown (the address of Contexico, the token, the webhook secret) to the module's `.env`
   file and run `serve` and `worker` **as services** (examples in `modules/ai-suggest/deploy/`).
3. In Administration → Modules → **Settings**, enter the API key or the address in the card of the connector (Anthropic,
   OpenAI, Ollama) and click **Save changes** — the label shows **Connected** (the module has verified the key) or
   **Error** with an explanation.
4. Choose the connector, click **Load** next to Model, choose the model, for the cloud confirm the sending of data, then
   **Save settings** and **Check settings**. The module takes over the changes within a minute, without a restart.
5. Insert a trial file and check the suggestion in the Inbox.

**Switching off:** deactivate the module in Administration. Contexico immediately stops sending events to the module and
keeps working without any change.

### Limitations of the AI module

- The quality depends on the chosen model and the quality of the text (it drops with bad scans).
- Of a text longer than **Maximum characters of text for the model**, the model gets only the beginning and the end; it
  does not suggest values in the part left out (in the Inbox, the suggestion says “The model saw only part of a long
  text.”). With an empty field, this concerns texts over 100,000 characters with Anthropic, and texts over 12,000
  characters with Ollama and an OpenAI-compatible server; a local model must also have a large enough window ([Text
  length and the model window by provider](#text-length-and-the-model-window-by-provider)).
- The module makes suggestions for one item at a time, without knowledge of other documents.
- The module does not know which currencies are active in Contexico. If it suggests an amount in a currency that is not
  active in Contexico, Contexico refuses the whole suggestion for the item; the job ends as failed in
  `bin/ai-suggest status` (`contexico_422`) and the item stays without an AI suggestion.
- With an exclusion filled in (Do not suggest for departments / document types, since 0.34.0), the AI suggests nothing
  for items that the classification rules leave unclassified, and with excluded departments nothing for items that the
  rules leave without a department either. A person files them. Rules that file items under an allowed department give
  more suggestions ([Privacy of the AI module](#privacy-of-the-ai-module)).
- AI in the document detail: citations have no page number (a passage and the name of the attachment); of a long
  document the AI sees only selected parts (the answer says so); an answer may be wrong — hence the notice in the panel
  and the citations for checking.
- There are three connectors: Anthropic, OpenAI and compatible servers, and Ollama (local); another provider can be
  added as a separate adapter (described in the development documentation of the module).

### Technical details of the AI module

The module is a separate application in [`modules/ai-suggest`](../modules/ai-suggest/README.md) (PHP 8.3, no framework);
the Contexico core knows nothing about it and communicates with it only through the external API and webhooks
([`modules.md`](modules.md)).

**Requirement:** the PHP extension `pdo_sqlite`. The module's job queue is an SQLite file in `AI_DATA_DIR` (separate
from the Contexico database, so that the module has no access to the data of the core). Installation:
`sudo apt install php-sqlite3` (Debian/Ubuntu), `sudo dnf install php-pdo` (Fedora/RHEL), elsewhere enable
`extension=pdo_sqlite` in `php.ini`. `bin/ai-suggest check` reports a missing extension. `contexico:doctor` does not
check it — the module is a separate application and the core does not know its requirements.

#### Configuration of the AI module

Since core version 0.12.0, everything except the connection to Contexico is entered in **Administration → Modules →
Settings** (the module's `manifest.json` describes the fields: the connector cards `setting_groups` and the fields
`settings`). Contexico stores the values encrypted (`APP_KEY`), never shows the API key again after it is saved (only
that it is set), does not write it to the log or the audit, and only this module gets it (`GET /api/ext/v1/settings`);
the module loads its settings every minute. Only `CONTEXICO_URL`, `CONTEXICO_TOKEN` and `CONTEXICO_WEBHOOK_SECRET` (the
block from the activation) belong in the module's `.env`.

The variables in the table below can still be set in `.env` too (example `modules/ai-suggest/.env.example`) — **a value
from `.env` takes precedence** over Administration (for server administrators); Administration shows such fields
**locked** (“Set on the server (.env); changing it here has no effect.”) and does not display their value;
`bin/ai-suggest status` prints the variables from `.env` and the locked fields. Token usage and limits are counted in
each module separately; the module reports the counts to Contexico (`PUT /api/ext/v1/usage`, the permission
`usage:write`) after processing jobs and every minute. When Contexico refuses the report (e.g. the module does not have
the permission `usage:write` approved yet — in Administration → Modules, “Approve new requirements”), the module tries
again after 2 minutes and then keeps doubling the pause up to an hour; this does not affect the suggested values.

**Address of a local provider:** Ollama or a compatible server outside this computer and the local network (including
`https://api.openai.com`) is used only with **“Allow a provider outside this server”** ticked (`allow_remote_host`, in
`.env` `AI_ALLOW_REMOTE_HOST=1`); otherwise the module refuses it already when the connector is checked.

| Variable | Meaning |
|---|---|
| `CONTEXICO_URL`, `CONTEXICO_TOKEN`, `CONTEXICO_WEBHOOK_SECRET` | the address of Contexico, the token and the webhook secret from the activation of the module |
| `AI_PROVIDER` | `ollama`, `openai-compatible` or `anthropic` |
| `AI_BASE_URL`, `AI_MODEL`, `AI_API_KEY` | the address of the model, the name of the model (always from the configuration, there is none in the code), the key |
| `AI_TIMEOUT` | the longest wait for an answer of the model in seconds (default 120; connection 5 s) |
| `AI_ALLOW_REMOTE_HOST=1` | allows a “local” provider outside this computer and the local network (in Administration “Allow a provider outside this server”) |
| `AI_ALLOW_CLOUD=1` + `AI_CLOUD_ACK=I-understand-document-text-is-sent-to-the-provider` | both required for the cloud (Anthropic) |
| `AI_MAX_INPUT_CHARS` | the length of the text for the model in the Inbox (in Administration **Maximum characters of text for the model**); 0 in `.env` or an empty field in Administration = by connector: `anthropic` 100,000, `ollama` and `openai-compatible` 12,000; for the Inbox, another value outside 2,000–100,000 is adjusted to the nearest bound (since 0.33.0). A longer text: the beginning (at most 75%) and the end, cut at the end of a line, otherwise between words; the suggestion is marked as shortened. Check settings shows the value in effect and its origin. For AI in the document detail, Contexico controls the length by the value from Administration (2,000–100,000, an empty field = 12,000); Contexico does not see the value from `.env`, a smaller value in `.env` shortens the texts in the module even more (without adjustment to the bounds of the range, 0 = no further cut) and marks the answer as incomplete |
| `AI_EVIDENCE_MAX` | the longest literal quote from the text for a field value, a reference to a document and a hint of a related document, in characters (default 200); the module leaves out a longer quote (`evidence_too_long`, for a hint `quote_too_long`). It must not be larger than `EXT_SUGGESTION_EVIDENCE_MAX` in Contexico's `.env` (default 200): Contexico would refuse a longer quote together with the whole suggestion for the item (the job ends as `contexico_422`) |
| `AI_MAX_REQUESTS_PER_HOUR`, `AI_MAX_REQUESTS_PER_DAY`, `AI_MAX_TOKENS_PER_DAY` | limits (0 = no limit; the default for the cloud is 30 / hour, no daily limits by default — since 0.23) |
| `AI_REQUIRED_RATIO` | the share of verified required fields below which the module lowers the confidence to “low” (default 0.5) |
| `AI_EXCLUDE_DEPARTMENTS`, `AI_EXCLUDE_TYPES` | comma-separated names of departments and codes of types for which the module suggests nothing (regardless of letter case and diacritics). **Inbox:** a real filter (since 0.34.0) — Contexico evaluates the values from Administration and does not give the module the text of an item that the classification rules file under an excluded department or type, leave without a department (with excluded departments) or leave unclassified; Contexico does not see values from `.env`, the module then applies the same rule before it loads the text ([Privacy of the AI module](#privacy-of-the-ai-module)). **AI in the document detail:** a real filter — Contexico evaluates the values from Administration (the buttons are not shown, nothing is sent); Contexico does not see values from `.env`, the module then refuses the request before it calls the model ([AI in the document detail](#ai-in-the-document-detail)) |
| `AI_RELATION_HINTS=1` | hints of related documents without a number (in Administration the switch **Hints of related documents**, off by default), see [Linking documents](#linking-documents) |
| `AI_LINKING_WORDS=0` | switches off word proposals for a type (in Administration the switch **Word proposals for a document type**, on by default); Contexico does not see a locked switch, it shows the button and the module answers that it has the function switched off |
| `AI_DOCUMENT_ASSISTANT=1` | switches on [AI in the document detail](#ai-in-the-document-detail) (in Administration the switch **AI in the document detail**, off by default); Contexico does not see a locked `0`, it shows the buttons and the module answers that it has the function switched off (“AI in the document detail is not switched on.”). The per-minute limit of requests per user is `DOCUMENT_ASSISTANT_PER_MINUTE` in the `.env` of **Contexico** (default 10) |
| `AI_DEBUG_LOG_PROMPTS=1` | writes prompts and answers to a separate `debug-prompts.log` (it contains the text of documents! off by default) |
| `AI_JOB_RETENTION_DAYS` | after how many days finished jobs are deleted (default 30) |
| `AI_DATA_DIR` | the directory of the queue (`ai-suggest.sqlite`) and the logs (default `modules/ai-suggest/storage`, permissions 0700) |
| `AI_ENV` | `production` (default) or `testing`; the provider `fake` runs only in `testing` |

#### Running the AI module

Two processes (examples for systemd and supervisor in `modules/ai-suggest/deploy/`; processes started by hand do not
survive a server restart):

- `bin/ai-suggest serve [--host 127.0.0.1] [--port 9301]` — receives webhooks at `POST /webhook` (the address must match
  `webhook_url` in `manifest.json`). It verifies the signature (otherwise `401`), accepts only `inbox.item_text_ready`
  (others `204`; a signed but unusable body also `204` — otherwise Contexico would repeat the delivery), writes a job to
  the queue and answers `202`; a repeated delivery of the same event (`id`) does not create a second job. Neither the
  model nor Contexico is called during the request. The exception is the administrator's request `POST /linking-words`
  (word proposals for a type, since 0.19.0): it calls the model directly in `serve` (at most 25 s), and during that time
  `serve` does not receive webhooks (Contexico delivers them again, see [Linking documents](#linking-documents)). In the
  same way, the model is called by the users' requests `POST /filter-assistant` ([Filter assistant](#filter-assistant),
  at most 15 s) and `POST /document-assistant` ([AI in the document detail](#ai-in-the-document-detail), at most until
  the deadline from Contexico minus 5 s; body up to 256 KB, other routes 64 KB). In production, run it behind a web
  server (a reverse proxy to `serve`, or PHP-FPM with the web root **only** `modules/ai-suggest/public` — never the
  whole directory of the module, which contains `.env` with the token and the secret).
- `bin/ai-suggest worker` — processes the queue: item, catalogue, text → prompt → model → validation → suggestion. A
  temporary error (network, 429, 5xx, timeout) is retried after 30 s, 1, 2 and 4 min (at most 5 attempts), a permanent
  error marks the job `failed`. If only the sending of the suggestion fails temporarily, the worker tries it again
  straight away, after 1 and 3 s, as long as it has the verified result in memory — so a short outage of Contexico does
  not cost a second model call; only then does the job go back to the queue (and the next attempt calls the model
  again); an outdated item (`404`/`409`) → `skipped`, and so does an item whose text Contexico does not hand over
  because of an exclusion (`403`, since 0.34.0). An error in one job does not stop the worker; jobs in progress during a
  crash or restart return to the queue. `SIGTERM` completes the current job.
- `bin/ai-suggest install-user-services` — see [Automatic start of the AI module](#automatic-start-of-the-ai-module).
- `bin/ai-suggest status` — the numbers of jobs by status (`queued`, `processing`, `waiting limit`, `done`, `skipped`,
  `failed`), the use of the limits, the last 5 failed jobs, for the last 5 suggestions the **codes of the values left
  out** (e.g. `[dropped] job 12, item 410: amount_net=invalid_value, due_date=evidence_not_in_text`), the active
  provider and whether data leave the network. `retry-failed` returns failed jobs to the queue, `purge` deletes finished
  jobs older than the retention period (the worker does this itself once an hour).

##### Automatic start of the AI module

`serve` and `worker` started by hand do not survive a restart of the computer. The command

    bin/ai-suggest install-user-services

writes the units `ai-suggest-serve.service` and `ai-suggest-worker.service` (systemd services of your user) to
`~/.config/systemd/user/`, with paths according to the actual location of the module and with the PHP with which you ran
the command. Options: `--dir DIRECTORY` (another directory), `--print` (only prints, writes nothing), `--host`/`--port`
(the address of `serve`, default 127.0.0.1:9301), `--force` (overwrites a unit you have edited in the meantime —
otherwise the command leaves it alone). No settings or secrets go into the units (the module reads its own `.env`), and
**the command does not start or enable anything**. You enable them yourself:

    systemctl --user daemon-reload
    systemctl --user enable --now ai-suggest-serve.service ai-suggest-worker.service
    systemctl --user status ai-suggest-serve.service ai-suggest-worker.service

Before that, end any `serve` and `worker` started by hand — otherwise they would run twice. User services start after
the user signs in; to have them start after a restart even without signing in, allow it once with
`loginctl enable-linger $USER`. Logs: `journalctl --user -u ai-suggest-worker.service -f`. The examples for system
services (`/etc/systemd/system`) and supervisor remain in `modules/ai-suggest/deploy/`.

**Precedence of rules and exclusions:** the module reads `rule_suggestion` from the detail of the item. If the rules
suggest the type, the department and all fields of the type, the model is not called (`rules_complete`). If the rules
suggest a department from `AI_EXCLUDE_DEPARTMENTS` or a type from `AI_EXCLUDE_TYPES`, the model is not called
(`excluded_department`, `excluded_type`). Since 0.34.0 the model is not called either for an item that the rules leave
unclassified while an exclusion is filled in, or leave without a department while departments are excluded
(`unclassified`); the module decides this before it waits for a limit and loads the text. If the model itself suggests
an excluded type or department for an item that the exclusion did not stop, the suggestion is not sent to Contexico; but
the model has already received the text.

**The exclusion is a filter before sending** (since 0.34.0): Contexico enforces the same rule with the values from
Administration. It does not give the module the text of an item that the exclusion stops, and the module skips the job
(`excluded_by_core`, `unclassified_by_core`). So the text does not leave for the model, not even with a cloud provider
and not even when the module has not loaded the new settings yet. The price is fewer suggestions: unclassified items
stay without an AI suggestion and a person files them. If you want a suggestion for them, set up a classification rule
that files them under an allowed department (the rule must have a type), or, with a local model, do not set the
exclusion. A department with a comma in its name cannot be excluded, because the list is split by commas; rename it.
Contexico does not see values that are only in the module's `.env`; only the module applies them. With [AI in the
document detail](#ai-in-the-document-detail) (since 0.25.0), a document of an excluded department or type is never sent
to the model. With a cloud provider, the module reminds you of both at every start (`check`, `worker`, `status`).

**Limits** are counted in sliding windows (the last hour, the last 24 hours). When a limit is used up, a job waits in
the status “waiting for a limit” (`waiting_limit`) until the window frees up; it is not cancelled and does not count as
an attempt.

**Data of the module:** `ai-suggest.sqlite` contains only job metadata (ids of the event and the item, status, attempts,
provider, model, tokens, duration, result, codes of the values left out) and records of model calls for the limits —
never the text of a document, a prompt or an answer.

**Why a value is missing:** when the validator rejects a value from the model, only the key of the field and the reason
code are stored (`invalid_value` = the value does not fit the field type, `evidence_not_in_text` = the quoted passage is
not in the text, `no_evidence`, `evidence_too_long`, `not_a_field_of_type`, `duplicate_key`, `unknown_department`,
`invalid_field`). An item that is not a field of the type is stored only as its position `#n`, not under the name from
the model. The codes go to Contexico with the suggestion and are shown next to it in the Inbox (“Left out: Amount
excluding VAT – the value does not fit the field type”) — so you find the cause without another model call.
`ai-suggest.log` (one JSON per line) contains the same, since 0.33.0 also `truncated` and `text_chars` for jobs that
called the model (whether the model got only part of the text and how many characters the whole text had). The text is
only in the memory of the worker.

##### Text length and the model window by provider

How much text of an Inbox item the model gets for field suggestions is set by the field **Maximum characters of text for
the model** in Administration → Modules → AI module → Settings (`AI_MAX_INPUT_CHARS` in the module's `.env` takes
precedence). The value entered applies within the range 2,000–100,000 characters; Administration does not save a new
value outside the range and says “Enter a whole number from 2,000 to 100,000.” next to the field. Since 0.33.0 an empty
field means the default by connector (table below). **Check settings** shows (when the connector is in order) which
number applies and where it comes from, in the line “Text for the model in the Inbox: at most 100,000 characters
(default for Anthropic).”, or “(from Administration)” or “(from the module .env)”. Of a longer text the model gets the
beginning (at most three quarters) and the end joined by the mark `[…]`; the cut falls at the end of a line, otherwise
between words (the search goes at most 200 characters from the cut), so the model does not get a truncated word or
number. [AI in the document detail](#ai-in-the-document-detail) with an empty field always has 12,000.

| Connector | Empty field | Recommendation |
|---|---|---|
| Anthropic (cloud) | 100,000 characters (the whole text even of long contracts) | Leave empty. For less text to the cloud or lower costs: a smaller number; with the error `http_429` e.g. 40,000 ([Costs and limits](#costs-and-limits)) |
| Ollama | 12,000 characters | The module sends the window itself (below). A larger value only with a machine that can carry a larger window, and at most up to the trained window of the model; on a machine with a processor only, rather a smaller one ([Minimal configuration for Ollama](#minimal-configuration-for-ollama)) |
| OpenAI-compatible server (llama.cpp, vLLM, LM Studio, Ollama over `/v1`) | 12,000 characters | Set the window on the server (below) and keep the field under what fits into the window. OpenAI cloud models usually have large windows (estimate, check for your model); you can raise the value yourself |

**The Ollama window (`num_ctx`).** Without a window in the request, Ollama uses its default (according to the [Ollama
documentation](https://docs.ollama.com/faq) 4,096 tokens, even on a machine without a graphics card) and shortens a
longer prompt **without an error**: on the development machine on 7 December 2026, of a prompt of 7,171 tokens (12,000
characters of a Czech contract) the first 4 tokens and the end were left, 2,050 tokens in total, and only the Ollama log
knew about the cut (`truncating input prompt`). That is why the module sends `num_ctx`, since 0.25.0 for AI in the
document detail and since 0.33.0 also for field suggestions in the Inbox: bytes of the prompt / 2 + 2,048 tokens for the
answer, rounded up to a power of two, within 4,096–131,072 tokens. Powers of two because every change of the window
means loading the model again (7.6 s on the development machine). The filter assistant and word proposals for a type do
not send a window (a short prompt without a document). The window for a long document by the field (verified by running
on 7 December 2026 with the catalogue of the `eval` set, in Czech and in English; a larger catalogue makes the window
larger, a shorter text smaller):

| Maximum characters of text for the model | Window `num_ctx` |
|---|---|
| 2,000 | 8,192 |
| 12,000 (default for Ollama) | 16,384 |
| 40,000 | 32,768 |
| 100,000 | 65,536 |

A window larger than the trained window of the model makes no sense: according to the model metadata, `qwen3:1.7b` has
40,960 tokens, so with it put at most 40,000 characters in the field. What Ollama does with a window larger than the
model knows has not been verified (hypothesis: the cut comes back).

**OpenAI-compatible server.** The interface `/v1/chat/completions` does not carry the size of the window, so the module
does not send it and the server determines it:

- llama.cpp server: `-c` / `--ctx-size` (0 = the window by the model),
- vLLM: `--max-model-len`,
- LM Studio: Context Length of the loaded model,
- Ollama over `/v1`: according to the [Ollama documentation](https://docs.ollama.com/api/openai-compatibility), the
  window cannot be set there — either `OLLAMA_CONTEXT_LENGTH` for the whole server, or a Modelfile with
  `PARAMETER num_ctx` and `ollama create`. The Ollama connector, which sends the window itself, is simpler.

What the server does with a prompt longer than the window depends on the server (the llama.cpp server has the option
`n_keep`, how many tokens from the beginning of the prompt to keep when the window is exceeded); the module does not
learn about the cut. The window must hold the instructions with the catalogue of your types (about 1,500 tokens on the
development machine, estimate), the text and the answer (2,048 tokens). Czech comes to about 2 characters per token
(measured: Anthropic 1.93, `qwen3` 2.0–2.2), English to about 5 (`qwen3`); other tokenisers differ. A prompt with 12,000
characters of a Czech contract had 7,171 tokens, so the default value of the field needs a window of over 9,200 tokens,
e.g. 16,384. Estimate for Czech: the field at most (window in tokens − 4,000) × 2 characters, i.e. window 16,384 → about
24,000 characters, 32,768 → about 57,000 characters.

##### Minimal configuration for Ollama

The typical deployment of Contexico is a virtual machine (VPS) without a graphics card. There Ollama runs on the
processor only and keeps the model and the window in the system memory (`ollama ps` shows “100% CPU” in the Processor
column). That tends to be too little for field suggestions: the model must process the whole prompt before answering,
and on a weak processor this takes tens of minutes (measurements below).

**Measured on the development machine on 7 December 2026** (Intel Celeron J3455, 4 threads, no AVX, 7.6 GiB RAM, no
graphics card; Ollama 0.40.8, model `qwen3:1.7b`, 1.4 GB):

- Prompt processing 3.6 tokens per second: just reading a prompt with 12,000 characters of a Czech contract (7,171
  tokens) would take about 33 minutes. The default `AI_TIMEOUT` of 120 s is not enough even for a prompt with 2,000
  characters (about 2,200 tokens, around 10 minutes, estimate). Even a processor four times faster would need about 8
  minutes for 12,000 characters (estimate).
- Memory: 1,798 MiB with a window of 4,096 and 2,314 MiB with a window of 8,192, so about 110 KiB for every additional
  token of the window. A window of 16,384 (the default 12,000 characters) is estimated at about 3 GiB, 32,768 at about
  4.8 GiB, 65,536 at about 8.2 GiB (linear estimate from the measurement; a larger model needs more).
- Changing the window means loading the model again, 7.6 s.
- The `qwen3` tokeniser: Czech 2.25–2.6 bytes per token, English 4.7–5.1.

**What changed in 0.33.0:** previously, for field suggestions, Ollama got only its default window and silently shortened
a longer prompt (of 12,000 characters the model saw only the beginning and the end, about 2,050 tokens in total). Now
the module sets the window (a power of two, see [Text length and the model window by
provider](#text-length-and-the-model-window-by-provider)) and the model sees the text up to the value of the field, but
Ollama needs more memory (with the default 12,000 characters a window of 16,384 instead of 4,096) and more time.

**Recommended ways:**

1. **Cloud (Anthropic):** nothing is installed on the server and a suggestion takes seconds even for a long contract
   (7.9 s for 98,871 characters, [Costs and limits](#costs-and-limits)); but the text leaves for the provider ([Where
   the data goes](#where-the-data-goes)).
2. **Ollama on another machine with a graphics card in your network:** in the card of the Ollama connector, enter its
   address in **Server address** (e.g. `http://192.168.1.20:11434`). The module accepts an address in the local network;
   it refuses an address outside this computer and the local network until you tick **Allow a provider outside this
   server** ([Configuration of the AI module](#configuration-of-the-ai-module)). By default, Ollama listens only on
   `127.0.0.1:11434`: on the machine with the card, set `OLLAMA_HOST` to its address in the network (for a systemd
   service `systemctl edit ollama.service`, the line `Environment=` in the section `[Service]`, then
   `systemctl daemon-reload` and a restart of the service) and allow the port in the firewall only from the server of
   the AI module. With an `http://` address, the text travels over your network unencrypted.
3. **Processor only** (when nothing else is possible): reduce the field **Maximum characters of text for the model**
   (e.g. 2,000–4,000) and raise `AI_TIMEOUT` in the module's `.env` according to the measured time (default 120 s; on
   the development machine even 2,000 characters would need over 600 s, estimate; restart the worker after changing
   `.env`). A higher `AI_TIMEOUT` helps only the Inbox, which the worker processes in the background. Check settings,
   the filter assistant and word proposals for a type have their own shorter cap, and [AI in the document
   detail](#ai-in-the-document-detail) waits at most 60 s (the model at most 55 s), so on a processor alone it is
   practically unusable with a long document. Too short an `AI_TIMEOUT` only loads the machine: the module repeats a
   timed-out call (at most 5 attempts, each time with the whole prompt) and then marks the job `failed`. The time of a
   successful call is shown by `duration_ms` in the line of the job in `ai-suggest.log`. Ollama on the same machine as
   Contexico takes the processor away from it during processing (estimate).

**Minimum values** (from the documentation and pages of the Ollama project, verified on 7 December 2026; what is not
there is an estimate):

| What | Value | Source |
|---|---|---|
| Graphics card | NVIDIA with compute capability 5.0 or higher and driver 550 or newer (compute capability 5.0–6.2: driver 570 or newer); AMD through ROCm v7 on Linux (the supported cards are in the tables on the page); Vulkan, if installed | [docs.ollama.com/gpu](https://docs.ollama.com/gpu) |
| Graphics memory | the model and the window: `qwen3:1.7b` with the default 12,000 characters about 3 GiB, with 40,000 characters about 4.8 GiB; a larger model needs more | estimate from the measurement on the development machine |
| Memory (RAM) without a graphics card | the same in the system memory in addition to Contexico and the database; an older Ollama README stated at least 8 GB RAM for 7B models | estimate; [Ollama README v0.6.8](https://pkg.go.dev/github.com/ollama/ollama@v0.6.8) |
| Processor | with AVX2: Ollama chooses its library by the instructions of the processor, it is fastest with AVX2 and slowest without AVX; the documentation gives no fixed minimum. According to a maintainer of the project (a comment from 2024), AVX is about four times faster than no AVX; in a virtual machine, therefore, make the AVX/AVX2 instructions available to the virtual machine in the hypervisor | [docs.ollama.com/troubleshooting](https://docs.ollama.com/troubleshooting), [ollama issue 2187](https://github.com/ollama/ollama/issues/2187) |
| Model for Czech | estimate: at least a small multilingual model with structured output. `qwen3:1.7b` (download 1.4 GB, window 40K, over 100 languages according to its description) is suitable for a trial, for quality rather `qwen3:4b` (2.5 GB) or `qwen3:8b` (5.2 GB); measure the quality on your own documents with `bin/ai-suggest eval` ([What to try](#what-to-try)) | [ollama.com/library/qwen3/tags](https://ollama.com/library/qwen3/tags); estimate |
| Disk | installation of Ollama at least 4 GB (the figure for Windows, the documentation gives none for Linux) plus the models | [docs.ollama.com/windows](https://docs.ollama.com/windows) |

**Ollama settings that help** (according to the [Ollama FAQ](https://docs.ollama.com/faq), verified on 7 December 2026;
for a systemd service through `systemctl edit ollama.service`, for Ollama run from [Services at
startup](#services-at-startup) in the `env` of its description):

- `OLLAMA_NUM_PARALLEL` (default 1): parallel requests multiply the window and its memory; leave 1 for the AI module.
- `OLLAMA_KEEP_ALIVE` (default 5 minutes): after 5 minutes without a request, Ollama releases the model and the next
  suggestion loads it again; `-1` keeps it in memory all the time, `0` releases it right after the answer.
- Flash Attention reduces memory as the window grows (Ollama switches it on itself where it can;
  `OLLAMA_FLASH_ATTENTION=1` forces it); with it, `OLLAMA_KV_CACHE_TYPE=q8_0` reduces the memory of the window to about
  half (`q4_0` to about a quarter).
- `OLLAMA_CONTEXT_LENGTH` changes the default window of the whole server; the Ollama connector does not need it (it
  sends the window in every request), it is useful for access over `/v1`.

#### Verified provider interfaces

Verification status 2026-10-17:

| Provider | Interface | Structured output |
|---|---|---|
| `ollama` | `POST /api/chat` (default address `http://127.0.0.1:11434`) | JSON schema in the field `format` |
| `openai-compatible` | `POST /v1/chat/completions` (llama.cpp server, LM Studio, vLLM) | `response_format` `json_schema`; support for schemas differs by the version of the server, and a strict parser also checks the answer |
| `anthropic` | Messages API through the official PHP SDK `anthropic-ai/sdk` | `output_config.format` `json_schema`; optionally `fallbacks: "default"` (when the model refuses for safety reasons, the default fallback model of the same provider answers; switch it off with `AI_ANTHROPIC_FALLBACKS=off`) |

**Outgoing network:** all requests of the module (including the official Anthropic SDK) go through a single transport
that lets through only `AI_BASE_URL` and `CONTEXICO_URL` and does not follow redirects. The SDK is given this transport
explicitly; its own lookup of an HTTP client (PSR-18 discovery) is redirected to a transport with no allowed address.
Tests verify this with a stand-in server that records every call (`ProvidersTest`).

#### What to try

Recommendations, **not measured** yet — `bin/ai-suggest eval` will show the results on your documents (a set of 105
artificially created documents in `modules/ai-suggest/eval/fixtures`, your own set with `--fixtures <directory>`).
`eval` uses the same text length as the worker; compare lengths with an environment variable, e.g.
`AI_MAX_INPUT_CHARS=12000 bin/ai-suggest eval`. The cases `104-smlouva-dlouha-hodnoty-uprostred` and
`105-contract-long-values-in-middle` are contracts of about 30,000 characters with the price and the validity in the
middle, which the model does not see at 12,000 characters (the default for Ollama and an OpenAI-compatible server). For
a case with a successful call, `eval` prints the missing and wrong fields (only the keys, without values and text). For
the cloud, Anthropic recommends `claude-opus-5-5` as the default model as of 2026-10-17; for local operation choose a
model that handles Czech and structured output, and compare it with the command `eval`.

## Reports

Since 0.20.0 an administrator has three overviews in **Administration → Reports**: **Unapproved overdue invoices**,
**Documents created** and **Approvals by person**. Each has tiles with totals, a table of 100 rows per page, a line
“Updated at …” with the button **Refresh**, and **Download CSV** for Excel. The reports are computed by an optional
reports module (`modules/reports`); Contexico only shows the results and adds the names to them. Without an active
module nothing is computed and the Reports item is not in the menu. Ordinary users do not see the reports — the page and
the interface return 403 to them.

### What the reports show

**Unapproved overdue invoices.** Invoices of the chosen type whose due date has passed (they are overdue from the
following day) and that **are not approved**. Contexico does not record payments and usually only approved invoices are
paid, therefore “overdue” means “unapproved and overdue”, not “unpaid”.

- Tiles: **Overdue, not approved** (drafts and in approval), **Not submitted for approval**, **In approval**, **Rejected
  (not in the main total)** with its own total, **Due soon (N-day window)** (drafts and in approval with a due date from
  today to N days ahead), **Without a due date** (only the number, without totals) and the ages **1–30, 31–60, 61–90 and
  over 90 days** overdue.
- Totals are per currency, without conversion by an exchange rate. Fields of the type number and currencies that
  Contexico does not know are summed as “no currency”; invoices without an amount are shown in the line “without amount:
  N”. A credit note with a negative sign lowers the total.
- A table with the filter All / Not submitted for approval / In approval / Rejected: the document (a link), the
  department, the status (for approval the level, who it is waiting for and since when; for rejected ones who rejected
  it and when), the due date, days overdue and the amount; the invoices that have been overdue the longest are at the
  top.
- The header of the report shows the settings in words, e.g. “Invoice · due date: Due date · amount: Total due”.

**Documents created.** How many documents were created in Contexico (by the date of creation, not of issue) by period
and type, optionally for one department. The default is the last 12 months by month; grouping by day (at most 92
periods), by week from Monday (106) or by month (36). The type and the department are today's values of the document.

**Approvals by person.** Decisions of approvers in a period (by default the last 90 days, at most 366): approved,
rejected, total, the average and the longest time from the activation of the step to the decision (calendar time,
without steps that have no activation time). Two levels of one document are two decisions; the department is the
department of the approval round. **The report contains personal data** (the performance of individual people) — where
you do not want it, switch off **Approvals by person report** in the module settings; it is then not offered, shown or
exported.

### Switching on the reports

1. On the server, `MODULES_ENABLED=true`, `MODULES_PATH` and — the module listens on 127.0.0.1 —
   `MODULES_ALLOW_PRIVATE_NETWORK=true` ([Modules on the server](#modules-on-the-server)).
2. The module needs PHP 8.3 with the extensions `curl` and `pdo_sqlite` (like the [AI
   module](#technical-details-of-the-ai-module)); run `composer install --no-dev` once in `modules/reports`.
3. Copy `modules/reports/manifest.json` to the directory `reports` in `MODULES_PATH`. Contexico finds the module within
   5 minutes or after “Refresh list” in Administration → Modules.
4. **Activate:** the module requests the permissions `catalog:read` and `stats:read` — summary counts and durations for
   the whole system; IDs of documents and users, dates and amounts from the fields that the module requests; without
   names, texts and attachments. Paste the block that is shown once (the address of Contexico, the token, the webhook
   secret) into `modules/reports/.env` (template `.env.example`).
5. In **Settings → Services at startup** switch on both services of the module ([Services of the reports
   module](#services-of-the-reports-module)).
6. In Administration → Modules → **Settings** of the module click **Load** at Invoice type (the first load may take
   several seconds, the worker service is only then fetching the types), choose the type, the due date field and the
   amount field, fill in the time zone and click **Save settings** and **Check settings**. The check shows the time
   zone, the fields used, the last connection to Contexico and whether the worker service is running.
7. **Reports** appears in the menu.

The serve service listens on `127.0.0.1:9302` (`bin/reports serve --port P`) and Contexico asks at the address from
`webhook_url` in the manifest (by default `http://127.0.0.1:9302/hook`). Another port = change both: `webhook_url` in
the copy of the manifest in `MODULES_PATH` (a changed address puts the module into the status *Needs approval*) and add
`"--port", "P"` to the command of the serve service.

**Switching off:** the switch Reports in the module settings, or deactivating the module in Administration → Modules.
Contexico keeps working without a change.

### Services of the reports module

The module has two services: `bin/reports serve` answers the Reports page from the stored results (it never asks
Contexico while answering) and `bin/reports worker` computes the reports — always only one job at a time and with a
lowered priority. The descriptions for [Services at startup](#services-at-startup) (files in `SERVICES_PATH`, by default
`storage/services`; `cwd` is the absolute path to `modules/reports` on your server):

`reports_serve.json`

```json
{
  "name": {"cs": "Modul reportů — odpovědi stránce Reporty", "en": "Reports module — answering the Reports page"},
  "command": ["{php}", "bin/reports", "serve"],
  "cwd": "/srv/contexico/modules/reports",
  "detect": "/modules\\/reports\\/public\\/index\\.php|bin\\/reports\\x00serve/"
}
```

`reports_worker.json`

```json
{
  "name": {"cs": "Modul reportů — výpočet", "en": "Reports module — computing"},
  "command": ["{php}", "bin/reports", "worker"],
  "cwd": "/srv/contexico/modules/reports"
}
```

`serve` replaces itself with the built-in server of PHP (`php -S 127.0.0.1:9302 …/public/index.php`), so it needs
`detect`. The worker picks up a new token after **Renew token** only when it is restarted (switch the service off and
on); serve reads `.env` on every request.

### Settings of the reports module

| Field | Meaning |
|---|---|
| Reports | the main switch of the module; when off, the module is not offered on the Reports page and computes nothing |
| Invoice type | the document type for the report of overdue invoices (one type) |
| Due date field | a field of the type date in the current version of the type |
| Amount field | optional; a field of the type amount is summed per currency, a field of the type number as “no currency”; without a field only counts |
| Time zone | an IANA name, e.g. `Europe/Prague`; empty = the time zone of the server (if the module cannot determine it, it uses UTC and Check settings warns about it); a wrong name = the reports are not computed |
| Days ahead | the tile Due soon (N-day window), 1–60, 7 by default |
| Approvals by person report | the switch of the report with personal data, on by default |

The values of a field are taken only from versions of the type in which the field has the given data type: an invoice in
a version where the due date field is not a date belongs to “Without a due date”.

**Recommendation:** if the amount field (e.g. “Total due”) is of the type number, the totals are “no currency”. Change
it in Administration → Document types to the type **amount** — a new version of the type is created. New documents are
then summed per currency; documents in older versions remain “no currency” (Contexico does not correct the values of
fields). The change is made by the administrator; neither Contexico nor the module changes the type by itself.

### Freshness and Refresh

- A result is valid for **15 minutes**. For an older result, other parameters or the next day the module computes the
  report again: the page shows “Computing…” (with a previous result “Computing… The result shown is the previous one.”),
  asks by itself every 3 s and after a minute shows “The computation is still running.” and **Try again**.
- **Refresh** forces a recomputation. Nothing is computed without an open page (there is no nightly run).
- “Updated at … (as of …)” = the time of the computation in the time zone of the browser and the day the report applies
  to (in the time zone of the module).
- The module asks Contexico at most once per second. Measurement of 0.20.0 on 20,000 documents (8,000 invoices, 5,000
  approval steps): every query within 0.6 s, a full recomputation of all three reports about 10 s, memory of the
  services of the module up to 45 MB, a CSV with 4,150 rows about 2 s.

### CSV export

- **Download CSV** downloads the whole table of the displayed result, at most 10,000 rows (for a longer report the page
  warns in advance). If the report is being recomputed or has been recomputed in the meantime, the CSV is not
  downloaded: the page loads the new result by itself and asks you to “download the CSV again”.
- Format: UTF-8 with BOM (Excel recognises Czech characters); dates YYYY-MM-DD; the amount in two columns (value,
  currency); the times in Approvals by person in hours. A text starting with `=`, `+`, `-` or `@` gets an apostrophe
  (protection against formulas).
- Since 0.21.0 the separators follow the **default language of the instance** (Administration → Settings → Default
  language, without a saved choice `APP_LOCALE`), not the language of the person who downloads the CSV: Czech a
  semicolon and a decimal comma, English a comma and a decimal point. Column headings, statuses and other cell texts are
  in the language of the person who downloaded the CSV ([Language](#language)).
- At most 6 exports per minute per administrator, one export at most 30 s. Every export is recorded in the audit
  (`report.exported`: module, report, parameters, number of rows — without values; only administrators see it).

### Privacy of the reports

- The module gets only the IDs of documents and users, dates, amounts and statuses; never names of documents, names of
  people, emails, texts or attachments. Contexico adds the names only on the administrator's page (a document that no
  longer exists is shown as “document not available”).
- The storage of the module (SQLite in `modules/reports/storage`, elsewhere with `REPORTS_DATA_DIR`) holds the results,
  the queue of jobs and a copy of the catalogue of types (names of types and fields); it deletes results older than 7
  days by itself. The results and the copy of the catalogue are deleted by `bin/reports purge`, and by the module itself
  when the token is invalid.

### Commands of the reports module

- `bin/reports run overdue_invoices|documents_created|approvals_by_person [--from YYYY-MM-DD --to YYYY-MM-DD --bucket month|week|day --department ID --group G]`
  computes a report right away with the saved settings and prints JSON (for comparison with the page; it does not run
  while the worker is computing).
- `bin/reports purge` deletes the stored results, the copy of the catalogue and all jobs that are not running at the
  moment (including waiting ones).

### Limitations of the reports

- One invoice type, totals without conversion by exchange rates, payments are not recorded.
- Fixed limits (not changed in `.env`): an answer of the module 10 s, a summary query 5 s and 1,000 rows, 60 queries of
  the module per minute, CSV 10,000 rows, 30 s and 6 exports per minute.
- Charts, further reports, reports for ordinary users, XLSX, PDF and scheduled reports do not exist yet.

## Troubleshooting

| Symptom | Cause and solution |
|---|---|
| Attachments stay “Queued”, a scan does not start, webhooks are not delivered | the queue or the scheduler is not running — [Queue and scheduler](#queue-and-scheduler), System status (heartbeat) |
| Attachments stay “Queued” although the queue heartbeat is green | no attachment worker is running (since 0.28 attachments have their own queue): after an update an old services supervisor is running (System status “The services supervisor runs an older version…”), a systemd unit or supervisor program lacks `--queue=extraction`, or `queue:work` was started by hand without `--queue` (it reads only light jobs). After 10 minutes System status warns “The attachment queue is stuck”; the Queues section shows the waiting attachments — [Updating to 0.28](#updating-to-028), [Queue and scheduler](#queue-and-scheduler) |
| The text of attachments hangs at “Queued” or “Processing” for more than an hour; Indexing shows Stuck and unprocessed | the job disappeared from the queue (a manual `queue:clear`, a deleted row of the `jobs` table), or the text was never queued — Indexing → Requeue stuck and unprocessed attachments, in the terminal `php artisan contexico:index-files --stuck`. When nothing is being processed, no attachment worker is running (the row above) — [Stuck texts and missing files in Indexing](#stuck-texts-and-missing-files-in-indexing) |
| Downloading or previewing an attachment reports “The attachment file is missing from the storage. Please contact your administrator.” | the file of the attachment is not in the storage, or the application process does not see it. First check that the storage disk is connected and `DOCUMENTS_STORAGE_ROOT` is correct, then the owner and the r+x permissions of the storage directories (e.g. after restoring a backup as root), and only then restore the file from a backup — [What to do when the check finds something](#what-to-do-when-the-check-finds-something) |
| The archive check reports “File missing” or “Attachment storage unavailable” | the same order: the disk and the path, the owner and permissions, and only then restoring from a backup and a full check. Texts with the error “the file is missing from the storage” are then queued by `php artisan contexico:index-files --missing` — [What to do when the check finds something](#what-to-do-when-the-check-finds-something) |
| The archive check reports “Orphan files” | the attachment storage contains files older than an hour that nothing refers to (a restore with files newer than the database, a manual copy, tests run against the instance) — first `php artisan contexico:archive-check --limit=0 --list-orphans`, a backup, then quarantine — [Quarantine of orphan files](#quarantine-of-orphan-files) |
| `contexico:doctor` ends with code 1 and the Archive row is “error” | the last archive check found a file error; System status → Archive check shows the findings with a link to the document — [What to do when the check finds something](#what-to-do-when-the-check-finds-something) |
| Indexing: “Retry failed” is inactive although there are failed attachments | all of them have the error “the file is missing from the storage” and a retry does not help; after restoring the files from a backup `php artisan contexico:index-files --missing` |
| The nightly archive check did not run | the scheduler or the attachment worker is not running, the check is switched off in Settings, or the server was not running at the chosen time and for 3 hours after it — [Nightly archive check](#nightly-archive-check) |
| A document is not found by a date that it has in its name, metadata or attachment text | the dates of the document for search are out of date: the server or the process crashed exactly between saving the document and recomputing its dates, or before 0.28 a concurrent save rarely lost them — `php artisan contexico:index-files --dates` (idempotent, without downtime); the dates of one document are also recomputed by every change of its name, metadata, summary or attachment — [Search](#search) |
| The text of attachments is not found, OCR does not work | `poppler-utils` / `tesseract` or the language data are missing — Administration → Indexing, [Text extraction and OCR](#text-extraction-and-ocr) |
| A DOCX, XLSX or PPTX cannot be uploaded: “The file is password protected or in an old Office format (.doc, .xls, .ppt)…” | the file is protected with a password, or it is an old Office file renamed to the new extension — save it without a password as .docx, .xlsx or .pptx, or as PDF. In the import the item has the code `protected_or_legacy` and the file is in `_odmitnuto` — [Text of Office documents](#text-of-office-documents) |
| An Office file cannot be uploaded: “The file content does not match its extension.” or “This file type is not allowed.” | “does not match”: a file that is recognised only by looking into the package (Word for Mac, an ODS with a different order of items), and the PHP of the web server lacks `zip` or `xmlreader` (System status, `php8.3-zip`, restart of PHP-FPM); or it is a template, a `.ppsx` presentation or a renamed ZIP. “is not allowed”: the extension `.doc`, `.xls`, `.ppt`, or the type is missing in `DOCUMENTS_ALLOWED_TYPES` in `.env` (a line from an older version without `pptx,odt,ods,odp` — complete it or delete it, [Updating to 0.27](#updating-to-027)) |
| The text of Office documents is not read: “Error: a server tool is missing”, or a warning about PHP for Office text in Indexing | the PHP of the queue lacks `zip` or `xmlreader`, or `PHP_CLI_BIN` points to another or non-existent PHP — install `php8.3-zip`, correct `PHP_CLI_BIN`, run `php artisan queue:restart`, then “Retry failed” in Indexing and, for Inbox items in the state New, `php artisan contexico:index-files --skipped` — [Text of Office documents](#text-of-office-documents) |
| Older DOCX and XLSX attachments have “Unsupported type” and are not found | they were uploaded before 0.27 and their text is not filled in by itself — `php artisan contexico:index-files --skipped` (first `--limit=3`, after a backup), one by one with the button Process again in the detail — [Updating to 0.27](#updating-to-027) |
| An ODT, ODS or ODP has “Error: the file is password protected” | the LibreOffice file has a password (`password_protected`) and its text cannot be read; the error is not retried — save the file without a password and upload it again |
| An Office document has “Error: the file is too large or complex to read” | the file exceeded the limits of the reader (10,000 items, 100 MB unpacked, 1,000,000 cells, 120 s, memory; `too_large`, not retried) — split it or upload it as PDF; the limits are not changed in `.env` — [Text of Office documents](#text-of-office-documents) |
| Search does not find new documents or their attachments, but finds older ones | an outdated full-text index of MariaDB. It can happen after a crash of the database server: new records then get the internal full-text numbers of records deleted just before the crash, and the index leaves them out. Since 0.33 System status warns “The full-text index does not find some records” and names the tables ([System status and indexing](#system-status-and-indexing)). After a backup ([Backups and restore](#backups-and-restore)) rebuild the index from the data: in the database of Contexico run `OPTIMIZE TABLE` with the tables from the warning, e.g. `OPTIMIZE TABLE documents, document_file_texts, counterparties;` (the data do not change, the tables are locked for a while). Then reload System status or run `php artisan contexico:doctor` |
| Files from the inbox directory are not taken over | `INBOX_ENABLED`, the path and permissions — Administration → Import, [Inbox directory (import)](#inbox-directory-import) |
| Attachments from a mailbox are not taken over | the mailbox is switched off or has an error (the row of the mailbox in Administration → Import), the scheduler is not running (the page says so after Fetch now), the message arrived at the server earlier than the day the mailbox was added − 7 days, or it has no usable attachment (only text, a logo in the signature, an invitation, a signature, a business card). A busy mailbox catches up by 50 messages per run — [Import from email](#import-from-email) |
| Mailbox: “The server refused the user name or the password.” | Gmail wants an app password (with two-step verification), Seznam with two-step verification a password for a program; the user name is usually the whole address. Some servers do not accept a password with diacritics (the hint below the error). A Microsoft 365 mailbox does not connect with a password: choose the sign-in method Microsoft 365 — [Gmail](#gmail), [Seznam](#seznam), [Microsoft 365 and Exchange Online](#microsoft-365-and-exchange-online) |
| Mailbox: “The secure connection failed…” (`tls_failed`) | the certificate of the server is not valid for the entered name (for an IP address, for that address), is self-signed, or the server does not support TLS 1.2 or higher; the verification cannot be switched off. Connect a Dovecot on the same machine as `127.0.0.1` without encryption with the local network option ticked — [Your own mail server](#your-own-mail-server) |
| Mailbox: “The watched folder does not exist on the server.” | someone renamed or deleted the folder; Edit, Test connection and choose a folder from the list |
| Mailbox: “The stored password cannot be read (the APP_KEY changed)…” | `APP_KEY` changed (a restore without the original `.env`); at the mailbox, Edit and enter the password again. The other mailboxes keep fetching — [Restoring from a backup](#restoring-from-a-backup) |
| Mailbox: “A message could not be moved.” | the server refused to create the folder for moving or to move into it (a missing permission, the server allows folders only under `INBOX`); choose another folder from the list or the action Mark as read. Saving the changed mailbox or Fetch now also gives abandoned actions one more chance — [What happens to a message after processing](#what-happens-to-a-message-after-processing) |
| Mailbox: “The server cannot move messages; they are only marked as read.” | the server does not have the MOVE command; Contexico only marks the message as read and marks nothing for deletion. The messages stay in the watched folder |
| Mailbox: “The server address is in the local network or on this computer…” | at the mailbox, tick “The server is in the local network or on this computer”; the addresses 169.254.x, `fe80::`, 0.x and multicast addresses never work — [Your own mail server](#your-own-mail-server) |
| Mailbox: “The server cannot be reached…” or “The server did not answer in time.” | the server name, the port, a server outage, or the firewall of the Contexico server blocks outgoing connections to port 993 or 143; the next run tries again in 5 minutes |
| Microsoft 365 mailbox: “Microsoft 365 cannot be reached (no connection could be made). Try again later.” or “Microsoft 365 did not answer in time. Try again later.” | the firewall of the Contexico server must allow outgoing connections on port 443 to `login.microsoftonline.com` and on port 993 to `outlook.office365.com`, or there is an outage at Microsoft; the next run tries again in 5 minutes — [Privacy and outgoing communication](#privacy-and-outgoing-communication) |
| A Microsoft 365 mailbox has the state Reconnect needed: “The mailbox is not connected to Microsoft 365, or its Microsoft 365 sign-in is no longer valid. Reconnect the mailbox.” | the sign-in at Microsoft is no longer valid (a password change of the signed-in account, revoked access, long inactivity), or Contexico cannot read it (a changed `APP_KEY`); Contexico does not fetch the mailbox until an administrator connects it with the button Reconnect — [The states Not connected and Reconnect needed](#the-states-not-connected-and-reconnect-needed) |
| Microsoft 365 mailbox: “Microsoft 365 refused access to the mailbox. The signed-in account may not have access to it, or IMAP access is turned off in your organisation.”, for a shared mailbox “The account … does not have access to the mailbox …” | the signed-in account does not have Full Access to the mailbox address (the access takes effect only after tens of minutes), the mailbox address contains a typing error, or IMAP is turned off for the mailbox or in the organisation — [Shared mailbox](#shared-mailbox) |
| Microsoft shows an error page AADSTS50011 or AADSTS700016 and does not return to Contexico | AADSTS50011: the redirect URI in the registration does not match the address of Contexico — copy it from the mailbox form under Mobile and desktop applications; AADSTS700016: the application ID or the directory ID does not match — [Connection errors](#connection-errors) |
| After connecting: “The Microsoft 365 sign-in was cancelled.” | someone clicked Cancel on the consent screen (AADSTS65004); Reconnect and accept the consent |
| After connecting: “The application does not have admin consent from your organisation. When signing in, choose to consent on behalf of your organisation, or ask a Microsoft 365 administrator to grant admin consent.” | the registration does not have admin consent granted for the permission IMAP.AccessAsUser.All (AADSTS65001, 90094) — Grant admin consent in Microsoft Entra — [Registering the application in Microsoft Entra](#registering-the-application-in-microsoft-entra) |
| After connecting: “The redirect URI in the Microsoft Entra app registration does not match Contexico’s address. Copy the redirect URI from the mailbox form.” or “Microsoft could not find the application or the directory. Check the Application (client) ID and the Directory (tenant) ID.” | the same causes as AADSTS50011 and AADSTS700016 above, when Microsoft redirects back — [Connection errors](#connection-errors) |
| After connecting: “The Microsoft Entra app registration uses a different platform. Add the redirect URI under the Mobile and desktop applications platform.” | the redirect URI is in the registration under the platform Web or Single-page application (AADSTS7000218, 9002327); move it under Mobile and desktop applications |
| After connecting: “The Microsoft 365 sign-in could not be completed. Try connecting the mailbox again.” | another Microsoft error, an expired or already used code from the sign-in; Reconnect, and if the error is repeated, pass the AADSTS code for support on to the Microsoft 365 administrator |
| After connecting: “The Microsoft 365 sign-in is out of date or does not belong to this page. Click Reconnect to try again.” | a return after more than 10 minutes, in another browser, for the second time, or another connection started in the meantime; Reconnect |
| The page “Connecting to Microsoft 365”: “Your Contexico session expired in the meantime. Sign in and connect the mailbox again.” | the Contexico session expired during the sign-in at Microsoft; Sign in, and Reconnect in Administration → Import |
| The form of a Microsoft 365 mailbox: “The Microsoft 365 mailbox cannot be connected: Contexico’s address in APP_URL does not start with https …”, or the warning in System status “Microsoft 365 mailboxes cannot be connected…” | `APP_URL` is not `https` (nor `http` on this computer) — set `APP_URL` to the https address at which users open Contexico, run `php artisan config:cache` and add the redirect URI to the registration — [The address of Contexico and https](#the-address-of-contexico-and-https) |
| The form of a Microsoft 365 mailbox: “Microsoft 365 mailboxes can only be connected from …” | Contexico is open at an address other than `APP_URL` (the link Open Contexico at this address), or `TRUSTED_PROXIES` is missing behind a reverse proxy — [The address of Contexico and https](#the-address-of-contexico-and-https) |
| The Dashboard shows the card “Mailbox … is not fetching mail” or “N mailboxes are not fetching mail” | a switched-on mailbox has an error that an administrator must solve, or it has fetched nothing for more than an hour; the reason is in the row of the mailbox in Administration → Import — [Mailbox state and errors](#mailbox-state-and-errors) |
| System status warns “Microsoft 365 test sign-in addresses are set …” | `.env` contains `MAIL_MS_TEST_*` for visible scenarios; on a production instance remove them and run `php artisan config:cache` — [The address of Contexico and https](#the-address-of-contexico-and-https) |
| A failed item from email has no Retry and cannot be discarded | this is intended: the attachment is taken over again only when the message is sent or forwarded again. A dedicated mailbox and the spam filter of the provider help against spam — [A dedicated mailbox against spam](#a-dedicated-mailbox-against-spam) |
| The list shows “The filter took too long. Narrow it (type, period) or try again later.” | a query with a field filter exceeded the ceiling of 5 s per statement (a large type, a wide period); narrow the type or the period — [Filters of the Documents list](#filters-of-the-documents-list) |
| A field filter answers “Too many requests with field filters” (HTTP 429) | one user sent more than `FILTER_FIELDS_PER_MINUTE` (60) queries with a field filter in a minute; wait a minute or raise the limit in `.env` |
| A saved filter opens, but the list does not run and above the form there is “This filter cannot be used now” with struck-out chips | a part of the filter is not valid today: a deleted group, a new version of the type without the field or option, a type that the user's role does not have (also after a change of the role), a business partner the user does not see, an author for a user who is no longer an administrator. The user removes the chips with the cross (the list then runs) and saves the filter with the button Save changes, or an administrator returns the type or group to the role — [My filters](#my-filters) |
| “The saved filter no longer exists.” | the filter was deleted (also in another tab or on another device), or a link with `filter=` belongs to another user — filters are personal and someone else's filter behaves as if it did not exist; the list runs with the other conditions of the address. Save changes for such a filter reports “The filter has been deleted in the meantime. Save it as a new one.” — [My filters](#my-filters) |
| “You already have 30 filters. Delete one of them.” | a user has at most 30 filters (fixed in the code, not changed in `.env`); open a filter you do not need from the My filters menu and delete it with the button Delete — [My filters](#my-filters) |
| A bulk change stays at “Waiting for processing”, or the progress bar warns “The job queue does not seem to run…” | the worker for light jobs (`--queue=default`) is not running, or it has been busy for more than 3 minutes with a long job (a recomputation of Linking on a type, a slow module): the queue heartbeat in System status is not fresh. The change waits in the queue and finishes after the worker is started; if you do not want to wait, the author or an administrator stops it — [Small and large changes, the queue](#small-and-large-changes-the-queue), [Queue and scheduler](#queue-and-scheduler) |
| “Another bulk change is running (… of … processed). Try again when it has finished.” | one bulk change runs at a time in the whole installation; wait until it finishes. An administrator finds it in the Bulk changes dialog, including its author, and can stop it. A change that has not progressed for 15 minutes while the queue of light jobs is empty is ended as Failed by the next start by itself. “Another bulk change is starting right now. Try again in a moment.” = two starts at the same moment — [Small and large changes, the queue](#small-and-large-changes-the-queue) |
| “The selection has changed meanwhile, check the preview again.” | between the preview and Confirm a document was added to the selection or dropped out of it (another user, a shifted period “This month”, a change of the documents by which the filter narrows); nothing has changed and the dialog shows a new preview — check it and confirm again |
| A bulk change skips documents with “Another field of the document is not valid, correct it in the detail” | the document has another stored value that even the detail would not save (e.g. a currency that an administrator switched off). Show skipped lists the documents with a link to the detail; correct the value in the detail (or switch the currency on again) and run the change again for the remaining documents — [Bulk change actions](#bulk-change-actions) |
| The preview of a bulk change shows “The filter took too long. Narrow it (type, period) or try again later.” | “Select all N” with a field filter: the query of the selection exceeded the ceiling of 5 s per statement; narrow the type or the period, or tick the documents page by page — [Filters of the Documents list](#filters-of-the-documents-list) |
| “Select all N documents by the filter” is not offered | the whole page is not ticked, the list has a searched text, it has no filter condition, the filter form is changed and not submitted (Filter), or N is above the limit from Settings — the selection bar gives the reason — [Selecting documents and the limit](#selecting-documents-and-the-limit) |
| The button Change field value is inactive (“Choose one type in More filters”) | the list is not narrowed to one type: choose a type in More filters (or open a group in the menu with a single type) and click Filter |
| Undo this change is missing at a bulk change | only the author of the change or an administrator may undo it; an undo itself cannot be undone; the change did not change any document; the change is still running; or it has already been undone, or its undo is being processed or is stuck — even a finished undo that returned nothing “uses up” the change — [Undoing a bulk change](#undoing-a-bulk-change) |
| The button Filter assistant is missing in the list | the switch Filter assistant of the AI module is off, the module is not active, `MODULES_ENABLED` is off, or Contexico does not have the new manifest of the module yet (Refresh list) — [Filter assistant](#filter-assistant) |
| The filter assistant does not answer or reports a limit | `serve` of the AI module is not running, the model did not manage to answer within 15 s, or the limit of the module is used up (module Settings, Usage); “Too many questions to the assistant” = the per-minute limit of the core, 10 questions per user (`FILTER_ASSISTANT_PER_MINUTE`) |
| The filter assistant answers slowly when several people ask at once | `bin/ai-suggest serve` runs in a single process and handles requests one after another (two requests of 5 s each finish after 5 and 10 s); Inbox webhooks wait in the meantime and Contexico delivers them again if needed. For more users, run the module behind nginx and PHP-FPM — [Filter assistant](#filter-assistant) |
| Both Summarize with AI and the panel Questions about the document are missing in the document detail | the switch AI in the document detail of the AI module is off, the module is not active, `MODULES_ENABLED` is off, Contexico does not have the new manifest of the module yet (Refresh list), or the department or type of the document is among the excluded ones (Do not suggest for departments / document types) — [AI in the document detail](#ai-in-the-document-detail) |
| Questions about the document are there, but Summarize with AI is missing | only the author of the document or an administrator may summarize and save the summary; others who see the document may only ask |
| Summarize with AI is not available: “The text of the attachments is not ready yet.” / “The attachments have no readable text.” | the text of the attachments is still being processed (the button unlocks by itself), or no active attachment has readable text (a scan without OCR, an unsupported type — [Text extraction and OCR](#text-extraction-and-ocr)); questions still work over the data of the document |
| The AI panel disappeared after a click | the module refused the request as excluded: the department or type of the document is in `AI_EXCLUDE_DEPARTMENTS` / `AI_EXCLUDE_TYPES` in the `.env` of the module, which Contexico does not see — [AI in the document detail](#ai-in-the-document-detail) |
| “AI in the document detail is not switched on.” | the `.env` of the module has `AI_DOCUMENT_ASSISTANT=0` (locked, Contexico shows the buttons), or an administrator has switched the option off or deactivated the module in the meantime |
| “Too many AI requests per minute. Try again in a moment.” (HTTP 429) | one user sent more than `DOCUMENT_ASSISTANT_PER_MINUTE` (10) summaries and questions together in a minute; wait a minute or raise the limit in the `.env` of Contexico |
| “The limit of the AI module is used up. Try again later.” at a document | the hourly or daily limit of the module, shared with the Inbox, is used up (for Anthropic 30 requests per hour by default); `bin/ai-suggest status`, Usage; raise Maximum requests per hour in the module Settings, or wait — [Costs and limits](#costs-and-limits) |
| “The AI module did not answer in time…” or “The AI module was busy and did not get to the request in time…” | the model did not manage to answer within 60 s (the deadline minus 5 s, at most `AI_TIMEOUT`), or the request waited in the queue of the single `serve` process behind the requests of other users until the deadline passed; a faster or smaller model, a lower Maximum characters of text for the model, for more users the module behind nginx and PHP-FPM — [AI in the document detail](#ai-in-the-document-detail) |
| “The AI module runs outside your network on an unencrypted http:// address…” | the module is at a public address and its `webhook_url` is `http://`; the text of a document goes out only over `https://` — make the module available over HTTPS, or run it on this server or in the local network |
| The AI did not fill in values that it used to fill in | the services of the AI module (`serve`, `worker`) are not running — typically after a restart of the server when they are not run as services; `bin/ai-suggest status`; the Inbox shows the values left out, with the reason, at the suggestion |
| A new item in the Inbox has no AI suggestion and has the result `unclassified`, `excluded_by_core` or `unclassified_by_core` in the module log (`ai-suggest.log`) | Do not suggest for departments or Do not suggest for document types is filled in in the AI module settings, and the classification rules did not classify the item, did not assign it a department or put it under an excluded department or type; since 0.34.0 Contexico does not give the module the text of such an item. In `bin/ai-suggest status` the job is skipped (`skipped`), not failed. If you want an AI suggestion, set up a classification rule that puts the items under an allowed department (it helps further items; the module does not process a skipped item again by itself), or do not set exclusions for a local model — [Privacy of the AI module](#privacy-of-the-ai-module), [Updating to 0.34](#updating-to-034) |
| The Inbox suggests a wrong value for a field with the badge “suggested by a rule” and the AI module does not correct it | the value was found by a rule for a field of the type, which takes precedence over the AI module field by field; find it with the button Try it and correct it — [A wrong value from a field rule](#a-wrong-value-from-a-field-rule) |
| The amount is missing and the suggestion shows “Left out: … – the value does not fit the field type” | the model added something to the amount that the module does not accept (“měsíčně” (“monthly”), “za kus” (“per piece”), a second number or a second currency). Since 0.33 the module accepts an addition about tax (“bez DPH”, “vč. DPH” (Czech for “excl.” and “incl. VAT”), “excl. VAT”); if it still leaves out such an amount, the worker of the module is running with old code — restart it ([Updating to 0.33](#updating-to-033), [Protection against model errors](#protection-against-model-errors)) |
| A connector card shows “Cannot check” | the service of the module is not running or cannot be reached ([Module settings and connectors](#module-settings-and-connectors)) |
| The detail shows neither the Business partner row nor the business partner badges | Our company is not filled in ([Application settings](#application-settings)), or the company ID and VAT number of the document have not been computed yet — `php artisan contexico:link-documents` ([Updating to 0.19](#updating-to-019)) |
| The button Propose with AI is missing in Linking of a type | `MODULES_ENABLED` is off, the module is not active, its switch Word proposals for a document type is off, or it is an older version without this function (Contexico reads a new `manifest.json` within 5 minutes or after “Refresh list”) |
| Other pages wait during Propose with AI or an AI request at a document | Contexico runs on the development server in a single process — manually `PHP_CLI_SERVER_WORKERS=2 php artisan serve --no-reload` ([Linking documents](#linking-documents)); the built-in service “Development web server” in [Services at startup](#services-at-startup) has done this by itself since 0.19.0 — after an update restart the services supervisor (restart the computer, or `kill -TERM` the `contexico:services` process and run `php artisan contexico:services` again) |
| Remember the business partner name is not offered at Link | the offer is only for the person who has just added the link, with Our company filled in, when the open document has its company ID and VAT number computed (the type takes part in linking) and gives no business partner, and the linked document gives the company ID/VAT number of exactly one company ([Application settings](#application-settings)) |
| Business partners is missing in the menu | administrators always see the item, others only when Our company is filled in and at least one type has the switch Business partners on — [Our company and the switch on the type](#our-company-and-the-switch-on-the-type) |
| The document detail has no Business partner panel, or the panel shows “The business partner has not been worked out yet.” | the panel is missing without Our company and for a type with the switch Business partners off; “has not been worked out yet” means that the document is waiting for a recomputation — `php artisan contexico:link-documents` or Recompute existing documents on the type ([Updating to 0.22](#updating-to-022)) |
| A business partner has no name (“Company ID … no name”) | the documents have no text field with the name that belongs to the company ID or VAT number field (the name is only in the attachment) — anyone who sees the business partner names it on its page with the button Save name ([Name and name suggestion](#name-and-name-suggestion)) |
| A document has a wrong business partner | the document states someone else's number (e.g. the customer's company ID in the supplier field or a number after “Customer Reg No”) — the author of the document or an administrator chooses the right business partner in the document detail with the button Change ([Manual selection in the document detail](#manual-selection-in-the-document-detail)); if the business partner is your own company, add its company ID or VAT number to Our company |
| The same company is among the business partners twice | automation does not join a foreign company number and a VAT number — an administrator merges them ([Merging and company IDs](#merging-and-company-ids)) |
| A user does not see a document or a group in the menu | the role does not allow the type, the type is not in the group, or the user is neither the author nor an approver — [Who sees what](#who-sees-what) |
| A user does not have the Inbox in the menu | their role does not have “Processes Inbox items” — [Inbox and roles](#inbox-and-roles) |
| A document cannot be submitted for approval | the department has no workflow, or no approver remains after the four-eyes rule — [Departments and approval workflow](#departments-and-approval-workflow) |
| Modules or mailboxes do not work after restoring a backup | the original `APP_KEY` is missing — [Restoring from a backup](#restoring-from-a-backup) |
| The sign-in page or a user's interface is in a language other than expected | the language is taken from the account's own choice, then from the browser cookie, then from the default language of the instance; on a shared computer the cookie was written by the last signed-in user with their own choice — the user chooses the language in the top bar (it is saved with the account), the sign-in page is switched by the link below the form ([Language](#language)) |
| A module has a Czech name or captions in English | the copy of `manifest.json` in `MODULES_PATH` is older than 0.21 (for the options of the AI module older than 0.34.4), or the module has no English texts — [Module texts in English](#module-texts-in-english) |
| The CSV of the reports has separators other than Excel expects | the separators follow the default language of the instance — Administration → Settings → Default language ([CSV export](#csv-export)) |
| Reports is missing in the menu | you are not an administrator, `MODULES_ENABLED` is off, the reports module is not active or has the switch Reports off — [Switching on the reports](#switching-on-the-reports) |
| “The reports module is not responding…” | the serve service of the module is not running ([Services of the reports module](#services-of-the-reports-module)), the port in `webhook_url` of the manifest does not match, or `MODULES_ALLOW_PRIVATE_NETWORK=true` is missing (then “The module address is in a private network…”) |
| “The module rejected the signature…” at the reports | `modules/reports/.env` contains an old webhook secret — after **Renew token** paste the new block |
| “The report is not configured…” | the invoice type or the due date field is missing in the module settings, the type is no longer active, the field is not a date, or the name of the time zone is wrong — **Check settings** says what is missing |
| “The computation is still running.” | the worker service of the reports module is not running (Check settings: “The worker service is not running…”) |
| “The reports module could not reach Contexico…” | a wrong `CONTEXICO_URL` or an invalid token after Renew token — the new block into the `.env` of the module and a **restart of the worker service** |
| “Computing the report failed…” | the cause is in the log of the worker service (`storage/logs/service-reports_worker.log`), e.g. a summary query longer than 5 s — shorten the period, then Refresh |

Detailed errors are in `storage/logs` (without the content of files and without passwords);
`php artisan contexico:doctor` shows the overall state.
