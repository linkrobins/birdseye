<?php

namespace LinkRobins\Birdseye\Api;

use Flarum\Http\RequestUtil;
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
        protected StatsBuilder $stats
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();
        $actor->assertPermission($actor->hasPermission(Permissions::VIEW_STATS));

        $query = $request->getQueryParams();
        $custom = null;

        if (array_key_exists('from', $query) || array_key_exists('to', $query)) {
            $from = $this->date($query['from'] ?? null);
            $to = $this->date($query['to'] ?? null);

            if (! $from || ! $to || $from > $to || $to >= new \DateTimeImmutable('today UTC')
                || $from->diff($to)->days >= 366) {
                return new JsonResponse([
                    'error' => 'Provide from and to as YYYY-MM-DD for 1 to 366 completed UTC days.',
                ], 400);
            }

            $custom = [$from->format('Y-m-d'), $to->format('Y-m-d')];
        }

        // The actor scopes what titles the payload may name (discussions,
        // restricted-tag filtering) — see StatsBuilder.
        return new JsonResponse($this->stats->build($actor, $custom));
    }

    private function date(mixed $value): ?\DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        return $date && $date->format('Y-m-d') === $value && $date->format('Y') !== '0000' ? $date : null;
    }
}
