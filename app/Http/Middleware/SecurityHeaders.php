<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\LocatieserverService;
use App\Support\Maps\Basemap;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array(config('app.env'), ['local', 'testing']) && ! $request->secure()) {
            return redirect()->secure($request->getRequestUri(), 301);
        }

        $response = $next($request);

        $response->headers->set('Content-Security-Policy', $this->buildCsp());
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');

        if (! in_array(config('app.env'), ['local', 'testing'])) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    private function buildCsp(): string
    {
        // The address search of the map picker calls the configured
        // Locatieserver from the browser, so its origin follows the config.
        $locatieserverOrigin = LocatieserverService::origin();
        $connectSrc = "'self'".($locatieserverOrigin === '' ? '' : ' '.$locatieserverOrigin);

        // Basemap tiles are fetched from whatever host config/maps.php points
        // at. An unparsable tile URL yields an empty origin, which widens
        // nothing rather than falling back to a permissive wildcard.
        $basemapOrigin = Basemap::origin();
        $imgSrc = $basemapOrigin === '' ? '' : ' '.$basemapOrigin;

        // In local dev, assets (JS modules + CSS) are served by the Vite dev
        // server on a separate origin, so it must be whitelisted for script-src,
        // style-src and connect-src (the latter also for the HMR WebSocket).
        $viteScriptSrc = '';
        $viteStyleSrc = '';
        if (config('app.debug')) {
            $connectSrc .= ' ws://localhost:5173 ws://127.0.0.1:5173 http://localhost:5173';
            $viteScriptSrc = ' http://localhost:5173';
            $viteStyleSrc = ' http://localhost:5173';
        }

        $directives = [
            "default-src 'self'",
            // Alpine.js evaluates x-data/x-bind expressions via new Function(),
            // which requires 'unsafe-eval'. Livewire injects inline <script> tags,
            // requiring 'unsafe-inline'. Both are unavoidable without a nonce-based
            // approach and full Alpine.js CSP build.
            "script-src 'self' 'unsafe-inline' 'unsafe-eval'{$viteScriptSrc}",
            // Alpine generates inline style attributes at runtime.
            "style-src 'self' 'unsafe-inline'{$viteStyleSrc}",
            // data: for locally-generated SVG avatar data URIs; blob: for
            // any canvas/object-URL created by UI components. The basemap
            // origin is derived from the configured tile URL, so repointing
            // the maps cannot leave the browser blocking their tiles. Tiles
            // are loaded as images by Leaflet, so img-src is the only
            // directive they need; connect-src is not involved.
            "img-src 'self' data: blob:{$imgSrc}",
            "font-src 'self'",
            "connect-src {$connectSrc}",
            // Prevent this application from being embedded anywhere.
            "frame-ancestors 'none'",
            "frame-src 'none'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ];

        if (! in_array(config('app.env'), ['local', 'testing'])) {
            $directives[] = 'upgrade-insecure-requests';
        }

        return implode('; ', $directives);
    }
}
