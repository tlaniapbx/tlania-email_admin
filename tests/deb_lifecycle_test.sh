#!/bin/bash
# shellcheck disable=SC2016  # check() evaluates its condition text later, in eval
# Installed state and dpkg lifecycle of the built tlania-email-admin (T15.4f; R4-R7, D25, D40;
# risk item 1: mail configuration, sasldb, mailboxes). Runs as root on the package that
# .github/ci/deb13.sh installed (with tlania-framework) and leaves it installed:
#   install: imapd.conf/cyrus.conf diverted, the cyrus-common copies byte-identical to their
#   conffile, Tlania settings applied, users, menus, email.db, record;
#   reinstall: idempotent (imapd.conf, cyrus.conf, master.cf byte-identical);
#   remove: menus gone; run-time crons deleted; mail configuration, sasldb entry, mailbox and
#   email.db kept; reinstall: "update", never "install";
#   purge: email.db and record gone, cyrus-common files given back unmodified, backups gone;
#   the sasldb entry, the mailbox and main.cf survive.
# Packages: $TLANIA_DEB_DIR. Fails, never skips, when unset or not root.
set -u
top=$(cd "$(dirname "$0")/.." && pwd)
pass=0; fail=0
ok()  { pass=$((pass + 1)); echo "PASS: $*"; }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }
finish() { echo "tests: pass=$pass fail=$fail"; [ "$fail" -eq 0 ]; exit $?; }

P=tlania-email-admin
[ "$(id -u)" = 0 ] || { bad "runs as root (listed in .github/ci/asroot)"; finish; }
[ -n "${TLANIA_DEB_DIR:-}" ] || { bad "TLANIA_DEB_DIR names the directory of the built packages"; finish; }
ver=$(dpkg-parsechangelog -l "$top/debian/changelog" -S Version 2>/dev/null)
deb=$TLANIA_DEB_DIR/${P}_${ver}_all.deb
[ -f "$deb" ] || { bad "built package ${P}_${ver}_all.deb in $TLANIA_DEB_DIR"; finish; }

STATE=/var/lib/tlania/modules; LOG=/var/log/tlania/module-sync.log
IMAPD=/etc/imapd.conf; CYRUS=/etc/cyrus.conf; SASLDB=/etc/sasldb2
SEED=/var/spool/cyrus/mail/w6-seed
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
status() { dpkg-query -W -f='${db:Status-Status}' "$P" 2>/dev/null; }
md5()    { md5sum < "$1" 2>/dev/null | cut -d' ' -f1; }
conffile_md5() { dpkg-query -W -f='${Conffiles}\n' cyrus-common | awk -v f="$1" '$1 == f { print $2 }'; }
menu()   { sqlite3 /var/www/db/menu.db "select count(*) from menu where id='$1'"; }
lines()  { wc -l < "$LOG"; }
in_group() { id -nG "$1" 2>/dev/null | tr ' ' '\n' | grep -qx "$2"; }
sasl_has() { sasldblistusers2 -f "$SASLDB" 2>/dev/null | grep -q "^alice@example.test:"; }

# tlania-menuremove deletes from acl_user_profile, a table of tlania-system (framework
# defect of T15.2): created as tlania-system does when it is not installed
if [ -z "$(sqlite3 /var/www/db/acl.db "select name from sqlite_master where name='acl_user_profile'")" ]; then
    runuser -u asterisk -- sqlite3 /var/www/db/acl.db "CREATE TABLE IF NOT EXISTS acl_profile_properties (id_profile INTEGER NOT NULL,
        property VARCHAR(32) NOT NULL, value VARCHAR(256), PRIMARY KEY (id_profile, property));
        CREATE TABLE IF NOT EXISTS acl_user_profile (id_profile INTEGER NOT NULL, id_user INTEGER NOT NULL,
        id_resource INTEGER NOT NULL, profile VARCHAR(32) NOT NULL, PRIMARY KEY (id_profile));"
fi

# --- installed state -----------------------------------------------------------------------
check "package installed" '[ "$(status)" = installed ]'
for f in "$IMAPD" "$CYRUS"; do
    check "$f diverted by $P" '[ "$(dpkg-divert --listpackage "$f")" = "$P" ]'
    check "$f.cyrus-common byte-identical to the cyrus-common conffile (R6)" '[ -n "$(conffile_md5 "$f")" ] && [ "$(md5 "$f.cyrus-common")" = "$(conffile_md5 "$f")" ]'
    check "$f exists (the copy this package edits)" '[ -f "$f" ] && [ ! -L "$f" ]'
done
check "imapd.conf: virtdomains and the sasldb of the platform" 'grep -qx "virtdomains: yes" "$IMAPD" && grep -qx "sasl_sasldb_path: $SASLDB" "$IMAPD"'
check "cyrus.conf: lmtpd listens where postfix delivers" 'grep -Eq "^[[:space:]]*lmtpunix[[:space:]].*listen=\"/run/cyrus/socket/lmtp\"" "$CYRUS"'
check "main.cf: virtual_transport to the Cyrus LMTP socket" '[ "$(postconf -h virtual_transport)" = lmtp:unix:/run/cyrus/socket/lmtp ]'
check "master.cf: authenticated submission on 587" 'grep -Eq "^submission[[:space:]]+inet" /etc/postfix/master.cf'
check "user spamfilter exists" 'getent passwd spamfilter >/dev/null'
check "postfix in groups mail and sasl" 'in_group postfix mail && in_group postfix sasl'
check "stats timer enabled (tlania-postfix-stats.timer)" 'systemctl is-enabled --quiet tlania-postfix-stats.timer || [ -L /etc/systemd/system/timers.target.wants/tlania-postfix-stats.timer ]'
check "menu email_admin present" '[ "$(menu email_admin)" = 1 ]'
check "email.db installed" '[ -f /var/www/db/email.db ]'
check "record = installed version" '[ "$(cat "$STATE/$P.version" 2>/dev/null)" = "$ver" ]'
check "webmail drop-in enabled" '[ -L /etc/apache2/conf-enabled/zz-tlania-webmail.conf ]'

# what the package leaves (FX-46): the sasldb closed and the dpkg statoverride sasl2-bin
# registered ("root sasl 660") agreeing with it, so no dpkg-statoverride --update reopens it
check "sasldb root:sasl 0640 (accounts not world-readable)" '[ "$(stat -c "%U:%G %a" "$SASLDB")" = "root:sasl 640" ]'
check "dpkg statoverride of the sasldb is root sasl 640" '[ "$(dpkg-statoverride --list "$SASLDB")" = "root sasl 640 $SASLDB" ]'

# seeds: a SASL account (password through stdin only) and a mailbox directory
echo 'Seed-Pass-1' | saslpasswd2 -p -c -f "$SASLDB" -u example.test alice
install -d -o cyrus -g mail "$SEED"; echo seed > "$SEED/1."; chown cyrus:mail "$SEED/1."
check "seed: sasldb entry alice@example.test" 'sasl_has'

# --- reinstall (configure with the old version: upgrade mode) -------------------------------
i1=$(md5 "$IMAPD"); c1=$(md5 "$CYRUS"); m1=$(md5 /etc/postfix/master.cf)
dpkg -i "$deb" > "$T/reinstall.log" 2>&1
check "reinstall succeeds" '[ "$(status)" = installed ]'
check "reinstall: imapd.conf, cyrus.conf and master.cf byte-identical (idempotent)" \
    '[ "$(md5 "$IMAPD")" = "$i1" ] && [ "$(md5 "$CYRUS")" = "$c1" ] && [ "$(md5 /etc/postfix/master.cf)" = "$m1" ]'
check "reinstall: no conffile prompt, cyrus-common copies still unmodified" '[ "$(md5 "$IMAPD.cyrus-common")" = "$(conffile_md5 "$IMAPD")" ]'

# --- remove ---------------------------------------------------------------------------------
echo "0 0 * * * root true" > /etc/cron.d/vacations
echo "0 0 * * * root true" > /etc/cron.d/checkSpamFolder.cron
runuser -u asterisk -- sqlite3 /var/www/db/email.db "create table if not exists w6_seed (v text); insert into w6_seed values ('keep');"
dpkg -r "$P" > "$T/remove.log" 2>&1
check "remove: package config-files" '[ "$(status)" = config-files ]'
check "remove: menu gone" '[ "$(menu email_admin)" = 0 ]'
check "remove: run-time crons deleted" '[ ! -e /etc/cron.d/vacations ] && [ ! -e /etc/cron.d/checkSpamFolder.cron ]'
check "remove: diversions and Cyrus configuration kept" '[ "$(dpkg-divert --listpackage "$IMAPD")" = "$P" ] && [ "$(md5 "$IMAPD")" = "$i1" ]'
check "remove: sasldb entry and mailbox kept" 'sasl_has && [ -f "$SEED/1." ]'
check "remove: email.db and its rows kept" '[ "$(sqlite3 /var/www/db/email.db "select v from w6_seed")" = keep ]'
n=$(lines)
dpkg -i "$deb" > "$T/again.log" 2>&1
check "reinstall after remove: update, never install" 'tail -n +$((n + 1)) "$LOG" | grep -q "$P update ok" && ! tail -n +$((n + 1)) "$LOG" | grep -q "$P install"'
check "reinstall after remove: menu back, email.db rows intact" '[ "$(menu email_admin)" = 1 ] && [ "$(sqlite3 /var/www/db/email.db "select v from w6_seed")" = keep ]'

# --- purge ----------------------------------------------------------------------------------
dpkg --purge "$P" > "$T/purge.log" 2>&1
rc=$?
check "purge exits 0" '[ "$rc" = 0 ] && [ -z "$(status)" ]'
check "purge: email.db and record gone" '[ ! -e /var/www/db/email.db ] && [ ! -e "$STATE/$P.version" ]'
for f in "$IMAPD" "$CYRUS"; do
    check "purge: $f given back to cyrus-common unmodified" \
        '[ -z "$(dpkg-divert --listpackage "$f")" ] && [ ! -e "$f.cyrus-common" ] && [ "$(md5 "$f")" = "$(conffile_md5 "$f")" ]'
done
check "purge: *.tlania-orig backups gone" '! ls /etc/imapd.conf.tlania-orig /etc/cyrus.conf.tlania-orig /etc/postfix/main.cf.tlania-orig 2>/dev/null | grep -q .'
check "purge: sasldb entry and mailbox survive" 'sasl_has && [ -f "$SEED/1." ]'
check "purge: Roundcube settings of tlania-webmail-config gone" '[ ! -e /etc/tlania/roundcube/config.inc.php ]'
check "purge: main.cf kept (Postfix data of the administrator)" '[ "$(postconf -h virtual_transport)" = lmtp:unix:/run/cyrus/socket/lmtp ]'

# --- fresh install, left installed ---------------------------------------------------------
n=$(lines)
dpkg -i "$deb" > "$T/fresh.log" 2>&1
check "fresh install after purge: install ok, diversions back" \
    '[ "$(status)" = installed ] && tail -n +$((n + 1)) "$LOG" | grep -q "$P install ok" && [ "$(dpkg-divert --listpackage "$IMAPD")" = "$P" ]'
check "tlania-module-sync --check exits 0 at the end" 'tlania-module-sync --check >/dev/null'
saslpasswd2 -d -f "$SASLDB" -u example.test alice 2>/dev/null
rm -rf "$SEED"
finish
