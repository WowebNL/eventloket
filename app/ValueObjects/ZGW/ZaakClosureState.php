<?php

declare(strict_types=1);

namespace App\ValueObjects\ZGW;

use App\Services\Zgw\ZaakClosureReader;

/**
 * How far a zaak has been closed in its zaaksysteem, read live by
 * {@see ZaakClosureReader}. Only the fields that decide whether a resultaat or
 * a final status still has to be written; nothing from the zaak itself.
 */
final readonly class ZaakClosureState
{
    public function __construct(
        public ?string $resultaatUrl,
        public ?string $resultaattypeUrl,
        public ?string $resultaattypeOmschrijving,
        public ?string $einddatum,
        public ?string $statustypeUrl,
    ) {}

    public function hasResultaat(): bool
    {
        return $this->resultaatUrl !== null || $this->resultaattypeUrl !== null;
    }

    /**
     * A zaak with an einddatum has had its final status set: the zaaksysteem
     * fills the einddatum when the eind-statustype is recorded.
     */
    public function hasEinddatum(): bool
    {
        return $this->einddatum !== null && $this->einddatum !== '';
    }

    public function hasResultaattype(string $resultaattypeUrl): bool
    {
        return $this->resultaattypeUrl !== null
            && self::sameUrl($this->resultaattypeUrl, $resultaattypeUrl);
    }

    public function hasStatustype(string $statustypeUrl): bool
    {
        return $this->statustypeUrl !== null
            && self::sameUrl($this->statustypeUrl, $statustypeUrl);
    }

    /**
     * Compare two resource urls the way a zaaksysteem may write them back:
     * scheme and host are case-insensitive, and a trailing slash does not make
     * it another resource. The path keeps its case, because a uuid in a path
     * is compared as written.
     */
    public static function sameUrl(string $a, string $b): bool
    {
        return self::normalizeUrl($a) === self::normalizeUrl($b);
    }

    public static function normalizeUrl(string $url): string
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['host'])) {
            return rtrim(trim($url), '/');
        }

        $scheme = strtolower($parts['scheme'] ?? 'https');
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) && ! in_array([$scheme, $parts['port']], [['https', 443], ['http', 80]], true)
            ? ':'.$parts['port']
            : '';
        $path = rtrim($parts['path'] ?? '', '/');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return $scheme.'://'.$host.$port.$path.$query;
    }
}
