---
title: Release Rehearsal (real Twilio)
sidebar_position: 11
---

# Release rehearsal on real Twilio

The [simulator](simulator.md) plays Twilio's side against a fake transport. The rehearsal does the opposite: it installs a **release zip** the way shared hosting runs it, points real Twilio numbers at it, and places real calls and texts with robot phones. It replaces the hand-run call script in a beta's rehearsal checklist (section 2 of [#1685](https://github.com/bmlt-enabled/yap/issues/1685)) with one command, locally or from a manual GitHub workflow.

It is opt-in, and a development tool. Nothing about it ships enabled on a live helpline: `php artisan yap:rehearse` refuses to run until every number it may touch is configured, and it adds no routes to yap.

## How it works

`docker/rehearsal/rehearse.sh` does everything in one go:

1. **Fetches the release zip.** Pass a tag (`5.0.0-beta7`, downloaded from the GitHub release), a URL, or a local zip.
2. **Starts staging** (`docker/rehearsal/docker-compose.yml`):
   - yap unpacked from the zip on PHP 8.3 + Apache with yap's `.htaccess` (`TRUSTED_PROXIES=*`, because it sits behind ngrok)
   - `E2E_TESTING=1`, as in yap's own e2e suite, which raises the login and API rate limits: the harness and the Playwright spec sign in and call the admin API more often than the production limits of 5 logins and 60 API calls a minute allow
   - MariaDB 10.6
   - [Mailpit](https://mailpit.axllent.org/), to catch the voicemail email
   - ngrok, for the public https URL Twilio calls
3. **Runs `php artisan yap:rehearse` from the checkout.** It:
   - seeds the helpline through the admin API, the way an admin would
   - records the four numbers' Twilio configuration, then points them at staging
   - places calls and sends texts
   - checks what each party heard and received
   - runs the Playwright admin spec (`src/e2e/rehearsal/`) against staging, as the `admin-ui` row
   - restores the numbers
4. **Writes the report**, then tears everything down.

### Robot phones

The caller and both volunteers are real Twilio numbers answered by a small robot (`docker/rehearsal/robot/`), served by the staging container at `/__rehearsal/`. It is part of the harness image, not yap:

- **Every leg is transcribed.** The robot answers each leg with [Real-Time Transcription](https://www.twilio.com/docs/voice/twiml/transcription) on the audio it hears, and logs the transcript, along with every call and text, to a file the harness reads.
- **The harness reacts to cues.** It waits for a prompt such as "press 1 to accept", then updates the live call with TwiML that presses digits or speaks.
- **No-answer and ringing are simulated.** A volunteer that should not answer rejects with `<Reject reason="busy"/>`. "Rings, then answers" waits before replying.
- **Every request needs a token.** It is a random token generated each run. Without it the robot answers 403.

Checks compare transcripts with fuzzy keywords, so speech recognition noise doesn't fail a row. That includes compound words heard joined or split ("dialback" or "dial back", "helpline" or "help line"), for the checks that something was heard and the checks that it wasn't. Every check also has hard evidence where one exists: Twilio's call and message logs, yap's call records and voicemail list, the email in Mailpit, and System Health.

## What each row checks

The report has one row per checklist line, numbered as in the ticket. Row 0 is the install, and the last row, the admin UI in a browser, comes after the ticket's.

| Row | Scenario(s) | Passes when |
|---|---|---|
| 0 install | `install` | The zip boots and builds (or upgrades) its schema on the first request it serves, with no help from the harness. An error on that first request fails the row, even if a later request succeeds. |
| meeting search | `meeting-search`, `voice-location-search` | Menu → search by zip; by city spoken aloud; by province. The caller hears results ("starts at"), at most 5, and gets the result texts. |
| SMS meeting search | `sms-meeting-search` | Texting a zip code, and a city name, gets meeting results (with start times) back. Texting `talk <zip>` gets "your request has been received", and the SMS volunteer, and only that one, is texted the texter's number. |
| language selector | `language-selector` | Picking the second language plays Spanish prompts end to end. |
| helpline answer | `helpline-volunteer` | Volunteer 1 is called from the helpline, hears "press 1", accepts, and caller and volunteer hear each other (two code words, each way). |
| rollover | `helpline-rollover`, `call-blasting` | Volunteer 1 rejects, then volunteer 2 is dialed: in linear order, in random order, and with call blasting (both ring at once). With call blasting volunteer 1 is on two overlapping shifts, and each volunteer must get exactly one call and one incoming-call text (#1331). Random order picks volunteer 2 first about half the time, so it calls up to three times. If volunteer 1 is never dialed first, the rollover in random order is not checked, and the row is incomplete. |
| concurrent callers | `concurrent-callers` | Two callers on the helpline at once, with linear order. The first presses 1 and volunteer 1 answers. While that call is live, a second caller rings and presses 1 (it can't wait at the menu, which hangs up after 10 seconds without a key): yap must see that volunteer 1 is already on a call and skip it (#1738). Volunteer 1 must not be dialed at all, and the second call must go straight to volunteer 2. Both volunteers still behave like one phone each, so if yap did dial volunteer 1 it would be busy and the call would roll over, but the row fails. Each caller and volunteer then says a word of its own: each pair hears each other and nothing of the other pair, Twilio shows two separate conferences, and hanging up one call leaves the other connected. Needs the fifth number, `REHEARSAL_SECOND_CALLER_NUMBER`; without it the row is skipped and the run is not a pass. |
| simultaneous callers | `simultaneous-callers` | Two callers press 1 at the same moment, with linear order (#540). Neither volunteer has answered yet, so volunteer 1's phone is only ringing when both calls reach the dialer. yap must dial each volunteer once: volunteer 1 for one call, volunteer 2 for the other. If it dials volunteer 1 for both, the one-line volunteer turns the second away as busy and that call rolls over, but the row fails: a real phone with call waiting gives no busy signal, so that caller would wait out the whole ring timeout. Then, as in concurrent callers, each pair hears only each other, in two conferences, and hanging up one call leaves the other connected. Needs `REHEARSAL_SECOND_CALLER_NUMBER`; without it the row is skipped. |
| refused volunteer | `refused-volunteer` | Volunteer 1 has a number the Twilio account may not call, with linear order (#1276). Twilio must place no call to it, volunteer 2 must be dialed, and caller and volunteer 2 must hear each other. System Health must show that Twilio refused volunteer 1's number; the system health row expects that one alert. Needs `REHEARSAL_BLOCKED_NUMBER`; without it the row is skipped. |
| gender routing | `gender-routing` | "Press 2 for a woman" rings only the female volunteer, and "press 1" only the male one. |
| voicemail | `voicemail-notifications` | Nobody answers. The caller leaves a message. An email arrives with a playable recording, and a text arrives whose link plays through `/media` (and a tampered link is refused). |
| caller hang-up | `caller-hangup-before-accept` | The caller hangs up while the volunteer is on "press 1", and the volunteer hears the hang-up message ([#1644](https://github.com/bmlt-enabled/yap/issues/1644)). |
| dialback | `dialback` | The volunteer is texted a dialback PIN when yap rings them. Dialing the helpline and entering 9 + PIN rings the original caller from the helpline. A wrong PIN is refused. |
| readings | `readings` | The Just for Today and the Spiritual Principle a Day play by phone. Getting a reading by SMS was retired in 4.5.0 ([#1369](https://github.com/bmlt-enabled/yap/pull/1369)), so the row is phone only. |
| custom extension | `custom-extensions` | The custom extension's greeting plays (Twilio fetches it from the robot), and the dialed extension is reached. |
| blocklist | `blocklist` | A blocklisted caller is rejected and never reaches the menu. |
| admin: voicemail, reports, health | `admin-voicemail`, `admin-reports`, `system-health` | The voicemail plays and deletes. Reports list every call above that yap records a call event for. The call detail records list a call only through its events, so two calls are not looked for: the blocklist's allowed call, which only reaches the menu, and the wrong-PIN dialback. System Health has no fail or warn checks, no pending schema changes, and no webhook 5xx since the run started. |
| admin logins | `admin-logins` | Local admin login; BMLT login (with `REHEARSAL_BMLT_USERNAME`/`PASSWORD`; without them the row is incomplete); a temporary service-body admin sees only their service body. |
| admin UI | `admin-ui` | The Playwright spec in `src/e2e/rehearsal/` passes in a browser: sign-in, reports (which need a call from the rows above) and System Health. It runs last. Without `REHEARSAL_BMLT_USERNAME`/`PASSWORD` its BMLT sign-in test is skipped, so the row is incomplete, as the admin logins row is. Without Playwright installed in `src/` the row is skipped, so the run is not a pass; `--no-admin-ui` leaves it out on purpose. |

Retries and failures:

- **One retry.** A row that fails once is retried. If it then passes, it reports **FLAKY**, not PASS.
- **Every row stands alone,** with one exception. A row leaves no call up for the next one, and you can re-run a single row, for example `-- dialback blocklist`. The exceptions are the admin rows that check what the call rows left behind, so run them with those: the voicemail, reports and health row, and the admin UI row. `admin-voicemail` needs a voicemail from `voicemail-notifications` (or an earlier run), and `admin-reports` is skipped when no call was made.
- **Only a full pass is a pass.** A row passes only when every one of its scenarios ran and passed. A row with a skipped scenario, a scenario that could not check part of what it covers (it says what, under "not checked"), or one only partly run (for example `-- meeting-search` without `voice-location-search`) is **incomplete**. The run exits non-zero unless every row that ran passed in full. The report's verdict line says the same as the exit code.
- **Nothing else on the account is touched.** Cleanup hangs up the calls the harness placed, and ends only conferences that one of the four numbers is in. A live helpline's calls and conferences on the same account are left alone.
- **A failing install still runs the rest.** If the fresh install fails (see [Known findings](#known-findings)), the harness gets the schema up the way `artisan` would, says so in the report, and runs the other rows. Row 0 still fails.

## One-time setup

### Twilio

The rehearsal needs four numbers on one account: a helpline, a caller, and two volunteers (one male, one female). Each needs voice and SMS, and each is its own setting (and GitHub secret). The concurrent-callers and simultaneous-callers rows need a fifth, a second caller (`REHEARSAL_SECOND_CALLER_NUMBER`). It only places calls, so it needs voice but no A2P campaign. Then:

- **Pick a number Twilio won't call (optional).** The refused-volunteer row needs `REHEARSAL_BLOCKED_NUMBER`, in a country switched off under **Voice → Settings → Geo permissions**. The rehearsal only lists it as a volunteer and never changes it. If the account may call it after all, it rings, so pick a number nobody answers.
- **Register the two numbers that send texts.** Only two numbers send SMS: the helpline (yap texts callers, volunteers and the primary contact from it) and the caller (it texts the helpline). US carriers block texts from a number that isn't on a verified A2P 10DLC campaign (error 30034), so put both in a Messaging Service with a verified campaign. The volunteers only receive texts, so they need no campaign. Before the first scenario, the harness reports each sender's messaging service and campaign status in the run's notes, with a warning if one isn't verified.
- **Accept the AI/ML addendum.** Real-time transcription needs it (Console → Voice → Settings → *Predictive and Generative AI/ML Features Addendum*).
- **Let the numbers handle their own texts.** If the numbers are in a Messaging Service, set its incoming messages to *Defer to sender's webhook*. Otherwise the service's webhook gets the texts sent to the helpline, and the SMS meeting search row can't run. The harness checks this and skips that row, saying why. Rows where yap only sends texts (dialback, voicemail) still run.
- **Protect every live number.** List any live helpline on the same account in `REHEARSAL_PROTECTED_NUMBERS`, in E.164 (`+15551234567`) and separated by commas. An entry in any other form would protect nothing, so the rehearsal refuses to start on one. The rehearsal refuses to run if one of its four numbers is protected, isn't on the account, or is a trunk number.

The harness only ever changes the four numbers it is given, and only these fields: voice and SMS URL and method, fallback, status callback, and the TwiML App SID. While a number is in the rehearsal its fallback URLs and TwiML App SID are cleared, so a staging error or timeout reaches nothing outside the rehearsal (a fallback may point at a live install). Each number Twilio finds must be exactly the one configured (Twilio's lookup also matches partial numbers) and not a protected number. The harness writes each number's current values to a snapshot file **before** changing anything, and restores them at the end, whether the run passes, fails or is interrupted:

- `yap:rehearse` restores them when the run ends, or fails.
- `rehearse.sh` restores them from the snapshot when it is interrupted (Ctrl-C, or a cancelled or timed-out CI job).
- In CI, a last `if: always()` step restores them if both were cut short.

The snapshot is deleted only once a restore has succeeded, including a restore by hand. While one is left over, the next run refuses to start. If a snapshot is lost anyway (a CI runner that died, or a local run overlapping a CI run), the numbers are still recognizable. The harness points the robot numbers at `/__rehearsal/` before it changes the helpline, and restores them after it. So while any number is changed, at least one still points at the robot. The next run refuses to take a URL with `/__rehearsal/` in it as a number's original. Set the numbers back by hand in the Twilio console, and it runs again. To restore by hand:

```bash
docker/rehearsal/rehearse.sh --restore
```

It reads the Twilio credentials from the same env file as a run, and restores from `REHEARSAL_SNAPSHOT` (or the default path). `php artisan yap:rehearse --restore-numbers=<snapshot>` from `src/` does the same, but only with `REHEARSAL_TWILIO_ACCOUNT_SID` and `REHEARSAL_TWILIO_AUTH_TOKEN` set in that shell.

Locally the snapshot is `docker/rehearsal/.work/number-snapshot.json` (set `REHEARSAL_SNAPSHOT` to move it). In CI it is in the runner's temp folder, and it is never uploaded. When a restore fails, `rehearse.sh` prints the path.

### ngrok

You need an [ngrok](https://ngrok.com) account (`NGROK_AUTHTOKEN`). A static domain (`NGROK_DOMAIN`) is optional, and keeps the URL the same between runs.

### Geocoding

Staging geocodes and looks up time zones with Google Maps by default, using `REHEARSAL_GOOGLE_MAPS_API_KEY`. System Health needs the key to be green.

To use [BMLT Geo](../general/geocoding-providers.md) instead, set `REHEARSAL_GEOCODING_PROVIDER=bmlt_geo` and `REHEARSAL_BMLT_GEO_API_KEY`. The Google key isn't needed then. See [Rehearsing BMLT Geo](#rehearsing-bmlt-geo).

## Running it in Docker

This is the easiest way to run it locally: you need Docker and nothing else. `docker/rehearsal/rehearse-in-docker.sh` takes the same options as `rehearse.sh` and runs that script in a container that has PHP 8.3, Composer, Node, Playwright's Chromium and the Docker CLI (`docker/rehearsal/runner/Dockerfile`).

1. Copy `docker/rehearsal/rehearsal.env.example` to `~/.yap-rehearsal.env`, **outside the repository**, and fill it in. Another path works too, through `REHEARSAL_ENV_FILE`.
2. Run:

   ```bash
   docker/rehearsal/rehearse-in-docker.sh --release 5.0.0-beta7
   ```

**It is the same rehearsal.** Everything under test already runs in containers: yap from the release zip, MariaDB, Mailpit and ngrok, from the same `docker-compose.yml` either way. Twilio reaches staging through ngrok, and staging itself serves the robot phones. Only the driver moves into a container. It talks to the Twilio API, staging's admin API, Mailpit and ngrok's local API, and runs the same rows with the same checks. The `admin-ui` row's browser opens staging at `http://127.0.0.1`, as it does without Docker.

What to know:

- **The first run takes a few minutes.** It builds the image (about 3 GB) and installs yap's packages. Later runs reuse both. The image is rebuilt when its Dockerfile or the Playwright version in `src/package-lock.json` changes, and packages are reinstalled when a lock file changes. Old images stay until you remove them (`docker image ls yap-rehearsal-runner`).
- **`src/vendor` is installed by the container, in your checkout.** It is plain PHP, so it works on the host too. `src/node_modules` is not portable, so the container keeps its own in a Docker volume and leaves yours alone.
- **Docker must share the folders it uses**: the checkout, and any `--release` zip, `--upgrade` file, `--report-dir` or `REHEARSAL_SNAPSHOT` outside it. The script checks before it starts. It uses the current Docker context. To use another, set `DOCKER_CONTEXT` (`docker context ls` lists them). Rootless Docker is not supported: the script says so and stops.
- **Ctrl-C works as usual**: the numbers are restored and staging is torn down. `docker stop yap-rehearsal-runner` does the same. Let it finish.
- **The container can control Docker on your machine**, because it starts staging through the mounted Docker socket. That is as much access as `rehearse.sh` has when you run it yourself. The env file is mounted read-only.
- **To run something else in the container**, use `--exec`. It starts in `src/`:

  ```bash
  docker/rehearsal/rehearse-in-docker.sh --exec php artisan yap:rehearse --list
  ```

Wherever this page says `docker/rehearsal/rehearse.sh`, such as for `--restore` and `--down`, `rehearse-in-docker.sh` works too.

## Running it without the runner

You need Docker, PHP 8.3+ with Composer dependencies installed in `src/`, and (for the `admin-ui` row) `npm ci` and `npx playwright install chromium` in `src/`. Without them that row is skipped and the run is not a pass, unless you pass `--no-admin-ui`.

1. Create the env file, as above.
2. Run:

   ```bash
   docker/rehearsal/rehearse.sh --release 5.0.0-beta7
   ```

## Options

They are the same with and without the runner:

| Option | Effect |
|---|---|
| `--release <tag\|url\|zip>` | The build to rehearse. |
| `--report-dir <dir>` | Where results go (default `./rehearsal-<timestamp>`). |
| `--no-admin-ui` | Leave out the `admin-ui` row (the Playwright spec). A single row re-run, such as `-- install`, leaves it out anyway. |
| `--subfolder <path>` | Install yap under `/<path>/` of the web root (e.g. `--subfolder yap` for `https://…/yap/`) instead of the root itself, the way many shared hosts run it next to an existing site. Twilio's webhooks, the admin API, the browser and every link yap texts or mails then go through the subfolder, so a URL that loses it fails its row. The robot stays at `/__rehearsal/`. Also `REHEARSAL_SUBFOLDER`. The report's header names the subfolder. |
| `--keep` | Leave staging up afterwards. yap stays at `http://127.0.0.1:8080`, Mailpit at `:8025` and ngrok's inspector at `:4040`, and it stays public through ngrok. Its work folder under `docker/rehearsal/.work/` keeps the release zip and, with `--upgrade`, the copy's database dump and code. Remove all of it with `docker/rehearsal/rehearse.sh --down` (the next run also does). |
| `-- <scenario> …` | Run only these scenarios. `--no-retry` turns off the retry. |
| `-- --geocoding-rows` | Run only the rows that geocode. See [Rehearsing BMLT Geo](#rehearsing-bmlt-geo). |

`php artisan yap:rehearse --list` lists the scenarios and the row each belongs to.

Staging is published on this machine's ports 8080 (yap), 8025 (Mailpit) and 4040 (ngrok). If another program already answers on one, the rehearsal says so and stops. Set `REHEARSAL_YAP_PORT`, `REHEARSAL_MAILPIT_PORT` or `REHEARSAL_NGROK_API_PORT` to a free port. `REHEARSAL_HOST` is the name the driver reaches those ports by: `127.0.0.1`, or `host.docker.internal` when `rehearse-in-docker.sh` sets it.

`REHEARSAL_STARTUP_TIMEOUT` sets how many seconds staging gets to come up: 240 by default, 1200 with `--upgrade`, which restores and migrates the copy's database first. A path given in `REHEARSAL_SNAPSHOT` may be relative; it is taken from the folder you run the script in.

## Rehearsing BMLT Geo

A release supports two [geocoding providers](../general/geocoding-providers.md), and one rehearsal covers one of them. To cover both, do a full run on Google Maps, then repeat only the rows that geocode on BMLT Geo:

```bash
docker/rehearsal/rehearse-in-docker.sh --release 5.0.0-beta8
REHEARSAL_GEOCODING_PROVIDER=bmlt_geo docker/rehearsal/rehearse-in-docker.sh --release 5.0.0-beta8 -- --geocoding-rows
```

For the second command to work, leave `REHEARSAL_GEOCODING_PROVIDER` out of the env file (the file wins over the shell) or change it there between the runs. Both keys can stay in the file. The BMLT Geo account must be approved and its email address verified. BMLT Geo is in yap from 5.0.0-beta8.

`--geocoding-rows` runs these rows, about 5 calls:

| Row | What it geocodes |
|---|---|
| meeting search | A zip code, a spoken city, and a spoken city in a spoken or chosen province. |
| SMS meeting search | A zip code and a place name. `talk <zip>` also covers helpline routing by location: yap geocodes the zip to find the service body that covers it. |
| admin: voicemail, reports, health | System Health tests the provider and its key with a geocode and a time zone lookup. |
| voicemail | Nothing. It leaves the voicemail that the admin row plays, because a row passes only when all of it ran. |

The voice helpline rows don't geocode in any rehearsal: each call is sent to a fixed service body. The language selector row searches by zip code in Spanish, which uses the same lookup as meeting search, so it isn't repeated.

How the two runs are kept apart:

- **Staging gets only the selected provider's key.** A BMLT Geo run has no Google key to fall back on, so it also proves that yap doesn't need one.
- **The harness asks staging which provider it uses** before it changes any number, and stops if it isn't the one you chose. A release that doesn't know the setting would otherwise use Google and pass as a BMLT Geo run.
- **The report names the provider** in its title, on its "Geocoding" line and in the JUnit suite name.

`REHEARSAL_PIN_LATITUDE` and `REHEARSAL_PIN_LONGITUDE` pin the zip code and the time zone, so those lookups never reach the provider. Leave them unset here. If they are set, the report's "Geocoding" line says so.

## Running it in GitHub Actions

`.github/workflows/rehearsal.yml` is **manual only** (`workflow_dispatch`), never on pull requests, and runs one rehearsal at a time. Its inputs:

- `release`: a tag or URL
- `scenarios`: optional, space-separated, or `--geocoding-rows`
- `geocoding_provider`: `google` (the default) or `bmlt_geo`
- `admin_ui`: whether to run the Playwright spec

It runs in the `rehearsal` environment. Give that environment these secrets (the same names as the env file):

`REHEARSAL_TWILIO_ACCOUNT_SID`, `REHEARSAL_TWILIO_AUTH_TOKEN`, `REHEARSAL_HELPLINE_NUMBER`, `REHEARSAL_CALLER_NUMBER`, `REHEARSAL_VOLUNTEER_MALE_NUMBER`, `REHEARSAL_VOLUNTEER_FEMALE_NUMBER`, `REHEARSAL_SECOND_CALLER_NUMBER` (optional), `REHEARSAL_BLOCKED_NUMBER` (optional), `REHEARSAL_PROTECTED_NUMBERS`, `REHEARSAL_GOOGLE_MAPS_API_KEY`, `REHEARSAL_BMLT_GEO_API_KEY`, `REHEARSAL_BMLT_USERNAME`, `REHEARSAL_BMLT_PASSWORD`, `NGROK_AUTHTOKEN`, `NGROK_DOMAIN`.

Restrict the environment to protected branches or to required reviewers. The workflow can place calls on the account. The secrets are set only on the steps that run the rehearsal and restore the numbers, so installing dependencies (`npm ci` and its install scripts) never sees them.

## The report

Each run writes:

- `rehearsal-report.md`: the verdict, the table of rows (pass / fail / flaky / skipped / incomplete) with each row's checks, and the evidence folded under it. It is also added to the job summary.
- `rehearsal-junit.xml`, and `admin-ui-junit.xml` with the admin spec's own test cases (redacted) when the `admin-ui` row ran.
- `staging-apache.log` and `staging-laravel.log`, from the staging container.
- `database-upgrade.json`, in upgrade mode only.

The report and the JUnit file are rewritten after setup and after each scenario, then replaced by the final ones. A run stopped partway (Ctrl-C, a cancelled job, the step timeout) leaves the last of these. It shows the rows that ran, says the run did not finish, and is not a pass.

Everything is redacted before it is written:

- The rehearsal's numbers become their role (`[helpline]`, `[volunteerFemale]` …), and any other phone number becomes `[other number]`. System Health's Twilio checks can name another number on the account, such as a live helpline's.
- The account SID becomes `AC[account]`.
- Every secret the staging install is given becomes `[secret]`: the auth token, robot token and passwords, the BMLT login, the Google Maps key (yap puts it in request URLs, which end up in error messages; in upgrade mode, the key the install actually uses), the BMLT Geo key and the ngrok token.
- The reserved ngrok host (`NGROK_DOMAIN`) becomes `[staging host]`, the report's "Staging" line included.

A secret shorter than 6 characters is not masked, because masking it would also mask ordinary words and numbers. yap:rehearse says which ones are that short, on the console and in the report's notes. A short BMLT password is the likely one: use a longer one for the rehearsal's BMLT account.

Playwright's own output never reaches the report. For every failed test it writes `error-context.md`, a snapshot of the page, which can hold what was typed into the sign-in form (passwords included) and the call records' phone numbers. The `admin-ui` row keeps that output in a temporary folder that it deletes when the row ends, and puts only the redacted JUnit file in the report. Under `rehearse.sh` that folder is inside the run's work folder, and the script's teardown deletes it too, so a run stopped during the row (Ctrl-C, a cancelled job) doesn't leave it behind, even with `--keep`. Run `yap:rehearse` on its own and stop it during the row, and the folder may stay in the system temp folder. Screenshots and traces are off unless `REHEARSAL_SCREENSHOTS` is set. The admin spec also empties the password field when a sign-in fails.

## Cost

A full run places roughly 25–30 calls. Most legs last under two minutes. Each call is billed:

- on both its legs (an outbound call to a Twilio number is also an inbound call on that number)
- with transcription minutes on the robot legs
- with about a dozen texts

At US rates, expect a full run to cost a few dollars, on top of the monthly rent of the four numbers. Every leg has a time limit (`REHEARSAL_CALL_TIME_LIMIT`, 240 s by default; the two readings calls get at least 420 s, and hold the line that long, so a long reading reaches its copyright line), and the harness hangs up anything still up when a row ends. A stuck run can't run up a bill.

After each change to the helpline's webhooks, the harness waits `REHEARSAL_NUMBER_SETTLE_SECONDS` (10 s by default; 0 turns it off) before it calls. For a few seconds after an update, Twilio can still route a call with the number's old settings, so without the wait a row's first call can get the previous row's menu, language selector or blocklist.

## Upgrade mode (section 3), local only

Section 3 of the checklist upgrades a copy of a real 4.5.3 install. The rehearsal can start staging from that copy instead of a fresh install:

```bash
docker/rehearsal/rehearse.sh --release 5.0.0-beta7 \
  --upgrade /secure/path/yap-4.5.3-code.tar.gz /secure/path/yap-4.5.3.sql.gz
```

The staging container:

1. unpacks the old code
2. restores the dump into its own MariaDB 10.6. MySQL 8's `utf8mb4_0900_ai_ci` collation, which MariaDB before 11.4 doesn't know, is rewritten to `utf8mb4_unicode_ci`, as the repository's own upgrade test does.
3. locks every real account out before anything is served (ngrok makes staging public from its first request): each user keeps its row, so the upgrade migrates real rows, but its password becomes the hash of a random value nobody knows. Dialback PINs (yap's `sessions` table) and signed-in web sessions are cleared too. Only the rehearsal admin, added afterwards, can sign in: BMLT sign-in is off until step 8 has cleared the copy (see step 5).
4. replaces the code with the release
5. writes `config.php` from the old one, minus anything that reaches a real person or account, and with the call and SMS flow settings reset (see below):
   - the database, email (Mailpit), Twilio account and BMLT root server are the rehearsal's, and so are the geocoding provider and its key. With Google Maps and no `REHEARSAL_GOOGLE_MAPS_API_KEY`, the old install's Google key is kept, and redacted like the rehearsal's. Its BMLT Geo key is never kept
   - settings that dial or text numbers of their own are dropped: fallbacks, custom extensions, the Twilio API key and TwiML app, and any other setting whose value holds a phone number
   - BMLT sign-in is turned off (`bmlt_auth = false`). Any account on the rehearsal's root server could otherwise sign in, and its service body IDs can match the copy's real ones, which would show it their real volunteers. Step 8 turns it back on once nothing real is left
6. starts the release, whose first request upgrades the copied database
7. runs System Health's one-time database upgrade
8. clears what in the upgraded database could reach someone real (`docker/rehearsal/sanitize.php`, which a test runs against yap's current schema):
   - every service body's call handling, volunteers, groups and setting overrides (including per-service-body Twilio credentials)
   - call records (dialback rings a caller found by PIN there)
   - conference participants, chat sessions, alerts and recorded webhook failures
   - again, every real account's password, its API tokens, and the dialback PINs

   Then it turns BMLT sign-in back on, for the `admin-logins` row.

   The tables stay, upgraded. Only their rows go. The test fails on any table in yap's schema that the script doesn't list as cleared, locked or kept, so a new table has to be classified.

The old `config.php`'s settings that change the call or SMS flow are reset to yap's defaults in step 5: the language and language menu, greetings and other language-prefixed prompts, the digit maps, speech input, province lookup, readings, search and result settings, SMS options, the time format and other result text settings, the blocklist, phone number validation, BMLT sign-in (`bmlt_auth`) and a fixed service body. The rows follow yap's default menu, and a copy's own menu would make them wait for prompts that never come. The install row and the report's notes list what was reset, so the rows don't cover the copy's own menu. Every yap setting is in one of `write-config.php`'s lists (rehearsal's own, dropped, reset, or kept, such as the title and the web widgets' settings), and a test fails when a new setting is in none of them.

Then the rows run as usual, against the rehearsal's own service body. `yap:rehearse` refuses to point any number at an upgraded copy that step 8 hasn't cleared.

**Real production data never goes into CI, artifacts or the repository.** `rehearse.sh` refuses `--upgrade` when it runs in GitHub Actions. Keep the report directory local, and delete the containers (the default, without `--keep`) when you are done.

## Known findings

- **Up to 5.0.0-beta8: a fresh zip install answers HTTP 500 on every request.** Fixed in the next beta ([#1724](https://github.com/bmlt-enabled/yap/issues/1724)). The error is `Table 'yap.migrations_v2' doesn't exist`. Before running any migration, the `DatabaseMigrations` middleware checked for pending destructive migrations, and that check read the migrations table before anything had created it. Without `artisan` (which a zip install doesn't have), nothing created it.

  On those betas the rehearsal fails row 0 with the error from the log. It then creates the empty table, as `artisan migrate:install` would, and the other rows run against a schema that yap migrated itself.

## Assumptions to verify on the first live run

- **Transcription keeps running after a call update.** The harness assumes a robot leg's transcription continues after `calls.update` swaps its TwiML to press digits or speak. If the transcripts stop at the first action, the robot must restart transcription in each update.
- **Real-time transcription is available on the account.** It needs the addendum above, and the language codes `en-US` and `es-US`.
- **A text between two of the account's numbers is logged twice.** The harness expects one record as sent and one as received by the other number. It counts a text as arrived when either record says it got there, and fails a row at once, with Twilio's error code, when a text was undelivered. If the received records never appear and delivery receipts don't come back, the SMS rows time out with "sent but never confirmed as arrived".

## Pilot (section 4)

The pilot (one real helpline on the beta for a while, with its volunteers) is not automated. It is proposed as a follow-up.
