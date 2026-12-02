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
# SpamAssassin no hace ninguna consulta de red por omisión. En el ensayo de salida a red,
# spamd (habilitado por la página de antispam) consultó la lista de bloqueo DNS de terceros fresh.fmb.la;
# no se permite ninguna consulta a terceros a menos que el administrador lo active.
# tlania-email-admin distribuye /etc/spamassassin/tlania-network-tests.cf (un conffile que se ordena
# después de local.cf) con "dns_available no" y "skip_rbl_checks 1"; la puntuación local sigue activa.
#   1. el archivo distribuido establece ambas opciones y nada en él vuelve a activar una prueba de red;
#   2. el paquete construido lo instala como conffile en /etc/spamassassin ($TLANIA_DEB_DIR,
#      exportado por .github/ci/deb13.sh);
#   3. cuando spamassassin está instalado: "spamassassin --lint" pasa con el archivo agregado a una
#      copia de las reglas del sitio del sistema; la bitácora de depuración muestra consultas DNS lanzadas sin el
#      archivo (control) y ninguna con él; un mensaje se sigue puntuando con las reglas locales (GTUBE).
#      Ambas copias usan el resolvedor inalcanzable 127.0.0.1:9: el control lanza consultas
#      pero ninguna sale del sistema (la verificación de salida desde cero no permite ningún nombre de terceros).
# Uso: TLANIA_DEB_DIR=<dir> bash tests/e2_spam_network_tests_off_test.sh (termina con 1 ante FAIL).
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

# 1. contenido (en SpamAssassin prevalece el valor de la última aparición de una opción)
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

# 2. el paquete construido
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

# 3. el SpamAssassin real (la CI lo instala solo cuando .github/ci/deps lista spamassassin)
if command -v spamassassin >/dev/null 2>&1 && [ -d /etc/spamassassin ] && [ -f "$CF" ]; then
    # site0: las reglas del sitio del sistema sin este archivo (se elimina una copia instalada); site: con él
    mkdir -p "$T/site0" && cp -a /etc/spamassassin/. "$T/site0/" && rm -f "$T/site0/tlania-network-tests.cf"
    # Ninguna consulta puede salir del sistema de pruebas (la verificación de salida desde cero, lab/egress-allow.txt):
    # ambas copias resuelven mediante 127.0.0.1:9 (puerto de descarte, nada responde), de modo que las pruebas
    # siguen viendo que SpamAssassin lanza una consulta, pero nada llega a un resolvedor real.
    printf '# test only: unreachable resolver, no query leaves this system\ndns_server 127.0.0.1:9\n' \
        > "$T/site0/zz-test-resolver.cf"
    cp -a "$T/site0" "$T/site" && cp "$CF" "$T/site/"
    sa() { spamassassin --siteconfigpath="$T/site" -p /dev/null "$@"; }
    if sa --lint > "$T/lint" 2>&1; then pass "spamassassin --lint passes with the file"
    else fail "spamassassin --lint passes with the file: $(head -3 "$T/lint")"; fi
    printf 'From: a@example.com\nTo: b@example.com\nSubject: t\nMessage-ID: <1@example.com>\n\nXJS*C4JDBQADN1.NSBN3*2IDNEN*GTUBE-STANDARD-ANTI-UBE-TEST-EMAIL*C.34X\nhttp://example.com/\n' > "$T/msg"
    # control: el mismo mensaje con solo las reglas del sitio del sistema lanza una consulta
    # (fresh.fmb.la en los valores predeterminados de Debian 13), de modo que la prueba pueda ver una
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
