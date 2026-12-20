<?php

declare(strict_types=1);

namespace OCA\NeuraGoogleCalendarSync\Service;

use Google\Service\Calendar\Event;
use Google\Service\Exception as GoogleServiceException;
use OCA\NeuraGoogleCalendarSync\Db\CalendarMapping;
use OCA\NeuraGoogleCalendarSync\Db\CalendarMappingMapper;
use OCA\NeuraGoogleCalendarSync\Db\EventMapping;
use OCA\NeuraGoogleCalendarSync\Db\EventMappingMapper;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/**
 * Core synchronisation engine: orchestrates bidirectional calendar sync for a single user.
 *
 * Entry point is syncUser(), which:
 *   1. Takes an exclusive lock on the user's Google account, so the cron job, "Sync now" and the
 *      single-user sync can never run the same user twice at once (concurrent
 *      runs each inserted their own copy of an event into Google).
 *   2. Resolves the user's email address and validates domain membership, then the
 *      sync directions for this NC account (per-user override, else the global
 *      default); a user with both directions off is skipped before any API call.
 *   3. Lists Nextcloud calendars (cheap, no external call) and bails early if empty.
 *   4. Lists Google calendars via the Service Account and matches them to NC calendars by name.
 *   5. Delegates each matched pair to syncCalendarPair().
 *
 * Calendar matching strategy:
 *   Calendars are paired by display name (case-insensitive). If the first NC calendar
 *   has no name match in Google, it is paired with the user's primary Google calendar
 *   as a fallback.
 *
 * Event-level sync (syncCalendarPair) runs three passes:
 *   Pass 1 (Google → NC): iterate the incremental Google result. Cancelled events delete
 *     the NC counterpart, new events are created in NC, changed events are reconciled
 *     with last-write-wins when both sides changed.
 *   Pass 2 (NC → Google): push modified mapped NC events (PATCH, never a full PUT) and
 *     insert NC-born events that are not in Google yet. Before inserting, Google is
 *     searched by iCalUID and by (summary, start): the incremental result alone is no
 *     deduplication source, since it only holds what changed since the last run.
 *   Pass 3 (NC → Google deletions): mapped events whose NC object is gone are deleted
 *     from Google, behind a safety threshold against mass deletions.
 *
 * Ownership rules for NC → Google:
 *   Objects whose UID starts with "neura-gcal-" were created by this app from Google:
 *     they are never inserted into Google again, only modified (PATCH) or deleted.
 *   NC-born recurring series are inserted as a Google series; the expanded Google
 *     instances of such a series are ignored by pass 1 (Nextcloud owns the series).
 *   Invitations organised by someone else are not pushed: Google receives its own copy.
 */
class SyncEngine {

    /** UID prefix of NC objects created by this app from Google events. */
    public const GOOGLE_UID_PREFIX = 'neura-gcal-';

    /** Max NC→Google inserts per calendar pair and run; the rest waits for the next run. */
    private const MAX_INSERTS_PER_RUN = 100;

    /** Deletions above this count AND above DELETE_RATIO of the mappings are refused. */
    private const DELETE_SAFETY_COUNT = 25;
    private const DELETE_SAFETY_RATIO = 0.2;

    public function __construct(
        private ConfigService $configService,
        private GoogleCalendarService $googleService,
        private NextcloudCalendarService $ncService,
        private IcalConverter $icalConverter,
        private CalendarMappingMapper $calendarMappingMapper,
        private EventMappingMapper $eventMappingMapper,
        private ILockingProvider $lockingProvider,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Runs a full sync cycle for a single user.
     *
     * @param string $userId Nextcloud user ID.
     * @return int Number of calendar pairs that were actually synchronised.
     * @throws GoogleSyncSkipException For known non-fatal conditions (wrong domain, no licence, sync already running, etc.).
     * @throws \Throwable For unexpected errors that should be counted as failures.
     */
    public function syncUser(string $userId): int {
        // Locked on the Google account, not the NC user ID: several NC accounts may
        // resolve to the same Google mailbox (e.g. "jdoe" and "jdoe@example.com").
        $userEmail = $this->configService->resolveUserEmail($userId);
        $lockKey = 'neura_google_calendar_sync/google/' . mb_strtolower($userEmail);
        try {
            $this->lockingProvider->acquireLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
        } catch (LockedException $e) {
            throw new GoogleSyncSkipException("Sync already running for $userEmail", 0, $e);
        }
        try {
            return $this->doSyncUser($userId, $userEmail);
        } finally {
            $this->lockingProvider->releaseLock($lockKey, ILockingProvider::LOCK_EXCLUSIVE);
        }
    }

    private function doSyncUser(string $userId, string $userEmail): int {
        $domain = $this->configService->getGoogleDomain();
        if ($domain !== '' && !str_ends_with($userEmail, '@' . $domain)) {
            throw new GoogleSyncSkipException("User $userId ($userEmail) is outside domain $domain");
        }

        // Directions are resolved per NC account (user override, else global default).
        $syncGoogleToNc = $this->configService->isSyncGoogleToNcFor($userId);
        $syncNcToGoogle = $this->configService->isSyncNcToGoogleFor($userId);
        if (!$syncGoogleToNc && !$syncNcToGoogle) {
            throw new GoogleSyncSkipException("Sync disabled for $userId");
        }

        try {
            $ncCalendars = $this->ncService->listCalendars($userId);
        } catch (\Throwable $e) {
            if (GoogleSyncSkipException::shouldSkip($e)) {
                throw new GoogleSyncSkipException("Skipped $userId", 0, $e);
            }
            throw $e;
        }

        if (empty($ncCalendars)) {
            throw new GoogleSyncSkipException("User $userId has no NC calendars");
        }

        try {
            $googleCalendars = $this->googleService->listCalendars($userEmail);
        } catch (\Throwable $e) {
            if (GoogleSyncSkipException::shouldSkip($e)) {
                throw new GoogleSyncSkipException("Skipped $userId", 0, $e);
            }
            throw $e;
        }

        if (empty($googleCalendars)) {
            throw new GoogleSyncSkipException("User $userId has no Google calendars (no Calendar license?)");
        }

        // Name-keyed index for calendar matching. Name collisions are rare enough
        // that a last-write-wins overwrite is acceptable here.
        $googleByName = [];
        $googlePrimary = null;
        foreach ($googleCalendars as $gCal) {
            $name = mb_strtolower(trim($gCal->getSummary() ?? ''));
            if ($name !== '') {
                $googleByName[$name] = $gCal;
            }
            if ($gCal->getPrimary()) {
                $googlePrimary = $gCal;
            }
        }

        $syncedPairs = 0;
        $isFirstNcCal = true;

        foreach ($ncCalendars as $ncCal) {
            // A persisted mapping means we already matched this pair on a previous run.
            $mapping = $this->calendarMappingMapper->findByNcCalendar($userId, $ncCal['id']);
            if ($mapping === null) {
                $nameKey = mb_strtolower(trim($ncCal['displayName']));
                $gCal = $googleByName[$nameKey] ?? null;

                // Fallback for new Nextcloud accounts: the default NC calendar is often
                // named "Personal" while the Google primary is named after the user.
                if ($gCal === null && $isFirstNcCal && $googlePrimary !== null) {
                    $gCal = $googlePrimary;
                    $this->logger->info('Calendar name mismatch — mapping NC calendar to Google primary', [
                        'user'          => $userId,
                        'ncCalendar'    => $ncCal['displayName'],
                        'googlePrimary' => $googlePrimary->getSummary(),
                    ]);
                }

                if ($gCal === null) {
                    $isFirstNcCal = false;
                    continue;
                }

                $mapping = new CalendarMapping();
                $mapping->setUserId($userId);
                $mapping->setNcCalendarId($ncCal['id']);
                $mapping->setGoogleCalendarId($gCal->getId());
                $mapping = $this->calendarMappingMapper->insert($mapping);
            }

            $isFirstNcCal = false;
            $this->syncCalendarPair($userId, $userEmail, $ncCal, $mapping, $syncGoogleToNc, $syncNcToGoogle);
            $syncedPairs++;
        }

        if ($syncedPairs === 0) {
            throw new GoogleSyncSkipException("User $userId: no matching calendar pairs found");
        }

        return $syncedPairs;
    }

    /**
     * Synchronises a single NC calendar with its matched Google calendar.
     *
     * @param string          $userId    Nextcloud user ID.
     * @param string          $userEmail Google impersonation email.
     * @param array           $ncCal     NC calendar metadata (id, displayName, ctag).
     * @param CalendarMapping $mapping   Persisted mapping row for this calendar pair.
     * @param bool            $syncGoogleToNc Effective Google→NC setting for this user.
     * @param bool            $syncNcToGoogle Effective NC→Google setting for this user.
     */
    private function syncCalendarPair(string $userId, string $userEmail, array $ncCal, CalendarMapping $mapping, bool $syncGoogleToNc, bool $syncNcToGoogle): void {
        $ncCalendarId     = $ncCal['id'];
        $googleCalendarId = $mapping->getGoogleCalendarId();
        $fromDate         = $this->configService->getSyncFromDate();

        $googleResult = $this->googleService->listEvents(
            $userEmail,
            $googleCalendarId,
            $mapping->getGoogleSyncToken(),
            $fromDate
        );

        // NC events indexed by UID, plus a (summary, start) index for deduplication.
        $ncEvents = $this->ncService->listEvents($ncCalendarId);
        $ncByUid = [];
        $ncByKey = [];
        foreach ($ncEvents as $ncEvent) {
            try {
                $uid = $this->icalConverter->extractUid($ncEvent['data']);
            } catch (\Throwable) {
                // Malformed iCal objects are skipped; they cannot be mapped.
                continue;
            }
            $ncByUid[$uid] = $ncEvent;
            $key = $this->icalConverter->ncEventKey($ncEvent['data']);
            if ($key !== null) {
                $ncByKey[$key] = $ncEvent;
            }
        }
        // UIDs present in NC by the end of the run (pass 1 may add or remove some).
        // Pass 3 relies on it to tell "deleted in NC" from "created during this run".
        $ncUidsPresent = array_fill_keys(array_map('strval', array_keys($ncByUid)), true);

        $mappingByNcUid    = [];
        $mappingByGoogleId = [];
        foreach ($this->eventMappingMapper->findByCalendar($ncCalendarId) as $em) {
            $mappingByNcUid[$em->getNcEventUid()]       = $em;
            $mappingByGoogleId[$em->getGoogleEventId()] = $em;
        }

        // ---------------------------------------------------------------
        // Pass 1: Google → NC
        // ---------------------------------------------------------------
        foreach ($googleResult['events'] as $gEvent) {
            $gEventId = $gEvent->getId();
            if ($gEventId === null) {
                continue;
            }

            try {
                // Expanded instance of a series that was born in Nextcloud and pushed
                // to Google as a series: Nextcloud owns it, so the instances must not
                // come back as separate NC events.
                $parentId = $gEvent->getRecurringEventId();
                if ($parentId !== null && !isset($mappingByGoogleId[$gEventId])) {
                    $parentEm = $mappingByGoogleId[$parentId] ?? null;
                    if ($parentEm !== null && !$this->isGoogleOrigin($parentEm->getNcEventUid())) {
                        continue;
                    }
                }

                $em = $mappingByGoogleId[$gEventId] ?? null;

                // Google marks deleted events as "cancelled" (showDeleted=true).
                if ($gEvent->getStatus() === 'cancelled') {
                    if ($syncGoogleToNc && $em !== null) {
                        try {
                            $this->ncService->deleteEvent($ncCalendarId, $em->getNcEventUid());
                        } catch (\Throwable $e) {
                            $this->logger->warning('Failed to delete NC event for Google cancellation', [
                                'uid'   => $em->getNcEventUid(),
                                'error' => $e->getMessage(),
                            ]);
                        }
                        unset($ncUidsPresent[$em->getNcEventUid()], $mappingByNcUid[$em->getNcEventUid()], $mappingByGoogleId[$gEventId]);
                        $this->eventMappingMapper->delete($em);
                    }
                    continue;
                }

                if ($em === null) {
                    if (!$syncGoogleToNc) {
                        continue;
                    }

                    // Deduplication guard: link an NC event with the same summary and
                    // start time instead of creating a duplicate, unless that NC event
                    // is already mapped to another Google event.
                    $gKey        = $this->icalConverter->googleEventKey($gEvent);
                    $matchedNcEv = ($gKey !== null) ? ($ncByKey[$gKey] ?? null) : null;
                    $matchedUid  = null;
                    if ($matchedNcEv !== null) {
                        try {
                            $matchedUid = $this->icalConverter->extractUid($matchedNcEv['data']);
                        } catch (\Throwable) {
                            $matchedUid = null;
                        }
                    }
                    if ($matchedUid !== null && !isset($mappingByNcUid[$matchedUid])) {
                        $linked = $this->upsertMapping($userId, $ncCalendarId, $matchedUid, $googleCalendarId, $gEventId, $matchedNcEv['etag'], $gEvent->getEtag());
                        $mappingByNcUid[$matchedUid] = $linked;
                        $mappingByGoogleId[$gEventId] = $linked;
                        $this->logger->info('Dedup Google→NC: linked existing NC event', [
                            'user'    => $userId,
                            'ncUid'   => $matchedUid,
                            'gId'     => $gEventId,
                            'summary' => $gEvent->getSummary(),
                        ]);
                        continue;
                    }

                    $uid  = $this->generateUid($gEventId);
                    $ical = $this->icalConverter->googleEventToIcal($gEvent, $uid);
                    $etag = $this->ncService->createEvent($ncCalendarId, $uid, $ical);
                    $created = $this->upsertMapping($userId, $ncCalendarId, $uid, $googleCalendarId, $gEventId, $etag, $gEvent->getEtag());
                    $ncUidsPresent[$uid] = true;
                    $mappingByNcUid[$uid] = $created;
                    $mappingByGoogleId[$gEventId] = $created;
                    continue;
                }

                $ncEvent = $ncByUid[$em->getNcEventUid()] ?? null;
                if ($ncEvent === null) {
                    // Mapping exists but the NC object is gone: the user deleted it in Nextcloud.
                    if ($syncNcToGoogle) {
                        // Handled by pass 3 (with the mass-deletion safety check).
                        continue;
                    }
                    if ($syncGoogleToNc) {
                        // NC→Google disabled: restore the NC event from Google.
                        $uid  = $em->getNcEventUid();
                        $ical = $this->icalConverter->googleEventToIcal($gEvent, $uid);
                        $em->setNcEtag($this->ncService->createEvent($ncCalendarId, $uid, $ical));
                        $em->setGoogleEtag($gEvent->getEtag());
                        $this->eventMappingMapper->update($em);
                        $ncUidsPresent[$uid] = true;
                    } else {
                        $this->eventMappingMapper->delete($em);
                    }
                    continue;
                }

                $ncChanged = ($em->getNcEtag() ?? '') !== $ncEvent['etag'];
                $gChanged  = ($em->getGoogleEtag() ?? '') !== ($gEvent->getEtag() ?? '');

                if ($ncChanged && $gChanged) {
                    // True conflict: last-write-wins, Nextcloud wins ties.
                    $ncLm = $this->icalConverter->extractLastModified($ncEvent['data']);
                    $gLm  = $this->icalConverter->googleLastModified($gEvent);
                    if ($syncNcToGoogle && $this->ncWins($ncLm, $gLm)) {
                        $this->pushNcToGoogle($userId, $userEmail, $googleCalendarId, $ncEvent, $em);
                    } elseif ($syncGoogleToNc) {
                        $this->pushGoogleToNc($ncCalendarId, $gEvent, $em);
                    }
                } elseif ($ncChanged && $syncNcToGoogle) {
                    $this->pushNcToGoogle($userId, $userEmail, $googleCalendarId, $ncEvent, $em);
                } elseif ($gChanged && $syncGoogleToNc) {
                    $this->pushGoogleToNc($ncCalendarId, $gEvent, $em);
                }
            } catch (\Throwable $e) {
                // Isolate per-event failures so one malformed event cannot abort the
                // whole calendar sync (which would also stall the sync token).
                $this->logger->warning('Failed to process Google event; skipping', [
                    'user'  => $userId,
                    'gId'   => $gEventId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($syncNcToGoogle) {
            // ---------------------------------------------------------------
            // Pass 2: NC → Google (modifications and new events)
            // ---------------------------------------------------------------
            $inserts = 0;
            foreach ($ncEvents as $ncEvent) {
                try {
                    $uid = $this->icalConverter->extractUid($ncEvent['data']);
                } catch (\Throwable) {
                    continue;
                }

                // Already mapped: pass 1 only sees events whose Google side changed, so
                // NC-only modifications are detected here through the stored NC etag.
                $existingEm = $mappingByNcUid[$uid] ?? null;
                if ($existingEm !== null) {
                    if (($existingEm->getNcEtag() ?? '') !== $ncEvent['etag']) {
                        $this->pushNcToGoogle($userId, $userEmail, $googleCalendarId, $ncEvent, $existingEm);
                    }
                    continue;
                }

                if (!$this->shouldInsertIntoGoogle($uid, $ncEvent['data'], $userEmail, $fromDate)) {
                    continue;
                }

                if ($inserts >= self::MAX_INSERTS_PER_RUN) {
                    $this->logger->warning('NC→Google insert limit reached for this run; the rest is deferred', [
                        'user'  => $userId,
                        'limit' => self::MAX_INSERTS_PER_RUN,
                    ]);
                    break;
                }

                try {
                    $linked = $this->insertOrLinkInGoogle($userId, $userEmail, $ncCalendarId, $googleCalendarId, $uid, $ncEvent, $mappingByGoogleId, $inserts);
                } catch (\Throwable $e) {
                    $this->logger->warning('Failed to insert NC event into Google; skipping', [
                        'user'  => $userId,
                        'ncUid' => $uid,
                        'error' => $e->getMessage(),
                    ]);
                    continue;
                }
                if ($linked !== null) {
                    $mappingByNcUid[$uid] = $linked;
                    $mappingByGoogleId[$linked->getGoogleEventId()] = $linked;
                }
            }

            // ---------------------------------------------------------------
            // Pass 3: NC → Google deletions
            // ---------------------------------------------------------------
            $this->propagateNcDeletions($userId, $userEmail, $ncCalendarId, $googleCalendarId, $ncUidsPresent);
        }

        $mapping->setGoogleSyncToken($googleResult['nextSyncToken'] ?? $mapping->getGoogleSyncToken());
        $mapping->setNcCtag($ncCal['ctag'] ?? null);
        $mapping->setLastSyncedAt(time());
        $this->calendarMappingMapper->update($mapping);
    }

    /**
     * Decides whether an unmapped NC object should be inserted into Google.
     */
    private function shouldInsertIntoGoogle(string $uid, string $icalData, string $userEmail, ?\DateTimeImmutable $fromDate): bool {
        // Created by this app from a Google event: its Google side is gone (or will
        // come back through pass 1), re-inserting it would only create a duplicate.
        if ($this->isGoogleOrigin($uid)) {
            return false;
        }

        $info = $this->icalConverter->describeNcEvent($icalData);
        if (!$info['hasMaster'] || $info['cancelled'] || $info['start'] === null) {
            // Overrides-only objects (single-instance invitations), cancelled or broken events.
            return false;
        }
        if ($info['organizer'] !== null && $info['organizer'] !== mb_strtolower($userEmail)) {
            // Invitation organised by someone else: Google gets its own copy from the organizer.
            return false;
        }
        if ($fromDate !== null) {
            if ($info['recurring']) {
                if ($info['start'] < $fromDate && !$this->icalConverter->seriesReaches($icalData, $fromDate)) {
                    return false;
                }
            } elseif (($info['end'] ?? $info['start']) < $fromDate) {
                return false;
            }
        }
        return true;
    }

    /**
     * Links an NC event to an existing Google event, or inserts it into Google.
     *
     * Deduplication order:
     *   1. Google event with the same iCalUID (events pushed by this app carry the NC UID).
     *   2. Google event with the same summary and start time, searched in a window
     *      around the start (not just in the incremental result).
     * A match that is already mapped to another NC event means the NC event is itself
     * a duplicate: it is left alone rather than linked or inserted.
     *
     * @param array<string, EventMapping> $mappingByGoogleId
     * @return EventMapping|null The new mapping, or null when nothing was done.
     */
    private function insertOrLinkInGoogle(
        string $userId,
        string $userEmail,
        string $ncCalendarId,
        string $googleCalendarId,
        string $uid,
        array $ncEvent,
        array $mappingByGoogleId,
        int &$inserts,
    ): ?EventMapping {
        $info = $this->icalConverter->describeNcEvent($ncEvent['data']);

        $match = $this->googleService->findByICalUid($userEmail, $googleCalendarId, $uid)[0] ?? null;

        if ($match === null) {
            $ncKey = $this->icalConverter->ncEventKey($ncEvent['data']);
            if ($ncKey !== null && $info['start'] !== null) {
                $window = $this->googleService->listEventsInWindow(
                    $userEmail,
                    $googleCalendarId,
                    $info['start']->modify('-1 day'),
                    $info['start']->modify('+1 day')
                );
                foreach ($window as $candidate) {
                    if ($this->icalConverter->googleEventKey($candidate) === $ncKey) {
                        $match = $candidate;
                        break;
                    }
                }
            }
        }

        if ($match !== null) {
            // An NC series matched to an expanded instance: link the series itself.
            $gEventId = ($info['recurring'] && $match->getRecurringEventId() !== null)
                ? $match->getRecurringEventId()
                : $match->getId();
            if ($gEventId === null) {
                return null;
            }
            if (isset($mappingByGoogleId[$gEventId])) {
                $this->logger->info('NC event duplicates an already synced Google event; not pushed', [
                    'user'  => $userId,
                    'ncUid' => $uid,
                    'gId'   => $gEventId,
                ]);
                return null;
            }
            $this->logger->info('Dedup NC→Google: linked existing Google event', [
                'user'    => $userId,
                'ncUid'   => $uid,
                'gId'     => $gEventId,
                'summary' => $match->getSummary(),
            ]);
            // Google etag left empty on purpose when linking a series to its master:
            // the next Google change will simply be reconciled.
            $gEtag = $gEventId === $match->getId() ? $match->getEtag() : null;
            return $this->upsertMapping($userId, $ncCalendarId, $uid, $googleCalendarId, $gEventId, $ncEvent['etag'], $gEtag);
        }

        $gEvent = $this->icalConverter->icalToGoogleEvent($ncEvent['data'], true);
        $gEvent->setICalUID($uid);
        try {
            $created = $this->googleService->insertEvent($userEmail, $googleCalendarId, $gEvent);
        } catch (GoogleServiceException $e) {
            if ($e->getCode() !== 409) {
                throw $e;
            }
            // 409: the iCalUID belongs to a deleted Google event. Insert with a fresh UID.
            $gEvent->setICalUID(null);
            $created = $this->googleService->insertEvent($userEmail, $googleCalendarId, $gEvent);
        }
        $inserts++;

        $gEventId = $created->getId();
        if ($gEventId === null) {
            return null;
        }
        return $this->upsertMapping($userId, $ncCalendarId, $uid, $googleCalendarId, $gEventId, $ncEvent['etag'], $created->getEtag());
    }

    /**
     * Deletes from Google the mapped events whose NC object no longer exists.
     *
     * Refuses to act when the number of deletions looks like a failure on the NC
     * side (empty listing, calendar swapped, etc.) rather than user deletions.
     *
     * @param array<string, true> $ncUidsPresent
     */
    private function propagateNcDeletions(string $userId, string $userEmail, string $ncCalendarId, string $googleCalendarId, array $ncUidsPresent): void {
        $mappings = $this->eventMappingMapper->findByCalendar($ncCalendarId);
        $pending = array_values(array_filter(
            $mappings,
            static fn (EventMapping $em) => !isset($ncUidsPresent[$em->getNcEventUid()])
        ));
        if ($pending === []) {
            return;
        }

        $tooMany = count($pending) > self::DELETE_SAFETY_COUNT
            && count($pending) > self::DELETE_SAFETY_RATIO * count($mappings);
        if ($ncUidsPresent === [] || $tooMany) {
            $this->logger->error('NC→Google deletion refused: too many NC events missing, looks like a failure rather than user deletions', [
                'user'     => $userId,
                'calendar' => $ncCalendarId,
                'missing'  => count($pending),
                'mapped'   => count($mappings),
            ]);
            return;
        }

        foreach ($pending as $em) {
            try {
                $this->googleService->deleteEvent($userEmail, $googleCalendarId, $em->getGoogleEventId());
            } catch (GoogleServiceException $e) {
                // 404/410: already gone on Google, the mapping can go too.
                if (!in_array($e->getCode(), [404, 410], true)) {
                    $this->logger->warning('Failed to delete Google event for NC deletion', [
                        'user'  => $userId,
                        'gId'   => $em->getGoogleEventId(),
                        'error' => $e->getMessage(),
                    ]);
                    continue;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Failed to delete Google event for NC deletion', [
                    'user'  => $userId,
                    'gId'   => $em->getGoogleEventId(),
                    'error' => $e->getMessage(),
                ]);
                continue;
            }
            $this->eventMappingMapper->delete($em);
        }
    }

    /**
     * Pushes an NC event change to Google with PATCH.
     *
     * Only Nextcloud-owned fields are sent, so attendees, Meet links and reminders
     * on the Google side survive. Recurrence is sent only for NC-born series.
     *
     * A permanent Google refusal (4xx other than 429, e.g. editing an event the user
     * does not organise) records the NC etag anyway, so the same edit is not retried
     * every few minutes forever.
     */
    private function pushNcToGoogle(string $userId, string $userEmail, string $googleCalendarId, array $ncEvent, EventMapping $em): void {
        $includeRecurrence = !$this->isGoogleOrigin($em->getNcEventUid())
            && !$this->isGoogleInstanceId($em->getGoogleEventId());
        try {
            $gEvent  = $this->icalConverter->icalToGoogleEvent($ncEvent['data'], $includeRecurrence);
            $updated = $this->googleService->patchEvent($userEmail, $googleCalendarId, $em->getGoogleEventId(), $gEvent);
            $em->setGoogleEtag($updated->getEtag());
        } catch (\Throwable $e) {
            $code = $e instanceof GoogleServiceException ? $e->getCode() : 0;
            $permanent = ($code >= 400 && $code < 500 && $code !== 429) || $e instanceof \InvalidArgumentException;
            $this->logger->warning('Failed to push NC modification to Google', [
                'user'      => $userId,
                'ncUid'     => $em->getNcEventUid(),
                'gId'       => $em->getGoogleEventId(),
                'permanent' => $permanent,
                'error'     => $e->getMessage(),
            ]);
            if (!$permanent) {
                return;
            }
        }
        $em->setNcEtag($ncEvent['etag']);
        $this->eventMappingMapper->update($em);
    }

    /**
     * Pushes a Google event update to Nextcloud.
     */
    private function pushGoogleToNc(string $ncCalendarId, Event $gEvent, EventMapping $em): void {
        $ical = $this->icalConverter->googleEventToIcal($gEvent, $em->getNcEventUid());
        $etag = $this->ncService->updateEvent($ncCalendarId, $em->getNcEventUid(), $ical);
        $em->setNcEtag($etag);
        $em->setGoogleEtag($gEvent->getEtag());
        $this->eventMappingMapper->update($em);
    }

    /**
     * Inserts or updates the mapping between an NC UID and a Google event ID.
     *
     * Both unique keys (NC side and Google side) are checked. When they point at two
     * different rows, the Google-side row is dropped: the Google event now belongs to
     * this NC object.
     */
    private function upsertMapping(string $userId, string $ncCalendarId, string $ncUid, string $googleCalendarId, string $gEventId, string $ncEtag, ?string $gEtag): EventMapping {
        $byNc = $this->eventMappingMapper->findByNcEvent($ncCalendarId, $ncUid);
        $byG  = $this->eventMappingMapper->findByGoogleEvent($googleCalendarId, $gEventId);
        if ($byNc !== null && $byG !== null && $byNc->getId() !== $byG->getId()) {
            $this->eventMappingMapper->delete($byG);
            $byG = null;
        }
        $em = $byNc ?? $byG;
        $isNew = $em === null;
        $em ??= new EventMapping();
        $em->setUserId($userId);
        $em->setNcCalendarId($ncCalendarId);
        $em->setNcEventUid($ncUid);
        $em->setGoogleCalendarId($googleCalendarId);
        $em->setGoogleEventId($gEventId);
        $em->setNcEtag($ncEtag);
        $em->setGoogleEtag($gEtag);
        return $isNew ? $this->eventMappingMapper->insert($em) : $this->eventMappingMapper->update($em);
    }

    /**
     * Resolves a conflict by comparing last-modified timestamps (Nextcloud wins ties).
     */
    private function ncWins(?\DateTimeImmutable $ncLm, ?\DateTimeImmutable $gLm): bool {
        if ($ncLm === null && $gLm === null) {
            return true;
        }
        if ($ncLm === null) {
            return false;
        }
        if ($gLm === null) {
            return true;
        }
        return $ncLm >= $gLm;
    }

    /** True for NC objects created by this app from a Google event. */
    private function isGoogleOrigin(string $ncUid): bool {
        return str_starts_with($ncUid, self::GOOGLE_UID_PREFIX);
    }

    /** True for the ID of an expanded instance of a Google series ("<base>_20260101T090000Z"). */
    private function isGoogleInstanceId(string $gEventId): bool {
        return preg_match('/_\d{8}(T\d{6}Z)?$/', $gEventId) === 1;
    }

    /**
     * Generates a stable, deterministic UID for a Google event imported into Nextcloud.
     */
    private function generateUid(string $googleEventId): string {
        return self::GOOGLE_UID_PREFIX . md5($googleEventId);
    }
}
