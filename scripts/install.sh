#!/usr/bin/env bash
# Installs Contexico on Debian or Ubuntu from this checkout: system packages, MariaDB database and user, .env with
# APP_KEY, Composer dependencies, migrations and the first administrator, the queue workers and the scheduler as
# systemd services and an nginx site. Safe to run again: it only adds what is missing; it never removes packages and
# never deletes or overwrites data, .env or configuration files it finds.
#
# Usage, as root, in the directory the web server will serve (e.g. /var/www/contexico):
#   sudo bash scripts/install.sh --url=http://dms.example.org
#
# Options:
#   --url=URL                  address users open (APP_URL); default http://<first IP address of this server>
#   --locale=en|cs             language of the installation (APP_LOCALE), default en
#   --admin-name=NAME --admin-email=EMAIL --admin-password-file=FILE
#                              first administrator without questions (the password is never an option)
#   --db-name=NAME             database, default contexico
#   --db-user=NAME             database user, default contexico
#   --db-password-file=FILE    password of an existing database user; a new user gets a random password
set -euo pipefail
export LC_ALL=C DEBIAN_FRONTEND=noninteractive

app_dir=$(cd "$(dirname "$0")/.." && pwd)
web_user=www-data
url='' url_given='' locale=en admin_name='' admin_email='' admin_password_file='' db_name=contexico db_user=contexico db_password_file=''

say() { printf '%s\n' "$*"; }
step() { printf '\n==> %s\n' "$*"; }
fail() { printf 'FAILED: %s\n' "$*" >&2; exit 1; }

for arg in "$@"; do
    case "$arg" in
        --url=*) url=${arg#*=} url_given=1 ;;
        --locale=*) locale=${arg#*=} ;;
        --admin-name=*) admin_name=${arg#*=} ;;
        --admin-email=*) admin_email=${arg#*=} ;;
        --admin-password-file=*) admin_password_file=${arg#*=} ;;
        --db-name=*) db_name=${arg#*=} ;;
        --db-user=*) db_user=${arg#*=} ;;
        --db-password-file=*) db_password_file=${arg#*=} ;;
        -h | --help) sed -n '2,/^set -euo/p' "$0" | sed '$d; s/^# \{0,1\}//'; exit 0 ;;
        *) fail "unknown option $arg (see --help)" ;;
    esac
done

[ "$(id -u)" = 0 ] || fail "run as root: sudo bash scripts/install.sh"
[ -f "$app_dir/artisan" ] && [ -f "$app_dir/.env.example" ] || fail "$app_dir is not a Contexico checkout"
grep -qE '^(ID|ID_LIKE)=.*(debian|ubuntu)' /etc/os-release 2>/dev/null || fail "this script supports Debian and Ubuntu only"
case "$locale" in en | cs) ;; *) fail "--locale must be en or cs" ;; esac
[[ "$db_name" =~ ^[A-Za-z0-9_]{1,64}$ ]] || fail "--db-name may contain only letters, digits and _"
[[ "$db_user" =~ ^[A-Za-z0-9_]{1,64}$ ]] || fail "--db-user may contain only letters, digits and _"
for file in "$admin_password_file" "$db_password_file"; do
    [ -z "$file" ] || [ -r "$file" ] || fail "cannot read $file"
done
if [ -z "$url" ]; then
    ip=$(hostname -I 2>/dev/null | awk '{print $1}')
    url="http://${ip:-localhost}"
fi
[[ "$url" =~ ^https?://[A-Za-z0-9.-]+(:[0-9]+)?/?$ ]] || fail "--url must look like http://dms.example.org or http://192.168.1.20:8080"
url=${url%/}
host_port=${url#*://}
host=${host_port%%:*}
port=80
[[ "$host_port" == *:* ]] && [[ "$url" == http://* ]] && port=${host_port##*:}

cd "$app_dir"
env_value() { grep -E "^$1=" .env 2>/dev/null | tail -1 | cut -d= -f2- | sed -E "s/^([\"'])(.*)\1$/\2/"; }
as_web() { runuser -u "$web_user" -- "$@"; }

# --- 1. System packages --------------------------------------------------------------------------------------------
step "System packages"
apt-get update -q
php_version=''
if command -v php >/dev/null && php -r 'exit(PHP_VERSION_ID >= 80300 ? 0 : 1);'; then
    php_version=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
else
    php_version=$(apt-cache depends php-cli 2>/dev/null | grep -oE 'php[0-9]+\.[0-9]+-cli' | head -1 | sed -E 's/^php|-cli$//g')
fi
[ -n "$php_version" ] || fail "no PHP package found; Contexico needs PHP 8.3 or newer"
if dpkg --compare-versions "$php_version" lt 8.3; then
    fail "this system offers PHP $php_version; Contexico needs 8.3 or newer (Ubuntu 24.04, Debian 13, or Docker)"
fi
php="/usr/bin/php$php_version"
packages=("php$php_version-cli" "php$php_version-fpm" "php$php_version-mysql" "php$php_version-mbstring"
    "php$php_version-xml" "php$php_version-curl" "php$php_version-zip" mariadb-server nginx composer
    poppler-utils tesseract-ocr tesseract-ocr-ces tesseract-ocr-eng imagemagick git unzip)
removals=$(apt-get install -s -q --no-install-recommends "${packages[@]}" | awk '/^Remv /{print $2}')
[ -z "$removals" ] || fail "installing the packages would remove: $removals. Nothing was changed; resolve it first."
apt-get install -y -q --no-install-recommends "${packages[@]}"
say "PHP $php_version, MariaDB, nginx, Composer, poppler-utils, tesseract (ces, eng), ImageMagick"

# --- 2. Database ---------------------------------------------------------------------------------------------------
step "Database"
systemctl enable --now mariadb
sql() { mariadb -N -B; }
token_size=$(echo 'SELECT @@innodb_ft_min_token_size' | sql)
if [ "$token_size" -gt 3 ]; then
    cnf=/etc/mysql/mariadb.conf.d/60-contexico.cnf
    if [ ! -e "$cnf" ]; then
        printf '# Contexico: words of 3 letters in the full-text search\n[mysqld]\ninnodb_ft_min_token_size = 3\n' >"$cnf"
        systemctl restart mariadb
        token_size=$(echo 'SELECT @@innodb_ft_min_token_size' | sql)
        say "innodb_ft_min_token_size = $token_size ($cnf, MariaDB restarted)"
    else
        say "WARNING: innodb_ft_min_token_size is $token_size although $cnf exists; check the MariaDB configuration"
    fi
fi

db_host=127.0.0.1 db_password=''
if [ -f .env ]; then
    db_name=$(env_value DB_DATABASE) db_user=$(env_value DB_USERNAME) db_host=$(env_value DB_HOST) db_password=$(env_value DB_PASSWORD)
    say ".env exists: database $db_name, user $db_user (from .env)"
    [[ "$db_name" =~ ^[A-Za-z0-9_]{1,64}$ ]] && [[ "$db_user" =~ ^[A-Za-z0-9_]{1,64}$ ]] \
        || fail "DB_DATABASE and DB_USERNAME in .env may contain only letters, digits and _"
elif [ -n "$db_password_file" ]; then
    db_password=$(head -n 1 "$db_password_file")
    [[ "$db_password" != *[\'\\]* ]] || fail "the database password must not contain ' or \\"
fi
case "${db_host:-127.0.0.1}" in
    127.0.0.1 | localhost)
        echo "CREATE DATABASE IF NOT EXISTS \`$db_name\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" | sql
        user_exists=$(echo "SELECT COUNT(*) FROM mysql.user WHERE User = '$db_user' AND Host = 'localhost'" | sql)
        if [ "$user_exists" = 0 ]; then
            if [ -z "$db_password" ]; then
                [ ! -f .env ] || fail "DB_PASSWORD in .env is empty; set it, the user $db_user will be created with it"
                db_password=$("$php" -r 'echo bin2hex(random_bytes(24));')
            fi
            [[ "$db_password" != *[\'\\]* ]] || fail "the database password must not contain ' or \\"
            echo "CREATE USER '$db_user'@'localhost' IDENTIFIED BY '$db_password'" | sql
            say "database user $db_user created"
        elif [ -z "$db_password" ]; then
            fail "database user $db_user already exists but its password is unknown: give it with --db-password-file (or DB_PASSWORD in .env)"
        fi
        echo "GRANT ALL PRIVILEGES ON \`$db_name\`.* TO '$db_user'@'localhost'" | sql
        say "database $db_name ready for $db_user"
        ;;
    *) say "database server $db_host is not local, nothing created" ;;
esac

# --- 3. .env -------------------------------------------------------------------------------------------------------
step "Configuration (.env)"
set_env() { # file key value: replaces the line KEY=… or appends it
    "$php" -r '[, $file, $key, $value] = $argv;
        $text = (string) file_get_contents($file);
        $line = $key."=".$value;
        $text = preg_replace_callback("/^".preg_quote($key, "/")."=.*$/m", fn () => $line, $text, 1, $count);
        file_put_contents($file, $count > 0 ? $text : rtrim($text, "\n")."\n".$line."\n");' "$1" "$2" "$3"
}
if [ -f .env ]; then
    say ".env exists, kept (APP_URL $(env_value APP_URL))"
    [ -z "$url_given" ] || [ "$url" = "$(env_value APP_URL)" ] || say "WARNING: --url differs from APP_URL in .env; .env wins, change it there"
else
    (umask 077 && cp .env.example .env.install)
    set_env .env.install APP_ENV production
    set_env .env.install APP_DEBUG false
    set_env .env.install APP_URL "$url"
    set_env .env.install APP_LOCALE "$locale"
    set_env .env.install DB_HOST 127.0.0.1
    set_env .env.install DB_PORT 3306
    set_env .env.install DB_DATABASE "$db_name"
    set_env .env.install DB_USERNAME "$db_user"
    set_env .env.install DB_PASSWORD "'$db_password'"
    set_env .env.install LOG_STACK daily
    set_env .env.install LOG_DAILY_DAYS 14
    [[ "$url" == https://* ]] && set_env .env.install SESSION_SECURE_COOKIE true
    mv .env.install .env
    say ".env created (APP_URL $url, APP_LOCALE $locale); APP_KEY follows in step 5"
fi
owner=$(stat -c %U "$app_dir")
chown "$owner:$web_user" .env
chmod 660 .env

# --- 4. Composer dependencies and permissions ----------------------------------------------------------------------
step "Composer dependencies"
if [ "$owner" = root ]; then
    COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction --no-progress
else
    runuser -u "$owner" -- env HOME="$(getent passwd "$owner" | cut -d: -f6)" \
        composer install --no-dev --optimize-autoloader --no-interaction --no-progress
fi
chown -R "$web_user:$web_user" storage
chown -R "$owner:$web_user" bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache

# --- 5. Contexico: APP_KEY, migrations, first administrator --------------------------------------------------------
step "Contexico installation (contexico:install)"
install_args=()
[ -z "$admin_name" ] || install_args+=("--name=$admin_name")
[ -z "$admin_email" ] || install_args+=("--email=$admin_email")
password_copy=''
if [ -n "$admin_password_file" ]; then
    password_copy=$(mktemp)
    trap 'rm -f "$password_copy"' EXIT
    head -n 1 "$admin_password_file" >"$password_copy"
    chown "$web_user" "$password_copy"
    install_args+=("--password-file=$password_copy")
fi
[ -t 0 ] && [ -z "$admin_password_file" ] || install_args+=(--no-interaction)
as_web "$php" artisan contexico:install "${install_args[@]}" \
    || fail "contexico:install did not finish; without a terminal give --admin-name, --admin-email and --admin-password-file"
[ -z "$password_copy" ] || rm -f "$password_copy"
as_web "$php" artisan config:cache
as_web "$php" artisan route:cache
as_web "$php" artisan view:cache

# --- 6. PHP-FPM limits ---------------------------------------------------------------------------------------------
step "PHP-FPM"
fpm_ini="/etc/php/$php_version/fpm/conf.d/90-contexico.ini"
if [ ! -e "$fpm_ini" ]; then
    printf '; Contexico: uploads up to DOCUMENTS_MAX_FILE_SIZE_KB (20 MB by default)\nupload_max_filesize = 20M\npost_max_size = 21M\n' >"$fpm_ini"
    say "$fpm_ini created"
else
    say "$fpm_ini exists, kept"
fi
systemctl enable "php$php_version-fpm"
systemctl reload-or-restart "php$php_version-fpm"

# --- 7. Queue and scheduler (systemd) ------------------------------------------------------------------------------
step "Queue workers and scheduler (systemd)"
unit() { # name description exec-arguments [stop-options]
    local file="/etc/systemd/system/$1"
    if [ -e "$file" ]; then
        say "$file exists, kept"
        return
    fi
    cat >"$file" <<EOF
[Unit]
Description=$2
After=network.target mariadb.service

[Service]
User=$web_user
WorkingDirectory=$app_dir
ExecStart=$php artisan $3
Restart=always
$4
[Install]
WantedBy=multi-user.target
EOF
    say "$file created"
}
worker_stop=$'KillMode=mixed\nTimeoutStopSec=340\nCPUWeight=20\n'
unit contexico-queue.service 'Contexico queue worker (light jobs)' \
    'queue:work --queue=default --name=default --sleep=3 --timeout=330 --tries=3 --max-time=3600' "$worker_stop"
unit contexico-extraction@.service 'Contexico attachment worker %i' \
    'queue:work --queue=extraction --name=extraction-%i --sleep=3 --timeout=330 --tries=3 --max-time=3600' "$worker_stop"
unit contexico-scheduler.service 'Contexico scheduler' 'schedule:work' ''
systemctl daemon-reload
systemctl enable --now contexico-queue contexico-extraction@1 contexico-scheduler
as_web "$php" artisan queue:restart

# --- 8. nginx ------------------------------------------------------------------------------------------------------
step "nginx"
site=/etc/nginx/sites-available/contexico
if [ ! -e "$site" ]; then
    cat >"$site" <<EOF
# Contexico (scripts/install.sh). HTTPS: sudo certbot --nginx -d $host
server {
    listen $port;
    server_name $host;
    root $app_dir/public;
    index index.php;
    client_max_body_size 25M;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php\$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php$php_version-fpm.sock;
        fastcgi_read_timeout 120;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}
EOF
    say "$site created (server_name $host, port $port)"
else
    say "$site exists, kept"
fi
[ -e /etc/nginx/sites-enabled/contexico ] || [ -L /etc/nginx/sites-enabled/contexico ] || ln -s "$site" /etc/nginx/sites-enabled/contexico
nginx -t
systemctl enable nginx
systemctl reload-or-restart nginx

# --- 9. Check ------------------------------------------------------------------------------------------------------
step "Check (contexico:doctor)"
as_web "$php" artisan contexico:doctor \
    || say "Some checks failed (above). The queue and scheduler heartbeat turns green within 3 minutes of the start."

app_url=$(env_value APP_URL)
step "Done"
say "Contexico: $app_url"
[[ "$app_url" != https://* ]] || say "HTTPS: sudo apt install certbot python3-certbot-nginx && sudo certbot --nginx -d $host"
say "Check any time: sudo -u $web_user $php $app_dir/artisan contexico:doctor"
