<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Payments\Actions\ReversePaymentLink;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Una persona del equipo devolvió un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §6.2). El dinero lo devuelve ella, en la pasarela
 * o en el negocio: aquí se anota cuánto fue, las disponibles quedan en 0 y la venta baja en esa cantidad en todas las cifras.
 *
 * - Devolvió todo: el cobro queda «devuelto», como si lo hubiera avisado la pasarela.
 * - Devolvió una parte: el cobro sigue pagado por lo que se quedó el negocio (`ReversePaymentLink::part`).
 * - Lo que la pasarela ya había avisado como devuelto (0.84.0) no se pide otra vez y suma en lo devuelto de esa compra.
 * - Las citas que ya agendó con el paquete no se cancelan solas.
 */
final class RefundPackage
{
    public function __construct(private readonly PackageLedger $ledger, private readonly ReversePaymentLink $reverse, private readonly RecordAuditLog $audit) {}

    /**
     * @param  string  $amount  lo que se devolvió; «0» si solo se cierra el paquete
     *
     * @throws InvalidArgumentException todavía no lo paga o ya se devolvió
     * @throws ValidationException el valor pasa de lo que pagó
     */
    public function handle(Workspace $ws, PackagePurchase $purchase, string $amount, ?string $reason, string $userId): void
    {
        $amount = Decimal::of($amount);
        DB::transaction(function () use ($purchase, $amount, $reason, $userId): void {
            $row = PackagePurchase::query()->lockForUpdate()->findOrFail($purchase->id);
            if ($row->status === 'pending') {
                throw new InvalidArgumentException(__('Todavía no lo ha pagado.'));
            }
            if ($row->status === 'refunded') {
                throw new InvalidArgumentException(__('Este paquete ya se devolvió.'));
            }
            $kept = PackagePrices::kept($row);
            if ((float) $amount < 0 || (float) $amount > (float) $kept) {
                throw ValidationException::withMessages(['amount' => __('Escribe un valor que no pase de lo que pagó.')]);
            }
            $this->ledger->refund($purchase, Decimal::add($amount, PackagePrices::returned($row)), $userId, $reason);
            $link = $row->payment_link_id !== null ? PaymentLink::query()->find($row->payment_link_id) : null;
            if ($link === null || $link->status !== 'paid' || (float) $amount <= 0) {
                return;
            }
            $done = Decimal::equals($amount, $kept) ? $this->reverse->byTeam($link, $userId) : $this->reverse->part($link, $amount, $userId);
            if (! $done) {
                throw new InvalidArgumentException(__('El cobro cambió mientras tanto. Inténtalo de nuevo.'));
            }
        });
        $this->audit->handle('package.refunded', $purchase, ['package' => $purchase->name, 'amount' => $amount, 'currency' => $purchase->currency,
            'scheduled' => PackagePresenter::scheduled($purchase), 'reason' => $reason !== null ? mb_substr($reason, 0, 200) : null], $ws->id, null, $userId);
    }
}
