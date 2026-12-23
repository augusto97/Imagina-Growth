<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Inbox\Push\WebPushNotifier;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Repite un aviso del celular en los navegadores donde el servicio de push falló un momento (0.84.0): 429, 5xx o sin red. Solo en
 * esos: los que ya lo mostraron no lo reciben otra vez. Va cifrado en la cola: lleva lo que dice el aviso.
 */
final class ResendPush implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Segundos de espera antes de cada nuevo intento; después se rinde. Un aviso de hace una hora ya no le sirve a nadie. */
    public const WAITS = [15, 60, 300];

    /** Lo más que se le espera al servicio si pide más tiempo (`Retry-After`). */
    public const MAX_WAIT = 900;

    public int $tries = 1;

    public int $timeout = 60;

    /**
     * @param  list<string>  $subscriptions  id de las suscripciones que faltan
     * @param  array<string, mixed>  $message  `PushMessage::toArray()`
     * @param  string  $mark  el envío al que pertenece: si después salió otro con la misma etiqueta, este ya no va
     */
    public function __construct(
        public string $workspaceIdValue,
        public string $userId,
        public array $subscriptions,
        public array $message,
        public string $mark,
        public int $attempt = 1,
    ) {
        $this->onQueue('messages:push');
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

    public function handle(PushNotifier $push): void
    {
        if (! $push instanceof WebPushNotifier) {
            return; // el hub se quedó sin llaves: no hay con qué enviarlo
        }
        $push->resend($this->workspaceIdValue, $this->userId, PushMessage::fromArray($this->message), $this->subscriptions, $this->mark, $this->attempt);
    }
}
