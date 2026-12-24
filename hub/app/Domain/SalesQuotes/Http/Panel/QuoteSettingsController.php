<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Http\Panel;

use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Panel\QuoteAccess;
use App\Domain\SalesQuotes\Send\QuoteTemplate;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Los ajustes de las cotizaciones (0.92.0, docs/diseno/venta-en-el-chat.md §2.1): los impuestos, las condiciones, desde qué número siguen, el código antes de
 * aceptar, si aceptar gana el lead, cómo pagar sin pasarela y la plantilla de WhatsApp. Los lee quien usa el embudo; los cambia quien administra los servicios.
 */
final class QuoteSettingsController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function show(): JsonResponse
    {
        Gate::authorize('ws.useLeads');

        return response()->json($this->state());
    }

    public function update(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $ws = $this->current->get();
        $before = QuoteSettings::for($ws);
        QuoteSettings::save($ws, $request->validate(QuoteSettings::rules(), QuoteSettings::messages()));
        $after = QuoteSettings::for($ws);
        $changed = array_filter($after, fn (mixed $v, string $k): bool => $before[$k] !== $v, ARRAY_FILTER_USE_BOTH);
        if ($changed !== []) {
            // De los textos largos, solo que cambiaron.
            $texts = array_intersect_key($changed, ['terms' => 0, 'pay_by_hand' => 0]);
            $values = array_diff_key($changed, $texts);
            $audit->handle('sales_quote.settings_updated', null, array_filter(['before' => array_intersect_key($before, $values), 'after' => $values, 'fields' => array_keys($texts)]), $ws->id, null, QuoteAccess::userId());
        }

        return response()->json($this->state());
    }

    /** POST sales-quotes/settings/template — crea «Tu cotización está lista» y la manda a que Meta la apruebe. No le manda nada a ningún cliente. */
    public function template(QuoteTemplate $template): JsonResponse
    {
        Gate::authorize('ws.manageServices');
        $template->request($this->current->get(), QuoteAccess::userId());

        return response()->json($this->state());
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $ws = $this->current->get();
        $settings = QuoteSettings::for($ws);
        $account = PaymentAccount::preferred();
        $last = (int) SalesQuote::query()->max('number');

        return [
            'settings' => $settings,
            'next_number' => max($last + 1, $settings['first_number']),
            'last_number' => $last > 0 ? $last : null,
            'template' => QuoteTemplate::status($ws),
            'gateway' => $account !== null && $account->isActive() ? ['provider' => PaymentTexts::provider($account->provider), 'currency' => strtoupper($account->currency)] : null,
            'can_edit' => Gate::allows('ws.manageServices'),
        ];
    }
}
