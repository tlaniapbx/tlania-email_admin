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
# FX-112: SpamAssassin makes no network query by default. In the T19.3 egress rehearsal,
# spamd (enabled by the antispam page) queried the third-party DNS blocklist fresh.fmb.la;
# the plan allows no query to third parties unless the administrator turns it on.
# tlania-email-admin ships /etc/spamassassin/tlania-network-tests.cf (a conffile that sorts
# after local.cf) with "dns_available no" and "skip_rbl_checks 1"; local scoring stays on.
#   1. the shipped file sets both options, and nothing in it turns a network test back on;
#   2. the built package installs it as a conffile in /etc/spamassassin ($TLANIA_DEB_DIR,
#      exported by .github/ci/deb13.sh);
#   3. when spamassassin is installed: "spamassassin --lint" passes with the file added to a
#      copy of the system site rules; the debug log shows DNS queries launched without the
#      file (control) and none with it; a message is still scored by the local rules (GTUBE).
#      Both copies use the unreachable resolver 127.0.0.1:9: the control launches queries
#      but none leaves the system (the from-zero egress check allows no third-party name).
# Usage: TLANIA_DEB_DIR=<dir> bash tests/e2_spam_network_tests_off_test.sh (exits 1 on FAIL).
set -u
REPO=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
CF=$REPO/setup/etc/spamassassin/tlania-network-tests.cf
P=tlania-email-admin

fails=0
pass() { echo "PASS: $*"; }
fail() { echo "FAIL: $*"; fails=$((fails + 1)); }
finish() { echo; if [ "$fails" -eq 0 ]; then echo "all checks passed"; exit 0; fi; echo "$fails check(s) failed"; exit 1; }
T=$(mktemp -d)
trap 'rm -rf "$T"' EXIT

# 1. content (the value of the last occurrence of an option wins in SpamAssassin)
last() { sed -n "s/^[[:space:]]*$1[[:space:]]\{1,\}\([^[:space:]#]*\).*/\1/p" "$CF" | tail -1; }
if [ -f "$CF" ]; then
    pass "setup/etc/spamassassin/tlania-network-tests.cf exists"
    [ "$(last dns_available)" = no ] && pass "dns_available no" || fail "dns_available no (got '$(last dns_available)')"
    [ "$(last skip_rbl_checks)" = 1 ] && pass "skip_rbl_checks 1" || fail "skip_rbl_checks 1 (got '$(last skip_rbl_checks)')"
    for o in use_razor2 use_pyzor use_dcc; do
        v=$(last $o); [ -z "$v" ] || [ "$v" = 0 ] && pass "$o not turned on" || fail "$o not turned on (got '$v')"
    done
    case "$(basename "$CF")" in
        [m-z]*) pass "the file sorts after local.cf (its values win)" ;;
        *) fail "the file sorts after local.cf" ;;
    esac
else
    fail "setup/etc/spamassassin/tlania-network-tests.cf exists"
fi

# 2. the built package
ver=$(sed -n "1s/^$P (\([^)]*\)).*/\1/p" "$REPO/debian/changelog")
deb=${TLANIA_DEB_DIR:-}/${P}_${ver}_all.deb
if [ -z "${TLANIA_DEB_DIR:-}" ] || [ ! -f "$deb" ]; then
    fail "built package ${P}_${ver}_all.deb in \$TLANIA_DEB_DIR"
else
    dpkg-deb -c "$deb" > "$T/list"
    if grep -q ' \./etc/spamassassin/tlania-network-tests\.cf$' "$T/list"; then
        pass "the package installs /etc/spamassassin/tlania-network-tests.cf"
    else
        fail "the package installs /etc/spamassassin/tlania-network-tests.cf"
    fi
    dpkg-deb -e "$deb" "$T/ctl"
    grep -qx /etc/spamassassin/tlania-network-tests.cf "$T/ctl/conffiles" 2>/dev/null \
        && pass "it is a conffile (an administrator's edit survives upgrades)" \
        || fail "it is a conffile"
fi

# 3. the real SpamAssassin (CI installs it only when .github/ci/deps lists spamassassin)
if command -v spamassassin >/dev/null 2>&1 && [ -d /etc/spamassassin ] && [ -f "$CF" ]; then
    # site0: the system site rules without this file (an installed copy is removed); site: plus it
    mkdir -p "$T/site0" && cp -a /etc/spamassassin/. "$T/site0/" && rm -f "$T/site0/tlania-network-tests.cf"
    # No query may leave the test system (the from-zero egress check, lab/egress-allow.txt):
    # both copies resolve through 127.0.0.1:9 (discard port, nothing answers), so the probes
    # still see SpamAssassin launch a query, but nothing reaches a real resolver.
    printf '# test only: unreachable resolver, no query leaves this system\ndns_server 127.0.0.1:9\n' \
        > "$T/site0/zz-test-resolver.cf"
    cp -a "$T/site0" "$T/site" && cp "$CF" "$T/site/"
    sa() { spamassassin --siteconfigpath="$T/site" -p /dev/null "$@"; }
    if sa --lint > "$T/lint" 2>&1; then pass "spamassassin --lint passes with the file"
    else fail "spamassassin --lint passes with the file: $(head -3 "$T/lint")"; fi
    printf 'From: a@example.com\nTo: b@example.com\nSubject: t\nMessage-ID: <1@example.com>\n\nXJS*C4JDBQADN1.NSBN3*2IDNEN*GTUBE-STANDARD-ANTI-UBE-TEST-EMAIL*C.34X\nhttp://example.com/\n' > "$T/msg"
    # control: the same message through the system site rules alone launches a query
    # (fresh.fmb.la in the Debian 13 defaults), so the probe can see one
    launched='dns: (launching|bgsend)|askdns: launching query'
    spamassassin --siteconfigpath="$T/site0" -p /dev/null -D dns,askdns -t < "$T/msg" > /dev/null 2> "$T/dbg0"
    grep -qE "$launched" "$T/dbg0" && pass "control: without the file SpamAssassin launches DNS queries" \
        || fail "control: without the file SpamAssassin launches DNS queries (the probe cannot see one)"
    grep -q 'dns: servers set by config to: \[127\.0\.0\.1\]:9' "$T/dbg0" \
        && pass "control: the queries go to the unreachable test resolver 127.0.0.1:9 only" \
        || fail "control: the queries go to the unreachable test resolver 127.0.0.1:9 only"
    sa -D dns,askdns -t < "$T/msg" > "$T/out" 2> "$T/dbg"
    grep -qE "$launched" "$T/dbg" && fail "no DNS query launched with the file: $(grep -m1 -E "$launched" "$T/dbg")" \
        || pass "no DNS query launched with the file"
    grep -q '^X-Spam-Flag: YES' "$T/out" && pass "local rules still score (GTUBE flagged as spam)" \
        || fail "local rules still score (GTUBE flagged as spam)"
else
    echo "INFO: spamassassin is not installed here: the lint and scoring checks did not run"
fi
finish
