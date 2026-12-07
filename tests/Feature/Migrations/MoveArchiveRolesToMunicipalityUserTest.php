<?php

use App\Enums\ArchiveRole;
use App\Enums\Role;
use App\Models\Municipality;
use App\Models\MunicipalityZgwConnection;
use App\Models\User;
use App\Models\Users\ArchivistUser;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Load the migration under test. It is an anonymous class, so it has to be
 * required rather than instantiated by name.
 */
function archiveRightsMigration(): Migration
{
    return require database_path('migrations/2026_12_07_090000_move_archive_roles_to_municipality_user.php');
}

/**
 * Insert a user with a raw role value: the legacy archive roles are no longer
 * cases of the Role enum, so the model cannot write them.
 */
function legacyUser(string $role): int
{
    return DB::table('users')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'name' => 'Legacy user',
        'email' => Str::random(12).'@example.com',
        'password' => 'secret',
        'role' => $role,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

beforeEach(function () {
    // Start from the schema before this migration, with legacy data in it.
    archiveRightsMigration()->down();

    $this->municipality = Municipality::factory()->create();
    $this->otherMunicipality = Municipality::factory()->create();
});

it('turns the legacy archive roles into an archivist with the right in each municipality', function () {
    $coordinatorId = legacyUser('archive_coordinator');
    $reviewerId = legacyUser('archive_reviewer');

    DB::table('municipality_user')->insert([
        ['municipality_id' => $this->municipality->id, 'user_id' => $coordinatorId],
        ['municipality_id' => $this->otherMunicipality->id, 'user_id' => $coordinatorId],
        ['municipality_id' => $this->municipality->id, 'user_id' => $reviewerId],
    ]);

    $plainReviewer = User::factory()->create(['role' => Role::Reviewer]);
    $this->municipality->users()->attach($plainReviewer);

    archiveRightsMigration()->up();

    $coordinator = User::find($coordinatorId);
    $reviewer = User::find($reviewerId);

    expect($coordinator)->toBeInstanceOf(ArchivistUser::class)
        ->and($coordinator->role)->toBe(Role::Archivist)
        ->and($coordinator->archiveRoleIn($this->municipality->id))->toBe(ArchiveRole::Coordinator)
        ->and($coordinator->archiveRoleIn($this->otherMunicipality->id))->toBe(ArchiveRole::Coordinator)
        ->and($reviewer->role)->toBe(Role::Archivist)
        ->and($reviewer->archiveRoleIn($this->municipality->id))->toBe(ArchiveRole::Reviewer)
        // Other users are left alone.
        ->and($plainReviewer->refresh()->role)->toBe(Role::Reviewer)
        ->and(User::find($plainReviewer->id)->archiveRoleIn($this->municipality->id))->toBeNull();
});

it('converts open invites for a legacy archive role', function () {
    $inviteId = DB::table('municipality_invites')->insertGetId([
        'email' => 'invitee@example.com',
        'role' => 'archive_reviewer',
        'token' => (string) Str::uuid(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    archiveRightsMigration()->up();

    $invite = DB::table('municipality_invites')->find($inviteId);

    expect($invite->role)->toBe('archivist')
        ->and($invite->archive_role)->toBe('reviewer');
});

it('moves the archive entries of a vertrouwelijkheid map to the archivist role', function () {
    $connection = MunicipalityZgwConnection::factory()
        ->for($this->municipality)
        ->create(['vertrouwelijkheid_map' => [
            'visibility' => [
                'reviewer' => 'intern',
                'archive_coordinator' => 'zeer_geheim',
                'archive_reviewer' => 'zeer_geheim',
            ],
            'upload_default' => [
                'reviewer' => 'intern',
                'archive_coordinator' => 'intern',
                'archive_reviewer' => 'intern',
            ],
        ]]);

    archiveRightsMigration()->up();

    expect($connection->fresh()->vertrouwelijkheid_map)->toEqual([
        'visibility' => [
            'reviewer' => 'intern',
            'archivist' => 'zeer_geheim',
        ],
        'upload_default' => [
            'reviewer' => 'intern',
            'archivist' => 'intern',
        ],
    ]);
});

it('folds an archivist back into a legacy archive role on rollback', function () {
    archiveRightsMigration()->up();

    $archivist = User::factory()->create(['role' => Role::Archivist]);
    $this->municipality->users()->attach($archivist, ['archive_role' => ArchiveRole::Reviewer->value]);
    $this->otherMunicipality->users()->attach($archivist, ['archive_role' => ArchiveRole::Coordinator->value]);

    archiveRightsMigration()->down();

    expect(DB::table('users')->where('id', $archivist->id)->value('role'))->toBe('archive_coordinator')
        ->and(Schema::hasColumn('municipality_user', 'archive_role'))->toBeFalse();
});
