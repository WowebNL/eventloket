<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ZgwWebhookIngressState;
use App\Services\Notificaties\IssuedWebhookCredential;
use App\Services\Notificaties\WebhookRejectionLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Logs rejected calls to the public Open Notificaties webhook so credential
 * stuffing or SSRF probing against the application's only internet-facing
 * ingress is detectable.
 *
 * Runs ahead of the Passport scope middleware and the request validation. Those
 * layers raise exceptions that Laravel's routing pipeline renders into error
 * responses, so this middleware inspects the resulting status rather than
 * catching exceptions: 401 (missing or invalid token), 403 (insufficient scope)
 * and 422 (a host-rule / SSRF-guard or payload validation failure). Only metadata
 * is logged (source IP, user agent, path, status); request bodies and URLs are
 * never logged because ZGW query filters can carry personal data.
 *
 * A rejection that arrived with a credential this application issued (see
 * {@see IssuedWebhookCredential}) is also counted on the ingress state, so a
 * standing refusal becomes visible to the scheduled health check, and gets a
 * row in the ZGW request log next to the accepted notifications. A log line is
 * a trace, not a signal: without something keeping score, a webhook that
 * refuses every delivery looks exactly like one that is simply quiet.
 * Anonymous probes and unknown credentials only get the application log warning.
 */
class LogOpenNotificationRejection
{
    /**
     * Response statuses that represent a rejected webhook call, mapped to the
     * security-event category they belong to.
     */
    private const REJECTION_CATEGORIES = [
        401 => 'authentication',
        403 => 'authorization',
        422 => 'validation',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $category = self::REJECTION_CATEGORIES[$response->getStatusCode()] ?? null;

        if ($category !== null) {
            Log::warning('Rejected Open Notificaties webhook call.', [
                'category' => $category,
                'status' => $response->getStatusCode(),
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'path' => $request->path(),
            ]);

            if ($this->presentsIssuedCredential($request)) {
                $this->countAgainstIngress($response->getStatusCode());

                WebhookRejectionLog::rejected($request, $response->getStatusCode());
            }
        }

        return $response;
    }

    /**
     * Count a rejection of our own credential towards the ingress state.
     *
     * Keeping score must never change the response: a failure to record is
     * logged, and the caller still gets the rejection it earned rather than a
     * server error.
     */
    private function countAgainstIngress(int $status): void
    {
        try {
            ZgwWebhookIngressState::recordRejection($status);
        } catch (Throwable $e) {
            Log::warning('Failed to record a rejected call on the webhook ingress state.', ['exception' => $e->getMessage()]);
        }
    }

    /**
     * A failed lookup counts as "not ours": it must not change the response.
     */
    private function presentsIssuedCredential(Request $request): bool
    {
        try {
            return IssuedWebhookCredential::presentedBy($request);
        } catch (Throwable $e) {
            Log::warning('Failed to check the credential of a rejected webhook call.', ['exception' => $e->getMessage()]);

            return false;
        }
    }
}
