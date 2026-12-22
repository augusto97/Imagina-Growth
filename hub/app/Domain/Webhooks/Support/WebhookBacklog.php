<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Support;

use App\Domain\Webhooks\Jobs\DeliverWebhook;
use App\Domain\Webhooks\Models\WebhookDelivery;
use App\Domain\Webhooks\Models\WebhookSubscription;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Lo que un webhook tiene guardado mientras el sistema que lo recibe no responde (0.80.0): entregas con `error = held`
 * que no se enviaron. `backlog_since` dice desde cuándo buscarlas (null: no hay). Mientras esté caído solo se prueba con la
 * más vieja; cuando vuelve, `igr:webhooks:retry` las suelta de a `BATCH` por minuto para no tumbarlo otra vez.
 */
final class WebhookBacklog
{
    public const HELD = 'held';

    public const BATCH = 200;

    /** Guarda una entrega que ya existía (un reintento que tocaba en pleno corte). */
    public static function hold(WebhookDelivery $delivery): void
    {
        $delivery->forceFill(['error' => self::HELD, 'next_attempt_at' => null])->save();
        self::mark($delivery->subscription_id, $delivery->created_at);
    }

    /** Hay algo guardado desde `$at`. Se llama después de guardarlo: así soltar y guardar a la vez no deja nada olvidado. */
    public static function mark(string $subscriptionId, CarbonInterface $at): void
    {
        $since = $at->format('Y-m-d H:i:s');
        WebhookSubscription::withoutWorkspaceScope()->whereKey($subscriptionId)
            ->where(fn (Builder $q) => $q->whereNull('backlog_since')->orWhere('backlog_since', '>', $since))
            ->toBase()->update(['backlog_since' => $since]);
    }

    /** Cuántas esperan. */
    public static function waiting(WebhookSubscription $sub): int
    {
        return $sub->backlog_since === null ? 0 : self::held($sub)->count();
    }

    /** Suelta las más viejas (el sistema ya responde). Devuelve cuántas. */
    public static function drain(WebhookSubscription $sub, int $limit = self::BATCH): int
    {
        // La marca se quita antes de leer: si otra entrega se guarda mientras tanto, la vuelve a poner ella.
        $claimed = $sub->backlog_since === null ? 0 : WebhookSubscription::withoutWorkspaceScope()->whereKey($sub->id)
            ->where('backlog_since', $sub->backlog_since->format('Y-m-d H:i:s'))->toBase()->update(['backlog_since' => null]);
        if ($claimed !== 1) {
            return 0;
        }
        $rows = self::held($sub)->orderBy('created_at')->orderBy('id')->limit($limit + 1)->get(['id', 'created_at']);
        $more = $rows->get($limit);
        if ($more !== null) {
            self::mark($sub->id, $more->created_at);
        }
        $sent = 0;
        foreach ($rows->take($limit) as $row) {
            $sent += self::release($row->id) ? 1 : 0;
        }

        return $sent;
    }

    /** Prueba con la más vieja si ya toca. Sin nada guardado, el próximo evento sale normal y él dice si ya volvió. */
    public static function probe(WebhookSubscription $sub): bool
    {
        $claimed = WebhookSubscription::withoutWorkspaceScope()->whereKey($sub->id)
            ->where('next_probe_at', '<=', now())->toBase()->update(['next_probe_at' => self::nextProbe($sub->holding_since)]);
        if ($claimed !== 1) {
            return false;
        }
        $row = $sub->backlog_since === null ? null : self::held($sub)->orderBy('created_at')->orderBy('id')->first(['id']);
        if ($row === null) {
            WebhookSubscription::withoutWorkspaceScope()->whereKey($sub->id)->toBase()->update(['holding_since' => null, 'next_probe_at' => null]);

            return false;
        }

        return self::release($row->id, true);
    }

    /** Al principio seguido (casi todos los cortes son cortos) y después cada hora. */
    public static function nextProbe(?CarbonInterface $holdingSince): Carbon
    {
        $minutes = $holdingSince === null ? 0 : (int) $holdingSince->diffInMinutes(now(), true);

        return now()->addMinutes($minutes < 30 ? 5 : ($minutes < 180 ? 15 : 60));
    }

    /** Se reclama antes de encolar: dos servidores no la envían dos veces. */
    private static function release(int $deliveryId, bool $probe = false): bool
    {
        $claimed = WebhookDelivery::withoutWorkspaceScope()->whereKey($deliveryId)->where('error', self::HELD)->toBase()->update(['error' => null]);
        if ($claimed === 1) {
            DeliverWebhook::dispatch($deliveryId, $probe);
        }

        return $claimed === 1;
    }

    /** @return Builder<WebhookDelivery> */
    private static function held(WebhookSubscription $sub): Builder
    {
        return WebhookDelivery::withoutWorkspaceScope()->where('subscription_id', $sub->id)
            ->where('created_at', '>=', $sub->backlog_since ?? now())->where('error', self::HELD);
    }
}
