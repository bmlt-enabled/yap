---
sidebar_position: 4
---

# Reports

The admin **Reports** page shows call detail records (CDRs) collected from Twilio status callbacks. Accurate reporting requires each Twilio phone number to post status changes to your Yap `status.php` webhook.

## Call detail records

When a call completes, Twilio sends status events to `/status.php`. Yap stores these as CDR rows you can filter and export from the Reports page. If status callbacks are missing for a number, calls may complete normally but will not appear in reports — the upgrade advisor warns about misconfigured numbers.

The date range, the times in the table and the days on the usage chart use your browser's timezone. A range of one day covers that day from midnight to midnight where you are.

Configure the **Status Callback URL** on each Twilio phone number to point at `https://your-yap-host/status.php` (or the equivalent path if Yap lives in a subdirectory).

## Missed calls

An **answered** call is when a volunteer accepts a call and successfully connects to the caller.

A **missed** call occurs when a volunteer did not successfully answer. There is a record of the call being rejected or going unanswered.

## Map metrics

The map view plots call volume by area code or region, useful for spotting coverage gaps or misrouted traffic.

## API access

Authenticated admins can query CDR data via `GET /api/v1/reports/cdr` (see API documentation at `/api/v1/documentation`). `date_range_start` and `date_range_end` are compared against call times stored in UTC, so send them in UTC, for example `2026-12-19 05:00:00`. `GET /api/v1/reports/metrics` counts events per UTC day unless you pass a `timezone`, for example `America/New_York`. If the server doesn't know that name it uses `utc_offset`, for example `-05:00`, or returns HTTP 422 when there is none.
