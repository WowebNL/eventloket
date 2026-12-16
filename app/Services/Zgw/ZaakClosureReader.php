<?php

declare(strict_types=1);

namespace App\Services\Zgw;

use App\Models\Zaak;
use App\ValueObjects\ZGW\ZaakClosureState;
use Illuminate\Support\Arr;
use RuntimeException;
use Throwable;

/**
 * Reads, live and past every cache, how far a zaak has been closed in its
 * zaaksysteem: its resultaat (and the type of it), its einddatum and the type
 * of its current status.
 *
 * The jobs that close a zaak write a resultaat and a final status. A
 * zaaksysteem accepts each of those only once, and the local copy of the zaak
 * can be behind: a second chain for the same zaak, or a zaak that was already
 * closed in the zaaksysteem itself. Asking the zaaksysteem first lets those
 * jobs skip what is already there instead of failing on it.
 *
 * Not every zaaksysteem expands the nested resources, so a resultaat or status
 * that only comes back as a url is read on its own.
 */
class ZaakClosureReader
{
    /**
     * Every call reads the zaaksysteem again.
     *
     * @phpstan-impure
     */
    public function read(Zaak $zaak): ZaakClosureState
    {
        $zaakUrl = $zaak->zgw_zaak_url;

        if (! $zaakUrl) {
            throw new RuntimeException(sprintf('Zaak %s has no zaak in a zaaksysteem to read.', $zaak->id));
        }

        $connection = $zaak->zgwConnectionName();
        // The resync completes a resultaat the zaaksysteem did not expand in
        // the same way, so both read a closed zaak alike.
        $data = ZaakResultaatExpansion::complete(
            $connection,
            ZgwResource::byUrl($connection, $zaakUrl.'?expand=status,resultaat,resultaat.resultaattype'),
        );

        $resultaatUrl = self::url($data['resultaat'] ?? null);
        $resultaat = Arr::get($data, '_expand.resultaat');

        $resultaattypeUrl = is_array($resultaat) ? self::url($resultaat['resultaattype'] ?? null) : null;
        $resultaattypeOmschrijving = is_array($resultaat)
            ? self::text(Arr::get($resultaat, '_expand.resultaattype.omschrijving'))
            : null;

        $status = Arr::get($data, '_expand.status');
        $statusUrl = self::url($data['status'] ?? null);

        if (! is_array($status) && $statusUrl !== null) {
            $status = ZgwResource::byUrl($connection, $statusUrl);
        }

        return new ZaakClosureState(
            resultaatUrl: $resultaatUrl ?? (is_array($resultaat) ? self::url($resultaat['url'] ?? null) : null),
            resultaattypeUrl: $resultaattypeUrl,
            resultaattypeOmschrijving: $resultaattypeOmschrijving,
            einddatum: self::text($data['einddatum'] ?? null),
            statustypeUrl: is_array($status) ? self::url($status['statustype'] ?? null) : null,
        );
    }

    /**
     * The einddatum of the zaak in its zaaksysteem, read live. Set once the
     * zaak got its final status there, so from then on it is closed.
     *
     * @phpstan-impure
     */
    public function einddatum(Zaak $zaak): ?string
    {
        $zaakUrl = $zaak->zgw_zaak_url;

        if (! $zaakUrl) {
            throw new RuntimeException(sprintf('Zaak %s has no zaak in a zaaksysteem to read.', $zaak->id));
        }

        return self::text(ZgwResource::byUrl($zaak->zgwConnectionName(), $zaakUrl)['einddatum'] ?? null);
    }

    /**
     * The omschrijving of a resultaattype, for a message that names it. Null
     * when it cannot be read; the caller falls back to something generic.
     */
    public function resultaattypeOmschrijving(Zaak $zaak, string $resultaattypeUrl): ?string
    {
        try {
            return self::text(ZgwResource::byUrl($zaak->zgwConnectionName(), $resultaattypeUrl)['omschrijving'] ?? null);
        } catch (Throwable) {
            return null;
        }
    }

    private static function url(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
