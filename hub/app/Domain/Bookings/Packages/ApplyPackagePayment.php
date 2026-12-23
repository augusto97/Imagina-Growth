<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Entró el pago de un paquete o lo devolvieron (0.83.0, docs/diseno/paquetes-sesiones.md §3 y §6.2). Mira cómo está el cobro, no quién
 * avisó: repetirlo, o que los avisos lleguen al revés, no cambia nada.
 *
 * - Pagado: la compra queda activa y la persona recibe su mensaje. También si pagó tarde un enlace vencido o anulado: pagó, así
 *   que lo tiene; si mientras tanto compró el mismo con otro enlace, se avisa al equipo.
 * - Devuelto por la pasarela: las disponibles quedan en 0. Las citas que ya agendó no se cancelan solas; se avisa cuántas hay.
 */
final class ApplyPackagePayment implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [5, 20, 60, 180];

    /** @param  string|null  $userId  quien marcó la devolución a mano; null: lo dijo la pasarela */
    public function __construct(public string $workspaceIdValue, public string $linkId, public ?string $userId = null)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(PackageLedger $ledger, PackageNotifier $notifier, RecordAuditLog $audit): void
    {
        $ws = Workspace::query()->find($this->workspaceIdValue);
        $link = $ws !== null ? PaymentLink::query()->whereNotNull('package_purchase_id')->find($this->linkId) : null;
        if ($ws === null || $link === null) {
            return;
        }
        $purchase = PackagePurchase::query()->find($link->package_purchase_id);
        if ($purchase === null) {
            if ($link->status === 'paid') {
                PackageTeamNotice::orphan($ws, $link, Decimal::of((string) $link->paid_amount)); // borraron a la persona antes de que llegara su pago
            }

            return;
        }
        if ($link->status === 'paid') {
            if ($purchase->payment_link_id === null) {
                $purchase->forceFill(['payment_link_id' => $link->id])->save(); // la venta se cortó justo después de crear el enlace
            }
            if ($ledger->open($purchase, $link->paid_at ?? CarbonImmutable::now())) {
                $audit->handle('package.sold', $purchase, ['package' => $purchase->name, 'link' => $link->publicId(), 'amount' => Decimal::of((string) $link->paid_amount), 'currency' => $link->currency], $ws->id);
            } elseif ($purchase->refresh()->status === 'refunded') {
                return;
            }
            // Si un intento se cortó después de activarla, esto se completa en el siguiente: cada mensaje y evento sale una vez.
            PackageEvents::purchased($ws, $purchase);
            $notifier->bought($ws, $purchase, $link);
            if (self::newer($purchase)) {
                PackageTeamNotice::boughtTwice($ws, $purchase);
            }

            return;
        }
        if ($link->status !== 'refunded') {
            return;
        }
        $scheduled = PackagePresenter::scheduled($purchase);
        if (! $ledger->refund($purchase, Decimal::of((string) ($link->paid_amount ?? $link->amount)), $this->userId)) {
            return;
        }
        $audit->handle('package.refunded', $purchase, ['package' => $purchase->name, 'amount' => $purchase->refunded_amount, 'currency' => $purchase->currency, 'scheduled' => $scheduled], $ws->id, null, $this->userId);
        if ($scheduled > 0) {
            PackageTeamNotice::refundedWithAppointments($ws, $purchase, $scheduled);
        }
    }

    /** ¿Ya había comprado el mismo con un enlace que salió después? */
    private static function newer(PackagePurchase $p): bool
    {
        return PackagePurchase::query()->where('contact_id', $p->contact_id)->where('package_id', $p->package_id)->whereKeyNot($p->id)
            ->whereIn('status', ['active', 'used'])->where('created_at', '>=', $p->created_at)->exists();
    }
}
