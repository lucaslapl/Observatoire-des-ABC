<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Canal de contribution anonyme (sans compte) : les propositions vont
     * en file (statut « en_attente ») et ne sont publiées qu'après
     * validation par un admin ou modérateur.
     *
     * - ip_hash : HMAC de l'IP avec un secret applicatif, uniquement pour
     *   le plafond anti-spam (20 propositions / 7 jours glissants) ;
     *   jamais d'IP en clair sur ce canal (la colonne « ip » reste null),
     *   purgée après 30 jours (abc:purger-ip-hash). L'IP n'est pas une
     *   donnée personnelle du contributeur : elle ne quitte jamais la
     *   table, ni les exports, l'API ni les pages publiques.
     * - tracking_token : jeton aléatoire du lien de suivi individuel
     *   /contributions/suivi/{token} (ce n'est pas une donnée personnelle,
     *   pas de compte ni d'email : c'est le seul moyen de retrouver sa
     *   proposition).
     * - reference : numéro court et lisible affiché au contributeur à
     *   l'écran de confirmation.
     * - raisons_refus_json : raisons du refus (codes), affichées telles
     *   quelles au public sur l'historique des contributions.
     *
     * user_id est nullable depuis la migration 2026_10_19 : une
     * contribution anonyme y laisse null, le crédit public affiche
     * « un contributeur anonyme ».
     */
    public function up(): void
    {
        Schema::table('contributions', function (Blueprint $table) {
            $table->string('ip_hash', 64)->nullable()->after('ip');
            $table->string('tracking_token', 64)->nullable()->after('ip_hash');
            $table->string('reference', 20)->nullable()->after('tracking_token');
            $table->json('raisons_refus_json')->nullable()->after('note_admin');

            $table->index(['ip_hash']);
            $table->unique('tracking_token');
            $table->unique('reference');
        });
    }

    public function down(): void
    {
        Schema::table('contributions', function (Blueprint $table) {
            $table->dropUnique(['tracking_token']);
            $table->dropUnique(['reference']);
            $table->dropIndex(['ip_hash']);
            $table->dropColumn(['ip_hash', 'tracking_token', 'reference', 'raisons_refus_json']);
        });
    }
};
