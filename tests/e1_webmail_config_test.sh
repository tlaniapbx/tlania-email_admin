#!/bin/bash
# issabel-webmail-config (Roundcube as the Issabel webmail) against a fake
# Roundcube tree, a fake mariadb client and fake usermod/systemctl.
# Run: bash tests/e1_webmail_config_test.sh   (exit 1 on any failure)
REPO=$(cd "$(dirname "$0")/.." && pwd)
SCRIPT=$REPO/setup/usr/lib/issabel-email/issabel-webmail-config
pass() { echo "PASS: $*"; }
fails=0
fail() { echo "FAIL: $*"; fails=$((fails + 1)); }
check() { local d=$1; shift; if "$@" >/dev/null 2>&1; then pass "$d"; else fail "$d"; fi; }

S=$(mktemp -d); trap 'rm -rf "$S"' EXIT
mkdir -p "$S/rc/SQL" "$S/rc/bin" "$S/etc" "$S/spool" "$S/bin" "$S/f2b/action.d" "$S/f2b/filter.d" "$S/f2b/jail.d" "$S/rclog"
touch "$S/f2b/action.d/nftables-issabel.conf" "$S/f2b/filter.d/roundcube-auth.conf"
echo '<?php' > "$S/rc/index.php"
echo 'CREATE TABLE users (user_id int);' > "$S/rc/SQL/mysql.initial.sql"
printf '#!/bin/bash\necho "$*" >> %q\n' "$S/updatedb.log" > "$S/rc/bin/updatedb.sh"; chmod +x "$S/rc/bin/updatedb.sh"
# distribution sample
cat > "$S/etc/config.inc.php" <<'EOF'
<?php
$config = [];
$config['db_dsnw'] = 'mysql://roundcube:pass@localhost/roundcubemail';
$config['imap_host'] = 'localhost:143';
EOF
printf 'mysqlrootpwd=R00t-pw\ncyrususerpwd=x\n' > "$S/issabel.conf"
# fake mariadb: logs argv, MYSQL_PWD and stdin; $S/db_up controls reachability,
# $S/has_users whether the schema exists
cat > "$S/bin/mariadb" <<EOF
#!/bin/bash
[ -f "$S/db_up" ] || exit 1
echo "ARGS: \$* PWD=\$MYSQL_PWD" >> "$S/mariadb.log"
case "\$*" in *"SHOW TABLES"*) [ -f "$S/has_users" ] && echo users; exit 0;; *"SELECT 1"*) echo 1; exit 0;; esac
cat >> "$S/mariadb.log"
EOF
printf '#!/bin/bash\necho "usermod $*" >> %q\n' "$S/calls.log" > "$S/bin/usermod"
printf '#!/bin/bash\necho "systemctl $*" >> %q\n' "$S/calls.log" > "$S/bin/systemctl"
chmod +x "$S/bin/"*
run() { RC_DIR=$S/rc RC_ETC=$S/etc ISSABEL_CONF=$S/issabel.conf MARIADB=$S/bin/mariadb SPOOL_DIR=$S/spool \
        USERMOD=$S/bin/usermod SYSTEMCTL=$S/bin/systemctl F2B_ETC=$S/f2b RC_LOG=$S/rclog ISSABEL_WEBMAIL_USER=nosuchuser-webmail bash "$SCRIPT" "$@"; }
C=$S/etc/config.inc.php

# 1. MariaDB down (image build): config written, database queued for firstboot
out=$(run 2>&1); rc=$?
check "MariaDB down: exit 0 ($out)" test $rc -eq 0
check "config written over the distribution sample" grep -q 'Issabel webmail: written by issabel-webmail-config' "$C"
pw=$(sed -n "s|^\$config\['db_dsnw'\] = 'mysql://roundcube:\([0-9a-f]\{32\}\)@localhost/roundcubedb';$|\1|p" "$C")
check "DSN: roundcube user, random 32-hex password, database roundcubedb" test -n "$pw"
check "IMAP is the local Cyrus" grep -qx "\$config\['imap_host'\] = 'localhost:143';" "$C"
check "SMTP is the local Postfix without AUTH" grep -qx "\$config\['smtp_user'\] = '';" "$C"
check "des_key is 24 random characters" grep -qE "^\\\$config\['des_key'\] = '[A-Za-z0-9]{24}';$" "$C"
check "config mode 0640" test "$(stat -c %a "$C")" = 640
check "PHP validity of the config" php -l "$C"
check "firstboot job queued" test -x "$S/spool/roundcubedb_webmail.sh" -o -f "$S/spool/roundcubedb_webmail.sh"
check "firstboot job runs this script" grep -q "issabel-webmail-config" "$S/spool/roundcubedb_webmail.sh"
check "failed logins logged for fail2ban (log_logins)" grep -qx "\$config\['log_logins'\] = true;" "$C"
J=$S/f2b/jail.d/issabel-webmail.conf
check "fail2ban jail roundcube-auth installed" grep -qx '\[roundcube-auth\]' "$J"
check "jail bans through the Issabel firewall" grep -qx 'banaction = nftables-issabel' "$J"
check "jail reads the Roundcube login log" grep -qx "logpath = $S/rclog/userlogins.log" "$J"
check "jail enabled, 5 retries, localhost ignored" sh -c "grep -qx 'enabled = 1' '$J' && grep -qx 'maxretry = 5' '$J' && grep -qx 'ignoreip = 127.0.0.1 ::1' '$J'"
check "login log exists before fail2ban reads it" test -f "$S/rclog/userlogins.log"
check "fail2ban reloaded" grep -q "systemctl try-reload-or-restart fail2ban.service" "$S/calls.log"
check "web user joins the apache group" grep -q "usermod -a -G apache nosuchuser-webmail" "$S/calls.log"

# 2. MariaDB up, no schema: database, user (same password), schema; job removed
touch "$S/db_up"; : > "$S/mariadb.log"
out=$(run 2>&1); rc=$?
check "MariaDB up: exit 0 ($out)" test $rc -eq 0
check "password kept across runs" grep -q "mysql://roundcube:$pw@localhost/roundcubedb" "$C"
check "root password from issabel.conf, via MYSQL_PWD" grep -q "PWD=R00t-pw" "$S/mariadb.log"
check "root password never in argv" sh -c "! grep -E 'ARGS: .*R00t-pw.* PWD=' '$S/mariadb.log' | grep -q -- '-pR00t'"
check "database password never in argv" sh -c "! grep '^ARGS:' '$S/mariadb.log' | grep -q '$pw'"
check "creates roundcubedb utf8mb4" grep -q "CREATE DATABASE IF NOT EXISTS roundcubedb CHARACTER SET utf8mb4" "$S/mariadb.log"
check "creates/updates roundcube@localhost with the config password" grep -q "ALTER USER 'roundcube'@'localhost' IDENTIFIED BY '$pw';" "$S/mariadb.log"
check "grants only roundcubedb" grep -q "GRANT ALL PRIVILEGES ON roundcubedb.\* TO 'roundcube'@'localhost';" "$S/mariadb.log"
check "initial schema loaded into roundcubedb" grep -q "CREATE TABLE users" "$S/mariadb.log"
check "firstboot job removed" test ! -e "$S/spool/roundcubedb_webmail.sh"

# 3. schema present: upgraded with updatedb.sh, not reloaded
touch "$S/has_users"; : > "$S/mariadb.log"
run >/dev/null 2>&1
check "existing schema: updatedb.sh runs" grep -q -- "--package=roundcube" "$S/updatedb.log"
check "existing schema: initial SQL not loaded again" sh -c "! grep -q 'CREATE TABLE users' '$S/mariadb.log'"

# 4. a hand-made config is left alone
printf '<?php\n$config["db_dsnw"] = "mysql://me:secret@db/rc";\n' > "$C"
run >/dev/null 2>&1
check "hand-made config untouched" grep -q 'mysql://me:secret@db/rc' "$C"
# a customized config (marker removed, as its header allows) keeps working:
# the roundcube database user and its password are not touched (review finding)
printf '<?php\n$config["db_dsnw"] = "mysql://roundcube:%s@localhost/roundcubedb";\n' "$pw" > "$C"; : > "$S/mariadb.log"
run >/dev/null 2>&1
check "customized config: database user password not changed" sh -c "! grep -q 'ALTER USER' '$S/mariadb.log'"
check "customized config: file untouched" grep -q "roundcube:$pw@localhost" "$C"

# 5. without the Issabel firewall action no jail is written (fail2ban would fail it)
rm -f "$S/f2b/jail.d/issabel-webmail.conf" "$S/f2b/action.d/nftables-issabel.conf"
run >/dev/null 2>&1
check "no nftables-issabel action: no jail" test ! -e "$S/f2b/jail.d/issabel-webmail.conf"

# 6. without roundcubemail: nothing happens
rm "$S/rc/index.php"; : > "$S/calls.log"
out=$(run 2>&1); rc=$?
check "roundcubemail absent: exit 0, nothing done ($out)" sh -c "[ $rc -eq 0 ] && [ ! -s '$S/calls.log' ]"

echo
if [ $fails -gt 0 ]; then echo "$fails check(s) failed"; exit 1; fi
echo "all checks passed"
