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
# FX-67: the Postfix maps are built by an install without any active network interface.
# The offline Debian installer configures tlania-email-admin with no interface up (not even
# lo); postmap and postalias then stop with "fatal: could not find any active network
# interfaces", virtual.lmdb and aliases.lmdb were never built and Postfix answered 451 for
# the virtual domains. This test runs the real postconf/postmap/postalias of the system on a
# scratch configuration tree (TLANIA_EMAIL_ETC) inside a new network namespace, where lo is
# down and no interface is active:
#   1. install builds virtual.lmdb and aliases.lmdb (postmap is repeated in a namespace whose
#      loopback is up) and queues nothing;
#   2. when that namespace cannot be made either, install still exits 0 and queues the
#      first-boot retry (tlania-firstboot spool); the queued script, run with an interface,
#      builds both maps and removes itself;
#   3. with an interface, install builds the maps as before.
# Runs as root (listed in .github/ci/asroot: network namespaces) on a system with postfix,
# postfix-lmdb and the platform layer (/usr/share/tlania/platform.sh) installed. Fails, never
# skips. TLANIA_EMAIL_CONFIG selects the script under test (default: this repository's).
set -u
REPO=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
LIBDIR=$REPO/setup/usr/lib/tlania-email
SCRIPT=${TLANIA_EMAIL_CONFIG:-$LIBDIR/tlania-email-config}

fails=0
pass() { echo "PASS: $*"; }
fail() { echo "FAIL: $*"; fails=$((fails + 1)); }
finish() { echo; if [ "$fails" -eq 0 ]; then echo "all checks passed"; exit 0; fi; echo "$fails check(s) failed"; exit 1; }

[ "$(id -u)" = 0 ] || { fail "runs as root (listed in .github/ci/asroot)"; finish; }
for t in postconf postmap postalias unshare ip; do
    command -v "$t" >/dev/null 2>&1 || { fail "$t is installed"; finish; }
done
[ -r /usr/share/tlania/platform.sh ] || { fail "the platform layer /usr/share/tlania/platform.sh is installed"; finish; }
unshare --net true 2>/dev/null || { fail "a network namespace can be created (unshare --net)"; finish; }

T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT

# shellcheck source=/dev/null
. /usr/share/tlania/platform.sh
under() { case "$2" in /etc/*) printf '%s\n' "$1/${2#/etc/}" ;; *) printf '%s\n' "$2" ;; esac; }

# configuration tree: the system's main.cf and master.cf, Debian-shaped Cyrus files
make_etc() {
    local etc=$1 f
    mkdir -p "$etc/postfix"
    cp /etc/postfix/main.cf /etc/postfix/master.cf "$etc/postfix/"
    for f in "$(platform_get file.imapd_conf)" "$(platform_get file.cyrus_conf)" \
             "$(platform_get file.sasl_smtpd_conf)"; do
        mkdir -p "$(dirname "$(under "$etc" "$f")")"
    done
    printf 'configdirectory: /var/lib/cyrus\npartition-default: /var/spool/cyrus/mail\n' \
        > "$(under "$etc" "$(platform_get file.imapd_conf)")"
    printf 'SERVICES {\n  lmtpunix cmd="lmtpd" listen="/run/cyrus/socket/lmtp" prefork=0\n}\n' \
        > "$(under "$etc" "$(platform_get file.cyrus_conf)")"
    printf 'postmaster:\troot\n' > "$etc/aliases"
}

# run <etc> <mode> online|offline [VAR=value...]: the script with the scratch tree and the real
# Postfix tools, offline in a new network namespace (no active interface)
run() {
    local etc=$1 mode=$2 net=$3 wrap=()
    shift 3
    [ "$net" = offline ] && wrap=(unshare --net --)
    "${wrap[@]}" env TLANIA_EMAIL_ETC="$etc" TLANIA_EMAIL_SETTINGS="$LIBDIR" SPOOL_DIR="$etc/spool" \
        TLANIA_EMAIL_SASLDB_OWNER=root:root DPKG_STATOVERRIDE=true POSTFIX=false "$@" \
        bash "$SCRIPT" "$mode"
}
offline() { unshare --net -- "$@"; }
maps_built() { [ -s "$1/postfix/virtual.lmdb" ] && [ -s "$1/aliases.lmdb" ]; }

# precondition: in a new network namespace postmap cannot start (the installer's condition)
printf 'a@example.test b\n' > "$T/probe"
if offline postmap "lmdb:$T/probe" 2>&1 | grep -q 'could not find any active network interfaces'; then
    pass "precondition: postmap fails with no active network interface"
else
    fail "precondition: postmap fails with no active network interface (unshare --net)"
fi

# 1. offline install
E=$T/etc1; make_etc "$E"
if run "$E" install offline > "$T/out1" 2>&1; then
    pass "offline install exits 0"
else
    fail "offline install exits 0: $(tail -5 "$T/out1")"
fi
if maps_built "$E"; then pass "offline install: virtual.lmdb and aliases.lmdb built"
else fail "offline install: virtual.lmdb and aliases.lmdb built (FX-67)"; fi
if [ -z "$(ls -A "$E/spool" 2>/dev/null)" ]; then pass "offline install: nothing queued for firstboot"
else fail "offline install: nothing queued for firstboot: $(ls "$E/spool")"; fi
if grep -q 'active network interfaces' "$T/out1"; then fail "offline install: no interface error reported: $(cat "$T/out1")"
else pass "offline install: no interface error reported"; fi

# 2. offline install where the loopback namespace cannot be made: queued for the first boot
E=$T/etc2; make_etc "$E"
if run "$E" install offline UNSHARE=false > "$T/out2" 2>&1; then
    pass "offline install without a namespace exits 0"
else
    fail "offline install without a namespace exits 0: $(tail -5 "$T/out2")"
fi
Q=$E/spool/zz-postfixmaps_email.sh
if [ -f "$Q" ] && grep -q ' maps$' "$Q"; then pass "maps not built: first-boot retry queued ($Q)"
else fail "maps not built: first-boot retry queued in $E/spool: $(ls "$E/spool" 2>&1)"; fi
if grep -q 'queued for firstboot' "$T/out2"; then pass "the queued retry is reported"
else fail "the queued retry is reported: $(cat "$T/out2")"; fi
if [ -f "$Q" ]; then
    # the first boot: tlania-admin-passwords runs the spool script with bash (an interface is up)
    if env TLANIA_EMAIL_ETC="$E" TLANIA_EMAIL_SETTINGS="$LIBDIR" SPOOL_DIR="$E/spool" \
            TLANIA_EMAIL_SASLDB_OWNER=root:root DPKG_STATOVERRIDE=true POSTFIX=false \
            bash "$Q" > "$T/out3" 2>&1; then
        pass "first boot: the queued retry exits 0"
    else
        fail "first boot: the queued retry exits 0: $(tail -5 "$T/out3")"
    fi
    if maps_built "$E"; then pass "first boot: virtual.lmdb and aliases.lmdb built"
    else fail "first boot: virtual.lmdb and aliases.lmdb built"; fi
    if [ ! -e "$Q" ]; then pass "first boot: the retry removed itself"
    else fail "first boot: the retry removed itself"; fi
fi

# 3. previous behaviour: with an interface the maps are built directly
E=$T/etc3; make_etc "$E"
if run "$E" install online > "$T/out4" 2>&1 && maps_built "$E" && [ -z "$(ls -A "$E/spool" 2>/dev/null)" ]; then
    pass "online install: maps built, nothing queued"
else
    fail "online install: maps built, nothing queued: $(tail -5 "$T/out4")"
fi

finish
