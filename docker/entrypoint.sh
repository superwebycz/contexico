#!/usr/bin/env bash
# Entry point of the Contexico image (docker-compose.yml). The first argument picks the role:
#   setup    creates /config/.env with APP_KEY and the database passwords on the first start; never overwrites them
#   migrate  runs the database migrations (the database is healthy by then)
#   anything else (php-fpm, php artisan queue:work …) caches configuration and routes, then runs the command
set -euo pipefail
cd /var/www/contexico

random() { php -r 'echo bin2hex(random_bytes(24));'; }

set_env() { # file key value: replaces the line KEY=… or appends it
    php -r '[, $file, $key, $value] = $argv;
        $text = (string) file_get_contents($file);
        $line = $key."=".$value;
        $text = preg_replace_callback("/^".preg_quote($key, "/")."=.*$/m", fn () => $line, $text, 1, $count);
        file_put_contents($file, $count > 0 ? $text : rtrim($text, "\n")."\n".$line."\n");' "$1" "$2" "$3"
}

setup() {
    umask 022
    for name in db_password db_root_password; do
        [ -s "/config/$name" ] || random >"/config/$name"
    done
    if [ -s /config/.env ]; then
        echo "Configuration /config/.env exists, kept."
        return
    fi
    umask 077
    cp .env.example /config/.env.new
    set_env /config/.env.new APP_ENV production
    set_env /config/.env.new APP_DEBUG false
    set_env /config/.env.new APP_KEY "base64:$(php -r 'echo base64_encode(random_bytes(32));')"
    set_env /config/.env.new DB_HOST db
    set_env /config/.env.new DB_DATABASE contexico
    set_env /config/.env.new DB_USERNAME contexico
    set_env /config/.env.new DB_PASSWORD "$(cat /config/db_password)"
    set_env /config/.env.new LOG_STACK daily
    set_env /config/.env.new LOG_DAILY_DAYS 14
    set_env /config/.env.new INBOX_PATH /inbox
    mv /config/.env.new /config/.env
    echo "Created /config/.env with a new APP_KEY and database password."
}

case "${1:-}" in
    setup)
        setup
        ;;
    migrate)
        php artisan migrate --force
        ;;
    *)
        php artisan config:cache >/dev/null
        php artisan route:cache >/dev/null
        exec "$@"
        ;;
esac
