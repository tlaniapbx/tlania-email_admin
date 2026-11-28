# Provenance

Not legal advice. Records where `tlania-email_admin` comes from so the license chain can be traced. Unknown values are `NOASSERTION`.

| Item | Value |
|---|---|
| Tlania repository | `tlania-email_admin` |
| Upstream project | `IssabelFoundation/email_admin` (confirmed by the git remote `upstream`: `https://github.com/IssabelFoundation/email_admin.git`) |
| Upstream branch | NOASSERTION (no upstream refs fetched; not derivable offline) |
| Fork-point commit | NOASSERTION (history was rewritten once with filter-repo, so no fork point is computable) |
| First local commit | 2017-05-19 (indicative only; 131 local commits at audit time) |
| Original license | By file evidence: files with the PaloSanto Solutions banner say "(GPL) Version 2 (the "License")" with no later-version clause, so GPL-2.0-only. Vendored components keep their own licenses (`THIRD_PARTY.md`). Files with no header: NOASSERTION |
| Tlania license choices | None. Nothing was relicensed; no license was assigned to a file that has none |

Tlania changes: Debian 13 packaging (`debian/`), Spanish translations, rewrite of the Cyrus IMAP client (`cyradm.php`) and port of the Sieve client (`sieve-php.lib.php`) to PHP 8.5, hardening of root helpers, and rename to Tlania. 31 files carry a Tlania modification block under their unchanged original notice.

Evidence and open items: `COPYRIGHT.md`, `REUSE.toml`, `NOTICE`, `THIRD_PARTY.md` and the audit register in `tlania-distro/reports/license-audit/` (`unresolved-licenses.csv`).
