<?php

declare(strict_types=1);

namespace App\EventForm\Validation;

use App\EventForm\Support\MapPosition;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Lets a point map hold one point at most, and nothing but points, each with
 * a longitude and latitude the map can show.
 *
 * Used where the point stands for a single place whose municipality is
 * determined from it, such as an intermediate stop on a route. A map without
 * any shape is left to `->required()` and {@see MapHoldsShape}, so the empty
 * case keeps its own message.
 */
class MapHoldsOnePoint implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : $value;
        }

        if (! is_array($value)) {
            return;
        }

        $features = $value['geojson']['features'] ?? null;
        if (! is_array($features)) {
            return;
        }

        $shapes = array_values(array_filter(
            $features,
            static fn (mixed $feature): bool => is_array($feature) && is_array($feature['geometry'] ?? null),
        ));

        $onlyPoints = array_filter(
            $shapes,
            static fn (array $feature): bool => ($feature['geometry']['type'] ?? null) === 'Point',
        ) === $shapes;

        if (count($shapes) > 1 || ! $onlyPoints) {
            $fail('Zet precies één punt op de kaart. Voegt u meer plaatsen toe, maak dan voor elke plaats een eigen tussenstop.');

            return;
        }

        foreach ($shapes as $feature) {
            if (MapPosition::from($feature['geometry']['coordinates'] ?? null) === null) {
                $fail('De plek op de kaart is niet geldig. Zet het punt opnieuw op de kaart.');

                return;
            }
        }
    }
}
