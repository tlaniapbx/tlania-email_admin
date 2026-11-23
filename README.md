```
  ___               _          _ 
 |_ _|___ ___  __ _| |__   ___| |
  | |/ __/ __|/ _` | '_ \ / _ \ |
  | |\__ \__ \ (_| | |_) |  __/ |
 |___|___/___/\__,_|_.__/ \___|_|
```

Tlania es una distribución y una interfaz gráfica de código abierto para sistemas de comunicaciones unificadas, basada en [Issabel](https://www.issabel.org/ "Sitio de Issabel").

Usa como núcleo el software de PBX de código abierto [Asterisk©](http://www.asterisk.org/ "Página de Asterisk").

Email Admin
----

Módulo de administración de correo de Tlania sobre Cyrus IMAP, Postfix y Cyrus SASL:
dominios, cuentas y cuotas, antispam, respuestas de vacaciones, relay, SMTP remoto, listas de
correo y estadísticas.

Modernización (rama `modernization`)
----

Este fork porta el módulo a **AlmaLinux 10 + PHP 8.5 (Remi) + MariaDB 11.8**, junto con los
forks `framework`, `firstboot`, `config_helpers`, `tlaniaPBX`, `pbx`, `system` (restauración
de correo en los respaldos) y `my_extension`.

- **Empaquetado:** sin dependencias de archivos ni copias en `/tmp` como root; el RPM solo es
  dueño de sus archivos y crea el usuario `spamfilter` con sysusers. Ya no requiere
  `php-imap`, `mailman`, `php-jpgraph` ni `php-PHPMailer`. Las estadísticas de correo se
  dibujan en el navegador con el Chart.js del framework. `spamassassin` (EPEL) y
  `php-pecl-imap` (Remi, sustituye a `php-imap`, que no existe en EL10) son opcionales.
- **Pila de correo en Debian 13:** Cyrus IMAP 3.10 (herramientas en `/usr/lib/cyrus/bin`,
  sockets en `/run/cyrus`), Postfix con mapas `lmdb` y el servicio `lmtp` sin chroot, la base
  SASL en la ruta `file.sasldb` de la capa de plataforma (Debian 13: `/etc/sasldb2`, root:sasl
  0640; postfix es miembro del grupo `sasl`) y el journal de systemd para las estadísticas de
  correo (`log.mail_source`). Las rutas, unidades y grupos salen de la capa de plataforma de
  `tlania-config-helpers`. `main.cf` y `master.cf` se editan con `postconf` (en Debian no son
  conffiles); `imapd.conf` y `cyrus.conf` se editan por clave, con copia de respaldo. El
  webmail se publica en `/mail` con `/etc/apache2/conf-available/zz-tlania-webmail.conf`.
- **No disponible en EL10:** Mailman (ni 2 ni 3). El módulo de listas muestra que las listas
  de correo no están disponibles y conserva los datos. Antispam y vacaciones avisan si faltan
  `spamd` o `sieveshell`.
- **PHP 8.5:** páginas, ayudantes y crons sin avisos con E_ALL (constructor PHP4 de
  `sieve-php`, `utf8_encode`, `mhash`, `fgetcsv`, funciones no definidas).
- **Exportación CSV de cuentas:** cada celda va entrecomillada (RFC 4180); una contraseña con
  comas o comillas se vuelve a importar sin cambios.
- **Seguridad:** los ayudantes root reciben solo argumentos validados (sin inyección de líneas
  en `main.cf`, `local.cf`, aliases, virtual, `sasl/passwd`, scripts sieve ni el flujo IMAP);
  las contraseñas nunca van en la línea de comandos; el código root (`cyradm.php`,
  `sieve-php`, validadores) vive en `/usr/share/tlania/libs/email/` y nunca se carga desde
  `/var/www/html`; la base SASL (`file.sasldb`) queda `root:<group.sasldb>` 0640 (Debian 13:
  `/etc/sasldb2` `root:sasl 0640`; `sasl2-bin` la crea 0660 y `tlania-email-config` la
  restringe en cada ejecución); las redes IPv6 del relay van entre corchetes; los formularios
  llevan token CSRF.

**Pruebas:** `php tests/<nombre>_test.php` (por ejemplo `php tests/e2_account_test.php`) para
cada archivo `tests/*_test.php`, y `bash tests/e1_config_test.sh` y
`bash tests/e1_packaging_test.sh`. La capa de docker `emailmodule` (junto con `packetbl`, con
`compose.security.yaml`) instala el RPM para probarlo en vivo.

Paquete Debian (Debian 13)
----

El paquete `tlania-email-admin` (versión `5.0.0.18`, continúa la numeración del RPM
`5.0.0-17`) se construye desde `debian/` (formato `3.0 (native)`).

Construcción (en Debian 13, desde la raíz del repositorio):

```sh
sudo apt-get build-dep ./
dpkg-buildpackage -us -uc -b
```

Instalación: `sudo apt-get install ./tlania-email-admin_5.0.0.18_all.deb` junto con
`tlania-framework` (trae `postfix`, `postfix-lmdb`, `cyrus-imapd`, `cyrus-admin`, `sasl2-bin` y
`libsasl2-modules`; recomienda `roundcube` y `spamassassin`).

- Menús, `email.db` e `installer.php` (como `asterisk`): disparador de `tlania-framework` con
  `module.conf`.
- `/etc/imapd.conf` y `/etc/cyrus.conf` son archivos de configuración de `cyrus-common`: el
  paquete los desvía (`*.cyrus-common`) y `tlania-email-config` edita su propia copia; al purgar
  se devuelven los originales. `main.cf` y `master.cf` se editan con `postconf`.
- Desinstalar conserva buzones, la base SASL y la configuración de Postfix y Cyrus; purgar borra
  solo `email.db` y lo que generó el paquete. Los buzones y la base SASL nunca se borran.
- `spamfilter.sh` está en `/usr/lib/tlania-email/`; las estadísticas se calculan cada hora
  (minuto 01) con el temporizador systemd `tlania-postfix-stats.timer`.
- Cyrus: el paquete depende de `cyrus-pop3d` porque el `cyrus.conf` de Debian arranca el
  servicio `pop3`; sin su binario `cyrmaster` termina con 78/CONFIG.
- Webmail: `/etc/roundcube/config.inc.php` es de `roundcube-core` (ucf) y no se modifica. Los
  ajustes de Tlania (base `roundcubedb`, IMAP y SMTP locales) están en
  `/etc/tlania/roundcube/config.inc.php`, que Roundcube lee después del suyo mediante
  `RCUBE_CONFIG_PATH` (Apache y los servicios `roundcube-gc` y `roundcube-cleandb`). Para
  personalizarlo, quite la línea marcadora de ese archivo.
- Pruebas: `bash .github/ci/deb13.sh` en un contenedor `debian:13`;
  `tests/deb_lifecycle_test.sh` (como root) recorre desvíos, base SASL, buzones y menús.

License
----

GPLv2 or Later

>This program is free software; you can redistribute it and/or
>modify it under the terms of the GNU General Public License
>as published by the Free Software Foundation; either version 2
>of the License, or (at your option) any later version.

>This program is distributed in the hope that it will be useful,
>but WITHOUT ANY WARRANTY; without even the implied warranty of
>MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
>GNU General Public License for more details.

>You should have received a copy of the GNU General Public License
>along with this program; if not, write to the Free Software
>Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.

### jQuery 3 (noviembre 2026)

Requiere `tlania-framework >= 5.0.0-11` (jQuery 3.7.1, jQuery UI 1.14.2). Se reemplazó jquery.ibutton por un interruptor on/off propio compatible con jQuery 3 y se modernizó el código jQuery de los módulos.
- Webmail (Correo → Webmail, `https://<servidor>/mail/`): Roundcube de EPEL (`roundcubemail`, dependencia recomendada) configurado por `tlania-webmail-config`: base `roundcubedb` (el nombre de Issabel 5), IMAP y SMTP locales, solo se publica `public_html`. Se configura al instalar este paquete y cada vez que se instala o actualiza `roundcubemail`.
- Webmail: los logins fallidos se registran y la jail de fail2ban `roundcube-auth` banea por el firewall de Tlania (5 intentos, 12 h).
- Contraseñas: las de los buzones ya no se copian en claro en `email.db` (solo las guarda `sasldb2`) y las existentes se borran al actualizar; la carpeta Spam se suscribe con el administrador de Cyrus actuando por el usuario; la exportación CSV de cuentas ya no incluye contraseñas. La del relay SMTP remoto queda solo en `/etc/postfix/sasl/passwd` (root); dejar el campo vacío la conserva.
- Actualización desde Issabel 5: este paquete reemplaza al paquete de Issabel 5 (Obsoletes). `tlania-email-config` reconoce los respaldos `*-orig` de aquel paquete y aplica sus ajustes en modo actualización (conserva los valores del administrador, no hace respaldos nuevos); `tlania-webmail-config` reconoce el `config.inc.php` de Roundcube escrito por aquel paquete y lo reescribe conservando la contraseña de la base y la `des_key`.
- Migración desde EL8: los mapas `hash:`/`btree:` de `main.cf` pasan a `lmdb:` (Postfix de EL10 no tiene Berkeley DB) y se regeneran. El `/etc/sasldb2` de EL8 (Berkeley DB) no se puede leer en EL10: las contraseñas de los buzones vuelven restaurando un respaldo de EL8 (las trae en `email.db`) o asignándolas de nuevo.
- Envío autenticado (puerto 587): Postfix ofrece el servicio *submission* con STARTTLS obligatorio y autenticación (usuario `buzón@dominio` y la contraseña del buzón), para clientes de correo fuera de las redes locales. El puerto 25 sigue igual. El firewall de Tlania abre el 587 (tlania-security 5.0.0-16) y la cárcel `postfix-sasl` de fail2ban vigila los intentos fallidos.

Créditos y licencia
----

Tlania está basada en [Issabel](https://www.issabel.org/) y es software de código abierto. Este repositorio conserva las licencias y los avisos de copyright del software original (ver el archivo `LICENSE`, la etiqueta `License` del paquete y las cabeceras de cada archivo).

La modernización de esta versión (AlmaLinux 10, PHP 8.5, Asterisk 24 y MariaDB 11.8) fue realizada por **Evert Daniel Romero Garrido** ([taniapbx@gmail.com](mailto:taniapbx@gmail.com)).
