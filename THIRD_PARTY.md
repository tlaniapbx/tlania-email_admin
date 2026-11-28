# Third-party components

Code written by others and bundled (vendored) in this repository. Each component keeps its own
license; the license file or header named here is the authority. Versions and licenses are read
from the files themselves; "not stated" means the bundled file does not say it.

| Component | Version | License | Path |
|---|---|---|---|
| sieve-php (Dan Ellis; hmac_md5 by the SquirrelMail Project Team) | 0.1.0, ported to PHP 8.5 by Tlania (file created by Tlania on 2026-11-15; original notice kept) | GPL, version not stated: the header says "Released under the GNU General Public License" (NOASSERTION on the version) | `setup/usr/share/tlania/libs/email/sieve-php.lib.php` |
| cyradm-php.lib (Gernot Stocker, 2000; changes by Luc de Louw) | 2.0.0, rewritten for Tlania as `cyradm.php` | GPL, version not stated: the header says only "GPL" (NOASSERTION on the version) | `setup/usr/share/tlania/libs/email/cyradm.php` |

## Notes for review

- The GPL version of sieve-php and cyradm-php.lib is not stated in their headers, so combination with GPL-2.0-only code cannot be asserted either way; this is an open review item in `tlania-distro/reports/license-audit/` (CI-008). Nothing was relicensed.
- **Legal review flag:** both libraries above are flagged for legal review. No PHP-3.0 or Apache-2.0 component is bundled in this repository (checked); `LICENSES/` holds only the texts the repository uses.

## Cross-check

The repository has no `LICENSE*` or `COPYING*` file other than the root `LICENSE`.
