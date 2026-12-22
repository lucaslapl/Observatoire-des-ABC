<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\BackupService;
use Illuminate\Http\JsonResponse;

/**
 * Déclenchement manuel d'une sauvegarde depuis la page admin Maintenance.
 * Applique la même politique que abc:backup (runFullBackup) : copie distante
 * puis rotation — un clic admin ne doit pas contourner les garde-fous.
 */
class BackupController extends Controller
{
    public function store(BackupService $service): JsonResponse
    {
        try {
            $r = $service->runFullBackup();

            if (! $r['ok']) {
                return response()->json(['error' => $r['error']], 500);
            }

            return response()->json([
                'ok' => true,
                'path' => $r['path'],
                'kept' => $r['kept'],
                'format' => $r['format'],
                'upload' => $r['upload'],
            ]);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
}
