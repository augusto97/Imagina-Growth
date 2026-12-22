<?php

declare(strict_types=1);

namespace App\Domain\Payments\Console;

use App\Domain\Payments\Actions\CheckPaymentLink;
use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;

/**
 * Los enlaces de cobro pendientes (0.51.0), cada 10 minutos:
 *
 * - Si el aviso no llegó, se busca el pago en la pasarela (Mercado Pago: por `external_reference`; Wompi, desde 0.69.9:
 *   las transacciones aprobadas entre la creación y el vencimiento del enlace, por `payment_link_id`).
 *   Cada enlace se revisa cada 10 minutos en sus primeras 2 horas y luego cada hora, hasta `LOOKBACK_DAYS` días.
 * - Un enlace pendiente que venció hace más de una hora queda `expired` (si después llega su pago, igual se registra). El de
 *   una cita con un pago en proceso (un PSE) se sigue revisando hasta `PROCESSING_DAYS` días (0.79.0).
 */
final class CheckPaymentLinksCommand extends Command
{
    public const LOOKBACK_DAYS = 7;

    /** Lo que se le da a un pago en proceso antes de dejar de buscarlo. */
    public const PROCESSING_DAYS = 3;

    protected $signature = 'igr:payments:check {--limit=200}';

    protected $description = 'Busca los pagos de los enlaces de cobro sin aviso y vence los enlaces sin pagar';

    public function handle(CurrentWorkspace $current, CheckPaymentLink $check): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $expired = PaymentLink::withoutWorkspaceScope()->where('status', 'pending')->where('expires_at', '<=', now()->subHour())
            ->where(fn ($q) => $q->whereNull('processing_at')->orWhere('processing_at', '<=', now()->subDays(self::PROCESSING_DAYS)))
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
            $current->run($workspace, function () use ($links, $check, &$paid): void {
                $accounts = PaymentAccount::query()->whereIn('id', $links->pluck('payment_account_id')->unique()->all())->get()->keyBy('id');
                foreach ($links as $link) {
                    /** @var PaymentLink $link */
                    $account = $accounts->get($link->payment_account_id);
                    try {
                        if ($check->handle($link, $account)) {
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
