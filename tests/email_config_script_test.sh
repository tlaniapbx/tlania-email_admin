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
# Comprobaciones de setup/usr/lib/tlania-email/tlania-email-config contra archivos de muestra de la
# distribución EL10 en un directorio temporal, con stubs de postconf, postmap y
# postalias. Uso: bash tests/email_config_script_test.sh   (sale con 1 ante cualquier FAIL)
set -u

REPO=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
LIBDIR=$REPO/setup/usr/lib/tlania-email
SCRIPT=$LIBDIR/tlania-email-config

fails=0
pass() { echo "PASS: $*"; }
fail() { echo "FAIL: $*"; fails=$((fails + 1)); }
check() { local d=$1; shift; if "$@" >/dev/null 2>&1; then pass "$d"; else fail "$d"; fi; }
refute() { local d=$1; shift; if "$@" >/dev/null 2>&1; then fail "$d"; else pass "$d"; fi; }

if [ ! -f "$SCRIPT" ]; then
    fail "tlania-email-config exists"
    echo; echo "$fails check(s) failed"; exit 1
fi

# Capa de plataforma (solo lectura): copia hermana de tlania-config_helpers (patrón de entorno aislado: el
# script se ejecuta desde una copia cuyo /usr/share/tlania/platform.sh apunta a ella). Los árboles EL10 se ejecutan con
# los datos de muestra de EL10 (comportamiento el10-final), los árboles Debian con debian13.conf.
CFGH=${TLANIA_CONFIG_HELPERS:-$REPO/../tlania-config_helpers}
LAYER_SH=$CFGH/platform/platform.sh
PF_DEB=$CFGH/platform/platform.d/debian13.conf
PF_EL10=$CFGH/tests/fixtures/platform.d/test-el10.conf
for f in "$LAYER_SH" "$PF_DEB" "$PF_EL10"; do
    if [ ! -f "$f" ]; then
        fail "the platform layer is not at $CFGH (clone tlania-config_helpers next to this repository or set TLANIA_CONFIG_HELPERS): $f missing"
        echo; echo "$fails check(s) failed"; exit 1
    fi
done

SCRATCH=$(mktemp -d)
trap 'rm -rf "$SCRATCH"' EXIT
BIN=$SCRATCH/bin
mkdir -p "$BIN"
sed "s|/usr/share/tlania/platform.sh|$LAYER_SH|g" "$SCRIPT" > "$SCRATCH/tlania-email-config"
ORIG_SCRIPT=$SCRIPT
SCRIPT=$SCRATCH/tlania-email-config

# simulación de dpkg-statoverride sobre $STATDB (líneas "propietario grupo modo ruta"): --list RUTA y
# --force-statoverride-add --update --add PROPIETARIO GRUPO MODO RUTA (reemplaza; se registra en calls.log)
cat > "$BIN/dpkg-statoverride" <<'EOF'
#!/bin/bash
db=${STATDB:?}; touch "$db"
case "$1" in
    --list) awk -v p="$2" '$4 == p { print; f = 1 } END { exit !f }' "$db" ;;
    --force-statoverride-add)
        [ "$2 $3" = "--update --add" ] || exit 2
        echo "dpkg-statoverride $*" >> "$(dirname "$db")/calls.log"
        awk -v p="$7" '$4 != p' "$db" > "$db.new"; printf '%s %s %s %s\n' "$4" "$5" "${6#0}" "$7" >> "$db.new"
        mv "$db.new" "$db" ;;
    *) exit 2 ;;
esac
EOF
chmod +x "$BIN/dpkg-statoverride"

# stub de postconf: -c DIR [-n] [-h] NAME | -c DIR -e "NAME = VALUE" |
# -c DIR -h -F SERVICE/TYPE/chroot[=VALUE] (master.cf, 5th column)
cat > "$BIN/postconf" <<'EOF'
#!/bin/bash
dir=/etc/postfix; edit=""; names=(); fm=""
while [ $# -gt 0 ]; do
    case "$1" in
        -c) dir=$2; shift ;;
        -n|-h) ;;
        -e) edit=1 ;;
        -F) fm=1 ;;
        *) names+=("$1") ;;
    esac
    shift
done
if [ -n "$fm" ]; then
    echo "postconf -F ${names[*]}" >> "$dir/../calls.log"
    spec=${names[0]}; svc=${spec%%/*}; rest=${spec#*/}; typ=${rest%%/*}; field=${rest#*/}
    case "$field" in
        chroot) awk -v s="$svc" -v t="$typ" '$1 == s && $2 == t { print $5 }' "$dir/master.cf" ;;
        chroot=*) v=${field#chroot=}
            awk -v s="$svc" -v t="$typ" -v v="$v" '$1 == s && $2 == t { $5 = v } { print }' "$dir/master.cf" > "$dir/master.cf.new" \
                && mv "$dir/master.cf.new" "$dir/master.cf" ;;
        *) exit 1 ;;
    esac
    exit 0
fi
echo "postconf ${edit:+-e }${names[*]}" >> "$dir/../calls.log"
f=$dir/main.cf
if [ -n "$edit" ]; then
    for kv in "${names[@]}"; do
        n=${kv%%=*}; n=${n//[[:space:]]/}; v=${kv#*=}; v=${v# }
        awk -v n="$n" -v v="$v" '
            BEGIN { done = 0; skip = 0 }
            skip && /^[ \t]/ { next }
            { skip = 0 }
            $0 ~ "^" n "[ \t]*=" { if (!done) print n " = " v; done = 1; skip = 1; next }
            { print }
            END { if (!done) print n " = " v }' "$f" > "$f.new" && mv "$f.new" "$f"
    done
else
    for n in "${names[@]}"; do
        awk -v n="$n" '$0 ~ "^" n "[ \t]*=" { sub("^" n "[ \t]*=[ \t]*", ""); print; exit }' "$f"
    done
fi
EOF
cat > "$BIN/postmap" <<'EOF'
#!/bin/bash
f=${1#lmdb:}; echo "postmap $1" >> "$(dirname "$f")/../calls.log"; : > "$f.lmdb"
EOF
cat > "$BIN/postalias" <<'EOF'
#!/bin/bash
f=${1#lmdb:}; echo "postalias $1" >> "$f.calls"; : > "$f.lmdb"
EOF
chmod +x "$BIN"/*

# Archivos de muestra de la distribución (forma de los paquetes de AlmaLinux 10)
make_etc() {
    local etc=$1
    mkdir -p "$etc/postfix" "$etc/sasl2"
    cat > "$etc/postfix/main.cf" <<'EOF'
compatibility_level = 3.8
queue_directory = /var/spool/postfix
inet_interfaces = localhost
inet_protocols = all
mydestination = $myhostname, localhost.$mydomain, localhost
alias_maps = lmdb:/etc/aliases
alias_database = lmdb:/etc/aliases
smtpd_tls_cert_file = /etc/pki/tls/certs/postfix.pem
EOF
    cat > "$etc/imapd.conf" <<'EOF'
configdirectory: /var/lib/imap
partition-default: /var/spool/imap
admins: cyrus
sievedir: /var/lib/imap/sieve
sendmail: /usr/sbin/sendmail
sasl_pwcheck_method: saslauthd
sasl_mech_list: PLAIN LOGIN
allowplaintext: no
#virtdomains: no
autocreatequota: 5000
tls_server_cert: /etc/pki/cyrus-imapd/cyrus-imapd.pem
tls_server_key: /etc/pki/cyrus-imapd/cyrus-imapd-key.pem
EOF
    cat > "$etc/cyrus.conf" <<'EOF'
START {
  recover	cmd="ctl_cyrusdb -r"
}
SERVICES {
  imap		cmd="imapd" listen="imap" prefork=5
  sieve		cmd="timsieved" listen="sieve" prefork=0
  lmtpunix	cmd="lmtpd" listen="/var/lib/imap/socket/lmtp" prefork=1
  notify	cmd="notifyd" listen="/run/cyrus/socket/notify" proto="udp" prefork=1
  http          cmd="httpd" listen="http" prefork=3
  https         cmd="httpd -s" listen="https" prefork=1
}
EOF
    cat > "$etc/postfix/master.cf" <<'EOF'
smtp      inet  n       -       n       -       -       smtpd
#submission inet n       -       n       -       -       smtpd
#  -o syslog_name=postfix/submission
#  -o smtpd_tls_security_level=encrypt
pickup    unix  n       -       n       60      1       pickup
EOF
    printf 'pwcheck_method: saslauthd\nmech_list: plain login\n' > "$etc/sasl2/smtpd.conf"
    printf 'postmaster:\troot\n' > "$etc/aliases"
    printf 'sasldb' > "$etc/sasl2/sasldb2"
    chmod 0644 "$etc/sasl2/sasldb2"
    chmod 0640 "$etc/imapd.conf"
}

run() {
    local etc=$1 mode=$2
    TLANIA_EMAIL_ETC=$etc TLANIA_EMAIL_SETTINGS=$LIBDIR TLANIA_PLATFORM_FILE=${PF:-$PF_EL10} \
        TLANIA_EMAIL_SASLDB_OWNER="$(id -un):$(id -gn)" \
        POSTCONF=$BIN/postconf POSTMAP=$BIN/postmap POSTALIAS=$BIN/postalias \
        DPKG_STATOVERRIDE=$BIN/dpkg-statoverride STATDB=$etc/statoverride \
        bash "$SCRIPT" "$mode"
}
pc() { "$BIN/postconf" -c "$1/postfix" -n -h "$2" 2>/dev/null; }
imapd_value() { awk -v k="$2" 'index($0, k ":") == 1 { sub("^" k ":[ \t]*", ""); print }' "$1/imapd.conf"; }

check "bash -n tlania-email-config" bash -n "$ORIG_SCRIPT"
refute "usage error without a mode" bash "$SCRIPT"
[ "$(bash "$SCRIPT" bogus >/dev/null 2>&1; echo $?)" = 2 ] && pass "unknown mode exits 2" || fail "unknown mode exits 2"

# --- primera instalación ---
E=$SCRATCH/etc1
make_etc "$E"
ORIG_MAIN=$(cat "$E/postfix/main.cf")
ORIG_IMAPD=$(cat "$E/imapd.conf")
if run "$E" install > "$SCRATCH/out1" 2>&1; then pass "install exits 0"; else fail "install exits 0: $(cat "$SCRATCH/out1")"; fi

check "install: main.cf backup keeps the original" test "$(cat "$E/postfix/main.cf.tlania-orig")" = "$ORIG_MAIN"
check "install: imapd.conf backup keeps the original" test "$(cat "$E/imapd.conf.tlania-orig")" = "$ORIG_IMAPD"
check "install: cyrus.conf backup made" test -f "$E/cyrus.conf.tlania-orig"

expect_pc() { check "postfix: $2 = $3" test "$(pc "$1" "$2")" = "$3"; }
expect_pc "$E" virtual_transport "lmtp:unix:/run/cyrus/socket/lmtp"
expect_pc "$E" mynetworks "/etc/postfix/network_table"
expect_pc "$E" alias_maps "lmdb:/etc/aliases"
expect_pc "$E" virtual_alias_maps "lmdb:/etc/postfix/virtual"
expect_pc "$E" inet_interfaces "all"
expect_pc "$E" smtpd_relay_restrictions "permit_mynetworks, permit_sasl_authenticated, defer_unauth_destination"
expect_pc "$E" smtpd_tls_cert_file "/etc/pki/tls/certs/postfix.pem"
expect_pc "$E" compatibility_level "3.8"
refute "postfix: no hash: or btree: maps" grep -Eq 'hash:|btree:' "$E/postfix/main.cf"
check "postfix: alias_maps already right is not rewritten" bash -c "! grep -q 'postconf -e alias_maps' '$E/calls.log'"

expect_im() { check "imapd: $2: $3" test "$(imapd_value "$1" "$2")" = "$3"; }
expect_im "$E" sasl_pwcheck_method auxprop
expect_im "$E" sasl_auxprop_plugin sasldb
expect_im "$E" sasl_sasldb_path /etc/sasl2/sasldb2
expect_im "$E" virtdomains yes
expect_im "$E" unixhierarchysep yes
expect_im "$E" allowplaintext yes
expect_im "$E" sasl_mech_list PLAIN
expect_im "$E" autocreate_quota 10000
expect_im "$E" tls_server_key /etc/pki/cyrus-imapd/cyrus-imapd-key.pem
expect_im "$E" configdirectory /var/lib/imap
check "imapd: one admins line" test "$(grep -c '^admins:' "$E/imapd.conf")" = 1
check "imapd: deprecated autocreatequota removed" bash -c "! grep -q '^autocreatequota' '$E/imapd.conf'"
check "imapd: comment kept" grep -q '^#virtdomains: no' "$E/imapd.conf"
check "imapd: mode kept (0640)" test "$(stat -c %a "$E/imapd.conf")" = 640

check "cyrus.conf: lmtpd on /run/cyrus/socket/lmtp" grep -Eq '^[[:space:]]*lmtpunix[[:space:]].*listen="/run/cyrus/socket/lmtp"' "$E/cyrus.conf"
check "cyrus.conf: other services untouched" grep -q 'listen="/run/cyrus/socket/notify"' "$E/cyrus.conf"
refute "cyrus.conf: Cyrus http service disabled (Apache owns port 80)" grep -Eq '^[[:space:]]*http[[:space:]]' "$E/cyrus.conf"
refute "cyrus.conf: Cyrus https service disabled (Apache owns port 443)" grep -Eq '^[[:space:]]*https[[:space:]]' "$E/cyrus.conf"
check "cyrus.conf: disabled http service kept as a comment" grep -Eq '^#tlania-disabled:[[:space:]]+http[[:space:]]' "$E/cyrus.conf"
check "imapd: servername example.com (SASL realm of cyrus@example.com)" grep -qx 'servername: example.com' "$E/imapd.conf"
refute "cyrus.conf: no /var/lib/imap/socket path left" grep -q '/var/lib/imap/socket' "$E/cyrus.conf"

check "network_table created with 127.0.0.1/32" test "$(cat "$E/postfix/network_table")" = "127.0.0.1/32"
check "virtual created" test -f "$E/postfix/virtual"
check "postmap lmdb:virtual run" grep -q "postmap lmdb:$E/postfix/virtual" "$E/calls.log"
check "postalias lmdb:/etc/aliases run" test -f "$E/aliases.lmdb"
check "sasldb2 is 0640" test "$(stat -c %a "$E/sasl2/sasldb2")" = 640

# --- idempotente: una segunda instalación no cambia nada ---
for f in postfix/main.cf imapd.conf cyrus.conf postfix/network_table; do cp -p "$E/$f" "$SCRATCH/snap.$(basename "$f")"; done
: > "$E/calls.log"
run "$E" install >/dev/null 2>&1
for f in postfix/main.cf imapd.conf cyrus.conf postfix/network_table; do
    check "second install leaves $f unchanged" cmp -s "$E/$f" "$SCRATCH/snap.$(basename "$f")"
done
refute "second install runs no postconf -e" grep -q 'postconf -e' "$E/calls.log"
check "second install keeps the first backup" test "$(cat "$E/postfix/main.cf.tlania-orig")" = "$ORIG_MAIN"
run "$E" upgrade >/dev/null 2>&1
for f in postfix/main.cf imapd.conf cyrus.conf; do
    check "upgrade after install leaves $f unchanged" cmp -s "$E/$f" "$SCRATCH/snap.$(basename "$f")"
done

# --- upgrade conserva las decisiones del administrador para los ajustes "initial" ---
"$BIN/postconf" -c "$E/postfix" -e "inet_interfaces = 192.0.2.10"
sed -i 's/^allowplaintext: yes/allowplaintext: no/; s/^sasl_pwcheck_method: auxprop/sasl_pwcheck_method: saslauthd/' "$E/imapd.conf"
sed -i 's#^virtual_transport = .*#virtual_transport = lmtp:unix:/var/lib/imap/socket/lmtp#' "$E/postfix/main.cf"
printf '10.0.0.0/8\n' > "$E/postfix/network_table"
run "$E" upgrade >/dev/null 2>&1
expect_pc "$E" inet_interfaces "192.0.2.10"
expect_pc "$E" virtual_transport "lmtp:unix:/run/cyrus/socket/lmtp"
expect_im "$E" allowplaintext no
expect_im "$E" sasl_pwcheck_method auxprop
check "upgrade keeps network_table content" test "$(cat "$E/postfix/network_table")" = "10.0.0.0/8"
check "upgrade makes no new backup over the first" test "$(cat "$E/imapd.conf.tlania-orig")" = "$ORIG_IMAPD"

# --- upgrade sobre un árbol de distribución sin tocar define las claves "initial" solo cuando no están definidas ---
U=$SCRATCH/etc2
make_etc "$U"
run "$U" upgrade >/dev/null 2>&1
expect_pc "$U" inet_interfaces "localhost"
expect_pc "$U" smtpd_relay_restrictions "permit_mynetworks, permit_sasl_authenticated, defer_unauth_destination"
expect_im "$U" allowplaintext no
expect_im "$U" virtdomains yes
expect_im "$U" defaultdomain example.com
refute "upgrade makes no backup" test -e "$U/postfix/main.cf.tlania-orig"

# --- sistema configurado por el paquete de Issabel 5: este paquete lo reemplaza mediante
# Obsoletes, así que su %post ejecuta "install"; los respaldos *-orig de aquel paquete
# indican un sistema ya configurado: se aplica como "upgrade" ---
O=$SCRATCH/etc-oldpkg
make_etc "$O"
ORIG_O=$(cat "$O/postfix/main.cf")
for f in postfix/main.cf imapd.conf cyrus.conf postfix/master.cf; do cp -p "$O/$f" "$O/$f.issabel-orig"; done
"$BIN/postconf" -c "$O/postfix" -e "inet_interfaces = 192.0.2.10"
sed -i -E 's/^([[:space:]]*https?[[:space:]]+cmd=)/#issabel-disabled: \1/' "$O/cyrus.conf"
if run "$O" install > "$SCRATCH/out-o" 2>&1; then pass "install over a system configured by the old package exits 0"; else fail "install over a system configured by the old package exits 0: $(cat "$SCRATCH/out-o")"; fi
expect_pc "$O" inet_interfaces "192.0.2.10"
expect_im "$O" allowplaintext no
expect_pc "$O" virtual_transport "lmtp:unix:/run/cyrus/socket/lmtp"
refute "old package backup present: no new *.tlania-orig backup" test -e "$O/postfix/main.cf.tlania-orig"
check "old package backup left as it was" test "$(cat "$O/postfix/main.cf.issabel-orig")" = "$ORIG_O"
refute "Cyrus http service disabled by the old package stays disabled" grep -Eq '^[[:space:]]*https?[[:space:]]' "$O/cyrus.conf"
check "Cyrus services disabled by the old package are not commented twice" test "$(grep -c '#tlania-disabled: #' "$O/cyrus.conf")" = 0

# --- EL8 -> EL10: los mapas de Berkeley DB (hash:) ya no existen: lmdb: ---
H=$SCRATCH/etc-el8
make_etc "$H"
mkdir -p "$H/postfix/sasl"
printf 'smtp.example.com:587 bob:pw\n' > "$H/postfix/sasl/passwd"
printf 'smtp_sasl_password_maps = hash:%s\ntransport_maps = hash:%s, regexp:%s\n' \
    "$H/postfix/sasl/passwd" "$H/postfix/missing_transport" "$H/postfix/re" >> "$H/postfix/main.cf"
run "$H" upgrade >/dev/null 2>&1
expect_pc "$H" smtp_sasl_password_maps "lmdb:$H/postfix/sasl/passwd"
expect_pc "$H" transport_maps "lmdb:$H/postfix/missing_transport, regexp:$H/postfix/re"
check "el8 hash: maps: postmap lmdb: rebuilds an existing map file" grep -qx "postmap lmdb:$H/postfix/sasl/passwd" "$H/postfix/calls.log"
refute "el8 hash: maps: no postmap for a missing file" grep -q "postmap lmdb:$H/postfix/missing_transport" "$H/calls.log"
refute "no hash: map left in main.cf" grep -q "hash:" "$H/postfix/main.cf"

# --- envío autenticado (587): STARTTLS + SASL contra la sasldb de los buzones ---
SB=$SCRATCH/etc-sub
make_etc "$SB"
run "$SB" install >/dev/null 2>&1
sasl_value() { awk -v k="$2" 'index($0, k ":") == 1 { sub("^" k ":[ \t]*", ""); print }' "$1/sasl2/smtpd.conf"; }
check "smtpd SASL: auxprop" test "$(sasl_value "$SB" pwcheck_method)" = auxprop
check "smtpd SASL: sasldb plugin" test "$(sasl_value "$SB" auxprop_plugin)" = sasldb
check "smtpd SASL: the mailbox sasldb" test "$(sasl_value "$SB" sasldb_path)" = "$SB/sasl2/sasldb2"
check "master.cf: one active submission service" test "$(grep -Ec '^submission[[:space:]]+inet' "$SB/postfix/master.cf")" = 1
for o in smtpd_tls_security_level=encrypt smtpd_sasl_auth_enable=yes smtpd_tls_auth_only=yes \
         smtpd_client_restrictions=permit_sasl_authenticated,reject \
         smtpd_relay_restrictions=permit_sasl_authenticated,reject \
         smtpd_recipient_restrictions=permit_sasl_authenticated,reject; do
    check "submission: -o $o" grep -qx "  -o $o" "$SB/postfix/master.cf"
done
check "master.cf: port 25 smtp service untouched" grep -qx 'smtp      inet  n       -       n       -       -       smtpd' "$SB/postfix/master.cf"
cp -p "$SB/postfix/master.cf" "$SCRATCH/snap.master"; cp -p "$SB/sasl2/smtpd.conf" "$SCRATCH/snap.smtpd"
run "$SB" upgrade >/dev/null 2>&1
check "submission: upgrade leaves master.cf unchanged" cmp -s "$SB/postfix/master.cf" "$SCRATCH/snap.master"
check "submission: upgrade leaves smtpd.conf unchanged" cmp -s "$SB/sasl2/smtpd.conf" "$SCRATCH/snap.smtpd"
# un servicio submission propio del administrador se conserva tal cual
SA=$SCRATCH/etc-sub-admin
make_etc "$SA"
printf 'submission inet n - n - - smtpd\n  -o smtpd_tls_security_level=may\n' >> "$SA/postfix/master.cf"
run "$SA" upgrade >/dev/null 2>&1
check "submission: an existing active service is not duplicated" test "$(grep -Ec '^submission[[:space:]]+inet' "$SA/postfix/master.cf")" = 1
check "submission: the administrator's options are kept" grep -qx '  -o smtpd_tls_security_level=may' "$SA/postfix/master.cf"

# --- los archivos faltantes se informan, salida 1 ---
M=$SCRATCH/etc3
make_etc "$M"
rm -f "$M/imapd.conf"
if run "$M" install >/dev/null 2>&1; then fail "missing imapd.conf exits 1"; else pass "missing imapd.conf exits 1"; fi
expect_pc "$M" virtual_transport "lmtp:unix:/run/cyrus/socket/lmtp"


# --- Debian 13 (datos de plataforma debian13.conf): formas de los archivos de cyrus-common/postfix de trixie ---
make_etc_deb() {
    local etc=$1
    mkdir -p "$etc/postfix/sasl"
    cat > "$etc/postfix/main.cf" <<'EOF'
smtpd_banner = $myhostname ESMTP $mail_name (Debian/GNU)
compatibility_level = 3.6
alias_maps = hash:/etc/aliases
alias_database = hash:/etc/aliases
inet_interfaces = all
EOF
    cat > "$etc/imapd.conf" <<'EOF'
configdirectory: /var/lib/cyrus
partition-default: /var/spool/cyrus/mail
admins: cyrus
sievedir: /var/spool/sieve
sasl_pwcheck_method: auxprop
hashimapspool: true
#tls_server_cert: /etc/ssl/certs/ssl-cert-snakeoil.pem
#tls_server_key: /etc/ssl/private/ssl-cert-snakeoil.key
EOF
    cat > "$etc/cyrus.conf" <<'EOF'
SERVICES {
	imap		cmd="imapd -U 30" listen="imap" prefork=0 maxchild=100
	#imaps		cmd="imapd -s -U 30" listen="imaps" prefork=0 maxchild=100
	pop3		cmd="pop3d -U 30" listen="pop3" prefork=0 maxchild=50
	#pop3s		cmd="pop3d -s -U 30" listen="pop3s" prefork=0 maxchild=50
	nntp		cmd="nntpd -U 30" listen="nntp" prefork=0 maxchild=100
	#nntps		cmd="nntpd -s -U 30" listen="nntps" prefork=0 maxchild=100
	lmtpunix	cmd="lmtpd" listen="/run/cyrus/socket/lmtp" prefork=0 maxchild=20
	sieve		cmd="timsieved" listen="localhost:sieve" prefork=0 maxchild=100
	notify		cmd="notifyd" listen="/run/cyrus/socket/notify" proto="udp" prefork=1
	http		cmd="httpd -U 30" listen="8008" prefork=0 maxchild=100
	# proxies that will connect to the backends (Murder frontend, stock comments)
	#imaps		cmd="proxyd -s" listen="imaps" prefork=0 maxchild=100
	#pop3s		cmd="pop3proxyd -s" listen="pop3s" prefork=0 maxchild=50
}
EOF
    cat > "$etc/postfix/master.cf" <<'EOF'
smtp      inet  n       -       y       -       -       smtpd
pickup    unix  n       -       y       60      1       pickup
lmtp      unix  -       -       y       -       -       lmtp
EOF
    printf 'postmaster:\troot\n' > "$etc/aliases"
    printf 'sasldb' > "$etc/sasldb2"
    chmod 0660 "$etc/sasldb2"
    # lo que registra el postinst de sasl2-bin en Debian 13
    printf 'root sasl 660 %s\n' "$etc/sasldb2" > "$etc/statoverride"
}
D=$SCRATCH/etc-deb
make_etc_deb "$D"
if PF=$PF_DEB run "$D" install > "$SCRATCH/out-deb" 2>&1; then pass "debian: install exits 0"; else fail "debian: install exits 0: $(cat "$SCRATCH/out-deb")"; fi
expect_im "$D" sasl_sasldb_path /etc/sasldb2
expect_im "$D" sasl_auxprop_plugin sasldb
expect_im "$D" configdirectory /var/lib/cyrus
check "debian: imapd.conf (file.imapd_conf) backed up" test -f "$D/imapd.conf.tlania-orig"
check "debian: cyrus.conf (file.cyrus_conf) lmtpd on /run/cyrus/socket/lmtp" grep -Eq '^[[:space:]]*lmtpunix[[:space:]].*listen="/run/cyrus/socket/lmtp"' "$D/cyrus.conf"
refute "debian: Cyrus nntp service disabled (cyrus-nntpd not installed: cyrmaster would exit 78)" grep -Eq '^[[:space:]]*nntps?[[:space:]]' "$D/cyrus.conf"
check "debian: commented nntps line left as it was" grep -q '^	#nntps' "$D/cyrus.conf"
refute "debian: Cyrus http (CalDAV) service disabled" grep -Eq '^[[:space:]]*https?[[:space:]]' "$D/cyrus.conf"
check "debian: pop3 service kept" grep -Eq '^[[:space:]]*pop3[[:space:]]' "$D/cyrus.conf"
# cyrus-common distribuye imapd.conf sin certificado de servidor (tls_server_* comentados),
# por lo que Cyrus no ofrecía STARTTLS en el 143 y imaps/pop3s no se iniciaban: se usa el
# certificado de la plataforma (file.tls_cert/file.tls_key, el del servidor web) y se habilitan 993/995
expect_im "$D" tls_server_cert /etc/ssl/tlania/tlania.crt
expect_im "$D" tls_server_key /etc/ssl/tlania/tlania.key
# Cyrus 3.10 usa allowstarttls: no por omisión (sin STARTTLS en el 143 aunque haya certificado)
expect_im "$D" allowstarttls yes
check "debian: the commented stock tls_server_* lines are left as comments" grep -q '^#tls_server_key: /etc/ssl/private/ssl-cert-snakeoil.key' "$D/imapd.conf"
check "debian: Cyrus imaps service (993) enabled" grep -Eq '^[[:space:]]*imaps[[:space:]]+cmd="imapd -s -U 30" listen="imaps"' "$D/cyrus.conf"
check "debian: one imaps and one pop3s service (the Murder proxyd lines stay comments: cyrmaster exits 78 on a duplicate)" test "$(grep -Ec '^[[:space:]]*(imaps|pop3s)[[:space:]]' "$D/cyrus.conf")" = 2
check "debian: Cyrus pop3s service (995) enabled" grep -Eq '^[[:space:]]*pop3s[[:space:]]+cmd="pop3d -s -U 30" listen="pop3s"' "$D/cyrus.conf"
dsv() { awk -v k="$2" 'index($0, k ":") == 1 { sub("^" k ":[ \t]*", ""); print }' "$1/postfix/sasl/smtpd.conf"; }
check "debian: smtpd SASL config is file.sasl_smtpd_conf (postfix/sasl/smtpd.conf)" test -f "$D/postfix/sasl/smtpd.conf"
check "debian: smtpd SASL reads the sasldb of file.sasldb" test "$(dsv "$D" sasldb_path)" = "$D/sasldb2"
check "debian: smtpd SASL auxprop sasldb" test "$(dsv "$D" auxprop_plugin)" = sasldb
check "debian: sasldb (file.sasldb) restricted to 0640" test "$(stat -c %a "$D/sasldb2")" = 640
# sasl2-bin registra "root sasl 660" para la sasldb; la excepción sigue al modo impuesto
# (0640 root:<group.sasldb>) para que un dpkg-statoverride --update posterior mantenga el archivo cerrado
OWN="$(id -un) $(id -gn)"
check "debian: dpkg statoverride of the sasldb updated to $OWN 640" test "$(cat "$D/statoverride")" = "$OWN 640 $D/sasldb2"
check "debian: lmtp runs unchrooted (postfix reaches /run/cyrus/socket/lmtp)" grep -Eq '^lmtp[[:space:]]+unix[[:space:]]+-[[:space:]]+-[[:space:]]+n[[:space:]]' "$D/postfix/master.cf"
check "debian: smtp service keeps its chroot" grep -Eq '^smtp[[:space:]]+inet[[:space:]]+n[[:space:]]+-[[:space:]]+y[[:space:]]' "$D/postfix/master.cf"
check "debian: submission service added" test "$(grep -Ec '^submission[[:space:]]+inet' "$D/postfix/master.cf")" = 1
expect_pc "$D" virtual_transport "lmtp:unix:/run/cyrus/socket/lmtp"
expect_pc "$D" alias_maps "lmdb:/etc/aliases"
for f in postfix/main.cf postfix/master.cf imapd.conf cyrus.conf postfix/sasl/smtpd.conf; do cp -p "$D/$f" "$SCRATCH/dsnap.$(basename "$f")"; done
: > "$D/calls.log"
PF=$PF_DEB run "$D" upgrade >/dev/null 2>&1
for f in postfix/main.cf postfix/master.cf imapd.conf cyrus.conf postfix/sasl/smtpd.conf; do
    check "debian: upgrade after install leaves $f unchanged" cmp -s "$D/$f" "$SCRATCH/dsnap.$(basename "$f")"
done
refute "debian: upgrade runs no postconf -e and no master.cf edit" grep -Eq 'postconf -e|chroot=' "$D/calls.log"
refute "debian: upgrade leaves an agreeing statoverride alone" grep -q 'dpkg-statoverride' "$D/calls.log"
# sin excepción registrada: no se agrega ninguna (el modo de la sasldb se sigue imponiendo)
N=$SCRATCH/etc-nooverride
make_etc_deb "$N"; : > "$N/statoverride"
PF=$PF_DEB run "$N" install >/dev/null 2>&1
check "debian without a statoverride: none added" test ! -s "$N/statoverride"
check "debian without a statoverride: sasldb still 0640" test "$(stat -c %a "$N/sasldb2")" = 640
# una sasldb que es un enlace simbólico: la excepción no se actualiza (dpkg-statoverride --update sigue el enlace)
L=$SCRATCH/etc-symlink
make_etc_deb "$L"; mv "$L/sasldb2" "$L/sasldb2.real"; ln -s sasldb2.real "$L/sasldb2"
PF=$PF_DEB run "$L" install >/dev/null 2>&1
check "debian with a symlinked sasldb: statoverride not updated" test "$(cat "$L/statoverride")" = "root sasl 660 $L/sasldb2"
# datos de EL10: lmtp no está en chroot en EL10; no se reescribe nada en master.cf para ello
refute "EL10 data: no master.cf chroot edit" grep -q 'chroot=' "$E/calls.log"
# una clave de plataforma que no se puede leer: sale con 2 antes de tocar cualquier archivo
X=$SCRATCH/etc-nokey
make_etc_deb "$X"
grep -v '^file.imapd_conf=' "$PF_DEB" > "$SCRATCH/pf-nokey.conf"
cp -p "$X/imapd.conf" "$SCRATCH/x.imapd"
out=$(PF=$SCRATCH/pf-nokey.conf run "$X" install 2>&1); rc=$?
check "missing platform key: exit 2 ($rc)" test "$rc" = 2
check "missing platform key: the key is named" grep -q "file.imapd_conf" <<<"$out"
check "missing platform key: nothing changed" sh -c "cmp -s '$X/imapd.conf' '$SCRATCH/x.imapd' && [ ! -e '$X/calls.log' ] && [ ! -e '$X/imapd.conf.tlania-orig' ]"

# Las carpetas autocreadas usan el nombre de la carpeta antispam ("Spam"), nunca un
# segundo "spam" en minúsculas
check "imapd.settings: autocreated folders are \"Spam\"" \
    sh -c "grep -qx 'initial autocreate_inbox_folders: Spam' '$REPO/setup/usr/lib/tlania-email/imapd.settings' && grep -qx 'initial autocreate_subscribe_folders: Spam' '$REPO/setup/usr/lib/tlania-email/imapd.settings'"

echo
if [ $fails -gt 0 ]; then echo "$fails check(s) failed"; exit 1; fi
echo "all checks passed"
