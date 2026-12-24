<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Actions;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Inbox\Realtime\ChatPulse;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\StopQueuedMessage;
use App\Domain\Messaging\Support\MessageEvents;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mensajes que se quedaron en `sending` (F9): el proceso que los enviaba murió durante la llamada al proveedor
 * (tiempo agotado, falta de memoria, reinicio). No se sabe si el proveedor lo recibió, así que:
 *
 * - **marketing:** pasa a `failed` con el motivo `stuck_sending` y no se reintenta (un duplicado de marketing es peor
 *   que uno perdido, y el cupo de frecuencia queda usado por si sí salió);
 * - **transaccional, utilidad, servicio o autenticación:** se reintenta **una** vez (vuelve a `queued` y a la cola);
 *   si se vuelve a quedar, `failed` con el mismo motivo.
 *
 * Y los que se quedaron en la fila sin un trabajo que los atienda (0.75.0): si el servidor se reinició en mal momento, el
 * mensaje quedaba «en cola» para siempre y su campaña, abierta. Con más de `QUEUED_HOURS` sin moverse vuelve a la cola; con
 * más de `EXPIRED_HOURS` esperando (un día, lo mismo que vive el trabajo) se cierra como vencido y no sale.
 *
 * De los `sending`, solo toca los que llevan más de `igr-messaging.stuck_sending_minutes` (15) en `sending`, muy por encima del tiempo
 * máximo del job (60 s). Cada cambio es atómico: si el job termina mientras tanto, no se pisa.
 */
final class ResolveStuckMessages
{
    public const CODE = 'stuck_sending';

    /** Horas en la fila sin moverse para volver a encolar: muy por encima de lo que tarda una campaña grande. */
    public const QUEUED_HOURS = 2;

    /** Horas en la fila (desde que se preparó o desde que le tocaba salir) para darlo por vencido. */
    public const EXPIRED_HOURS = 24;

    public function __construct(private readonly CurrentWorkspace $current, private readonly MessageEvents $events, private readonly StopQueuedMessage $stop) {}

    /** @return array{retried: int, failed: int, requeued: int, expired: int} */
    public function handle(?CarbonImmutable $now = null, int $limit = 500): array
    {
        $now ??= CarbonImmutable::now();
        $cutoff = $now->subMinutes(max(5, (int) config('igr-messaging.stuck_sending_minutes', 15)));
        $out = ['retried' => 0, 'failed' => 0] + $this->queued($now, $limit);
        $stuck = Message::withoutWorkspaceScope()->where('status', 'sending')->where('updated_at', '<', $cutoff)
            ->orderBy('updated_at')->limit(max(1, $limit))->get();
        foreach ($stuck as $message) {
            $workspace = Workspace::query()->find($message->workspace_id);
            if ($workspace === null) {
                continue;
            }
            $this->current->run($workspace, function () use ($message, $workspace, $now, &$out): void {
                $payload = (array) ($message->payload ?? []);
                $retry = ! $message->kind->isCommercial() && (int) ($payload['stuck_recoveries'] ?? 0) === 0;
                $claimed = Message::query()->whereKey($message->id)->where('status', 'sending')->where('updated_at', $message->updated_at)
                    ->update(['status' => $retry ? 'queued' : 'failed', 'updated_at' => $now]);
                if ($claimed !== 1) {
                    return;
                }
                if ($retry) {
                    $payload['stuck_recoveries'] = 1;
                    $message->forceFill(['status' => 'queued', 'payload' => $payload, 'error_code' => self::CODE,
                        'failed_reason' => __('El envío no se confirmó; se reintenta una vez.')])->save();
                    SendMessageJob::dispatch($workspace->id, $message->id)->onQueue(SendMessageJob::queueFor($message->channel->value, $message->source_type, $message->kind));
                    $out['retried']++;
                } else {
                    $reason = $message->kind->isCommercial()
                        ? __('El envío no se confirmó (el proceso se detuvo); no se reintenta para no enviarlo dos veces.')
                        : __('El envío no se confirmó tras un reintento.');
                    $message->forceFill(['status' => 'failed', 'error_code' => self::CODE, 'failed_reason' => $reason])->save();
                    $this->events->emit($workspace, $message, 'message.failed', ['reason' => $reason, 'error_code' => self::CODE]);
                    ChatPulse::delivery($message); // si era de un chat, sigue esperando y se avisa (0.84.0)
                    $out['failed']++;
                }
            });
        }
        if (array_sum($out) > 0) {
            Log::warning('igr.messages.stuck_resolved', $out);
        }

        return $out;
    }

    /** @return array{requeued: int, expired: int} */
    private function queued(CarbonImmutable $now, int $limit): array
    {
        $out = ['requeued' => 0, 'expired' => 0];
        $waiting = Message::withoutWorkspaceScope()->where('status', 'queued')->where('updated_at', '<', $now->subHours(self::QUEUED_HOURS))
            ->orderBy('updated_at')->limit(max(1, $limit))->get();
        foreach ($waiting as $message) {
            try {
                $since = collect([$message->queued_at, $message->deferred_until])->filter()->max() ?? $message->created_at;
                if ($since !== null && $since->lessThan($now->subHours(self::EXPIRED_HOURS))) {
                    $workspace = Workspace::query()->find($message->workspace_id);
                    if ($workspace !== null && $this->current->run($workspace, fn (): bool => $this->stop->handle($workspace, $message, PolicyDecision::EXPIRED))) {
                        $out['expired']++;
                    }

                    continue;
                }
                // `updated_at` nuevo: no se vuelve a encolar en la próxima pasada. Si el trabajo de antes sí existía, el
                // primero que llegue lo toma y el otro no hace nada.
                if (Message::withoutWorkspaceScope()->whereKey($message->id)->where('status', 'queued')->where('updated_at', $message->updated_at)->update(['updated_at' => $now]) === 1) {
                    SendMessageJob::dispatch($message->workspace_id, $message->id)->onQueue(SendMessageJob::queueFor($message->channel->value, $message->source_type, $message->kind));
                    $out['requeued']++;
                }
            } catch (Throwable $e) {
                report($e); // uno dañado no deja sin revisar a los demás
            }
        }

        return $out;
    }
}
