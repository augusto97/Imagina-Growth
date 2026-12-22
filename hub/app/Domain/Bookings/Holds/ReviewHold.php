<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Holds;

use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Support\SlotFinder;
use App\Domain\Payments\Actions\CheckPaymentLink;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Jobs\CancelLinkAtGateway;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Se acaba el tiempo de una hora apartada (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.3). Antes de soltarla se le
 * pregunta a la pasarela (fuera de los candados), por si el aviso se perdió:
 *
 * - Pagó → `ConfirmPaidHold` ya quedó en camino.
 * - Tiene un pago en proceso (un PSE) → se guarda 30 minutos más, una sola vez y si nadie tomó esa hora entre tanto.
 * - Nada, o la pasarela no responde → vence. Si el pago llega después, no se pierde.
 *
 * Vencer y confirmar usan el mismo candado del apartado: gana uno y el otro ve el estado nuevo.
 */
final class ReviewHold
{
    public function __construct(
        private readonly CheckPaymentLink $check,
        private readonly SlotFinder $slots,
        private readonly HoldNotifier $tell,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @return 'expired'|'extended'|null null: sigue como estaba (le queda tiempo, ya pagó o cambió de estado)
     *
     * @throws BookingBusy otro proceso la está cambiando; se revisa en la vuelta siguiente
     */
    public function handle(Workspace $ws, BookingHold $hold): ?string
    {
        $link = $hold->payment_link_id !== null ? PaymentLink::query()->find($hold->payment_link_id) : null;
        if ($link !== null && in_array($link->status, ['pending', 'expired'], true)) {
            try {
                if ($this->check->handle($link)) {
                    return null;
                }
            } catch (PaymentGatewayException) {
                // No se deja la hora ocupada por una pasarela caída: el pago tardío y la reparación lo resuelven.
            }
        }

        return AgendaLock::hold($hold->id, function () use ($ws, $hold, $link): ?string {
            $hold->refresh();
            $link?->refresh();
            if ($hold->status !== 'held' || $link?->status === 'paid') {
                return null;
            }
            if ($link?->processing_at !== null && $hold->extended_at === null && $this->extend($ws, $hold)) {
                $this->tell->extended($ws, $hold);

                return 'extended';
            }
            if ($hold->held_until->isFuture()) {
                return null;
            }
            // La condición va en la misma escritura: si alguien la movió o la soltó, no se toca.
            if (BookingHold::query()->whereKey($hold->id)->where('status', 'held')->where('held_until', '<=', now())->update(['status' => 'expired', 'updated_at' => now()]) === 0) {
                return null;
            }
            $hold->refresh();
            CancelLinkAtGateway::for($ws->id, $hold->payment_link_id);
            $this->audit->handle('booking_hold.expired', $hold, ['price' => $hold->price, 'currency' => $hold->currency], $ws->id);
            $this->leadNote($hold);
            $this->tell->expired($ws, $hold);

            return 'expired';
        });
    }

    private function extend(Workspace $ws, BookingHold $hold): bool
    {
        $start = CarbonImmutable::instance($hold->starts_at);
        $service = BookingService::query()->find($hold->service_id);
        if ($service === null || $start->isPast()) {
            return false;
        }

        return AgendaLock::run($ws->id, function () use ($hold, $service, $start): bool {
            // Si ya había pasado su tiempo, la hora estuvo libre un momento: pudo tomarla otra persona.
            if (! $hold->isLive() && $this->slots->ignoring($hold)->clashes($service, $start, $hold->staff_id)) {
                return false;
            }
            $until = CarbonImmutable::now()->addMinutes((int) config('igr-bookings.holds.extend_min', 30))->min($start);
            $hold->forceFill([
                'pay_until' => $until, 'held_until' => $until->addMinutes((int) config('igr-bookings.holds.margin_min', 5))->min($start), 'extended_at' => now(),
            ])->save();

            return true;
        });
    }

    /** «Apartó una hora y no pagó» en la historia de su lead: es una buena persona para llamar. */
    private function leadNote(BookingHold $hold): void
    {
        $lead = $hold->lead_id !== null ? Lead::query()->find($hold->lead_id) : null;
        if ($lead !== null) {
            LeadActivity::log($lead, 'note', 'system', ['body' => encrypt(__('Apartó una hora y no pagó.'))]);
        }
    }
}
