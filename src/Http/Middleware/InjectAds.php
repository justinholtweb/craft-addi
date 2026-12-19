<?php

declare(strict_types=1);

namespace JustinHoltWeb\Addi\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use JustinHoltWeb\Addi\Services\Injector;
use Symfony\Component\HttpFoundation\Response;

/**
 * Splices automatic placements and the runtime into the site's pages.
 *
 * Pushed onto Craft's `craft.web` group, so it sees site requests only — never the control panel.
 * {@see Injector::isPageResponse()} then turns away action requests, Ajax, previews, errors,
 * redirects, non-HTML, sandboxed documents and AMP. It runs inside the route's middleware, so a
 * full-page cache further out stores the page with its slots already in it — which is the point.
 */
class InjectAds
{
    public function __construct(private readonly Injector $injector) {}

    public function handle(Request $request, Closure $next): mixed
    {
        // `|addiContent` marks placements done while the template renders; start each page clean.
        $this->injector->reset();

        $response = $next($request);

        if ($response instanceof Response) {
            $this->injector->handleResponse($request, $response);
        }

        return $response;
    }
}
