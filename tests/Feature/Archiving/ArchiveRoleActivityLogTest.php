<?php

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Pages\EditArchiveUser;
use App\Filament\Municipality\Clusters\Settings\Resources\ArchiveUserResource\Pages\ListArchiveUsers;
use App\Filament\Municipality\Resources\ReviewerUserResource\Pages\ListReviewerUsers;
use App\Livewire\AcceptInvites\AcceptMunicipalityInvite;
use App\Models\Municipality;
use App\Models\MunicipalityInvite;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('municipality'));

    $this->municipality = Municipality::factory()->create();

    $this->municipalityAdmin = User::factory()->create(['role' => Role::MunicipalityAdmin]);
    $this->municipality->users()->attach($this->municipalityAdmin);

    $this->actingAs($this->municipalityAdmin);

    Filament::setTenant($this->municipality);
    Filament::bootCurrentPanel();
});

/**
 * @return array<int, array{causer: int|null, subject: int|null, municipality_id: mixed, old: mixed, new: mixed}>
 */
function archiveRoleActivities(): array
{
    return Activity::query()
        ->where('event', 'archive_role_changed')
        ->orderBy('id')
        ->get()
        ->map(fn (Activity $activity): array => [
            'causer' => $activity->causer_id === null ? null : (int) $activity->causer_id,
            'subject' => $activity->subject_id === null ? null : (int) $activity->subject_id,
            'municipality_id' => $activity->properties['municipality_id'] ?? null,
            'old' => $activity->properties['old'] ?? null,
            'new' => $activity->properties['new'] ?? null,
        ])
        ->all();
}

test('granting an archive right is logged', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    livewire(ListReviewerUsers::class)
        ->call('updateTableColumnState', 'archive_role', $reviewer->getKey(), ArchiveRole::Coordinator->value);

    expect(archiveRoleActivities())->toBe([[
        'causer' => $this->municipalityAdmin->id,
        'subject' => $reviewer->id,
        'municipality_id' => $this->municipality->id,
        'old' => null,
        'new' => 'coordinator',
    ]]);
});

test('switching an archive right is logged', function () {
    $archivist = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($archivist, ['archive_role' => ArchiveRole::Reviewer->value]);

    livewire(EditArchiveUser::class, ['record' => $archivist->getRouteKey()])
        ->fillForm(['archive_role' => ArchiveRole::Coordinator->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(archiveRoleActivities())->toBe([[
        'causer' => $this->municipalityAdmin->id,
        'subject' => $archivist->id,
        'municipality_id' => $this->municipality->id,
        'old' => 'reviewer',
        'new' => 'coordinator',
    ]]);
});

test('revoking an archive right is logged, also when the archivist is detached', function (Role $role) {
    $user = User::factory()->create(['role' => $role]);
    $this->municipality->users()->attach($user, ['archive_role' => ArchiveRole::Coordinator->value]);

    livewire(ListArchiveUsers::class)
        ->callTableAction('revokeArchiveRole', $user);

    expect(archiveRoleActivities())->toBe([[
        'causer' => $this->municipalityAdmin->id,
        'subject' => $user->id,
        'municipality_id' => $this->municipality->id,
        'old' => 'coordinator',
        'new' => null,
    ]]);
})->with([
    'reviewer' => [Role::Reviewer],
    'archivist' => [Role::Archivist],
]);

test('accepting an archive invite is logged with the invitee as causer', function () {
    $reviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($reviewer);

    $invite = MunicipalityInvite::create([
        'email' => $reviewer->email,
        'role' => Role::Archivist,
        'archive_role' => ArchiveRole::Reviewer,
        'token' => Str::uuid(),
    ]);
    $invite->municipalities()->attach($this->municipality->id);

    $this->actingAs($reviewer);

    livewire(AcceptMunicipalityInvite::class, ['token' => $invite->token])
        ->call('acceptInvite');

    expect(archiveRoleActivities())->toBe([[
        'causer' => $reviewer->id,
        'subject' => $reviewer->id,
        'municipality_id' => $this->municipality->id,
        'old' => null,
        'new' => 'reviewer',
    ]]);
});

test('saving the same archive right again is not logged', function () {
    $archivist = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($archivist, ['archive_role' => ArchiveRole::Reviewer->value]);

    livewire(EditArchiveUser::class, ['record' => $archivist->getRouteKey()])
        ->fillForm(['archive_role' => ArchiveRole::Reviewer->value])
        ->call('save');

    expect(archiveRoleActivities())->toBe([]);
});
