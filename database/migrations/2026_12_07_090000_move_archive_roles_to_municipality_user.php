<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The archive roles used to be values of users.role, which replaced
     * whatever role the user had before. They now live per municipality on the
     * municipality_user pivot (archive_role), next to the user's own role.
     *
     * @var array<string, string>
     */
    private const LEGACY_ROLES = [
        'archive_coordinator' => 'coordinator',
        'archive_reviewer' => 'reviewer',
    ];

    /**
     * The role an account that only does archive work holds. It grants the
     * same access the legacy archive roles had, so a migrated user gains
     * nothing; their role from before the archive role is not recoverable.
     */
    private const ARCHIVIST = 'archivist';

    public function up(): void
    {
        Schema::table('municipality_user', function (Blueprint $table) {
            $table->string('archive_role')->nullable();
        });

        Schema::table('municipality_invites', function (Blueprint $table) {
            $table->string('archive_role')->nullable()->after('role');
        });

        foreach (self::LEGACY_ROLES as $legacyRole => $archiveRole) {
            $userIds = DB::table('users')->where('role', $legacyRole)->pluck('id');

            DB::table('municipality_user')
                ->whereIn('user_id', $userIds)
                ->update(['archive_role' => $archiveRole]);

            DB::table('users')
                ->whereIn('id', $userIds)
                ->update(['role' => self::ARCHIVIST]);

            DB::table('municipality_invites')
                ->where('role', $legacyRole)
                ->update(['role' => self::ARCHIVIST, 'archive_role' => $archiveRole]);
        }

        $this->rewriteRoleMaps(static function (array $entries): array {
            $legacy = $entries['archive_coordinator'] ?? $entries['archive_reviewer'] ?? null;

            unset($entries['archive_coordinator'], $entries['archive_reviewer']);

            if ($legacy !== null && ! isset($entries[self::ARCHIVIST])) {
                $entries[self::ARCHIVIST] = $legacy;
            }

            return $entries;
        });
    }

    /**
     * Folds the archive rights back into users.role. Only an archivist can be
     * restored: the legacy model holds one role per user, so any other user
     * loses their archive right. An archivist with different rights in
     * different municipalities becomes an archive coordinator.
     */
    public function down(): void
    {
        $archivistIds = DB::table('users')->where('role', self::ARCHIVIST)->pluck('id');

        $coordinatorIds = DB::table('municipality_user')
            ->whereIn('user_id', $archivistIds)
            ->where('archive_role', 'coordinator')
            ->pluck('user_id')
            ->unique();

        DB::table('users')
            ->whereIn('id', $archivistIds)
            ->whereIn('id', $coordinatorIds)
            ->update(['role' => 'archive_coordinator']);

        DB::table('users')
            ->whereIn('id', $archivistIds)
            ->whereNotIn('id', $coordinatorIds)
            ->update(['role' => 'archive_reviewer']);

        DB::table('municipality_invites')
            ->where('role', self::ARCHIVIST)
            ->where('archive_role', 'coordinator')
            ->update(['role' => 'archive_coordinator']);

        DB::table('municipality_invites')
            ->where('role', self::ARCHIVIST)
            ->update(['role' => 'archive_reviewer']);

        $this->rewriteRoleMaps(static function (array $entries): array {
            if (isset($entries[self::ARCHIVIST])) {
                $entries['archive_coordinator'] = $entries[self::ARCHIVIST];
                $entries['archive_reviewer'] = $entries[self::ARCHIVIST];
                unset($entries[self::ARCHIVIST]);
            }

            return $entries;
        });

        Schema::table('municipality_invites', function (Blueprint $table) {
            $table->dropColumn('archive_role');
        });

        Schema::table('municipality_user', function (Blueprint $table) {
            $table->dropColumn('archive_role');
        });
    }

    /**
     * Rewrite the per-role sections (visibility and upload_default) of every
     * connection's vertrouwelijkheid map, writing back only when something
     * changed.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $rewrite
     */
    private function rewriteRoleMaps(callable $rewrite): void
    {
        DB::table('municipality_zgw_connections')
            ->whereNotNull('vertrouwelijkheid_map')
            ->orderBy('id')
            ->each(function (object $connection) use ($rewrite): void {
                $original = json_decode((string) $connection->vertrouwelijkheid_map, true);

                if (! is_array($original)) {
                    return;
                }

                $map = $original;

                foreach (['visibility', 'upload_default'] as $section) {
                    if (isset($map[$section]) && is_array($map[$section])) {
                        $map[$section] = $rewrite($map[$section]);
                    }
                }

                if ($map === $original) {
                    return;
                }

                DB::table('municipality_zgw_connections')
                    ->where('id', $connection->id)
                    ->update(['vertrouwelijkheid_map' => json_encode($map)]);
            });
    }
};
