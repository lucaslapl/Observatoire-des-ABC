<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Propositions d'ABC manquants (type de contribution « nouveau_projet ») :
 * la contribution précède le projet, qui n'est créé qu'au moment de la
 * validation par la modération — projet_id est donc nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contributions', function (Blueprint $table) {
            $table->string('projet_id', 1000)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('contributions', function (Blueprint $table) {
            $table->string('projet_id', 1000)->nullable(false)->change();
        });
    }
};
