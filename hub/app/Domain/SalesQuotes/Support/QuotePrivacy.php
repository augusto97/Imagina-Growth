<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Support;

use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteItem;
use Illuminate\Support\Facades\DB;

/**
 * Las cotizaciones cuando una persona pide sus datos o que los borren (0.92.0, docs/cumplimiento.md §9). Corre con el espacio de trabajo
 * activo.
 */
final class QuotePrivacy
{
    private const ERASED = '—';

    /**
     * Las que se le mandaron, como ella las ve, y lo que contestó. Un borrador es un apunte del negocio: no va.
     *
     * @param  list<string>  $contactIds
     * @return list<array<string, mixed>>
     */
    public static function export(array $contactIds): array
    {
        $quotes = SalesQuote::query()->whereIn('contact_id', $contactIds)->whereNotNull('sent_at')->with('items')->orderBy('sent_at')->orderBy('id')->get();

        return array_values($quotes->map(fn (SalesQuote $q): array => [
            'number' => $q->number, 'title' => $q->title, 'status' => $q->state(), 'sent_at' => $q->sent_at?->toIso8601String(), 'valid_until' => $q->valid_until?->toDateString(),
            'items' => array_values($q->items->map(fn (SalesQuoteItem $i): array => ['name' => $i->name, 'detail' => $i->detail, 'quantity' => $i->quantity, 'unit' => $i->unit,
                'price' => $i->price, 'optional' => $i->optional, 'chosen' => $i->chosen])->all()),
            'total' => $q->total, 'deposit' => $q->deposit, 'currency' => $q->currency, 'terms' => $q->terms,
            'first_viewed_at' => $q->first_viewed_at?->toIso8601String(), 'views' => $q->views,
            'accepted_at' => $q->accepted_at?->toIso8601String(), 'accepted_name' => $q->accepted_name, 'signed' => $q->signature !== null,
            'declined_at' => $q->declined_at?->toIso8601String(), 'decline_reason' => $q->decline_reason, 'decline_note' => $q->decline_note,
        ])->all());
    }

    /**
     * De las que se mandaron quedan el número, las fechas y los totales, para que las cuentas del negocio sigan iguales: sin a quién, sin
     * qué decían y sin su firma. La que seguía abierta se retira. Los borradores se van enteros.
     *
     * @param  list<string>  $contactIds
     */
    public static function forget(string $workspaceId, array $contactIds): int
    {
        $of = fn () => DB::table('sales_quotes')->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds);
        $in = fn (string $table, array $ids) => DB::table($table)->where('workspace_id', $workspaceId)->whereIn('quote_id', $ids);
        $count = 0;
        foreach (array_chunk($of()->whereNull('sent_at')->pluck('id')->all(), 500) as $drafts) {
            $in('sales_quote_events', $drafts)->delete();
            $in('sales_quote_items', $drafts)->delete();
            $count += DB::table('sales_quotes')->where('workspace_id', $workspaceId)->whereIn('id', $drafts)->delete();
        }
        foreach (array_chunk($of()->pluck('id')->all(), 500) as $sent) {
            $in('sales_quote_events', $sent)->update(['data' => null, 'snapshot' => null]);
            $in('sales_quote_items', $sent)->update(['name' => self::ERASED, 'detail' => null]);
            $count += DB::table('sales_quotes')->where('workspace_id', $workspaceId)->whereIn('id', $sent)->update([
                'status' => DB::raw("CASE WHEN status IN ('sent', 'viewed') THEN 'cancelled' ELSE status END"),
                'contact_id' => null, 'conversation_id' => null, 'lead_id' => null, 'title' => null, 'terms' => null,
                'accepted_name' => null, 'signature' => null, 'accepted_hash' => null, 'decline_note' => null, 'updated_at' => now(),
            ]);
        }

        return $count;
    }
}
