<?php

declare(strict_types=1);

use App\Http\Middleware\SecurityHeaders;
use App\Support\Maps\Basemap;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Config::set('app.env', 'local');
    Config::set('app.debug', false);
});

test('security headers are present on every response', function () {
    $response = $this->get('/up');

    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('X-Frame-Options', 'DENY');
    $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
    $response->assertHeader('X-Permitted-Cross-Domain-Policies', 'none');
    $response->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
    $response->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
    $response->assertHeader('Content-Security-Policy');
});

test('CSP contains required directives', function () {
    $response = $this->get('/up');

    $csp = $response->headers->get('Content-Security-Policy');

    expect($csp)
        ->toContain("default-src 'self'")
        ->toContain("script-src 'self' 'unsafe-inline' 'unsafe-eval'")
        ->toContain("style-src 'self' 'unsafe-inline'")
        ->toContain("img-src 'self' data: blob: ".Basemap::origin())
        ->toContain("font-src 'self'")
        ->toContain("connect-src 'self' https://api.pdok.nl")
        ->toContain("frame-ancestors 'none'")
        ->toContain("frame-src 'none'")
        ->toContain("object-src 'none'")
        ->toContain("base-uri 'self'")
        ->toContain("form-action 'self'");
});

test('CSP allows the Vite dev server in debug mode', function () {
    Config::set('app.debug', true);

    $response = $this->get('/up');

    $csp = $response->headers->get('Content-Security-Policy');

    expect($csp)
        ->toContain("script-src 'self' 'unsafe-inline' 'unsafe-eval' http://localhost:5173")
        ->toContain("style-src 'self' 'unsafe-inline' http://localhost:5173")
        ->toContain('ws://localhost:5173')
        ->toContain('ws://127.0.0.1:5173');
});

test('CSP does not reference the Vite dev server when debug is off', function () {
    Config::set('app.debug', false);

    $response = $this->get('/up');

    $csp = $response->headers->get('Content-Security-Policy');

    expect($csp)->not->toContain('5173');
});

test('HSTS header is absent in local environment', function () {
    Config::set('app.env', 'local');

    $response = $this->get('/up');

    expect($response->headers->has('Strict-Transport-Security'))->toBeFalse();
});

test('HSTS header is present in non-local environments', function () {
    Config::set('app.env', 'production');

    $response = $this->get('https://localhost/up');

    $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
});

test('upgrade-insecure-requests is absent in local environment', function () {
    Config::set('app.env', 'local');

    $response = $this->get('/up');

    $csp = $response->headers->get('Content-Security-Policy');

    expect($csp)->not->toContain('upgrade-insecure-requests');
});

test('upgrade-insecure-requests is present in non-local environments', function () {
    Config::set('app.env', 'production');

    $csp = $this->get('https://localhost/up')
        ->headers
        ->get('Content-Security-Policy');

    expect($csp)->toContain('upgrade-insecure-requests');
});

test('non-local HTTP requests are redirected to HTTPS', function () {
    Config::set('app.env', 'staging');

    $response = $this->get('http://example.com/up');

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toStartWith('https://');
    expect($response->getStatusCode())->toBe(301);
});

test('local HTTP requests are not redirected to HTTPS', function () {
    Config::set('app.env', 'local');

    $response = $this->get('http://localhost/up');

    $response->assertStatus(200);
});

test('testing HTTP requests are not redirected to HTTPS', function () {
    Config::set('app.env', 'testing');

    $response = $this->get('http://localhost/up');

    $response->assertStatus(200);
});

test('CSP connect-src follows the configured Locatieserver', function () {
    Config::set('services.locatieserver.base_url', 'https://locatieserver.example.test:8443/bzk/locatieserver');

    $csp = $this->get('/up')->headers->get('Content-Security-Policy');

    expect($csp)
        ->toContain("connect-src 'self' https://locatieserver.example.test:8443;")
        ->not->toContain('https://api.pdok.nl');
});

test('CSP connect-src widens nothing for an unparsable Locatieserver URL', function () {
    Config::set('services.locatieserver.base_url', 'not a url');

    $csp = $this->get('/up')->headers->get('Content-Security-Policy');

    expect($csp)->toContain("connect-src 'self';");
});

test('CSP connect-src ignores a Locatieserver URL that is not a plain origin', function () {
    Config::set('services.locatieserver.base_url', 'https://a.test; frame-ancestors *');

    $csp = $this->get('/up')->headers->get('Content-Security-Policy');

    expect($csp)->toContain("connect-src 'self';")
        ->and(substr_count($csp, 'frame-ancestors'))->toBe(1)
        ->and($csp)->toContain("frame-ancestors 'none'");
});

test('every route that serves uploaded files exists under the name the policy expects', function (string $name) {
    expect(Route::has($name))->toBeTrue("Route [{$name}] is gone, so its files would get the page policy");
})->with(SecurityHeaders::STORED_FILE_ROUTES);

test('a file served from the private disk gets the policy for uploaded files', function (string $path, string $content, string $disposition) {
    $path = 'security-headers-test/'.Str::ulid().'/'.$path;
    Storage::disk('local')->put($path, $content);

    try {
        $response = $this->get(Storage::disk('local')->temporaryUrl($path, now()->addMinutes(5)));
    } finally {
        Storage::disk('local')->deleteDirectory(dirname($path));
    }

    $response->assertOk();
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('Content-Security-Policy', SecurityHeaders::STORED_FILE_CSP);
    expect($response->headers->get('Content-Disposition'))->toStartWith($disposition);
})->with([
    'pdf, inline' => ['rapport.pdf', "%PDF-1.4\n%%EOF\n", 'inline'],
    'svg, as a download' => ['tekening.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10" fill="green"/></svg>', 'attachment'],
    'plain text, as a download' => ['notitie.txt', "plain words\n", 'attachment'],
]);

test('an error page on a file route stays a page, under the policy for uploaded files', function () {
    $path = 'security-headers-test/'.Str::ulid().'/notitie.txt';
    Storage::disk('local')->put($path, "plain words\n");

    try {
        $url = Storage::disk('local')->temporaryUrl($path, now()->addMinutes(5));
        $response = $this->get((string) preg_replace('/signature=[^&]+/', 'signature=wrong', $url));
    } finally {
        Storage::disk('local')->deleteDirectory(dirname($path));
    }

    $response->assertForbidden();
    $response->assertHeader('Content-Security-Policy', SecurityHeaders::STORED_FILE_CSP);
    expect((string) $response->headers->get('Content-Disposition'))->not->toContain('attachment');
});

test('a page keeps the page policy', function () {
    expect($this->get('/up')->headers->get('Content-Security-Policy'))
        ->not->toBe(SecurityHeaders::STORED_FILE_CSP)
        ->not->toContain('sandbox');
});
