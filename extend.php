<?php

use Flarum\Api\Resource\ForumResource;
use Flarum\Extend;
use Flarum\Post\Event\Posted;
use Flarum\User\Event\Registered;
use LinkRobins\Birdseye\Api\ForumFields;
use LinkRobins\Birdseye\Api\StatsHandler;
use LinkRobins\Birdseye\Api\StatsThrottle;
use LinkRobins\Birdseye\Api\WorldMapHandler;
use LinkRobins\Birdseye\Capture\ApiCaptureMiddleware;
use LinkRobins\Birdseye\Capture\ForumCaptureMiddleware;
use LinkRobins\Birdseye\Console\CountryDatabaseCommand;
use LinkRobins\Birdseye\Console\DigestCommand;
use LinkRobins\Birdseye\Console\SyncCommand;
use LinkRobins\Birdseye\Listener\RecordPosted;
use LinkRobins\Birdseye\Listener\RecordRegistered;

// The forum field telling the frontend whether to offer the Analytics entry.
// It fails closed inside ForumFields: this ships on every forum response, so
// anything thrown while reading the permission has to read as "no" rather than
// 500 the boot payload.
$forumField = (new Extend\ApiResource(ForumResource::class))->fields(ForumFields::class);

return [
    (new Extend\Frontend('admin'))
        ->js(__DIR__ . '/js/dist/admin.js')
        ->css(__DIR__ . '/less/admin.less'),

    // Forum side: an Analytics entry in the session menu opening the same
    // dashboard in a modal, for groups granted the viewStats permission.
    (new Extend\Frontend('forum'))
        ->js(__DIR__ . '/js/dist/forum.js')
        // The Analytics modal's lazily loaded chunk. Without this it is never
        // published and the session-menu entry opens nothing.
        ->jsDirectory(__DIR__ . '/js/dist/forum')
        ->css(__DIR__ . '/less/forum.less'),

    // Tells the forum frontend whether to offer that entry (fail-closed).
    // A 2.0 resource field or a 1.8 serializer attribute; see $forumField above.
    $forumField,

    // Dashboard data + the bundled world-map asset. Both gated on the
    // viewStats permission (admins always pass).
    (new Extend\Routes('api'))
        ->get('/birdseye/stats', 'birdseye.stats', StatsHandler::class)
        ->get('/birdseye/world-map', 'birdseye.world-map', WorldMapHandler::class),

    // A per-address request budget for the stats endpoint.
    (new Extend\ThrottleApi())
        ->set('linkrobins-birdseye-stats', StatsThrottle::class),

    new Extend\Locales(__DIR__ . '/locale'),

    // Email views for the weekly digest (HTML + plain multipart, rendered
    // through core's branded x-mail layout so it matches the forum's other
    // emails — issue: the digest used to go out as bare mailer->raw text).
    (new Extend\View())->namespace('linkrobins-birdseye', __DIR__ . '/views'),

    // Capture: 'forum' sees full page loads, 'api' sees the SPA's JSON:API
    // navigation (discussion show, search). Distinct classes per stack —
    // internal ApiClient subrequests inherit the parent's headers, so the
    // stack + path prefix are the only reliable discriminators (see
    // CaptureMiddleware). Capture is best-effort by contract — it must
    // never break a request.
    (new Extend\Middleware('forum'))->add(ForumCaptureMiddleware::class),
    (new Extend\Middleware('api'))->add(ApiCaptureMiddleware::class),

    (new Extend\Event())
        ->listen(Posted::class, RecordPosted::class)
        ->listen(Registered::class, RecordRegistered::class),

    (new Extend\Console())
        ->command(SyncCommand::class)
        // onOneServer + withoutOverlapping need a shared cache on multi-node
        // installs; the command is idempotent either way.
        ->schedule(SyncCommand::class, function ($event) {
            $event->hourly()->onOneServer()->withoutOverlapping();
        })
        ->command(DigestCommand::class)
        // Monday morning UTC; the command's own sent-marker makes a second
        // firing (or a multi-node race) a no-op.
        ->schedule(DigestCommand::class, function ($event) {
            $event->weeklyOn(1, '7:30')->onOneServer()->withoutOverlapping();
        })
        ->command(CountryDatabaseCommand::class)
        // Hourly, but nearly every run just checks whether a new monthly
        // edition is due; the download itself happens about once a month.
        ->schedule(CountryDatabaseCommand::class, function ($event) {
            $event->hourly()->onOneServer()->withoutOverlapping();
        }),

    (new Extend\Settings())
        // Kill-switch: collection can be paused without disabling the
        // extension (existing rollups keep rendering).
        ->default('linkrobins-birdseye.collect', true)
        // Optional path to a MaxMind country database (e.g. GeoLite2-Country
        // .mmdb) for resolving visitor country when no trusted proxy supplies
        // a country header. Downloaded by the admin under their own MaxMind
        // account; everything is looked up locally.
        ->default('linkrobins-birdseye.geoip_db_path', '')
        // With no path set, Birdseye downloads DB-IP's free country database
        // into storage/ once a month instead (CountryDownload). Only the
        // file is fetched; no visitor data leaves the server.
        ->default('linkrobins-birdseye.geoip_auto_download', true)
        // Monday email to admins summarizing last week's rollups. Local
        // only; skips silently when the week has no data.
        ->default('linkrobins-birdseye.weekly_digest', true)
        // Store an anonymized IP prefix (/24 v4, /48 v6) in the 72h buffer so
        // the processor can resolve visitor country when the forum is not
        // behind a proxy that supplies a country header. Prefix is discarded
        // with the buffer row; full IPs are never written anywhere.
        ->default('linkrobins-birdseye.geo_ip_prefix', true)
        // Which trusted-proxy header carries the visitor's country code.
        // Defaults to Cloudflare's. The header is trusted as-is (any client
        // NOT behind such a proxy can forge it), so operators without one
        // should blank this and rely on geo_ip_prefix instead.
        ->default('linkrobins-birdseye.country_header', 'CF-IPCountry'),
];
