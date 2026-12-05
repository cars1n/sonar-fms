#!/usr/bin/env bash
set -Eeuo pipefail

revision=${1:?A full Git revision is required}
[[ "$revision" =~ ^[0-9a-f]{40}$ ]] || exit 1
[[ $(hostname) == invoices ]] || { echo 'Wrong deployment host'; exit 1; }
base=/var/www/invoices.ldiglobal.org
release="$base/releases/$(date -u +%Y%m%d-%H%M%S)-${revision:0:12}"
previous=$(readlink -f "$base/live")
archive="$HOME/site.tar.gz"
test -f "$archive"
# The web, Horizon and scheduler configuration all resolve through this release pointer.
nginx_site=/etc/nginx/sites-enabled/invoices.ldiglobal.org
worker_conf=/etc/supervisor/conf.d/sonar-fms-worker.conf
active_sockets=$(awk '$1=="fastcgi_pass" { print $2 }' "$nginx_site" | sort -u)
test "$active_sockets" = "unix:$base/live/.runtime/fpm.sock;"
grep -Fxq "command=$base/live/.runtime/cli $base/live/artisan horizon" "$worker_conf"
pending_supervisor_changes=$(sudo -n supervisorctl reread)
if grep -Eq '^sonar-fms-worker: (changed|available|disappeared)' <<< "$pending_supervisor_changes"; then
    echo 'Load the new Invoices worker configuration before deploying'
    exit 1
fi
sudo -n crontab -u www-data -l | grep -F "cd $base/live && ./.runtime/cli artisan schedule:run" | grep -Eq '^[[:space:]]*[^#[:space:]]'
previous_cli=$(readlink -e "$previous/.runtime/cli")
case "$previous_cli" in /usr/bin/php8.5|/usr/bin/php8.6) ;; *) echo 'Missing rollback runtime'; exit 1;; esac
previous_fpm="${previous_cli##*/}-fpm"
test "$(readlink -e "$previous/.runtime/fpm.sock")" = "/run/php/$previous_fpm.sock"
test -S "$previous/.runtime/fpm.sock"
sudo -n systemctl is-active --quiet "$previous_fpm"
test -x /usr/bin/php8.6
test -S /run/php/php8.6-fpm.sock
sudo -n systemctl is-active --quiet php8.6-fpm
sudo -n mkdir -p "$release"
sudo -n tar -xzf "$archive" -C "$release"
sudo -n chown -R www-data:www-data "$release"
sudo -n ln -s "$base/.env" "$release/.env"
sudo -n ln -s "$base/storage" "$release/storage"
sudo -n mkdir -p "$release/bootstrap/cache"
sudo -n chown www-data:www-data "$release/bootstrap/cache"
test "$(cat "$release/public/release-revision.txt")" = "$revision"
sudo -n -u www-data mkdir "$release/.runtime"
sudo -n -u www-data ln -s /usr/bin/php8.6 "$release/.runtime/cli"
sudo -n -u www-data ln -s /run/php/php8.6-fpm.sock "$release/.runtime/fpm.sock"

artisan() { sudo -n -u www-data /usr/bin/php8.6 "$release/artisan" "$@"; }
cd "$release"
sudo -n -u www-data /usr/bin/php8.6 -r 'require "vendor/autoload.php";'
artisan package:discover --ansi
artisan migrate:status --pending=1
artisan config:cache
artisan route:cache
# Views use persistent storage, so warm them only after switching releases.
artisan storage:link

replacing_worker=false
rollback() {
    trap - ERR
    echo "Deployment failed; restoring $previous"
    sudo -n ln -s "$previous" "$base/live.rollback"
    sudo -n mv -Tf "$base/live.rollback" "$base/live"
    sudo -n systemctl reload "$previous_fpm"
    if [[ $replacing_worker == true ]]; then
        sudo -n supervisorctl restart 'sonar-fms-worker:*'
    fi
}
trap rollback ERR
sudo -n ln -s "$release" "$base/live.next"
sudo -n mv -Tf "$base/live.next" "$base/live"
sudo -n systemctl reload php8.6-fpm
verify_origin() {
    curl --max-time 15 -kfsS --resolve invoices.lifepluslearning.com:443:127.0.0.1 https://invoices.lifepluslearning.com/login -o /dev/null
    test "$(curl --max-time 15 -kfsS --resolve invoices.lifepluslearning.com:443:127.0.0.1 https://invoices.lifepluslearning.com/release-revision.txt)" = "$revision"
}
verify_origin
artisan view:cache
worker_status=$(sudo -n supervisorctl status 'sonar-fms-worker:*')
worker_process=${worker_status%%[[:space:]]*}
previous_worker_pid=$(sudo -n supervisorctl pid "$worker_process")
replacing_worker=true
artisan horizon:terminate
wait_for_worker() {
    local status pid attempt
    # SyncSchool can run for 3600 seconds; allow it to drain before replacing Horizon.
    for ((attempt = 0; attempt < 1850; attempt++)); do
        status=$(sudo -n supervisorctl status 'sonar-fms-worker:*') || status=${status:-unavailable}
        pid=$(sudo -n supervisorctl pid "$worker_process") || pid=0
        if [[ $status == *' RUNNING '* && $pid =~ ^[1-9][0-9]*$ && $pid != "$previous_worker_pid" ]]; then
            printf '%s\n' "$status"
            return 0
        fi
        sleep 2
    done
    printf 'Horizon did not restart within 3700 seconds: %s (PID %s, previous %s)\n' "$status" "$pid" "$previous_worker_pid" >&2
    return 1
}
wait_for_worker
verify_origin
trap - ERR
rm -f "$archive"
echo "DEPLOYED $revision using $(/usr/bin/php8.6 -r 'echo PHP_VERSION;')"
