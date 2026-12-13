<?php

namespace LinkRobins\Birdseye\Api;

use Illuminate\Contracts\Cache\Repository;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A request budget per client address for the stats endpoint. The dashboard
 * loads it once per open, so thirty a minute is far above normal use; anyone
 * past it gets Flarum's usual 429.
 *
 * Returns true to throttle and null otherwise, never false: false would also
 * switch off Flarum's own throttlers.
 */
class StatsThrottle
{
    public const LIMIT = 30;
    public const WINDOW = 60;

    public function __construct(private Repository $cache)
    {
    }

    public function __invoke(ServerRequestInterface $request): ?bool
    {
        // ThrottleApi runs before routing, so match the path, not a route name.
        if (! str_ends_with(rtrim($request->getUri()->getPath(), '/'), '/birdseye/stats')) {
            return null;
        }

        $ip = $request->getAttribute('ipAddress')
            ?? ($request->getServerParams()['REMOTE_ADDR'] ?? null);
        if (! is_string($ip) || $ip === '') {
            return null;
        }

        $key = 'linkrobins-birdseye.stats-throttle:' . $ip . ':' . intdiv(time(), self::WINDOW);
        $this->cache->add($key, 0, self::WINDOW);
        $hits = (int) $this->cache->increment($key);

        return $hits > self::LIMIT ? true : null;
    }
}
