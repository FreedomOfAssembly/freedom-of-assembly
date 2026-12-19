# Freedom of Assembly 1.0.1 — validation candidate

Compliance-remediation candidate. Contextual escaping, selected SQL preparation, malformed-input guards, temporary file cleanup, CSV stream handling, nonce-protected form output, standalone ticket and preview assets, and WordPress.org metadata have been revised. No schema changes or new features are planned. This candidate has not passed a fresh PHP or Plugin Check run; do not install or publish ahead of validation.

# Freedom of Assembly 1.0.0

Feature-frozen v1.0.0 public distribution, following owner acceptance of the installation build. Existing tables, settings, supported legacy identifiers, user assignments, media and demo data are retained. No schema migration or demo reimport is planned for this upgrade. Back up before replacing the active plugin.

- Approved project identity retained; private alpha/beta banners removed.
- New installations retain disabled mail by default. Test mode redirects messages and uses [TEST]; live mode requires explicit confirmation.
- Embedded venue maps load on visitor request; location links remain available.
- The 0.5.0 queue lock, per-event permission checks, retention safeguards and automatic event-page navigation filtering remain.
- Distribution documentation identifies upstream libraries, licensing and remaining pre-publication checks.

Public packaging includes documented artwork provenance and generic organizer links in place of social platform symbols.

Local regression tests are not a substitute for clean-site installation, real delivery, database and access validation. No public repository or WordPress.org listing has yet been published.
