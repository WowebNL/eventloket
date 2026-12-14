<?php

declare(strict_types=1);

use App\Jobs\CleanupDocumentZips;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
});

test('archives older than a day are removed, newer ones and other files stay', function () {
    $disk = Storage::disk('local');

    $disk->put('zips/expired.zip', 'old archive');
    touch($disk->path('zips/expired.zip'), now()->subHours(25)->getTimestamp());

    $disk->put('zips/fresh.zip', 'new archive');
    touch($disk->path('zips/fresh.zip'), now()->subHours(2)->getTimestamp());

    $disk->put('documents/elsewhere.pdf', 'not an archive');
    touch($disk->path('documents/elsewhere.pdf'), now()->subDays(5)->getTimestamp());

    (new CleanupDocumentZips)->handle();

    expect($disk->exists('zips/expired.zip'))->toBeFalse()
        ->and($disk->exists('zips/fresh.zip'))->toBeTrue()
        ->and($disk->exists('documents/elsewhere.pdf'))->toBeTrue();
});

test('a missing archive directory is not an error', function () {
    (new CleanupDocumentZips)->handle();

    expect(Storage::disk('local')->files('zips'))->toBe([]);
});

test('the cleanup is scheduled daily', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->description, CleanupDocumentZips::class));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 0 * * *');
});
