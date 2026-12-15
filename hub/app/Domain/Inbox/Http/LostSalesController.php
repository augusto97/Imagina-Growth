<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Http;

use App\Domain\Inbox\LostSales\LostSales;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * «Ventas que se quedaron en los chats» (0.50.0): cuántas, cuánto valían, por qué y cuántas se recuperaron con un
 * mensaje. Solo cifras; la lista de personas sale de «Escribirles uno por uno». Pide lo mismo que esa lista: ver todos
 * los contactos (son de toda la base) y usar la bandeja.
 */
final class LostSalesController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET inbox/lost-sales?days=30 */
    public function show(Request $request, LostSales $lostSales): JsonResponse
    {
        Gate::authorize('ws.viewAllContacts');
        Gate::authorize('ws.useInbox');
        $days = $request->validate(['days' => ['nullable', 'integer', 'in:'.implode(',', LostSales::RANGES)]])['days'] ?? LostSales::DAYS;

        return response()->json(['data' => $lostSales->summary($this->current->get(), (int) $days) + ['ranges' => LostSales::RANGES, 'causes' => LostSales::CAUSES]]);
    }
}
