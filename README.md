# Freedom of Assembly

![Freedom of Assembly icon](listing-assets/icon-128x128.png)

**Free, open-source, self-hosted event management for WordPress.**

Create branded events, manage invitations and RSVPs, issue complimentary tickets, and track attendance — all within your own WordPress website.

- Website and demonstrations: [freedom-of-assembly.com](https://freedom-of-assembly.com/)
- Download: [GitHub releases](https://github.com/FreedomOfAssembly/freedom-of-assembly/releases) (release attachment to be published)
- Questions and suggestions: [Contact us](https://freedom-of-assembly.com/contact/)
- Bugs and enhancements: [GitHub Issues](https://github.com/FreedomOfAssembly/freedom-of-assembly/issues)

## Features

- Public and invitation-only events, with calendar, card and list displays.
- Multi-company branding, reusable event templates, configurable color palettes, media and sponsors.
- Registration, RSVP tracking, waiting lists, capacity alerts and recurring events.
- Complimentary tickets and QR check-in, guest attendance and CSV export.
- Venue library, optional visitor-triggered maps, and calendar links.
- Role-specific access, onboarding and embedded searchable user guides.
- Email via your existing WordPress mail provider; live mail is disabled by default.

No FOA account, paid ticket processing or subscription is required. Event records are stored on your own WordPress installation. External services may process data when configured or explicitly used; see [data handling](main/freedomofassembly/docs/DATA-HANDLING.md).

## Installation

1. Back up your WordPress site and database.
2. Download the **installable plugin ZIP**, not the GitHub source archive, from the project website or published release.
3. In WordPress, go to Plugins > Add New > Upload Plugin. Select the plugin ZIP and activate it.
4. Open Freedom of Assembly and follow the setup wizard. Configure your own email delivery and test using synthetic data before enabling live email.

The plugin declares WordPress 6.4+ and PHP 8.2+ minimums. Compatibility varies by environment; test on a staging installation before deployment. WordPress.org directory review is pending.

## Screenshots

Actual v1.0.0 demonstration screens, using synthetic guest and company data. The valid QR code and admission number are intentionally excluded from the ticket screenshot.

| View | Screenshot |
|---|---|
| Event dashboard | ![Event dashboard](listing-assets/screenshot-1.jpg) |
| Guided event setup | ![Guided setup](listing-assets/screenshot-2.jpg) |
| Branded public event | ![Event page](listing-assets/screenshot-3.jpg) |
| Event calendar | ![Calendar](listing-assets/screenshot-4.jpg) |
| Events Hub cards | ![Event cards](listing-assets/screenshot-5.jpg) |

Additional screens: [Guest management](listing-assets/screenshot-6.jpg), [Complimentary ticket](listing-assets/screenshot-7.jpg), [Attendance](listing-assets/screenshot-8.jpg), [Company branding](listing-assets/screenshot-9.jpg), [User guides](listing-assets/screenshot-10.jpg), [Onboarding](listing-assets/screenshot-11.jpg).

## Repository layout

- `main/freedomofassembly/` — canonical WordPress plugin source. Retain this folder name and main PHP basename for compatibility.
- `demo/foa-demo-installer/` — optional synthetic-data demo installer, maintained separately from the main plugin; its legacy version label is retained.
- `listing-assets/` — listing icons, screenshots and numbered captions for the WordPress.org assets directory.
- `tests/` — mock regression fixtures and developer checks, not a complete WordPress integration suite.
- `validate.sh` — PHP/JavaScript lint and mock tests; the GitHub Actions workflow runs these across the proposed PHP matrix.

## Build and validate

From the repository root, run `bash validate.sh` with PHP 8.2+ and Node.js installed. For an installable archive, run from the repository root:

```sh
cd main
zip -r ../freedom-of-assembly-v1.0.0.zip freedomofassembly
```

The published release archive should contain only the `freedomofassembly/` plugin folder, not the separate demo installer, test fixtures or screenshots. The first release should be tagged `v1.0.0`; attach the tested public installation ZIP and its SHA-256 checksum. The ZIP built locally may have a different binary checksum because archive metadata can differ.

Additional browser tests use Python Playwright and PyMuPDF, Chromium and jsdom; inspect the test scripts for prerequisites. Automated checks do not replace fresh WordPress installation, access, mail delivery or RSVP verification.

## Contributing and security

See [CONTRIBUTING.md](CONTRIBUTING.md) for proposed contribution guidelines. Please use synthetic data for reproduction steps. Report suspected security vulnerabilities privately via [SECURITY.md](SECURITY.md), not in public issues.

## License and attribution

Original project code is GPL-2.0-or-later. Bundled dependencies retain their respective notices and licenses; GPLv3 terms apply where necessary for compatibility with Apache-2.0 code. See [LICENSE](LICENSE), [GPLv3](LICENSE-GPL-3.txt), [third-party notices](main/freedomofassembly/docs/THIRD-PARTY.md), and [artwork provenance](ARTWORK-LICENSE.md). The project is free to use, study, modify and redistribute subject to the applicable licenses.

Copyright 2026 Freedom of Assembly.
