<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Illuminate\Support\Facades\DB;

/**
 * Lo que una cotización aceptada le hace a su lead (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): toma su valor y, si el negocio lo prende,
 * queda ganado sin esperar el pago (`win_on_accept`). Si pagan, lo gana el pago (`SettlePaymentLink`, `LeadMoney`).
 */
final class QuoteLead
{
    public static function accepted(Workspace $ws, SalesQuote $quote): void
    {
        if ($quote->lead_id === null || $quote->status !== 'accepted' || strtoupper($quote->currency) !== strtoupper($ws->currency ?: 'COP')) {
            return; // el embudo se lleva en la moneda del negocio
        }
        // Con varias aceptadas, el negocio con esa persona es la suma.
        $value = Decimal::of((string) SalesQuote::query()->where('lead_id', $quote->lead_id)->where('status', 'accepted')->where('currency', $quote->currency)->sum('total'));
        $lead = DB::transaction(function () use ($quote, $value): ?Lead {
            $lead = Lead::query()->lockForUpdate()->find($quote->lead_id);
            if ($lead === null) {
                return null;
            }
            // Uno que ya ganó el equipo o un pedido conserva lo suyo: ese mes ya se contó. El que ganó un pago cuenta lo que entra.
            $open = $lead->won_at === null || $lead->won_by_payment || (float) ($lead->value_ws ?? 0) <= 0;
            if ($open && $lead->won_order_id === null && Decimal::of((string) ($lead->value_ws ?? '0')) !== $value) {
                $lead->value_ws = $value;
                $lead->save();
                LeadActivity::log($lead, 'value', 'system', ['value' => $value, 'quote' => $quote->number]);
            }

            return $lead;
        });
        $won = $lead !== null && $lead->isOpen() && QuoteSettings::for($ws)['win_on_accept'] ? Pipelines::firstOfKind(Pipelines::for($lead), 'won') : null;
        if ($lead !== null && $won !== null) {
            app(ChangeLeadStage::class)->handle($ws, $lead, $won, 'system', 'system', $value, why: (string) __('Aceptó la :quote', ['quote' => mb_strtolower(QuoteTexts::numbered($quote))]));
        }
    }
}
