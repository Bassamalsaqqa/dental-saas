#!/usr/bin/env bash
# Usage: bash tests/standalone/WhatsAppStaffSql.sh /path/to/mariadb/prefix
set -eu
umask 077
base=$(realpath "${1:?Supply a MariaDB installation prefix}")
root=$(mktemp -d /dev/shm/wa-staff.XXXXXXXX)
socket=$root/mysql.sock
identity=$(stat -c '%d:%i:%u' "$root")
server=
retire_fixture() {
    if [[ -n $server ]]; then
        kill "$server" 2>/dev/null || true
        wait "$server" || true
    fi
    [[ $root == /dev/shm/wa-staff.???????? && -O $root && ! -L $root &&
       $(stat -c '%d:%i:%u' "$root") == "$identity" &&
       ! -e $socket && ! -e $root/server.pid ]] || { echo "Fixture retained for inspection" >&2; exit 1; }
    rm -r --one-file-system -- "$root"
}
trap retire_fixture EXIT
export LD_LIBRARY_PATH="$base/lib/x86_64-linux-gnu${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
"$base/bin/mariadb-install-db" --no-defaults --basedir="$base" --datadir="$root/data" \
    --auth-root-authentication-method=socket --skip-test-db --innodb-log-file-size=8M >"$root/install.log"
mkdir "$root/data/democa_dental_saas_test"
run_fixture() {
    local log="$root/$1.log"
    "$base/sbin/mariadbd" --no-defaults --basedir="$base" --datadir="$root/data" --skip-networking \
        --socket="$socket" --pid-file="$root/server.pid" --tmpdir="$root" --log-error="$log" \
        --innodb-log-file-size=8M --innodb-buffer-pool-size=32M &
    server=$!
    for attempt in {1..100}; do
        if [[ -S $socket ]] && grep -q 'ready for connections' "$log"; then
            php -d mysqli.default_socket="$socket" "$(dirname "$0")/WhatsAppStaffSql.php" "$root" "$server" "$1"
            return
        fi
        kill -0 "$server" || break
        sleep 0.1
    done
    cat "$log" >&2
    exit 1
}
run_fixture initial
[[ $(cat "$root/server.pid") == "$server" ]]
kill -TERM "$server"
wait "$server"
server=
[[ ! -e $socket && ! -e $root/server.pid && $(stat -c '%d:%i:%u' "$root") == "$identity" ]]
run_fixture restarted
