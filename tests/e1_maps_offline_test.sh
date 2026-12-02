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
# Los mapas de Postfix se construyen en una instalación sin ninguna interfaz de red activa.
# El instalador sin conexión de Debian configura tlania-email-admin sin ninguna interfaz activa (ni siquiera
# lo); postmap y postalias se detienen entonces con "fatal: could not find any active network
# interfaces", virtual.lmdb y aliases.lmdb nunca se construían y Postfix respondía 451 para
# los dominios virtuales. Esta prueba ejecuta los postconf/postmap/postalias reales del sistema sobre un
# árbol de configuración temporal (TLANIA_EMAIL_ETC) dentro de un nuevo espacio de nombres de red, donde lo
# está caído y ninguna interfaz está activa:
#   1. install construye virtual.lmdb y aliases.lmdb (postmap se repite en un espacio de nombres cuyo
#      loopback está activo) y no deja nada en cola;
#   2. cuando tampoco se puede crear ese espacio de nombres, install igualmente termina con 0 y deja en cola
#      el reintento del primer arranque (spool de tlania-firstboot); el script en cola, ejecutado con una interfaz,
#      construye ambos mapas y se elimina a sí mismo;
#   3. con una interfaz, install construye los mapas como antes.
# Se ejecuta como root (listado en .github/ci/asroot: espacios de nombres de red) en un sistema con postfix,
# postfix-lmdb y la capa de plataforma (/usr/share/tlania/platform.sh) instalados. Falla, nunca
# omite. TLANIA_EMAIL_CONFIG selecciona el script bajo prueba (por omisión, el de este repositorio).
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

# árbol de configuración: el main.cf y master.cf del sistema, archivos de Cyrus con la forma de Debian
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

# run <etc> <modo> online|offline [VAR=valor...]: el script con el árbol temporal y las herramientas reales de
# Postfix, sin conexión en un nuevo espacio de nombres de red (sin interfaz activa)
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

# precondición: en un nuevo espacio de nombres de red postmap no puede iniciar (la condición del instalador)
printf 'a@example.test b\n' > "$T/probe"
if offline postmap "lmdb:$T/probe" 2>&1 | grep -q 'could not find any active network interfaces'; then
    pass "precondition: postmap fails with no active network interface"
else
    fail "precondition: postmap fails with no active network interface (unshare --net)"
fi

# 1. instalación sin conexión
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

# 2. instalación sin conexión donde no se puede crear el espacio de nombres de loopback: queda en cola para el primer arranque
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
    # el primer arranque: tlania-admin-passwords ejecuta el script del spool con bash (hay una interfaz activa)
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

# 3. comportamiento anterior: con una interfaz los mapas se construyen directamente
E=$T/etc3; make_etc "$E"
if run "$E" install online > "$T/out4" 2>&1 && maps_built "$E" && [ -z "$(ls -A "$E/spool" 2>/dev/null)" ]; then
    pass "online install: maps built, nothing queued"
else
    fail "online install: maps built, nothing queued: $(tail -5 "$T/out4")"
fi

finish
