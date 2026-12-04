<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Capture;

use AgentDesk\Sensor\Metrics\RequestKeys;
use AgentDesk\Sensor\Metrics\RequestRecorder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * the request middleware. `handle()` only passes the request on; ALL the work is in `terminate()`, which runs once the response exists (after it is sent under php-fpm), inside a
 * `catch (Throwable)` that swallows everything: nothing here can change a response. It records the matched route's TEMPLATE, the status class and the duration's bucket, by appending ONE line
 * ({@see RequestRecorder}); it never offers a batch, never touches the event ring or the metric queue, and never lists a directory.
 */
final class RecordsRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            /** @var Route|null $route the matched route, null for an unmatched URL */
            $route = $request->route();
            if ($route === null) {
                return;
            }
            $class = RequestKeys::classOf($response->getStatusCode());
            if ($class === null) {
                return;
            }
            $started = (float) $request->server('REQUEST_TIME_FLOAT');
            $ms = $started > 0 ? (int) round((microtime(true) - $started) * 1000) : 0;
            app(RequestRecorder::class)->record('/'.ltrim((string) $route->uri(), '/'), $class, max(0, $ms));
        } catch (Throwable) {
            // Never into the host: a full disk, a bad buffer path or a bug here must not change the response.
        }
    }
}
