<?php

use App\Support\Archiving\DestructionReportFormatter;
use Illuminate\Support\Carbon;

test('a date is shown as day-month-year', function () {
    expect(DestructionReportFormatter::date('2024-01-31'))->toBe('31-01-2024');
});

test('a date object is shown in the same form as a stored value', function () {
    $moment = Carbon::parse('2026-03-05 14:07:00');

    expect(DestructionReportFormatter::date($moment))->toBe('05-03-2026')
        ->and(DestructionReportFormatter::dateTime($moment))->toBe('05-03-2026 14:07');
});

test('a date that is not a calendar date is shown as stored', function (mixed $value, string $expected) {
    expect(DestructionReportFormatter::date($value))->toBe($expected);
})->with([
    'null' => [null, ''],
    'empty' => ['', ''],
    'impossible day' => ['2024-02-30', '2024-02-30'],
    'other format' => ['31-01-2024', '31-01-2024'],
    'date-time' => ['2024-01-31T10:00:00+01:00', '2024-01-31T10:00:00+01:00'],
    'text' => ['onbekend', 'onbekend'],
]);

test('a moment is shown as day-month-year with the time', function () {
    expect(DestructionReportFormatter::dateTime('2026-03-05T14:07:00+01:00'))->toBe('05-03-2026 14:07');
});

test('a moment that cannot be read is shown as stored', function (mixed $value, string $expected) {
    expect(DestructionReportFormatter::dateTime($value))->toBe($expected);
})->with([
    'null' => [null, ''],
    'empty' => ['', ''],
    'date only' => ['2026-03-05', '2026-03-05'],
    'impossible month' => ['2026-13-05T14:07:00+01:00', '2026-13-05T14:07:00+01:00'],
    'text' => ['gisteren', 'gisteren'],
]);

test('a duration is shown in words', function (string $value, string $expected) {
    expect(DestructionReportFormatter::duration($value))->toBe($expected);
})->with([
    'one year' => ['P1Y', '1 jaar'],
    'ten years' => ['P10Y', '10 jaar'],
    'one month' => ['P1M', '1 maand'],
    'six months' => ['P6M', '6 maanden'],
    'year and months' => ['P1Y6M', '1 jaar en 6 maanden'],
    'one week' => ['P1W', '1 week'],
    'three weeks' => ['P3W', '3 weken'],
    'one day' => ['P1D', '1 dag'],
    'thirty days' => ['P30D', '30 dagen'],
    'three parts' => ['P2Y3M10D', '2 jaar, 3 maanden en 10 dagen'],
    'zero part skipped' => ['P5Y0M', '5 jaar'],
    'only zero' => ['P0D', '0 dagen'],
]);

test('a duration that cannot be read is shown as stored', function (mixed $value, string $expected) {
    expect(DestructionReportFormatter::duration($value))->toBe($expected);
})->with([
    'null' => [null, ''],
    'empty' => ['', ''],
    'bare designator' => ['P', 'P'],
    'time part' => ['P1DT12H', 'P1DT12H'],
    'time only' => ['PT36H', 'PT36H'],
    'wrong order' => ['P6M1Y', 'P6M1Y'],
    'fraction' => ['P1.5Y', 'P1.5Y'],
    'lower case' => ['p1y', 'p1y'],
    'text' => ['tien jaar', 'tien jaar'],
]);
