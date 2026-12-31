=== Site Vigil ===
Contributors: sitevigil
Tags: monitoring, uptime, analytics
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lightweight visitor tracking and uptime monitoring for WordPress, powered by Site Vigil.

== Description ==

Site Vigil monitors your site's uptime, SSL/domain expiry, and visitor traffic
from Cloudflare's edge — this plugin never checks the site itself, it only
injects a small visitor-tracking snippet and, once connected, shows a
read-only summary of what Site Vigil already knows about your site.

**Features:**
* Privacy-friendly visitor tracking snippet
* Connect to your Site Vigil dashboard (automatic or via pairing code)
* At-a-glance status widget: uptime, last incident, SSL/domain expiry, traffic

A Site Vigil account is required. The free plan covers one site with uptime
checks every 15 minutes and email alerts. SSL, DNS, keyword and domain expiry
checks need a paid plan.

== External services ==

This plugin is a client for Site Vigil (https://www.site-vigil.com), a website
monitoring and visitor analytics service. It contacts the service only after
you connect the plugin to your Site Vigil account. Nothing is sent before that.

**Connecting (app.site-vigil.com and Site Vigil's API on supabase.co).** When you
click "Connect automatically", your browser opens Site Vigil with your site's
address, the plugin version and a one-time security value. When you return, or
when you enter a pairing code, the plugin exchanges that code for a connection
token and your tracking ID.

**Status summary (Site Vigil's API on supabase.co).** When an administrator opens
the settings page or the wp-admin dashboard, the plugin sends its connection
token to fetch your site's status, uptime and traffic figures. The result is
cached for 4 minutes.

**Visitor tracking (t.site-vigil.com).** While a tracking ID is set, each public
page view sends the page path, the referring page, the time, whether the visitor
arrived or left, and a random session ID. The service stores these with the
browser's user agent, device type and approximate location (country, region and
city). It uses the visitor's IP address to work out the location and an anonymous
visitor ID that changes every week, but does not store it. No cookies are set. The session ID is kept
in the browser tab's session storage and is cleared when the tab closes. Logged-in users
who can edit posts are not tracked while they see the admin bar.

To stop tracking, choose Disconnect under Settings → Site Vigil, or deactivate
the plugin. You are responsible for telling your visitors about this tracking
where the law requires it.

* Terms of service: https://docs.site-vigil.com/terms
* Privacy policy: https://docs.site-vigil.com/privacy

== Installation ==

1. Upload the plugin to `/wp-content/plugins/site-vigil`
2. Activate the plugin
3. Go to Settings → Site Vigil and connect the plugin to your Site Vigil
   account — either "Connect automatically" or with a pairing code. Your
   tracking ID is set automatically; there's nothing to copy by hand.

== Frequently Asked Questions ==

= Do the uptime checks run on my server? =

No. They run from Site Vigil, so they keep working when your site is down.

= Does it use cookies? =

No. It keeps a random session ID in the browser tab's session storage, which is
cleared when the tab closes.

= How do I turn visitor tracking off? =

Go to Settings → Site Vigil and choose Disconnect. That removes the tracking
script from your site.

== Changelog ==

= 0.6.0 =
* Disconnect now also stops visitor tracking. Before, the tracking script stayed
  on the site after disconnecting
* If a site is still being tracked but isn't connected, the settings page says so
  and offers a button to stop
* The connect screen explains what visitor data is sent before you connect
* Updates now come from WordPress.org instead of GitHub
* Admin styles and scripts are loaded as files instead of inline

= 0.5.2 =
* Fixed a CSRF gap in the connect callback: it previously trusted a bare
  `code` parameter with no proof the request followed a real "Connect
  automatically" click, letting a crafted link silently re-pair a site to an
  attacker's Site Vigil account. Now verified with a short-lived state value.
* "Connect manually"'s help text now points at the correct dashboard location
  (Administration → Sites → your site → CMS Plugin)

= 0.5.1 =
* Replaced the placeholder shield brandmark in the settings-page header with
  the actual Site Vigil logo (the pulse-line mark)
* Removed client-side handling for a 429 rate-limit response that the
  backend no longer sends

= 0.5.0 =
* Added a wp-admin Dashboard widget showing the same live status card as
  the settings page (status badge, stats, incident line) — same cached
  summary, no extra API calls
* Not-connected/disconnected states show a minimal prompt linking to
  Settings instead of duplicating the full connect flow
* Refresh/Disconnect now return you to whichever screen you clicked them
  from (Dashboard or Settings) instead of always landing on Settings

= 0.4.5 =
* Fixed a timezone bug in every "X ago" label ("Checked...", "Since...",
  "All clear for..."): they were diffing a true-UTC API timestamp against
  WordPress's current_time('timestamp'), which is silently shifted by the
  site's UTC offset — on a UTC+2 site this added a spurious ~2 hours to
  every displayed duration, even on data fetched moments ago. Now uses
  time() (true UTC) throughout, matching strtotime()'s output.

= 0.4.4 =
* Shortened the client-side summary cache from 5 to 4 minutes, matching
  get-site-summary's own per-token rate limit exactly — a settings-page
  reload now always gets the freshest data the backend allows, instead of
  padding an extra minute of staleness on top

= 0.4.3 =
* Widened the connector card (620px → 820px max-width) — it read too narrow
  on a standard desktop wp-admin screen
* Added responsive breakpoints: the stat grid drops from 3 to 2 to 1 columns
  on narrower screens instead of staying sparse or overflowing

= 0.4.2 =
* Removed the Tracking ID field from "Connect manually" — a pairing code
  always sets it automatically, so a manually typed value was just getting
  silently overwritten. Only the pairing code is entered by hand now.

= 0.4.1 =
* Restored the "Avg response" stat tile (6 tiles total, matching the mockup)
  now that get-site-summary actually computes and returns avg_response_ms

= 0.4.0 =
* Settings screen rebuilt to match the shared connector-contract mockup:
  brand header, pulse-dot status, incident line, and a down-state alert banner
* "Connect manually" is now one section with both Tracking ID and Pairing
  code fields behind a single Save button, replacing the separate top-of-page
  Tracking ID form
* Tracking ID is now populated automatically by the connect handshake
  (bundled with the plugin token) instead of always requiring manual entry

= 0.3.1 =
* Redesigned the Connector settings screen: status badge, at-a-glance stat
  tiles, and a collapsed pairing-code field instead of a plain table
* "Connect automatically" now opens in a new tab

= 0.3.0 =
* Self-hosted auto-updates via GitHub Releases
* Added GPLv2 license, security policy, and clean-uninstall support

= 0.2.0 =
* Added the connect handshake (automatic + pairing code) and the read-only
  site-summary widget

= 0.1.0 =
* Initial release: tracking snippet + tracking ID setting
