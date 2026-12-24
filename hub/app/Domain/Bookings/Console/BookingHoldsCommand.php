<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Console;

use App\Domain\Bookings\Balance\ApplyBalancePayment;
use App\Domain\Bookings\Contracts\BookingChatMessages;
use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Holds\ConfirmPaidHold;
use App\Domain\Bookings\Holds\RefundPaidBooking;
use App\Domain\Bookings\Holds\ReviewHold;
use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Payments\Actions\ApplyGatewayPayment;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Las horas apartadas que esperan un pago, cada minuto (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.3): recuerda 10
 * minutos antes, suelta las que se vencen (o las guarda un poco más si el pago está en proceso) y repite lo que se haya
 * quedado a medias si un aviso o un trabajo se perdió. Una falla con una no detiene las demás.
 */
final class BookingHoldsCommand extends Command
{
    /** Cuántos días atrás busca un pago que llegó y no se confirmó. */
    private const REPAIR_DAYS = 10;

    protected $signature = 'igr:bookings:holds {--limit=50 : Cuántas revisa en la pasarela por vuelta}';

    protected $description = 'Recuerda, suelta y confirma las horas apartadas que esperan un pago';

    public function handle(CurrentWorkspace $current, ReviewHold $review, BookingChatMessages $chat): int
    {
        $done = ['reminded' => 0, 'expired' => 0, 'extended' => 0, 'repaired' => 0];

        // Un poco antes de que se acabe: si hay un PSE en proceso, se guarda sin que la hora quede libre ni un momento.
        $this->each($current, BookingHold::withoutWorkspaceScope()->where('status', 'held')->where('held_until', '<=', now()->addMinute())
            ->orderBy('held_until')->limit(max(1, (int) $this->option('limit')))->get(), function (Workspace $ws, BookingHold $hold) use ($review, &$done): void {
                $result = $review->handle($ws, $hold);
                if ($result !== null) {
                    $done[$result]++;
                }
            });

        $before = (int) config('igr-bookings.holds.remind_min', 10);
        $this->each($current, BookingHold::withoutWorkspaceScope()->where('status', 'held')->where('held_until', '>', now())->whereNull('reminded_at')->whereNull('extended_at')
            ->whereNotNull('payment_link_id')->whereBetween('pay_until', [now()->addMinutes(intdiv($before, 2)), now()->addMinutes($before)])
            ->orderBy('held_until')->limit(200)->get(), function (Workspace $ws, BookingHold $hold) use ($chat, &$done): void {
                // Se marca antes: si algo falla, mejor un recordatorio menos que dos.
                $hold->forceFill(['reminded_at' => now()])->save();
                $link = PaymentLink::query()->find($hold->payment_link_id);
                $term = $hold->created_at?->diffInMinutes($hold->pay_until) ?? 0;
                if ($link !== null && $link->status === 'pending' && $link->processing_at === null && $term >= (int) config('igr-bookings.holds.remind_from_min', 30) - 1
                    && $chat->reminder($ws, $hold, $link)) {
                    $done['reminded']++;
                }
            });

        $done['repaired'] = $this->repair();
        $this->line(sprintf('%d recordatorios, %d vencidas, %d con más tiempo, %d retomadas.', $done['reminded'], $done['expired'], $done['extended'], $done['repaired']));

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, BookingHold>  $holds
     * @param  callable(Workspace, BookingHold): void  $work
     */
    private function each(CurrentWorkspace $current, Collection $holds, callable $work): void
    {
        foreach ($holds->groupBy('workspace_id') as $workspaceId => $group) {
            $workspace = Workspace::query()->find((string) $workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($workspace, $group, $work): void {
                foreach ($group as $hold) {
                    try {
                        $work($workspace, $hold);
                    } catch (BookingBusy) {
                        continue; // otro proceso la está cambiando: en la vuelta siguiente
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        }
    }

    /**
     * Citas cuyo saldo no cuadra con sus pagos (0.82.0): entró uno, o lo devolvieron, y la agenda no lo vio. La cuenta entera la
     * hace `BalanceBook`; aquí solo se buscan las que tienen un movimiento reciente.
     */
    private function balances(CarbonInterface $wait): int
    {
        $rows = DB::table('appointments as a')->whereNotNull('a.total')
            ->leftJoin('payment_links as l', fn ($j) => $j->on('l.workspace_id', '=', 'a.workspace_id')->on('l.balance_for', '=', 'a.id')->where('l.status', 'paid')->whereNotNull('l.counts_in'))
            ->whereIn('a.id', DB::table('payment_links')->select('balance_for')->whereNotNull('balance_for')->where('updated_at', '>=', now()->subDays(self::REPAIR_DAYS))->where('updated_at', '<=', $wait))
            ->groupBy('a.workspace_id', 'a.id', 'a.balance_paid')->havingRaw('ABS(a.balance_paid - COALESCE(SUM(l.paid_amount + COALESCE(l.refunded_amount, 0)), 0)) > ?', [(float) ApplyGatewayPayment::TOLERANCE])
            ->limit(100)->get(['a.workspace_id', 'a.id']);
        foreach ($rows as $row) {
            ApplyBalancePayment::dispatch((string) $row->workspace_id, (string) $row->id);
        }

        return $rows->count();
    }

    /** Pagadas que nadie confirmó, confirmadas a las que les faltó un paso y devoluciones que la agenda no vio. */
    private function repair(): int
    {
        $since = now()->subDays(self::REPAIR_DAYS);
        $wait = now()->subMinutes(2); // lo que está en curso ahora mismo no se toca
        $paid = DB::table('booking_holds as h')->join('payment_links as l', fn ($j) => $j->on('l.workspace_id', '=', 'h.workspace_id')->on('l.booking_id', '=', 'h.id'))
            ->where('l.status', 'paid')->where('l.updated_at', '<=', $wait)
            ->whereIn('h.status', ConfirmPaidHold::PENDING)->where('h.held_until', '>=', $since)->limit(100)->get(['l.workspace_id', 'l.id']);
        $unfinished = DB::table('booking_holds as h')->join('payment_links as l', 'l.id', '=', 'h.payment_link_id')
            ->where('l.status', 'paid')->whereIn('h.status', ['booked', 'unplaced'])->whereNull('h.finished_at')->where('h.updated_at', '<=', $wait)
            ->where('h.held_until', '>=', $since)->limit(100)->get(['l.workspace_id', 'l.id']);
        foreach ($paid->concat($unfinished) as $link) {
            ConfirmPaidHold::dispatch((string) $link->workspace_id, (string) $link->id);
        }
        $refunded = DB::table('payment_links as l')->where('l.status', 'refunded')->where('l.created_at', '>=', now()->subDays(90))->whereNotNull('l.booking_id')
            ->where('l.updated_at', '<=', $wait)->where(fn ($q) => $q
            ->whereExists(fn ($q) => $q->from('appointments as a')->whereColumn('a.id', 'l.booking_id')->whereColumn('a.payment_link_id', 'l.id')
                // La que ya sabe que le devolvieron el anticipo y espera lo del saldo (0.82.0) no se repite, salvo que con eso ya saliera la parte
                // que se acordó devolver (0.85.0).
                ->where(fn ($q) => $q->where('a.payment_status', 'paid')->orWhere(fn ($q) => $q->where('a.payment_status', 'refund_due')
                    ->where(fn ($q) => $q->where('a.balance_paid', '<=', 0)->orWhereColumn('a.refund_agreed', '<=', 'l.paid_amount')))))
            ->orWhereExists(fn ($q) => $q->from('booking_holds as h')->whereColumn('h.id', 'l.booking_id')->whereColumn('h.payment_link_id', 'l.id')->whereIn('h.status', ['held', 'unplaced'])))
            ->limit(100)->get(['l.workspace_id', 'l.id']);
        foreach ($refunded as $link) {
            RefundPaidBooking::dispatch((string) $link->workspace_id, (string) $link->id);
        }

        $balances = $this->balances($wait);

        return $paid->count() + $unfinished->count() + $refunded->count() + $balances;
    }
}
