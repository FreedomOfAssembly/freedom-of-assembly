# Freedom of Assembly v1.0.1 compliance branch
December 19, 2026

## Observed validation
- Commit af60647: Validate #8 passed PHP 8.2, 8.3, 8.4 and 8.5, including JavaScript checks and the mocked functional tests.
- Plugin Check #4 finished in strict mode. The full log contained 999 warnings and no entries classified as ERROR by the scanner. Strict mode treated these warnings as failures.
- The preceding scan reported 1,320 warnings. The decrease is 321 findings (24.3%). The earlier WordPress-admin scan used different conditions and is not a directly equivalent comparison.
- The old plugin-root ARTWORK-LICENSE.md persists in the remote scan; remove that file from the working tree, keeping the copy in the plugin docs directory and the repository-root artwork license.

## Remaining review
The latest observed report contains 288 direct-query and 266 no-caching warnings, and 18 schema-change warnings. The plugin owns dedicated event, invitee, RSVP, referral, reminder and suppression tables; queries that enforce capacity, suppression, queue state, waitlist and check-in must not use stale cached data. Schema migrations require explicit schema access. These facts do not automatically justify every flagged query. Review individual call sites, use core APIs where suitable, and document necessary exceptions specifically. Do not silence the sniffs globally or disable strict mode solely to receive a green check.

Remaining request-security warnings include both nonce checks the scanner does not recognize and potentially malformed inputs. Verify mutation entry points and authorization before adding narrowly justified annotations. Public token-based links need their existing token validation and replay protections. Do not blindly change a valid email address or turn a malformed address into a different valid one during sanitization.

This next candidate adds scalar input checks, preserves the existing form and ticket policy behavior for normal requests, validates waitlist proof shape, and binds report/export filter data once. It removes redundant server logging of upgrade error details (the administrator-visible recorded error remains). Regression tests cover malformed admission input and report search argument binding. It is unvalidated against WordPress runtime until GitHub completes the next run. The WordPress.org manual review remains pending.

Do not merge or publish the compliance candidate until the requested validation and staging smoke tests are complete.
