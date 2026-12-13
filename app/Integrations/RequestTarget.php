<?php

declare(strict_types=1);

namespace App\Integrations;

/**
 * Where an outgoing request goes, as decided by {@see IntegrationRequestMatcher}:
 * either ZGW (logged in the ZGW request log) or one integration of the catalog,
 * with whether the path of the request may be kept.
 */
final readonly class RequestTarget
{
    public function __construct(
        public ?Integration $integration,
        public bool $zgw,
        public bool $hidePath,
    ) {}
}
