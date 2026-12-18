# Release Notes

### 5.0.0 (UNRELEASED)

**Self-hosted operators: read the [4.x → 5.x upgrade guide](https://yap.bmlt.app/miscellaneous/upgrading-from-yap-4x-to-yap-5x) before deploying.** Back up your database before upgrading.

5.0.0 includes every fix from 4.5.1, 4.5.2, 4.5.3 and 4.5.4 that applies to 5.0 (see those sections below). Two 4.5.3 fixes don't apply to 5.0: the `admin/voicemail` page fix [#1661], because the React admin replaces that page, and the post-upgrade HTTP 500 fix [#1641], because 5.0 runs migrations without booting Artisan on web requests. 5.0 still lists its console commands explicitly instead of discovering them (discovery reads `composer.json`, which the zip leaves out), and CI now boots the packaged zip, console and web, before it is published. [#1669]

#### Breaking changes

* **Laravel 10 → 12, PHP 8.3+.** `composer.json` requires `^8.3`; the official Docker image uses PHP 8.5. PHP 8.1 and PHP 8.2 are no longer supported. MySQL 8.0+ (or MariaDB 10.3+) is required.
* **Twilio signature validation on all inbound webhooks.** Yap 5.0 validates `X-Twilio-Signature` on every Twilio-facing route (full IVR, SMS, voicemail, dialback, status callbacks). Validation fails closed: an empty `twilio_auth_token` or a URL/proxy mismatch causes HTTP 403 on every inbound call. [#1589]
* **Trusted proxies are opt-in.** `TrustProxies` no longer defaults to `*`. Set `TRUSTED_PROXIES` when behind ngrok, a load balancer, or another reverse proxy so signature validation sees the public URL Twilio signed. [#1589]
* **Do not use `SESSION_DRIVER=database`.** Yap's `sessions` table stores call PINs, not Laravel sessions.
* **Admin auth is Sanctum.** The legacy `AdminAuthenticator` and cookie-based admin API are removed. Authenticate with `POST /api/v1/login` and send a bearer token. Several legacy routes are removed or moved — see the upgrade guide.
* **Admin UI is a React SPA** at `/admin`. Legacy `/adminv2` and server-rendered admin pages are gone.
* **WebChat and WebRTC are experimental and default off.** Routes are not registered while disabled.
* **Custom extensions:** `ConfigData::getVolunteers()` / `getVolunteersRecursively()` / `getGroupVolunteers()` now return decoded objects with expanded shift schedules (4.5.x returned raw JSON strings).

#### Features and fixes

* **BMLT Geo as a geocoding provider.** Yap can use [BMLT Geo](https://geo.aws.bmlt.app), BMLT's hosted geocoding service, instead of calling Google Maps with your own key. Set `$geocoding_provider = "bmlt_geo";` and `$bmlt_geo_api_key` (or the `BMLT_GEO_API_KEY` environment variable); `$google_maps_api_key` is then not required. Location and time zone lookups for meeting search, SMS and helpline routing all go through the selected provider, and `custom_geocoding` and `timezone_default` still come first. With BMLT Geo, `location_lookup_bias` becomes a country preference rather than a filter. System Health checks the selected provider and explains a rejected key, an unapproved account, a rate limit or an unreachable service. Google Maps stays the default, so existing installs are unchanged. See [Geocoding Providers](https://yap.bmlt.app/general/geocoding-providers). [#1714]

* **One-time database upgrade for older installs.** Databases from before Yap 4.0 can still have tables in `latin1`, MyISAM or another `utf8mb4` collation, and without some indexes, because the automatic migrations skip tables that already exist. Joins on `callsid` between those tables can't use an index, which made **Restore hidden voicemails** time out on a large install. **System Health** now shows top-level admins a **Database Upgrade** card listing the tables that differ from a fresh install, and **Upgrade database** converts them to InnoDB and `utf8mb4_unicode_ci` and adds the missing indexes, one table at a time. It doesn't run on its own: writes to a table wait while it is rewritten, so run it when the helpline is quiet. In testing, 240,000 call events took about 2 seconds on a fast server; allow a minute or two on slow shared hosting. Yap works on the old tables until then, and the upgrade advisor shows a warning. Fresh installs, and upgraded ones, also get new indexes on `event_status (callsid, event_id)`, `sessions.callsid`, `sessions.pin`, `records.start_time`, `records_events.event_time` and `cache_records_conference_participants.guid`, used by the voicemail list, dialback and reports. See the [upgrade guide](https://yap.bmlt.app/miscellaneous/upgrading-from-yap-4x-to-yap-5x#one-time-database-upgrade-for-older-installs). [#1709]

* **Twilio webhook failures show on System Health.** Every HTTP 5xx a Twilio webhook returns is recorded with the route, time, CallSid and exception, and shown to top-level admins on **System Health** (the last 25, with each call's events) and the **Dashboard** (counts for the last 24 hours and 7 days). Before, a caller hearing "an application error has occurred" was the only signal. Records are kept 30 days and never include the caller's number or input. [#1686]

* **Admin login fixes for BMLT users, username clashes, leftover sessions and password hashes.** The 5.0 betas checked permissions against both the bearer token and the session cookie, and stored BMLT logins as local users. [#1674]
  * Permissions now come only from the bearer token's user. The session can no longer grant anything: logging in starts from an empty session, so a session left over in the browser doesn't carry admin rights into the next login.
  * Every BMLT login is checked with BMLT. Yap no longer keeps a copy of BMLT passwords, so a changed or disabled BMLT password takes effect at the next login. Service-body rights are reloaded from BMLT at every login too.
  * A BMLT login with the same username as a local yap account is refused. The local account still signs in with its local password. Before, the BMLT password got a token for the local account, admin rights included.
  * Login and `/api/v1/user` responses no longer include the password hash.
  * **Upgrade note for 5.0.0 beta users:** the upgrade revokes every API token, so everyone signs in again. Users rows created by BMLT logins lose their stored password. They are recognized as rows whose name is exactly the username (same capitalization), with no admin flag and no permissions. A local account that matches that pattern loses its password too: delete it in **Users** and create it again.

* **Local passwords are stored as salted bcrypt hashes.** Yap used to store unsalted SHA-256 hashes, which are quick to crack from a leaked `users` table or SQL dump, and gave two users with the same password the same hash. New and changed passwords now use Laravel's `Hash::make()`. Existing SHA-256 hashes keep working and are replaced with bcrypt the next time that user logs in. Admins created by hand with `SHA2(…, 256)`, as the [users docs](https://yap.bmlt.app/general/users) describe, still log in the same way. No migration is needed; `users.password` already fits a bcrypt hash. [#1675]

* **Voicemail playback and email attachments work with Twilio media auth.** Twilio now requires HTTP Basic Auth on stored recordings, so raw `api.twilio.com` links returned 401. Voicemail links in SMS and email notifications, and **Play** in the admin voicemail list, now go through a signed `/media` endpoint that fetches the recording with the account credentials and streams it back. The endpoint rejects unsigned, tampered, or expired links and anything not hosted on `api.twilio.com`. Email attachments are fetched with Basic Auth too, so they contain the real audio; if the fetch fails, the email is still sent with the link. Ports the 4.5.2 fix to 5.0. [#1664]

* **Fake-Twilio call/SMS simulator for development and CI.** With `TWILIO_FAKE_MODE=true` (ignored in production), Yap records outbound Twilio API requests in the database instead of sending them. `php artisan yap:simulate` then drives signed calls and SMS over real HTTP against a running instance, follows the TwiML, and asserts on what callers hear and on the captured Twilio requests. Scenarios cover meeting search by phone and SMS, and helpline volunteer routing (answer, or no-answer → voicemail). `timezone_default` can now also be given as an array. See the [simulator docs](https://yap.bmlt.app/miscellaneous/simulator). [#1650]
  * 14 more scenarios cover every caller-facing flow: the language selector, voice location search with province lookup, result sort and search radius, post-call SMS, the JFT and SPAD, custom extensions, the blocklist, the no-coverage fallback number, gender routing under each call strategy, call blasting, a caller hanging up before the volunteer accepts, voicemail notifications by SMS and email, dialback, and SMS helpline routing. They run in CI with `--seed`. In fake mode, voicemail email and recording downloads are captured instead of sent, and the readings come from recorded pages. [#1681]

* **SMS helpline requests no longer fail with HTTP 500.** Texting the helpline keyword with a location (`talk 14456`) read the texter's number only from an `OriginalCallerId` parameter that Twilio never sends. Every such text failed before the texter was confirmed or any volunteer was notified. The texter's number now comes from `From`. Found by the simulator's `sms-helpline` scenario. [#1681]
* **Volunteers no longer hear "an application error has occurred" when the caller hangs up first.** If the caller hangs up while a volunteer is on the "press 1" prompt (or just as the volunteer answers), the conference has already ended; `helpline-answer-response` and `helpline-outdial-response` now tell the volunteer the caller hung up, record `VOLUNTEER_ANSWERED_BUT_CALLER_HUP`, and hang up instead of returning HTTP 500. A Twilio API error on the conference lookup is handled the same way. [#1644]
* **Voicemail Delete removes the recording from Twilio.** The admin list uses the voicemail event's own CallSid, so rows that have no call record can be deleted. Delete permanently removes the audio from the Twilio account (a recording Twilio has already removed still disappears from Yap), and several voicemails can be deleted at once. [#1641]
* **Restore hidden voicemails from the admin UI.** Before 4.5.3, Delete only hid a voicemail in Yap and left its recording in Twilio. When a service body has voicemails like that, its **Voicemail** list shows how many and a **Restore hidden voicemails** button. Restoring puts them back on the list; deleting them there then removes the recordings from Twilio. No shell access or `php artisan` is needed. Voicemails deleted by 4.5.3 or a 5.0 beta may come back too, because those versions marked them the same way; delete them again and they go. Voicemails deleted from now on are marked as deleted from Twilio and are never offered for restore. [#1704]
* **Voicemail restore and bulk delete no longer time out on large databases** (the 4.5.4 fixes). **Restore hidden voicemails** no longer joins the call history tables on `callsid`, so it stays fast even before the one-time database upgrade [#1709] has been run. If a restore request does time out, the list and hidden count reload to show what was restored instead of only an error. **Delete selected** now deletes in batches of 25 and shows how many have been deleted so far. [#1708] [#1712]
* **Helpline dialer waits between conference lookups and survives Twilio errors.** The conference-lookup retry loop in `helpline-dialer` called `sleep(0.5)`, which PHP truncates to `sleep(0)`, so all eight reads fired back to back instead of over about 4 seconds. A volunteer could be dialed into a conference that wasn't visible yet. Retries are now 500ms apart. A Twilio error on the conference lookup is retried like an empty result instead of returning HTTP 500 mid-call. Port of #1632 from 4.5.3. [#1665]
* **Skip conference lookup on helpline cleanup callbacks.** `HelplineController::dial()` no longer retries Twilio conference reads for status callbacks that never consume the result (empty `CallStatus`, SequenceNumber 2/3). Those lookups always exhausted the retry budget after the conference had already ended, holding PHP workers long enough to time out caller-facing webhooks such as voicemail TwiML. Lookup retries are also capped at 8 (worst case observed is ~4). [#1631]
* **Upgrade advisor Twilio compliance checks.** `/api/v1/upgrade` and the admin **Dashboard** / **System Health** pages now validate Twilio account type, US voice geo permissions, Trust Hub profile, A2P SMS brand registration, and toll-free verification — surfacing configuration issues that block volunteer outbound dialing or SMS meeting results before callers get stuck on hold. [#1615]
* **Operator docs and admin UI use upgrade advisor instead of CLI.** Operator-facing documentation and the HTTP 503 migration page no longer instruct running `php artisan` commands. Preflight checks are surfaced on **Dashboard** and the new **System Health** page; `yap:preflight` remains documented for developers in `CONTRIBUTE.md`. [#1617]
* **Dropped destructive UUID migration for `users.id`.** Yap 5.0 keeps integer auto-increment user ids (same as 4.5.x). Sanctum API tokens use the integer primary key; usernames remain the stable operator-facing identifier. Early 5.0.0 betas that already ran the UUID migration must restore from backup before upgrading to the final 5.0.0 release.
* **Fixed gender routing always dialing MALE volunteers.** A regression in the `$_SESSION` → `session()` rewrite turned the caller's gender selection into a boolean existence check, so on service bodies with `gender_routing_enabled` a caller who pressed 2 to speak to a woman — or 3 to speak to either — was routed to a male volunteer, and fell through to the fallback number or voicemail when no male volunteer was on shift. **`5.0.0-beta1` and `5.0.0-beta2` are affected**; upgrade if you use gender routing. [#1578]
* **Fixed service-body override settings not seeding at login for database-authenticated admins.** A regression in the `$_SESSION` → `session()` rewrite passed the full service-body rights array to `setConfigForService()` on the V2 auth path instead of the first service-body id, so override settings never landed in the admin session and the settings UI showed global defaults for service-body admins. [#1579]
* **Logging out now ends the BMLT root server session.** The logout request was missing a `/` and 404ed whenever `bmlt_root_server` had no trailing slash, leaving the BMLT session open until it expired. Root server URLs (`bmlt_root_server`, `helpline_bmlt_root_server`, `tomato_url`) are now normalized, so a trailing slash no longer produces `//` in requests or breaks the tomato helpline-routing ownership check. [#1659]
* **The release zip no longer ships development packages.** `vendor/` in the zip now holds only Yap's runtime dependencies. PHPUnit, Pest, Mockery, Faker and PHP_CodeSniffer are gone, and CI fails if one comes back. A malware scanner had flagged PHP_CodeSniffer's syntax-error test fixtures; that was a false positive, but they had no place in a production install. Unpacking over an existing install leaves the old copies in `vendor/`; nothing loads them, and they can be deleted. [#1702]
* Fixed the WebChat volunteer SMS webhook (`/webchat-sms`) accepting and routing inbound messages even when WebChat was disabled. [#1577]
* Volunteer shifts display are now sorted by day [#1338]
* Custom Extensions are now included in call detail reports [#1433]
* Dialbacks are now included in the call detail reports [#1409]
* HTML formatted notifications for voicemail.
* Added enabled field to volunteer CSV and JSON exports, with download buttons on Volunteers page [#1411]
* Root service body admins can now access meeting request logs that have no service_body_id assigned [#1399]
* **Legacy schema catch-up for long-running installs.** Upgrades from pre-Laravel databases automatically add missing columns (including `records_events.type` and `records.type`) on the first HTTP request. Manual `ALTER TABLE` is no longer required. [#1613]

### 4.5.4 (December 8, 2026)
* Added a **Restore hidden voicemails** button to the admin **Voicemail** page, so restoring needs no shell access or `php artisan`. Before 4.5.3, Delete only hid a voicemail in Yap and left its recording in Twilio. When a service body has voicemails like that, its Voicemail page shows how many and offers the button; it asks for confirmation, then puts them back on the list, and deleting them there removes the recordings from Twilio. Only admins of that service body can restore. Voicemails deleted by 4.5.3 come back too, because 4.5.3 marked them the same way; delete them again and they go (a recording Twilio has already removed still disappears from Yap). Voicemails deleted from now on are marked as deleted from Twilio and are never offered for restore. [#1706]
* Fixed **Restore hidden voicemails** timing out in the browser on large or older databases (where the call history tables still use the pre-Laravel character set). The restore finished on the server, but the page reported an error. If a restore request does time out, the page now reloads to show the real list instead of only an error. [#1708]
* Fixed **Delete selected** timing out when many voicemails are selected. The selection is now deleted in batches of 25, and the progress shows how many have been deleted so far. [#1708]

### 4.5.3 (November 1, 2026)
* Fixed `admin/voicemail` returning HTTP 500 (`Undefined array key "service_body_id"`) when opened without a `service_body_id`. It now redirects to the service body list. [#1661]
* Fixed Just For Today readings, which stopped loading because the feed moved from `jftna.org` to `jft.na.org`. Updated `bmlt/fetch-meditation` to 1.3.7. [#1655]
* Fixed every page (including `/admin`) returning HTTP 500 after upgrading to 4.5.3-beta1. The new `yap:voicemail-undelete` console command made Laravel scan `app/Console/Commands`, which reads `composer.json`, and the release zip does not include that file. Commands are now registered explicitly, and CI boots the packaged app to catch this. [#1641]
* Volunteers no longer hear "an application error has occurred" when the caller hangs up just before they press 1 (or just as they answer). `helpline-answer-response` and `helpline-outdial-response` now tell the volunteer the caller hung up, record `VOLUNTEER_ANSWERED_BUT_CALLER_HUP`, and hang up instead of returning HTTP 500. A Twilio API error on the conference lookup is handled the same way. [#1644]
* Voicemail Delete now removes the recording from Twilio, and voicemails that have no call record (timestamp only) can be deleted. The admin list can select multiple rows and delete them together. Delete permanently removes the audio from the Twilio account; a recording that is already gone is still removed from the Yap list. [#1641]
* Added a `yap:voicemail-undelete` console command that puts back voicemails that were only hidden in Yap and whose audio is still in Twilio, so they can be deleted for real. Release installs don't include `artisan`, so most operators can't run it; Yap 5.0 adds a **Restore hidden voicemails** button to each service body's **Voicemail** list instead. [#1641] [#1704]
* Skip conference lookup on helpline cleanup callbacks. `HelplineController::dial()` no longer retries Twilio conference reads for status callbacks that never consume the result (empty `CallStatus`, SequenceNumber 2/3). Those lookups always exhausted the retry budget after the conference had already ended, holding PHP workers long enough to time out caller-facing webhooks such as voicemail TwiML. Lookup retries are also capped at 8 (worst case observed is ~4). [#1634]
* Fixed the helpline dialer's conference-lookup retry loop never waiting between attempts (`sleep(0.5)` truncates to `sleep(0)`), and a transient Twilio error on the lookup returning HTTP 500 mid-call. Retries are now 500ms apart, and a Twilio error is retried like an empty result. [#1630]

### 4.5.2 (August 15, 2026)
* Fixed Twilio webhook signature validation rejecting every request whose URL carries a query string, which broke the IVR past the first prompt (`input-method.php`, `status.php`, and the helpline dialer callbacks all returned 403 "Forbidden"). The signature is now checked against the raw request URI instead of Laravel's normalized `fullUrl()`, which re-sorted the query parameters and re-encoded spaces. [#1573]
* Added an authenticated media proxy so voicemail recording links in notification emails, SMS, and the admin portal keep working now that Twilio enforces HTTP Basic Auth on media URLs. Links are served through a signed YAP endpoint that streams the recording using the account credentials server-side. [#1573]
* Enforce Twilio webhook signature validation on all inbound routes (IVR call flow, SMS gateway, voicemail, dialback, helpline routing, status callbacks, TwiML readings) so spoofed requests are rejected. [#1569]
* Fix for stale conferences being matched during call blasting. Conference lookups now filter on `status=in-progress` so a completed conference with the same name is no longer returned. [#1563]

### 4.5.1 (May 14, 2026)
* Added Twilio SHAKEN/STIR trusted calling support. CallToken is forwarded from inbound to outbound calls to maintain full attestation (Level A). StirVerstat is logged on inbound calls for observability. [#1560]

### 4.5.0 (July 11, 2025)
* Added new feature that allow for creating a custom prompt for language selection feature. [#1228]
* Fix to add some missing translations for Spanish.
* Fix for SMS + Email full translation for language selected by caller. [#1387]
* Fix for dialback when language selection is enabled, extra digit selection would not be included in the dialback string [#1372]
* Fix for some meditations that weren't working, using the fetch-meditation library now [#1365]
* Fix for regression with caching Geocoding requests [#1390]
* Doubled the amount of eventual consistency retries for conferences [#1363]
* Retired SMS capability to return meditations.
* Retired support for PHP 8.1

### 4.4.6 (May 25, 2025)
* Fix for some metric summaries on some services due to improper type casting. [#1341]

### 4.4.5 (May 21, 2025)
* Fix for Groups dropdown not functioning due to type handling differences between mysql driver usages [#1339]

### 4.4.4 (May 10, 2025)
* Feature to ignore Rest Errors with Twilio for Fake Credentials.
* Remove status from login page.

### 4.4.3 (April 16, 2025)
* Fix for blocklist capability working inconsistenly [#1329]

### 4.4.2 (March 12, 2025)
* Support for Gather 2.0 added. [#1323]

### 4.4.1 (November 4, 2024)
* Added new feature that allows for tagging languages to volunteers prior to enabling language routing with `language_selections_tagging`. [#1178]
* Fix for editing groups, configuration and call handling. [#1194] [#1222]

### 4.4.0 (September 10, 2024)
* Added a feature to download recursive volunteer lists in either JSON or CSV format.  Report also includes service body and notes field now. [#1122]
* Dealing with cases where no timezone is set for a volunteer.  Those volunteers are excluded. [#1121]
* Validation for empty timezones for volunteer shifts. [#1121]
* Adding SPAD playback metrics.
* Adding a feature that lets you override words for specific languages.
* Fix for mislabeled caller consent event for SMS. [#1144]
* Fix for missing timezone labels for Indianapolis. [#1121]
* Fix for bug with mis-labeled Meetings (SMS) metrics which was being reported as Volunteer (SMS) on the reports Usage Summary chart.
* Fix for bug with missed called metrics [#1114]

### 4.3.6 (July 14, 2024)
* Fix for non-loading installer.

### 4.3.5 (May 9, 2024)
* Fix for BMLT based logins not working in some cases.
* Fix for call detail records table on the Reports page that wouldn't render all records.  Call events are now in a modal window with a magnifying glass that triggers the open. [#1034] 
* Fix for auto expanding call details on mobile by eliminating sub tables and moving the events to a modal window. [#610]

### 4.3.4 (May 5, 2024)
* Fix for dialback dialing. [#1021]
* Fix for when an invalid or busy number is specified for a volunteer. [#971]

### 4.3.3 (May 1, 2024)
* Fix for reports where they are always recursing service bodies regardless of the setting [#980]
* Fix for metrics counts summaries.
* Fix for language word overrides. [#997]
* Removing `file_get_contents()` usage to support some cases where servers may be misconfigured.  Requires the `fileinfo` PHP extension to be enabled.
* Using native Laravel database migrations.

### 4.3.2 (March 21, 2024)
* Fixes some admin logins for BMLT users with special characters. [#973]
* Fixes validation for when there is no phone number set for volunteers on the Admin interface. [#975]
* Improvements for CORS handling.

### 4.3.1 (March 19, 2024)
* Fixes for call blasting and post call handling. [#960]
* Fixes for invalid SMTP settings error message in the upgrade advisor.
* Fixes for when a BMLT user login happens and no service body rights have been assigned.

### 4.3.0 (March 11, 2024)
* Added feature for SPAD playback `spad_option`.
* Added the ability to refine the spoken pronunciation of locations. [#917]
* Added the ability to delete groups. [#680]
* Added phone number validation for volunteers. Default is for US phone numbers, but can be configured, review the documentation for options. [#704]
* Added the ability to edit a single shift for a volunteer. [#824]
* Fix for scenario when no volunteers answer and caller hangs up before transferred to voicemail [#570]
* Fix for incorrect calculation of total and missed calls metrics on reports page.
* Fix for scenario when `sms_combine` is enabled and `sms_ask` is disabled. [#706]
* Fix to check that if postal code gathering is disabled and a service body override it set, that the service body override takes precedence. [#818]
* Fix for a condition where if you visit the `/admin` page before `/` you would receive service body overrides in your session.
* All endpoints can now receive a `callback` querystring parameter that returns JSONP if it's a JSON response endpoint.
* Yap now requires PHP version 8.1 and higher.

### 4.2.11 (September 5, 2023)
* Sometime in August 2023, Twilio introduced a change in API Behavior. The conferences API now seems to be eventually consistent. This change adds retry logic that addresses this timing issue.
* User Agent updated to a more current one.

### 4.2.10 (July 2, 2023)
* Added explicit notification that SMS will be sent in response to meeting search request; reflected this in report. This is to satisfy regulatory requirements regarding explicit consent.

### 4.2.9 (June 18, 2023)
* Fix for issue when many volunteers are set for a service body and data becomes corrupted due to underlying database field size. [#809]

### 4.2.8 (December 28, 2022).
* Fix for issue where SMS notifications wouldn't send for voicemails with Responder setting. [#709]

### 4.2.7 (October 28, 2022)
* Fix for reports regression introduced by adding the pin.  Removed for now, and will re-incorporate in the future.

### 4.2.6 (October 25, 2022)
* Fix for www.jftna.org broken certificate issue.  Swapped to jftna.org. [#691]
* Fix for some servers that don't have credentials in config.php.  When that is the case, pages that require Twilio credentials will return a 403 Forbidden page. [#681]
* Fix for config api not returning correct mime type. [#684]

### 4.2.5 (October 17, 2022)
* Fix for status notification messages on the admin interface login page as a result of moving it there.  This issue occurs when a value is purposefully left out of config.php, but intended to be inherited from a service body. A new option has been added to specifically hide some specific errors.  More information is [here](https://yap.bmlt.app/general/exclude-errors). [#677]
* Fix for broken links on the status button on the admin interface.

### 4.2.4 (October 16, 2022)
* Security fixes and enhancements for dialback. [#527]
  * Dialback is now restricted to a PIN that is stored for each call and visible in the admin portal under the voicemail and reports section.
  * When `$sms_dialback_options` is enabled some SMS messages will have information about the PIN and a special magic link for dialing back.  These SMS messages are 1) when a volunteer receives an incoming call SMS and 2) when a voicemail notification SMS is received.  More information about how to configure these options [here](https://yap.bmlt.app/helpline/dialback).
* Added documentation links to Settings page in the admin interface.  
* Decoupled warnings from upgrade advisor, restyled and added to the admin login page.

### 4.2.3 (October 15, 2022)
* Option added to disable SMS (`sms_disable`) after a call completed returning meeting results back to the caller. [#663]
* Fix for multi-language support response not returning correct mime type.

### 4.2.2 (October 7, 2022)
* Fix for User-Agent issue that appears to be present on SiteGround hosted root servers. [#660]

### 4.2.1 (September 29, 2022)
* SMS blackhole feature [#656]
* Fixed an issue with `All` metrics.  Only available now for Yap admins. [#658]

### 4.2.0 (September 9, 2022)
* Yap now requires PHP version 8.0 and higher. [#623]
* Added support for downloading the list of volunteers in JSON format for a given service body. [#612]
* Added support for customizing SMS for incoming calls. [#636]
* Show missed calls also as a percentage of total calls received.
* Metric endpoint now returns volunteer missed and answered metrics, not exposed to UI yet. [#632]
* Fixed an issue where `override_service_body_config_id` wasn't checking cache for session settings. [#648]
* Fixed issue when metric summaries wouldn't zero out between switching service bodies.
* Fixed issue with metric summary for Volunteer SMS which wasn't reporting correctly.
* Fixed issues with unassigned aka "General" metrics, when no service body is known or defined at a point in a call or SMS. [#627]
* Fixed an issue with reports not recursing more than one level. [#620]

### 4.1.2 (August 17, 2022)
* Fixed an issue where leading whitespace could cause corrupted xml output resulting in failed calls. [#621]

### 4.1.1 (August 14, 2022)
* Use the current logged-in users' settings for the Admin Portal.  This suppresses the Twilio error for Zonal Yap Servers for service bodies. [#614]
* Missed call summary metric for reports [#611]
* Fix for missing additional volunteers on reports regression. [#613]

### 4.1.0 (August 6, 2022)
* Added date picker for reports. [#574]
* Added support for downloading the list of volunteers for a given service body. [#595]
* Added support for SMS reporting and metrics. [#574]
* Added metrics points for when there is no data. [#530]
* Added reporting metrics summary feature with some basic metrics. [#574]
* Fix for data missing for meeting lookups. [#594] [#586]
* Fix for loading map points on reports.  Rendering enhanced.
* Fix to handle metrics and reporting bugs for when service body tracking fails. [#530]
* Fix for how metrics service body id lookup happens. [#530] 
* Fix for upgrade advisor regression. [#589]
* Fallback routing for when helpline field was never set and volunteer routing is disabled.

### 4.0.4 (February 18, 2022)
* Fix for language fallback for volunteers.  It will now correctly use the first language in `language_selections` if none are selected for each volunteer.  Otherwise it will use `language`.

### 4.0.3 (December 25, 2021)
* Fix for additional scenarios where voicemail deletion would not complete sucessfully. [#576]

### 4.0.2 (December 18, 2021)
* Fix for allowing deletions of voicemail for native admin users. [#576]   
* Fix for anonymous numbers (+266696687) that are attemping to receive SMS, they will not be able to per Twilio's API rules. [#571]  
* Added note to explain the limitation in using greetings with Call Handling vs Service Body Configuration and Precedence. 

### 4.0.1 (November 28, 2021)
* Fix logouts there were not completing for BMLT based users. [#563]  
* Fix for extra prompt bypass when disabling postal code gathering. [#568]
* Group management page optimizations and fixes.
* Translations for gender prompts were not overridable.
* Autocomplete for username / password forms.

### 4.0.0 (October 16, 2021)
* Voicemail deletion feature. [#528]
* Gender routing with no preference option. [#523]
* Geocoding overriding feature allows for specifying locations with latitude and longitude to override Google Geocoding lookups [#552]
* Minor report formatting enhancements including some Metadata column text wrapping and using tooltips.
* Fix for unspecified language volunteers not correctly using fallback language setting.  The new fallback is whatever the first setting is in the `language_selections` setting.  [#507]
* Fix for music on hold not inheriting from redirected service body volunteer routing. [#532]
* Fix for groups page dropdown when no service body is selected. [#505]
* Fix for gender selection for service body overrides.
* Fix for gender selection response always in English. [#506]
* Fix for volunteer SMS routing (no support for Gender or Language options at this time). [#508]
* Fix for servers that would not accept POST for Music On Hold, now requires GET.
* Fix for primary contact number not being shown on service body configuration screens for SMS volunteer routing. [#509]
* Fix for database related edge case for null values in service body configuration.
* Fix for recursive metrics not being shown. [#511]
* Migration to Laravel Framework. [#483]

### 3.10.0 (October 3, 2021)
* Fix for faulty tomato helpline routing when service body ID collisions occur between local root server and tomato. [#546]

### 3.9.9 (November 23, 2020)
* Fix for is_admin db column on some systems not being set as PHP boolean. [#486]

### 3.9.8 (November 21, 2020)
* Fix for gender selected voice menu.
* Instructions for de-selecting items in the Users management modal. 

### 3.9.7 (October 24, 2020)
* Bug fix for incorrect user-agent header.

### 3.9.6 (October 24, 2020)
* BMLT auth (yap auth v1) session cookies no longer stored on disk. [#309]
* Use GET requests instead of POST requests for BMLT user auth verification and logouts [#485]
* Changes to cache rules that are more sane.
* Auto pruning of expired cache entries [#474]
* Yap based administrators the ability from the Settings page on the admin UI to clear database cache.

### 3.9.5 (September 27, 2020)
* Fix for regression in some call events. [#478]
* Fix for caching response times. [#474]

### 3.9.4 (September 16, 2020)
* Performance tuning for reports.
* Documentation url fixes.

### 3.9.3 (September 4, 2020)
* Added `virtual_meeting_additional_info` as part of spoken response for meetings searches with formats `TC` and `VM` or `HY`.  [#465]
* Added a fix for `disable_postal_code_gather` which allows it to work independent of `jft_option` settings.
* Fix for missing `<?php` tag on installer. [#463]

### 3.9.2 (August 8, 2020)
* Fix for issue where service body configuration precedence was only considering one level [#460]
* Added cache clearing endpoint.

### 3.9.1 (July 29, 2020)
* Fix for some webservers which were not rendering meeting search results page correctly. [#457]

### 3.9.0 (July 27, 2020)
* Added the `include_format_details` option which can return details such as information about meetings being Virtual, Hybrid, and/or Facility is Temporarily Closed.
* Added parent service body names and IDs for service body selection.
* Saying links (`say_links`) is now an option which is disabled by default.
* User modal titling fixes.
* Fixes for metrics reports and performance improvements.

### 3.8.2 (July 25, 2020)
* Fixes for terminology refactor. [#451]

### 3.8.1 (July 21, 2020)
* Fix for SMS summary page javascript issue. [#449]

### 3.8.0 (July 19,2020)
* Dark mode theme for Admin UI.
* Admin UI for management of non-BMLT users. [#340]
* State/province lookup by digit menu. [#422]
* Added check for semanticAdmin in the upgrade advisor. [#431]
* Bundles croutonjs from npmjs.

### 3.7.5 (July 14, 2020)
* Fix for infinite Searching option which did not consider initial webhook. [#446]

### 3.7.4 (May 20, 2020)
* Support for HY format.

### 3.7.3 (May 12, 2020)
* Fix for hamburger menu not working on admin UI [#419]

### 3.7.2 (May 5, 2020)
* Normalize timeouts for prompts. [#418]

### 3.7.1 (May 1, 2020)
* Added database caching for externals HTTPS request for improving performance.
* Added a simple ping page for load balancer health checks.
* Zip package now extracts into a folder.

### 3.7.0 (April 16, 2020)
* Introducing Yap installer. [#373]
* Added custom extensions feature that allows for setting up arbitrary call forwards and/or prompt playbacks. (https://yap.bmlt.app/helpline/custom-extensions) [#355]
* Added an option to combine SMS messages into a single SMS versus individual ones.
* Added virtual links for those meetings tagged with VM for location-centric virtual meetings.
* Added support for temporary closures format which hides physical addresses if virtual link is present.
* Added configuration option to include unpublished meetings.
* Added time format customization option.
* Added meeting results voice suppression option.
* Added croutonjs as meeting summary page for SMS.
* Added the ability to call in and listen to voicemail messages. [#384]
* Added map link language support.
* Performance improvements for reports.
* Fixed encoding issues with JFT. [#414]
* Dropping support for Internet Explorer 11. [#389]

### 3.6.4 (February 4, 2020)
* Fix for meeting playback being calculated as UTC timezone.

### 3.6.3 (January 30, 2020)
* Added auto selecting of service body when only one is available to current user. [#377]
* Added service body announcement option for volunteer routing. [#382]
* Changed default menu option for dialback to 9.
* Fix for speech gathering option. [#372]
* Fix for aligning metrics summary colors with map pins for reports. [#370]
* Fix to prevent Twilio credentials from being overridden mid-call. [#375]
* Fix for SMS summary page map link not working on some Android phones. [#380]

### 3.6.2 (January 18, 2020)
* Added simple check for state/province in SMS meeting search. [#369]
* Added toggle switch for recursively running reports [#365]
* Added request caching to improve performance. 
* Fix for filtering out services bodies you don't have rights to in "All" mode for reports [#364]
* Fix for tomato meeting searches on by default.

### 3.6.1 (January 5, 2020)
* Fix for null coordinate responses in map data. [#363]
* Fix for service body name in reports.

### 3.6.0 (January 4, 2020)
* Added favicon.
* Added mapping of call events with POI CSV downloads. [#353]
* Added call event for helpline routing.
* Added setting for using Tomato for meeting searches. [#357]
* Added the ability to add distance results to SMS. [#358]
* Added alerting capability, implemented for cases where reporting webhook not set. [#341]
* Added the service body name in the call events formatting.
* Changed metrics legend to match map legend.

### 3.5.5 (December 25, 2019)
* Fix in regression for status.php datetime formatting.

### 3.5.4 (December 25, 2019)
* Call records are paginated now. [#338]
* Performance improvements for reports.

### 3.5.3 (December 19, 2019)
* Voicemail play link is now an MP3. [#351]

### 3.5.2 (December 15, 2019)
* Fix for large data responses being truncated by MySQL. [#350]

### 3.5.1 (December 14, 2019)
* Added the ability to disable BMLT based authentication in favor of local auth. [#339]
* Added service body IDs in dropdowns on the admin UI. [#349]
* Several reports fixes. [#342] [#343] [#344] [#345] [#346] [#348]
* Fix for Play link not working on Call Handling modal for service bodies. [#347]

### 3.5.0 (December 4, 2019)
* Added database driven call detail records. [#289] [#285]
* Added the ability to "dialback". [#209]
* Added the ability to have custom filters for call routing. [#314]
* Added the ability to random cycle once, and then go to voicemail. [#310]
* Added the ability to have a volunteer answer a call without pressing 1. [#321]
* Added new and improved call blasting with volunteer detection. [#321]
* Added voicemail for call blasting. [#332]
* Added improved routing logic for Tomato based helpling routing [#329]
* Added support for custom campaigns to track metrics down to the phone number level. [#301]
* Added a new setting for the default language for volunteers when none is set.
* Added support for non-BMLT non-admin users.
* Pointing to tomato.bmltenabled.org now for 🍅 things.
* Fix for Language Volunteer routing not working [#325]
* Fix for SMS not properly higlighting addresses for app maps. [#317]
* Fix for SMS caller ID when Forced Caller ID is set. [#307]
* Fix for Helpline Redirect not working on a stock installation.
* Fix for digit map display in Settings in administration portal.
* Fix for Yap 2.x import for single quoted characters. [#318]
* Fix for some JFTs that had an ampersand.
* Fix for potential link blocking on SMS summary links using link rewrites [#328]
* Removed `helpline_search_unpublished` feature which was no longer in use.

### 3.4.0 (September 8, 2019)
* Service body direct dial by ID. [#302]
* Remappable digits for search types. [#292]
* Remappable digits for location search method.
* Allow for a title customization of the login screen. 
* Toll number bias. [#291]
* Query performance improvements. [#284]
* Tomato URL is overridable.
* Fix looping voicemail recordings [#300]
* Fix for JFT Option not disabling JFT text or voice. [#287]
* Fix for documentation deep link 404s. [#303] 
* Fix for Canadian French JFT not working.

### 3.3.1 (June 21, 2019)
* Disable speech recognition menus by default.

### 3.3.0 (June 18, 2019)
* Logo header on the login screen and version number display.
* Packaging improvements to reduce the size of the deployment (always packaging mainline deps).

### 3.2.0 (June 5, 2019)
* User name is now cached and stored in session. [#279]
* Call records are displayed in your local browser timezone now. [#282]
* Better handling of abbreviations with some textual cues. [#219]
* Database user authentication for global administrators.

### 3.1.1 (April 24, 2018)
* Italian translation
* Fix for bad XML encoding for Spanish JFT. [#273]
* Fix for non-working SMS volunteer routing. [#274]
* Fix for an edge case to render schedule ordering correctly [#162]
* Data point added to upgrade-advisor for getting the git hash for each build for QA and Beta users.
* Fix for duration not displaying properly on volunteer records. [#275]
* Fix for missing word in language files. [#276]

### 3.1.0 (April 18, 2019)
* Support for different voices for each languages. [#260]
* Metrics drilldown by service body. [#246]
* Minor tweaks to es-US translation. [#262]
* Fix for prompts not being utilized from service body config overrides. [#268]
* Fix for mobile check caching (it was being called once for each lookup).
* Fix for responder not working on some servers where the session cookie might be treated differently.

### 3.0.3 (April 8, 2019)
* Fix for overridden Twilio credentials that were not being utilized.
* Renamed "Add" to "Create" for creating new groups.
* Fix for Twilio warnings messaging landlines. Added mobile_check option. [#171]

### 3.0.2 (April 4, 2019)
* Added validation for URL fields in Calling Handling. [#228]
* Added language file for Australian English to simplify configuration. [#252] [#253]
* Added configurable initial pause. [#244]
* Fixed forever loading spinner for single service body entitled user. [#263]
* Removed the word "today" in meeting listings, fixes translations issue. [#261]

### 3.0.1 (March 31, 2019)
* Fix for no map link being sent when using include map link option. [#254]
* Added validation for shift time selection to avoid impossible shifts. [#210]
* Fixes for fr-CA translations.

### 3.0.0 (March 23, 2019)
* Call blasting which gives the ability to call all on shift volunteers simultaneously. [#60]
* Language based call routing and volunteers.  This feature allow you to set up a list of volunteers that speak a particular language and route calls to them if that language is selected. [#146]
* Gender based volunteer routing. [#136]
* Shadow feature which all for tandem based training of volunteers. [#144]
* Include location_text field from the BMLT in meeting responses (SMS and Voice Response). [#172]
* Option to disable voice recognition (useful for demos in a noisy room). [#173]
* Volunteer groups, which allow for re-using schedules of volunteers and sharing to other service bodies. [#103]
* Service body based configuration overrides.  This allows you to override any setting in your config.php from within the admin UI.  For example, with this feature you can have multiple Twilio API keys on a single Yap instance. [#223]
* Volunteer calling records with details and duration. [#105]
* Voicemail links are accessible by each respective service body in calling records section. [#105]
* Voicemail can be routed now to any volunteer using the Responder setting. [#211]
* United States Spanish Translation.
* Reporting interface that displays daily numbers of action types. [#110]
* Display name visible now on the Admin Interface (if using the root server >= 2.13.5) [#96]
* New UI theme for Admin interface.
* The SMS Summary option and SMS ask option can now be used together. [#238]

### 2.5.4 (February 2, 2019)
* Added the ability to hide postal code lookups. [#231]
* Minor textual change SMS Summary Page SMS message.
* Added the ability to create custom CSS for SMS summary page.
* Bug fix for "tomorrow" lookups that return no meetings.

### 2.5.3 (January 31, 2019)
* SMS Summary Page responsiveness

### 2.5.2 (January 31, 2019)
* SMS Summary option [#230]

### 2.5.1 (November 18, 2018)
* Fix for results not being filtered out that have passed in time already for the day [#189]

### 2.5.0 (October 24, 2018)
* Custom Query support, return all meetings for example for an isolated geographical area, for instance an island. [#11]
* Meeting results are default sorted starting today and then looping through the week (configurable). [#168]
* Added list view button for schedule rendering.
* Fix on volunteer management single shift add not respecting times. [#167]
* Fix for session initialization issue happening on at least one server. [#165]
* Fix for "jft" SMS gateway responses that were too long and hitting the 1600 character limit. [#163]
* Fix for schedule sorting not being respected in calendar view (still a known issue with time sequencing taking precedence). [#162]

### 2.4.0 (October 18, 2018)
* Support for multiple service body contacts (CSV) for email notifications for voicemail.
* Support for multiple service body contacts (CSV) for SMS notifications for voicemail.
* Show enabled volunteers highlighted in light grey, making non-enabled ones more obvious visually. [#161]
* Added the ability to add 7 day shifts with the same time block.
* Made debug logging disabled by default and added additional logging messages.

### 2.3.3 (October 8, 2018)
* Fix for double usage of "components" in Google Maps API bias. [#157]
* Fix for dealing with bad input as a result of voice recognition on IVR inputs. [#155]

### 2.3.2 (October 2, 2018)
* Hotfix for broken SMS sending of meeting list information due to a Twilio bug. [#150]

### 2.3.1 (September 30, 2018)
* Fixed the voice prompt to "press or say" in conjunction with being able to speak responses on menus.

### 2.3.0 (September 30, 2018)
* Added "jft" response to SMS gateway (support for English, French, Spanish and Brazilian). [#147]
* You can now press or say any option in the IVR menus.  
* Postal codes support speech recognition which assists with letters in Canadian ones. [#142]
* Added French Canadian language support.
* Migrated retired <Sms> to new <Message> TwiML tag.

### 2.2.2 (September 21, 2018)
* Playback link of custom prompts on service body configuration modal. [#143]
* Bug fix for non-default timezone adding for volunteers on single shift entry. [#138]
* Bug fix for top results count when less than the result_count_max property. [#139]
* Regression bug fix for helpline lookup failures not handled properly.
* Retry workflow instead of a hangup when no more meetings found for today for a given lookup.

### 2.2.1 (September 13, 2018)
* Use Redirect twilio verb instead of header function for redirects. [#133]
* Fix for int'l numbers that were not auto-prepending "+" on SMS voicemail notification. [#137] 
* README table of contents fixes

### 2.2.0 (August 28, 2018)
* Introducing helpline SMS routing. [#46]
* Notes field added for each volunteer to help with various metadata. [#127]
* Blocklist for automatically rejecting specific calls or messages. [#125]
* Fix for int'l numbers that were not auto-prepending "+" on SMS volunteer notification. [#124]

### 2.1.3 (August 14, 2018)
* Fix for no volunteers specified in schedule edge case. [#122]
* Phone Numbers page removed from admin portal.
* Security patch to prevent logins from masquerading root servers. 

### 2.1.2 (Aug 4, 2018)
* Tomato helpline routing feature.
* Fixing several bad regressions introduced in 2.1.1 (mostly configuration related). [#116] [#117] [#118]

### 2.1.1 (Aug 3, 2018)
* Initial pause happens while gather is occurring, allows for extension dialing.
* Fix for SMS voicemail link as MP3 @pjaudiomv.
* Fix for disabling volunteer routing after being set.
* Fix for legacy error handling for not finding helplines in favor of newer method.
* Security patch to hide smtp settings that were exposed in Settings page on admin portal.
* Security patch to whitelist all settings (preventing insecure overrides) @DeathCamel58.
* Security patch to whitelist all languages (prevents directory hopping) @DeathCamel58.

### 2.1.0 (July 27, 2018)
* Email notifications with voicemail (see the README for more information) [#113]
* Voicemails are now MP3s to ensure reliable playback and delivery even in the lowest of bandwidth situations.
* Bug fix: Titles were being cut off.  There is now a 2 second delay to prevent this from happening.
* Bug fix: Authentication issue with special characters resolved.
* Bug fix: Voicemail was not working with Forced CallerID, this was resolved.
* Bug fix: Volunteer routing with no numbers will automatically go to voicemail. [#112]

### 2.0.1 (July 22, 2018)
* Bug fix: A schedule with no volunteers now automatically goes to voicemail. [#107]
* Bug fix: Better error handling for saving service bodies and volunteers. 
* Bug fix: An invalid zip code or location was not handling correctly, now it does. [#106]

### 2.0.0 (July 19, 2018)
* The "Admin" portal. Yap has the ability to make managing helpline volunteers very easy. If you are using helpline volunteer routing in Yap 1.x, you know how painful it was.
* The "Admin" portal re-uses the BMLT permission hierarchy scheme. This means if you sign into the Yap admin portal, that user will only see their service bodies. This makes it very easy to allow service bodies to administer their own volunteers. 
* Eliminated the "yap" in the Helpline field and "HV" formats for tagging things. The admin portal makes it simple to add volunteers and schedules.
* Music on hold while dialing out to a volunteer. In Yap 1.x it was dead air.
* README.md has a table of contents (makes it easier to find things), the documentation itself needs a cleanup.
* Talks directly to Twilio API. This is the just beginning of the ability to hook into some more powerful functionality. With this requires adding your Twilio credentials to config.php. You will notice in the Admin portal that you can see all your provisioned numbers very easily.
* Music on Hold for volunteer routing with playlist capabilities.
* Music on Hold Customizations, you can supply any MP3 file or Shoutcast/Icecast stream.
* Voicemail capabilities for volunteer routing.
* Optional SMS notifications for new voicemail.
* Customizable call cycling algorithms (Loop Forever, Cycle Once and go to Voice Mail, or Random Forever).
* Quick button for adding/removing 24/7 shifts for volunteers.
* Optional SMS notification for information volunteers of inbound calls (with Caller ID, for easy callbacks).
* Updates to the upgrade-advisor.php for checking common root server misconfigurations.
* Forced Caller ID setting (Yap 1.x feature parity)
* Redirect service body to another (Yap 1.x feature parity)
* Configurable per call timeouts (Yap 1.x feature parity)
* Various UI bug fixes, smoother modal transitions.
* Improved voice recognition failure handing.
* Call session configuration, defaults and overrides.
* Settings page for viewing the various options and their current value.
* Configuration precedence model.
* Multi-lingual phone menu + admin portal support.
* Direct to service helpline routing option.
* Custom mp3 prompts for initial greeting and voicemail.
* Facebook Messenger Bot split off to it's own application.

### 1.3.3 (July 6, 2018)
* Added CAPTCHA to force dialing + made configuration options a little more flexible, this should prevent robocalls and fax dialers (ala Grasshopper).
* Improved setup documentation for Google API Keys + Search Radius on the BMLT.
* Added the location bias default to be US, improves search results.
* Making Helpline calls a prominent button on Facebook Messenger bot.
* Upgrading to Facebook Messenger API v3.0.
* Auto-pull hostname for host header async call for Facebook Messenger bot.

### 1.3.2 (June 29, 2018)
* Facebook Messenger bot responsiveness fix (avoids repeat message bug when response times out, long standing issue).
* Facebook Messenger bot remembers last searched location for day swaps.
* Facebook Messenger bot now returns helpline number if you type "talk".
* Minor change to CI workflow, not sending emails, slack only.

### 1.3.1 (June 1, 2018)
* Added the ability to change the outbound caller id to another verified Twilio number.
* Optional setting for force dialing message to indicate that the call was received and being processed.  (Useful for extension dialing with pausing) 

### 1.3.0 (May 24, 2018)
* Added option to skip location gathering for helpline routing.
* Playback of the Just For Today as a configurable option with a prompt.
* Added force dialing feature for wiring a Twilio number to just route somewhere else.

### 1.2.1 (May 23, 2018)
* Helpline to helpline redirection support.
* Added alternative authentication support `$alt_auth_method`, for non-SSL roots.
* Bug fix for tollfree bias configuration interpretation.
* Bug fix for <Pause> being inserted into SMS-only responses.

### 1.2.0 (April 28, 2018)
* Support for different postal code length expectations
* Location bias for international lookups
* Ignore formats option
* Added link to instructional video thanks @pjaudiomv
* Bug fix for unpublished meeting call routing

### 1.1.0 (April 24, 2018)
* New feature: language files with overrides, packaged with English and Pig Latin
* New feature: meeting start time grace period (default 15 minutes).  https://github.com/radius314/yap/issues/61
* Playback the Just For Today (hidden option right now)
* Documentation updates

### 1.0.0 (April 11, 2018)

### Yap First Commit (April 15, 2017)
https://github.com/radius314/yap/commit/ead27730db78a002c318ccfc26f63a484f30a6a3

### bmlt-vox last commit (March 21, 2017)
https://github.com/radius314/bmlt-vox/commit/113531f38bb31ff765d26a69aef85b1d16a9cc1a

### bmlt-vox first commit (April 27, 2016)
https://github.com/radius314/bmlt-vox/commit/ef3616f5f11b043af4cac92a7ce8695530e1e705
