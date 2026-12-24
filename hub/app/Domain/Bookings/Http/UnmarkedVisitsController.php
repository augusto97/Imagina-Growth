<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http;

use App\Domain\Bookings\Actions\MarkVisits;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Queries\UnmarkedVisits;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Las citas que ya pasaron y nadie dijo si la persona llegó (0.94.0): verlas, marcar varias a la vez y deshacer. */
final class UnmarkedVisitsController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET bookings/unmarked */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.useLeads');

        return response()->json(UnmarkedVisits::list($this->current->get()));
    }

    /** POST bookings/unmarked — `marks`: quién llegó y quién no; `write_old`: escribirles también a las de hace más de una semana */
    public function mark(Request $request, MarkVisits $marks): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate([
            'marks' => ['required', 'array', 'min:1', 'max:'.MarkVisits::MAX], 'marks.*.id' => ['required', 'string', 'max:40'], 'marks.*.arrived' => ['required', 'boolean'],
            'write_old' => ['sometimes', 'boolean'],
        ]);
        $arrived = [];
        foreach ($data['marks'] as $m) {
            $arrived[PrefixedId::decode(Appointment::ID_PREFIX, $m['id']) ?? $m['id']] = (bool) $m['arrived'];
        }

        return response()->json($marks->handle($this->current->get(), $arrived, (bool) ($data['write_old'] ?? false)));
    }

    /** POST bookings/unmarked/undo */
    public function undo(Request $request, MarkVisits $marks): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['undo' => ['required', 'string', 'max:60000']]);

        return response()->json(['undone' => $marks->undo($this->current->get(), $data['undo'])]);
    }
}
