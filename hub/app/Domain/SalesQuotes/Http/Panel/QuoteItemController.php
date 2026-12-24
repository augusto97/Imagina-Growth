<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Http\Panel;

use App\Domain\Commerce\Models\Product;
use App\Domain\SalesQuotes\Panel\QuoteCatalog;
use App\Domain\SalesQuotes\Panel\QuoteProposal;
use App\Domain\SalesQuotes\Panel\QuoteTarget;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** De dónde salen los renglones (0.92.0): el catálogo, los servicios de la agenda y lo que la persona pidió en el chat. */
final class QuoteItemController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly QuoteCatalog $catalog) {}

    /** GET sales-quotes/items?q=&currency= — sin escribir nada, los servicios y lo que más se vende. */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120']]);

        return response()->json(['data' => $this->catalog->search((string) ($data['q'] ?? ''), $this->currency($request))]);
    }

    /** GET sales-quotes/items/{product}/options — las opciones de un producto con variaciones. */
    public function options(Request $request, string $product): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $model = Product::findByPublicId($product) ?? abort(404);

        return response()->json(['data' => $this->catalog->options($model, $this->currency($request))]);
    }

    /** POST sales-quotes/propose {chat|lead|contact} — con qué empieza. Corre aparte: el editor ya está abierto mientras la IA lee. */
    public function propose(Request $request, QuoteProposal $proposal): JsonResponse
    {
        Gate::authorize('ws.useLeads');
        $for = QuoteTarget::from($request);

        return response()->json($proposal->for($for->contact, $for->chat, $for->lead, $this->currency($request)));
    }

    /** La de la cotización que se está escribiendo; al empezar, la del negocio. */
    private function currency(Request $request): string
    {
        $asked = $request->validate(['currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/']])['currency'] ?? null;

        return strtoupper($asked ?? ($this->current->get()->currency ?: 'COP'));
    }
}
