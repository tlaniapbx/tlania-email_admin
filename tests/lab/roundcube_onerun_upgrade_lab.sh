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
# Lab check (not run by CI: the name matches none of its test patterns; it needs root, apt access
# to the Debian 13 archives, a running MariaDB and it purges and reinstalls Roundcube).
# RC-UPG B1: a fresh install of Roundcube and tlania-email-admin in ONE apt run (the netinstall
# path, manual installs) with roundcube/dbconfig-install false and MariaDB running, then a Debian
# update of roundcube-core, must succeed. In that run apt configures tlania-email-admin before
# roundcube-core; the config script of roundcube-core (dbconfig-common) had set
# roundcube/internal/skip-preseed true, so its first postinst took the empty debconf answers over
# /etc/dbconfig-common/roundcube.conf and wrote dbc_dbtype='' back, and the next update failed
# with "Unsupported database driver:".
#
# Usage (as root, in a disposable Debian 13 system or container such as tlania/pbx:deb13 with
# systemd, e.g. docker run -d --privileged tlania/pbx:deb13, then docker exec):
#   TLANIA_LAB_DESTRUCTIVE=1 bash tests/lab/roundcube_onerun_upgrade_lab.sh /path/tlania-email-admin_<ver>_all.deb
# Versions: RC_OLD (default 1.6.20+dfsg-0+deb13u1, trixie) and RC_NEW (default
# 1.6.22+dfsg-0+deb13u1, trixie-security). Exit 0 when every check passes.
set -u
export DEBIAN_FRONTEND=noninteractive
pass=0; fail=0
ok()  { pass=$((pass + 1)); echo "PASS: $*"; }
bad() { fail=$((fail + 1)); echo "FAIL: $*"; }
finish() { echo "lab: pass=$pass fail=$fail"; [ "$fail" -eq 0 ]; exit $?; }
deb=${1:-}
OLD=${RC_OLD:-1.6.20+dfsg-0+deb13u1}
NEW=${RC_NEW:-1.6.22+dfsg-0+deb13u1}
DBC=/etc/dbconfig-common/roundcube.conf
INC=/etc/roundcube/debian-db.php
LOG=$(mktemp)
[ "$(id -u)" = 0 ] || { bad "runs as root"; finish; }
[ "${TLANIA_LAB_DESTRUCTIVE:-}" = 1 ] || { bad "set TLANIA_LAB_DESTRUCTIVE=1 (purges Roundcube and tlania-email-admin)"; finish; }
[ -f "$deb" ] || { bad "the tlania-email-admin .deb to test is the first argument"; finish; }
mariadb -N -e 'SELECT 1' >/dev/null 2>&1 || { bad "MariaDB is running"; finish; }
dbtype() { sed -n "s/^dbc_dbtype='\(.*\)'\$/\1/p" "$DBC" 2>/dev/null; }
rcpkgs() { local v=$1; echo "roundcube=$v roundcube-core=$v roundcube-mysql=$v roundcube-plugins=$v"; }

# a fresh system: no Roundcube, no tlania-email-admin, no dbconfig record (the database stays)
echo "roundcube-core roundcube/dbconfig-remove boolean false" | debconf-set-selections
dpkg --purge --force-depends tlania-email-admin roundcube roundcube-plugins roundcube-mysql roundcube-core >>"$LOG" 2>&1
rm -f "$DBC"
# the product's preseed (the database belongs to tlania-webmail-config)
echo "roundcube-core roundcube/dbconfig-install boolean false" | debconf-set-selections

# shellcheck disable=SC2046  # one word per package
apt-get install -y -q --allow-downgrades $(rcpkgs "$OLD") "$deb" >>"$LOG" 2>&1; rc=$?
[ $rc -eq 0 ] && ok "one apt run: Roundcube $OLD and $(basename "$deb") installed" || bad "one apt run: rc=$rc (log $LOG)"
[ "$(dbtype)" = mysql ] && ok "after the install run: dbc_dbtype='mysql'" || bad "after the install run: dbc_dbtype='$(dbtype)'"

# shellcheck disable=SC2046
apt-get install -y -q $(rcpkgs "$NEW") >>"$LOG" 2>&1; rc=$?
[ $rc -eq 0 ] && ok "roundcube-core $OLD -> $NEW: rc=0" || { bad "roundcube-core $OLD -> $NEW: rc=$rc (log $LOG)"; grep -m3 -i 'error' "$LOG"; }
[ -z "$(dpkg -C)" ] && ok "dpkg -C clean" || bad "dpkg -C: $(dpkg -C | head -3)"
[ "$(dpkg-query -W -f='${Version}' roundcube-core)" = "$NEW" ] && ok "roundcube-core $NEW installed" || bad "roundcube-core $(dpkg-query -W -f='${Version}' roundcube-core)"
[ "$(dbtype)" = mysql ] && ok "after the update: dbc_dbtype='mysql'" || bad "after the update: dbc_dbtype='$(dbtype)'"
grep -qx "\$dbtype='mysql';" "$INC" && ok "debian-db.php names mysql" || bad "debian-db.php: $(grep dbtype "$INC")"
finish
