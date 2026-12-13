<?php

namespace LinkRobins\Birdseye\Stats;

use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\Paths;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository as Cache;
use LinkRobins\Birdseye\Buffer\BufferedEvent;
use LinkRobins\Birdseye\Rollup\Rollup;

/**
 * Assembles the dashboard payload from local rollup rows — the same block
 * shape the old Tinybird siteBlock produced, so the dashboard component
 * renders one well-known structure. Everything here reads the forum's OWN
 * database; nothing leaves the server.
 *
 * The forum-health blocks (today, new members, unanswered, tags) read the
 * live tables rather than rollups, which is the point: Birdseye should feel
 * like a forum tool, not a generic pageview counter.
 */
class StatsBuilder
{
    /** Scalar metrics summed per day into totals. */
    protected const SCALARS = [
        'visitors', 'pageviews', 'sessions', 'bounce_sessions',
        'session_seconds', 'posts', 'registrations',
    ];

    /** List metrics → payload key + row cap. Countries run 50 deep for the map. */
    protected const LISTS = [
        'page' => ['pages', 8],
        'discussion' => ['discussions', 8],
        'source' => ['sources', 8],
        'device' => ['devices', 8],
        'country' => ['locations', 50],
        'search' => ['searches', 8],
    ];

    /** Days shown on the new-members card, newest first. */
    protected const MEMBER_DAYS = 8;

    /** Users per scan chunk; MEMBER_CAP bounds the whole scan. */
    protected const MEMBER_CHUNK = 2000;
    protected const MEMBER_CAP = 20000;

    public function __construct(
        protected ExtensionManager $extensions,
        protected SettingsRepositoryInterface $settings,
        protected Paths $paths,
        protected Cache $cache
    ) {
    }

    /**
     * @param array{string, string}|null $custom Inclusive UTC dates.
     * @return array{ranges: array<string, mixed>, today: array<string, int>, unanswered: array<int, mixed>, country_lookup: ?string, country_error: ?string, country_credit: bool, sync_behind: ?string, scheduler_running: bool}
     */
    public function build(User $actor, ?array $custom = null): array
    {
        [$months, $years] = $this->calendar();
        [$status, $reader] = GeoDatabase::open($this->settings, $this->fallback());
        $lookup = $this->countryLookup($status, $reader !== null);

        $today = new \DateTimeImmutable('today UTC');
        $yesterday = $today->modify('-1 day')->format('Y-m-d');
        $ranges = [];

        foreach ([7, 30] as $days) {
            $from = $today->modify("-{$days} days")->format('Y-m-d');
            $ranges[$days.'d'] = $this->range($from, $yesterday, $actor);

            if ($custom === [$from, $yesterday]) {
                $ranges['custom'] = $ranges[$days.'d'];
            }
        }

        if ($custom !== null && ! isset($ranges['custom'])) {
            $ranges['custom'] = $this->range($custom[0], $custom[1], $actor);
        }

        return [
            'ranges' => $ranges,
            'months' => $months,
            'years' => $years,
            'today' => $this->today(),
            'unanswered' => $this->unanswered($actor),
            'country_lookup' => $lookup,
            // The reason the last download failed, word for word, to go with
            // the 'download_failed' explanation.
            'country_error' => $lookup === 'download_failed' ? (string) $this->settings->get(CountryDownload::ERROR) : null,
            // DB-IP's licence asks for a credit wherever its data is shown.
            'country_credit' => $reader !== null && GeoDatabase::isDbIp($reader),
            'sync_behind' => $this->syncBehind(),
            'scheduler_running' => $this->schedulerRunning(),
        ];
    }

    /**
     * Whether visitor countries can be resolved at all, for the dashboard to
     * say so instead of drawing a world of zeroes.
     *
     * Country comes from a trusted proxy header at capture time, or failing
     * that from a local MaxMind database. A forum with neither collects no
     * country for anybody, and the map and Countries card then look exactly
     * like "nobody visited". That is indistinguishable from a real outage to
     * the operator: two of them reported the zeroed map as a bug after the
     * hosted service, which used to resolve countries centrally, was retired
     * in 2.3.0.
     *
     * Returns null when countries can be resolved, and otherwise a reason:
     *
     * - a GeoDatabase status (missing, compressed, ...) whenever a database
     *   path is set but cannot be used. That is a definite misconfiguration,
     *   so it is reported whatever the traffic.
     * - 'prefix_off' when the database is fine but the anonymized IP prefix
     *   it needs is not being kept, so it is never consulted.
     * - 'download_failed' when the automatic database download has failed
     *   and there is no earlier copy to fall back on.
     * - 'download_pending' when it is turned on but has not run yet, which
     *   usually means the scheduler is not running.
     * - 'unconfigured' when neither a database nor a header is in use.
     *
     * Apart from a broken path, these are only said when no recent event
     * carries a country, since a header supplying countries makes them
     * beside the point; and all but a failed download also need the buffer
     * to hold events at all, so a quiet forum is not told its setup is
     * broken.
     */
    protected function countryLookup(string $status, bool $usable): ?string
    {
        if ($status !== GeoDatabase::OK && $status !== GeoDatabase::UNSET) {
            return $status;
        }

        $seen = BufferedEvent::query()
            ->whereNotNull('country')
            ->where('country', '!=', '')
            ->exists();

        if ($seen) {
            return null;
        }

        $prefix = (bool) $this->settings->get('linkrobins-birdseye.geo_ip_prefix', true);
        $downloading = ! $usable && $prefix && $this->fallback() !== null;

        if ($downloading && (string) $this->settings->get(CountryDownload::ERROR) !== '') {
            return 'download_failed';
        }

        if (! BufferedEvent::query()->exists()) {
            return null;
        }

        if ($usable || $this->fallback() !== null) {
            if (! $prefix) {
                return 'prefix_off';
            }

            return $usable ? null : 'download_pending';
        }

        return 'unconfigured';
    }

    protected function fallback(): ?string
    {
        return CountryDownload::fallback($this->settings, $this->paths);
    }

    /** Months shown in the by-month table; years are uncapped. */
    protected const MONTHS_CAP = 24;

    /** How long after a day ends the hourly sync may take before it counts as missed. */
    protected const SYNC_GRACE = 2 * 3600;

    /**
     * The oldest day still waiting to be summarised, once the hourly sync has
     * had time to take it, and otherwise null.
     *
     * The sync always consumes the oldest complete UTC day first, so a day
     * left in the buffer this long after it ended means the sync is not
     * running: usually a scheduler with no cron job behind it, sometimes a
     * sync that fails every time. Either way the charts stop at the day
     * before while today's numbers, read straight from the buffer, carry on,
     * which looks like Birdseye forgetting (discuss.flarum.org d/39605/98).
     */
    protected function syncBehind(): ?string
    {
        $oldest = BufferedEvent::query()->min('occurred_at');

        if ($oldest === null) {
            return null;
        }

        $day = substr((string) $oldest, 0, 10);
        $due = strtotime("{$day} 00:00:00 UTC") + 86400 + self::SYNC_GRACE;

        return time() >= $due ? $day : null;
    }

    /**
     * Whether Flarum's scheduler has run in the last five minutes, read the
     * same way core's own status line does (`php flarum info`, the admin
     * dashboard), so the two never disagree. With the scheduler running, a
     * missed day means the sync itself is failing.
     */
    protected function schedulerRunning(): bool
    {
        $last = $this->cache->get('flarum:schedule:last_run');

        return $last !== null && strtotime((string) $last) > time() - 300;
    }

    /**
     * Calendar summaries: the full rollup history folded into per-month and
     * per-year rows, so the numbers stop reading as one endlessly growing
     * total (requested in d/39605/60). Grouping happens here rather than in
     * SQL so the same code runs on MySQL, MariaDB, PostgreSQL and SQLite.
     *
     * "Visits" is the sum of each day's unique visitors, same as the range
     * tiles: someone returning across several days counts once per day. True
     * monthly uniques would need visitor hashes kept for a month, and the
     * hashes are deliberately discarded with the daily buffer.
     *
     * The bucket containing today is flagged partial, so the UI can say the
     * month is still accumulating rather than showing a small number that
     * looks like a collapse.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>}
     */
    protected function calendar(): array
    {
        $rows = Rollup::query()
            ->where('key', '')
            ->whereIn('metric', self::SCALARS)
            ->where('date', '<=', gmdate('Y-m-d', strtotime('-1 day')))
            ->toBase()
            ->get(['date', 'metric', 'value']);

        $byMonth = [];
        $byYear = [];

        foreach ($rows as $row) {
            $date = substr((string) $row->date, 0, 10);
            $month = substr($date, 0, 7);
            $year = substr($date, 0, 4);

            $byMonth[$month][$row->metric] = ($byMonth[$month][$row->metric] ?? 0) + (int) $row->value;
            $byYear[$year][$row->metric] = ($byYear[$year][$row->metric] ?? 0) + (int) $row->value;
        }

        krsort($byMonth);
        krsort($byYear);

        $fold = function (array $groups, string $currentBucket, string $key): array {
            $out = [];

            foreach ($groups as $bucket => $t) {
                $t += array_fill_keys(self::SCALARS, 0);

                $out[] = [
                    $key => (string) $bucket,
                    'visits' => $t['visitors'],
                    'pageviews' => $t['pageviews'],
                    'bounce_rate' => $t['sessions'] > 0
                        ? round($t['bounce_sessions'] / $t['sessions'], 4)
                        : null,
                    'avg_session_sec' => $t['sessions'] > 0
                        ? (int) round($t['session_seconds'] / $t['sessions'])
                        : null,
                    'posts' => $t['posts'],
                    'registrations' => $t['registrations'],
                    'partial' => $bucket === $currentBucket,
                ];
            }

            return $out;
        };

        return [
            array_slice($fold($byMonth, gmdate('Y-m'), 'month'), 0, self::MONTHS_CAP),
            $fold($byYear, gmdate('Y'), 'year'),
        ];
    }

    /** @return array<string, mixed> */
    protected function range(string $from, string $to, User $actor): array
    {
        // Read the bounded daily rollups once. Aggregate keys in PHP so a
        // case-insensitive database collation cannot merge distinct paths.
        $rows = Rollup::query()->whereBetween('date', [$from, $to])->toBase()
            ->select('date', 'metric', 'key', 'value')->cursor();

        $daily = [];
        $totals = array_fill_keys(self::SCALARS, 0);
        $lists = array_fill_keys(array_keys(self::LISTS), []);

        foreach ($rows as $row) {
            if ($row->key !== '' && isset($lists[$row->metric])) {
                $lists[$row->metric][$row->key] = ($lists[$row->metric][$row->key] ?? 0) + (int) $row->value;
            }

            if ($row->key !== '' || !isset($totals[$row->metric])) {
                continue;
            }

            $day = substr((string) $row->date, 0, 10);
            $daily[$day][$row->metric] = (int) $row->value;
            $totals[$row->metric] += (int) $row->value;
        }

        $timeseries = [];
        $end = strtotime($to.' UTC');

        for ($d = strtotime($from.' UTC'); $d <= $end; $d += 86400) {
            $day = gmdate('Y-m-d', $d);
            $timeseries[] = [
                'date' => $day,
                'visits' => $daily[$day]['visitors'] ?? 0,
                'pageviews' => $daily[$day]['pageviews'] ?? 0,
                'posts' => $daily[$day]['posts'] ?? 0,
                'registrations' => $daily[$day]['registrations'] ?? 0,
            ];
        }

        $block = [
            'totals' => [
                'visits' => $totals['visitors'],
                'pageviews' => $totals['pageviews'],
                // null (not 0) when sessions were never computed — the
                // unkeyed tier — so the UI can show "—" honestly.
                'bounce_rate' => $totals['sessions'] > 0
                    ? round($totals['bounce_sessions'] / $totals['sessions'], 4)
                    : null,
                'avg_session_sec' => $totals['sessions'] > 0
                    ? (int) round($totals['session_seconds'] / $totals['sessions'])
                    : null,
                'posts' => $totals['posts'],
                'registrations' => $totals['registrations'],
            ],
            'timeseries' => $timeseries,
        ];

        foreach (self::LISTS as $metric => [$key, $cap]) {
            arsort($lists[$metric]);
            $ranked = $metric === 'page' ? $lists[$metric] : array_slice($lists[$metric], 0, $cap, true);
            $block[$key] = [];

            foreach ($ranked as $label => $visits) {
                $block[$key][] = $this->listRow($metric, (string) $label, $visits);
            }

            if ($metric === 'page') {
                $block['allPages'] = $block[$key];
                $block[$key] = array_slice($block[$key], 0, $cap);
            }
        }

        $block['discussions'] = $this->titleDiscussions($block['discussions'], $actor);
        // null (not []) when the tags extension isn't installed, so the
        // frontend can drop the card instead of showing an empty one.
        $block['tags'] = $this->tagViews($lists['discussion']);
        $block['new_members'] = $this->newMembers($from, $to);

        return $block;
    }

    /**
     * One breakdown row, with a forum-relative link to the content it counts
     * where one exists so the dashboard can offer a click-through. Pages are
     * already a path; searches rebuild the query URL. Sources/devices/
     * countries have nowhere meaningful to go, so they stay plain.
     *
     * @return array{label: string, visits: int, url?: string}
     */
    protected function listRow(string $metric, string $label, int $visits): array
    {
        $row = ['label' => $label, 'visits' => $visits];

        $url = match ($metric) {
            // A page key is a captured request path. Only offer it as a link
            // when it's a plain same-origin absolute path — never a protocol-
            // relative "//host" (the frontend refuses those too, belt and
            // braces). Empty means the forum root.
            'page' => $label === '' ? '/' : (preg_match('#^/(?:[^/].*)?$#', $label) ? $label : null),
            'search' => '/?q=' . rawurlencode($label),
            default => null,
        };

        if ($url !== null) {
            $row['url'] = $url;
        }

        return $row;
    }

    /**
     * Today's raw counts straight from the capture buffer. Rollups only
     * exist for finished days; this closes the freshness gap without
     * touching the one-complete-day-per-push contract. Counts are exact for
     * pageviews/posts/registrations; "visitors" is distinct hashes today,
     * which matches what the rollup will say when the day closes.
     *
     * @return array{visits: int, pageviews: int, posts: int, registrations: int}
     */
    protected function today(): array
    {
        $start = gmdate('Y-m-d 00:00:00');

        $base = fn () => BufferedEvent::query()->where('occurred_at', '>=', $start);

        return [
            // count(distinct visitor) skips NULLs on every driver, which is
            // what we want — post/register rows carry no visitor hash.
            'visits' => $base()->where('type', BufferedEvent::TYPE_VIEW)->distinct()->count('visitor'),
            'pageviews' => $base()->where('type', BufferedEvent::TYPE_VIEW)->count(),
            'posts' => $base()->where('type', BufferedEvent::TYPE_POST)->count(),
            'registrations' => $base()->where('type', BufferedEvent::TYPE_REGISTER)->count(),
        ];
    }

    /**
     * How many people became members on each day of the range — counted on
     * the day they actually registered, not on a bucket boundary
     * (discuss.flarum.org d/39605/36).
     *
     * "New member" is Flarum's Member group, which core grants off
     * `is_email_confirmed` (see User::permissions()) — there are no
     * group_user rows to join against (d/39605/37). Accounts that never
     * confirmed are not members; they're counted raw by the Signups tile.
     *
     * Read from the forum's own users table, no capture involved.
     *
     * @return array<int, array{label: string, visits: int}>
     */
    protected function newMembers(string $from, string $to): array
    {
        $days = [];

        // Chunked so a mass-signup forum can't balloon PHP memory. The cap
        // bounds pathological forums; days beyond it are sampled (rows arrive
        // id-ordered ≈ join-ordered), not silently wrong.
        $processed = 0;

        User::query()
            ->whereBetween('joined_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->select('id', 'joined_at', 'is_email_confirmed')
            ->chunkById(self::MEMBER_CHUNK, function ($users) use (&$days, &$processed) {
                foreach ($users as $user) {
                    // Read the flag through the model cast, so MySQL's
                    // tinyint and Postgres' boolean both land as a PHP bool.
                    if (!$user->is_email_confirmed) {
                        continue;
                    }

                    // The raw column string (not the cast) so the date is
                    // byte-identical to what the database stores — UTC.
                    $day = substr((string) $user->getRawOriginal('joined_at'), 0, 10);

                    $days[$day] = ($days[$day] ?? 0) + 1;
                }

                $processed += $users->count();

                return $processed < self::MEMBER_CAP;
            });

        // Newest day first, then the same row cap the other cards use.
        krsort($days);
        $days = array_slice($days, 0, self::MEMBER_DAYS, true);

        return array_map(
            fn ($day, $count) => ['label' => $day, 'visits' => $count],
            array_keys($days),
            array_values($days)
        );
    }

    /**
     * Read-to-reply gaps: discussions people viewed this week that nobody
     * replied to in the same window — ranked by views, so the top row is
     * the loudest unanswered question on the forum. Titles are resolved
     * through the viewer's visibility scope like everywhere else.
     *
     * @return array<int, array{label: string, visits: int}>
     */
    protected function unanswered(User $actor): array
    {
        $to = gmdate('Y-m-d', strtotime('-1 day'));
        $from = gmdate('Y-m-d', strtotime('-7 days'));

        $views = [];

        $rows = Rollup::query()
            ->where('metric', 'discussion')
            ->whereBetween('date', [$from, $to])
            ->get();

        foreach ($rows as $row) {
            $views[(int) $row->key] = ($views[(int) $row->key] ?? 0) + $row->value;
        }

        arsort($views);
        // Candidates are the 50 most-viewed; enough that the top 8 gaps are
        // exact while whereIn stays bounded.
        $views = array_slice($views, 0, 50, true);

        if ($views === []) {
            return [];
        }

        // type=comment excludes event posts (renames, tag changes) — those
        // are not replies; number>1 excludes the opening post itself.
        $replied = Post::query()
            ->whereIn('discussion_id', array_keys($views))
            ->where('created_at', '>=', $from . ' 00:00:00')
            ->where('type', 'comment')
            ->where('number', '>', 1)
            ->distinct()
            ->pluck('discussion_id')
            ->all();

        $gaps = array_diff_key($views, array_flip(array_map('intval', $replied)));
        $gaps = array_slice($gaps, 0, 8, true);

        if ($gaps === []) {
            return [];
        }

        $titles = Discussion::query()
            ->whereVisibleTo($actor)
            ->whereIn('id', array_keys($gaps))
            ->pluck('title', 'id');

        $out = [];

        foreach ($gaps as $id => $visits) {
            // Invisible-to-viewer (or deleted) discussions drop out rather
            // than leak a title or show an unactionable "#id" row.
            if (isset($titles[$id])) {
                $out[] = ['label' => (string) $titles[$id], 'visits' => $visits, 'url' => '/d/' . (int) $id];
            }
        }

        return $out;
    }

    /**
     * View counts aggregated by tag, from the discussion rollups joined to
     * the tags tables locally. Soft dependency: returns null (card hidden)
     * unless the tags extension is enabled. Restricted tags are excluded
     * for every viewer — a permission-holding member must not learn a staff
     * area's name from an analytics card.
     *
     * @param array<int|string, int> $discussionSums top views-per-discussion map for the range
     * @return array<int, array{label: string, visits: int}>|null
     */
    protected function tagViews(array $discussionSums): ?array
    {
        if (!$this->extensions->isEnabled('flarum-tags')) {
            return null;
        }

        if ($discussionSums === []) {
            return [];
        }

        // Bound the whereIn: the 500 most-viewed discussions carry virtually
        // all the signal a top-8 tag ranking needs.
        $ids = array_slice(array_keys($discussionSums), 0, 500);

        // Through the Discussion builder (not the raw connection) so table
        // prefixing and connection handling stay Eloquent's problem; no
        // flarum/tags class is referenced, keeping the dependency soft.
        // toBase() because these joined rows aren't Discussion models —
        // they're (discussion_id, tag name, tag slug) tuples.
        $rows = Discussion::query()
            ->join('discussion_tag', 'discussion_tag.discussion_id', '=', 'discussions.id')
            ->join('tags', 'tags.id', '=', 'discussion_tag.tag_id')
            ->whereIn('discussion_tag.discussion_id', $ids)
            ->where('tags.is_restricted', false)
            ->toBase()
            ->get(['discussion_tag.discussion_id', 'tags.name', 'tags.slug']);

        $sums = [];
        $slugs = [];

        foreach ($rows as $row) {
            $views = $discussionSums[$row->discussion_id] ?? $discussionSums[(string) $row->discussion_id] ?? 0;
            $sums[$row->name] = ($sums[$row->name] ?? 0) + $views;
            $slugs[$row->name] = $row->slug;
        }

        arsort($sums);
        $sums = array_slice($sums, 0, 8, true);

        return array_map(function ($label, $visits) use ($slugs) {
            $row = ['label' => (string) $label, 'visits' => $visits];

            if (!empty($slugs[$label])) {
                $row['url'] = '/t/' . $slugs[$label];
            }

            return $row;
        }, array_keys($sums), array_values($sums));
    }

    /**
     * Discussion rollup keys are ids; resolve titles locally at render time
     * (the processor never needs to know titles), scoped to what the viewer
     * may see — the dashboard can be granted to non-admin groups now, and a
     * private tag's discussion titles must not leak through a stats card.
     * Invisible and deleted discussions keep their id as the label.
     *
     * @param array<int, array{label: string, visits: int}> $rows
     * @return array<int, array{label: string, visits: int}>
     */
    protected function titleDiscussions(array $rows, User $actor): array
    {
        if ($rows === []) {
            return $rows;
        }

        $titles = Discussion::query()
            ->whereVisibleTo($actor)
            ->whereIn('id', array_map(fn ($r) => (int) $r['label'], $rows))
            ->pluck('title', 'id');

        return array_map(function ($r) use ($titles) {
            $id = (int) $r['label'];
            $row = [
                'label' => (string) ($titles[$id] ?? "#{$r['label']}"),
                'visits' => $r['visits'],
            ];

            // Only link discussions the viewer may actually open; the "#id"
            // fallback for hidden/deleted rows stays unlinked.
            if (isset($titles[$id])) {
                $row['url'] = '/d/' . $id;
            }

            return $row;
        }, $rows);
    }
}
