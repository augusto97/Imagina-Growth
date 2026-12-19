<?php

declare(strict_types=1);

namespace App\Domain\Payments\Console;

use App\Domain\Payments\Actions\ApplyGatewayPayment;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\Gateways;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Los enlaces de cobro pendientes (0.51.0), cada 10 minutos:
 *
 * - Si el aviso no llegó, se busca el pago en la pasarela (Mercado Pago: por `external_reference`; Wompi, desde 0.69.9:
 *   las transacciones aprobadas entre la creación y el vencimiento del enlace, por `payment_link_id`).
 *   Cada enlace se revisa cada 10 minutos en sus primeras 2 horas y luego cada hora, hasta `LOOKBACK_DAYS` días.
 * - Un enlace pendiente que venció hace más de una hora queda `expired` (si después llega su pago, igual se registra).
 */
final class CheckPaymentLinksCommand extends Command
{
    public const LOOKBACK_DAYS = 7;

    protected $signature = 'igr:payments:check {--limit=200}';

    protected $description = 'Busca los pagos de los enlaces de cobro sin aviso y vence los enlaces sin pagar';

    public function handle(CurrentWorkspace $current, Gateways $gateways, ApplyGatewayPayment $apply): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $expired = PaymentLink::withoutWorkspaceScope()->where('status', 'pending')->where('expires_at', '<=', now()->subHour())
            ->update(['status' => 'expired', 'updated_at' => now()]);

        $due = PaymentLink::withoutWorkspaceScope()->where('status', 'pending')->whereIn('provider', PaymentAccount::PROVIDERS)
            ->where('created_at', '>=', now()->subDays(self::LOOKBACK_DAYS))->whereNotNull('external_id')
            ->where(fn ($q) => $q->whereNull('checked_at')
                ->orWhere(fn ($q) => $q->where('created_at', '>=', now()->subHours(2))->where('checked_at', '<=', now()->subMinutes(10)))
                ->orWhere('checked_at', '<=', now()->subHour()))
            ->orderBy('checked_at')->limit($limit)->get();
        $paid = 0;
        foreach ($due->groupBy('workspace_id') as $workspaceId => $links) {
            $workspace = Workspace::query()->find($workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($links, $gateways, $apply, &$paid): void {
                $accounts = PaymentAccount::query()->whereIn('id', $links->pluck('payment_account_id')->unique()->all())->get()->keyBy('id');
                foreach ($links as $link) {
                    /** @var PaymentLink $link */
                    $account = $accounts->get($link->payment_account_id);
                    $link->forceFill(['checked_at' => now()])->save();
                    if (! $account instanceof PaymentAccount || ! $account->isActive()) {
                        continue;
                    }
                    try {
                        $payment = $gateways->for($account->provider)->find($account, $link);
                        if ($payment !== null && $apply->handle($account, $payment)?->status === 'paid') {
                            $paid++;
                        }
                    } catch (PaymentGatewayException) {
                        continue;
                    }
                }
            });
        }
        $this->info("expired={$expired} checked={$due->count()} paid={$paid}");

        return self::SUCCESS;
    }
}
