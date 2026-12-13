<?php

namespace LinkRobins\Birdseye\Api;

use Flarum\Http\RequestUtil;
use Illuminate\Contracts\Cache\Repository as Cache;
use Laminas\Diactoros\Response\JsonResponse;
use LinkRobins\Birdseye\Permissions;
use LinkRobins\Birdseye\Stats\StatsBuilder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * GET /api/birdseye/stats — the dashboard's data source. Admins always pass;
 * other groups only via the viewStats permission (exposing traffic stats to
 * members is the forum operator's opt-in). Guests get 401, not 403.
 */
class StatsHandler implements RequestHandlerInterface
{
    public function __construct(
        protected StatsBuilder $stats,
        protected Cache $cache
    ) {
    }

    /** How long a computed payload is reused, in seconds. */
    public const CACHE_TTL = 60;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();
        $actor->assertPermission($actor->hasPermission(Permissions::VIEW_STATS));

        // The actor scopes what titles the payload may name (discussions,
        // restricted-tag filtering) — see StatsBuilder.
        // The payload is built from the actor's view, so it is cached per
        // actor and per query string; a repeat request inside the window reads
        // the stored copy instead of re-running the aggregate queries.
        $key = 'linkrobins-birdseye.stats.' . $actor->id . '.' . md5(http_build_query($request->getQueryParams()));

        $payload = $this->cache->remember(
            $key,
            self::CACHE_TTL,
            fn () => $this->stats->build($actor)
        );

        return new JsonResponse($payload);
    }
}
