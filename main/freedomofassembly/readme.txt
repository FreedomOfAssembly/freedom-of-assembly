=== Freedom of Assembly ===
Tags: events, registration, rsvp, tickets, calendar
Requires at least: 6.4
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Create branded events, manage invitations and RSVPs, and welcome attendees with free tickets and check-in.

== Description ==
Freedom of Assembly is a free, self-hosted WordPress event management plugin. Use it for community gatherings, meetings, celebrations and other events.

* Public registrations and invitation-only guest lists.
* Branded event pages, email templates, media and sponsor displays.
* Event Hub calendar, card and list views; recurring-event scheduling.
* RSVP management, capacity alerts, waiting lists, free admission passes and QR check-in.
* CSV imports and exports, venue library, onboarding and role-specific guides.
* Site-local event administration, privacy tools and configurable retention.

The plugin uses WordPress mail; configure your own mail delivery provider. It does not process payments or require a Freedom of Assembly account. The website and demo installer are optional.

== Installation ==
1. Back up your WordPress site and database.
2. Upload the plugin ZIP in Plugins > Add New > Upload Plugin and activate it.
3. Open Freedom of Assembly in the dashboard and follow initial setup.
4. Configure branding and venues, review access, and create your first event.
5. Confirm your mail provider and test delivery with synthetic records before enabling live mail.

For existing v0.4.8–0.5.0 installations, replace the current plugin in place. Do not activate two copies. Existing event data and compatible legacy shortcodes are retained. No demo reimport is required. Verify on staging and clear caches.

== Frequently Asked Questions ==
= How do I display events? =
Use [foa_events] for the selected Event Hub layout, or [foa_calendar], [foa_cards] or [foa_list]. Manage which events appear in Event Hub settings. New event pages use [freedomofassembly_event event_id="1"] with the relevant ID.

= Are private events confidential? =
Invitation-only registration restricts eligibility. Unlisted published pages may still be visited by direct URL. Do not publish confidential event details.

= Does it handle paid tickets? =
No. Free passes and attendance tracking are included.

= What happens if I remove the plugin? =
Deactivation and deleting the plugin files intentionally preserve event records. Use explicit administrative cleanup if you need to erase event data; review backups and mailboxes separately.

= Which external services are used? =
WordPress mail sends via the site's selected provider. Venue maps may use Google Maps (https://www.google.com/maps); an embedded map loads when the visitor chooses to display it. Maps links, calendar links, sponsor and social links, and administrator-configured external resources may connect to third parties. Review applicable service terms and privacy notices, including https://policies.google.com/privacy and https://policies.google.com/terms. Google Calendar and Microsoft Outlook calendar links are optional visitor actions. No account with Freedom of Assembly is required.

= Where can I learn more? =
Open the searchable User Guide inside the plugin or visit https://freedom-of-assembly.com/. Contact events@freedom-of-assembly.com for feedback. See DATA-HANDLING.md for privacy, cache and retention considerations.

== Changelog ==
= 1.0.0 =
* First feature-frozen version 1.0.0.
* Approved branding, mail-safety controls and legacy data compatibility retained.
* Venue map embeds require a visitor action.
* Added distribution notices and readable vendor source reference.
* Retained queue serialization and event-specific permission checks from 0.5.0.

== Upgrade Notice ==
= 1.0.0 =
Back up first. Replace the current copy in place. Check mail safety, existing event pages, RSVP flows and permissions after upgrade. Check compatibility with your installation; WordPress.org review remains pending.
