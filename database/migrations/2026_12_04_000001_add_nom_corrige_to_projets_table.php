<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nom corrigé d'un projet (surcharge d'affichage).
 *
 * Certaines sources officielles nomment un ABC de façon générique ou
 * erronée (ex. « Atlas de la Biodiversité Communale » pour l'ABC en cours
 * de Vitré en 2026). La correction humaine va dans `nom_corrige` : le nom
 * brut `nom` reste la donnée source, intacte, et le collect (upsert) ne
 * touche jamais `nom_corrige` — invariant « le collect ne touche pas au
 * travail humain ». L'affichage public lit `nom_affiche` (COALESCE) et le
 * renommage admin régénère le slug en déposant l'ancien slug dans
 * `project_aliases` (redirection 301, jamais de 404).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projets', function (Blueprint $table) {
            $table->string('nom_corrige', 255)->nullable()->after('nom');
        });
    }

    public function down(): void
    {
        Schema::table('projets', function (Blueprint $table) {
            $table->dropColumn('nom_corrige');
        });
    }
};
