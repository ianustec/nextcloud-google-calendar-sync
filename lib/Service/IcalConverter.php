<?php

declare(strict_types=1);

namespace OCA\NeuraGoogleCalendarSync\Service;

use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * Converts between Google Calendar API Event objects and iCalendar strings.
 *
 * Uses sabre/vobject for iCal parsing and serialisation. Key concerns:
 *
 * All-day events: Google represents them as date-only strings ("YYYY-MM-DD").
 * The iCal DATE value type requires the compact form "YYYYMMDD" with no
 * separators, so dashes are stripped before writing DTSTART/DTEND.
 *
 * Google Meet links: extracted from hangoutLink (simplest form) or from
 * conferenceData.entryPoints. They are written as:
 *   URL       for generic calendar client support.
 *   CONFERENCE (RFC 7986) for Nextcloud Calendar's video call button.
 *   Appended to DESCRIPTION as plain text for clients that support neither.
 *
 * Recurrence: RRULE strings are passed through verbatim. Expansion of
 * recurring instances is handled by Google (singleEvents=true in listEvents)
 * and by Nextcloud CalDAV clients respectively.
 */
class IcalConverter {

    /**
     * Converts a Google Calendar Event to an iCalendar string.
     *
     * @param Event  $event Google event to convert.
     * @param string $uid   UID to assign to the VEVENT component.
     * @return string Serialised iCalendar data (VCALENDAR wrapper included).
     */
    public function googleEventToIcal(Event $event, string $uid): string {
        $vcal = new VCalendar();

        $summary     = trim($event->getSummary() ?? '');
        $location    = trim($event->getLocation() ?? '');
        $description = trim($event->getDescription() ?? '');

        $conferenceUrl = $this->extractConferenceUrl($event);

        if ($conferenceUrl !== null && !str_contains($description, $conferenceUrl)) {
            $description = $description !== ''
                ? $description . "\n\nJoin: " . $conferenceUrl
                : 'Join: ' . $conferenceUrl;
        }

        $props = ['UID' => $uid, 'SUMMARY' => $summary];
        if ($description !== '') {
            $props['DESCRIPTION'] = $description;
        }
        if ($location !== '') {
            $props['LOCATION'] = $location;
        }

        $vevent = $vcal->add('VEVENT', $props);

        if ($conferenceUrl !== null) {
            $vevent->add('URL', $conferenceUrl);
            $vevent->add('CONFERENCE', $conferenceUrl, [
                'VALUE'   => 'URI',
                'FEATURE' => 'VIDEO',
                'LABEL'   => 'Google Meet',
            ]);
        }

        $this->applyGoogleDatesToVEvent($vevent, $event);

        if ($event->getUpdated()) {
            // Note: the iCal property is "LAST-MODIFIED" (with hyphen). Writing it
            // as "LASTMODIFIED" produces a plain-text Unknown property that later
            // crashes ->getDateTime(). Use the correct name via array access.
            $vevent->DTSTAMP = $this->toSabreDateTime($event->getUpdated());
            $vevent->{'LAST-MODIFIED'} = $this->toSabreDateTime($event->getUpdated());
        }

        if ($event->getRecurrence() !== null && count($event->getRecurrence()) > 0) {
            $vevent->RRULE = implode(';', $event->getRecurrence());
        }

        return $vcal->serialize();
    }

    /**
     * Resolves the best available video conference URL from a Google Event.
     *
     * Preference order:
     *   1. hangoutLink (direct Google Meet URL, always present for Meet events).
     *   2. conferenceData.entryPoints of type "video" or "more".
     *
     * @param Event $event Google event to inspect.
     * @return string|null Conference URL or null if none found.
     */
    private function extractConferenceUrl(Event $event): ?string {
        $hangout = $event->getHangoutLink();
        if ($hangout !== null && $hangout !== '') {
            return $hangout;
        }

        $conferenceData = $event->getConferenceData();
        if ($conferenceData === null) {
            return null;
        }
        foreach ($conferenceData->getEntryPoints() ?? [] as $ep) {
            if (in_array($ep->getEntryPointType(), ['video', 'more'], true)) {
                $uri = $ep->getUri();
                if ($uri !== null && $uri !== '') {
                    return $uri;
                }
            }
        }
        return null;
    }

    /**
     * Parses an iCalendar string and maps its properties onto a Google Event.
     *
     * Only the fields Nextcloud owns are set (summary, description, location,
     * start, end and, optionally, recurrence), so the result can be sent with
     * events.patch without wiping Google-only data (attendees, Meet, reminders).
     *
     * The master VEVENT (the one without RECURRENCE-ID) is used. Overridden
     * occurrences of a recurring series are not mapped (known limitation).
     *
     * @param string    $icalData          Raw iCalendar data.
     * @param bool      $includeRecurrence Map RRULE/EXDATE onto Google recurrence lines.
     * @return Event Populated Google Calendar Event.
     * @throws \InvalidArgumentException If the iCal data contains no master VEVENT.
     */
    public function icalToGoogleEvent(string $icalData, bool $includeRecurrence = true): Event {
        $event = new Event();
        $vcal = Reader::read($icalData);
        $vevent = $this->masterVEvent($vcal);
        if ($vevent === null) {
            throw new \InvalidArgumentException('No master VEVENT in iCal data');
        }

        $event->setSummary((string)($vevent->SUMMARY ?? ''));
        $event->setDescription($this->stripJoinLine(
            (string)($vevent->DESCRIPTION ?? ''),
            isset($vevent->URL) ? (string)$vevent->URL : null
        ));
        $event->setLocation((string)($vevent->LOCATION ?? ''));

        if (!isset($vevent->DTSTART)) {
            throw new \InvalidArgumentException('VEVENT has no DTSTART');
        }

        $allDay  = !$vevent->DTSTART->hasTime();
        $startDt = \DateTimeImmutable::createFromInterface($vevent->DTSTART->getDateTime());

        if (isset($vevent->DTEND)) {
            $endDt = \DateTimeImmutable::createFromInterface($vevent->DTEND->getDateTime());
        } elseif (isset($vevent->DURATION)) {
            // DURATION is an alternative to DTEND: end = start + duration.
            $endDt = $startDt->add($vevent->DURATION->getDateInterval());
        } else {
            // No end at all: one day for all-day events, zero duration otherwise (RFC 5545 §3.6.1).
            $endDt = $allDay ? $startDt->modify('+1 day') : $startDt;
        }

        if ($allDay) {
            $event->setStart(new EventDateTime(['date' => $startDt->format('Y-m-d')]));
            $event->setEnd(new EventDateTime(['date' => $endDt->format('Y-m-d')]));
        } else {
            $event->setStart($this->googleDateTime($startDt));
            $event->setEnd($this->googleDateTime($endDt));
        }

        if ($includeRecurrence && isset($vevent->RRULE)) {
            // Google wants full content lines ("RRULE:FREQ=..."), not the bare value.
            $lines = ['RRULE:' . (string)$vevent->RRULE];
            $tz = $this->googleDateTime($startDt)->getTimeZone();
            foreach ($vevent->select('EXDATE') as $exdate) {
                foreach ($exdate->getDateTimes() as $ex) {
                    $ex = \DateTimeImmutable::createFromInterface($ex);
                    if ($allDay) {
                        $lines[] = 'EXDATE;VALUE=DATE:' . $ex->format('Ymd');
                    } elseif ($tz !== 'UTC') {
                        $lines[] = 'EXDATE;TZID=' . $tz . ':' . $ex->setTimezone(new \DateTimeZone($tz))->format('Ymd\THis');
                    } else {
                        $lines[] = 'EXDATE:' . $ex->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
                    }
                }
            }
            $event->setRecurrence($lines);
        }

        return $event;
    }

    /**
     * Describes an NC calendar object for the NC→Google push decision.
     *
     * @param string $icalData Raw iCalendar data.
     * @return array{hasMaster: bool, recurring: bool, cancelled: bool, organizer: ?string, start: ?\DateTimeImmutable, end: ?\DateTimeImmutable}
     */
    public function describeNcEvent(string $icalData): array {
        $info = ['hasMaster' => false, 'recurring' => false, 'cancelled' => false, 'organizer' => null, 'start' => null, 'end' => null];
        try {
            $vcal = Reader::read($icalData);
        } catch (\Throwable) {
            return $info;
        }
        $vevent = $this->masterVEvent($vcal);
        if ($vevent === null) {
            return $info;
        }
        $info['hasMaster'] = true;
        $info['recurring'] = isset($vevent->RRULE) || isset($vevent->RDATE);
        $info['cancelled'] = strtoupper((string)($vevent->STATUS ?? '')) === 'CANCELLED';
        if (isset($vevent->ORGANIZER)) {
            $org = preg_replace('/^mailto:/i', '', trim((string)$vevent->ORGANIZER));
            $info['organizer'] = $org !== '' ? mb_strtolower($org) : null;
        }
        if (isset($vevent->DTSTART)) {
            try {
                $info['start'] = \DateTimeImmutable::createFromInterface($vevent->DTSTART->getDateTime());
                $info['end'] = isset($vevent->DTEND)
                    ? \DateTimeImmutable::createFromInterface($vevent->DTEND->getDateTime())
                    : $info['start'];
            } catch (\Throwable) {
            }
        }
        return $info;
    }

    /**
     * Returns true when a recurring NC series has at least one occurrence on or after $from.
     */
    public function seriesReaches(string $icalData, \DateTimeImmutable $from): bool {
        try {
            $vcal = Reader::read($icalData);
            $vevent = $this->masterVEvent($vcal);
            if ($vevent === null || !isset($vevent->UID)) {
                return false;
            }
            $it = new \Sabre\VObject\Recur\EventIterator($vcal, (string)$vevent->UID);
            $it->fastForward($from);
            return $it->valid();
        } catch (\Throwable) {
            // When in doubt, let it through: the iCalUID/key dedup still guards against duplicates.
            return true;
        }
    }

    /**
     * Returns the master VEVENT (the one without RECURRENCE-ID), or null when the
     * object only holds overridden occurrences (e.g. a single-instance invitation).
     */
    public function masterVEvent(VCalendar $vcal): ?VEvent {
        foreach ($vcal->select('VEVENT') as $ve) {
            if (!isset($ve->{'RECURRENCE-ID'})) {
                return $ve;
            }
        }
        return null;
    }

    /**
     * Removes the "Join: <url>" line that googleEventToIcal() appends to the
     * description, so it does not bounce back to Google and pile up.
     */
    public function stripJoinLine(string $description, ?string $url): string {
        if ($url !== null && $url !== '') {
            $quoted = preg_quote($url, '/');
            $description = preg_replace('/(\r?\n){0,2}Join: ' . $quoted . '\s*$/u', '', $description) ?? $description;
        }
        return rtrim($description);
    }

    /**
     * Builds a Google EventDateTime with a time zone Google accepts (IANA or UTC).
     *
     * sabre/vobject may return offset-only zones ("+01:00") for unknown TZIDs;
     * Google rejects those, so such values are normalised to UTC.
     */
    private function googleDateTime(\DateTimeImmutable $dt): EventDateTime {
        $tz = $dt->getTimezone()->getName();
        if ($tz !== 'UTC' && !in_array($tz, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            $dt = $dt->setTimezone(new \DateTimeZone('UTC'));
            $tz = 'UTC';
        }
        return new EventDateTime([
            'dateTime' => $dt->format(\DateTimeInterface::RFC3339),
            'timeZone' => $tz,
        ]);
    }

    /**
     * Returns a normalized deduplication key for an NC iCal event.
     *
     * Key format: "summary_lowercase|start_utc_unix_timestamp" for timed events,
     * or "summary_lowercase|date_YYYY-MM-DD" for all-day events.
     * Returns null when the event cannot be parsed or has no DTSTART.
     *
     * @param string $icalData Raw iCalendar data.
     * @return string|null Deduplication key or null.
     */
    public function ncEventKey(string $icalData): ?string {
        try {
            $vcal = Reader::read($icalData);
            $vevent = $this->masterVEvent($vcal) ?? ($vcal->VEVENT ?? null);
            if ($vevent === null || !isset($vevent->DTSTART)) {
                return null;
            }
            $summary = mb_strtolower(trim((string)($vevent->SUMMARY ?? '')));
            $allDay  = !$vevent->DTSTART->hasTime();
            if ($allDay) {
                return $summary . '|' . $vevent->DTSTART->getDateTime()->format('Y-m-d');
            }
            $ts = $vevent->DTSTART->getDateTime()
                ->setTimezone(new \DateTimeZone('UTC'))
                ->getTimestamp();
            return $summary . '|' . $ts;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Returns a normalized deduplication key for a Google Calendar event.
     *
     * Uses the same format as ncEventKey() so the two indexes can be compared
     * directly during cross-direction deduplication.
     *
     * @param Event $event Google Calendar event.
     * @return string|null Deduplication key or null.
     */
    public function googleEventKey(Event $event): ?string {
        $summary = mb_strtolower(trim($event->getSummary() ?? ''));
        $start   = $event->getStart();
        if ($start === null) {
            return null;
        }
        if ($start->getDate() !== null) {
            return $summary . '|' . $start->getDate();
        }
        if ($start->getDateTime() !== null) {
            try {
                $ts = (new \DateTimeImmutable($start->getDateTime()))
                    ->setTimezone(new \DateTimeZone('UTC'))
                    ->getTimestamp();
                return $summary . '|' . $ts;
            } catch (\Throwable) {
                return null;
            }
        }
        return null;
    }

    /**
     * Extracts the UID property from an iCalendar string.
     *
     * @param string $icalData Raw iCalendar data.
     * @return string UID value.
     * @throws \InvalidArgumentException If the data contains no VEVENT or no UID.
     */
    public function extractUid(string $icalData): string {
        $vcal = Reader::read($icalData);
        /** @var VEvent|null $vevent */
        $vevent = $vcal->VEVENT ?? null;
        if ($vevent === null || !isset($vevent->UID)) {
            throw new \InvalidArgumentException('No UID in iCal data');
        }
        return (string)$vevent->UID;
    }

    /**
     * Extracts the last-modified timestamp from an iCalendar string.
     *
     * Falls back to DTSTAMP when LASTMODIFIED is absent, and returns null
     * when neither property is present.
     *
     * @param string $icalData Raw iCalendar data.
     * @return \DateTimeImmutable|null Last modified timestamp or null.
     */
    public function extractLastModified(string $icalData): ?\DateTimeImmutable {
        $vcal = Reader::read($icalData);
        /** @var VEvent|null $vevent */
        $vevent = $vcal->VEVENT ?? null;
        if ($vevent === null) {
            return null;
        }
        // Try the standard property first, then the malformed "LASTMODIFIED"
        // written by older versions of this app, then DTSTAMP as last resort.
        // Each candidate is read defensively because a property may have been
        // stored as a plain-text (Unknown) value that has no getDateTime().
        foreach (['LAST-MODIFIED', 'LASTMODIFIED', 'DTSTAMP'] as $name) {
            $prop = $vevent->{$name} ?? null;
            $dt = $this->safeDateTime($prop);
            if ($dt !== null) {
                return $dt;
            }
        }
        return null;
    }

    /**
     * Best-effort conversion of a sabre/vobject property into a DateTimeImmutable.
     *
     * Handles both proper ICalendar DateTime properties (via getDateTime()) and
     * plain-text/Unknown properties (by parsing their raw string value). Returns
     * null on any failure so callers never crash on malformed stored data.
     *
     * @param mixed $property Sabre property instance or null.
     * @return \DateTimeImmutable|null
     */
    private function safeDateTime($property): ?\DateTimeImmutable {
        if ($property === null) {
            return null;
        }
        if (method_exists($property, 'getDateTime')) {
            try {
                return \DateTimeImmutable::createFromInterface($property->getDateTime());
            } catch (\Throwable) {
                return null;
            }
        }
        $raw = trim((string)$property);
        if ($raw === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Extracts the last-modified timestamp from a Google Calendar Event.
     *
     * @param Event $event Google event.
     * @return \DateTimeImmutable|null Updated timestamp or null if absent.
     */
    public function googleLastModified(Event $event): ?\DateTimeImmutable {
        $updated = $event->getUpdated();
        if ($updated === null) {
            return null;
        }
        return new \DateTimeImmutable($updated);
    }

    /**
     * Writes DTSTART and DTEND onto a VEvent from a Google Event's date/dateTime fields.
     *
     * All-day events use the iCal DATE value type (compact "YYYYMMDD" format).
     * Timed events use DATETIME with UTC normalisation.
     *
     * @param VEvent $vevent Target VEvent component.
     * @param Event  $event  Source Google event.
     */
    private function applyGoogleDatesToVEvent(VEvent $vevent, Event $event): void {
        $start = $event->getStart();
        $end   = $event->getEnd();

        if ($start !== null) {
            if ($start->getDate() !== null) {
                // iCal DATE format: YYYYMMDD (no dashes)
                $vevent->add('DTSTART', str_replace('-', '', $start->getDate()), ['VALUE' => 'DATE']);
            } elseif ($start->getDateTime() !== null) {
                $vevent->DTSTART = $this->toSabreDateTime($start->getDateTime());
            }
        }

        if ($end !== null) {
            if ($end->getDate() !== null) {
                $vevent->add('DTEND', str_replace('-', '', $end->getDate()), ['VALUE' => 'DATE']);
            } elseif ($end->getDateTime() !== null) {
                $vevent->DTEND = $this->toSabreDateTime($end->getDateTime());
            }
        }
    }

    /**
     * Converts an RFC3339 or ISO 8601 datetime string to the compact UTC format
     * expected by sabre/vobject for DATETIME properties ("YmdTHisZ").
     *
     * The input may carry any timezone offset (e.g. "+02:00" for CEST).
     * setTimezone('UTC') performs the actual conversion before formatting so
     * that the trailing "Z" (UTC indicator) is accurate. Without this step,
     * a CEST event at 10:00+02:00 would be serialised as "20...T100000Z",
     * which iCal clients interpret as 10:00 UTC — two hours ahead of the
     * original local time.
     *
     * @param string $value Input datetime string.
     * @return string Formatted UTC datetime string.
     */
    private function toSabreDateTime(string $value): string {
        return (new \DateTimeImmutable($value))
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Ymd\THis\Z');
    }
}
