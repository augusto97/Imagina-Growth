<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Actions;

use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Webhooks\Support\SubscriptionIndex;
use App\Domain\Webhooks\Support\WebhookBacklog;
use Illuminate\Support\Facades\DB;

/**
 * Cómo va el sistema que recibe un webhook (0.80.0, docs/api-publica.md §9.4). Un corte corto no apaga nada:
 *
 * 1. Tras `hold_after_failures` fallos seguidos (o si a una entrega se le acabaron los reintentos y lleva horas sin
 *    responder) deja de enviar y **guarda** (`WebhookBacklog`), y prueba con una entrega cada 5, 15 y después 60 minutos.
 * 2. Si pasa `warn_after_minutes` guardando, avisa por correo a los dueños (una vez por corte).
 * 3. Con la primera respuesta buena vuelve a activa y sale lo guardado.
 * 4. Solo después de `pause_after_hours` guardando sin una sola respuesta buena se pausa, y avisa.
 *
 * Los cambios van en un solo UPDATE: varias entregas a la vez no se pisan la cuenta.
 */
final class TrackWebhookHealth
{
    /** Horas sin una respuesta buena para guardar lo que agotó sus reintentos en un webhook con poco movimiento. */
    private const QUIET_HOURS = 6;

    /** El sistema respondió que ese contenido no lo acepta: está vivo, así que no es un corte. */
    private const REJECTED = [400, 413, 415, 422];

    public function __construct(private readonly NotifyWebhookPaused $notify) {}

    public function ok(WebhookSubscription $sub): void
    {
        $this->update($sub, [
            'last_success_at' => now(), 'consecutive_failures' => 0, 'failing_since' => null, 'holding_since' => null, 'next_probe_at' => null, 'warned_at' => null,
            'status' => DB::raw("CASE WHEN status = '".WebhookSubscription::PAUSED."' THEN status ELSE '".WebhookSubscription::ACTIVE."' END"),
        ]);
    }

    /** @param  bool  $exhausted  a esa entrega ya no le quedan reintentos */
    public function failed(WebhookSubscription $sub, string $error, ?int $status, bool $exhausted): void
    {
        WebhookSubscription::withoutWorkspaceScope()->whereKey($sub->id)->whereNull('failing_since')->toBase()->update(['failing_since' => now()]);
        $this->update($sub, [
            'consecutive_failures' => DB::raw('LEAST(consecutive_failures + 1, 65000)'),
            'status' => DB::raw("CASE WHEN status = '".WebhookSubscription::ACTIVE."' THEN '".WebhookSubscription::FAILING."' ELSE status END"),
        ]);
        if ($sub->status === WebhookSubscription::PAUSED) {
            return;
        }
        $holding = $sub->holding_since;
        if ($holding === null) {
            $quiet = $exhausted && ! in_array($status, self::REJECTED, true) && $sub->failing_since?->lte(now()->subHours(self::QUIET_HOURS)) === true;
            if ($quiet || $sub->consecutive_failures >= max(1, (int) config('igr.webhooks.hold_after_failures', 15))) {
                $this->update($sub, ['holding_since' => now(), 'next_probe_at' => WebhookBacklog::nextProbe(null)]);
            }

            return;
        }
        if ($holding->lte(now()->subHours(max(1, (int) config('igr.webhooks.pause_after_hours', 72))))) {
            $paused = WebhookSubscription::withoutWorkspaceScope()->whereKey($sub->id)->where('status', '!=', WebhookSubscription::PAUSED)->toBase()
                ->update(['status' => WebhookSubscription::PAUSED, 'paused_reason' => WebhookSubscription::PAUSED_BY_FAILURES, 'holding_since' => null, 'next_probe_at' => null, 'updated_at' => now()]);
            self::reload($sub);
            SubscriptionIndex::forget($sub->workspace_id);
            if ($paused === 1) {
                $this->notify->paused($sub, $error);
            }

            return;
        }
        $this->update($sub, ['next_probe_at' => WebhookBacklog::nextProbe($holding)]);
        if ($sub->warned_at === null && $holding->lte(now()->subMinutes(max(1, (int) config('igr.webhooks.warn_after_minutes', 60))))
            && WebhookSubscription::withoutWorkspaceScope()->whereKey($sub->id)->whereNull('warned_at')->toBase()->update(['warned_at' => now()]) === 1) {
            $this->notify->waiting($sub, $error);
        }
    }

    /** @param  array<string, mixed>  $values */
    private function update(WebhookSubscription $sub, array $values): void
    {
        WebhookSubscription::withoutWorkspaceScope()->whereKey($sub->id)->toBase()->update($values + ['updated_at' => now()]);
        self::reload($sub);
    }

    /** Como quedó en la base (si la borraron mientras se enviaba, se queda como estaba). */
    private static function reload(WebhookSubscription $sub): void
    {
        $fresh = WebhookSubscription::withoutWorkspaceScope()->find($sub->id);
        if ($fresh !== null) {
            $sub->setRawAttributes($fresh->getAttributes(), true);
        }
    }
}
