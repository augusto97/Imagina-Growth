<?php

declare(strict_types=1);

namespace App\Domain\Platform\Legal\Http;

use App\Domain\Platform\Legal\Actions\RecordPlatformDeletionRequest;
use App\Domain\Platform\Legal\Support\LegalPages;
use App\Domain\Platform\Legal\Support\MetaSignedRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * La devolución de llamada de borrado de datos de la app de Meta (`/legal/meta/borrado`, se registra en la app: Ajustes
 * de la app → Básica → «URL de devolución de llamada de eliminación de datos»). Meta manda `signed_request` cuando
 * alguien quita la app de su cuenta y pide borrar sus datos; se responde enseguida con la dirección donde ver el estado
 * y el código de confirmación, y el borrado corre en la cola (`DeleteMetaUserData`).
 */
final class MetaDataDeletionController
{
    public function __invoke(Request $request, RecordPlatformDeletionRequest $record): JsonResponse
    {
        $secret = config('igr-connections.meta.app_secret');
        $signed = $request->input('signed_request');
        $userId = is_string($secret) && is_string($signed) ? MetaSignedRequest::userId($signed, $secret) : null;
        if ($userId === null) {
            Log::warning('igr.legal.meta_deletion_bad_request');

            return response()->json(['error' => __('La solicitud no viene firmada por la app de Meta.')], 400);
        }

        $deletion = $record->handle('meta', $userId);

        return response()->json([
            'url' => LegalPages::deletionPage($deletion->confirmation_code),
            'confirmation_code' => $deletion->confirmation_code,
        ]);
    }
}
