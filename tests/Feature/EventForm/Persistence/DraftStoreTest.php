<?php

declare(strict_types=1);

use App\Enums\Role;
use App\EventForm\Persistence\Draft;
use App\EventForm\Persistence\DraftLimitReached;
use App\EventForm\Persistence\DraftStore;
use App\EventForm\State\FormState;
use App\Models\Organisation;
use App\Models\User;
use App\Models\Zaak;
use App\Models\Zaaktype;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->store = new DraftStore;
    $this->user = User::factory()->create(['role' => Role::Organiser]);
    $this->organisation = Organisation::factory()->create();
    $this->user->organisations()->attach($this->organisation->id, ['role' => 'admin']);
});

test('listFor returns no drafts when none exist for this user+organisation', function () {
    expect($this->store->listFor($this->user, $this->organisation))->toBeEmpty();
});

test('create + save persist a FormState that can be restored via findFor', function () {
    $state = FormState::empty();
    $state->setField('soortEvenement', 'Markt of braderie');
    $state->setVariable('gemeenteVariabelen', ['aanwezigen' => 500]);

    $draft = $this->store->create($this->user, $this->organisation, FormState::empty());
    $this->store->save($draft, $state, currentStepKey: 'stap-2-locatie');

    $found = $this->store->findFor($this->user, $this->organisation, $draft->id);
    $loaded = FormState::fromSnapshot($found->state ?? []);

    expect($found)->not->toBeNull()
        ->and($loaded->get('soortEvenement'))->toBe('Markt of braderie')
        ->and($loaded->get('gemeenteVariabelen.aanwezigen'))->toBe(500)
        ->and($found->current_step_key)->toBe('stap-2-locatie');
});

test('save derives the draft name from the event name field', function () {
    $draft = $this->store->create($this->user, $this->organisation, FormState::empty());

    $state = FormState::empty();
    $state->setField('watIsDeNaamVanHetEvenementVergunning', 'Buurtfeest Testlaan');
    $this->store->save($draft, $state, currentStepKey: null);

    expect($draft->refresh()->name)->toBe('Buurtfeest Testlaan')
        ->and($draft->display_name)->toBe('Buurtfeest Testlaan');
});

test('display_name falls back to creation date when the event name is empty', function () {
    $draft = $this->store->create($this->user, $this->organisation, FormState::empty());

    expect($draft->name)->toBeNull()
        ->and($draft->display_name)->toBe('Concept van '.$draft->created_at->format('d-m-Y'));
});

test('a user can have multiple drafts for the same organisation', function () {
    $first = $this->store->create($this->user, $this->organisation, FormState::empty());
    $stateA = FormState::empty();
    $stateA->setField('marker', 'A');
    $this->store->save($first, $stateA, currentStepKey: null);

    $second = $this->store->create($this->user, $this->organisation, FormState::empty());
    $stateB = FormState::empty();
    $stateB->setField('marker', 'B');
    $this->store->save($second, $stateB, currentStepKey: null);

    expect($first->id)->not->toBe($second->id)
        ->and($this->store->listFor($this->user, $this->organisation))->toHaveCount(2);
});

test('create reuses an existing empty draft instead of stacking junk rows', function () {
    $first = $this->store->create($this->user, $this->organisation, FormState::empty());
    $second = $this->store->create($this->user, $this->organisation, FormState::empty());

    expect($second->id)->toBe($first->id)
        ->and(Draft::count())->toBe(1);
});

test('create with a prefilled state always makes a new row', function () {
    $empty = $this->store->create($this->user, $this->organisation, FormState::empty());

    $prefill = FormState::empty();
    $prefill->setField('watIsDeNaamVanHetEvenementVergunning', 'Hergebruikte aanvraag');
    $prefilled = $this->store->create($this->user, $this->organisation, $prefill);

    expect($prefilled->id)->not->toBe($empty->id)
        ->and($prefilled->name)->toBe('Hergebruikte aanvraag');
});

test('create throws DraftLimitReached when the cap is hit', function () {
    foreach (range(1, DraftStore::MAX_DRAFTS) as $i) {
        $state = FormState::empty();
        $state->setField('marker', "concept-{$i}");
        Draft::create([
            'user_id' => $this->user->id,
            'organisation_id' => $this->organisation->id,
            'state' => $state->toSnapshot(),
        ]);
    }

    expect($this->store->hasCapacity($this->user, $this->organisation))->toBeFalse()
        ->and(fn () => $this->store->create($this->user, $this->organisation, FormState::empty()))
        ->toThrow(DraftLimitReached::class);
});

test('saveStep only updates the current step key', function () {
    $state = FormState::empty();
    $state->setField('marker', 'blijft');
    $draft = $this->store->create($this->user, $this->organisation, FormState::empty());
    $this->store->save($draft, $state, currentStepKey: 'stap-1');

    $this->store->saveStep($draft, 'stap-9-kenmerken');

    $draft->refresh();
    expect($draft->current_step_key)->toBe('stap-9-kenmerken')
        ->and(FormState::fromSnapshot($draft->state)->get('marker'))->toBe('blijft');
});

test('delete removes the draft', function () {
    $draft = $this->store->create($this->user, $this->organisation, FormState::empty());

    $this->store->delete($draft);

    expect($this->store->findFor($this->user, $this->organisation, $draft->id))->toBeNull();
});

test('findFor scopes ownership: drafts of other users or organisations stay hidden', function () {
    $orgB = Organisation::factory()->create();
    $this->user->organisations()->attach($orgB->id, ['role' => 'admin']);
    $userB = User::factory()->create(['role' => Role::Organiser]);
    $userB->organisations()->attach($this->organisation->id, ['role' => 'admin']);

    $own = $this->store->create($this->user, $this->organisation, FormState::empty());
    $otherOrg = $this->store->create($this->user, $orgB, FormState::empty());
    $otherUser = $this->store->create($userB, $this->organisation, FormState::empty());

    expect($this->store->findFor($this->user, $this->organisation, $own->id))->not->toBeNull()
        ->and($this->store->findFor($this->user, $this->organisation, $otherOrg->id))->toBeNull()
        ->and($this->store->findFor($this->user, $this->organisation, $otherUser->id))->toBeNull()
        ->and($this->store->listFor($this->user, $this->organisation)->pluck('id')->all())->toBe([$own->id]);
});

test('pruneExpired removes drafts untouched for the expiry window, keeps recent ones', function () {
    $expired = $this->store->create($this->user, $this->organisation, FormState::empty());
    Draft::whereKey($expired->id)->update([
        'updated_at' => now()->subMonths(DraftStore::EXPIRY_MONTHS)->subDay(),
    ]);

    $state = FormState::empty();
    $state->setField('marker', 'recent');
    $recent = Draft::create([
        'user_id' => $this->user->id,
        'organisation_id' => $this->organisation->id,
        'state' => $state->toSnapshot(),
    ]);
    // Grensgeval: exact op de rand (niet ouder dan) blijft staan.
    Draft::whereKey($recent->id)->update([
        'updated_at' => now()->subMonths(DraftStore::EXPIRY_MONTHS)->addHour(),
    ]);

    $deleted = $this->store->pruneExpired();

    expect($deleted)->toBe(1)
        ->and(Draft::whereKey($expired->id)->exists())->toBeFalse()
        ->and(Draft::whereKey($recent->id)->exists())->toBeTrue();
});

test('listFor prunes expired drafts before listing', function () {
    $expired = $this->store->create($this->user, $this->organisation, FormState::empty());
    Draft::whereKey($expired->id)->update([
        'updated_at' => now()->subMonths(DraftStore::EXPIRY_MONTHS)->subDay(),
    ]);

    expect($this->store->listFor($this->user, $this->organisation))->toBeEmpty()
        ->and(Draft::whereKey($expired->id)->exists())->toBeFalse();
});

/**
 * A concept with a file upload value, and the file itself on the local disk.
 *
 * @param  array<string, mixed>  $values
 */
function draftWithUpload(User $user, Organisation $organisation, array $values): Draft
{
    return Draft::create([
        'user_id' => $user->id,
        'organisation_id' => $organisation->id,
        'state' => ['values' => $values, 'system' => []],
    ]);
}

test('deleting a concept removes its uploads, but not the files of another concept', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');
    $dir = "event-form-uploads/{$this->organisation->uuid}";

    $disk->put("{$dir}/own-1.pdf", 'plan');
    $disk->put("{$dir}/own-2.pdf", 'drawing');
    $disk->put("{$dir}/shared.pdf", 'shared');
    $disk->put("{$dir}/other.pdf", 'other');

    $draft = draftWithUpload($this->user, $this->organisation, [
        'veiligheidsplan' => "{$dir}/own-1.pdf",
        'bijlagen1' => ["{$dir}/own-2.pdf", "{$dir}/shared.pdf"],
    ]);
    draftWithUpload($this->user, $this->organisation, [
        'bijlagen1' => ["{$dir}/shared.pdf", "{$dir}/other.pdf"],
    ]);

    $this->store->delete($draft);

    expect(Draft::whereKey($draft->id)->exists())->toBeFalse()
        ->and($disk->exists("{$dir}/own-1.pdf"))->toBeFalse()
        ->and($disk->exists("{$dir}/own-2.pdf"))->toBeFalse()
        ->and($disk->exists("{$dir}/shared.pdf"))->toBeTrue()
        ->and($disk->exists("{$dir}/other.pdf"))->toBeTrue();
});

test('deleting a submitted concept keeps the files its zaak still needs', function () {
    // On submit the zaak is created with the concept's paths first, and the
    // concept is deleted afterwards; the upload job still has to find them.
    Storage::fake('local');
    $disk = Storage::disk('local');
    $path = "event-form-uploads/{$this->organisation->uuid}/submitted.pdf";
    $disk->put($path, 'plan');

    $values = ['veiligheidsplan' => $path];
    $draft = draftWithUpload($this->user, $this->organisation, $values);
    Zaak::factory()->create([
        'organisation_id' => $this->organisation->id,
        'zaaktype_id' => Zaaktype::factory()->create()->id,
        'form_state_snapshot' => ['values' => $values],
    ]);

    $this->store->delete($draft);

    expect(Draft::whereKey($draft->id)->exists())->toBeFalse()
        ->and($disk->exists($path))->toBeTrue();
});

test('deleting a concept never touches a file outside its own organisation', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');
    $other = Organisation::factory()->create();
    $foreign = "event-form-uploads/{$other->uuid}/foreign.pdf";
    $climbing = "event-form-uploads/{$this->organisation->uuid}/../{$other->uuid}/climbing.pdf";
    $disk->put($foreign, 'foreign');
    $disk->put("event-form-uploads/{$other->uuid}/climbing.pdf", 'foreign');

    $draft = draftWithUpload($this->user, $this->organisation, [
        'bijlagen1' => [$foreign, $climbing],
    ]);

    $this->store->delete($draft);

    expect($disk->exists($foreign))->toBeTrue()
        ->and($disk->exists("event-form-uploads/{$other->uuid}/climbing.pdf"))->toBeTrue();
});

test('pruning expired concepts removes their uploads and leaves recent concepts alone', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');
    $dir = "event-form-uploads/{$this->organisation->uuid}";
    $disk->put("{$dir}/expired.pdf", 'old');
    $disk->put("{$dir}/recent.pdf", 'new');

    $expired = draftWithUpload($this->user, $this->organisation, ['veiligheidsplan' => "{$dir}/expired.pdf"]);
    Draft::whereKey($expired->id)->update(['updated_at' => now()->subMonths(DraftStore::EXPIRY_MONTHS)->subDay()]);
    $recent = draftWithUpload($this->user, $this->organisation, ['veiligheidsplan' => "{$dir}/recent.pdf"]);

    expect($this->store->pruneExpired())->toBe(1);

    expect(Draft::whereKey($expired->id)->exists())->toBeFalse()
        ->and(Draft::whereKey($recent->id)->exists())->toBeTrue()
        ->and($disk->exists("{$dir}/expired.pdf"))->toBeFalse()
        ->and($disk->exists("{$dir}/recent.pdf"))->toBeTrue();
});

test('a failure while removing uploads is reported and does not stop the delete', function () {
    $path = "event-form-uploads/{$this->organisation->uuid}/plan.pdf";
    $draft = draftWithUpload($this->user, $this->organisation, ['veiligheidsplan' => $path]);

    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('delete')->andThrow(new RuntimeException('disk unavailable'));
    // The map geometries of the concept are removed from the same disk.
    $disk->shouldReceive('deleteDirectory')->andReturnTrue();
    Storage::shouldReceive('disk')->with('local')->andReturn($disk);

    $this->store->delete($draft);

    expect(Draft::whereKey($draft->id)->exists())->toBeFalse();
});

test('pruning keeps a file that a remaining concept holds, and removes one that only expired concepts held', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');
    $dir = "event-form-uploads/{$this->organisation->uuid}";
    $disk->put("{$dir}/shared-with-open.pdf", 'a');
    $disk->put("{$dir}/shared-by-expired.pdf", 'b');

    $old = now()->subMonths(DraftStore::EXPIRY_MONTHS)->subDay();
    foreach ([1, 2] as $i) {
        $expired = draftWithUpload($this->user, $this->organisation, ['bijlagen1' => ["{$dir}/shared-with-open.pdf", "{$dir}/shared-by-expired.pdf"]]);
        Draft::whereKey($expired->id)->update(['updated_at' => $old]);
    }
    draftWithUpload($this->user, $this->organisation, ['bijlagen1' => ["{$dir}/shared-with-open.pdf"]]);

    expect($this->store->pruneExpired())->toBe(2);

    expect($disk->exists("{$dir}/shared-with-open.pdf"))->toBeTrue()
        ->and($disk->exists("{$dir}/shared-by-expired.pdf"))->toBeFalse();
});
