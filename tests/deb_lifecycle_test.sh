#!/bin/bash
# Tlania PBX
# Open Source IP Telephony and Unified Communications
# https://github.com/tlaniapbx
# Based on Issabel 5
#
# Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
#
# This program is free software; you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation; either version 2 of the License, or
# (at your option) any later version.
#
# This program is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
# SPDX-License-Identifier: GPL-2.0-or-later
# shellcheck disable=SC2016  # check() evaluates its condition text later, in eval
# Installed state and dpkg lifecycle of the built tlania-email-admin (T15.4f; R4-R7, D25, D40;
# risk item 1: mail configuration, sasldb, mailboxes). Runs as root on the package that
# .github/ci/deb13.sh installed (with tlania-framework) and leaves it installed:
#   install: imapd.conf/cyrus.conf diverted, the cyrus-common copies byte-identical to their
#   conffile, Tlania settings applied, users, menus, email.db, record;
#   upgrade old -> new: a message delivered over LMTP to a Cyrus mailbox is read over IMAP
#   before and after the upgrade (Cyrus restarted on the new configuration);
#   reinstall: idempotent (imapd.conf, cyrus.conf, master.cf byte-identical);
#   remove: menus gone; run-time crons deleted; mail configuration, sasldb entry, mailbox and
#   email.db kept; reinstall: "update", never "install";
#   purge: email.db and record gone, cyrus-common files given back unmodified, backups gone;
#   the fail2ban jail tlania-webmail-config wrote gone, one an administrator replaced kept
#   (FX-80: also one whose first line only contains the marker); the webmail logs
#   /var/log/tlania-webmail kept on remove, gone on purge (FX-88); the webmail temp directory
#   /var/lib/tlania-webmail/temp written by asterisk, cleaned by www-data, gone on purge (FX-89);
#   the sasldb entry, the mailbox and main.cf survive.
# Packages: $TLANIA_DEB_DIR. Fails, never skips, when unset or not root.
set -u
top=$(cd "$(dirname "$0")/.." && pwd)
pass=0; fail=0
ok()  { pass=$((pass + 1)); echo "PASS: $*"; }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }
check() { if eval "$2"; then ok "$1"; else bad "$1"; return 1; fi; }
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

# The root jobs (crons of spamconfig/vacationconfig) never create a missing email.db
# (an empty root-owned file in asterisk's /var/www/db, the sampler race of tlania-framework
# 5.0.0.53); the statistics job runs as the unit user (asterisk + systemd-journal, adm)
EDB=/var/www/db/email.db
edb_owner=$(stat -c %U:%G "$EDB")
mv "$EDB" "$T/email.db.keep"
for job in postfix_stats.php "deleteSpam.php 7" disable_vacations.php; do
    # shellcheck disable=SC2086  # "deleteSpam.php 7": the script and its argument
    /usr/bin/php -q /usr/share/tlania/email/$job > "$T/nocreate.out" 2>&1; rc=$?
    check "no-create: $job as root, email.db missing: exit != 0, nothing created" '[ "$rc" -ne 0 ] && [ ! -e "$EDB" ]'
done
/usr/bin/php -q /usr/share/tlania/email/disable_vacations.php > "$T/nocreate.out" 2>&1
check "no-create: disable_vacations as root names the missing database" 'grep -q "$EDB is missing or empty" "$T/nocreate.out" && [ ! -e "$EDB" ]'
: > "$EDB"
/usr/bin/php -q /usr/share/tlania/email/disable_vacations.php > "$T/nocreate.out" 2>&1; rc=$?
check "no-create: a 0-byte email.db is refused and left empty" '[ "$rc" -ne 0 ] && [ ! -s "$EDB" ] && grep -q "is missing or empty" "$T/nocreate.out"'
rm -f "$EDB"; mv "$T/email.db.keep" "$EDB"
# The installed statistics unit itself: started with systemctl when systemd runs (the lab
# images); in the CI container (no systemd) its User, Group, SupplementaryGroups,
# ConditionFileNotEmpty, NoNewPrivileges, CapabilityBoundingSet and ExecStart are read from
# the installed unit and applied with setpriv (the mount and socket sandboxing needs systemd).
UNIT=tlania-postfix-stats.service; UNITF=/usr/lib/systemd/system/$UNIT
ukey() { sed -n "s/^$1=//p" "$UNITF" | tail -1; }
run_unit() { # -> $T/unit.out; prints "success", "skipped" (condition) or "failed <detail>"
    if [ -d /run/systemd/system ]; then
        systemctl reset-failed "$UNIT" 2>/dev/null
        systemctl start "$UNIT" > "$T/unit.out" 2>&1
        local res cond state
        res=$(systemctl show -P Result "$UNIT"); cond=$(systemctl show -P ConditionResult "$UNIT")
        state=$(systemctl show -P ActiveState "$UNIT")
        journalctl -u "$UNIT" -n 20 --no-pager >> "$T/unit.out" 2>&1
        if [ "$cond" = no ] && [ "$state" != failed ]; then echo skipped
        elif [ "$res" = success ] && [ "$state" != failed ]; then echo success
        else echo "failed result=$res state=$state"; fi
        return
    fi
    local cond; cond=$(ukey ConditionFileNotEmpty)
    if [ -n "$cond" ] && [ ! -s "$cond" ]; then : > "$T/unit.out"; echo skipped; return; fi
    local caps=""; grep -qx 'CapabilityBoundingSet=' "$UNITF" && caps="--bounding-set=-all --inh-caps=-all"
    local nnp=""; [ "$(ukey NoNewPrivileges)" = yes ] && nnp=--no-new-privs
    # shellcheck disable=SC2046,SC2086  # ExecStart and the options are word lists
    if setpriv --reuid="$(ukey User)" --regid="$(ukey Group)" --groups="$(ukey SupplementaryGroups | tr ' ' ,)" \
        $nnp $caps -- $(ukey ExecStart) > "$T/unit.out" 2>&1; then echo success; else echo "failed rc=$?"; fi
}
check "unit: runs as asterisk, journal through systemd-journal only (no adm)" \
    '[ "$(ukey User)" = asterisk ] && [ "$(ukey Group)" = asterisk ] && [ "$(ukey SupplementaryGroups)" = systemd-journal ] && getent group systemd-journal >/dev/null'
mv "$EDB" "$T/email.db.keep"
r=$(run_unit)
check "unit: email.db missing: skipped by its condition, not failed ($r)" '[ "$r" = skipped ] && [ ! -e "$EDB" ]'
mv "$T/email.db.keep" "$EDB"
runuser -u asterisk -- sqlite3 "$EDB" "delete from statistics where type = 0"
r=$(run_unit)
check "unit: email.db present: the job succeeds ($r; $(head -c 300 "$T/unit.out"))" '[ "$r" = success ]'
check "unit: the job stores the hourly row (type 0)" '[ "$(sqlite3 "$EDB" "select count(*) from statistics where type = 0")" -ge 1 ]'
check "unit: email.db keeps its owner ($edb_owner)" '[ "$(stat -c %U:%G "$EDB")" = "$edb_owner" ] && [ ! -e "$EDB-journal" ]'
check "record = installed version" '[ "$(cat "$STATE/$P.version" 2>/dev/null)" = "$ver" ]'
check "webmail drop-in enabled" '[ -L /etc/apache2/conf-enabled/zz-tlania-webmail.conf ]'
# FX-88: the Roundcube log directory the PHP pool user (asterisk) writes, from the tmpfiles.d
# entry of the package; errors.log appendable by the www-data Roundcube jobs too
check "FX-88 /var/log/tlania-webmail asterisk:www-data 2770" '[ "$(stat -c "%U:%G %a" /var/log/tlania-webmail)" = "asterisk:www-data 2770" ]'
check "FX-88 errors.log asterisk:www-data 0660" '[ "$(stat -c "%U:%G %a" /var/log/tlania-webmail/errors.log)" = "asterisk:www-data 660" ]'
check "FX-88 logrotate file valid (logrotate -d)" 'logrotate -d /etc/logrotate.d/tlania-webmail >/dev/null 2>&1'
# FX-89: Roundcube's temp_dir (attachment uploads) the PHP pool user writes, from the tmpfiles.d
# entry; the www-data Roundcube job roundcube-gc deletes old files there
TMPD=/var/lib/tlania-webmail/temp
check "FX-89 /var/lib/tlania-webmail root:root 755" '[ "$(stat -c "%U:%G %a" /var/lib/tlania-webmail)" = "root:root 755" ]'
check "FX-89 $TMPD asterisk:www-data 2770" '[ "$(stat -c "%U:%G %a" $TMPD)" = "asterisk:www-data 2770" ]'
check "FX-89 the pool user asterisk creates a file in $TMPD" 'runuser -u asterisk -- sh -c ": > $TMPD/rcmAttmnt-fx89" && [ "$(stat -c %G $TMPD/rcmAttmnt-fx89)" = www-data ]'
check "FX-89 www-data (roundcube-gc) deletes it" 'runuser -u www-data -- rm -f $TMPD/rcmAttmnt-fx89 && [ ! -e $TMPD/rcmAttmnt-fx89 ]'
check "FX-89 the distribution /var/lib/roundcube/temp is left as it is" '[ ! -e /var/lib/roundcube/temp ] || [ "$(stat -c "%U:%G" /var/lib/roundcube/temp)" != asterisk:www-data ]'

# what the package leaves (FX-46): the sasldb closed and the dpkg statoverride sasl2-bin
# registered ("root sasl 660") agreeing with it, so no dpkg-statoverride --update reopens it
check "sasldb root:sasl 0640 (accounts not world-readable)" '[ "$(stat -c "%U:%G %a" "$SASLDB")" = "root:sasl 640" ]'
check "dpkg statoverride of the sasldb is root sasl 640" '[ "$(dpkg-statoverride --list "$SASLDB")" = "root sasl 640 $SASLDB" ]'

# seeds: a SASL account (password through stdin only) and a mailbox directory
echo 'Seed-Pass-1' | saslpasswd2 -p -c -f "$SASLDB" -u example.test alice
install -d -o cyrus -g mail "$SEED"; echo seed > "$SEED/1."; chown cyrus:mail "$SEED/1."
check "seed: sasldb entry alice@example.test" 'sasl_has'

# --- mail across an upgrade (old -> new) ----------------------------------------------------
# A message delivered over LMTP (the Postfix virtual_transport) to a real Cyrus mailbox is
# read over IMAP with the user's sasldb password before and after the upgrade. The "old"
# package is the built one repacked with a lower version, so dpkg runs the real upgrade
# path (preinst upgrade, old prerm upgrade, postinst configure <old>). Cyrus is started here
# when nothing listens on 143 (no systemd in the CI container) and restarted after the
# upgrade, so the read goes through the configuration the new package left.
old=$T/old; dpkg-deb -R "$deb" "$old"
sed -i "s/^Version: .*/Version: ${ver}~w6old/" "$old/DEBIAN/control"
dpkg-deb -b "$old" "$T/old.deb" > /dev/null 2>&1
ADMPW=w6-$$-$RANDOM$RANDOM; CYRPID=$T/cyrmaster.pid
# a mail user of its own per run (a re-run never meets a mailbox left by an earlier one)
MUSER=w6m$$r$RANDOM; MUSERPW=w6-$RANDOM$RANDOM-u; MBOX=user/$MUSER@example.test
imap_up() { python3 -c 'import socket; socket.create_connection(("127.0.0.1", 143), 2).close()' 2>/dev/null; }
cyrus_start() {
    install -d -o cyrus -g mail /run/cyrus /run/cyrus/socket
    /usr/sbin/cyrmaster -d -p "$CYRPID" < /dev/null > /dev/null 2>&1
    for _ in $(seq 1 30); do imap_up && [ -S /run/cyrus/socket/lmtp ] && return 0; sleep 1; done; return 1
}
cyrus_stop() {
    [ -f "$CYRPID" ] || return 0
    kill "$(cat "$CYRPID")" 2> /dev/null
    for _ in $(seq 1 30); do imap_up || break; sleep 1; done; rm -f "$CYRPID"
}
cyrus_restart() {
    if [ -f "$CYRPID" ]; then cyrus_stop; cyrus_start; else systemctl restart cyrus-imapd; fi
    for _ in $(seq 1 30); do imap_up && return 0; sleep 1; done; return 1
}
trap 'cyrus_stop; rm -rf "$T"' EXIT
mailpy() { # <action>: admin-create | deliver | read | admin-delete (passwords through the environment)
    ADMPW=$ADMPW USERPW=$MUSERPW MUSER=$MUSER@example.test MBOX=$MBOX timeout 60 python3 - "$1" <<'PY'
import imaplib, os, smtplib, sys
act, mbox, user = sys.argv[1], os.environ["MBOX"], os.environ["MUSER"]
if act in ("admin-create", "admin-delete"):
    a = imaplib.IMAP4("127.0.0.1", 143)
    a.login("cyrus", os.environ["ADMPW"])
    if act == "admin-create":
        typ, _ = a.create(mbox)
    else:
        a.setacl(mbox, "cyrus", "lrswipkxtecda"); typ, _ = a.delete(mbox)
    sys.exit(0 if typ == "OK" else 1)
if act == "deliver":
    msg = ("From: w6@example.test\r\nTo: " + user + "\r\nSubject: w6 lifecycle\r\n"
           "Message-ID: <w6-upgrade@example.test>\r\n\r\nw6-body-token\r\n")
    l = smtplib.LMTP("/run/cyrus/socket/lmtp")
    refused = l.sendmail("w6@example.test", [user], msg); l.quit()
    sys.exit(1 if refused else 0)
u = imaplib.IMAP4("127.0.0.1", 143)
u.login(user, os.environ["USERPW"])
u.select("INBOX", readonly=True)
typ, d = u.search(None, "HEADER", "Message-ID", "<w6-upgrade@example.test>")
ids = d[0].split() if typ == "OK" and d and d[0] else []
if not ids:
    sys.exit(1)
typ, d = u.fetch(ids[0], "(BODY.PEEK[TEXT])")
sys.exit(0 if typ == "OK" and b"w6-body-token" in d[0][1] else 1)
PY
}
dpkg -i "$T/old.deb" > "$T/old.log" 2>&1
check "old package ${ver}~w6old installed (built package repacked with a lower version)" \
    '[ "$(status)" = installed ] && [ "$(dpkg-query -W -f="\${Version}" "$P")" = "${ver}~w6old" ]'
started=no
if ! imap_up; then cyrus_start && started=yes; fi
check "Cyrus answers IMAP on 143 and LMTP on /run/cyrus/socket/lmtp (started here: $started)" 'imap_up && [ -S /run/cyrus/socket/lmtp ]'
# a temporary password for the Cyrus admin; an existing admin account is never overwritten
if sasldblistusers2 -f "$SASLDB" 2> /dev/null | grep -q "^cyrus@example.com:"; then
    bad "no Cyrus admin account cyrus@example.com before this test (a test host)"
else
    echo "$ADMPW" | saslpasswd2 -p -c -f "$SASLDB" -u example.com cyrus && adm_ours=yes
fi
echo "$MUSERPW" | saslpasswd2 -p -c -f "$SASLDB" -u example.test "$MUSER"
check "old: admin cyrus creates the mailbox $MBOX" 'mailpy admin-create'
check "old: message delivered over LMTP to $MUSER@example.test" 'mailpy deliver'
check "old: $MUSER reads the message over IMAP (sasldb password)" 'mailpy read'
dpkg -i "$deb" > "$T/upgrade.log" 2>&1
check "upgrade ${ver}~w6old -> $ver succeeds" '[ "$(status)" = installed ] && [ "$(dpkg-query -W -f="\${Version}" "$P")" = "$ver" ]'
check "upgrade: Cyrus restarted with the new package's configuration" 'cyrus_restart'
check "upgrade: $MUSER still reads the message over IMAP" 'mailpy read'
check "upgrade: sasldb entries kept (alice@example.test, $MUSER@example.test)" 'sasl_has && sasldblistusers2 -f "$SASLDB" | grep -q "^$MUSER@example.test:"'
mailpy admin-delete || echo "note: could not delete $MBOX"
[ "${adm_ours:-}" = yes ] && saslpasswd2 -d -f "$SASLDB" -u example.com cyrus 2> /dev/null
saslpasswd2 -d -f "$SASLDB" -u example.test "$MUSER" 2> /dev/null
[ "$started" = yes ] && cyrus_stop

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
check "FX-88 remove: webmail logs kept" '[ -d /var/log/tlania-webmail ]'
check "FX-89 remove: webmail temp directory kept" '[ -d /var/lib/tlania-webmail/temp ]'
n=$(lines)
dpkg -i "$deb" > "$T/again.log" 2>&1
check "reinstall after remove: update, never install" 'tail -n +$((n + 1)) "$LOG" | grep -q "$P update ok" && ! tail -n +$((n + 1)) "$LOG" | grep -q "$P install"'
check "reinstall after remove: menu back, email.db rows intact" '[ "$(menu email_admin)" = 1 ] && [ "$(sqlite3 /var/www/db/email.db "select v from w6_seed")" = keep ]'

# --- purge ----------------------------------------------------------------------------------
# FX-78: the fail2ban jail tlania-webmail-config writes at run time. Here an administrator
# replaced it (no marker line): purge keeps it and says so.
JAIL=/etc/fail2ban/jail.d/tlania-webmail.conf
JAIL_MARK=$(grep -m1 -o '^# Tlania webmail: written by tlania-webmail-config.*' /usr/lib/tlania-email/tlania-webmail-config)
install -d /etc/fail2ban/jail.d
printf '[roundcube-auth]\nenabled = 1\nmaxretry = 3\n' > "$JAIL"
dpkg --purge "$P" > "$T/purge.log" 2>&1
rc=$?
check "purge exits 0" '[ "$rc" = 0 ] && [ -z "$(status)" ]' || { echo "purge rc=$rc status=$(status)"; tail -30 "$T/purge.log"; }
check "purge: email.db and record gone" '[ ! -e /var/www/db/email.db ] && [ ! -e "$STATE/$P.version" ]'
for f in "$IMAPD" "$CYRUS"; do
    check "purge: $f given back to cyrus-common unmodified" \
        '[ -z "$(dpkg-divert --listpackage "$f")" ] && [ ! -e "$f.cyrus-common" ] && [ "$(md5 "$f")" = "$(conffile_md5 "$f")" ]'
done
check "purge: *.tlania-orig backups gone" '! ls /etc/imapd.conf.tlania-orig /etc/cyrus.conf.tlania-orig /etc/postfix/main.cf.tlania-orig 2>/dev/null | grep -q .'
check "purge: sasldb entry and mailbox survive" 'sasl_has && [ -f "$SEED/1." ]'
check "purge: Roundcube settings of tlania-webmail-config gone" '[ ! -e /etc/tlania/roundcube/config.inc.php ]'
check "FX-88 purge: webmail log directory gone" '[ ! -e /var/log/tlania-webmail ]'
check "FX-89 purge: /var/lib/tlania-webmail gone" '[ ! -e /var/lib/tlania-webmail ]'
check "purge: main.cf kept (Postfix data of the administrator)" '[ "$(postconf -h virtual_transport)" = lmtp:unix:/run/cyrus/socket/lmtp ]'
check "purge: a fail2ban jail changed by the administrator (no marker) is kept and reported" \
    '[ "$(cat "$JAIL")" = "$(printf "[roundcube-auth]\nenabled = 1\nmaxretry = 3")" ] && grep -qF "$JAIL" "$T/purge.log"'
rm -f "$JAIL"

# --- fresh install, left installed ---------------------------------------------------------
n=$(lines)
dpkg -i "$deb" > "$T/fresh.log" 2>&1
check "fresh install after purge: install ok, diversions back" \
    '[ "$(status)" = installed ] && tail -n +$((n + 1)) "$LOG" | grep -q "$P install ok" && [ "$(dpkg-divert --listpackage "$IMAPD")" = "$P" ]'
# FX-78: the jail as tlania-webmail-config writes it (marker line first) goes with purge
check "generator writes the jail marker line" '[ -n "$JAIL_MARK" ]'
printf '%s\n[roundcube-auth]\nenabled = 1\n' "$JAIL_MARK" > "$JAIL"
dpkg --purge "$P" > "$T/purge2.log" 2>&1
check "purge: the fail2ban jail written by tlania-webmail-config is removed" '[ -z "$(status)" ] && [ ! -e "$JAIL" ] && [ ! -L "$JAIL" ]'
n=$(lines)
dpkg -i "$deb" > "$T/fresh2.log" 2>&1
check "install after the second purge: install ok" '[ "$(status)" = installed ] && tail -n +$((n + 1)) "$LOG" | grep -q "$P install ok"'
# FX-80: the marker is the whole first line: the postrm's line is the generator's, and a first
# line that only contains it (here after a prefix) is a jail changed by hand: kept
check "postrm compares the jail with the generator's marker line" \
    'grep -qxF "JAIL_MARKER='"'"'$JAIL_MARK'"'"'" /var/lib/dpkg/info/$P.postrm'
printf '# copy of: %s\n[roundcube-auth]\nenabled = 1\n' "$JAIL_MARK" > "$JAIL"
cp "$JAIL" "$T/jail.prefixed"
dpkg --purge "$P" > "$T/purge3.log" 2>&1
check "purge: a jail whose first line has the marker after a prefix is kept and reported" \
    '[ -z "$(status)" ] && cmp -s "$JAIL" "$T/jail.prefixed" && grep -qF "$JAIL was changed by hand: kept" "$T/purge3.log"'
rm -f "$JAIL"
n=$(lines)
dpkg -i "$deb" > "$T/fresh3.log" 2>&1
check "install after the third purge: install ok" '[ "$(status)" = installed ] && tail -n +$((n + 1)) "$LOG" | grep -q "$P install ok"'
check "tlania-module-sync --check exits 0 at the end" 'tlania-module-sync --check >/dev/null'
saslpasswd2 -d -f "$SASLDB" -u example.test alice 2>/dev/null
rm -rf "$SEED"
finish
