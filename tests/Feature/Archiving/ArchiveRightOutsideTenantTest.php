<?php

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Models\Municipality;
use App\Models\User;
use Filament\Facades\Filament;

test('without a municipality context no archive right counts as held', function () {
    $municipality = Municipality::factory()->create();

    $coordinator = User::factory()->create(['role' => Role::Archivist]);
    $municipality->users()->attach($coordinator, ['archive_role' => ArchiveRole::Coordinator->value]);

    Filament::setTenant(null);

    $user = User::find($coordinator->id);
    $this->actingAs($user);

    // A caller outside the municipality panel has to name the municipality;
    // a right somewhere is not a right here.
    expect($user->hasArchiveRoleInCurrentMunicipality())->toBeFalse()
        ->and($user->hasArchiveRoleInCurrentMunicipality(ArchiveRole::Coordinator))->toBeFalse();

    Filament::setTenant($municipality);

    expect($user->hasArchiveRoleInCurrentMunicipality(ArchiveRole::Coordinator))->toBeTrue();
});
