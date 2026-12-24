<?php

declare(strict_types=1);

namespace App\Domain\Payments\Watches;

use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Flows\Graph\Durations;
use App\Domain\Flows\Watches\RemindsMoney;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentLinkEvents;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Un enlace de pago que sigue sin pagarse (0.93.0). Cuenta desde que se creó. Los mismos de `PaymentLink::live`, y ninguno de estos, porque
 * recordarlo confunde o le cobra a quien ya pagó:
 *
 * - el que tiene un pago en proceso, el que recibió una parte o el que alguien está revisando;
 * - el de una hora apartada: la agenda ya le avisa y la suelta;
 * - el de un saldo que ya no se debe;
 * - el que tiene otro más nuevo por lo mismo, o que se pagó por otro lado: con otro enlace de lo mismo o de esa cotización, o en el negocio
 *   (lo que el equipo anota a mano);
 * - el de un lead que desde entonces se perdió, o que se ganó sin que fuera por un enlace: compró en la tienda o el equipo cerró la venta.
 */
final class PaymentLinkUnpaid implements RemindsMoney
{
    public const KEY = 'payment_link_unpaid';

    public function key(): string
    {
        return self::KEY;
    }

    public function subject(): string
    {
        return 'payment_link';
    }

    public function direction(): string
    {
        return self::AFTER;
    }

    public function span(): array
    {
        return ['units' => ['hours', 'days'], 'min' => 3600, 'max' => 30 * 86400, 'value' => 1, 'unit' => 'days'];
    }

    public function businessHours(): bool
    {
        return false;
    }

    public function available(Workspace $workspace): bool
    {
        return PaymentAccount::query()->where('status', 'active')->exists();
    }

    public function settings(Workspace $workspace, array $raw, array &$errors): array
    {
        return [];
    }

    public function choices(Workspace $workspace): array
    {
        return [];
    }

    public function alongside(Workspace $workspace): array
    {
        return [
            ['text' => __('Desde «Cobros» se le puede recordar a mano. El día que alguien lo haga, esta automatización no le manda otro recordatorio.'), 'action' => __('Ver los cobros'), 'path' => 'cobros'],
            ['text' => __('Un enlace dura :time, si no se elige otra cosa al cobrar. Cuando se vence, ya no entra aquí.', ['time' => Durations::words(Durations::of(CreatePaymentLink::DEFAULT_HOURS * 3600))]), 'action' => null, 'path' => null],
        ];
    }

    public function data(): array
    {
        return ['cobro', 'cobro_pendiente'];
    }

    public function reminderTable(): string
    {
        return 'payment_links';
    }

    public function like(): string
    {
        return 'payment_link.expired';
    }

    public function waiting(Workspace $workspace, array $settings, ?array $only = null): Builder
    {
        $query = DB::table('payment_links as l')->where('l.workspace_id', $workspace->id)->where('l.status', 'pending')
            ->whereNotNull('l.contact_id')->whereNotNull('l.url')->whereNull('l.booking_id')
            ->whereNull('l.processing_at')->whereNull('l.review_reason')->whereNull('l.received_amount')
            ->where(fn (Builder $q) => $q->whereNull('l.expires_at')->orWhere('l.expires_at', '>', now()))
            ->where(fn (Builder $q) => $q->whereNull('l.balance_for')->orWhereExists(fn (Builder $a) => $a->selectRaw('1')->from('appointments')
                ->whereColumn('appointments.id', 'l.balance_for')->where('appointments.balance_due', '>', 0)))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('payment_links as o')->whereColumn('o.workspace_id', 'l.workspace_id')->whereColumn('o.contact_id', 'l.contact_id')
                ->whereColumn('o.id', '<>', 'l.id')->where(fn (Builder $w) => $w->where(fn (Builder $newer) => self::newer($newer))->orWhere(fn (Builder $paid) => self::paidElsewhere($paid))))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('leads')->whereColumn('leads.id', 'l.lead_id')->where(fn (Builder $w) => $w->whereColumn('leads.lost_at', '>=', 'l.created_at')
                ->orWhere(fn (Builder $won) => $won->whereColumn('leads.won_at', '>=', 'l.created_at')->where('leads.won_by_payment', false))));
        ContactRelationship::onlyBusiness($query, 'l.contact_id');
        if ($only !== null) {
            $query->whereIn('l.id', $only);
        }

        return $query->select(['l.id as thing_id', 'l.contact_id', 'l.created_at as since'])->selectRaw('NULL AS born, NULL AS site_id');
    }

    public function props(Workspace $workspace, array $ids): array
    {
        $out = [];
        foreach (PaymentLink::query()->whereKey($ids)->get() as $link) {
            $out[$link->id] = PaymentLinkEvents::props($link);
        }

        return $out;
    }

    public function words(string $time): string
    {
        return __('un enlace de pago lleve :time sin pagarse', ['time' => $time]);
    }

    public function why(string $time): string
    {
        return __('El enlace llevaba :time sin pagarse', ['time' => $time]);
    }

    public function ended(Workspace $workspace, string $thing, CarbonImmutable $since): ?array
    {
        $row = DB::table('payment_links')->where('workspace_id', $workspace->id)->where('id', $thing)->first(['status', 'paid_at', 'expires_at', 'processing_at', 'review_reason', 'received_amount', 'contact_id', 'concept', 'created_at']);
        if ($row === null) {
            return null;
        }
        $now = now()->toDateTimeString();

        return match (true) {
            $row->status === 'paid' => ['paid', $row->paid_at !== null ? (string) $row->paid_at : null],
            $row->status !== 'pending' => ['link_cancelled', null],
            $row->processing_at !== null => ['paying', (string) $row->processing_at],
            $row->review_reason !== null || $row->received_amount !== null => ['paid_part', null],
            $row->expires_at !== null && $row->expires_at <= $now => ['link_expired', (string) $row->expires_at],
            default => ['paid_elsewhere', null],
        };
    }

    /** Le mandaron otro por lo mismo: el que vale es el último. */
    private static function newer(Builder $query): void
    {
        $query->whereIn('o.status', ['pending', 'paid'])->whereColumn('o.concept', 'l.concept')
            ->where(fn (Builder $w) => $w->whereColumn('o.created_at', '>', 'l.created_at')->orWhere(fn (Builder $same) => $same->whereColumn('o.created_at', 'l.created_at')->whereColumn('o.id', '>', 'l.id')));
    }

    /** Desde que se creó, esa persona ya pagó lo mismo de otra forma. */
    private static function paidElsewhere(Builder $query): void
    {
        $query->where('o.status', 'paid')->whereColumn('o.paid_at', '>=', 'l.created_at')
            ->where(fn (Builder $w) => $w->whereColumn('o.concept', 'l.concept')->orWhere('o.provider', PaymentLink::MANUAL)->orWhereColumn('o.sales_quote_id', 'l.sales_quote_id'));
    }
}
