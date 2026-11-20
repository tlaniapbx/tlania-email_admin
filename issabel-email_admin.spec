%define modname email_admin

Summary: Issabel Email Module
Name: issabel-email_admin
Version: 5.0.0
Release: 15
License: GPL
Group:   Applications/System
Source0: issabel-%{modname}-%{version}.tar.gz
BuildArch: noarch

%{!?_sysusersdir: %global _sysusersdir /usr/lib/sysusers.d}

# %%pre: rpm -q; %%post: systemd-sysusers, issabel-menumerge,
# issabel-dbprocess, installer.php as asterisk (setsid, runuser),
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
# email_stats draws its charts in the browser with the framework copy of
# Chart.js (libs/js/chart.js); no php-jpgraph.

# Mail stack (EL10): Postfix 3.8 with lmdb maps (no hash:/btree:), Cyrus
# IMAP 3.8 (cyr_quota, reconstruct, /run/cyrus sockets), accounts in the
# SASL database /etc/sasl2/sasldb2 (saslpasswd2 from cyrus-sasl) read by
# Cyrus through the sasldb auxprop plugin: saslauthd is not used.
Requires: postfix
Requires: postfix-lmdb
Requires: cyrus-imapd
# sieveshell (vacations, antispam) and the cyradm command line
Requires: cyrus-imapd-utils
Requires: cyrus-sasl
# sieveshell and the IMAP admin login use the PLAIN mechanism
Requires: cyrus-sasl-plain
# Email stats read mail.* from /var/log/maillog (EL10 default rsyslog.conf)
Requires: rsyslog
# /etc/cron.d/postfix_stats.cron
Requires: cronie
# PHP pages, the privileged helpers and the root crons (PDO SQLite)
Requires: php-cli
Requires: php-pdo
# commands: runuser, setsid
Requires: util-linux
# posix_getgrnam() for the sasldb2 group; make-dummy-cert for remote SMTP TLS
Requires: php-process
Requires: openssl
# Webmail (Email -> Webmail): the EPEL Roundcube, set up by issabel-webmail-config
Recommends: roundcubemail

# Optional: antispam degrades with a notice without spamd/spamc (EPEL);
# php-pecl-imap (Remi; php-imap is gone from EL10) for the IMAP functions.
# Mailing lists (mailman) are not available on EL10: Email list shows a
# notice and keeps its data.
Recommends: spamassassin
Recommends: php-pecl-imap

Obsoletes: elastix-email_admin

%description
Issabel Email Module

%prep
%setup -n %{name}-%{version}

%install
rm -rf %{buildroot}

# Web modules (root-owned code) and the webmail plugin of userlist
install -d %{buildroot}/var/www/html/modules/userlist/plugins/
for m in antispam email_accounts email_domains email_list email_relay email_stats remote_smtp vacations ; do
    mv modules/$m %{buildroot}/var/www/html/modules/
done
mv modules/userlist/plugins/webmail %{buildroot}/var/www/html/modules/userlist/plugins/
# Web-side library of email_accounts, email_domains and email_list (no other
# package loads it): lives in the module tree, not in /var/www/html/libs.
install -d %{buildroot}/var/www/html/modules/email_accounts/libs/
install -m 0644 setup/paloSantoEmail.class.php %{buildroot}/var/www/html/modules/email_accounts/libs/

# Root-owned libraries (cyradm, sieve-php, validators) and root scripts
# (crons): loaded by the privileged helpers, never from /var/www/html.
install -d %{buildroot}/usr/share/issabel/libs/email/
install -m 0644 setup/usr/share/issabel/libs/email/* %{buildroot}/usr/share/issabel/libs/email/
install -d %{buildroot}/usr/share/issabel/email/
install -m 0755 setup/usr/share/issabel/email/* %{buildroot}/usr/share/issabel/email/

# Privileged helpers (run as root through issabel-helper, which requires
# 0755 root:root)
install -d %{buildroot}/usr/share/issabel/privileged/
install -m 0755 setup/usr/share/issabel/privileged/* %{buildroot}/usr/share/issabel/privileged/

# Postfix/Cyrus/SASL settings applied in place by %%post
install -d %{buildroot}/usr/lib/issabel-email/
install -m 0755 setup/usr/lib/issabel-email/issabel-email-config %{buildroot}/usr/lib/issabel-email/
install -m 0644 setup/usr/lib/issabel-email/*.settings %{buildroot}/usr/lib/issabel-email/
install -m 0755 setup/usr/lib/issabel-email/issabel-webmail-config %{buildroot}/usr/lib/issabel-email/
install -d %{buildroot}%{_sysconfdir}/httpd/conf.d/
install -m 0644 setup/etc/httpd/conf.d/zz-issabel-webmail.conf %{buildroot}%{_sysconfdir}/httpd/conf.d/

# spamfilter system user, content filter and stats cron
install -d %{buildroot}%{_sysusersdir}/
install -m 0644 setup/usr/lib/sysusers.d/issabel-email.conf %{buildroot}%{_sysusersdir}/
install -d %{buildroot}/usr/local/bin/
install -m 0755 setup/usr/local/bin/spamfilter.sh %{buildroot}/usr/local/bin/
install -d %{buildroot}%{_sysconfdir}/cron.d/
install -m 0644 setup/stats/postfix_stats.cron %{buildroot}%{_sysconfdir}/cron.d/

# The installer only needs setup/db, setup/installer.php and menu.xml.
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

# spamfilter user; postfix joins the mail group for /run/cyrus/socket/lmtp
systemd-sysusers %{_sysusersdir}/issabel-email.conf || :

# Add module to Issabel menus.
issabel-menumerge "$pathModule/menu.xml"

if [ $1 -eq 1 ]; then #install
    issabel-dbprocess "install" "$pathModule/setup/db"
elif [ $1 -eq 2 ]; then #update
    issabel-dbprocess "update" "$pathModule/setup/db" "$preversion"
fi

# email.db belongs to asterisk: the installer runs as asterisk, without a
# shell, in its own session.
if ! setsid -w runuser -u asterisk -- /usr/bin/php "$pathModule/setup/installer.php" ; then
    echo "WARNING: $pathModule/setup/installer.php reported errors" >&2
fi

# Settings Issabel needs, applied in place to the distribution main.cf,
# imapd.conf and cyrus.conf (first install keeps *.issabel-orig backups);
# network_table, virtual and aliases maps (lmdb); sasldb2 root:mail 0640.
if [ $1 -eq 1 ]; then
    /usr/lib/issabel-email/issabel-email-config install || :
else
    /usr/lib/issabel-email/issabel-email-config upgrade || :
fi

# Units are enabled, never started here (image builds have no running
# systemd); running services pick up the new settings.
systemctl enable cyrus-imapd.service postfix.service rsyslog.service >/dev/null 2>&1 || :
systemctl try-restart cyrus-imapd.service postfix.service >/dev/null 2>&1 || :

# Webmail: Roundcube database, configuration and permissions (no-op without
# roundcubemail; queued for firstboot while MariaDB is stopped)
/usr/lib/issabel-email/issabel-webmail-config || :

%triggerin -- roundcubemail
# roundcubemail installed or updated after this package: set it up (again)
/usr/lib/issabel-email/issabel-webmail-config || :

%preun
if [ $1 -eq 0 ] ; then # Validation for desinstall this rpm
  pathModule="/usr/share/issabel/module_installer/%{name}-%{version}-%{release}"
  echo "Delete Email menus"
  issabel-menuremove "%{modname}"

  echo "Dump and delete %{name} databases"
  issabel-dbprocess "delete" "$pathModule/setup/db"

  # crons written at run time by the vacation and antispam helpers: their
  # scripts go away with the package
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

%changelog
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
