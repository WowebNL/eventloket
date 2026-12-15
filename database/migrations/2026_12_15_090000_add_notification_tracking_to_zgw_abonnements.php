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
        Schema::table('zgw_abonnements', function (Blueprint $table) {
            $table->timestamp('last_notification_at')->nullable()->after('last_renewed_at');
            $table->timestamp('registered_at')->nullable()->after('last_notification_at');
        });

        $this->backfill();
    }

    /**
     * Set the last notification of each connection that has none yet to its most
     * recent accepted NOTIFY row. Refused calls are logged as NOTIFY too, but
     * with failed set, so they do not count. Public so it can be tested apart
     * from the schema change.
     */
    public function backfill(): void
    {
        $latest = DB::table('zgw_request_logs')
            ->where('method', 'NOTIFY')
            ->where('failed', false)
            ->groupBy('connection')
            ->select('connection')
            ->selectRaw('MAX(created_at) AS last_at')
            ->get();

        foreach ($latest as $row) {
            if ($row->last_at === null) {
                continue;
            }

            DB::table('zgw_abonnements')
                ->where('connection', $row->connection)
                ->whereNull('last_notification_at')
                ->update(['last_notification_at' => $row->last_at]);
        }
    }

    public function down(): void
    {
        Schema::table('zgw_abonnements', function (Blueprint $table) {
            $table->dropColumn(['last_notification_at', 'registered_at']);
        });
    }
};
