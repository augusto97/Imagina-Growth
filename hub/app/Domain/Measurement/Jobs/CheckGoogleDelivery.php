<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Jobs;

use App\Domain\Measurement\Conversions\ConversionLog;
use App\Domain\Measurement\Conversions\DeliveryResult;
use App\Domain\Measurement\Conversions\Platforms\DataManagerTarget;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Queue;

/**
 * Le pregunta a Google qué hizo con una conversión que ya había recibido (0.80.0). Como pide su guía, espera 30 minutos,
 * después cada vez un poco más (hasta una hora) y se rinde a las 24 horas:
 * https://developers.google.com/data-manager/api/devguides/diagnostics. No lleva datos personales: solo el número del
 * envío y qué evento era.
 */
final class CheckGoogleDelivery implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const FIRST_WAIT = 1800;

    private const MAX_WAIT = 3600;

    public int $tries = 1;

    /**
     * @param  array{source_event_id: string, source_event: string, conversion: string, contact_id: string|null, match_keys: list<string>, attempt: int}  $meta
     */
    public function __construct(
        public string $workspaceIdValue,
        public string $destinationId,
        public string $requestId,
        public ?string $account,
        public array $meta,
        public int $sentAt,
        public int $check = 1,
    ) {}

    /** @param array{source_event_id: string, source_event: string, conversion: string, contact_id: string|null, match_keys: list<string>, first_attempt_at: int, attempt: int} $meta */
    public static function start(AdDestination $destination, string $requestId, array $meta): void
    {
        unset($meta['first_attempt_at']);
        self::later(new self($destination->workspace_id, $destination->id, $requestId, $destination->adAccount(), $meta, (int) now()->getTimestamp()));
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

    public function handle(DataManagerTarget $google, ConversionLog $log, HubEvents $hubEvents): void
    {
        $workspace = Workspace::query()->findOrFail($this->workspaceIdValue);
        $destination = AdDestination::query()->find($this->destinationId);
        $result = $destination !== null ? $google->status($destination, $this->requestId) : new DeliveryResult(DeliveryResult::PROCESSING, 0, 'google:no_destination');
        $waiting = $result->status === DeliveryResult::RETRY || ($result->status === DeliveryResult::PROCESSING && $result->errorCode === '');
        if ($waiting && now()->getTimestamp() + self::wait($this->check + 1) <= $this->sentAt + (int) config('igr-measurement.give_up_after_hours') * 3600) {
            self::later(new self($this->workspaceIdValue, $this->destinationId, $this->requestId, $this->account, $this->meta, $this->sentAt, $this->check + 1));

            return;
        }
        if ($waiting || $result->status === DeliveryResult::PROCESSING) {
            // Ni aceptada ni rechazada: nunca se dice «entregada» sin que Google lo confirme.
            $result = new DeliveryResult(DeliveryResult::PROCESSING, $result->httpStatus, $result->errorCode !== '' ? $result->errorCode : 'google:unconfirmed', __('Google la recibió, pero no confirmó si la contó. Revisa la acción de conversión en Google Ads.'));
        }
        $log->record([
            'workspace_ch' => $workspace->ch_id,
            'destination_id' => $this->destinationId,
            'target' => $google->key(),
            'platform' => Platform::Google->value,
            'conversion' => $this->meta['conversion'],
            'source_event' => $this->meta['source_event'],
            'source_event_id' => $this->meta['source_event_id'],
            'match_keys' => $this->meta['match_keys'],
            'attempt' => $this->meta['attempt'],
            'test' => false,
        ], $result, true);
        if (! in_array($result->status, [DeliveryResult::DELIVERED, DeliveryResult::FAILED], true)) {
            return;
        }
        $rejected = $result->status === DeliveryResult::FAILED;
        // Si entre tanto se cambió de cuenta de Google Ads, esta respuesta es de la anterior: solo queda en la bitácora.
        if ($destination !== null && $destination->adAccount() === $this->account) {
            $destination->recordDelivery($google->key(), $rejected ? $result->message : null, $rejected);
        }
        $hubEvents->emit($workspace, 'conversion.delivered', [
            'platform' => Platform::Google->value,
            'status' => $rejected ? 'failed' : 'delivered',
            'source_event_id' => mb_substr($this->meta['source_event_id'], 0, 36),
            'conversion' => mb_substr($this->meta['conversion'], 0, 60),
        ], $this->meta['contact_id']);
    }

    private static function later(self $job): void
    {
        // Una cola que corre en el acto no sabe esperar: preguntaría sin parar.
        if (Queue::connection() instanceof SyncQueue) {
            return;
        }
        // Con unos segundos al azar, para que las ventas de una misma hora no pregunten todas a la vez.
        dispatch($job->onQueue(Platform::Google->queue())->delay(now()->addSeconds(self::wait($job->check) + random_int(0, 120))));
    }

    /** 30 minutos la primera vez y un 30 % más cada una, hasta una hora. */
    private static function wait(int $check): int
    {
        return (int) min(self::MAX_WAIT, self::FIRST_WAIT * 1.3 ** ($check - 1));
    }
}
