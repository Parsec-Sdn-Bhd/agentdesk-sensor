<?php

declare(strict_types=1);

namespace AgentDesk\Sensor\Widget;

use Illuminate\Http\Request;

/**
 * The relay is same-origin: the widget posts to the client application's own host, so a browser request that says it came from another site is refused.
 * `Origin` (sent by a browser on every cross-origin request and on a same-origin POST) must name this request's own host, and `Sec-Fetch-Site`, where the browser sends
 * it, must be `same-origin` (or `none`, a navigation the user typed). Neither header is a non-browser caller, which the per-reporter limit still bounds. The scheme must be
 * `http` or `https` (an `ftp://` or `file://` origin is refused) but is not compared with the request's, and the port is not compared: behind a TLS-terminating proxy the application sees http on
 * port 80 for an https page. Residual: a page on the same host at another port, in a browser that sends no `Sec-Fetch-Site`. `Origin: null` is a sandboxed or redirected context
 * and is refused. No CORS header is ever sent, so a refused page cannot read an answer either.
 */
final class OriginGuard
{
    public static function allows(Request $request): bool
    {
        $origin = $request->headers->get('Origin');
        if ($origin !== null) {
            $host = parse_url($origin, PHP_URL_HOST);
            $scheme = parse_url($origin, PHP_URL_SCHEME);
            if (! is_string($host) || ! in_array(is_string($scheme) ? strtolower($scheme) : '', ['http', 'https'], true) || strtolower($host) !== strtolower($request->getHost())) {
                return false;
            }
        }
        $site = $request->headers->get('Sec-Fetch-Site');

        return $site === null || in_array(strtolower($site), ['same-origin', 'none'], true);
    }
}
