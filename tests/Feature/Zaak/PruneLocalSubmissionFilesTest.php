<?php

declare(strict_types=1);

use App\EventForm\Persistence\Draft;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fakes\ZgwHttpFake;

/**
 * The backlog command only removes a local file when that is shown to be safe:
 * the document is linked to its zaak in the Documenten API (same name, same
 * size), or nothing refers to the file at all. Every other file stays.
 */
beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();

    $this->disk = Storage::disk('local');
    $this->organisation = Organisation::factory()->create();
    $this->dir = "event-form-uploads/{$this->organisation->uuid}";
    $zaaktype = Zaaktype::factory()->create();
    $otherOrganisation = Organisation::factory()->create();

    // Submitted zaak whose documents are all in the Documenten API, except one.
    $this->zaakA = Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/zaak-a',
        'form_state_snapshot' => ['values' => [
            'bijlagen1' => ["{$this->dir}/in-zgw.pdf", "{$this->dir}/not-in-zgw.pdf"],
            'bijlagen1_namen' => [
                "{$this->dir}/in-zgw.pdf" => 'Plan.pdf',
                "{$this->dir}/not-in-zgw.pdf" => 'Missing.pdf',
            ],
            'veiligheidsplan' => "event-form-uploads/{$otherOrganisation->uuid}/elsewhere.pdf",
        ]],
    ]);
    // Its application PDF is in the Documenten API with a different size.
    $this->zaakB = Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/zaak-b',
    ]);
    // Its documents cannot be read.
    $this->zaakC = Zaak::factory()->create([
        'zaaktype_id' => $zaaktype->id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/zaak-c',
    ]);

    Draft::create([
        'user_id' => User::factory()->create()->id,
        'organisation_id' => $this->organisation->id,
        'state' => ['values' => ['bijlagen1' => ["{$this->dir}/open-concept.pdf"]], 'system' => []],
    ]);

    $old = now()->subDays(3)->getTimestamp();
    $put = function (string $path, string $content, ?int $mtime = null): void {
        $this->disk->put($path, $content);
        if ($mtime !== null) {
            touch($this->disk->path($path), $mtime);
        }
    };

    $put("{$this->dir}/in-zgw.pdf", 'plan content', $old);
    $put("{$this->dir}/not-in-zgw.pdf", 'missing content', $old);
    $put("{$this->dir}/open-concept.pdf", 'concept content', $old);
    $put("{$this->dir}/orphan-old.pdf", 'orphan', $old);
    $put("{$this->dir}/orphan-recent.pdf", 'orphan');
    $put("event-form-uploads/{$otherOrganisation->uuid}/elsewhere.pdf", 'elsewhere', $old);
    $put("zaken/{$this->zaakA->id}/aanvraagformulier.pdf", 'application a', $old);
    $put("zaken/{$this->zaakB->id}/aanvraagformulier.pdf", 'application b', $old);
    $put("zaken/{$this->zaakC->id}/aanvraagformulier.pdf", 'application c', $old);
    $this->orphanZaakId = (string) Str::uuid();
    $put("zaken/{$this->orphanZaakId}/aanvraagformulier.pdf", 'application of a removed zaak', $old);
    $put('zaken/stray/notes.txt', 'unexpected', $old);

    $documents = [
        'zaak-a' => [
            ['doc-a1', 'Plan.pdf', strlen('plan content')],
            ['doc-a2', 'aanvraagformulier.pdf', strlen('application a')],
            // Same name as the missing attachment, but another size: no proof.
            ['doc-a3', 'Missing.pdf', 1],
        ],
        'zaak-b' => [
            ['doc-b1', 'aanvraagformulier.pdf', 999],
        ],
        // Readable, but holds nothing.
        'zaak-d' => [],
    ];

    Http::fake(function (HttpRequest $request) use ($documents) {
        $url = $request->url();

        if (str_contains($url, '/zaken/api/v1/zaakinformatieobjecten')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $zaakUuid = basename((string) ($query['zaak'] ?? ''));
            if (! isset($documents[$zaakUuid])) {
                return Http::response(['detail' => 'server error'], 500);
            }

            return Http::response(ZgwHttpFake::envelope(array_map(fn (array $document) => [
                'url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaakinformatieobjecten/'.$document[0],
                'informatieobject' => ZgwHttpFake::documentUrl($document[0]),
            ], $documents[$zaakUuid])));
        }

        foreach ($documents as $list) {
            foreach ($list as [$uuid, $name, $size]) {
                if ($url === ZgwHttpFake::documentUrl($uuid)) {
                    return Http::response(ZgwHttpFake::documentBody($uuid, [
                        'bestandsnaam' => $name,
                        'bestandsomvang' => $size,
                    ]));
                }
            }
        }

        return Http::response(['detail' => 'unexpected request'], 500);
    });
});

/**
 * The count the command reports for one category.
 */
function prunedCount(string $output, string $category): ?int
{
    return preg_match('/\|\s*'.preg_quote($category, '/').'\s*\|\s*(\d+)\s*\|/', $output, $match) === 1
        ? (int) $match[1]
        : null;
}

test('without --force nothing is removed and every category is counted', function () {
    $before = $this->disk->allFiles();

    Artisan::call('zaak:prune-local-submission-files');
    $output = Artisan::output();

    expect($this->disk->allFiles())->toBe($before)
        ->and(prunedCount($output, 'removed: in the Documenten API'))->toBe(2)
        ->and(prunedCount($output, 'removed: not referred to'))->toBe(2)
        ->and(prunedCount($output, 'kept: held by an open concept'))->toBe(1)
        ->and(prunedCount($output, 'kept: not found in the Documenten API'))->toBe(2)
        ->and(prunedCount($output, 'kept: not referred to, but less than a day old'))->toBe(1)
        ->and(prunedCount($output, 'kept: doubtful'))->toBe(3)
        ->and($output)->toContain('Dry run');
});

test('with --force only the proven files are removed', function () {
    Artisan::call('zaak:prune-local-submission-files', ['--force' => true]);

    $disk = $this->disk;

    // In the Documenten API with the same name and size.
    expect($disk->exists("{$this->dir}/in-zgw.pdf"))->toBeFalse()
        ->and($disk->exists("zaken/{$this->zaakA->id}/aanvraagformulier.pdf"))->toBeFalse()
        ->and($disk->exists("zaken/{$this->zaakA->id}"))->toBeFalse();

    // Referred to by nothing and older than a day.
    expect($disk->exists("{$this->dir}/orphan-old.pdf"))->toBeFalse()
        ->and($disk->exists("zaken/{$this->orphanZaakId}/aanvraagformulier.pdf"))->toBeFalse();

    // An open concept still needs it.
    expect($disk->exists("{$this->dir}/open-concept.pdf"))->toBeTrue();

    // Not found in the Documenten API: same name with another size is no proof.
    expect($disk->exists("{$this->dir}/not-in-zgw.pdf"))->toBeTrue()
        ->and($disk->exists("zaken/{$this->zaakB->id}/aanvraagformulier.pdf"))->toBeTrue();

    // Possibly still being saved into a concept.
    expect($disk->exists("{$this->dir}/orphan-recent.pdf"))->toBeTrue();

    // Doubtful: unreadable documents, an unexpected file, a path outside the
    // zaak's own upload directory.
    expect($disk->exists("zaken/{$this->zaakC->id}/aanvraagformulier.pdf"))->toBeTrue()
        ->and($disk->exists('zaken/stray/notes.txt'))->toBeTrue()
        ->and(collect($disk->allFiles('event-form-uploads'))->contains(fn (string $path) => str_ends_with($path, '/elsewhere.pdf')))->toBeTrue();
});

test('a file held by a zaak and by an open concept stays', function () {
    Draft::create([
        'user_id' => User::factory()->create()->id,
        'organisation_id' => $this->organisation->id,
        'state' => ['values' => ['bijlagen1' => ["{$this->dir}/in-zgw.pdf"]], 'system' => []],
    ]);

    Artisan::call('zaak:prune-local-submission-files', ['--force' => true]);

    expect($this->disk->exists("{$this->dir}/in-zgw.pdf"))->toBeTrue();
});

test('a file held by two zaken goes only when both have it', function () {
    Zaak::factory()->create([
        'zaaktype_id' => $this->zaakA->zaaktype_id,
        'organisation_id' => $this->organisation->id,
        'zgw_zaak_url' => ZgwHttpFake::$baseUrl.'/zaken/api/v1/zaken/zaak-d',
        'form_state_snapshot' => ['values' => ['bijlagen1' => ["{$this->dir}/in-zgw.pdf"]]],
    ]);

    Artisan::call('zaak:prune-local-submission-files', ['--force' => true]);

    expect($this->disk->exists("{$this->dir}/in-zgw.pdf"))->toBeTrue();
});

test('the default output names kept files by a hash, the full path only with -v', function () {
    Artisan::call('zaak:prune-local-submission-files');
    $default = Artisan::output();

    Artisan::call('zaak:prune-local-submission-files', ['-v' => true]);
    $verbose = Artisan::output();

    expect($default)->not->toContain('not-in-zgw.pdf')
        ->and($default)->not->toContain('orphan-recent.pdf')
        ->and($default)->toMatch('/kept: not found in the Documenten API: file [0-9a-f]{12}/')
        ->and($verbose)->toContain("{$this->dir}/not-in-zgw.pdf");
});

test('an unreadable document list is reported without the response text', function () {
    Artisan::call('zaak:prune-local-submission-files');

    expect(Artisan::output())->toContain("Could not read the documents of zaak {$this->zaakC->id}: ApiRequestException [500]")
        ->and(Artisan::output())->not->toContain('server error');
});
