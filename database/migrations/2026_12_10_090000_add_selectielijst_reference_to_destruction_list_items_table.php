<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('destruction_list_items', function (Blueprint $table) {
            // Readable form of the selectielijst class, looked up once when the
            // zaak is added to the list. Null when the lookup gave no answer;
            // the report then falls back to the selectielijstklasse URL.
            $table->string('selectielijst_resultaat_nummer')->nullable()->after('selectielijst_categorie');
            $table->string('selectielijst_resultaat_naam')->nullable()->after('selectielijst_resultaat_nummer');
            $table->unsignedInteger('selectielijst_procestype_nummer')->nullable()->after('selectielijst_resultaat_naam');
            $table->string('selectielijst_procestype_naam')->nullable()->after('selectielijst_procestype_nummer');
            // The year of the selectielijst the procestype comes from (2017, 2020, ...),
            // which says which version of the selectielijst was the grounds.
            $table->unsignedSmallInteger('selectielijst_procestype_jaar')->nullable()->after('selectielijst_procestype_naam');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('destruction_list_items', function (Blueprint $table) {
            $table->dropColumn([
                'selectielijst_resultaat_nummer',
                'selectielijst_resultaat_naam',
                'selectielijst_procestype_nummer',
                'selectielijst_procestype_naam',
                'selectielijst_procestype_jaar',
            ]);
        });
    }
};
