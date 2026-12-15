<?php

declare(strict_types=1);

namespace App\Services\Zgw;

/**
 * Completes the resultaat in a zaak read when the zaaksysteem did not expand it.
 *
 * A zaak is read with `expand=resultaat,resultaat.resultaattype`, and the
 * reference data takes the resultaat of the zaak from the expanded
 * resultaattype. Not every Zaken API implementation honours that expand: a
 * zaak that has a resultaat can come back without the expanded resultaat, or
 * with the resultaat but without its resultaattype. Read as is, such a zaak
 * looks open. This fetches what is missing, following the urls the zaak
 * itself carries, and puts it where the expand would have put it.
 *
 * A zaak without a resultaat, or with the resultaattype already expanded,
 * comes back unchanged and costs no request.
 */
final class ZaakResultaatExpansion
{
    /**
     * @param  array<string, mixed>  $zaak  a decoded zaak read
     * @return array<string, mixed>
     */
    public static function complete(string $connectionName, array $zaak): array
    {
        $expand = is_array($zaak['_expand'] ?? null) ? $zaak['_expand'] : [];
        $resultaat = is_array($expand['resultaat'] ?? null) ? $expand['resultaat'] : null;

        if ($resultaat !== null && is_array($resultaat['_expand']['resultaattype'] ?? null)) {
            return $zaak;
        }

        if ($resultaat === null) {
            $resultaatUrl = $zaak['resultaat'] ?? null;

            if (! is_string($resultaatUrl) || $resultaatUrl === '') {
                return $zaak;
            }

            $resultaat = ZgwResource::byUrl($connectionName, $resultaatUrl);
        }

        $resultaattypeUrl = $resultaat['resultaattype'] ?? null;

        if (is_string($resultaattypeUrl) && $resultaattypeUrl !== '') {
            $resultaatExpand = is_array($resultaat['_expand'] ?? null) ? $resultaat['_expand'] : [];
            $resultaatExpand['resultaattype'] = ZgwResource::byUrl($connectionName, $resultaattypeUrl);
            $resultaat['_expand'] = $resultaatExpand;
        }

        $expand['resultaat'] = $resultaat;
        $zaak['_expand'] = $expand;

        return $zaak;
    }
}
