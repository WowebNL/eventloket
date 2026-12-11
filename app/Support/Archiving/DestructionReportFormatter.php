<?php

namespace App\Support\Archiving;

use DateTimeInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Formats stored destruction report values for display in the PDF.
 *
 * The report is a permanent record, so formatting must never lose or hide a
 * value: anything that is not in the expected shape is shown exactly as it
 * was stored, and nothing here throws.
 */
class DestructionReportFormatter
{
    /**
     * A calendar date stored as "Y-m-d" (such as the archiefactiedatum),
     * shown as "d-m-Y". A date object, as a model cast gives it, is shown the
     * same way.
     */
    public static function date(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('d-m-Y');
        }

        $text = self::text($value);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $text, $matches) !== 1
            || ! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return $text;
        }

        return "{$matches[3]}-{$matches[2]}-{$matches[1]}";
    }

    /**
     * A moment stored as an ISO 8601 date-time (such as destroyed_at), shown
     * as "d-m-Y H:i" in the offset it was stored with. A date object is
     * shown the same way.
     */
    public static function dateTime(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('d-m-Y H:i');
        }

        $text = self::text($value);

        // An empty value must stay empty: parsing it would give the current time.
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $text) !== 1) {
            return $text;
        }

        try {
            return Carbon::parse($text)->format('d-m-Y H:i');
        } catch (Throwable) {
            return $text;
        }
    }

    /**
     * An ISO 8601 duration in years, months, weeks and days (such as the
     * bewaartermijn "P1Y" or "P1Y6M"), shown in words: "1 jaar",
     * "1 jaar en 6 maanden". A duration with a time part, or any other shape,
     * is shown as stored.
     */
    public static function duration(mixed $value): string
    {
        $text = self::text($value);

        if (preg_match('/^P(?:(\d{1,4})Y)?(?:(\d{1,4})M)?(?:(\d{1,4})W)?(?:(\d{1,5})D)?\z/', $text, $matches) !== 1
            || $text === 'P') {
            return $text;
        }

        $units = ['years', 'months', 'weeks', 'days'];
        $parts = [];
        $first = null;

        foreach ($units as $index => $unit) {
            $amount = $matches[$index + 1] ?? '';

            if ($amount === '') {
                continue;
            }

            $part = trans_choice("pdf/destruction-report.duration.{$unit}", (int) $amount, ['count' => (int) $amount]);
            $first ??= $part;

            if ((int) $amount > 0) {
                $parts[] = $part;
            }
        }

        // "P0D" and the like: show the zero rather than nothing.
        if ($parts === []) {
            return $first ?? $text;
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        $last = array_pop($parts);

        return implode(', ', $parts).' '.__('pdf/destruction-report.duration.and').' '.$last;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
