# Geocoding Providers

---

Yap turns the location a caller or texter gives (a city, county or postal code) into coordinates, and looks up the time zone at those coordinates so meeting times are right. It can use either of two services for this, chosen with `$geocoding_provider` in `config.php`:

| `geocoding_provider` | Service | Key setting |
|---|---|---|
| `google` (default) | Google Maps Geocoding and Time Zone APIs | `$google_maps_api_key` |
| `bmlt_geo` | [BMLT Geo](https://geo.aws.bmlt.app), BMLT's hosted geocoding service | `$bmlt_geo_api_key` |

Existing installs don't need to change anything: without `$geocoding_provider`, Yap uses Google Maps exactly as before.

Only the selected provider's key is required. With BMLT Geo selected, `$google_maps_api_key` can be left out, and Yap never calls Google directly.

## Using BMLT Geo

BMLT Geo is a service the BMLT team runs in front of Google's geocoding and time zone APIs, with a shared cache. The latest BMLT server and bmlt-workflow can use it too. You don't need a Google account or billing to use it.

### Get a key

1. Register an account at [https://geo.aws.bmlt.app](https://geo.aws.bmlt.app) and verify your email address.
2. Wait for a BMLT Geo admin to approve the account. Approval is done by hand, so it can take a while. Ask in BMLT Slack if it's been a few days. Until the account is approved, every request with its keys is refused (HTTP 403), and System Health says so.
3. Create an API key under **Settings → API Keys**. Keys start with `geo_`.

### Switch Yap to BMLT Geo

Add these to `config.php`:

```php
static $geocoding_provider = "bmlt_geo";
static $bmlt_geo_api_key = "geo_...";
```

You can set the key in the `BMLT_GEO_API_KEY` environment variable instead of `config.php`. The environment variable wins if both are set. With the Docker image's config generator (Render), set `BMLT_GEO_API_KEY` and `YAP_SETTING_GEOCODING_PROVIDER=bmlt_geo`.

Then open **System Health** (or `https://your-yap-instance/api/v1/upgrade`). It geocodes a test address and looks up a test time zone with BMLT Geo, and reports any problem with the key.

To go back to Google Maps, remove `$geocoding_provider` (or set it to `"google"`) and make sure `$google_maps_api_key` is set.

### What Yap sends to BMLT Geo

- The key, in an `Authorization: Bearer` header. Yap never puts it in a URL or a log, and it doesn't appear on the Settings page.
- `application=yap`, and `referrer` set to your Yap install's base URL (for example `https://example.org/yap`). BMLT Geo requires both and uses them for its usage statistics.
- `search`: the location the caller gave.
- `region`: the country from `location_lookup_bias`, as described below.
- For time zones, `location`: the coordinates the location geocoded to.

### `location_lookup_bias` with BMLT Geo

With Google Maps, [`location_lookup_bias`](location-lookup-bias) is a Google *component filter*, such as `country:us` or `country:us|administrative_area:NY`, and Google only returns matches inside it.

BMLT Geo doesn't take component filters. It takes a `region`, a two-letter country code, that makes matches in that country *preferred*, not required. So with BMLT Geo:

- A `country:` component with a two-letter code (`country:us`, `country:CA`) is sent as the region. The default, `country:us`, becomes `region=us`. The United Kingdom is the one country whose codes differ: Google's `country:` filter takes its ISO code, `gb`, and a region takes its internet domain, `uk`. Yap sends `country:gb` as `region=uk`, so either code works.
- A country given by name (`country:France`) isn't sent. Use the two-letter code instead (`country:fr`).
- Every other component (`administrative_area:`, `locality:`, `postal_code:`, ...) is ignored.
- When no region is sent, BMLT Geo guesses one from your Yap install's domain (a `.ca` domain is biased to Canada, for example).

Because a region only biases results, a lookup for a place name that exists in several countries can, rarely, return a match outside your country. If that happens for a common search in your area, add it to [`custom_geocoding`](custom-geocoding).

### Caching

Yap caches every successful answer for an hour, as it does with Google. The cache key includes the provider and a hash of the key, so switching provider or key never serves an answer fetched with the other one. Failed lookups aren't cached, so a corrected key or a newly approved account works right away. BMLT Geo also keeps its own shared cache of Google answers.

## What still comes first

Whichever provider you choose:

- [`custom_geocoding`](custom-geocoding) entries are used before any lookup is made.
- `timezone_default` is used instead of a time zone lookup when it's set.

## Troubleshooting

Failed lookups are written to the Laravel log (`storage/logs`) with the provider's name, for example `BMLT Geo geocoding failed: REQUEST_DENIED: ...`. Those lines don't include the caller's location or the API key.

The caller's location can still reach the log in three cases, all older than BMLT Geo support:

- **Google Maps can't be reached at all** (DNS, TLS, a firewall, a timeout). The lookup fails with an exception, and the error Laravel logs includes the request URL. That URL contains the location and your Google key. BMLT Geo connection failures are caught and logged without either.
- **Web chat** logs the location a visitor typed when a lookup throws an error, which in practice also means Google Maps couldn't be reached.
- **A voice meeting search that finds no meetings, or fails,** logs the request URL at debug level, before sending the caller to the helpline fallback. That URL includes the latitude and longitude the caller's location geocoded to. Laravel's default `LOG_LEVEL` is `debug`, so this line is written unless you set `LOG_LEVEL=info` (or higher) in `src/.env`.

If the time zone lookup fails during a voice meeting search, Yap doesn't guess the time zone: the search fails and the caller is sent to the helpline fallback, as with any other failed search.

System Health shows these messages for BMLT Geo. Each one quotes the HTTP status and BMLT Geo's error code (such as `lookup_in_progress`), so you can tell the cases apart and quote them to the BMLT Geo admins. A BMLT Geo server that predates error codes, such as an older self-hosted one, gets the same advice by HTTP status alone.

| System Health says | What to do |
|---|---|
| No BMLT Geo API key is set | Set `$bmlt_geo_api_key` or `BMLT_GEO_API_KEY`. |
| BMLT Geo rejected the API key (HTTP 401 `api_key_invalid` or `api_key_missing`) | The key is wrong or was revoked. Create a new one in BMLT Geo. |
| BMLT Geo refused the API key (HTTP 403 `account_not_approved`) | The account isn't approved yet. A BMLT Geo admin approves new accounts by hand. |
| BMLT Geo refused the API key (HTTP 403 `email_not_verified`) | Verify the account's email address with the link BMLT Geo sent. |
| BMLT Geo could not answer the request (HTTP 422 `validation_failed`) | Usually an unsupported two-letter code in `location_lookup_bias`. The message gives BMLT Geo's reason. |
| BMLT Geo rate limit reached (HTTP 429 `key_rate_limited` or `account_rate_limited`) | A warning, not a failure: lookups work again after the time shown. `key_rate_limited` is this key's limit; `account_rate_limited` is the limit for all of your account's keys together. If it happens often, ask the BMLT Geo admins about your limits. |
| BMLT Geo's Google quota is used up (HTTP 503 `upstream_quota_exceeded`) | A warning. It affects every BMLT Geo user, not just you, and clears on its own (usually within a minute). Nothing to change on your side. |
| BMLT Geo was already looking up the same location (HTTP 503 `lookup_in_progress`) | A warning. Another request for the same place was in flight; the next try is answered from BMLT Geo's cache. Nothing to change. |
| BMLT Geo found no match for the test address | A warning. Check that `location_lookup_bias` names your country. |
| BMLT Geo got an error, an unreadable answer or no answer in time from Google (HTTP 502 `upstream_error` or `upstream_invalid_response`, HTTP 504 `upstream_timeout`) | Usually temporary: check System Health again in a few minutes. If it persists, tell the BMLT Geo admins, quoting the message. |
| Could not reach BMLT Geo | The server can't connect to `https://geo.aws.bmlt.app`. Check its outbound network access or firewall. |
| Unknown geocoding_provider | `$geocoding_provider` must be `google` or `bmlt_geo`. |

`$bmlt_geo_url` (default `https://geo.aws.bmlt.app`) points Yap at a different BMLT Geo server, for example one you run yourself. Most installs never set it.

## Why Yap calls BMLT Geo directly

A BMLT server configured for BMLT Geo also offers geocoding and time zone endpoints (`/api/v1/geo/geocode` and `/api/v1/geo/timezone`). Yap doesn't use those. They need the BMLT server's admin credentials, they only work when that server is itself set up for BMLT Geo, and their answers aren't in Google's format. Calling BMLT Geo directly works with any BMLT server and needs only a BMLT Geo key.
