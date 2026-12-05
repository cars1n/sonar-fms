#!/usr/bin/env bash
set -euo pipefail

repo=$(cd "$(dirname "$0")/.." && pwd)
scratch=$(mktemp -d)
trap 'rm -rf "$scratch"' EXIT
bin="$scratch/bin"
mkdir "$bin"
cat > "$bin/mock" <<'MOCK'
#!/usr/bin/env bash
set -euo pipefail
name=${0##*/}
printf '%s %s\n' "$name" "$*" >> "$DEPLOY_TEST_CALLS"
case "$name" in
    hostname) echo invoices ;;
    sudo)
        [[ ${1:-} != -n ]] || shift
        if [[ ${1:-} == -u ]]; then shift 2; fi
        [[ ${1:-} != chown ]] || exit 0
        exec "$@"
        ;;
    php8.5|php8.6)
        [[ ${2:-} != "${DEPLOY_TEST_FAILURE:-none}" ]] || exit 23
        ;;
    crontab) echo "* * * * * cd $DEPLOY_TEST_BASE/live && ./.runtime/cli artisan schedule:run" ;;
    systemctl)
        if [[ ${DEPLOY_TEST_FAILURE:-} == old:fpm && $* == 'is-active --quiet php8.5-fpm' ]]; then exit 23; fi
        ;;
    sleep) ;;
    supervisorctl)
        case "${1:-}" in
            reread)
                if [[ ${DEPLOY_TEST_FAILURE:-} == worker:config ]]; then echo 'sonar-fms-worker: changed'; fi
                ;;
            pid)
                expected_process=sonar-fms-worker:sonar-fms-worker_00
                [[ ${DEPLOY_TEST_FAILURE:-} != worker:unqualified ]] || expected_process=sonar-fms-worker
                [[ ${2:-} == "$expected_process" ]] || exit 3
                state="$DEPLOY_TEST_CALLS.pid"
                count=0
                [[ ! -f $state ]] || read -r count < "$state"
                echo "$((count + 1))" > "$state"
                if [[ $count == 0 || ${DEPLOY_TEST_FAILURE:-} == worker:stale ]] ||
                    [[ ${DEPLOY_TEST_FAILURE:-} == worker:draining && $count -lt 3 ]]; then
                    echo 41
                else
                    echo 42
                fi
                ;;
            status)
                [[ ${2:-} == 'sonar-fms-worker:*' ]] || exit 3
                state="$DEPLOY_TEST_CALLS.status"
                count=0
                [[ ! -f $state ]] || read -r count < "$state"
                echo "$((count + 1))" > "$state"
                if [[ ${DEPLOY_TEST_FAILURE:-} == worker:unhealthy && $count -gt 0 ]]; then
                    echo 'sonar-fms-worker BACKOFF exited too quickly'
                    exit 3
                elif [[ ${DEPLOY_TEST_FAILURE:-} == worker:starting && $count -gt 0 && $count -lt 3 ]]; then
                    echo 'sonar-fms-worker STARTING'
                    exit 3
                fi
                process=sonar-fms-worker:sonar-fms-worker_00
                [[ ${DEPLOY_TEST_FAILURE:-} != worker:unqualified ]] || process=sonar-fms-worker
                echo "$process RUNNING pid 42"
                ;;
            restart)
                [[ ${2:-} == 'sonar-fms-worker:*' ]] || exit 3
                echo 'sonar-fms-worker started'
                ;;
            *) exit 3 ;;
        esac
        ;;
    curl)
        [[ ${DEPLOY_TEST_FAILURE:-} != origin:login || $* != */login* ]] || exit 23
        if [[ $* == *release-revision.txt* ]]; then echo "$DEPLOY_TEST_REVISION"; fi
        ;;
    *) exit 99 ;;
esac
MOCK
chmod +x "$bin/mock"
for name in hostname sudo php8.5 php8.6 crontab systemctl sleep supervisorctl curl; do
    ln -s mock "$bin/$name"
done

cp -L --remove-destination "$bin/mock" "$bin/php8.5"
cp -L --remove-destination "$bin/mock" "$bin/php8.6"
mkdir "$scratch/run"
python3 - "$scratch/run" <<'PYTEST'
import socket, sys
for version in ("8.5", "8.6"):
    with socket.socket(socket.AF_UNIX) as server:
        server.bind(f"{sys.argv[1]}/php{version}-fpm.sock")
PYTEST
revision=0123456789012345678901234567890123456789
for failure in worker:config old:fpm origin:login migrate:status view:cache horizon:terminate worker:stale worker:unhealthy worker:starting worker:draining worker:unqualified none; do
    case_dir="$scratch/${failure/:/_}"
    base="$case_dir/site"
    mkdir -p "$base/releases/previous" "$base/storage" "$case_dir/home" "$case_dir/payload/public"
    mkdir "$base/releases/previous/.runtime"
    ln -s "$bin/php8.5" "$base/releases/previous/.runtime/cli"
    ln -s "$scratch/run/php8.5-fpm.sock" "$base/releases/previous/.runtime/fpm.sock"
    echo "fastcgi_pass unix:$base/live/.runtime/fpm.sock;" > "$case_dir/nginx.conf"
    echo "command=$base/live/.runtime/cli $base/live/artisan horizon" > "$case_dir/worker.conf"
    touch "$base/.env"
    ln -s "$base/releases/previous" "$base/live"
    printf '%s\n' "$revision" > "$case_dir/payload/public/release-revision.txt"
    tar -czf "$case_dir/home/site.tar.gz" -C "$case_dir/payload" .
    # Keep deployment control flow; redirect host paths and shorten timeout iterations.
    sed -e "s|^base=/var/www/invoices.ldiglobal.org$|base='$base'|" \
        -e "s|^nginx_site=.*|nginx_site='$case_dir/nginx.conf'|" \
        -e "s|^worker_conf=.*|worker_conf='$case_dir/worker.conf'|" \
        -e "s|/usr/bin/php8|$bin/php8|g" \
        -e "s|/run/php/|$scratch/run/|g" \
        -e 's/attempt < 1850/attempt < 3/' \
        "$repo/scripts/deploy.sh" > "$case_dir/deploy.sh"
    result=0
    HOME="$case_dir/home" PATH="$bin:$PATH" DEPLOY_TEST_CALLS="$case_dir/calls.log" \
        DEPLOY_TEST_BASE="$base" DEPLOY_TEST_FAILURE="$failure" DEPLOY_TEST_REVISION="$revision" \
        bash "$case_dir/deploy.sh" "$revision" > "$case_dir/output.log" 2>&1 || result=$?
    if [[ $failure == none || $failure == worker:starting || $failure == worker:draining || $failure == worker:unqualified ]]; then
        [[ $result == 0 ]]
        [[ $(readlink -f "$base/live") != "$base/releases/previous" ]]
        [[ $(cat "$base/live/public/release-revision.txt") == "$revision" ]]
        [[ $(readlink -e "$base/live/.runtime/cli") == "$bin/php8.6" ]]
        ! grep -q 'Deployment failed' "$case_dir/output.log"
    else
        expected_result=23
        [[ $failure != worker:* ]] || expected_result=1
        [[ $result == "$expected_result" ]]
        [[ $(readlink -f "$base/live") == "$base/releases/previous" ]]
        [[ $(readlink -e "$base/live/.runtime/cli") == "$bin/php8.5" ]]
        if [[ $failure == migrate:status || $failure == old:fpm || $failure == worker:config ]]; then
            ! grep -q '^supervisorctl restart ' "$case_dir/calls.log"
            ! grep -q 'Deployment failed; restoring' "$case_dir/output.log"
        elif [[ $failure == origin:login || $failure == view:cache ]]; then
            ! grep -q '^supervisorctl restart ' "$case_dir/calls.log"
            grep -q 'Deployment failed; restoring' "$case_dir/output.log"
        else
            [[ $(grep -c '^supervisorctl restart ' "$case_dir/calls.log") == 1 ]]
            grep -q 'Deployment failed; restoring' "$case_dir/output.log"
        fi
    fi
    printf 'Deployment scenario passed: %s\n' "$failure"
done
