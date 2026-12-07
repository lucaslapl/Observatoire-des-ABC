<?php

use App\Models\Verification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Les notes « Correction audit 2026-10-21 — … » écrites par abc:data-fix
     * dans la note humaine (verifications.note) sont des corrections
     * automatiques déjà effectuées : elles polluent la note publique affichée
     * sur la fiche et dans le GeoJSON. Elles sont basculées dans note_auto :
     * invisibles publiquement (fiche, carte, exports), conservées pour la
     * modération (/verify, API /verifications).
     */
    public function up(): void
    {
        DB::table('verifications')
            ->whereNotNull('note')
            ->where('note', 'like', '%'.Verification::MARQUEUR_CORRECTION_AUDIT.'%')
            ->orderBy('projet_id')
            ->each(function ($v) {
                [$note, $noteAuto] = Verification::splitAutoNotes($v->note);

                $autoExistant = $v->note_auto !== null && trim($v->note_auto) !== ''
                    ? trim($v->note_auto)."\n".($noteAuto ?? '')
                    : $noteAuto;

                DB::table('verifications')
                    ->where('projet_id', $v->projet_id)
                    ->update([
                        'note' => $note,
                        'note_auto' => $autoExistant !== '' ? $autoExistant : null,
                    ]);
            });
    }

    public function down(): void
    {
        // Remise en ligne : seules les lignes « Correction audit … » de
        // note_auto repartent dans la note humaine.
        DB::table('verifications')
            ->whereNotNull('note_auto')
            ->where('note_auto', 'like', '%'.Verification::MARQUEUR_CORRECTION_AUDIT.'%')
            ->orderBy('projet_id')
            ->each(function ($v) {
                $audit = [];
                $reste = [];
                foreach (preg_split('/\r\n|\r|\n/', $v->note_auto) ?: [] as $ligne) {
                    $ligne = trim($ligne);
                    if ($ligne === '') {
                        continue;
                    }
                    if (str_starts_with($ligne, Verification::MARQUEUR_CORRECTION_AUDIT)) {
                        $audit[] = $ligne;
                    } else {
                        $reste[] = $ligne;
                    }
                }

                $note = trim(($v->note ? $v->note."\n" : '').implode("\n", $audit));

                DB::table('verifications')
                    ->where('projet_id', $v->projet_id)
                    ->update([
                        'note' => $note !== '' ? $note : null,
                        'note_auto' => $reste === [] ? null : implode("\n", $reste),
                    ]);
            });
    }
};
