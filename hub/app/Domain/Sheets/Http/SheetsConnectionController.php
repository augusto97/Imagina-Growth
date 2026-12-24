<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Http;

use App\Domain\Connections\Actions\DisconnectConnection;
use App\Domain\Connections\Actions\StartAuthorization;
use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * La cuenta de Google de las hojas (0.90.0, docs/diseno/conexiones-abiertas.md §2.1): conectarla o cambiarla por otra (la misma dirección) y
 * desconectarla. Solo quien administra el negocio (`ws.manageWorkspace`). La de anuncios y los calendarios tienen las suyas.
 */
final class SheetsConnectionController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** POST sheets/connect: la dirección de Google para dar el permiso. La persona elige ahí la cuenta. */
    public function store(Request $request, StartAuthorization $start): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        try {
            return response()->json(['url' => $start->handle($this->current->id(), (string) $request->user()?->getAuthIdentifier(), ConnectionProvider::Google, 'sheets', SheetsConnection::SUBJECT, 'sheets')]);
        } catch (ConnectionError $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason], 422);
        }
    }

    /** DELETE sheets/connection */
    public function destroy(DisconnectConnection $disconnect): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $disconnect->handle(SheetsConnection::of($this->current->id()) ?? abort(404), byPerson: true);

        return response()->json(['ok' => true]);
    }
}
