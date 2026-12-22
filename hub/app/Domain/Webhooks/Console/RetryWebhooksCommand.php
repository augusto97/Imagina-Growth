<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Console;

use App\Domain\Webhooks\Jobs\DeliverWebhook;
use App\Domain\Webhooks\Models\WebhookDelivery;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Webhooks\Support\WebhookBacklog;
use Illuminate\Console\Command;

/**
 * Encola los reintentos de webhooks que ya tocan (cada minuto). De los que tienen entregas guardadas (0.80.0), prueba con
 * una si siguen sin responder y suelta las demás, de a poco, cuando ya volvieron.
 */
final class RetryWebhooksCommand extends Command
{
    protected $signature = 'igr:webhooks:retry {--limit=500}';

    protected $description = 'Encola los reintentos de webhooks programados que ya vencieron';

    public function handle(): int
    {
        $due = WebhookDelivery::withoutWorkspaceScope()
            ->whereNotNull('next_attempt_at')->where('next_attempt_at', '<=', now())
            ->whereNull('status_code')->whereNull('error')
            ->orderBy('next_attempt_at')->limit(max(1, (int) $this->option('limit')))->pluck('id');
        $queued = 0;
        foreach ($due as $id) {
            // Se reclama la fila antes de encolar: dos servidores no la envían dos veces.
            $claimed = WebhookDelivery::withoutWorkspaceScope()->whereKey($id)->whereNotNull('next_attempt_at')->update(['next_attempt_at' => null]);
            if ($claimed === 1) {
                DeliverWebhook::dispatch((int) $id);
                $queued++;
            }
        }
        $probes = 0;
        WebhookSubscription::withoutWorkspaceScope()->where('status', '!=', WebhookSubscription::PAUSED)
            ->where(fn ($q) => $q->whereNotNull('backlog_since')->orWhereNotNull('holding_since'))
            ->eachById(function (WebhookSubscription $sub) use (&$queued, &$probes): void {
                if ($sub->holding_since === null) {
                    $queued += WebhookBacklog::drain($sub);
                } else {
                    $probes += WebhookBacklog::probe($sub) ? 1 : 0;
                }
            });
        $this->info("Reintentos encolados: {$queued}. Pruebas a los que no responden: {$probes}");

        return self::SUCCESS;
    }
}
