<?php

declare(strict_types=1);

use App\Enums\Role;
use App\EventForm\Persistence\Draft;
use App\EventForm\Persistence\DraftStore;
use App\EventForm\Schema\Steps\TijdenStep;
use App\Filament\Organiser\Pages\EventFormDraftsPage;
use App\Models\Organisation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * On MySQL 8.0.20 and later a filesort carries JSON columns in the sort
 * buffer, so a large `state` value can exceed `sort_buffer_size` and make a
 * sorted query on the drafts table fail. Sorted queries on that table must
 * therefore never select `state` (or `*`).
 */

beforeEach(function () {
    $this->user = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create();
    $this->user->organisations()->attach($this->organisation->id, ['role' => 'admin']);

    $this->actingAs($this->user);
    Filament::setCurrentPanel(Filament::getPanel('organiser'));
    Filament::setTenant($this->organisation);
});

/**
 * @param  array<string, mixed>  $values
 */
function draftWithValues(User $user, Organisation $organisation, array $values): Draft
{
    return Draft::create([
        'user_id' => $user->id,
        'organisation_id' => $organisation->id,
        'state' => ['values' => $values, 'system' => []],
        'name' => is_string($values['watIsDeNaamVanHetEvenementVergunning'] ?? null)
            ? $values['watIsDeNaamVanHetEvenementVergunning']
            : null,
        'current_step_key' => TijdenStep::UUID,
    ]);
}

/**
 * Gives the draft an older edit time, so the order of the list is fixed.
 */
function makeLeastRecentlyEdited(Draft $draft): void
{
    Draft::query()->whereKey($draft->id)->update(['updated_at' => now()->subHour()]);
}

/**
 * Runs the callback and returns every query on the drafts table that sorts
 * and selects `state` or `*`.
 *
 * @return list<string>
 */
function sortedDraftQueriesWithState(Closure $callback): array
{
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $callback();

    return array_values(array_filter($queries, function (string $sql): bool {
        $sql = strtolower($sql);

        if (preg_match('/^select (.*?) from [`"]?event_form_drafts[`"]?(\s|$)/s', $sql, $match) !== 1) {
            return false;
        }

        if (! str_contains($sql, 'order by')) {
            return false;
        }

        return str_contains($match[1], '*') || preg_match('/\bstate\b/', $match[1]) === 1;
    }));
}

/**
 * A synthetic route of the given number of positions, the shape an
 * imported route has in the stored state.
 *
 * @return array<string, mixed>
 */
function syntheticRoute(int $positions): array
{
    $coordinates = [];
    for ($i = 0; $i < $positions; $i++) {
        $coordinates[] = [5.0 + $i / 100000, 51.0 + $i / 100000];
    }

    return [
        'geojson' => [
            'type' => 'FeatureCollection',
            'features' => [[
                'type' => 'Feature',
                'properties' => [],
                'geometry' => ['type' => 'LineString', 'coordinates' => $coordinates],
            ]],
        ],
    ];
}

test('listFor does not select the state in its sorted query', function () {
    draftWithValues($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'First']);
    draftWithValues($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'Second']);

    $offending = sortedDraftQueriesWithState(function (): void {
        expect(app(DraftStore::class)->listFor($this->user, $this->organisation))->toHaveCount(2);
    });

    expect($offending)->toBe([]);
});

test('pruning expired drafts with uploads does not select the state in a sorted query', function () {
    Storage::fake('local');
    $path = "event-form-uploads/{$this->organisation->uuid}/expired.pdf";
    Storage::disk('local')->put($path, 'old');

    $expired = draftWithValues($this->user, $this->organisation, ['veiligheidsplan' => $path]);
    Draft::query()->whereKey($expired->id)->update(['updated_at' => now()->subMonths(DraftStore::EXPIRY_MONTHS)->subDay()]);
    draftWithValues($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'Open']);

    $offending = sortedDraftQueriesWithState(function (): void {
        expect(app(DraftStore::class)->listFor($this->user, $this->organisation))->toHaveCount(1);
    });

    expect($offending)->toBe([])
        ->and(Draft::whereKey($expired->id)->exists())->toBeFalse()
        ->and(Storage::disk('local')->exists($path))->toBeFalse();
});

test('the local file cleanup command does not select the state in a sorted query', function () {
    Storage::fake('local');
    draftWithValues($this->user, $this->organisation, ['veiligheidsplan' => "event-form-uploads/{$this->organisation->uuid}/held.pdf"]);

    $offending = sortedDraftQueriesWithState(function (): void {
        $this->artisan('zaak:prune-local-submission-files')->assertSuccessful();
    });

    expect($offending)->toBe([]);
});

test('the drafts page does not select the state in a sorted query', function () {
    $first = draftWithValues($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'First']);
    $second = draftWithValues($this->user, $this->organisation, ['watIsDeNaamVanHetEvenementVergunning' => 'Second']);

    makeLeastRecentlyEdited($first);

    $offending = sortedDraftQueriesWithState(function () use ($first, $second): void {
        Livewire::test(EventFormDraftsPage::class)
            ->assertCanSeeTableRecords([$second, $first], inOrder: true);
    });

    expect($offending)->toBe([]);
});

test('the progress column only reads the state of drafts owned by the current user and tenant', function () {
    $extraQuestions = [
        'watIsDeNaamVanHetEvenementVergunning' => 'Other',
        'gemeenteVariabelen' => [
            'extra_questions' => [
                ['id' => 1, 'type' => 'text', 'label' => 'Anything else?', 'options' => []],
            ],
        ],
    ];

    $own = draftWithValues($this->user, $this->organisation, $extraQuestions);

    $colleague = User::factory()->create(['role' => Role::Organiser]);
    $colleague->organisations()->attach($this->organisation->id, ['role' => 'admin']);
    $ofColleague = draftWithValues($colleague, $this->organisation, $extraQuestions);

    $page = Livewire::test(EventFormDraftsPage::class)->instance();
    $hasExtraQuestions = new ReflectionMethod($page, 'draftHasAanvullendeVragen');

    expect($hasExtraQuestions->invoke($page, $own))->toBeTrue()
        ->and($hasExtraQuestions->invoke($page, $ofColleague))->toBeFalse();
});

test('listing drafts with a large state works within the minimum MySQL sort buffer', function () {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Sort buffer behaviour is specific to MySQL.');
    }

    // More than 64 KB of JSON per draft (asserted below), well above the
    // 32 KB minimum sort buffer set further on.
    $first = draftWithValues($this->user, $this->organisation, [
        'watIsDeNaamVanHetEvenementVergunning' => 'First',
        'routesOpKaart' => syntheticRoute(6000),
    ]);
    $second = draftWithValues($this->user, $this->organisation, [
        'watIsDeNaamVanHetEvenementVergunning' => 'Second',
        'routesOpKaart' => syntheticRoute(6000),
    ]);

    makeLeastRecentlyEdited($first);

    expect((int) DB::scalar('select min(length(state)) from event_form_drafts'))->toBeGreaterThan(65536);

    DB::statement('SET SESSION sort_buffer_size = 32768');

    try {
        expect(app(DraftStore::class)->listFor($this->user, $this->organisation)->pluck('id')->all())
            ->toBe([$second->id, $first->id]);

        Livewire::test(EventFormDraftsPage::class)
            ->assertCanSeeTableRecords([$second, $first], inOrder: true);
    } finally {
        DB::statement('SET SESSION sort_buffer_size = DEFAULT');
    }
});
