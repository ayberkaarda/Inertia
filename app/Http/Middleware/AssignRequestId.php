<?php

namespace App\Http\Middleware;

use App\Logging\RequestId;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens the correlation scope for an HTTP request.
 *
 * Registered as the FIRST global middleware (bootstrap/app.php `prepend`), not
 * appended to the `web` group, for two reasons:
 *
 *   1. Coverage. Global middleware runs for every route - web, the versioned
 *      JSON API, /up and /health alike. A group-scoped registration would
 *      leave the probes, which are exactly the requests an operator correlates
 *      first, with no id at all.
 *
 *   2. Ordering. Anything that runs before this has no id to log with. Running
 *      first means a failure inside session handling, CSRF or the Inertia
 *      middleware is still attributable to a request the caller can name.
 *
 * The adopted id is written BACK onto the request headers so that
 * `request()->header('X-Request-Id')` and this process's log lines can never
 * disagree: after this middleware the header is the id, whether the client
 * sent one, sent a rejected one, or sent none.
 */
class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $id = RequestId::adopt($request->headers->get(RequestId::HEADER));

        $request->headers->set(RequestId::HEADER, $id);

        /** @var Response $response */
        $response = $next($request);

        // Echoed unconditionally: a client that did not send an id still needs
        // to learn the one the server used, or a support conversation about a
        // failed request has nothing to search on. The value is either server
        // generated or a string this application already validated, so echoing
        // it cannot reflect an unfiltered header back to the caller.
        $response->headers->set(RequestId::HEADER, $id);

        return $response;
    }
}
