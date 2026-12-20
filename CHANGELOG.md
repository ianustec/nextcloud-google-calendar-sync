# Changelog

All notable changes to this project will be documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [Unreleased]

## 1.0.21 – 2026-12-20

### Fixed
- The sync interval set in the admin page is applied again. The background job always ran every 15 minutes, because the configured interval was set only inside the run, after the scheduler had already decided when to run it.

### Changed
- Release archives carry a code signature (`appinfo/signature.json`) generated from the shipped files, checked with `occ integrity:check-app` before the release is published. The committed signature, out of date, is removed.
- GitHub releases list the changes from this changelog and the archive signature needed for the App Store upload.

## 1.0.20 – 2026-12-20

### Added
- Per-user sync directions: for each Nextcloud account, Nextcloud → Google and Google → Nextcloud can be set to Default (follow the global setting), On or Off from the new "Per-user settings" table in the admin page (filterable, saved immediately). The global checkboxes become the default for accounts without their own setting. Settings are stored as Nextcloud user preferences, so they are removed with the user.
- An account with both directions off is skipped before any Google API call.

## 1.0.19 – 2026-12-20

### Fixed
- NC→Google no longer creates duplicates in Google. The pre-insert deduplication only looked at the incremental Google result (events changed since the last run), so almost every unmapped NC event was inserted again. It now searches Google by iCalUID and by summary + start in a window around the event, and inserted events carry the NC UID as their iCalUID.
- Concurrent runs (cron, "Sync now", single-user sync) can no longer sync the same Google account at once: an exclusive lock is taken per Google account. Concurrent runs each inserted their own copy of the same event.
- Objects created by the app from Google (`neura-gcal-*` UIDs) are never inserted into Google again. Invitations organised by someone else, cancelled events, override-only objects and events before the sync-from date are not pushed either.
- NC→Google modifications use PATCH instead of a full update, so attendees, Meet links and reminders on the Google side are no longer wiped. The "Join: …" line added on import is no longer pushed back into the Google description.
- Recurring NC events: recurrence is sent as `RRULE:`/`EXDATE` lines (Google rejected the bare rule), the master VEVENT is used instead of whichever VEVENT came first, and the expanded Google instances of an NC-born series are no longer imported back into NC as separate events.
- Time zones Google does not accept (offset-only zones) are normalised to UTC.
- Deletions in NC are propagated to Google even when the Google side did not change. A safety check refuses mass deletions (more than 25 and more than 20% of the mapped events), which would point to a failure rather than user deletions.
- A permanent Google refusal of an NC modification (4xx) is no longer retried every run.

### Changed
- Compatible with Nextcloud 35 (`max-version` 35); 1.0.18 already ran on 35.0.4 in production.

### Added
- `scripts/cleanup-duplicates.php` (not shipped in the release archive): finds the Google copies created by earlier versions, dry run by default.

## 1.0.18 – 2026-10-31

### Changed
- Compatible with Nextcloud 33 (`max-version` 33). Verified on Nextcloud 33.0.10: app enables, every class loads, all imported Nextcloud APIs exist, the sync background job runs without errors. No code changes.

## 1.0.17 – 2026-07-01

### Fixed
- Critical: `googleEventToIcal` wrote the last-modified timestamp as `LASTMODIFIED` (no hyphen), which sabre/vobject re-reads as a plain-text `Unknown` property. `extractLastModified` then called `->getDateTime()` on it, throwing `Call to undefined method Sabre\VObject\Property\Unknown::getDateTime()`. This aborted the whole calendar sync for affected users on every run (18k+ events affected), so the Google sync token never advanced and Google→NC changes were never applied. Now writes the correct `LAST-MODIFIED` property and reads last-modified defensively (tolerating malformed stored data).
- Resilience: per-event failures in both sync passes are now caught and logged instead of aborting the entire calendar sync, preventing a single malformed event from stalling the sync token and blocking all future syncs.

## 1.0.16 – 2026-06-13

### Fixed
- `updateEvent`/`getEvent`: resolve the actual stored CalDAV URI instead of assuming `rawurlencode(uid).ics`. Cal.com (and other clients) store objects under a filename that drops the `@domain` part of the UID, causing "Calendarobject does not exist" on Google→NC updates and aborting the whole calendar sync.
- NC→Google: push modifications of already-mapped NC events to Google. Pass 1 only reconciles events present in the incremental Google result, so NC-only edits (Google side unchanged) were never propagated.

## 1.0.15 – 2026-05-30

### Fixed
- `icalToGoogleEvent`: handle events with `DURATION` instead of `DTEND` (Google API returned 400 "Missing end time")
- `icalToGoogleEvent`: fallback to zero-duration end when no end time is present at all
- NC CalDAV scheduling delivery now works correctly for users with `shareapi_only_share_with_group_members` disabled
- Removed ghost user account that prevented `findByUri` from resolving a user's email to a principal, blocking all calendar invitation delivery

## 1.0.5 – 2026-05-23

### Changed
- Added inline comments explaining non-obvious decisions in SyncEngine, GoogleCalendarService, NextcloudCalendarService, IcalConverter and ConfigService

## 1.0.4 – 2026-05-23

### Changed
- Added PHPDoc to all lib/ classes and methods (ConfigService, SyncEngine, GoogleCalendarService, NextcloudCalendarService, IcalConverter, GoogleSyncSkipException, CalendarSyncJob, AdminSettingsController, Application)

## 1.0.3 – 2026-05-23

### Fixed
- Apache Timeout raised to 3600s during deploy to prevent truncated JSON responses on large mailboxes
- deploy.sh (k8s/docker): fixed call from NEURA-Services to pass `k8s` mode argument

## 1.0.2 – 2026-05-23

### Changed
- `deploy.sh` rewritten to support three modes: `k8s`, `docker`, `local`
- Docker mode auto-detects Nextcloud root and web server user inside the container
- Local mode uses `rsync` for fast incremental copy
- README updated with deploy examples for all three modes

## 1.0.1 – 2026-05-23

### Fixed
- Sync spinner color changed from white (invisible) to Nextcloud blue
- Upsert logic for NC calendar objects: update instead of create when UID already exists (avoids "uid already exists" error on re-sync)
- Upsert logic for event mappings: update instead of insert when mapping already exists (avoids unique constraint violation on re-sync)
- `occ upgrade` now runs automatically in `deploy.sh` so migrations execute on fresh install without manual SQL

### Changed
- `deploy.sh` now requires namespace and deployment as mandatory arguments (no hardcoded defaults)
- `info.xml`: licence updated to SPDX `AGPL-3.0-or-later`, added `repository`, `documentation`, `php` and `lib` dependencies

## 1.0.0 – 2026-05-23

### Added
- Bidirectional sync between Nextcloud and Google Workspace calendars
- Google Service Account with Domain-Wide Delegation for zero per-user configuration
- All calendars per user synced, matched by display name
- Primary calendar fallback: if no name match, primary Google calendar pairs with first NC calendar
- Incremental sync via Google sync tokens and Nextcloud CTags
- Configurable sync direction (Google→NC, NC→Google, or both) from admin UI
- Sync-from-date field to limit historical event import
- Google Meet conference links and event locations preserved in iCal
- Live per-user sync progress table in admin panel
- Cron background job for automatic sync at configurable interval
- Manual "Sync Now" button with real-time status updates
- Smart skip: users outside domain, without Google Calendar license, or without NC calendars are silently skipped
- Database migrations auto-run on `occ upgrade`
- Kubernetes deploy script with composer, migrations, and OPcache reload
- Admin settings: SA JSON file upload (encrypted storage), domain, interval, email suffix, sync direction, sync-from-date
- "Test connection" button to validate SA authorization before enabling sync
