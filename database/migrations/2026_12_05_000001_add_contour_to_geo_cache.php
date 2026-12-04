<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Contour GeoJSON de la commune (geo.api.gouv.fr, geometry=contour,
     * contour simplifié Admin Express) mis en cache durablement dans
     * geo_cache pour alimenter la mini-carte des fiches ABC. La géométrie
     * seule est stockée (pas le Feature complet).
     */
    public function up(): void
    {
        Schema::table('geo_cache', function (Blueprint $table) {
            $table->json('contour')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('geo_cache', function (Blueprint $table) {
            $table->dropColumn('contour');
        });
    }
};
