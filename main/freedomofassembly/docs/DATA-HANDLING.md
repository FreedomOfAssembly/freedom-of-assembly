# Data handling for site administrators

Freedom of Assembly stores event configuration, guest identity and response
data, invitation and reminder state, waitlist information, suppression records,
staff access assignments, tokens and limited operational logs in WordPress.
Site operators are responsible for controlling access, communicating relevant
privacy practices and setting retention appropriate to their circumstances.

- The Event Hub only lists selected published events. An unlisted page is still
  accessible by direct URL. Invitation-only controls registration eligibility;
  published event details are not confidential.
- Registration links and admission passes can contain private tokens. Never
  post them publicly or share unredacted exports or diagnostic screenshots.
- WordPress mail and its selected SMTP/service provider handle outgoing
  messages. Test with synthetic records. Do not place real invitees on the
  demo site. Protect email accounts and verify sender authentication.
- Venue maps can link to or embed Google Maps. The embedded map loads only after a visitor chooses Show external map. External image, sponsor, social
  and calendar links may send visitors to the relevant third-party service.
  Review the external resources you choose and explain them to visitors.
- The plugin integrates with WordPress personal data export and erasure tools;
  use Privacy & system health to review retention, assignments, reports and
  backups. Review third-party mailboxes, backups, free-text values and
  independently exported files separately.
- Retention is off by default. Test deletion and anonymization on disposable
  records and back up the site before enabling automated cleanup.
- Removing the plugin files currently preserves event data. It is not a data
  erasure operation. Use explicit administrative cleanup with a backup first.
- Review hosting and CDN cache exclusions; the plugin requests no-cache
  handling but cannot guarantee that a host ignores its page cache.
