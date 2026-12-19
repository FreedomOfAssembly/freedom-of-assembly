# Freedom of Assembly v1.0.1 — consolidated compliance candidate
December 19, 2026

## Latest verified results
Commit a89ea06, Validate #10: PHP 8.2, 8.3, 8.4, 8.5 all passed syntax, JavaScript and mocked regression checks.
Plugin Check #6: 544 WARNING records, zero scanner-classified ERROR records. Strict mode failed as intended because warnings remain. Comparable scans: 1,320 → 999 → 902 → 544, a 58.8% reduction. GitHub's annotation count is not the full report count.

## Consolidated patch 05
- Replace all five dynamic schema-definition loops with literal SQL definitions and prepared table identifiers. All original column definitions and conditional ordering are retained.
- Reject conflicting or malformed unsubscribe link inputs and remove REQUEST fallback; preserve existing verification and POST-only one-click behavior.
- Use the established scope resolver for export permissions; validate navigation ID input, consolidate admin asset selection, sanitize date and numeric fields at the appropriate boundary, and strengthen snapshot upload validation.
- Keep bounded diagnostics in the administrator-visible data store, not server debug logs.
- Add targeted PHPCS annotations for plugin-owned custom table operations, current-state authorization and capacity checks, transaction and lock operations, privacy and consent records, protected request helpers, and code-defined SQL fragments. These are recorded exceptions, not blanket exemptions, and do not remove nonce, token or capability checks. No global exclusion or reduction in strictness was introduced.
- New regression cases test malformed/conflicting unsubscribe link parameters and missing-only schema migrations.
- The complete main/freedomofassembly directory in this handoff replaces the old local directory, including relocating ARTWORK-LICENSE.md to docs. Retain the separate repository-root artwork license.
- The existing strict Plugin Check workflow now packages an installable candidate and SHA256 checksum automatically only after that workflow succeeds. Validate must also pass at the same commit before installing the candidate on staging. No GitHub release or WordPress.org submission is performed automatically.

Local checks: JavaScript syntax, shell syntax, ZIP integrity, and static comparison of all five original migration-definition arrays to the new literal SQL statements. No PHP CLI or WordPress runtime was available locally; PHP validation and integration smoke testing remain required. A successful automated scan does not guarantee WordPress.org manual approval.

## Distribution gate
Do not merge, tag, publish, or replace the live v1.0.0 release until both CI workflows pass and the candidate is tested on a backed-up staging installation. Keep the strict scan and full reports available for the WordPress.org submission.
