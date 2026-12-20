<?php

declare(strict_types=1);

/**
 * Finds (and optionally removes) the Google events that the NC→Google direction of
 * versions <= 1.0.18 inserted as copies of events that already existed, plus the
 * stale NC objects left behind by Google series that no longer exist.
 *
 * Run inside the Nextcloud container as the web server user:
 *
 *   php scripts/cleanup-duplicates.php [--user=<ncUserId>] [--created-on=2026-05-25,...] [--out=/tmp/x.csv]
 *   php scripts/cleanup-duplicates.php ... --apply --expect=<N> [--purge-orphans]
 *
 * Without --apply nothing is changed (dry run): Google and the database are only read.
 * --apply requires --expect=<N>, the number of deletions the dry run reported with the
 * same options, so a plan that changed in the meantime is never executed blindly.
 *
 * "App copy": a plain standalone Google event the user organises (no other attendees,
 * not part of a series, event type "default") created on one of the days the app
 * bulk-inserted copies. Those days are detected per user (>= 10 duplicate copies created
 * that day) or given with --created-on. Copies created on other days are never deleted:
 * they are reported as "review". After a first cleanup the twins are gone, so auto
 * detection finds no burst day any more: pass --created-on explicitly on later runs.
 *
 * Google events are grouped by summary + start + end. For each group:
 *   - originals exist (not app copies): keep the best original, delete every app copy.
 *   - only app copies, one mapped to an NC-born event: keep that one, delete the others.
 *   - only app copies, and an original with the same summary exists the same day exactly
 *     1 or 2 hours away ("shifted copies": the UTC vs CET/CEST signature of old time-zone
 *     bugs): delete every copy.
 *   - only app copies, none NC-born ("orphans": the original was moved or deleted on
 *     Google after the copies were made, e.g. a series split to a new time): keep the
 *     oldest and report the group; with --purge-orphans the kept one is deleted too.
 *
 * Stale NC objects: NC objects imported from an instance of a Google series that no
 * longer exists on Google. Google never sends a cancellation for them, so they are
 * deleted from NC directly.
 *
 * Deleting a Google event is enough on the Google side: the next sync receives the
 * cancellation and removes the NC copy and its mapping.
 */

$args = [];
foreach (array_slice($_SERVER['argv'], 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) {
        $args[$m[1]] = $m[2] ?? true;
    } else {
        fwrite(STDERR, "Unknown argument: $a\n");
        exit(2);
    }
}
$apply        = isset($args['apply']);
$purgeOrphans = isset($args['purge-orphans']);
$expect       = isset($args['expect']) ? (int)$args['expect'] : null;
$onlyUser     = is_string($args['user'] ?? null) ? $args['user'] : null;
$createdOn    = is_string($args['created-on'] ?? null) ? array_filter(array_map('trim', explode(',', $args['created-on']))) : null;
$out          = is_string($args['out'] ?? null) ? $args['out'] : '/tmp/gcal-cleanup-' . date('Ymd-His') . '.csv';
if ($apply && $expect === null) {
    fwrite(STDERR, "--apply requires --expect=<number of deletions reported by the dry run>\n");
    exit(2);
}

$ncRoot = getenv('NC_ROOT') ?: '/var/www/html';
require $ncRoot . '/lib/base.php';
$appPath = \OC::$server->get(\OCP\App\IAppManager::class)->getAppPath('neura_google_calendar_sync');
require_once $appPath . '/vendor/autoload.php';

use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use OCA\DAV\CalDAV\CalDavBackend;
use OCA\NeuraGoogleCalendarSync\Service\ConfigService;
use OCA\NeuraGoogleCalendarSync\Service\GoogleCalendarService;
use OCP\DB\QueryBuilder\IQueryBuilder;

$db       = \OC::$server->get(\OCP\IDBConnection::class);
$gService = \OC::$server->get(GoogleCalendarService::class);
$config   = \OC::$server->get(ConfigService::class);
$calDav   = \OC::$server->get(CalDavBackend::class);

const BURST_MIN = 10;
const GOOGLE_PREFIX = 'neura-gcal-';

// ---------------------------------------------------------------- helpers
$keyOf = static function (Event $e): ?string {
    $norm = static function ($dt): ?string {
        if ($dt === null) {
            return null;
        }
        if ($dt->getDate() !== null) {
            return $dt->getDate();
        }
        return $dt->getDateTime() !== null ? (string)(new DateTimeImmutable($dt->getDateTime()))->getTimestamp() : null;
    };
    $s = $norm($e->getStart());
    return $s === null ? null : mb_strtolower(trim((string)$e->getSummary())) . '|' . $s . '|' . $norm($e->getEnd());
};
$othersAttend = static function (Event $e): bool {
    foreach ($e->getAttendees() ?? [] as $a) {
        if (!$a->getSelf() && !$a->getResource()) {
            return true;
        }
    }
    return false;
};
$plainOwnStandalone = static fn (Event $e): bool =>
    $e->getRecurringEventId() === null
    && empty($e->getRecurrence())
    && ($e->getOrganizer() === null || $e->getOrganizer()->getSelf())
    && !$othersAttend($e)
    && ($e->getEventType() ?? 'default') === 'default';
$kind = static function (Event $e) use ($othersAttend): string {
    if ($e->getRecurringEventId() !== null) {
        return 'series_instance';
    }
    if ($othersAttend($e) || ($e->getOrganizer() !== null && !$e->getOrganizer()->getSelf())) {
        return 'invitation';
    }
    return ($e->getEventType() ?? 'default') !== 'default' ? $e->getEventType() : 'standalone';
};
$rank = static fn (Event $e): array => [
    $e->getRecurringEventId() !== null ? 0 : 1,
    ($othersAttend($e) || ($e->getOrganizer() !== null && !$e->getOrganizer()->getSelf())) ? 0 : 1,
    ($e->getEventType() ?? 'default') !== 'default' ? 0 : 1,
    (string)$e->getCreated(),
    (string)$e->getId(),
];
$day = static fn (Event $e): string => substr((string)$e->getCreated(), 0, 10);
$startOf = static fn (Event $e): string => (string)($e->getStart()->getDate() ?? $e->getStart()->getDateTime());

// ---------------------------------------------------------------- scan
$qb = $db->getQueryBuilder();
$qb->select('*')->from('neura_gcal_calendar_mapping');
if ($onlyUser !== null) {
    $qb->where($qb->expr()->eq('user_id', $qb->createNamedParameter($onlyUser)));
}
$pairs = $qb->executeQuery()->fetchAll();

$csv = fopen($out, 'w');
fputcsv($csv, ['category', 'action', 'user', 'nc_calendar', 'summary', 'start', 'keep_id', 'keep_kind', 'keep_created', 'target_id', 'target_kind', 'target_created', 'target_nc_uid', 'note']);

$plan = [];
$stats = [];
$count = static function (string $user, string $what, ?string $sub = null) use (&$stats): void {
    if ($sub === null) {
        $stats[$user][$what] = ($stats[$user][$what] ?? 0) + 1;
    } else {
        $stats[$user][$what][$sub] = ($stats[$user][$what][$sub] ?? 0) + 1;
    }
};

foreach ($pairs as $pair) {
    $userId = $pair['user_id'];
    $ncCal  = (string)$pair['nc_calendar_id'];
    $gCal   = $pair['google_calendar_id'];
    $email  = $config->resolveUserEmail($userId);
    $cs     = new Calendar($gService->createClientForUser($email));
    fwrite(STDERR, "== $userId / NC calendar $ncCal / Google $gCal\n");

    $mq = $db->getQueryBuilder();
    $mq->select('nc_event_uid', 'google_event_id')->from('neura_gcal_event_mapping')
        ->where($mq->expr()->eq('nc_calendar_id', $mq->createNamedParameter($ncCal)));
    $ncUidByGid = [];
    foreach ($mq->executeQuery()->fetchAll() as $r) {
        $ncUidByGid[$r['google_event_id']] = $r['nc_event_uid'];
    }

    $live = [];
    $pageToken = null;
    do {
        $params = ['singleEvents' => true, 'showDeleted' => false, 'maxResults' => 2500];
        if ($pageToken !== null) {
            $params['pageToken'] = $pageToken;
        }
        $res = $cs->events->listEvents($gCal, $params);
        foreach ($res->getItems() ?? [] as $e) {
            if ($e->getStatus() !== 'cancelled') {
                $live[$e->getId()] = $e;
            }
        }
        $pageToken = $res->getNextPageToken();
    } while ($pageToken !== null);
    fwrite(STDERR, "   live Google events: " . count($live) . ", mappings: " . count($ncUidByGid) . "\n");

    $groups = [];
    foreach ($live as $e) {
        $k = $keyOf($e);
        if ($k !== null) {
            $groups[$k][] = $e;
        }
    }

    // A copy re-imported into NC under a "neura-gcal-" UID lost its mapping to the NC
    // object it was pushed from: a strong sign of a sync copy even without a twin.
    $reimportedCopy = static fn (Event $e): bool =>
        str_starts_with($ncUidByGid[$e->getId()] ?? '', GOOGLE_PREFIX);

    // Burst days: creation days of plain own standalone events that have a twin.
    $days = $createdOn;
    if ($days === null) {
        $perDay = [];
        foreach ($groups as $members) {
            if (count($members) > 1) {
                foreach ($members as $e) {
                    if ($plainOwnStandalone($e)) {
                        $perDay[$day($e)] = ($perDay[$day($e)] ?? 0) + 1;
                    }
                }
            }
        }
        $days = array_keys(array_filter($perDay, static fn ($n) => $n >= BURST_MIN));
    }
    $stats[$userId]['burst_days'] = $days;
    $isAppCopy = static fn (Event $e): bool => $plainOwnStandalone($e) && in_array($day($e), $days, true);

    // Originals indexed by summary + local start date, to recognise copies whose time
    // was shifted (old time-zone bugs) next to the real event on the same day.
    $originalsByDay = [];
    foreach ($live as $e) {
        if (!$isAppCopy($e)) {
            $originalsByDay[mb_strtolower(trim((string)$e->getSummary())) . '|' . substr($startOf($e), 0, 10)][] = $e;
        }
    }

    foreach ($groups as $members) {
        $copies    = array_values(array_filter($members, $isAppCopy));
        $originals = array_values(array_filter($members, static fn ($e) => !$isAppCopy($e)));
        if (count($members) < 2 && !($copies !== [] && $reimportedCopy($copies[0]))) {
            continue;
        }
        if ($copies === []) {
            // Duplicates, but none created by the app on a burst day: not ours to judge.
            usort($originals, static fn ($a, $b) => $rank($a) <=> $rank($b));
            $keep = array_shift($originals);
            foreach ($originals as $o) {
                fputcsv($csv, ['google_duplicate', 'review', $userId, $ncCal, $keep->getSummary(), $startOf($keep), $keep->getId(), $kind($keep), $keep->getCreated(),
                    $o->getId(), $kind($o), $o->getCreated(), $ncUidByGid[$o->getId()] ?? '', 'not created on a burst day']);
                $count($userId, 'review');
            }
            continue;
        }

        usort($copies, static fn ($a, $b) => $rank($a) <=> $rank($b));
        $category = 'google_duplicate';
        $note = '';
        if ($originals !== []) {
            usort($originals, static fn ($a, $b) => $rank($a) <=> $rank($b));
            $keep = $originals[0];
            foreach (array_slice($originals, 1) as $o) {
                fputcsv($csv, ['google_duplicate', 'review', $userId, $ncCal, $keep->getSummary(), $startOf($keep), $keep->getId(), $kind($keep), $keep->getCreated(),
                    $o->getId(), $kind($o), $o->getCreated(), $ncUidByGid[$o->getId()] ?? '', 'second original, not a burst-day copy']);
                $count($userId, 'review');
            }
            $targets = $copies;
        } else {
            $ncBorn = array_values(array_filter($copies, static fn ($e) => isset($ncUidByGid[$e->getId()]) && !$reimportedCopy($e)));
            if ($ncBorn !== []) {
                $keep = $ncBorn[0];
                $note = 'kept copy is linked to an NC-born event';
            } else {
                // The real event is there the same day, exactly 1 or 2 hours away (the
                // UTC vs CET/CEST signature of the old time-zone bugs): every copy goes.
                $copyTs = $copies[0]->getStart()->getDateTime() !== null ? (new DateTimeImmutable($copies[0]->getStart()->getDateTime()))->getTimestamp() : null;
                $sameDay = array_values(array_filter(
                    $originalsByDay[mb_strtolower(trim((string)$copies[0]->getSummary())) . '|' . substr($startOf($copies[0]), 0, 10)] ?? [],
                    static fn (Event $o) => $copyTs !== null && $o->getStart()->getDateTime() !== null
                        && in_array(abs($copyTs - (new DateTimeImmutable($o->getStart()->getDateTime()))->getTimestamp()), [3600, 7200], true)
                ));
                if ($sameDay !== []) {
                    usort($sameDay, static fn ($a, $b) => $rank($a) <=> $rank($b));
                    $category = 'shifted_copy';
                    $keep = $sameDay[0];
                    $note = 'original at ' . $startOf($keep);
                    foreach ($copies as $t) {
                        fputcsv($csv, [$category, 'delete_google', $userId, $ncCal, $keep->getSummary(), $startOf($t), $keep->getId(), $kind($keep), $keep->getCreated(),
                            $t->getId(), $kind($t), $t->getCreated(), $ncUidByGid[$t->getId()] ?? '', $note]);
                        $plan[] = ['type' => 'google', 'email' => $email, 'gCal' => $gCal, 'id' => $t->getId()];
                        $count($userId, 'delete_shifted');
                        $count($userId, 'deleted_by_summary', (string)$keep->getSummary());
                    }
                    continue;
                }
                $category = 'orphan_copies';
                $keep = $copies[0];
                $note = 'no original left on Google (moved or deleted)';
                if ($purgeOrphans) {
                    $plan[] = ['type' => 'google', 'email' => $email, 'gCal' => $gCal, 'id' => $keep->getId()];
                    $count($userId, 'delete_orphan_kept');
                } else {
                    $count($userId, 'orphan_kept');
                }
                $count($userId, 'orphan_by_summary', (string)$keep->getSummary());
                fputcsv($csv, [$category, $purgeOrphans ? 'delete_google' : 'keep', $userId, $ncCal, $keep->getSummary(), $startOf($keep), '', '', '',
                    $keep->getId(), $kind($keep), $keep->getCreated(), $ncUidByGid[$keep->getId()] ?? '', $note]);
            }
            $targets = array_values(array_filter($copies, static fn ($e) => $e->getId() !== $keep->getId()));
        }

        foreach ($targets as $t) {
            fputcsv($csv, [$category, 'delete_google', $userId, $ncCal, $keep->getSummary(), $startOf($keep), $keep->getId(), $kind($keep), $keep->getCreated(),
                $t->getId(), $kind($t), $t->getCreated(), $ncUidByGid[$t->getId()] ?? '', $note]);
            $plan[] = ['type' => 'google', 'email' => $email, 'gCal' => $gCal, 'id' => $t->getId()];
            $count($userId, $category === 'orphan_copies' ? 'delete_orphan_extra' : 'delete_dup');
            $count($userId, 'deleted_by_summary', (string)$keep->getSummary());
        }
    }

    // Stale NC objects imported from series instances that are gone on Google.
    foreach ($ncUidByGid as $gid => $ncUid) {
        if (isset($live[$gid]) || !preg_match('/_\d{8}(T\d{6}Z)?$/', $gid) || !str_starts_with($ncUid, GOOGLE_PREFIX)) {
            continue;
        }
        try {
            $status = $cs->events->get($gCal, $gid)->getStatus();
        } catch (\Google\Service\Exception $ex) {
            $status = in_array($ex->getCode(), [404, 410], true) ? 'gone' : 'error ' . $ex->getCode();
        }
        if ($status !== 'cancelled' && $status !== 'gone') {
            continue;
        }
        fputcsv($csv, ['stale_nc_instance', 'delete_nc', $userId, $ncCal, '', '', '', '', '', $gid, '', '', $ncUid, "Google status: $status"]);
        $count($userId, 'delete_nc');
        $plan[] = ['type' => 'nc', 'ncCal' => $ncCal, 'uid' => $ncUid, 'gCal' => $gCal, 'gid' => $gid];
    }
}
fclose($csv);

// ---------------------------------------------------------------- report
$top = static function (array $m, int $n = 8): string {
    arsort($m);
    return implode(', ', array_map(static fn ($k, $v) => "\"$k\"=$v", array_slice(array_keys($m), 0, $n), array_slice($m, 0, $n)));
};
echo "\nCSV: $out\n";
foreach ($stats as $user => $s) {
    echo "\nUser $user\n";
    echo "  Burst days (app copies)           : " . (implode(', ', $s['burst_days'] ?? []) ?: 'none') . "\n";
    echo "  Copies of an existing original    : " . ($s['delete_dup'] ?? 0) . " to delete\n";
    echo "  Time-shifted copies (all deleted) : " . ($s['delete_shifted'] ?? 0) . "\n";
    echo "  Orphan copies (no original left)  : " . ($s['delete_orphan_extra'] ?? 0) . " extra copies to delete, "
        . ($purgeOrphans ? ($s['delete_orphan_kept'] ?? 0) . " last copies ALSO deleted (--purge-orphans)" : ($s['orphan_kept'] ?? 0) . " last copies kept (use --purge-orphans to delete them)") . "\n";
    if (!empty($s['orphan_by_summary'])) {
        echo "    orphan groups by summary        : " . $top($s['orphan_by_summary']) . "\n";
    }
    echo "  Duplicates left for review        : " . ($s['review'] ?? 0) . "\n";
    echo "  Stale NC objects to delete        : " . ($s['delete_nc'] ?? 0) . "\n";
    if (!empty($s['deleted_by_summary'])) {
        echo "  Deletions by summary              : " . $top($s['deleted_by_summary']) . "\n";
    }
}
echo "\nPlanned deletions: " . count($plan) . "\n";

if (!$apply) {
    echo "Dry run: nothing changed. To apply the same plan add: --apply --expect=" . count($plan) . "\n";
    exit(0);
}
if ($expect !== count($plan)) {
    fwrite(STDERR, "Plan has " . count($plan) . " deletions, --expect says $expect: aborting, nothing changed.\n");
    exit(1);
}

// ---------------------------------------------------------------- apply
$done = 0;
$failed = 0;
$services = [];
foreach ($plan as $p) {
    try {
        if ($p['type'] === 'google') {
            try {
                // One client per account: a new client per call leaks curl handles and
                // ends in "getaddrinfo() thread failed to start" after a few hundred calls.
                $services[$p['email']] ??= new Calendar($gService->createClientForUser($p['email']));
                // Stay under the per-user write quota; back off on rate-limit errors.
                usleep(250000);
                for ($attempt = 0; ; $attempt++) {
                    try {
                        $services[$p['email']]->events->delete($p['gCal'], $p['id']);
                        break;
                    } catch (\Google\Service\Exception $e) {
                        $rateLimited = $e->getCode() === 429
                            || ($e->getCode() === 403 && str_contains($e->getMessage(), 'ateLimitExceeded'));
                        if (!$rateLimited || $attempt >= 6) {
                            throw $e;
                        }
                        sleep(2 ** $attempt);
                    }
                }
            } catch (\Google\Service\Exception $e) {
                if (!in_array($e->getCode(), [404, 410], true)) {
                    throw $e;
                }
            }
        } else {
            $calId = (int)$p['ncCal'];
            $uq = $db->getQueryBuilder();
            $uq->select('uri')->from('calendarobjects')
                ->where($uq->expr()->eq('calendarid', $uq->createNamedParameter($calId, IQueryBuilder::PARAM_INT)))
                ->andWhere($uq->expr()->eq('uid', $uq->createNamedParameter($p['uid'])))
                ->andWhere($uq->expr()->isNull('deleted_at'));
            $uri = $uq->executeQuery()->fetchOne();
            if ($uri !== false) {
                $calDav->deleteCalendarObject($calId, (string)$uri);
            }
            $dq = $db->getQueryBuilder();
            $dq->delete('neura_gcal_event_mapping')
                ->where($dq->expr()->eq('google_calendar_id', $dq->createNamedParameter($p['gCal'])))
                ->andWhere($dq->expr()->eq('google_event_id', $dq->createNamedParameter($p['gid'])))
                ->executeStatement();
        }
        $done++;
        if ($done % 100 === 0) {
            echo "  ... $done deleted\n";
        }
    } catch (\Throwable $e) {
        $failed++;
        fwrite(STDERR, "Failed: " . json_encode($p) . ' ' . $e->getMessage() . "\n");
    }
}
echo "Applied: $done deleted, $failed failed.\n";
