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
# tlania-webmail-config (Roundcube como el webmail de Tlania) contra un árbol
# Roundcube falso, un cliente mariadb falso y usermod/systemctl falsos.
# Ejecutar: bash tests/e1_webmail_config_test.sh   (sale con 1 ante cualquier fallo)
REPO=$(cd "$(dirname "$0")/.." && pwd)
SCRIPT=$REPO/setup/usr/lib/tlania-email/tlania-webmail-config
pass() { echo "PASS: $*"; }
fails=0
fail() { echo "FAIL: $*"; fails=$((fails + 1)); }
check() { local d=$1; shift; if "$@" >/dev/null 2>&1; then pass "$d"; else fail "$d"; fi; }

# Capa de plataforma (solo lectura): copia hermana de tlania-config_helpers; el script se ejecuta desde una
# copia cuyo /usr/share/tlania/platform.sh apunta a ella (patrón de entorno aislado).
CFGH=${TLANIA_CONFIG_HELPERS:-$REPO/../tlania-config_helpers}
LAYER_SH=$CFGH/platform/platform.sh
PF_DEB=$CFGH/platform/platform.d/debian13.conf
PF_EL10=$CFGH/tests/fixtures/platform.d/test-el10.conf
for f in "$LAYER_SH" "$PF_DEB" "$PF_EL10"; do
    if [ ! -f "$f" ]; then
        echo "FAIL: the platform layer is not at $CFGH (clone tlania-config_helpers next to this repository or set TLANIA_CONFIG_HELPERS): $f missing"
        exit 1
    fi
done
S=$(mktemp -d); trap 'rm -rf "$S"' EXIT
sed "s|/usr/share/tlania/platform.sh|$LAYER_SH|g" "$SCRIPT" > "$S/tlania-webmail-config"
SCRIPT=$S/tlania-webmail-config
mkdir -p "$S/rc/SQL" "$S/rc/bin" "$S/etc" "$S/trc" "$S/spool" "$S/bin" "$S/f2b/action.d" "$S/f2b/filter.d" "$S/f2b/jail.d" "$S/rclog"
touch "$S/f2b/action.d/nftables-tlania.conf" "$S/f2b/filter.d/roundcube-auth.conf"
echo '<?php' > "$S/rc/index.php"
echo 'CREATE TABLE users (user_id int);' > "$S/rc/SQL/mysql.initial.sql"
printf '#!/bin/bash\necho "$* RCUBE_CONFIG_PATH=$RCUBE_CONFIG_PATH" >> %q\n' "$S/updatedb.log" > "$S/rc/bin/updatedb.sh"; chmod +x "$S/rc/bin/updatedb.sh"
# configuración de la distribución: roundcube-core la administra con ucf, nunca se escribe aquí
cat > "$S/etc/config.inc.php" <<'EOF'
<?php
$config = [];
include("/etc/roundcube/debian-db-roundcube.php");
$config['imap_host'] = ["localhost:143"];
EOF
cp "$S/etc/config.inc.php" "$S/dist.orig"
printf 'mysqlrootpwd=R00t-pw\ncyrususerpwd=x\n' > "$S/tlania.conf"
# mariadb falso: registra argv, MYSQL_PWD y stdin; $S/db_up controla la accesibilidad,
# $S/has_users si el esquema existe
cat > "$S/bin/mariadb" <<EOF
#!/bin/bash
[ -f "$S/db_up" ] || exit 1
echo "ARGS: \$* PWD=\$MYSQL_PWD" >> "$S/mariadb.log"
case "\$*" in *"SHOW TABLES"*) [ -f "$S/has_users" ] && echo users; exit 0;; *"SELECT 1"*) echo 1; exit 0;; esac
cat >> "$S/mariadb.log"
EOF
# php falso: ZipArchive "se carga" solo cuando el directorio de .ini del pool
# (PHP_INI_SCAN_DIR = dir.php_fpm_confd) habilita zip, como php8.4-zip (conf.d/20-zip.ini)
cat > "$S/bin/php" <<EOF
#!/bin/bash
echo "php \$* SCAN=\$PHP_INI_SCAN_DIR" >> "$S/php.log"
case "\$*" in *ZipArchive*) ls "\$PHP_INI_SCAN_DIR"/*zip.ini >/dev/null 2>&1; exit \$?;; esac
exit 2
EOF
mkdir -p "$S/fpmconfd"
# herramientas de dbconfig-common, falsas: dbconfig-generate-include imprime el include de php del
# archivo de ajustes (como el real con -a -f php <archivo>); ucf instala $1 como $2 y registra
# su md5sum en el hashfile, ucfr registra el archivo (ambos registran sus llamadas)
mkdir -p "$S/dbc" "$S/ucf"; : > "$S/ucf/hashfile"
cat > "$S/bin/dbconfig-generate-include" <<'EOF'
#!/bin/bash
[ "$1 $2 $3" = "-a -f php" ] || exit 1
( . "$4"; printf "<?php\n\$dbuser='%s';\n\$dbpass='%s';\n\$basepath='%s';\n\$dbname='%s';\n\$dbserver='%s';\n\$dbport='%s';\n\$dbtype='%s';\n" \
    "$dbc_dbuser" "$dbc_dbpass" "$dbc_basepath" "$dbc_dbname" "$dbc_dbserver" "$dbc_dbport" "$dbc_dbtype" )
EOF
cat > "$S/bin/ucf" <<EOF
#!/bin/bash
echo "ucf \$*" >> "$S/calls.log"
cp -p "\$1" "\$2" || exit 1
grep -v "  \$2\$" "$S/ucf/hashfile" > "$S/ucf/h.new"; echo "\$(md5sum < "\$2" | cut -d' ' -f1)  \$2" >> "$S/ucf/h.new"
mv "$S/ucf/h.new" "$S/ucf/hashfile"
EOF
printf '#!/bin/bash\necho "ucfr $*" >> %q\n' "$S/calls.log" > "$S/bin/ucfr"
# debconf-set-selections, falso: registra su argv y cada línea que lee por stdin
printf '#!/bin/bash\necho "debconf-set-selections $*" >> %q\nwhile IFS= read -r l; do echo "debconf: $l" >> %q; done\n' "$S/calls.log" "$S/calls.log" > "$S/bin/debconf-set-selections"
printf '#!/bin/bash\necho "usermod $*" >> %q\n' "$S/calls.log" > "$S/bin/usermod"
printf '#!/bin/bash\necho "systemctl $*" >> %q\n' "$S/calls.log" > "$S/bin/systemctl"
chmod +x "$S/bin/"*
run() { RC_DIR=$S/rc RC_ETC=$S/etc RC_CONFIG_DIR=$S/rcconf TLANIA_RC_ETC=$S/trc TLANIA_CONF=$S/tlania.conf MARIADB=$S/bin/mariadb SPOOL_DIR=$S/spool \
        PHP=$S/bin/php PHP_FPM_CONFD=$S/fpmconfd USERMOD=$S/bin/usermod SYSTEMCTL=$S/bin/systemctl F2B_ETC=$S/f2b TLANIA_RC_LOG=$S/rclog TLANIA_RC_TEMP=$S/rctemp TLANIA_WEBMAIL_USER=nosuchuser-webmail \
        DBC_CONF=$S/dbc/roundcube.conf DBC_INCLUDE=$S/etc/debian-db.php DBC_GENINC=$S/bin/dbconfig-generate-include \
        UCF=$S/bin/ucf UCFR=$S/bin/ucfr UCF_HASHFILE=$S/ucf/hashfile DEBCONF_SET_SELECTIONS=${DCS:-$S/bin/debconf-set-selections} \
        TLANIA_PLATFORM_FILE=${PF:-$PF_DEB} bash "$SCRIPT" "$@"; }
C=$S/trc/config.inc.php

# 1. MariaDB caída (construcción de imagen): configuración escrita, base de datos encolada para firstboot
out=$(run 2>&1); rc=$?
check "MariaDB down: exit 0 ($out)" test $rc -eq 0
check "Tlania settings written to their own file (TLANIA_RC_ETC)" grep -q 'Tlania webmail: written by tlania-webmail-config' "$C"
check "R6: the ucf-managed distribution config.inc.php is never written" cmp -s "$S/etc/config.inc.php" "$S/dist.orig"
check "no file of this helper in the distribution directory (RC-UPG: only dbconfig's include)" sh -c "[ \"\$(ls -A '$S/etc' | xargs)\" = 'config.inc.php debian-db.php' ]"
pw=$(sed -n "s|^\$config\['db_dsnw'\] = 'mysql://roundcube:\([0-9a-f]\{32\}\)@localhost/roundcubedb';$|\1|p" "$C")
check "DSN: roundcube user, random 32-hex password, database roundcubedb" test -n "$pw"
check "IMAP is the local Cyrus" grep -qx "\$config\['imap_host'\] = 'localhost:143';" "$C"
check "SMTP is the local Postfix without AUTH" grep -qx "\$config\['smtp_user'\] = '';" "$C"
check "des_key left to the distribution configuration" sh -c "! grep -q des_key '$C'"
check "config mode 0640" test "$(stat -c %a "$C")" = 640
check "PHP validity of the config" php -l "$C"
check "firstboot job queued" test -x "$S/spool/roundcubedb_webmail.sh" -o -f "$S/spool/roundcubedb_webmail.sh"
check "firstboot job runs this script" grep -q "tlania-webmail-config" "$S/spool/roundcubedb_webmail.sh"
check "failed logins logged for fail2ban (log_logins)" grep -qx "\$config\['log_logins'\] = true;" "$C"
J=$S/f2b/jail.d/tlania-webmail.conf
check "fail2ban jail roundcube-auth installed" grep -qx '\[roundcube-auth\]' "$J"
check "jail bans through the Tlania firewall" grep -qx 'banaction = nftables-tlania' "$J"
check "jail reads the Roundcube login log" grep -qx "logpath = $S/rclog/userlogins.log" "$J"
check "jail enabled, 5 retries, localhost ignored" sh -c "grep -qx 'enabled = 1' '$J' && grep -qx 'maxretry = 5' '$J' && grep -qx 'ignoreip = 127.0.0.1 ::1' '$J'"
check "login log exists before fail2ban reads it" test -f "$S/rclog/userlogins.log"
check "fail2ban reloaded" grep -q "systemctl try-reload-or-restart fail2ban.service" "$S/calls.log"
check "jail mode 0644" test "$(stat -c %a "$J")" = 644
# cada petición a /mail/ escribía 4 advertencias de PHP + 1 aviso de obsolescencia en la bitácora del pool
# (/var/log/tlania-php/error.log): complementos habilitados sin roundcube-plugins, un log_dir en el que el usuario
# del pool asterisk no puede escribir (/var/log/roundcube es www-data:adm 0750) y la
# obsolescencia en PHP 8.4 de session_set_save_handler() en el Roundcube 1.6 de Debian.
# (a) solo se habilitan los complementos cuyo archivo está instalado (todavía ninguno en este árbol falso)
check "FX-88 no plugin installed: no plugin enabled" grep -qx "\$config\['plugins'\] = array();" "$C"
mkdir -p "$S/rc/plugins/archive" "$S/rc/plugins/zipdownload"
echo '<?php' > "$S/rc/plugins/archive/archive.php"
run >/dev/null 2>&1
check "FX-88 archive installed: only archive enabled" grep -qx "\$config\['plugins'\] = array('archive');" "$C"
echo '<?php' > "$S/rc/plugins/zipdownload/zipdownload.php"
run >/dev/null 2>&1
# zipdownload necesita ZipArchive (php8.4-zip); sin él Roundcube registra "php-zip extension
# is required for the zipdownload plugin" en errors.log en cada petición
check "FX-96 zipdownload installed, zip extension missing: zipdownload not enabled" grep -qx "\$config\['plugins'\] = array('archive');" "$C"
check "FX-96 the zip probe runs PHP with the pool's ini directory" grep -q "ZipArchive.* SCAN=$S/fpmconfd\$" "$S/php.log"
echo 'extension=zip.so' > "$S/fpmconfd/20-zip.ini"
run >/dev/null 2>&1
check "FX-88/FX-96 both installed, zip extension loadable: archive and zipdownload enabled" grep -qx "\$config\['plugins'\] = array('archive', 'zipdownload');" "$C"
check "FX-88 config with plugins: php -l" php -l "$C"
rm -f "$S/fpmconfd/20-zip.ini"
run >/dev/null 2>&1
check "FX-96 zip extension removed: zipdownload disabled again" grep -qx "\$config\['plugins'\] = array('archive');" "$C"
rm -f "$S/rc/plugins/archive/archive.php"
run >/dev/null 2>&1
check "FX-96 zip extension and archive missing: no plugin" grep -qx "\$config\['plugins'\] = array();" "$C"
echo '<?php' > "$S/rc/plugins/archive/archive.php"
echo 'extension=zip.so' > "$S/fpmconfd/20-zip.ini"
run >/dev/null 2>&1
check "FX-96 zip back: archive and zipdownload enabled" grep -qx "\$config\['plugins'\] = array('archive', 'zipdownload');" "$C"
# el código de sondeo del script se ejecuta en el PHP real: exit 0 (ZipArchive) o 1, nunca un error de análisis
probe=$(sed -n "s/^ZIP_PROBE='\(.*\)'\$/\1/p" "$REPO/setup/usr/lib/tlania-email/tlania-webmail-config")
php -n -r "$probe" >/dev/null 2>&1; r=$?
check "FX-96 the zip probe of the script is valid PHP (exit $r)" sh -c "[ -n \"\$1\" ] && [ $r -le 1 ]" _ "$probe"
check "FX-96 Recommends php8.4-zip next to roundcube-plugins" \
    sh -c "sed -n '/^Recommends:/,/^[A-Z]/p' '$REPO/debian/control' | grep -qE '(^|[ ,])php8.4-zip(,|\$)'"
check "FX-96 trigger: php8.4-zip installed or removed reruns the webmail config" \
    grep -qx 'interest-noawait /usr/share/php8.4-zip' "$REPO/debian/tlania-email-admin.triggers"
# (b) Roundcube escribe en el directorio de bitácoras de Tlania, el que lee el jail de fail2ban
check "FX-88 log_dir is the Tlania webmail log directory" grep -qx "\$config\['log_dir'\] = '$S/rclog/';" "$C"
check "FX-88 the jail reads the log_dir of the config" grep -qx "logpath = $S/rclog/userlogins.log" "$J"
rm -rf "$S/rclog"
run >/dev/null 2>&1
check "FX-88 missing log directory: created, setgid, mode 2770" test "$(stat -c %a "$S/rclog" 2>/dev/null)" = 2770
check "FX-88 missing log directory: login log created for the jail" test -f "$S/rclog/userlogins.log"
# (c) las advertencias de obsolescencia (deprecations) del Roundcube de Debian dejan de registrarse
# solo en las peticiones de Roundcube; las advertencias y los errores siguen registrándose
check "FX-88 the config drops E_DEPRECATED only (runtime, per request)" \
    php -r 'error_reporting(E_ALL); $config = []; include $argv[1]; exit(error_reporting() === (E_ALL & ~E_DEPRECATED) ? 0 : 1);' "$C"
# el lado del paquete: directorio de bitácoras predeterminado, su entrada de tmpfiles, logrotate y las recomendaciones (Recommends)
DEF_LOG=$(sed -n 's/^TLANIA_RC_LOG=\${TLANIA_RC_LOG:-\(.*\)}$/\1/p' "$REPO/setup/usr/lib/tlania-email/tlania-webmail-config")
TMPF=$REPO/debian/tlania-email-admin.tmpfiles
check "FX-88 default log directory /var/log/tlania-webmail (never /var/log/roundcube)" test "$DEF_LOG" = /var/log/tlania-webmail
check "FX-88 tmpfiles: log directory asterisk:www-data 2770" grep -qx "d $DEF_LOG 2770 asterisk www-data -" "$TMPF"
check "FX-88 tmpfiles: errors.log 0660 asterisk:www-data (the www-data Roundcube jobs append too)" \
    grep -qx "f $DEF_LOG/errors.log 0660 asterisk www-data -" "$TMPF"
LR=$REPO/setup/etc/logrotate.d/tlania-webmail
check "FX-88 logrotate: the Tlania webmail logs, rotated as asterisk:www-data" \
    sh -c "grep -qx '$DEF_LOG/\*.log {' '$LR' && grep -qx '    su asterisk www-data' '$LR' && grep -qx '    create 0660 asterisk www-data' '$LR'"
check "FX-88 logrotate file shipped" grep -qE '^setup/etc/logrotate.d/tlania-webmail +etc/logrotate.d$' "$REPO/debian/tlania-email-admin.install"
check "FX-88 Recommends roundcube-plugins next to roundcube" \
    sh -c "sed -n '/^Recommends:/,/^[A-Z]/p' '$REPO/debian/control' | grep -qE '(^|[ ,])roundcube-plugins(,|\$)'"
# los adjuntos se cargan en el temp_dir de Roundcube. El de la distribución,
# /var/lib/roundcube/temp, es www-data:www-data 0750 y el pool de PHP se ejecuta como asterisk: una carga
# recurría al directorio temporal del sistema con un aviso (Notice) de PHP. La configuración de Tlania nombra un directorio
# del que es dueño el usuario del pool y que los trabajos de Roundcube de www-data (roundcube-gc) pueden limpiar.
check "FX-89 temp_dir is the Tlania webmail temp directory" grep -qx "\$config\['temp_dir'\] = '$S/rctemp/';" "$C"
check "FX-89 config with temp_dir: php -l" php -l "$C"
check "FX-89 temp_dir read by PHP is the Tlania one" \
    php -r 'error_reporting(E_ALL); $config = []; include $argv[1]; exit($config["temp_dir"] === $argv[2] ? 0 : 1);' "$C" "$S/rctemp/"
rm -rf "$S/rctemp"
run >/dev/null 2>&1
check "FX-89 missing temp directory: created, setgid, mode 2770" test "$(stat -c %a "$S/rctemp" 2>/dev/null)" = 2770
chmod 00700 "$S/rctemp"
run >/dev/null 2>&1
check "FX-89 existing temp directory: owner and mode kept" test "$(stat -c %a "$S/rctemp")" = 700
chmod 2770 "$S/rctemp"
rm -rf "$S/rctemp"; ln -s "$S/elsewhere" "$S/rctemp"
out=$(run 2>&1); rc=$?
check "FX-89 symlinked temp directory: not used, exit 1 ($out)" \
    sh -c "[ $rc -eq 1 ] && printf '%s' \"\$1\" | grep -q 'rctemp is a symbolic link'" _ "$out"
check "FX-89 symlinked temp directory: nothing created behind it" test ! -e "$S/elsewhere"
rm -f "$S/rctemp"
run >/dev/null 2>&1
DEF_TEMP=$(sed -n 's/^TLANIA_RC_TEMP=\${TLANIA_RC_TEMP:-\(.*\)}$/\1/p' "$REPO/setup/usr/lib/tlania-email/tlania-webmail-config")
check "FX-89 default temp directory /var/lib/tlania-webmail/temp (never /var/lib/roundcube/temp)" \
    test "$DEF_TEMP" = /var/lib/tlania-webmail/temp
check "FX-89 tmpfiles: /var/lib/tlania-webmail root 0755" grep -qx "d /var/lib/tlania-webmail 0755 root root -" "$TMPF"
check "FX-89 tmpfiles: temp directory asterisk:www-data 2770, no age (roundcube-gc cleans it)" \
    grep -qx "d $DEF_TEMP 2770 asterisk www-data -" "$TMPF"
check "FX-89 purge deletes /var/lib/tlania-webmail" \
    sh -c "sed -n '/^    purge)/,/;;/p' '$REPO/debian/tlania-email-admin.postrm' | grep -qx '        rm -rf /var/lib/tlania-webmail'"
# (los archivos del paquete y el árbol distribuido; los comentarios pueden nombrarlo, la salida de la construcción no se examina)
check "FX-89 the distribution temp directory is never changed by the package (only comments name it)" \
    sh -c "! { grep -hv '^[[:space:]]*#' '$REPO'/debian/tlania-email-admin.* '$REPO/debian/control'; grep -rhv '^[[:space:]]*#' '$REPO/setup'; } | grep -q '/var/lib/roundcube/temp'"
# el jail se escribe solo mientras sea nuestro (la primera línea es el marcador), nunca a través de
# un enlace simbólico, de forma atómica (archivo temporal en jail.d, mv -T) y solo cuando su contenido cambió;
# fail2ban se recarga solo cuando se escribió el jail
cp "$J" "$S/jail.ours"
F2B_RELOAD="systemctl try-reload-or-restart fail2ban.service"
# sin cambios: no se escribe ni se recarga
ino=$(stat -c %i "$J"); : > "$S/calls.log"
out=$(run 2>&1)
check "FX-79 unchanged jail: not rewritten (same inode)" test "$(stat -c %i "$J")" = "$ino"
check "FX-79 unchanged jail: content kept" cmp -s "$J" "$S/jail.ours"
check "FX-79 unchanged jail: fail2ban not reloaded" sh -c "! grep -qxF '$F2B_RELOAD' '$S/calls.log'"
# nuestro pero desactualizado: se reemplaza de forma atómica (inodo nuevo), modo 0644, sin archivo temporal sobrante, se recarga
sed -i 's/^maxretry = 5$/maxretry = 50/' "$J"; chmod 0600 "$J"
ino=$(stat -c %i "$J"); : > "$S/calls.log"
out=$(run 2>&1)
check "FX-79 outdated jail of ours: updated ($out)" cmp -s "$J" "$S/jail.ours"
check "FX-79 outdated jail of ours: replaced by rename (new inode)" test "$(stat -c %i "$J")" != "$ino"
check "FX-79 outdated jail of ours: mode 0644" test "$(stat -c %a "$J")" = 644
check "FX-79 outdated jail of ours: no temp file left in jail.d" test "$(ls -A "$S/f2b/jail.d")" = tlania-webmail.conf
check "FX-79 outdated jail of ours: fail2ban reloaded" grep -qxF "$F2B_RELOAD" "$S/calls.log"
# modificado a mano (la primera línea no es el marcador): se conserva byte por byte, se informa, sin recarga
{ echo '# local tuning'; sed 's/^maxretry = 5$/maxretry = 3/' "$S/jail.ours"; } > "$J"
cp "$J" "$S/jail.hand"; : > "$S/calls.log"
out=$(run 2>&1); rc=$?
check "FX-79 hand-edited jail: kept ($out)" cmp -s "$J" "$S/jail.hand"
check "FX-79 hand-edited jail: reported" sh -c "printf '%s' \"\$1\" | grep -q 'tlania-webmail.conf.*by hand'" _ "$out"
check "FX-79 hand-edited jail: exit 0" test $rc -eq 0
check "FX-79 hand-edited jail: fail2ban not reloaded" sh -c "! grep -qxF '$F2B_RELOAD' '$S/calls.log'"
# un enlace simbólico (incluso a un archivo nuestro): nunca se escribe a través de él, se conserva, se informa
rm -f "$J"; cp "$S/jail.ours" "$S/jail.target"; sed -i 's/^maxretry = 5$/maxretry = 7/' "$S/jail.target"
cp "$S/jail.target" "$S/jail.target.orig"; ln -s "$S/jail.target" "$J"; : > "$S/calls.log"
out=$(run 2>&1); rc=$?
check "FX-79 symlinked jail: link kept" sh -c "[ -L '$J' ] && [ \"\$(readlink '$J')\" = '$S/jail.target' ]"
check "FX-79 symlinked jail: target not written through" cmp -s "$S/jail.target" "$S/jail.target.orig"
check "FX-79 symlinked jail: reported" sh -c "printf '%s' \"\$1\" | grep -q 'tlania-webmail.conf.*symbolic link'" _ "$out"
check "FX-79 symlinked jail: exit 0" test $rc -eq 0
check "FX-79 symlinked jail: fail2ban not reloaded" sh -c "! grep -qxF '$F2B_RELOAD' '$S/calls.log'"
rm -f "$J" "$S/jail.target" "$S/jail.target.orig"; cp "$S/jail.ours" "$J"
check "web user joins the web group (group.web www-data)" grep -qx "usermod -a -G www-data nosuchuser-webmail" "$S/calls.log"
check "PHP-FPM restarted (unit.php_fpm)" grep -qx "systemctl try-restart php8.4-fpm.service" "$S/calls.log"
check "Apache reloaded (unit.apache)" grep -qx "systemctl try-reload-or-restart apache2.service" "$S/calls.log"
check "no EL unit names" sh -c "! grep -Eq 'httpd\.service|php-fpm\.service|-G apache ' '$S/calls.log'"
# datos de plataforma de EL10: los comandos de el10-final
cp "$C" "$S/c.sec1"
: > "$S/calls.log"
rm -f "$J"   # un jail sin cambios no se reescribe (sin recarga); se inicia sin uno
# (EL10 no tiene debconf: DCS nombra un debconf-set-selections ausente)
DCS=$S/no-debconf-set-selections PF=$PF_EL10 run >/dev/null 2>&1
check "EL10 data: same commands as el10-final" test "$(cat "$S/calls.log")" = "systemctl try-reload-or-restart fail2ban.service
usermod -a -G apache nosuchuser-webmail
systemctl try-restart php-fpm.service
systemctl try-reload-or-restart httpd.service"
# sin herramientas de SELinux (Debian): el mismo código de salida, nada en stderr
mkdir -p "$S/nose"
for t in /usr/bin/* /bin/*; do
    b=$(basename "$t")
    case "$b" in restorecon|semanage|getenforce|selinuxenabled|matchpathcon) continue ;; esac
    [ -e "$S/nose/$b" ] || ln -s "$t" "$S/nose/$b" 2>/dev/null
done
rm -f "$C"
err=$(PATH=$S/nose run 2>&1 >/dev/null); rc=$?
check "no SELinux tools: exit 0, no stderr ($err)" sh -c "[ $rc -eq 0 ] && [ -z '$err' ] && grep -q 'Tlania webmail' '$C'"
# Directorios de Roundcube desde la capa de plataforma (dir.roundcube_share/etc) cuando no se sustituyen;
# las bitácoras van al directorio de bitácoras de Tlania (TLANIA_RC_LOG), nunca a dir.roundcube_log
sed -e "s|^dir.roundcube_share=.*|dir.roundcube_share=$S/rc|" -e "s|^dir.roundcube_etc=.*|dir.roundcube_etc=$S/etc|" \
    -e "s|^dir.roundcube_log=.*|dir.roundcube_log=$S/rclog-dist|" "$PF_DEB" > "$S/pf-rc.conf"
rm -f "$C"
TLANIA_RC_ETC=$S/trc TLANIA_CONF=$S/tlania.conf MARIADB=$S/bin/mariadb SPOOL_DIR=$S/spool USERMOD=$S/bin/usermod SYSTEMCTL=$S/bin/systemctl \
    F2B_ETC=$S/f2b TLANIA_WEBMAIL_USER=nosuchuser-webmail TLANIA_RC_LOG=$S/rclog TLANIA_RC_TEMP=$S/rctemp TLANIA_PLATFORM_FILE=$S/pf-rc.conf bash "$SCRIPT" >/dev/null 2>&1
check "Roundcube dirs from the platform layer: Tlania config written" grep -q 'Tlania webmail' "$C"
check "Roundcube dirs from the platform layer: dir.roundcube_etc config untouched" cmp -s "$S/etc/config.inc.php" "$S/dist.orig"
check "FX-88 the jail reads the Tlania log directory, not dir.roundcube_log" grep -qx "logpath = $S/rclog/userlogins.log" "$S/f2b/jail.d/tlania-webmail.conf"
check "FX-88 nothing created in dir.roundcube_log" test ! -e "$S/rclog-dist"
# una clave de plataforma que no se puede leer: sale con 2, no se hace nada
grep -v '^group.web=' "$PF_DEB" > "$S/pf-nogroup.conf"
cp "$C" "$S/c.before"; : > "$S/calls.log"
out=$(PF=$S/pf-nogroup.conf run 2>&1); rc=$?
check "group.web missing: exit 2, the key is named ($out)" sh -c "[ $rc -eq 2 ] && echo '$out' | grep -q group.web"
check "group.web missing: nothing done" sh -c "[ ! -s '$S/calls.log' ] && cmp -s '$C' '$S/c.before'"
cp "$S/c.sec1" "$C"

# 2. MariaDB activa, sin esquema: base de datos, usuario (misma contraseña), esquema; trabajo eliminado
touch "$S/db_up"; : > "$S/mariadb.log"
out=$(run 2>&1); rc=$?
check "MariaDB up: exit 0 ($out)" test $rc -eq 0
check "password kept across runs" grep -q "mysql://roundcube:$pw@localhost/roundcubedb" "$C"
check "root password from tlania.conf, via MYSQL_PWD" grep -q "PWD=R00t-pw" "$S/mariadb.log"
check "root password never in argv" sh -c "! grep -E 'ARGS: .*R00t-pw.* PWD=' '$S/mariadb.log' | grep -q -- '-pR00t'"
check "database password never in argv" sh -c "! grep '^ARGS:' '$S/mariadb.log' | grep -q '$pw'"
check "creates roundcubedb utf8mb4" grep -q "CREATE DATABASE IF NOT EXISTS roundcubedb CHARACTER SET utf8mb4" "$S/mariadb.log"
check "creates/updates roundcube@localhost with the config password" grep -q "ALTER USER 'roundcube'@'localhost' IDENTIFIED BY '$pw';" "$S/mariadb.log"
check "grants only roundcubedb" grep -q "GRANT ALL PRIVILEGES ON roundcubedb.\* TO 'roundcube'@'localhost';" "$S/mariadb.log"
check "initial schema loaded into roundcubedb" grep -q "CREATE TABLE users" "$S/mariadb.log"
# regla de seguridad de root: el cliente que carga un archivo SQL se ejecuta con --sandbox (sin shell \!)
check "initial schema loaded with mariadb --sandbox" grep -q "^ARGS: -uroot --sandbox roundcubedb " "$S/mariadb.log"
check "firstboot job removed" test ! -e "$S/spool/roundcubedb_webmail.sh"

# 3. esquema presente: actualizado con updatedb.sh, no recargado
touch "$S/has_users"; : > "$S/mariadb.log"
run >/dev/null 2>&1
check "existing schema: updatedb.sh runs" grep -q -- "--package=roundcube" "$S/updatedb.log"
check "existing schema: updatedb.sh reads the Tlania settings (roundcubedb)" grep -q "RCUBE_CONFIG_PATH=$S/rcconf:$S/trc\$" "$S/updatedb.log"
check "existing schema: initial SQL not loaded again" sh -c "! grep -q 'CREATE TABLE users' '$S/mariadb.log'"

# 3b. configuración escrita por el paquete de Issabel 5 (sistema actualizado): sigue
# gestionada, se reescribe con el marcador nuevo y conserva contraseña y des_key
OLDPW=0123456789abcdef0123456789abcdef
cat > "$C" <<EOF
<?php
/* Issabel webmail: written by issabel-webmail-config (issabel-email_admin).
 * Rewritten on package updates while this line is present. */
\$config['db_dsnw'] = 'mysql://roundcube:$OLDPW@localhost/roundcubedb';
\$config['product_name'] = 'Old Webmail';
EOF
: > "$S/mariadb.log"
out=$(run 2>&1)
check "old package config: rewritten with the Tlania marker ($out)" grep -q 'Tlania webmail: written by tlania-webmail-config' "$C"
check "old package config: product name Tlania Webmail" grep -qx "\$config\['product_name'\] = 'Tlania Webmail';" "$C"
check "old package config: database password kept" grep -q "mysql://roundcube:$OLDPW@localhost/roundcubedb" "$C"
check "old package config: database user keeps its password" grep -q "ALTER USER 'roundcube'@'localhost' IDENTIFIED BY '$OLDPW';" "$S/mariadb.log"

# 3c. actualización desde una construcción que escribía sus ajustes en el config.inc.php de la distribución
# (antes del complemento (drop-in) RCUBE_CONFIG_PATH): falta el archivo de Tlania, el archivo antiguo con marcador se
# lee una vez para conservar la contraseña de la base de datos
LEGPW=fedcba9876543210fedcba9876543210
rm -f "$C"; cp "$S/etc/config.inc.php" "$S/dist.keep"
cat > "$S/etc/config.inc.php" <<EOF
<?php
/* Tlania webmail: written by tlania-webmail-config (tlania-email_admin). */
\$config['db_dsnw'] = 'mysql://roundcube:$LEGPW@localhost/roundcubedb';
EOF
cp "$S/etc/config.inc.php" "$S/leg.orig"; : > "$S/mariadb.log"
out=$(run 2>&1)
check "legacy marked distribution config: Tlania file written ($out)" grep -q 'Tlania webmail: written by tlania-webmail-config' "$C"
check "legacy marked distribution config: database password kept" grep -q "mysql://roundcube:$LEGPW@localhost/roundcubedb" "$C"
check "legacy marked distribution config: database user keeps its password" grep -q "ALTER USER 'roundcube'@'localhost' IDENTIFIED BY '$LEGPW';" "$S/mariadb.log"
check "legacy marked distribution config: distribution file still not written (R6)" cmp -s "$S/etc/config.inc.php" "$S/leg.orig"
# 3d. el config.inc.php de la distribución se personalizó a mano para roundcubedb (sin marcador) y
# no existe un archivo de Tlania: no se sustituye nada, no se toca el usuario de base de datos
rm -f "$C"
printf '<?php\n$config["db_dsnw"] = "mysql://roundcube:%s@localhost/roundcubedb";\n$config["skin"] = "mine";\n' "$LEGPW" > "$S/etc/config.inc.php"
cp "$S/etc/config.inc.php" "$S/leg2.orig"; : > "$S/mariadb.log"
out=$(run 2>&1)
check "customized distribution config: no Tlania file overrides it ($out)" test ! -e "$C"
check "customized distribution config: database user password not changed" sh -c "! grep -q 'ALTER USER' '$S/mariadb.log'"
check "customized distribution config: file untouched" cmp -s "$S/etc/config.inc.php" "$S/leg2.orig"
cp "$S/dist.keep" "$S/etc/config.inc.php"

# 4. una configuración hecha a mano se deja intacta
printf '<?php\n$config["db_dsnw"] = "mysql://me:secret@db/rc";\n' > "$C"
run >/dev/null 2>&1
check "hand-made config untouched" grep -q 'mysql://me:secret@db/rc' "$C"
# una configuración personalizada (marcador eliminado, como permite su encabezado) sigue funcionando:
# el usuario de base de datos roundcube y su contraseña no se tocan
printf '<?php\n$config["db_dsnw"] = "mysql://roundcube:%s@localhost/roundcubedb";\n' "$pw" > "$C"; : > "$S/mariadb.log"
run >/dev/null 2>&1
check "customized config: database user password not changed" sh -c "! grep -q 'ALTER USER' '$S/mariadb.log'"
check "customized config: file untouched" grep -q "roundcube:$pw@localhost" "$C"

# 4b. el directorio del spool pertenece a tlania-firstboot (una recomendación (Recommends) del
# framework, no una dependencia (Depends)). Configurado antes de desempaquetar tlania-firstboot (misma ejecución de apt) o
# sin él, el trabajo se descartaba ("database not configured") y la base de datos del webmail nunca se
# configuraba. El directorio se crea como el .dirs de firstboot (y como lo hace tlania-dbprocess).
mv "$C" "$S/c.saved"   # una instalación nueva (el archivo anterior está personalizado: sin paso de base de datos)
rm -rf "$S/spool"; db_was_up=0; [ -f "$S/db_up" ] && db_was_up=1; rm -f "$S/db_up"
out=$(run 2>&1); rc=$?
check "no spool directory, MariaDB down: exit 0 ($out)" test $rc -eq 0
check "no spool directory: created as a directory, mode 0755" sh -c "[ -d '$S/spool' ] && [ ! -L '$S/spool' ] && [ \"\$(stat -c %a '$S/spool')\" = 755 ]"
check "no spool directory: firstboot job queued" test -f "$S/spool/roundcubedb_webmail.sh"
rm -rf "$S/spool"; mkdir "$S/spool-target"; ln -s "$S/spool-target" "$S/spool"
out=$(run 2>&1); rc=$?
check "spool path is a symlink: nothing written through it, reported" sh -c "[ $rc -ne 0 ] && [ -z \"\$(ls -A '$S/spool-target')\" ]"
rm -f "$S/spool"; rmdir "$S/spool-target"; mkdir "$S/spool"
[ $db_was_up -eq 1 ] && touch "$S/db_up"
mv -f "$S/c.saved" "$C"

# 4c. el producto preconfigura roundcube/dbconfig-install en false, por lo que dbconfig-common
# conservaba un tipo de base de datos vacío en /etc/dbconfig-common/roundcube.conf. Cada configure de
# roundcube-core (una actualización de Debian 1.6.21 -> 1.6.22, una reinstalación) regenera debian-db.php a partir de él
# y ejecuta bin/update.sh solo sobre la configuración de la distribución: "ERROR: Configuration error. Unsupported
# database driver:" hacía fallar el postinst y todo apt-get posterior terminaba con 100. La base de datos del webmail
# se registra allí (y en debian-db.php) para que update.sh encuentre la misma base de datos.
D=$S/dbc/roundcube.conf; I=$S/etc/debian-db.php
check "RC-UPG MariaDB down (section 1): dbconfig file written before firstboot" grep -qx "dbc_dbtype='mysql'" "$D"
# una instalación nueva (el archivo de Tlania anterior ya está personalizado: sin paso de base de datos)
mv "$C" "$S/c.rcupg"
rm -f "$D" "$I"; : > "$S/ucf/hashfile"; : > "$S/calls.log"
out=$(run 2>&1); rc=$?
check "RC-UPG fresh: exit 0 ($out)" test $rc -eq 0
pw=$(sed -n "s|^\$config\['db_dsnw'\] = 'mysql://roundcube:\([0-9a-f]\{32\}\)@localhost/roundcubedb';$|\1|p" "$C")
for kv in "dbc_install='false'" "dbc_upgrade='false'" "dbc_remove='false'" "dbc_dbtype='mysql'" \
          "dbc_dbname='roundcubedb'" "dbc_dbuser='roundcube'" "dbc_dbpass='$pw'" "dbc_dbserver='localhost'" "dbc_dbport='3306'"; do
    check "RC-UPG fresh: dbconfig file has $(echo "$kv" | sed "s/$pw/<webmail password>/")" grep -qxF "$kv" "$D"
done
check "RC-UPG the password is the one of the webmail DSN" test -n "$pw"
check "RC-UPG dbconfig file root-only: mode 0600" test "$(stat -c %a "$D")" = 600
check "RC-UPG both files installed through ucf and registered for roundcube" \
    sh -c "grep -q 'ucf .* $D\$' '$S/calls.log' && grep -q 'ucf .* $I\$' '$S/calls.log' && grep -qx 'ucfr roundcube $D' '$S/calls.log' && grep -qx 'ucfr roundcube $I' '$S/calls.log'"
check "RC-UPG debian-db.php names mysql roundcubedb, user roundcube, the same password" \
    sh -c "grep -qx \"\\\$dbtype='mysql';\" '$I' && grep -qx \"\\\$dbname='roundcubedb';\" '$I' && grep -qx \"\\\$dbuser='roundcube';\" '$I' && grep -qx \"\\\$dbpass='$pw';\" '$I'"
check "RC-UPG debian-db.php mode 0640 (roundcube-core's)" test "$(stat -c %a "$I")" = 640
check "RC-UPG debian-db.php: php -l" php -l "$I"
# debian-db-roundcube.php (roundcube-core) convierte el include en el DSN que usa update.sh
dsn=$(php -r '$config = []; require $argv[1]; extract(["dbport" => $dbport]); if ($dbport != "") $dbport = ":$dbport"; echo "$dbtype://$dbuser:$dbpass@$dbserver$dbport/$dbname";' "$I" 2>&1)
check "RC-UPG the distribution DSN is the webmail database ($(echo "$dsn" | sed "s/$pw/<pw>/"))" test "$dsn" = "mysql://roundcube:$pw@localhost:3306/roundcubedb"
check "RC-UPG no temporary file left" sh -c "! ls -A '$S/dbc' '$S/etc' | grep -q '^\\.'"
# una instalación nueva en una sola ejecución de apt configura este paquete antes que roundcube-core; el
# script de configuración de roundcube-core (dbconfig-common, dbconfig-install false) dejó
# roundcube/internal/skip-preseed en true, por lo que su postinst tomaría las respuestas vacías de debconf en lugar de
# el archivo escrito aquí y reescribiría dbc_dbtype=''. Restablecimiento: dbconfig-common preconfigura debconf
# desde el archivo en su siguiente ejecución, como en cualquier configure posterior.
SKIP_LINE='debconf: roundcube-core roundcube/internal/skip-preseed boolean false'
check "RC-UPG B1 fresh: roundcube/internal/skip-preseed reset to false through stdin" grep -qxF "$SKIP_LINE" "$S/calls.log"
check "RC-UPG B1 fresh: debconf-set-selections gets no arguments (stdin only)" grep -qx 'debconf-set-selections ' "$S/calls.log"
check "RC-UPG B1 fresh: no other debconf answer set (never dbconfig-install/upgrade/remove)" \
    sh -c "[ \$(grep -c '^debconf: ' '$S/calls.log') -eq 1 ]"
# idempotente: no se reescribe nada cuando nada cambió
: > "$S/calls.log"; run >/dev/null 2>&1
check "RC-UPG second run: no ucf call" sh -c "! grep -q '^ucf' '$S/calls.log'"
# un sistema existente: el archivo que dbconfig-common escribió al instalar (tipo vacío), registrado en ucf
cat > "$D" <<'DBC'
# automatically generated by the maintainer scripts of roundcube
# for more information please read the dbconfig-common documentation.
dbc_install='false'
dbc_upgrade='true'
dbc_remove='true'
dbc_dbtype=''
dbc_dbuser=''
dbc_dbpass=''
dbc_dballow=''
dbc_dbserver='localhost'
dbc_dbport=''
dbc_dbname='roundcube'
dbc_dbadmin=''
dbc_basepath=''
dbc_ssl=''
dbc_authmethod_admin=''
dbc_authmethod_user=''
DBC
chmod 0600 "$D"; echo "$(md5sum < "$D" | cut -d' ' -f1)  $D" > "$S/ucf/hashfile"
printf "<?php\n\$dbuser='';\n\$dbtype='';\n" > "$I"; echo "$(md5sum < "$I" | cut -d' ' -f1)  $I" >> "$S/ucf/hashfile"
out=$(run 2>&1); rc=$?
check "RC-UPG existing system (empty type): exit 0 ($out)" test $rc -eq 0
check "RC-UPG existing system: settings replaced in place, comments and other settings kept" \
    sh -c "head -n 1 '$D' | grep -q 'maintainer scripts of roundcube' && sed -n 6p '$D' | grep -qx \"dbc_dbtype='mysql'\" && grep -qx \"dbc_dbadmin=''\" '$D' && [ \$(grep -c '^dbc_' '$D') -eq 15 ]"
check "RC-UPG existing system: dbconfig file names roundcubedb" grep -qx "dbc_dbname='roundcubedb'" "$D"
check "RC-UPG existing system: debian-db.php regenerated" grep -qx "\$dbtype='mysql';" "$I"
check "RC-UPG B1 existing system: skip-preseed reset" grep -qxF "$SKIP_LINE" "$S/calls.log"
# la contraseña del webmail nunca llega a una línea de comandos (ps, /proc/<pid>/cmdline): cada
# comando externo que ejecuta el script pasa antes por una simulación con registro al inicio del PATH; el archivo de dbconfig
# presente (tipo vacío) toma la ruta de reescritura que fusiona los ajustes en él
mkdir -p "$S/shim"; : > "$S/argv.log"
for c in sed awk mawk gawk grep cat cp mv rm mkdir mktemp chmod chown cmp md5sum od tr head tail \
         dirname basename readlink ls stat id printf echo env sh bash xargs cut sort uniq install touch; do
    real=$(type -P "$c") || continue
    printf '#!/bin/bash\nprintf "%%s\\n" "%s $*" >> %q\nexec %q "$@"\n' "$c" "$S/argv.log" "$real" > "$S/shim/$c"
    chmod +x "$S/shim/$c"
done
cat > "$D" <<'DBC'
dbc_install='false'
dbc_dbtype=''
dbc_dbname='roundcube'
DBC
echo "$(md5sum < "$D" | cut -d' ' -f1)  $D" > "$S/ucf/hashfile"
out=$(PATH=$S/shim:$PATH run 2>&1); rc=$?
check "RC-UPG B2 shim run: exit 0, dbconfig file rewritten ($out)" sh -c "[ $rc -eq 0 ] && grep -qx \"dbc_dbpass='$pw'\" '$D'"
check "RC-UPG B2 the shims saw the script's commands (sed, mktemp)" sh -c "grep -q '^sed ' '$S/argv.log' && grep -q '^mktemp ' '$S/argv.log'"
check "RC-UPG B2 the webmail password is in no command's argv" sh -c "[ -n '$pw' ] && ! grep -qF '$pw' '$S/argv.log'"
# un archivo de dbconfig modificado a mano (no lo que ucf escribió por última vez): se conserva, nunca una pregunta de ucf
printf "# local\ndbc_install='false'\ndbc_dbtype=''\n" > "$D"; cp "$D" "$S/d.hand"; : > "$S/calls.log"
out=$(run 2>&1); rc=$?
check "RC-UPG dbconfig file changed by hand: kept, reported, ucf not run ($out)" \
    sh -c "[ $rc -eq 0 ] && cmp -s '$D' '$S/d.hand' && ! grep -q '^ucf .* $D\$' '$S/calls.log'"
check "RC-UPG B1 dbconfig file changed by hand (no mysql type): debconf left alone" sh -c "! grep -q '^debconf' '$S/calls.log'"
# un archivo de dbconfig que apunta roundcube a otra base de datos (la del administrador): se deja como está
printf "dbc_install='true'\ndbc_dbtype='pgsql'\ndbc_dbname='roundcube'\ndbc_dbuser='roundcube'\n" > "$D"; cp "$D" "$S/d.other"
echo "$(md5sum < "$D" | cut -d' ' -f1)  $D" > "$S/ucf/hashfile"; : > "$S/calls.log"
out=$(run 2>&1)
check "RC-UPG dbconfig file of another database: left as it is ($out)" cmp -s "$D" "$S/d.other"
check "RC-UPG B1 dbconfig file of another database: debconf left alone" sh -c "! grep -q '^debconf' '$S/calls.log'"
# una configuración de Tlania personalizada (marcador eliminado): el administrador es dueño de los ajustes de la base de datos
rm -f "$D"; cp "$C" "$S/c.saved"; sed -i '/Tlania webmail: written by/d' "$C"
run >/dev/null 2>&1
check "RC-UPG customized Tlania config: no dbconfig file written" test ! -e "$D"
mv -f "$S/c.saved" "$C"
# los enlaces simbólicos nunca se escriben a través de ellos
ln -s "$S/d.other" "$D"
out=$(run 2>&1); rc=$?
printf "dbc_install='true'\ndbc_dbtype='pgsql'\ndbc_dbname='roundcube'\ndbc_dbuser='roundcube'\n" > "$S/d.expected"
check "RC-UPG dbconfig file is a symbolic link: not used, reported" sh -c "[ $rc -ne 0 ] && cmp -s '$S/d.other' '$S/d.expected'"
rm -f "$D"
# el dbconfig-generate-include real (dbconfig-common, instalado con roundcube-core) lee el
# archivo tal como se escribe aquí
if [ -x /usr/sbin/dbconfig-generate-include ]; then
    run >/dev/null 2>&1
    /usr/sbin/dbconfig-generate-include -a -f php "$D" > "$S/real-include.php" 2>/dev/null
    check "RC-UPG real dbconfig-generate-include: mysql roundcubedb" \
        sh -c "grep -qx \"\\\$dbtype='mysql';\" '$S/real-include.php' && grep -qx \"\\\$dbname='roundcubedb';\" '$S/real-include.php'"
else
    echo "SKIP: RC-UPG real dbconfig-generate-include (dbconfig-common not installed)"
fi
mv -f "$S/c.rcupg" "$C"

# 5. sin la acción del firewall de Tlania no se escribe ningún jail (fail2ban lo haría fallar)
rm -f "$S/f2b/jail.d/tlania-webmail.conf" "$S/f2b/action.d/nftables-tlania.conf"
run >/dev/null 2>&1
check "no nftables-tlania action: no jail" test ! -e "$S/f2b/jail.d/tlania-webmail.conf"

# 6. sin roundcubemail: no ocurre nada
rm "$S/rc/index.php"; : > "$S/calls.log"
out=$(run 2>&1); rc=$?
check "roundcubemail absent: exit 0, nothing done ($out)" sh -c "[ $rc -eq 0 ] && [ ! -s '$S/calls.log' ]"

echo
if [ $fails -gt 0 ]; then echo "$fails check(s) failed"; exit 1; fi
echo "all checks passed"
