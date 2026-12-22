<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * M36 — révisions de sources réellement ingérées.
     *
     * `config('abc.source_dates')` fige des dates pinnées ; le collect suit
     * les dernières révisions via DataGouvResolver. Cette table conserve, par
     * clé affichée, l'URL et la date `last_modified` de la ressource réellement
     * lue lors du dernier collect réussi, pour que /api/meta annonce la
     * fraîcheur réelle (repli : date pinnée de config).
     */
    public function up(): void
    {
        Schema::create('source_revisions', function (Blueprint $table) {
            $table->string('cle')->primary();
            $table->text('url')->nullable();
            $table->string('date_resource', 40)->nullable();
            $table->timestamp('ingere_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('source_revisions');
    }
};
