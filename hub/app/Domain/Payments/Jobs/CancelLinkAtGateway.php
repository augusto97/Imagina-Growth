<?php

declare(strict_types=1);

namespace App\Domain\Payments\Jobs;

use App\Domain\Payments\Exceptions\PaymentGatewayException;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\Gateways;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Cierra en la pasarela el enlace de una hora apartada que venció, se soltó o ya se pagó (0.79.0), para que nadie lo pague
 * otra vez. En cola y con reintentos: quien suelta la hora no espera a la pasarela. En el hub el enlace sigue `pending`
 * (`igr:payments:check` lo revisa una hora más): un pago que ya venía en camino se registra igual.
 */
final class CancelLinkAtGateway implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [30, 120, 600];

    public function __construct(public string $workspaceIdValue, public string $linkId)
    {
        $this->onQueue('default');
    }

    public static function for(string $workspaceId, ?string $linkId): void
    {
        if ($linkId !== null) {
            self::dispatch($workspaceId, $linkId)->afterCommit();
        }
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

    public function handle(Gateways $gateways): void
    {
        $link = PaymentLink::query()->find($this->linkId);
        $account = $link !== null ? PaymentAccount::query()->find($link->payment_account_id) : null;
        if ($link === null || $account === null || $link->external_id === null) {
            return;
        }
        try {
            $gateways->for($account->provider)->cancel($account, $link);
        } catch (PaymentGatewayException $e) {
            Log::warning('igr.payments.cancel_failed', ['workspace' => $this->workspaceIdValue, 'link' => $link->id, 'provider' => $account->provider, 'reason' => $e->reason]);
            if ($e->reason === 'unreachable') {
                throw $e; // se reintenta
            }
        }
    }
}
