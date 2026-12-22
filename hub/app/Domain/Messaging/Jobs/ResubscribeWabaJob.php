<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WabaSubscription;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * El número volvió solo después de un cambio de celular (0.75.0, `ReconnectWhatsAppFromMeta`): la app se vuelve a suscribir a
 * los avisos de su cuenta, para que lo que escriban siga llegando. Si Meta no deja, la tarjeta del número dice por qué.
 */
final class ResubscribeWabaJob implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $workspaceIdValue, public string $accountId) {}

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(): void
    {
        $account = ChannelAccount::query()->find($this->accountId);
        $waba = (string) $account?->credential('waba_id');
        $token = (string) $account?->credential('access_token');
        if ($account === null || ! $account->receives() || $waba === '' || $token === '') {
            return;
        }
        $result = WabaSubscription::ensure($waba, $token);
        if ($result['subscribed']) {
            return;
        }
        if ($this->attempts() < $this->tries) {
            $this->release($this->backoff[min($this->attempts() - 1, count($this->backoff) - 1)]);

            return;
        }
        $account->forceFill(['last_error' => mb_substr(__('Tu número volvió a conectarse, pero Meta no confirmó que nos avise de los mensajes nuevos (:msg). Toca «Comprobar conexión».', ['msg' => (string) $result['error']]), 0, 500)])->save();
    }
}
