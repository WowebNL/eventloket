<?php

declare(strict_types=1);

namespace App\EventForm\Validation;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Lets a required map field count as empty when no shape is on the map.
 *
 * A map keeps its centre and zoom (`lat`, `lng`, `zoom`) in its state after
 * the last shape was erased, so `->required()` alone sees a filled field.
 * This rule looks at the features of the GeoJSON instead, and fails with the
 * same message as `->required()`. A genuinely empty field is left to
 * `->required()` itself, so the message is shown once.
 *
 * Unlike {@see CompleteMapGeometry} this rule does not check whether a shape
 * is finished: a point is complete as soon as it is placed.
 */
class MapHoldsShape implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : $value;
        }

        if ($value === null || $value === '' || $value === []) {
            return;
        }

        if (! $this->holdsShape($value)) {
            $fail('validation.required')->translate();
        }
    }

    private function holdsShape(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }

        $features = $value['geojson']['features'] ?? null;
        if (! is_array($features)) {
            return false;
        }

        foreach ($features as $feature) {
            if (is_array($feature) && is_array($feature['geometry'] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
