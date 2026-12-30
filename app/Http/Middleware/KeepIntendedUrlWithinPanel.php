<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Forgets the page a guest asked for when it is not part of the panel they are
 * on now.
 *
 * The panels share one session, so the page a guest asked for on one panel is
 * still remembered when they log in on another. Filament then sends them there
 * and they get a 403, because an account has access to one panel only.
 *
 * Filament reads the remembered page in several places (login, setting up a
 * second factor, registration, e-mail verification). Every one of those is a
 * panel page, so this runs on the panel instead of in each of them. It has to be
 * persistent as well: logging in is a Livewire update, and another tab may have
 * asked for a page after the login page was opened.
 */
class KeepIntendedUrlWithinPanel
{
    /**
     * Pages outside the panels that a guest logs in for and has to return to
     * afterwards. They check access themselves.
     */
    private const ROUTES_OUTSIDE_PANELS = [
        'admin-invites.accept',
        'municipality-invites.accept',
        'advisory-invites.accept',
        'organisation-invites.accept',
        'zaak.documents.zip',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $intendedUrl = session('url.intended');

        if ($intendedUrl !== null && ! $this->mayReturnTo($intendedUrl, $request)) {
            session()->forget('url.intended');
        }

        return $next($request);
    }

    private function mayReturnTo(mixed $url, Request $request): bool
    {
        // Compare the text up to the path instead of a parsed host, because a
        // browser and PHP do not agree on the host of every malformed address.
        $ownHost = preg_quote($request->getHttpHost(), '#');

        if (! is_string($url) || ! preg_match('#^https?://'.$ownHost.'(?:[/?][!-\[\]-~]*)?$#D', $url)) {
            return false;
        }

        $target = Request::create($url);
        $panelPath = Filament::getCurrentOrDefaultPanel()->getPath();

        if ($target->is($panelPath, $panelPath.'/*')) {
            return true;
        }

        foreach (self::ROUTES_OUTSIDE_PANELS as $name) {
            if (Route::getRoutes()->getByName($name)?->matches($target)) {
                return true;
            }
        }

        return false;
    }
}
