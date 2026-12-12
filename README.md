<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/images/logo-horizontal-fondo-oscuro-640.png">
    <img src="docs/images/logo-horizontal-640.png" alt="Logotipo de Tlania PBX: emblema de la T con greca y el nombre TLANIA PBX" width="420">
  </picture>
</p>

<h1 align="center">Correo de Tlania</h1>

<p align="center">
  <strong>El servidor de correo de la empresa, administrado desde la consola web.</strong><br>
  Parte de <strong>Tlania</strong> · Basado en <strong>Issabel 5</strong> · Software libre<br>
  <strong>Versión 0.1.0-beta.2 (beta)</strong>
</p>

> **Versión beta.** Tlania funciona de punta a punta y las funciones de la versión 0.1.0 ya están
> definidas, pero sigue en pruebas y corrección de errores: todavía puede cambiar y tener errores.
> Recomendamos probarla en equipos de prueba y no en una central que esté dando servicio. Los
> comentarios y reportes de errores son bienvenidos.

<p align="center">
  <img src="docs/images/greca_escalonada_piramide.png" alt="" width="820">
</p>

## ¿Qué es?

**Correo de Tlania** convierte la central en un servidor de correo completo: dominios, buzones,
filtro antispam y webmail, todo administrado desde la misma consola que la telefonía.

## ¿Qué permite hacer?

- **Dominios y cuentas** con cuotas de espacio por buzón.
- **Antispam** y **respuestas automáticas de vacaciones**.
- **Webmail** para leer el correo desde el navegador.
- **Envío autenticado** para clientes de correo fuera de la oficina, con protección contra
  intentos de acceso.
- **Relay y SMTP remoto** para enviar a través del proveedor de correo.
- **Estadísticas** del correo enviado y recibido.
- **Importar y exportar** las cuentas en hojas de cálculo (CSV).

## Dentro de Tlania

Aparece en el menú Correo de la consola web. El buzón de voz de la central puede enviar los
mensajes por correo, y los respaldos del sistema incluyen los buzones.

Como todo Tlania, habla español de México de serie: los mensajes de voz que escuchan quienes
llaman los pone **Tania**, la mascota del proyecto (ver [tlania-sounds-es-mx](https://github.com/tlaniapbx/tlania-sounds-es-mx)).

## Cómo obtenerlo

Viene incluido en Tlania. Se instala con la **imagen de instalación (ISO)** o con la
**instalación por red** sobre un Debian 13 recién instalado; las instrucciones, descargas y el
manual del usuario están en [tlania-distro](https://github.com/tlaniapbx/tlania-distro). Una vez instalado se administra desde el
navegador y se mantiene al día con las actualizaciones del sistema.

## Sobre qué funciona

Tlania usa una base moderna y con soporte a largo plazo: **Debian 13**, **Asterisk 24 LTS**,
**PHP 8.4** y **MariaDB**.

Tlania sigue [Versionado Semántico](https://semver.org/lang/es/): la versión actual es una
versión beta y **1.0.0** será la primera versión estable. Los detalles están en el README de
[tlania-distro](https://github.com/tlaniapbx/tlania-distro#versiones).

## Basado en Issabel 5

Este componente continúa el trabajo de **Issabel 5**. Se conservan las licencias y los avisos
de autoría del software original; el proyecto se renovó para una plataforma actual y lleva
ahora el nombre de Tlania.

## El proyecto Tlania

Correo de Tlania es una de las piezas del proyecto, que vive en
[github.com/tlaniapbx](https://github.com/tlaniapbx): la consola web
([tlaniaPBX](https://github.com/tlaniapbx/tlaniaPBX)), los módulos (reportes, seguridad, correo,
sistema y más), el motor de telefonía, las voces de Tania y la distribución completa con su
instalador y su manual ([tlania-distro](https://github.com/tlaniapbx/tlania-distro)).

**Para desarrolladores:** la guía para contribuir está en [CONTRIBUTING.md](CONTRIBUTING.md).

## Sobre este repositorio

Contiene los nueve módulos de la consola web (`modules/`: `antispam`, `email_accounts`,
`email_domains`, `email_list`, `email_relay`, `email_stats`, `remote_smtp`, `userlist` y
`vacations`), el menú y la
configuración del módulo (`menu.xml`, `module.conf`), los scripts de instalación (`setup/`), el
empaquetado Debian (`debian/`) y las pruebas (`tests/`). Produce el paquete Debian
`tlania-email-admin`. Las pruebas se ejecutan con `php tests/<prueba>_test.php` o
`bash tests/<prueba>_test.sh`, y la CI completa corre `.github/ci/deb13.sh` en un contenedor
`debian:13`. Los problemas se reportan en los
[Issues](https://github.com/tlaniapbx/tlania-email_admin/issues) del repositorio.

## Licencia

Los encabezados de los archivos fuente declaran «GPL Version 2» sin cláusula de versión posterior (GPL-2.0-only); NOTICE menciona además GPL-3.0-or-later para archivos con encabezado de versión 3. Detalle en [NOTICE](NOTICE) y [COPYRIGHT.md](COPYRIGHT.md). El aviso siguiente es el texto genérico del apéndice de la licencia GPL, no la licencia de este software:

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

Ver también `LICENSE`, `NOTICE` y las cabeceras de cada archivo.

Los componentes de terceros incluidos conservan su propia licencia; la lista completa, con
sus versiones y licencias, está en `THIRD_PARTY.md`.

Tlania se distribuye con paquetes de Debian 13; Tlania no es Debian ni está respaldada por el
proyecto Debian.

## Aviso sobre terceros

Todos los nombres de productos y empresas son marcas comerciales™ o marcas registradas® de sus
respectivos titulares; su uso no implica afiliación ni respaldo. ASTERISK y DAHDI son marcas
registradas de Digium, Inc.

## Créditos

Tlania está basada en [Issabel 5](https://www.issabel.org/) y es software de código abierto.
Este repositorio conserva las licencias y los avisos de copyright del software original.

Tlania es desarrollada por **Evert Daniel Romero Garrido**
([tlaniapbx@gmail.com](mailto:tlaniapbx@gmail.com)).
