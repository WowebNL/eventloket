<?php

declare(strict_types=1);

namespace App\Services\Notificaties;

use App\Models\ZgwWebhookToken;
use Illuminate\Http\Request;
use Laravel\Passport\Token;

/**
 * Tells whether a call to the Open Notificaties webhook presented a credential
 * this application issued.
 *
 * A public endpoint collects probes as a matter of course, with or without an
 * Authorization header. What is worth recording is our own sender being turned
 * away: its credential is a token we minted, and a refusal of it (expired,
 * revoked, missing a scope, throttled) is a fault on our side of the
 * integration. The ingress health counter and the request log both use this
 * rule, so a probe moves neither.
 *
 * The token id is read from the bearer token to look it up among the issued
 * tokens: the jti of a Passport token, or the lookup of a static token. The
 * signature or secret is not checked here, because this only decides what to
 * record; authentication happens in the middleware that produced the
 * rejection. A revoked static token keeps its lookup, so a refusal of it is
 * still recognised. The credential itself is never logged or stored.
 */
final class IssuedWebhookCredential
{
    public static function presentedBy(Request $request): bool
    {
        $bearer = $request->bearerToken();

        if (! is_string($bearer) || $bearer === '') {
            return false;
        }

        if (StaticWebhookTokenIssuer::looksLikeStaticToken($bearer)) {
            $lookup = StaticWebhookTokenIssuer::lookupOf($bearer);

            return $lookup !== null && ZgwWebhookToken::query()->where('lookup', $lookup)->exists();
        }

        $tokenId = WebhookTokenIssuer::tokenIdFromJwt($bearer);

        return $tokenId !== null && Token::query()->whereKey($tokenId)->exists();
    }
}
