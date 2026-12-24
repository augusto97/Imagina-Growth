<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Http\Panel;

use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\SalesQuotes\Panel\QuoteList;
use App\Domain\SalesQuotes\Panel\QuoteStrip;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Embudo → Cotizaciones y las de una persona (0.92.0, docs/diseno/venta-en-el-chat.md §2.4). Cada quien ve las suyas (`QuoteAccess`). */
final class QuoteListController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET sales-quotes {state?, period?, q?, owner?, page?} */
    public function index(Request $request, QuoteList $list): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate([
            'state' => ['sometimes', Rule::in(QuoteList::STATES)],
            'period' => ['sometimes', Rule::in(QuoteList::PERIODS)],
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'owner' => ['sometimes', 'nullable', 'string', 'max:40'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
        ]);
        $filters = ['state' => (string) ($data['state'] ?? 'waiting'), 'period' => (string) ($data['period'] ?? 'month'), 'q' => (string) ($data['q'] ?? ''), 'owner' => isset($data['owner']) ? (string) $data['owner'] : null];

        return response()->json($list->page($this->current->get(), $filters, (int) ($data['page'] ?? 1)));
    }

    /** GET contacts/{contact}/sales-quotes — `live`, las que todavía piden algo (la franja del lead); `data`, las últimas de esa persona. */
    public function ofContact(string $contact, QuoteStrip $strip): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $person = ContactAccess::find($contact);

        return response()->json(['live' => $strip->of($person->id), 'data' => $strip->all($person->id)]);
    }
}
