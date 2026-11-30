#!/usr/bin/env bash
# Runs MysqlCheckTest.php on a new MySQL server of its own: 127.0.0.1 only, a free port, its data
# in the ignored storage/framework/testing. It stops that server and deletes that folder at the
# end. It reads no MySQL settings file and connects to no other server.
set -u
cd "$(dirname "$0")/../../.." || exit 1
PORT=3397
BIN="/c/Program Files/MySQL/MySQL Server 8.0/bin"
PHP="$HOME/.config/herd/bin/php84/php.exe"
WORK="$(pwd -W)/storage/framework/testing"
DATA="$WORK/mysql010"

if netstat -ano | grep -E "[:.]$PORT +.*LISTENING" >/dev/null; then echo "port $PORT is in use"; exit 1; fi
if [ -e "$DATA" ]; then echo "$DATA already exists"; exit 1; fi

"$BIN/mysqld.exe" --no-defaults --initialize-insecure --datadir="$DATA" --console >"$WORK/mysql010-init.log" 2>&1 || { cat "$WORK/mysql010-init.log"; rm -rf "$DATA"; exit 1; }
"$BIN/mysqld.exe" --no-defaults --datadir="$DATA" --port=$PORT --bind-address=127.0.0.1 --mysqlx=OFF --skip-log-bin \
    --innodb-buffer-pool-size=64M --innodb-redo-log-capacity=32M --console >"$WORK/mysql010-server.log" 2>&1 &
SERVER=$!

cleanup() {
    "$BIN/mysqladmin.exe" --no-defaults --protocol=TCP -h127.0.0.1 -P$PORT -uroot shutdown 2>/dev/null
    wait $SERVER 2>/dev/null
    if netstat -ano | grep -E "[:.]$PORT +.*LISTENING" >/dev/null; then echo "PORT $PORT IS STILL OPEN"; else echo "port $PORT closed"; fi
    rm -rf "$DATA" && [ ! -e "$DATA" ] && echo "data folder deleted"
}
trap cleanup EXIT

for _ in $(seq 1 60); do
    grep -q "ready for connections" "$WORK/mysql010-server.log" && break
    kill -0 $SERVER 2>/dev/null || { cat "$WORK/mysql010-server.log"; exit 1; }
    sleep 1
done
"$BIN/mysql.exe" --no-defaults --protocol=TCP -h127.0.0.1 -P$PORT -uroot -e "CREATE DATABASE likha010 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" || exit 1

# The payroll service of the live version, under its own name and with the lookup it used.
git show 66a7bd1:app/Services/PayrollService.php \
    | sed -e 's/^class PayrollService$/class PayrollServiceAt66a7bd1/' \
          -e 's/PayrollAdjustment::findFor(/self::findFor(/' >"$WORK/PayrollServiceAt66a7bd1.php"
"$PHP" -r '
    $f = $argv[1]; $s = rtrim(file_get_contents($f)); $s = substr($s, 0, strrpos($s, "}"));
    $s .= "    private static function findFor(int \$id, string \$from, string \$to) { return PayrollAdjustment::where(\"employee_id\", \$id)->whereDate(\"cutoff_start\", \$from)->whereDate(\"cutoff_end\", \$to)->first(); }\n}\n";
    file_put_contents($f, $s);' "$WORK/PayrollServiceAt66a7bd1.php"

THROWAWAY_PORT=$PORT OLD_SERVICE="$WORK/PayrollServiceAt66a7bd1.php" \
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=$PORT DB_DATABASE=likha010 DB_USERNAME=root DB_PASSWORD= \
    "$PHP" -d memory_limit=1G vendor/bin/phpunit docs/specs/010-evidence/MysqlCheckTest.php
STATUS=$?
du -sm "$DATA" | awk '{print "data folder: " $1 " MB"}'
rm -f "$WORK/PayrollServiceAt66a7bd1.php"
exit $STATUS
