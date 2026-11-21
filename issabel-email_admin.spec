%define modname email_admin

Summary: Issabel Email Module
Name: issabel-email_admin
Version: 5.0.0
Release: 16.1
License: GPL-2.0-only AND GPL-3.0-or-later
Group:   Applications/System
Source0: issabel-%{modname}-%{version}.tar.gz
BuildArch: noarch

%{!?_sysusersdir: %global _sysusersdir /usr/lib/sysusers.d}

# %%pre: rpm -q; %%post: systemd-sysusers, issabel-menumerge,
# issabel-dbprocess, installer.php como asterisk (setsid, runuser),
# issabel-email-config (postconf, postmap, postalias, awk, sed, cmp), systemctl
Requires(pre): coreutils
Requires(pre): rpm
Requires(post): issabel-framework >= 5.0.0-11
Requires(post): coreutils
Requires(post): diffutils
Requires(post): gawk
Requires(post): grep
Requires(post): sed
Requires(post): util-linux
Requires(post): php-cli
Requires(post): php-pdo
Requires(post): systemd
Requires(post): postfix
Requires(post): postfix-lmdb
Requires(post): cyrus-imapd
Requires(preun): issabel-framework >= 5.0.0-11
Requires: issabel-framework >= 5.0.0-11
# email_stats dibuja sus gráficos en el navegador con la copia del framework de
# Chart.js (libs/js/chart.js); sin php-jpgraph.

# Stack de correo (EL10): Postfix 3.8 con mapas lmdb (sin hash:/btree:), Cyrus
# IMAP 3.8 (cyr_quota, reconstruct, sockets en /run/cyrus), cuentas en la
# base SASL /etc/sasl2/sasldb2 (saslpasswd2 de cyrus-sasl) leída por
# Cyrus mediante el plugin auxprop sasldb: no se usa saslauthd.
Requires: postfix
Requires: postfix-lmdb
Requires: cyrus-imapd
# sieveshell (vacaciones, antispam) y la línea de comandos cyradm
Requires: cyrus-imapd-utils
Requires: cyrus-sasl
# sieveshell y el login de administración IMAP usan el mecanismo PLAIN
Requires: cyrus-sasl-plain
# Las estadísticas de email leen mail.* de /var/log/maillog (rsyslog.conf por defecto de EL10)
Requires: rsyslog
# /etc/cron.d/postfix_stats.cron
Requires: cronie
# Páginas PHP, los helpers privilegiados y los crons de root (PDO SQLite)
Requires: php-cli
Requires: php-pdo
# commands: runuser, setsid
Requires: util-linux
# posix_getgrnam() para el grupo sasldb2; make-dummy-cert para TLS de SMTP remoto
Requires: php-process
Requires: openssl
# Webmail (Email -> Webmail): el Roundcube de EPEL, configurado por issabel-webmail-config
Recommends: roundcubemail

# Opcional: el antispam se degrada con un aviso sin spamd/spamc (EPEL);
# php-pecl-imap (Remi; php-imap ya no existe en EL10) para las funciones IMAP.
# Las listas de correo (mailman) no están disponibles en EL10: Email list muestra un
# aviso y conserva sus datos.
Recommends: spamassassin
Recommends: php-pecl-imap

Obsoletes: elastix-email_admin

%description
Issabel Email Module

%prep
%setup -n %{name}-%{version}

%install
rm -rf %{buildroot}

# Módulos web (código propiedad de root) y el plugin de webmail de userlist
install -d %{buildroot}/var/www/html/modules/userlist/plugins/
for m in antispam email_accounts email_domains email_list email_relay email_stats remote_smtp vacations ; do
    mv modules/$m %{buildroot}/var/www/html/modules/
done
mv modules/userlist/plugins/webmail %{buildroot}/var/www/html/modules/userlist/plugins/
# Biblioteca del lado web de email_accounts, email_domains y email_list (ningún otro
# paquete la carga): vive en el árbol del módulo, no en /var/www/html/libs.
install -d %{buildroot}/var/www/html/modules/email_accounts/libs/
install -m 0644 setup/paloSantoEmail.class.php %{buildroot}/var/www/html/modules/email_accounts/libs/

# Bibliotecas propiedad de root (cyradm, sieve-php, validators) y scripts de root
# (crons): cargados por los helpers privilegiados, nunca desde /var/www/html.
install -d %{buildroot}/usr/share/issabel/libs/email/
install -m 0644 setup/usr/share/issabel/libs/email/* %{buildroot}/usr/share/issabel/libs/email/
install -d %{buildroot}/usr/share/issabel/email/
install -m 0755 setup/usr/share/issabel/email/* %{buildroot}/usr/share/issabel/email/

# Helpers privilegiados (se ejecutan como root mediante issabel-helper, que requiere
# 0755 root:root)
install -d %{buildroot}/usr/share/issabel/privileged/
install -m 0755 setup/usr/share/issabel/privileged/* %{buildroot}/usr/share/issabel/privileged/

# Ajustes de Postfix/Cyrus/SASL aplicados in situ por %%post
install -d %{buildroot}/usr/lib/issabel-email/
install -m 0755 setup/usr/lib/issabel-email/issabel-email-config %{buildroot}/usr/lib/issabel-email/
install -m 0644 setup/usr/lib/issabel-email/*.settings %{buildroot}/usr/lib/issabel-email/
install -m 0755 setup/usr/lib/issabel-email/issabel-webmail-config %{buildroot}/usr/lib/issabel-email/
install -d %{buildroot}%{_sysconfdir}/httpd/conf.d/
install -m 0644 setup/etc/httpd/conf.d/zz-issabel-webmail.conf %{buildroot}%{_sysconfdir}/httpd/conf.d/

# usuario de sistema spamfilter, filtro de contenido y cron de estadísticas
install -d %{buildroot}%{_sysusersdir}/
install -m 0644 setup/usr/lib/sysusers.d/issabel-email.conf %{buildroot}%{_sysusersdir}/
install -d %{buildroot}/usr/local/bin/
install -m 0755 setup/usr/local/bin/spamfilter.sh %{buildroot}/usr/local/bin/
install -d %{buildroot}%{_sysconfdir}/cron.d/
install -m 0644 setup/stats/postfix_stats.cron %{buildroot}%{_sysconfdir}/cron.d/
# lo escribe vacationconfig create_cron al activar las vacaciones: %ghost para que tenga dueño
touch %{buildroot}%{_sysconfdir}/cron.d/vacations

# El instalador solo necesita setup/db, setup/installer.php y menu.xml.
install -d %{buildroot}/usr/share/issabel/module_installer/%{name}-%{version}-%{release}/setup/
cp -a setup/db %{buildroot}/usr/share/issabel/module_installer/%{name}-%{version}-%{release}/setup/
install -m 0644 setup/installer.php %{buildroot}/usr/share/issabel/module_installer/%{name}-%{version}-%{release}/setup/
install -m 0644 menu.xml %{buildroot}/usr/share/issabel/module_installer/%{name}-%{version}-%{release}/

%pre
mkdir -p /usr/share/issabel/module_installer/%{name}-%{version}-%{release}/
touch /usr/share/issabel/module_installer/%{name}-%{version}-%{release}/preversion_%{modname}.info
if [ $1 -eq 2 ]; then
    rpm -q --queryformat='%%{VERSION}-%%{RELEASE}' %{name} > /usr/share/issabel/module_installer/%{name}-%{version}-%{release}/preversion_%{modname}.info
fi

%post
pathModule="/usr/share/issabel/module_installer/%{name}-%{version}-%{release}"
preversion=$(cat "$pathModule/preversion_%{modname}.info" 2>/dev/null)
rm -f "$pathModule/preversion_%{modname}.info"

# usuario spamfilter; postfix se une al grupo mail para /run/cyrus/socket/lmtp
systemd-sysusers %{_sysusersdir}/issabel-email.conf || :

# Agregar el módulo a los menús de Issabel.
issabel-menumerge "$pathModule/menu.xml"

if [ $1 -eq 1 ]; then #install
    issabel-dbprocess "install" "$pathModule/setup/db"
elif [ $1 -eq 2 ]; then #update
    issabel-dbprocess "update" "$pathModule/setup/db" "$preversion"
fi

# email.db pertenece a asterisk: el instalador se ejecuta como asterisk, sin
# shell, en su propia sesión.
if ! setsid -w runuser -u asterisk -- /usr/bin/php "$pathModule/setup/installer.php" ; then
    echo "WARNING: $pathModule/setup/installer.php reported errors" >&2
fi

# Ajustes que Issabel necesita, aplicados in situ al main.cf de la distribución,
# imapd.conf y cyrus.conf (la primera instalación conserva respaldos *.issabel-orig);
# mapas network_table, virtual y aliases (lmdb); sasldb2 root:mail 0640.
if [ $1 -eq 1 ]; then
    /usr/lib/issabel-email/issabel-email-config install || :
else
    /usr/lib/issabel-email/issabel-email-config upgrade || :
fi

# Las unidades se habilitan, nunca se inician aquí (las construcciones de imagen no tienen
# systemd en ejecución); los servicios en ejecución toman los nuevos ajustes.
systemctl enable cyrus-imapd.service postfix.service rsyslog.service >/dev/null 2>&1 || :
systemctl try-restart cyrus-imapd.service postfix.service >/dev/null 2>&1 || :

# Webmail: base de datos, configuración y permisos de Roundcube (sin efecto sin
# roundcubemail; encolado para firstboot mientras MariaDB está detenida)
/usr/lib/issabel-email/issabel-webmail-config || :

%triggerin -- roundcubemail
# roundcubemail instalado o actualizado después de este paquete: configurarlo (de nuevo)
/usr/lib/issabel-email/issabel-webmail-config || :

%preun
# Tlania bridge (T7.2): skip the uninstall actions while tlania-migrate-from-issabel --prepare
# marks the move to the tlania-* package that obsoletes this one (it keeps this state)
[ -e /var/lib/tlania/migrating ] && exit 0
if [ $1 -eq 0 ] ; then # Validation for desinstall this rpm
  pathModule="/usr/share/issabel/module_installer/%{name}-%{version}-%{release}"
  echo "Delete Email menus"
  issabel-menuremove "%{modname}"

  echo "Dump and delete %{name} databases"
  issabel-dbprocess "delete" "$pathModule/setup/db"

  # crons escritos en tiempo de ejecución por los helpers de vacaciones y antispam: sus
  # scripts desaparecen con el paquete
  rm -f /etc/cron.d/vacations /etc/cron.d/checkSpamFolder.cron
fi

%files
%defattr(-, root, root, -)
/var/www/html/modules/antispam
/var/www/html/modules/email_accounts
/var/www/html/modules/email_domains
/var/www/html/modules/email_list
/var/www/html/modules/email_relay
/var/www/html/modules/email_stats
/var/www/html/modules/remote_smtp
/var/www/html/modules/vacations
/var/www/html/modules/userlist/plugins/webmail
/usr/share/issabel/module_installer/*
%dir /usr/share/issabel/libs
%dir /usr/share/issabel/libs/email
%attr(0644, root, root) /usr/share/issabel/libs/email/*
%dir /usr/share/issabel/email
%attr(0755, root, root) /usr/share/issabel/email/*
%attr(0755, root, root) /usr/share/issabel/privileged/*
%dir /usr/lib/issabel-email
%attr(0755, root, root) /usr/lib/issabel-email/issabel-email-config
%attr(0644, root, root) /usr/lib/issabel-email/*.settings
%attr(0755, root, root) /usr/lib/issabel-email/issabel-webmail-config
%config(noreplace) %attr(0644, root, root) %{_sysconfdir}/httpd/conf.d/zz-issabel-webmail.conf
%attr(0644, root, root) %{_sysusersdir}/issabel-email.conf
%attr(0755, root, root) /usr/local/bin/spamfilter.sh
%attr(0644, root, root) %{_sysconfdir}/cron.d/postfix_stats.cron
%ghost %config(noreplace) %attr(0644, root, root) %{_sysconfdir}/cron.d/vacations

%changelog
* Sat Nov 21 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-16.1
- Bridge release before the move to Tlania 0.1.0 alpha: while
  /var/lib/tlania/migrating exists (tlania-migrate-from-issabel --prepare)
  %%preun keeps the email menus and the vacation/antispam crons
  when the tlania-* package obsoletes this one. A plain erase still cleans up.

* Sat Nov 21 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-16
- License tag in SPDX form (GPL-2.0-only AND GPL-3.0-or-later), matching the license texts and source headers.
- /etc/cron.d/vacations (written by vacationconfig when vacations are enabled)
  is owned by the package as %%ghost %%config(noreplace): rpm -qf names its
  owner; the package still never writes it. tests/e1_packaging_test.sh: the
  last checks ran after the summary exit and could never fail.
- tests/e1_packaging_test.sh also pins the %%install touch of the %%ghost
  /etc/cron.d/vacations and the SPDX License tag.

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-15
- Erase removes /etc/cron.d/vacations and checkSpamFolder.cron (their scripts
  are removed with the package).

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-14
- Authenticated mail submission: postfix submission service (TCP 587,
  STARTTLS required) with SASL PLAIN/LOGIN against the mailbox sasldb, so mail
  clients outside the local networks can send. Port 25 is unchanged.

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-13
- EL8 configurations: hash:/btree: maps in main.cf become lmdb: (EL10
  postfix has no Berkeley DB) and existing map files are rebuilt.
- Cyrus autocreated folders are named "Spam", like the antispam folder.

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-12
- Mailbox passwords are no longer copied in clear into email.db (only
  sasldb2 keeps them); existing copies are removed. The Spam folder is
  subscribed by the Cyrus admin acting for the user. Account CSV exports no
  longer contain passwords.
- The remote SMTP password is kept only in /etc/postfix/sasl/passwd (root);
  an empty password field keeps it (remotesmtp --keep-password).

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-11
- Webmail: a customized Roundcube config keeps its database user password.

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-10
- Webmail: failed logins are logged and the fail2ban jail roundcube-auth
  bans them through the Issabel firewall.

* Thu Nov 19 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-9
- Webmail (Email -> Webmail, /mail/): the EPEL Roundcube (Recommends:
  roundcubemail) set up by issabel-webmail-config: database roundcubedb, local
  IMAP/SMTP, only public_html served; also on roundcubemail install/update.

* Wed Nov 18 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-8
- email_accounts: the CSV export quotes every cell (RFC 4180); a password
  with a comma or quote is imported back unchanged.

* Wed Nov 18 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-7
- jQuery 3: antispam and remote_smtp: jquery.ibutton (uses $.browser,
  removed in jQuery 3) replaced by a small on/off switch; module JS ported
  to jQuery 3.
- Requires issabel-framework >= 5.0.0-11 (jQuery 3.7.1, jQuery UI 1.14.2).

* Wed Nov 18 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-6
- vacations: report a missing Cyrus admin password instead of logging in
  with an empty one (framework no longer falls back to "palosanto").
- spamconfig --disablespamfilter removes the smtp/inet content_filter and
  reloads Postfix (mail kept going to the stopped spamassassin filter).

* Tue Nov 17 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-5
- email_stats: charts drawn in the browser with the framework's Chart.js
  4.6.1 instead of JpGraph PNGs (requires issabel-framework >= 5.0.0-9).

* Mon Nov 16 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-4
- imapd.conf: servername example.com (SASL realm of the cyrus admin).
- cyrus.conf: comment out the Cyrus http/https services, which bound
  [::]:80 and [::]:443 and took https://localhost away from Apache.

* Sun Nov 15 2026 Evert Daniel Romero Garrido <taniapbx@gmail.com> - 5.0.0-3
- EL10 packaging: Requires postfix, postfix-lmdb, cyrus-imapd,
  cyrus-imapd-utils, cyrus-sasl, cyrus-sasl-plain, rsyslog, cronie,
  issabel-framework >= 5.0.0-9, php-cli, php-pdo, util-linux; spamassassin
  and php-pecl-imap are Recommends; no php-imap, mailman, php-jpgraph,
  php-PHPMailer, saslauthd or file requires.
- %%post: no /tmp/new_module, no /etc/hosts edit, no wholesale replacement
  of main.cf, imapd.conf and cyrus.conf: issabel-email-config applies the
  Issabel settings in place (postconf -e, keyed edits) with lmdb maps,
  lmtp over /run/cyrus/socket/lmtp and sasldb auxprop on
  /etc/sasl2/sasldb2 (root:mail 0640); first install keeps *.issabel-orig
  backups. No shipped virtual.db: postmap lmdb at %%post.
- spamfilter user from sysusers.d (postfix joins the mail group);
  installer.php runs as asterisk (setsid/runuser, PDO, idempotent);
  root libraries in /usr/share/issabel/libs/email, root crons in
  /usr/share/issabel/email; %%files lists only this package's files;
  queryformat escaped. spamfilter.sh delivers unchanged without spamc.
