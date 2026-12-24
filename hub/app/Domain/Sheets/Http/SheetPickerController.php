<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Http;

use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Sheets\Support\SheetsPicker;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * POST sheets/picker (0.90.0): lo que el navegador necesita para abrir la ventana de Google donde se elige una hoja. La ficha es la de la
 * conexión `sheets`, que solo abre las hojas de esta app y las que la persona elija; dura una hora como mucho, y ni el hub ni el panel la
 * guardan. Solo quien administra el negocio.
 */
final class SheetPickerController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function store(Request $request, ConnectionTokens $tokens): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        abort_unless(SheetsPicker::offered($request), 404);
        $error = new SheetsError('auth');
        $connection = SheetsConnection::usable($this->current->id());
        if ($connection !== null) {
            try {
                return response()->json(['token' => $tokens->accessToken($connection), 'key' => SheetsPicker::key(), 'app_id' => SheetsPicker::project()])
                    ->withHeaders(['Cache-Control' => 'no-store, private']);
            } catch (ConnectionError $e) {
                $error = new SheetsError($e->permanent ? 'auth' : 'connection');
            }
        }

        return response()->json(['message' => $error->forPerson(), 'code' => 'sheets_'.$error->reason, 'reason' => $error->reason], 422);
    }
}
