# Freedom of Assembly 1.0.1 — validation candidate

Compliance-remediation candidate. Contextual escaping, selected SQL preparation, malformed-input guards, temporary file cleanup, CSV stream handling, nonce-protected form output, standalone ticket and preview assets, and WordPress.org metadata have been revised. Adds interactive dashboard summary shortcuts and an At capacity filter using the existing summary counts and registration badges. No PHP or database schema changes were made for the dashboard update. The preceding compliance commit passed the GitHub PHP/JavaScript matrix and repository-category Plugin Check; rerun both workflows for this updated candidate before publishing.

# Freedom of Assembly 1.0.0

Feature-frozen v1.0.0 public distribution, following owner acceptance of the installation build. Existing tables, settings, supported legacy identifiers, user assignments, media and demo data are retained. No schema migration or demo reimport is planned for this upgrade. Back up before replacing the active plugin.

- Approved project identity retained; private alpha/beta banners removed.
- New installations retain disabled mail by default. Test mode redirects messages and uses [TEST]; live mode requires explicit confirmation.
- Embedded venue maps load on visitor request; location links remain available.
- The 0.5.0 queue lock, per-event permission checks, retention safeguards and automatic event-page navigation filtering remain.
- Distribution documentation identifies upstream libraries, licensing and remaining pre-publication checks.

Public packaging includes documented artwork provenance and generic organizer links in place of social platform symbols.

Local regression tests are not a substitute for clean-site installation, real delivery, database and access validation. The project source and v1.0.0 release are available on GitHub; the WordPress.org listing is pending submission and review.
