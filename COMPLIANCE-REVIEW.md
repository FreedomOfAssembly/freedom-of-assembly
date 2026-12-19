# Freedom of Assembly v1.0.1 compliance branch
December 19, 2026

## Observed validation
- Commit 31c84d9: Validate #9 passed PHP 8.2, 8.3, 8.4 and 8.5, including JavaScript checks and mocked functional tests.
- WordPress Plugin Check #5 completed in strict mode. The full scan log contained 902 WARNING records and zero records classified ERROR. GitHub reports the failed strict check as errors in its annotations.
- The prior comparable scans yielded 999 and 1,320 warnings. This is a decrease of 97 since the last scan and 418 (31.7%) since the earlier comparable scan. Different initial WordPress-admin scan settings preclude direct comparison.
- Remove the obsolete main/freedomofassembly/ARTWORK-LICENSE.md from the GitHub working tree. Keep main/freedomofassembly/docs/ARTWORK-LICENSE.md and the separate repository-root ARTWORK-LICENSE.md.

## Fix 04
- Event permission scope no longer uses REQUEST as an invitee fallback. Explicit event or invitee identifiers must be positive integers. Conflicting GET and POST identifiers and malformed types fail closed; the invitee lookup no longer falls back to the active event when lookup fails.
- The public referral handler rejects nonscalar text fields, and the old-event redirect validates method and request URI types. The redirect destination remains a verified stored permalink, not request-controlled.
- Individually scoped PHPCS annotations document existing verified nonce paths (public AJAX, invitee editing, onboarding, branding, hub settings, guided workflow, and policy/waitlist settings) and genuinely read-only navigation/filter paths.
- Individually scoped database annotations cover schema and default-data migrations in plugin-owned tables. These need live state, and using stale cached values could compromise migration correctness. No global exclusions, workflow warning bypasses, or removal of nonce enforcement were introduced.
- The annotations distinguish a documented necessary exception from a behavior-changing correction; not every reported warning is a security vulnerability. Other custom-table queries, dynamic SQL, input validation, and diagnostic exceptions remain for individual review.
- New regression cases exercise malformed event IDs, conflicting/array invitee IDs, and GET/POST scope resolution independent of REQUEST.
- JavaScript syntax and shell syntax passed locally. PHP CLI and a running WordPress environment were not available here; the new PHP changes and regression tests require the next CI run. This is not an installable release or approval to distribute.

Keep strict Plugin Check enabled. Review its full report, verify PHP matrix and staging workflows, and do not merge or publish this candidate before that review. WordPress.org manual review remains pending.
