<?php

namespace App\Actions;

use App\Models\Zaak;
use App\Services\Zgw\ZaakReadModel;
use App\Services\Zgw\ZaaktypeBlueprint;
use App\ValueObjects\ModelAttributes\ZaakReferenceData;

class UpdateZaakReferenceData
{
    public static function handle(Zaak $zaak)
    {
        $zaak->clearZgwCache();

        /** @disregard */
        $zaak->reference_data = new ZaakReferenceData(...self::build($zaak, $zaak->openzaak)); // @phpstan-ignore assign.propertyReadOnly

        $zaak->save();
    }

    /**
     * The reference data of the zaak as the given ZGW read describes it: the
     * stored reference data with the status, the resultaat and the
     * eigenschappen of the read merged over it.
     *
     * Apart from looking up the koppeling of the zaak this neither reads ZGW
     * nor touches the cache or the stored row, so a caller can compare the
     * outcome with what is stored before deciding whether to write it.
     *
     * @return array<string, mixed>
     */
    public static function build(Zaak $zaak, ZaakReadModel $openzaak): array
    {
        $current = $zaak->reference_data->toArray();
        $zaak_reference = array_merge([
            'status_name' => $openzaak->status_name,
            'statustype_url' => $openzaak->statustype_url,
            'resultaat' => $openzaak->resultaattype ? $openzaak->resultaattype['omschrijving'] : null,
            'resultaattype_url' => $openzaak->resultaat ? $openzaak->resultaat['resultaattype'] : null,
        ], ZaakReferenceData::normalizeEigenschapDates(
            ZaaktypeBlueprint::logicalEigenschappen(
                // The eigenschappen come back keyed by their ZGW naam. Where the
                // koppeling renames them, translate back to the logical keys the
                // reference data is built from, otherwise a value changed in the
                // zaaksysteem lands under an unknown key and is dropped.
                $zaak->zaaktypeMapping(),
                $openzaak->eigenschappen_key_value,
            ),
            // Dates come back in the ZGW wire form; the reference data keeps
            // ISO 8601, which is what the event queries compare against.
            $current,
        ));

        return array_merge($current, $zaak_reference);
    }
}
