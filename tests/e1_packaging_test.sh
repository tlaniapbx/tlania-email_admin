#!/bin/bash
# Comprobaciones estáticas de empaquetado de tlania-email_admin en EL10 (AlmaLinux 10,
# postfix lmdb, cyrus-imapd 3.8, systemd). Uso: bash tests/e1_packaging_test.sh
# (sale con 1 ante cualquier FAIL). EMAIL_TEST_ROOT=/path/to/tree comprueba otro árbol.
set -u

REPO=${EMAIL_TEST_ROOT:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}
SPEC=$REPO/tlania-email_admin.spec

fails=0
pass() { echo "PASS: $*"; }
fail() { echo "FAIL: $*"; fails=$((fails + 1)); }
check() { local d=$1; shift; if "$@" >/dev/null 2>&1; then pass "$d"; else fail "$d"; fi; }
refute() { local d=$1; shift; if "$@" >/dev/null 2>&1; then fail "$d"; else pass "$d"; fi; }

# Spec sin %changelog (el historial puede mencionar cosas eliminadas).
BODY=$(mktemp)
trap 'rm -f "$BODY"' EXIT
sed '/^%changelog/,$d' "$SPEC" > "$BODY"
FILES=$(sed -n '/^%files/,/^%changelog/p' "$SPEC")
INSTALL=$(sed -n '/^%install/,/^%pre$/p' "$SPEC")
POST=$(sed -n '/^%post$/,/^%preun/p' "$SPEC")
REQ='^Requires(\([a-z,]+\))?:[[:space:]]*'

# --- dependencies ---
for pkg in cyrus-imapd cyrus-imapd-utils cyrus-sasl cyrus-sasl-plain postfix postfix-lmdb rsyslog php-cli php-pdo util-linux; do
    check "spec: Requires $pkg" grep -Eq "^Requires:[[:space:]]*$pkg([[:space:]]|$)" "$BODY"
done
check "spec: Requires tlania-framework >= 5.0.0-11" grep -Eq "^Requires:[[:space:]]*tlania-framework >= 5\.0\.0-11" "$BODY"
for pkg in php-pecl-imap spamassassin; do
    refute "spec: $pkg is not a hard Requires" grep -Eq "$REQ$pkg([[:space:]]|$)" "$BODY"
    check "spec: $pkg is Recommends" grep -Eq "^Recommends:[[:space:]]*$pkg([[:space:]]|$)" "$BODY"
done
for pkg in php-imap mailman php-jpgraph php-PHPMailer cyrus-sasl-md5; do
    refute "spec: no dependency on $pkg" grep -Eq "^(Requires|Recommends)(\([a-z,]+\))?:[[:space:]]*$pkg([[:space:]]|$|[[:space:]]*>)" "$BODY"
done
refute "spec: no file requires" grep -Eq "$REQ/" "$BODY"
refute "spec: no saslauthd dependency or unit" grep -Eq "^(Requires|Recommends).*saslauthd|systemctl.*saslauthd" "$BODY"

# --- scriptlets ---
refute "spec: no /tmp/ paths" grep -q '/tmp/' "$BODY"
refute "spec: no chkconfig, service or init.d" grep -Eq 'chkconfig|init\.d|(^|[;&|[:space:]])service[[:space:]]+[a-z]' "$BODY"
refute "spec: no /etc/hosts edit" grep -q '/etc/hosts' "$BODY"
refute "spec: no sed -i in scriptlets" grep -Eq 'sed[[:space:]]+-[a-z]*i' "$BODY"
refute "spec: no useradd" grep -q 'useradd' "$BODY"
check "spec: %pre queryformat escaped" grep -q "queryformat='%%{VERSION}-%%{RELEASE}'" "$BODY"
refute "spec: no unescaped queryformat" grep -q "queryformat='%{VERSION}" "$BODY"
check "spec: installer.php runs as asterisk without a shell" \
    grep -Eq 'setsid -w runuser -u asterisk -- /usr/bin/php [^ ]*/setup/installer\.php' <<<"$POST"
refute "spec: installer.php never runs as root through php" grep -Eq '^[[:space:]]*php[[:space:]]' "$BODY"
check "spec: tlania-menumerge in %post" grep -q 'tlania-menumerge' <<<"$POST"
check "spec: tlania-dbprocess install and update" bash -c 'grep -q "tlania-dbprocess \"install\"" <<<"$1" && grep -q "tlania-dbprocess \"update\"" <<<"$1"' _ "$POST"
check "spec: systemd-sysusers for tlania-email.conf" grep -q 'systemd-sysusers %{_sysusersdir}/tlania-email.conf' <<<"$POST"
check "spec: tlania-email-config install on first install" grep -q 'tlania-email-config install' <<<"$POST"
check "spec: tlania-email-config upgrade on upgrade" grep -q 'tlania-email-config upgrade' <<<"$POST"
refute "spec: config files not replaced wholesale" grep -Eq '(cp|mv)[[:space:]].*(main\.cf|imapd\.conf|cyrus\.conf)' "$BODY"
refute "spec: no *.tlania config copies" grep -Eq '\.conf\.tlania|main\.cf\.tlania' "$BODY"
check "spec: enables cyrus-imapd and postfix" grep -Eq 'systemctl enable cyrus-imapd\.service postfix\.service' <<<"$POST"
refute "spec: never starts units in %post" grep -Eq 'systemctl (start|restart|enable --now)' <<<"$POST"
refute "spec: no chown user.group syntax or chown -R" grep -Eq 'chown[[:space:]].*(asterisk\.asterisk|-R)' "$BODY"
check "spec: Release 17" grep -Eq '^Release:[[:space:]]*17$' "$SPEC"
# D5: the package continues the version line of its old name, which it obsoletes below
# this Version-Release and provides (a dnf upgrade replaces the old package).
VR="$(sed -n 's/^Version:[[:space:]]*//p' "$SPEC")-$(sed -n 's/^Release:[[:space:]]*//p' "$SPEC")"
SUFFIX=$(sed -n 's/^Name:[[:space:]]*tlania-//p' "$SPEC")
OLDNAME=$(sed -n "s/^Obsoletes:[[:space:]]*\([a-z]*-$SUFFIX\)[[:space:]]*<[[:space:]]*$VR\$/\1/p" "$SPEC")
check "spec: Obsoletes <old>-$SUFFIX < $VR" test -n "$OLDNAME" -a "$OLDNAME" != "tlania-$SUFFIX"
check "spec: Provides $OLDNAME = %{version}-%{release}" grep -qx "Provides: $OLDNAME = %{version}-%{release}" "$SPEC"
# Webmail (Roundcube): entrada de menú, dependencia débil, configuración al instalar y al
# instalar/actualizar roundcubemail, solo public_html publicado en /mail
check "menu: Email -> Webmail framed at /mail/" grep -Eq 'menuid="webmail".*parent="email_admin".*link="/mail/"' "$REPO/menu.xml"
check "spec: Recommends roundcubemail" grep -Eq '^Recommends:[[:space:]]*roundcubemail$' "$SPEC"
check "spec: %triggerin -- roundcubemail runs tlania-webmail-config" \
    sh -c "grep -A3 '^%triggerin -- roundcubemail' '$SPEC' | grep -q '/usr/lib/tlania-email/tlania-webmail-config'"
# Debian roundcube serves /var/lib/roundcube/public_html (its own conf uses /roundcube)
check "apache2: /mail serves only Roundcube public_html (conf-available)" \
    grep -Eq '^[[:space:]]*Alias /mail /var/lib/roundcube/public_html$' "$REPO/setup/etc/apache2/conf-available/zz-tlania-webmail.conf"
refute "no EL httpd conf.d left" test -e "$REPO/setup/etc/httpd/conf.d/zz-tlania-webmail.conf"
check "spec: changelog entry 5.0.0-3" grep -Eq '^\* .* - 5\.0\.0-3$' "$SPEC"

# --- %install / %files ---
refute "%files: does not claim /var/www/html/*" grep -Eq '^(%\{_localstatedir\}|/var)/www/html/\*' <<<"$FILES"
refute "%files: nothing in /var/www/html/libs" grep -q '/var/www/html/libs' <<<"$FILES"
refute "%install: nothing in /var/www/html/libs" grep -Eq '^[^#]*/var/www/html/libs' <<<"$INSTALL"
refute "%files: no root scripts in /var/www" grep -Eq '^[^#]*/var/www/[a-zA-Z_]+\.php' <<<"$FILES"
for m in antispam email_accounts email_domains email_list email_relay email_stats remote_smtp vacations; do
    check "%files: module $m" grep -Eq "^/var/www/html/modules/$m$" <<<"$FILES"
    check "module $m exists in the tree" test -d "$REPO/modules/$m"
done
check "%files: webmail plugin of userlist only" grep -Eq '^/var/www/html/modules/userlist/plugins/webmail$' <<<"$FILES"
refute "%files: does not own userlist itself" grep -Eq '^/var/www/html/modules/userlist/?$' <<<"$FILES"
check "%files: root libraries 0644" grep -Eq '^%attr\(0644, root, root\) /usr/share/tlania/libs/email/\*' <<<"$FILES"
check "%files: root scripts 0755" grep -Eq '^%attr\(0755, root, root\) /usr/share/tlania/email/\*' <<<"$FILES"
check "%files: privileged helpers 0755" grep -Eq '^%attr\(0755, root, root\) /usr/share/tlania/privileged/\*' <<<"$FILES"
check "%files: tlania-email-config 0755" grep -Eq '^%attr\(0755, root, root\) /usr/lib/tlania-email/tlania-email-config' <<<"$FILES"
check "%files: settings 0644" grep -Eq '^%attr\(0644, root, root\) /usr/lib/tlania-email/\*\.settings' <<<"$FILES"
check "%files: sysusers.d file" grep -Eq '%\{_sysusersdir\}/tlania-email\.conf' <<<"$FILES"
check "%files: stats cron 0644" grep -Eq '^%attr\(0644, root, root\) %\{_sysconfdir\}/cron\.d/postfix_stats\.cron' <<<"$FILES"
check "%files: spamfilter.sh 0755" grep -Eq '^%attr\(0755, root, root\) /usr/local/bin/spamfilter\.sh' <<<"$FILES"
refute "%files: no virtual.db" grep -q 'virtual.db' <<<"$FILES"
refute "%files: no distro config files" grep -Eq '/etc/(postfix|imapd|cyrus)' <<<"$FILES"
check "%install: root libs from setup/usr/share/tlania/libs/email" grep -q 'setup/usr/share/tlania/libs/email/\*' <<<"$INSTALL"
check "%install: root scripts from setup/usr/share/tlania/email" grep -q 'setup/usr/share/tlania/email/\*' <<<"$INSTALL"
check "%install: module installer gets setup/db" grep -q 'cp -a setup/db' <<<"$INSTALL"

# --- tree ---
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
# the sasldb path is the platform's (file.sasldb), set by tlania-email-config, never a literal here
refute "imapd settings: no literal sasl_sasldb_path" grep -Eq "^[a-z]+[[:space:]]+sasl_sasldb_path" "$REPO/setup/usr/lib/tlania-email/imapd.settings"
check "tlania-email-config sets sasl_sasldb_path from file.sasldb" bash -c 'grep -q "P_SASLDB=\$(platform_get file.sasldb)" "$1" && grep -q "imapd_edit \"\$IMAPD_CONF\" sasl_sasldb_path \"\$P_SASLDB\" set" "$1"' _ "$REPO/setup/usr/lib/tlania-email/tlania-email-config"
check "tlania-email-config: bash -n" bash -n "$REPO/setup/usr/lib/tlania-email/tlania-email-config"
check "tlania-email-config: uses postconf -e" grep -q -- '-e "$name = $value"' "$REPO/setup/usr/lib/tlania-email/tlania-email-config"
check "tlania-email-config: postmap lmdb" grep -q 'POSTMAP" "lmdb:' "$REPO/setup/usr/lib/tlania-email/tlania-email-config"
check "sysusers: spamfilter user" grep -Eq '^u spamfilter ' "$REPO/setup/usr/lib/sysusers.d/tlania-email.conf"
# submission smtpd (user postfix) reads /etc/sasldb2, root:sasl 0640 on Debian
check "sysusers: postfix in group sasl" grep -Eq '^m postfix sasl$' "$REPO/setup/usr/lib/sysusers.d/tlania-email.conf"
check "cron: stats from /usr/share/tlania/email/postfix_stats.php" grep -q ' root /usr/bin/php -q /usr/share/tlania/email/postfix_stats.php$' "$REPO/setup/stats/postfix_stats.cron"
check "spamfilter.sh: bash -n" bash -n "$REPO/setup/usr/local/bin/spamfilter.sh"
check "spamfilter.sh: delivers without spamc" grep -q 'exec /usr/sbin/sendmail -i "$@"' "$REPO/setup/usr/local/bin/spamfilter.sh"
check "installer.php: php -l" php -l "$REPO/setup/installer.php"
refute "installer.php: no /tmp/new_module" grep -q '/tmp/new_module' "$REPO/setup/installer.php"
check "menu.xml: well-formed" php -r 'exit(simplexml_load_file($argv[1]) === FALSE ? 1 : 0);' "$REPO/menu.xml"
for id in email_admin email_domains email_accounts email_relay antispam remote_smtp email_list email_stats vacations; do
    check "menu.xml: keeps menuid $id" grep -q "menuid=\"$id\"" "$REPO/menu.xml"
done

# erase elimina los crons que escribieron los helpers (sus scripts ya no existen)
check "%preun removes the run-time crons on erase" sh -c "sed -n '/^%preun/,/^%files/p' '$SPEC' | grep -q 'rm -f /etc/cron.d/vacations /etc/cron.d/checkSpamFolder.cron'"
# /etc/cron.d/vacations is written at run time (vacationconfig create_cron) but has an owner
# package: rpm -qf names it and the package never writes it (T2.4)
check "spec: /etc/cron.d/vacations owned as %ghost %config(noreplace) 0644" \
    grep -qxF '%ghost %config(noreplace) %attr(0644, root, root) %{_sysconfdir}/cron.d/vacations' <<<"$FILES"
# a %ghost must exist in the buildroot for rpmbuild to record it
check "spec: %install creates the %ghost /etc/cron.d/vacations in the buildroot" \
    grep -qxF 'touch %{buildroot}%{_sysconfdir}/cron.d/vacations' <<<"$INSTALL"
# SPDX License tag matching the license texts and the source headers
check "spec: License tag in SPDX form" grep -qx 'License: GPL-2.0-only AND GPL-3.0-or-later' "$BODY"

echo
if [ $fails -gt 0 ]; then echo "$fails check(s) failed"; exit 1; fi

echo "all checks passed"
