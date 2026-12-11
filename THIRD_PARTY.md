# Componentes de terceros

Código escrito por otros e incluido (vendorizado) en este repositorio. Cada componente conserva su
propia licencia; la autoridad es el archivo de licencia o la cabecera que se nombra aquí. Las
versiones y las licencias se leen de los propios archivos; «not stated» significa que el archivo
incluido no la declara.

| Componente | Versión | Licencia | Path |
|---|---|---|---|
| sieve-php (Dan Ellis; hmac_md5 del SquirrelMail Project Team) | 0.1.0, portado a PHP 8.5 por Tlania (archivo creado por Tlania el 2026-11-15; el aviso original se restituyó sin cambios) | `LGPL-2.0-or-later`: la cabecera remite al archivo COPYING de la publicación, que es la GNU Library General Public License, versión 2 (decisión E-3 del propietario) | `setup/usr/share/tlania/libs/email/sieve-php.lib.php` |
| cyradm-php.lib (Gernot Stocker, 2000; cambios de Luc de Louw) | 2.0.0, reescrito para Tlania como `cyradm.php` | GPL, versión no indicada: la cabecera dice solo «GPL» (NOASSERTION en cuanto a la versión) | `setup/usr/share/tlania/libs/email/cyradm.php` |

## Notas

- sieve-php: la cabecera dice «GNU Public License», pero el COPYING que acompaña a sieve-php 0.1.0 (https://downloads.sourceforge.net/project/sieve-php/sieve-php/0.1.0/sieve-php-0.1.0.tar.gz) es la LGPL versión 2; se registra `LGPL-2.0-or-later` por la decisión E-3 de `tlania-distro/docs/legal/LICENSE-POLICY.md`, sección 6.
- La versión de la GPL de cyradm-php.lib no figura en su cabecera, por lo que la combinación con código GPL-2.0-only no se puede afirmar en ningún sentido; es un punto de revisión abierto en `tlania-distro/reports/license-audit/`. No se relicenció nada.
- **Señalado para revisión legal:** las dos bibliotecas anteriores están señaladas para revisión legal. En este repositorio no se incluye ningún componente PHP-3.0 ni Apache-2.0 (verificado); `LICENSES/` contiene solo los textos que el repositorio usa.

## Verificación cruzada

El repositorio no tiene ningún archivo `LICENSE*` ni `COPYING*` aparte del `LICENSE` de la raíz.
