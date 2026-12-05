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
# shellcheck disable=SC2016,SC2034  # deb_check() evalúa el texto de su condición más tarde, con eval
# Empaquetado de tlania-email-admin para Debian 13: el .deb construido (campos de control,
# contenido, modos, conffiles, disparadores (triggers), sysusers, module.conf y scripts de mantenedor, leídos con
# dpkg-deb desde el propio paquete, sin analizar el spec) más verificaciones estáticas de las fuentes que distribuye.
# Paquetes: $TLANIA_DEB_DIR (exportado por .github/ci/deb13.sh). Falla, nunca omite, cuando no está definido.
# Uso: TLANIA_DEB_DIR=<dir> bash tests/e1_packaging_test.sh (termina con 1 ante cualquier FAIL).
# EMAIL_TEST_ROOT=/ruta/al/árbol verifica otro árbol.
set -u

REPO=${EMAIL_TEST_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}

fails=0
pass() { echo "PASS: $*"; }
fail() { echo "FAIL: $*"; fails=$((fails + 1)); }
check() { local d=$1; shift; if "$@" >/dev/null 2>&1; then pass "$d"; else fail "$d"; fi; }
refute() { local d=$1; shift; if "$@" >/dev/null 2>&1; then fail "$d"; else pass "$d"; fi; }
deb_check() { if eval "$2" >/dev/null 2>&1; then pass "$1"; else fail "$1"; fi; }
finish() { echo; if [ "$fails" -gt 0 ]; then echo "$fails check(s) failed"; exit 1; fi; echo "all checks passed"; exit 0; }

check "menu: Email -> Webmail framed at /mail/" grep -Eq 'menuid="webmail".*parent="email_admin".*link="/mail/"' "$REPO/menu.xml"
# el roundcube de Debian sirve /var/lib/roundcube/public_html (su propia configuración usa /roundcube)
check "apache2: /mail serves only Roundcube public_html (conf-available)" \
    grep -Eq '^[[:space:]]*Alias /mail /var/lib/roundcube/public_html$' "$REPO/setup/etc/apache2/conf-available/zz-tlania-webmail.conf"
# /etc/roundcube/config.inc.php lo administra ucf desde roundcube-core; los ajustes de Tlania son un
# segundo config.inc.php que Roundcube lee después (RCUBE_CONFIG_PATH, rutas absolutas, el
# directorio de configuración literal de Roundcube primero o Roundcube lo agrega al final y prevalece)
check "apache2: Roundcube reads /etc/tlania/roundcube after its own config (RCUBE_CONFIG_PATH)" \
    grep -Eq '^[[:space:]]*SetEnv RCUBE_CONFIG_PATH /var/lib/roundcube/config:/etc/tlania/roundcube$' "$REPO/setup/etc/apache2/conf-available/zz-tlania-webmail.conf"
refute "no EL httpd conf.d left" test -e "$REPO/setup/etc/httpd/conf.d/zz-tlania-webmail.conf"
refute "R9: no setup/usr/local tree" test -e "$REPO/setup/usr/local"
check "spamconfig: content filter runs /usr/lib/tlania-email/spamfilter.sh" grep -q 'argv=/usr/lib/tlania-email/spamfilter.sh' "$REPO/setup/usr/share/tlania/privileged/spamconfig"
refute "no source names /usr/local/bin/spamfilter.sh" grep -rq '/usr/local/bin/spamfilter' "$REPO/setup" "$REPO/modules"
# --- árbol ---
check "no setup/etc/postfix/virtual.db in the tree" test ! -e "$REPO/setup/etc/postfix/virtual.db"
check "no binary .db file in the tree" bash -c '! find "$1" -name "*.db" -not -path "*/.git/*" | grep -q .' _ "$REPO"
for f in cyrus.conf.tlania imapd.conf.tlania postfix/main.cf.tlania; do
    check "no wholesale setup/etc/$f" test ! -e "$REPO/setup/etc/$f"
done
check "settings: postfix-main.settings" test -f "$REPO/setup/usr/lib/tlania-email/postfix-main.settings"
check "settings: imapd.settings" test -f "$REPO/setup/usr/lib/tlania-email/imapd.settings"
check "postfix settings: lmtp over /run/cyrus/socket/lmtp" grep -Eq '^always[[:space:]]+virtual_transport = lmtp:unix:/run/cyrus/socket/lmtp$' "$REPO/setup/usr/lib/tlania-email/postfix-main.settings"
refute "postfix settings: no hash:/btree: maps" grep -Eq '^[^#]*(hash:|btree:)' "$REPO/setup/usr/lib/tlania-email/postfix-main.settings"
check "imapd settings: sasldb auxprop" grep -q "^always  *sasl_auxprop_plugin: sasldb$" "$REPO/setup/usr/lib/tlania-email/imapd.settings"
# la ruta de la sasldb es la de la plataforma (file.sasldb), establecida por tlania-email-config, nunca un literal aquí
refute "imapd settings: no literal sasl_sasldb_path" grep -Eq "^[a-z]+[[:space:]]+sasl_sasldb_path" "$REPO/setup/usr/lib/tlania-email/imapd.settings"
check "tlania-email-config sets sasl_sasldb_path from file.sasldb" bash -c 'grep -q "P_SASLDB=\$(platform_get file.sasldb)" "$1" && grep -q "imapd_edit \"\$IMAPD_CONF\" sasl_sasldb_path \"\$P_SASLDB\" set" "$1"' _ "$REPO/setup/usr/lib/tlania-email/tlania-email-config"
check "tlania-email-config: bash -n" bash -n "$REPO/setup/usr/lib/tlania-email/tlania-email-config"
check "tlania-email-config: uses postconf -e" grep -q -- '-e "$name = $value"' "$REPO/setup/usr/lib/tlania-email/tlania-email-config"
check "tlania-email-config: postmap lmdb" grep -q 'POSTMAP" "lmdb:' "$REPO/setup/usr/lib/tlania-email/tlania-email-config"
check "sysusers: spamfilter user" grep -Eq '^u spamfilter ' "$REPO/debian/tlania-email-admin.tlania-email.sysusers"
# el smtpd de submission (usuario postfix) lee /etc/sasldb2, root:sasl 0640 en Debian
check "sysusers: postfix in group sasl" grep -Eq '^m postfix sasl$' "$REPO/debian/tlania-email-admin.tlania-email.sysusers"
# Cyrus lee la llave TLS de la plataforma (root:ssl-cert 0640) para STARTTLS, imaps y pop3s
check "sysusers: cyrus in group ssl-cert (group.tls_key)" grep -Eq '^m cyrus ssl-cert$' "$REPO/debian/tlania-email-admin.tlania-email.sysusers"
check "Depends: ssl-cert (creates the ssl-cert group)" grep -Eq '^[[:space:]]+ssl-cert,$' "$REPO/debian/control"
check "stats service runs /usr/share/tlania/email/postfix_stats.php" grep -qx 'ExecStart=/usr/bin/php -q /usr/share/tlania/email/postfix_stats.php' "$REPO/debian/tlania-email-admin.tlania-postfix-stats.service"
check "stats timer: hourly at minute 01 (as the former cron entry)" grep -qx 'OnCalendar=\*-\*-\* \*:01:00' "$REPO/debian/tlania-email-admin.tlania-postfix-stats.timer"
refute "no stats cron file left (lintian missing-systemd-timer-for-cron-script)" test -e "$REPO/setup/stats/postfix_stats.cron"
check "spamfilter.sh: bash -n" bash -n "$REPO/setup/usr/lib/tlania-email/spamfilter.sh"
check "spamfilter.sh: delivers without spamc" grep -q 'exec /usr/sbin/sendmail -i "$@"' "$REPO/setup/usr/lib/tlania-email/spamfilter.sh"
check "installer.php: php -l" php -l "$REPO/setup/installer.php"
refute "installer.php: no /tmp/new_module" grep -q '/tmp/new_module' "$REPO/setup/installer.php"
check "menu.xml: well-formed" php -r 'exit(simplexml_load_file($argv[1]) === FALSE ? 1 : 0);' "$REPO/menu.xml"
for id in email_admin email_domains email_accounts email_relay antispam remote_smtp email_list email_stats vacations; do
    check "menu.xml: keeps menuid $id" grep -q "menuid=\"$id\"" "$REPO/menu.xml"
done


# --- el paquete construido ---------------------------------------------------------------------
P=tlania-email-admin
[ -n "${TLANIA_DEB_DIR:-}" ] || { fail "TLANIA_DEB_DIR names the directory of the built packages"; finish; }
[ -f "$REPO/debian/changelog" ] || { fail "debian/changelog exists"; finish; }
ver=$(dpkg-parsechangelog -l "$REPO/debian/changelog" -S Version 2>/dev/null)
deb=$TLANIA_DEB_DIR/${P}_${ver}_all.deb
[ -n "$ver" ] && [ -f "$deb" ] || { fail "built package ${P}_${ver}_all.deb in $TLANIA_DEB_DIR"; finish; }
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
dpkg-deb -c "$deb" | awk '{ print $1, $2, $6 }' | sed 's| \./| /|; s|/$||' > "$T/list"
dpkg-deb -e "$deb" "$T/ctl"
dpkg-deb -x "$deb" "$T/root"
has()   { awk '{ print $3 }' "$T/list" | grep -qx "$1"; }
mode()  { awk -v p="$1" '$3 == p { print $1 }' "$T/list"; }
field() { dpkg-deb -f "$deb" "$1"; }
inst=/usr/share/tlania/module_installer/$P

# campos de control
deb_check "version continues the RPM line (5.0.0-17 -> 5.0.0.18 or later)" 'dpkg --compare-versions "$ver" ge 5.0.0.18'
deb_check "changelog distribution trixie (lintian-clean; the suite is set by aptly)" \
    '[ "$(dpkg-parsechangelog -l "$REPO/debian/changelog" -S Distribution)" = trixie ]'
deb_check "source format 3.0 (native)" '[ "$(cat "$REPO/debian/source/format")" = "3.0 (native)" ]'
deb_check "Rules-Requires-Root: no; dh-sequence-installsysusers" \
    'grep -qx "Rules-Requires-Root: no" "$REPO/debian/control" && grep -q dh-sequence-installsysusers "$REPO/debian/control"'
deb_check "Architecture: all, Section: mail" '[ "$(field Architecture) $(field Section)" = "all mail" ]'
dep=$(field Depends)
# cyrus-pop3d: el servicio pop3 que inicia el cyrus.conf de Debian (se conserva, e1_config_test.sh); sin
# su binario cyrmaster termina con 78/CONFIG ("cannot find executable for service 'pop3'")
for p in tlania-framework tlania-config-helpers postfix postfix-lmdb cyrus-imapd cyrus-pop3d cyrus-admin sasl2-bin \
         libsasl2-modules cron php-cli php8.4-cli php8.4-sqlite3 openssl; do
    deb_check "Depends names $p" 'tr "," "\n" <<< "$dep" | grep -qE "^ *$p( |\$)"'
done
deb_check "Depends tlania-framework (>= 5.0.0.31) (corrected module trigger)" 'grep -q "tlania-framework (>= 5.0.0.31)" <<< "$dep"'
for p in php8.4-zip roundcube roundcube-plugins spamassassin; do
    deb_check "Recommends $p (not a hard dependency)" 'field Recommends | tr "," "\n" | grep -qE "^ *$p\$" && ! tr "," "\n" <<< "$dep" | grep -qE "^ *$p\$"'
done
deb_check "no rsyslog, php-imap, mailman, saslauthd or EL name" \
    '! { field Depends; echo ,; field Recommends; } | tr "," "\n" | grep -Eq "^ *(rsyslog|php[0-9.]*-imap|php-pecl-imap|mailman|saslauthd|cyrus-sasl[a-z-]*|cronie|roundcubemail)( |\$)"'
deb_check "R3: no Provides/Replaces/Breaks/Conflicts" '[ -z "$(for f in Provides Replaces Breaks Conflicts; do field $f; done)" ]'
deb_check "R3: no relation names issabel or elastix" '! { field Depends; field Recommends; field Suggests; } | grep -qiE "issabel|elastix"'

# contenido
deb_check "installer directory without version: menu.xml, module.conf, setup/db, setup/installer.php" \
    'has "$inst/menu.xml" && has "$inst/module.conf" && has "$inst/setup/db/db.info" && has "$inst/setup/installer.php"'
deb_check "module.conf: menu_remove=email_admin, installer=always, db=setup/db" \
    'grep -qx "menu_remove=email_admin" "$T/root$inst/module.conf" && grep -qx "installer=always" "$T/root$inst/module.conf" && grep -qx "db=setup/db" "$T/root$inst/module.conf"'
deb_check "module.conf of the package = module.conf of the repository" 'cmp -s "$T/root$inst/module.conf" "$REPO/module.conf"'
for m in antispam email_accounts email_domains email_list email_relay email_stats remote_smtp vacations; do
    deb_check "module $m under /var/www/html/modules" 'has /var/www/html/modules/$m/index.php'
done
deb_check "webmail plugin of userlist only (userlist itself is not shipped)" \
    'has /var/www/html/modules/userlist/plugins/webmail && ! has /var/www/html/modules/userlist/index.php'
deb_check "web library in the email_accounts tree, nothing in /var/www/html/libs" \
    'has /var/www/html/modules/email_accounts/libs/paloSantoEmail.class.php && ! grep -q " /var/www/html/libs" "$T/list"'
deb_check "root libraries 0644" '[ "$(mode /usr/share/tlania/libs/email/cyradm.php)" = -rw-r--r-- ]'
deb_check "root scripts 0755" '[ "$(mode /usr/share/tlania/email/postfix_stats.php)" = -rwxr-xr-x ]'
for h in email_account mailman_config relayconfig remotesmtp spamconfig vacationconfig; do
    deb_check "privileged helper $h 0755" '[ "$(mode /usr/share/tlania/privileged/$h)" = -rwxr-xr-x ]'
done
deb_check "tlania-email-config and tlania-webmail-config 0755" \
    '[ "$(mode /usr/lib/tlania-email/tlania-email-config)$(mode /usr/lib/tlania-email/tlania-webmail-config)" = -rwxr-xr-x-rwxr-xr-x ]'
deb_check "settings 0644" '[ "$(mode /usr/lib/tlania-email/imapd.settings)$(mode /usr/lib/tlania-email/postfix-main.settings)" = -rw-r--r---rw-r--r-- ]'
deb_check "R9: spamfilter.sh in /usr/lib/tlania-email, 0755" '[ "$(mode /usr/lib/tlania-email/spamfilter.sh)" = -rwxr-xr-x ]'
deb_check "sysusers.d/tlania-email.conf (spamfilter, postfix in mail and sasl)" \
    'grep -q "^u spamfilter " "$T/root/usr/lib/sysusers.d/tlania-email.conf" && grep -qx "m postfix mail" "$T/root/usr/lib/sysusers.d/tlania-email.conf"'
deb_check "stats timer and service in /usr/lib/systemd/system, no stats cron" \
    'has /usr/lib/systemd/system/tlania-postfix-stats.timer && has /usr/lib/systemd/system/tlania-postfix-stats.service && ! grep -q "cron.d/postfix_stats" "$T/list"'
deb_check "postinst enables and starts the stats timer (debhelper)" 'grep -q "tlania-postfix-stats.timer" "$T/ctl/postinst"'
deb_check "no runtime cron shipped (vacations, checkSpamFolder)" '! grep -Eq "cron.d/(vacations|checkSpamFolder)" "$T/list"'
deb_check "conffiles: the webmail drop-in, its logrotate file and the SpamAssassin network-tests file (FX-112) only" \
    '[ "$(sort "$T/ctl/conffiles" | xargs)" = "/etc/apache2/conf-available/zz-tlania-webmail.conf /etc/logrotate.d/tlania-webmail /etc/spamassassin/tlania-network-tests.cf" ]'
# el directorio de bitácoras de Roundcube en el que puede escribir el usuario del pool de PHP, creado por tmpfiles.d
deb_check "FX-88 tmpfiles.d/tlania-email-admin.conf 0644: /var/log/tlania-webmail asterisk:www-data 2770" \
    '[ "$(mode /usr/lib/tmpfiles.d/tlania-email-admin.conf)" = -rw-r--r-- ] && grep -qx "d /var/log/tlania-webmail 2770 asterisk www-data -" "$T/root/usr/lib/tmpfiles.d/tlania-email-admin.conf"'
# temp_dir de Roundcube (cargas de adjuntos), del usuario del pool, limpiado por roundcube-gc (www-data)
deb_check "FX-89 tmpfiles.d: /var/lib/tlania-webmail/temp asterisk:www-data 2770" \
    'grep -qx "d /var/lib/tlania-webmail 0755 root root -" "$T/root/usr/lib/tmpfiles.d/tlania-email-admin.conf" && grep -qx "d /var/lib/tlania-webmail/temp 2770 asterisk www-data -" "$T/root/usr/lib/tmpfiles.d/tlania-email-admin.conf"'
deb_check "FX-88 postinst creates the tmpfiles.d entries (debhelper)" 'grep -q "systemd-tmpfiles .*--create tlania-email-admin.conf" "$T/ctl/postinst"'
deb_check "FX-88 logrotate file 0644" '[ "$(mode /etc/logrotate.d/tlania-webmail)" = -rw-r--r-- ]'
# cyrus-common inicia Cyrus con su cyrus.conf original (nntp sin cyrus-nntpd) antes de que
# este postinst lo desvíe; el complemento (drop-in) omite ese inicio hasta que exista la copia desviada
DI=/usr/lib/systemd/system/cyrus-imapd.service.d/tlania-email.conf
deb_check "cyrus-imapd.service drop-in 0644: start skipped until the stock cyrus.conf is diverted (no failed unit during the install)" \
    '[ "$(mode $DI)" = -rw-r--r-- ] && [ "$(grep -v "^#" "$T/root$DI" | grep -v "^\$" | xargs)" = "[Unit] ConditionPathExists=/etc/cyrus.conf.cyrus-common" ]'
deb_check "the drop-in condition names the diversion the postinst makes of file.cyrus_conf (/etc/cyrus.conf)" \
    'grep -q "\-\-divert \"\$1.cyrus-common\"" "$T/ctl/postinst" && [ "$(sed -n "s/^file.cyrus_conf=//p" /usr/share/tlania/platform.d/debian13.conf 2>/dev/null || echo /etc/cyrus.conf)" = /etc/cyrus.conf ]'
for u in roundcube-gc roundcube-cleandb; do
    deb_check "$u.service drop-in: the Roundcube jobs read the Tlania settings (roundcubedb)" \
        'grep -qx "Environment=RCUBE_CONFIG_PATH=/var/lib/roundcube/config:/etc/tlania/roundcube" "$T/root/usr/lib/systemd/system/$u.service.d/tlania-webmail.conf"'
done
deb_check "no file under /etc/roundcube shipped (R6)" '! awk "{print \$3}" "$T/list" | grep -q "^/etc/roundcube"'
deb_check "no Postfix, Cyrus or SASL file shipped" '! awk "{print \$3}" "$T/list" | grep -Eq "^/etc/(postfix|imapd|cyrus|sasl|sasldb)"'
deb_check "R9: nothing under /usr/local, /tftpboot, /srv or /etc/init.d" '! awk "{print \$3}" "$T/list" | grep -qE "^/(usr/local|tftpboot|srv|etc/init\.d)(/|\$)"'
deb_check "every file root:root in the archive (R7)" '! awk "\$2 != \"root/root\"" "$T/list" | grep -q .'
deb_check "no world-writable file" '! awk "\$1 ~ /^-.......w/" "$T/list" | grep -q .'
# también /usr/share/php8.4-zip (zipdownload sigue a la extensión zip)
deb_check "triggers: interest-noawait /usr/share/roundcube and /usr/share/php8.4-zip only" \
    '[ "$(grep -v "^#" "$T/ctl/triggers" | grep . | tr "\n" " ")" = "interest-noawait /usr/share/roundcube interest-noawait /usr/share/php8.4-zip " ]'

# scripts de mantenedor (seguridad de root)
for s in postinst prerm postrm; do
    deb_check "$s exists" '[ -f "$T/ctl/$s" ]'
done
for s in preinst postinst prerm postrm; do
    [ -f "$T/ctl/$s" ] || continue
    deb_check "$s: POSIX sh with set -e" '[ "$(head -n1 "$T/ctl/$s")" = "#!/bin/sh" ] && grep -qx "set -e" "$T/ctl/$s"'
    deb_check "$s: shellcheck -s sh clean" 'shellcheck -s sh "$T/ctl/$s"'
    deb_check "$s: never runs the menu/DB tools (R5)" '! grep -qE "tlania-(menumerge|menuremove|dbprocess)|installer\.php" "$T/ctl/$s"'
    # las secciones de debhelper (dh_installsystemd del temporizador de estadísticas) son generadas, no escritas a mano
    deb_check "$s: no hand-written systemctl (R8)" \
        '! awk "/^# Automatically added by dh_/{a=1} !a{print} /^# End automatically added section/{a=0}" "$T/ctl/$s" | grep -Eq "(^|[[:space:]])systemctl[[:space:]]"'
    deb_check "$s: no sed on any file (R6)" '! grep -Eq "(^|[[:space:]])sed[[:space:]]" "$T/ctl/$s"'
    deb_check "$s: no secret on a command line (saslpasswd2 -p, mysql -p)" '! grep -v "^ *#" "$T/ctl/$s" | grep -Eq "saslpasswd2|[[:space:]]-p[A-Za-z0-9]|--password"'
    deb_check "$s: rejects an unknown argument" 'grep -q "called with unknown argument" "$T/ctl/$s"'
done
deb_check "postinst: tlania-email-config install on a first install, upgrade otherwise" \
    'grep -q "if \[ -z \"\$2\" \]; then mode=install; else mode=upgrade; fi" "$T/ctl/postinst" && grep -q "/usr/lib/tlania-email/tlania-email-config \"\$mode\"" "$T/ctl/postinst"'
deb_check "postinst: imapd.conf and cyrus.conf diverted (conffiles of cyrus-common)" \
    'grep -q "platform_get file.imapd_conf" "$T/ctl/postinst" && grep -q "platform_get file.cyrus_conf" "$T/ctl/postinst" && grep -q "dpkg-divert --package \"\$PKG\" --rename --divert \"\$1.cyrus-common\" --add" "$T/ctl/postinst"'
deb_check "postinst: restart of the Cyrus and Postfix units of the platform layer" \
    'grep -q "platform_get unit.imap" "$T/ctl/postinst" && grep -q "platform_get unit.postfix" "$T/ctl/postinst" && grep -q "deb-systemd-invoke restart" "$T/ctl/postinst"'
# Debian inicia cyrus-imapd antes de que este paquete lo configure y el cyrus.conf original lo hace
# fallar (nntp/http sin sus binarios): try-restart deja fallida una unidad fallida, restart
# la inicia (deb-systemd-invoke omite las unidades que el administrador deshabilitó)
deb_check "postinst: Cyrus and Postfix restarted, never try-restart (a failed cyrus-imapd is started)" \
    '! grep -q "deb-systemd-invoke try-restart" "$T/ctl/postinst"'
deb_check "postinst: sysusers before tlania-email-config" 'grep -q "systemd-sysusers .*tlania-email.conf" "$T/ctl/postinst"'
deb_check "postinst triggered: runs tlania-webmail-config" 'sed -n "/^    triggered)/,/;;/p" "$T/ctl/postinst" | grep -q /usr/lib/tlania-email/tlania-webmail-config'
deb_check "postrm remove: deletes the run-time crons" 'sed -n "/^    remove)/,/;;/p" "$T/ctl/postrm" | grep -q "rm -f /etc/cron.d/vacations /etc/cron.d/tlania-checkspamfolder /etc/cron.d/checkSpamFolder.cron"'
deb_check "postinst configure: renames the old dotted spam cron (cron ignores dotted names)" 'grep -q "mv \"\$old_cron\" \"\$new_cron\"" "$T/ctl/postinst"'
deb_check "postrm purge: removes the diversions of the package" 'grep -q "dpkg-divert --package \"\$PKG\" --rename --remove" "$T/ctl/postrm"'
deb_check "postrm: never deletes mailboxes or the sasldb" '! grep -v "^ *#" "$T/ctl/postrm" | grep -Eq "(^|[[:space:]])rm .*(/var/spool/cyrus|/var/lib/cyrus|sasldb)"'
deb_check "postrm purge: files the purge request and activates the module trigger" \
    'grep -q "\$PKG.purge" "$T/ctl/postrm" && grep -q "dpkg-trigger --no-await /usr/share/tlania/module_installer" "$T/ctl/postrm"'
deb_check "postrm purge: deletes the generated Roundcube settings /etc/tlania/roundcube/config.inc.php" \
    'grep -q "rm -f /etc/tlania/roundcube/config.inc.php" "$T/ctl/postrm"'
deb_check "FX-88 postrm purge (only): deletes the webmail logs /var/log/tlania-webmail" \
    'sed -n "/^    purge)/,/;;/p" "$T/ctl/postrm" | grep -q "rm -rf /var/log/tlania-webmail" && ! sed -n "/^    remove)/,/;;/p" "$T/ctl/postrm" | grep -q tlania-webmail'
deb_check "FX-89 postrm purge (only): deletes the webmail temp directory /var/lib/tlania-webmail" \
    'sed -n "/^    purge)/,/;;/p" "$T/ctl/postrm" | grep -q "rm -rf /var/lib/tlania-webmail\$" && ! sed -n "/^    remove)/,/;;/p" "$T/ctl/postrm" | grep -q tlania-webmail'
deb_check "postrm: no platform layer (it may be gone at purge, R4)" '! grep -q "platform.sh" "$T/ctl/postrm"'
finish
