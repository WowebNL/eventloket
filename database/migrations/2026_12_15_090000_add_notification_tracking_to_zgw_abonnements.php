<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per connection: when the last notification arrived with that connection's
     * webhook credential, and when its abonnement was last (re)registered. The
     * health check uses both to tell a connection that has stopped delivering,
     * or never delivered at all, apart from one that is fine. The shared ingress
     * state cannot do that: it is a single row for every connection.
     *
     * Both columns are nullable, so code that does not know them keeps working.
     *
     * The last notification is backfilled from the accepted NOTIFY rows in the
     * ZGW request log, so a connection that has been delivering all along is not
     * reported as silent on the first run after this migration. A connection
     * without such a row keeps null, which is what it should report.
     */
    public function up(): void
    {
        // Aggregated before the schema change. The scan of the request log has no
        // index to use, and on a database that runs the migration in a
        // transaction the ALTER below holds an exclusive lock on the abonnement
        // table until the end, which the webhook reads on every call.
        $latest = $this->latestAcceptedNotifications();

        Schema::table('zgw_abonnements', function (Blueprint $table) {
            $table->timestamp('last_notification_at')->nullable()->after('last_renewed_at');
            $table->timestamp('registered_at')->nullable()->after('last_notification_at');
        });

        $this->applyBackfill($latest);
    }

    /**
     * Set the last notification of each connection that has none yet to its most
     * recent accepted NOTIFY row. Public so it can be tested apart from the
     * schema change.
     */
    public function backfill(): void
    {
        $this->applyBackfill($this->latestAcceptedNotifications());
    }

    /**
     * The most recent accepted NOTIFY row per connection. Refused calls are
     * logged as NOTIFY too, but with failed set, so they do not count.
     *
     * @return array<string, string>
     */
    private function latestAcceptedNotifications(): array
    {
        $latest = [];

        $rows = DB::table('zgw_request_logs')
            ->where('method', 'NOTIFY')
            ->where('failed', false)
            ->groupBy('connection')
            ->select('connection')
            ->selectRaw('MAX(created_at) AS last_at')
            ->get();

        foreach ($rows as $row) {
            if ($row->last_at !== null) {
                $latest[(string) $row->connection] = (string) $row->last_at;
            }
        }

        return $latest;
    }

    /**
     * @param  array<string, string>  $latest
     */
    private function applyBackfill(array $latest): void
    {
        foreach ($latest as $connection => $lastAt) {
            DB::table('zgw_abonnements')
                ->where('connection', (string) $connection)
                ->whereNull('last_notification_at')
                ->update(['last_notification_at' => $lastAt]);
        }
    }

    public function down(): void
    {
        Schema::table('zgw_abonnements', function (Blueprint $table) {
            $table->dropColumn(['last_notification_at', 'registered_at']);
        });
    }
};
