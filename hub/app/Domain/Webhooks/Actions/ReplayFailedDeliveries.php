<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Actions;

use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Webhooks\Support\WebhookBacklog;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * «Reenviar los que fallaron desde…» (0.80.0): los eventos que un webhook nunca recibió bien ni tiene pendientes vuelven a
 * la fila con el mismo cuerpo, y salen de a poco como lo guardado en un corte (`WebhookBacklog`). Repetirlo no los duplica:
 * los que ya están en la fila no se cuentan. El cuerpo se copia cifrado, sin abrirlo.
 */
final class ReplayFailedDeliveries
{
    /** Los más viejos primero; si hay más, se vuelve a tocar el botón cuando estos salgan. */
    public const MAX = 5000;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @return int cuántos eventos volvieron a la fila */
    public function handle(WebhookSubscription $sub, CarbonInterface $since): int
    {
        $last = DB::table('webhook_deliveries')->where('workspace_id', $sub->workspace_id)->where('subscription_id', $sub->id)
            ->where('created_at', '>=', $since->utc()->format('Y-m-d H:i:s'))->where('kind', '!=', 'ping')
            ->groupBy('event_id')->selectRaw('MAX(id) AS id')
            ->havingRaw('COALESCE(SUM(status_code BETWEEN 200 AND 299), 0) = 0')
            ->havingRaw('SUM(status_code IS NULL AND (error IS NULL OR error = ?)) = 0', [WebhookBacklog::HELD])
            ->havingRaw('MAX(attempt) < 255')
            ->orderBy('id')->limit(self::MAX)->pluck('id')->all();
        $now = now()->startOfSecond();
        $queued = 0;
        foreach (array_chunk($last, 500) as $ids) {
            $queued += DB::table('webhook_deliveries')->insertOrIgnoreUsing(
                ['workspace_id', 'subscription_id', 'event', 'event_id', 'contact_id', 'payload', 'attempt', 'kind', 'error', 'created_at'],
                DB::table('webhook_deliveries')->where('workspace_id', $sub->workspace_id)->whereIn('id', $ids)
                    ->select(['workspace_id', 'subscription_id', 'event', 'event_id', 'contact_id', 'payload'])
                    ->selectRaw("attempt + 1, 'retry', ?, ?", [WebhookBacklog::HELD, $now->format('Y-m-d H:i:s')]),
            );
        }
        if ($queued > 0) {
            WebhookBacklog::mark($sub->id, $now);
            $this->audit->handle('webhook.replayed', $sub, ['host' => parse_url($sub->url, PHP_URL_HOST), 'since' => $since->toIso8601String(), 'events' => $queued], $sub->workspace_id);
        }

        return $queued;
    }
}
