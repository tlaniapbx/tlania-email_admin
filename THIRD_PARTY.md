# Componentes de terceros

Código escrito por otros e incluido (vendorizado) en este repositorio. Cada componente conserva su
propia licencia; la autoridad es el archivo de licencia o la cabecera que se nombra aquí. Las
versiones y las licencias se leen de los propios archivos; «not stated» significa que el archivo
incluido no la declara.

| Componente | Versión | Licencia | Path |
|---|---|---|---|
| sieve-php (Dan Ellis; hmac_md5 del SquirrelMail Project Team) | 0.1.0, portado a PHP 8.5 por Tlania (archivo creado por Tlania el 2026-11-15; se conserva el aviso original) | GPL, versión no indicada: la cabecera dice «Released under the GNU General Public License» (NOASSERTION en cuanto a la versión) | `setup/usr/share/tlania/libs/email/sieve-php.lib.php` |
| cyradm-php.lib (Gernot Stocker, 2000; cambios de Luc de Louw) | 2.0.0, reescrito para Tlania como `cyradm.php` | GPL, versión no indicada: la cabecera dice solo «GPL» (NOASSERTION en cuanto a la versión) | `setup/usr/share/tlania/libs/email/cyradm.php` |

## Notas

- La versión de la GPL de sieve-php y cyradm-php.lib no figura en sus cabeceras, por lo que la combinación con código GPL-2.0-only no se puede afirmar en ningún sentido; es un punto de revisión abierto en `tlania-distro/reports/license-audit/`. No se relicenció nada.
- **Señalado para revisión legal:** las dos bibliotecas anteriores están señaladas para revisión legal. En este repositorio no se incluye ningún componente PHP-3.0 ni Apache-2.0 (verificado); `LICENSES/` contiene solo los textos que el repositorio usa.

## Verificación cruzada

El repositorio no tiene ningún archivo `LICENSE*` ni `COPYING*` aparte del `LICENSE` de la raíz.
